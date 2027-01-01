<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

use Hilos\Cluster\Peer\DTO\PeerVisitClaimDTO;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Cluster\Peer\DTO\PeerFreezePartDTO;
use Hilos\Cluster\Peer\Topic\FreezePayloadRetirement;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestWorkingDTO;
use Hilos\Cluster\Peer\Request\PeerRequests;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Peer\Request\PeerSignalDeadlines;
use Hilos\Cluster\Peer\Session\PeerRtSnapshotDeadlines;
use Hilos\Cluster\Peer\Session\PeerRtSnapshotOutcome;
use Hilos\Cluster\Peer\Session\PeerRtSnapshotWait;
use Hilos\Cluster\Peer\Session\PeerSourceInterestAdmission;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerPendingRequest;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\Exception\LogicException as FrameworkLogicException;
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

use Hilos\Cluster\Admission\NodeAdmissionControl;
use Hilos\Cluster\Admission\NodeAdmissionMesh;
use Hilos\Cluster\Admission\NodeAdmissionOutcome;
use Hilos\Cluster\AgentSignalMesh;
use Hilos\Cluster\ClientMesh;
use Hilos\Cluster\ClientSignalSink;
use Hilos\Cluster\ClusterCommandConstants;
use Hilos\Cluster\ClusterLeaderCommandEnd;
use Hilos\Cluster\ClusterLeaderCommands;
use Hilos\Cluster\ClusterNode;
use Hilos\Cluster\ClusterRegistry;
use Hilos\Cluster\Clock\ClusterClock;
use Hilos\Cluster\Consensus\ClusterConsensusConfig;
use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Cluster\Consensus\ConsensusInspection;
use Hilos\Cluster\Consensus\ConsensusMesh;
use Hilos\Cluster\Consensus\LocalVoterSet;
use Hilos\Cluster\Consensus\VoterChangeOutcome;
use Hilos\Cluster\Consensus\VoterSetControl;
use Hilos\Cluster\Consensus\VoterSetRecord;
use Hilos\Cluster\Exception\ClusterConfigurationException;
use Hilos\Cluster\Exception\ClusterDisabledException;
use Hilos\Cluster\Exception\ClusterException;
use Hilos\Cluster\LocalNodeAnnouncer;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerAgentRestartDTO;
use Hilos\Cluster\Peer\DTO\PeerClientFanoutDTO;
use Hilos\Cluster\Peer\DTO\PeerClientSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerClockProbeDTO;
use Hilos\Cluster\Peer\DTO\PeerClockReplyDTO;
use Hilos\Cluster\Peer\DTO\PeerCommandReplyDTO;
use Hilos\Cluster\Peer\DTO\PeerDbSyncDTO;
use Hilos\Cluster\Peer\DTO\PeerDbReHydratedDTO;
use Hilos\Cluster\Peer\DTO\PeerDbReHydrateDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerHandshakeSession;
use Hilos\Cluster\Peer\DTO\PeerHelloDTO;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerPreparedPayload;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Cluster\Peer\Session\PeerUploadActionReply;
use Hilos\Cluster\Peer\Session\PeerUploadFileOrder;
use Hilos\Cluster\Peer\Session\PeerUploadStream;
use Hilos\Cluster\Peer\Session\PeerFrameOutcome;
use Hilos\Cluster\Peer\Session\PeerFrameReply;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Cluster\Peer\Session\PeerSessionEnd;
use Hilos\Cluster\Peer\Session\PeerSessionOutcomes;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Peer\Session\PeerSessionPlan;
use Hilos\Cluster\Peer\Session\PeerSessionRemainder;
use Hilos\Core\Daemon\PageReturnAdmission;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicResyncDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\Topic\ConnectionsApplied;
use Hilos\Cluster\Peer\Topic\ConnectionsChange;
use Hilos\Cluster\Peer\Topic\ConnectionsGroupRequest;
use Hilos\Cluster\Peer\Topic\ConnectionsOrder;
use Hilos\Cluster\Peer\Topic\ConnectionsOrderObservation;
use Hilos\Cluster\Peer\Topic\ConnectionsOrderKind;
use Hilos\Cluster\Peer\Topic\ConnectionsOrders;
use Hilos\Cluster\Peer\Topic\ConnectionsPageRelease;
use Hilos\Cluster\Peer\Topic\ConnectionsPageReleaseRequest;
use Hilos\Cluster\Peer\Topic\ConnectionsPicture;
use Hilos\Cluster\Peer\Topic\ConnectionsReassessmentPublication;
use Hilos\Cluster\Peer\Topic\FreezeApplied;
use Hilos\Cluster\Peer\Topic\FreezeBarrierRoster;
use Hilos\Cluster\Peer\Topic\FreezeRouteCohort;
use Hilos\Cluster\Peer\Topic\FreezeChange;
use Hilos\Cluster\Peer\Topic\FreezeIntent;
use Hilos\Cluster\Peer\Topic\FreezeIntentPosition;
use Hilos\Cluster\Peer\Topic\FreezePeerTurn;
use Hilos\Cluster\Peer\Topic\FreezePicture;
use Hilos\Cluster\Peer\Topic\FreezeTopic;
use Hilos\Cluster\Peer\Topic\FreezeWindowInput;
use Hilos\Cluster\Peer\Topic\HostedAgentsChange;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\Topic\MembershipChange;
use Hilos\Cluster\Peer\Topic\MembershipLeadership;
use Hilos\Cluster\Peer\Topic\MembershipLeadershipClaim;
use Hilos\Cluster\Peer\Topic\MembershipLeaving;
use Hilos\Cluster\Peer\Topic\MembershipPicture;
use Hilos\Cluster\Peer\Topic\MembershipTopic;
use Hilos\Cluster\Peer\Topic\MembershipVoting;
use Hilos\Cluster\Peer\Topic\PeerPlacementTopic;
use Hilos\Cluster\Peer\Topic\PeerPlacementTopicSession;
use Hilos\Cluster\Peer\Topic\PeerTopicCopy;
use Hilos\Cluster\Peer\Topic\PeerTopicPicture;
use Hilos\Cluster\Peer\Topic\PeerTopicChange;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\Topic\PeerTopicPublisher;
use Hilos\Cluster\Peer\Topic\PlacementViewPicture;
use Hilos\Cluster\LeadershipTerm;
use Hilos\Cluster\Peer\Topic\RtClaimRefusalsChange;
use Hilos\Cluster\Peer\Topic\RtClaimRefusalsPicture;
use Hilos\Cluster\Peer\Topic\RtClaimsChange;
use Hilos\Cluster\Peer\Topic\RtClaimsObservation;
use Hilos\Cluster\Peer\Topic\SourceInterestChange;
use Hilos\Cluster\Peer\Topic\SourceInterestPicture;
use Hilos\Cluster\Peer\Topic\RtClaimsPicture;
use Hilos\Cluster\RtClaimSink;
use Hilos\Cluster\Peer\DTO\PeerHeartbeatDTO;
use Hilos\Cluster\Peer\DTO\PeerHttpReplyDTO;
use Hilos\Cluster\Peer\DTO\PeerLeaderCommandDTO;
use Hilos\Cluster\Peer\DTO\PeerLeaderCommandResultDTO;
use Hilos\Cluster\Peer\DTO\PeerNodeDrainDTO;
use Hilos\Cluster\Peer\DTO\PeerNodeDrainStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerNodeEntry;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementModeDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementModeStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeDisableDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeEnableDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeNodeReportDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestVoteDTO;
use Hilos\Cluster\Peer\DTO\PeerRtClaimEntry;
use Hilos\Cluster\Peer\DTO\RtClaimRefusal;
use Hilos\Cluster\Peer\DTO\PeerRtReplicaOfferDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSnapshotQueryDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSnapshotRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerSourceInterestAnsweredDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerVoteReplyDTO;
use Hilos\Cluster\Peer\DTO\PeerVoterRecordDTO;
use Hilos\Cluster\Placement\AgentLocation;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\NodeCapacities;
use Hilos\Cluster\Placement\NodeDrainControl;
use Hilos\Cluster\Placement\NodeDrainMesh;
use Hilos\Cluster\Placement\NodeDrainSource;
use Hilos\Cluster\Placement\NodeDrainState;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementModeControl;
use Hilos\Cluster\Placement\NodePlacementModeMesh;
use Hilos\Cluster\Placement\NodePlacementModeOutcome;
use Hilos\Cluster\Placement\NodePlacementModeState;
use Hilos\Cluster\Placement\NodePlacementModeStore;
use Hilos\Cluster\Placement\NodePlacementReading;
use Hilos\Cluster\Placement\NodeUncordonOutcome;
use Hilos\Cluster\Placement\PlacementMesh;
use Hilos\Cluster\Probe\AddresseeProbeAgent;
use Hilos\Cluster\Probe\ClusterProbe;
use Hilos\Cluster\Probe\FleetProbeAgent;
use Hilos\Cluster\Probe\ProbeHostedGate;
use Hilos\Cluster\Probe\ProbeMcpGate;
use Hilos\Cluster\Probe\ProbePageGate;
use Hilos\Cluster\Probe\ProbeSignalGate;
use Hilos\Cluster\Probe\SenderProbeAgent;
use Hilos\Cluster\DbSyncMesh;
use Hilos\Cluster\RtClaimMesh;
use Hilos\Cluster\RtSyncMesh;
use Hilos\Cluster\RtSyncSink;
use Hilos\Cluster\PeerSessionInspector;
use Hilos\Cluster\SourceInterestMesh;
use Hilos\Cluster\Tls\ClusterTlsConfig;
use Hilos\Constants\CliCommands;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\AgentConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AgentRegistry;
use Hilos\Core\Daemon\AgentRestartDoor;
use Hilos\Core\Daemon\BrowserDeliveryTarget;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\MasterHeartbeat;
use Hilos\Core\Daemon\RtCopyConfirmation;
use Hilos\Core\Daemon\RtHolderQuery;
use Hilos\Core\Daemon\SignalHoldIndex;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Page\DTO\PageAccessReassessConnectionsSignalData;
use Hilos\Core\Page\DTO\PageAccessReassessUserSignalData;
use Hilos\Core\Page\DTO\PageActionErrorSignalData;
use Hilos\Core\Page\DTO\PageActionSuccessSignalData;
use Hilos\Core\Daemon\ActionRequestSource;
use Hilos\Core\Daemon\PageHandoffIdentity;
use Hilos\Core\Daemon\PageRelayAttempt;
use Hilos\Core\Daemon\PendingPageDelivery;
use Hilos\Cluster\Peer\Session\PeerAfterHold;
use Hilos\Core\Daemon\PeerActionRequestSource;
use Hilos\Cluster\Connections\ClusterAcceptKey;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Daemon\PeerDirectPageReplySource;
use Hilos\Core\Daemon\PeerGroupRequestSource;
use Hilos\Core\Daemon\PeerPageOpening;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupSubscribeSignalDTO;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Router\SignalDelivery;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Source\Interest\SourceReaderMap;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Sync\DTO\DbReHydrateSignalData;
use Hilos\Core\Sync\DTO\RtSyncSignalDataInterface;
use Hilos\Database\ReHydrateBarrierSink;
use Hilos\Environment\Exception\EnvException;
use Hilos\Fs\Exception\FileMoveException;
use Hilos\Fs\Exception\FileWriteException;
use Hilos\Hilos;
use Hilos\Files\Upload\DTO\UploadStateSignalData;
use Hilos\Files\Upload\DTO\UploadOwnerCheckResultSignalData;
use Hilos\Files\Upload\UploadMemoryMaster;
use Hilos\Socket\WebSocket\DTO\WebSocketFrameBinarySignalDTO;
use Hilos\HilosException;
use Hilos\ProtectedMode\FreezeDispatchBudget;
use Hilos\ProtectedMode\FreezeWindowReassessment;
use Hilos\ProtectedMode\ClusterProtectedMode;
use Hilos\ProtectedMode\DaemonProtectedModeExecutor;
use Hilos\ProtectedMode\DTO\ProtectedModeDisableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeEnableSignalData;
use Hilos\ProtectedMode\ProtectedModeCoordinator;
use Hilos\ProtectedMode\ProtectedModeDiagnosticWrite;
use Hilos\ProtectedMode\ProtectedModeMesh;
use Hilos\ProtectedMode\ProtectedModeNodesCollector;
use Hilos\ProtectedMode\ProtectedModeQuiesceRoster;
use Hilos\ProtectedMode\ProtectedModeSyncScheduler;
use Hilos\Runtime\Exception\Actions\RtActionsCollectionNameNullException;
use Hilos\Runtime\Exception\RtWriteBackpressureException;
use Hilos\Runtime\Exception\State\RtRowCodecNotSupportedException;
use Hilos\Runtime\Exception\TruthSource\RtTruthSourceWriteNotAllowedException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Runtime\RtPreparedDraft;
use Hilos\Runtime\RtStaleness;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\View\Item\ProtectedModeRuntime as ProtectedModeRuntimeView;
use Hilos\Socket\Worker\WorkerCircleWork;
use Hilos\TruthSource\RtReplicaConfirmation;
use Hilos\Runtime\Snapshot\RtSnapshotScope;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\Snapshot\RtWorkBudget;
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
use Hilos\Socket\WebSocket\Delivery\DeliveryCleanup;
use Hilos\Utils\Helpers\RandomHelper;
use Hilos\Utils\Logger;
use LogicException;
use InvalidArgumentException as NativeInvalidArgumentException;
use JsonException;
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
 * {@see PeerLink} connections that handshake before gossip membership. The welcome carries the
 * accepting node's initial choice, and a kept resume requires the dialer's confirmation.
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
    NodePlacementModeMesh,
    NodeDrainMesh,
    NodeAdmissionMesh,
    ProtectedModeMesh,
    RtClaimMesh,
    RtSyncMesh,
    DbSyncMesh,
    SourceInterestMesh,
    ClientMesh,
    AgentSignalMesh,
    PeerSessionInspector
{
    /** Maximum names packed and rechecked together in a holder query. */
    public const int RT_HOLDER_QUERY_KEYS_PER_FRAME = 32;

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

    /** @var int Node names whose last refused handshake is remembered; the oldest refusal gives its place up */
    private const int MAX_HANDSHAKE_REFUSALS = 64;

    /** Milliseconds allowed for the worker heartbeat and stop grace. */
    private const int REQUEST_WORKER_STOP_ALLOWANCE_MS =
        (int)((MasterHeartbeat::STALE_SECONDS + MasterHeartbeat::STOP_GRACE_SECONDS) * TimeConstants::MS_PER_SECOND);

    /** @var NodeIdentity Local node identity announced to peers */
    private NodeIdentity $localIdentity;

    private readonly MembershipTopic $membershipTopic;

    private readonly FreezeTopic $freezeTopic;

    private ?WorkerCircleWork $freezeRtWork = null;

    /** @var WeakMap<PeerNodeSession, array{version: int, intent: ?FreezeIntentPosition}> Latest positioned intent on each session */
    private readonly WeakMap $positionedFreezeIntents;
    /** @var WeakMap<PeerNodeSession, bool> Initial hand-over debt, true after activation leaves the subscribe stack */
    private readonly WeakMap $freezeBootstrap;
    private ?MembershipLeadership $membershipLeadership = null;
    /** Exact recipient while the current topic frame takes its turn on this master's stack. */
    private ?PeerNodeSession $membershipRecipient = null;

    private readonly PeerTopicPublisher $connectionsTopic;
    private readonly ConnectionsOrders $connectionsOrders;
    /** @var WeakMap<PeerNodeSession, true> Fresh sessions that still need their first ready route */
    private readonly WeakMap $connectionsTopicStarts;
    /** @var WeakMap<PeerNodeSession, PeerTopicCopy> Browser routes learned on each exact session */
    private readonly WeakMap $connectionsCopies;
    /** @var WeakMap<PeerTopicSnapshotDTO|PeerTopicChangeDTO, ConnectionsOrderObservation|false> Ordered input and its checked indexes */
    private readonly WeakMap $connectionsInput;

    /** @var array<string, array<string, WeakReference<PeerPageOpeningAdmission>>> Live admissions by publisher and socket, then start */
    private array $pageOpeningAdmissions = [];

    /** @var array<string, PageRelayAttempt> Unwritten identity relays, charged separately from the ordered RT prefix */
    private array $pageRelays = [];
    /** @var array<int, string> Original attempt keys for bounded visits across session or placement changes */
    private array $pageRelayKeys = [];
    private ?SignalHoldIndex $pageRelayIndex = null;
    private int $pageRelaySequence = 0;
    private int $pageRelayBytes = 0;

    /** @var ?Closure(string, string): ?PendingPageDelivery Exact serving registration for a worker's independent question */
    private ?Closure $pageHandoffLookup = null;

    /** @var ?Closure(string): ?BrowserDeliveryTarget Lazy lookup on the local browser server */
    private ?Closure $pageProbeTargetLookup = null;

    /**
     * A retry flag follows its canonical order and retires when that order is no longer retained.
     *
     * @var WeakMap<PeerNodeSession, WeakMap<ConnectionsOrder, true>> Observed local orders waiting for a new readiness cue
     */
    private readonly WeakMap $deferredConnectionsOrders;
    private bool $connectionsLocalFactQueued = false;

    /** @var array<string, SplQueue<ConnectionsGroupRequest>> Legacy keys awaiting a positive socket route */
    private array $unroutedGroupRequests = [];

    /** @var array<string, SplQueue<array{ConnectionsOrder, ConnectionsGroupRequest}>> Direct local orders in connection order */
    private array $localGroupRequests = [];

    /** Null until the master has assembled its first local picture. */
    private ?PeerTopicPublisher $rtClaimsTopic = null;
    /** @var WeakMap<PeerNodeSession, true> Ready routes waiting for the first local picture */
    private readonly WeakMap $rtClaimsTopicStarts;
    /** @var WeakMap<PeerNodeSession, PeerTopicCopy> Exact copies ordered by their last accepted picture */
    private readonly WeakMap $rtClaimsCopies;
    /** @var WeakMap<PeerNodeSession, int|false> Admitted versions ahead of their indexes, or a terminal gap */
    private readonly WeakMap $rtClaimsAdmissions;

    private const string REFUSAL_START = 'start';
    private const string REFUSAL_PUBLISHER = 'publisher';

    /** @var array<string, array{start: string, publisher: PeerTopicPublisher}> Addressed publishers by recipient start */
    private array $rtClaimRefusalsTopics = [];
    /** @var WeakMap<PeerNodeSession, PeerTopicCopy> Versions received on each exact leader session */
    private readonly WeakMap $rtClaimRefusalsCopies;
    /** @var WeakMap<PeerNodeSession, RtClaimRefusalVersion> Latest receipt, including during an announced leave */
    private readonly WeakMap $rtClaimRefusalVersions;
    /** @var WeakMap<PeerNodeSession, RtClaimRefusalWork> Dependent orders of the current leave generation */
    private readonly WeakMap $pendingRtClaimRefusals;
    private ?RtClaimRefusalDecisions $appliedRtClaimRefusals = null;
    /** Latest local publication, retained alongside the registry until the next publication or term */
    private ?RtClaimRefusalVersion $localRtClaimRefusalVersion = null;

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

    /** Test-only hold of one outgoing probe on this master. */
    private ?ProbeSignalGate $probeSignalGate = null;

    /** Test-only hold on a single incoming hosted topic. */
    private ?ProbeHostedGate $probeHostedGate = null;

    /** Test-only hold of one outgoing Site MCP read reply. */
    private ?ProbeMcpGate $probeMcpGate = null;

    /** Test-only hold of one outgoing page attempt on this master. */
    private ?ProbePageGate $probePageGate = null;

    private ?ReadyWork $dialReconcileReady = null;

    /** @var array<string, ClusterNode> Initial or reload facts awaiting one bounded policy decision each */
    private array $pendingDialNodes = [];

    /** @var array<string, PeerLink> One application-frame route per remote node */
    private array $activeLinks = [];

    /** @var ?WeakMap<PeerLink, int> Exact accepted/dialed roster slots, private to this server */
    private ?WeakMap $peerSlots = null;

    /** @var ?SplQueue<Generator<int, void>> Broadcasts captured only during one synchronous announcement hook */
    private ?SplQueue $capturedBroadcasts = null;

    /** @var ?Closure(Closure(SignalDispatch): Generator<int, void>, bool=, bool=, ?SignalDispatch=): void Existing master source FIFO */
    private ?Closure $sourceInterestDelivery = null;
    private ?DeliveryCleanup $rtClaimRefusalCleanup = null;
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

    /** @var array<string, array<string, true>> Starts retired by NewStart, retained until this peer server stops */
    private array $retiredPeerStarts = [];

    /** @var array<string, array<string, scalar|null>> Last ended session's inspection row per peer */
    private array $endedPeerSessions = [];

    /** @var array<int, PeerNodeSession> Live generations in admission order, including disconnected peers */
    private array $sessionsBySlot = [];
    private int $sessionSequence = 0;
    private ?SignalHoldIndex $sessionIndex = null;
    /** @var ?WeakMap<PeerNodeSession, int> Stable slot of an exact session */
    private ?WeakMap $sessionSlots = null;
    /** @var ?WeakReference<FreezeRouteCohort> The current entry walk, which owns its selection */
    private ?WeakReference $freezeRouteCohort = null;

    private PeerCleanup $peerCleanup;
    private readonly PeerSessionOutcomes $sessionOutcomes;
    private readonly PeerRequests $requests;
    private readonly PeerSignalDeadlines $signalDeadlines;
    private readonly PeerRtSnapshotDeadlines $rtSnapshotDeadlines;
    /** @var ?Closure(PeerDTO): ?Closure Installed by the master that owns the application waiters */
    private ?Closure $prepareRefusal = null;
    /** @var ?Closure(Closure): void Master's deadline disposition for native placement work */
    private ?Closure $placementDuty = null;
    public private(set) bool $peerOwnersRetired = false;
    /** The outer manual tick owns the allowance through every observer on its stack. */
    private bool $inManualTick = false;

    /** @var array<string, PeerNodeSession> Physical bindings which may outlive session lookup after silence or overflow */
    private array $readerSessions = [];

    /** @var array<string, PeerLink> Latest agreed candidate waiting on the previous generation's close observers */
    private array $waitingForReaders = [];

    /** @var array<string, string> Reason of the last refused handshake per certified node name, in the order of refusal */
    private array $handshakeRefusals = [];

    /** @var ?ClusterCoordinator Consensus coordinator, built at start for a master node; null for a slave */
    private ?ClusterCoordinator $coordinator = null;

    /** Exact scheduler owner; the facade leadership slot may be independently replaced. */
    private ?ClusterCoordinator $boundCoordinator = null;

    /** @var ?ClusterPlacement Agent-placement coordinator, built at start on any clustered node; null when no worker executor is registered */
    private ?ClusterPlacement $placement = null;

    private ?NodeDrainSource $drainSource = null;

    /** Exact native owner, independent of the replaceable facade placement slot. */
    private ?ClusterPlacement $boundPlacement = null;

    /** @var ?ClusterClock Master-local clock exchanges, registered at peer startup */
    private ?ClusterClock $clock = null;

    /** @var ?AgentRestartDoor Master receiving peer restart requests */
    private ?AgentRestartDoor $agentRestartDoor = null;

    /** @var ?UploadMemoryMaster The sole master ledger, injected alongside worker/command transports */
    private ?UploadMemoryMaster $uploadMemory = null;

    /** @var WeakMap<WebSocketActionSignalDTO, PeerFrameReply> Transport refusal owed to the session that admitted each file action */
    private readonly WeakMap $uploadActionReplies;

    /** @var ?ProtectedModeCoordinator Protected-mode freeze handler, registered by the leader-orchestration slice; null until then */
    private ?ProtectedModeCoordinator $protectedMode = null;

    /** @var array<string, PeerProtectedModeNodeReportDTO> Master-private inbox, discarded with each working link incarnation */
    private array $protectedModeNodeReports = [];

    /** Changes only when a working link's report contributes different projected facts. */
    private int $protectedModeInboxRevision = 0;

    /** Working route identity and eligibility, including changes within the same node session. */
    private int $protectedModeRouteRevision = 0;

    /** Working route revision at the last diagnostic send. */
    private ?int $sentProtectedModeRouteRevision = null;

    /** @var ?array{?string, ?int, ?FreezeBarrierRoster, ?string, ?int} Facts behind the cached local report */
    private ?array $localProtectedModeReportBasis = null;

    /** @var ?array{WeakReference<PeerProtectedModeNodeReportDTO>, int, int, ?string, WeakReference, int, array} Applied projection basis */
    private ?array $protectedModeNodesBasis = null;

    /** @var ?array{WeakReference<object>, ?WeakReference<object>} Row and field verified by the last successful projection */
    private ?array $protectedModeNodesTarget = null;

    private bool $protectedModeNodesLiftReady = false;

    /** @var ?array{Closure(): bool, Closure(): void} Authority and original local browser cohort for a completed direct lift */
    private ?array $directLiftNotice = null;

    /** @var ?PeerProtectedModeNodeReportDTO Last local transport snapshot; dies with this peer server */
    private ?PeerProtectedModeNodeReportDTO $lastProtectedModeNodeReport = null;

    /** @var ?float Last diagnostic send time in seconds, null before the first pass */
    private ?float $lastProtectedModeNodeReportAt = null;

    /** @var ?string Last recognized leader, used only to invalidate cached round authority */
    private ?string $protectedModeReportLeaderId = null;

    /** @var ?int Last inspected consensus term, used only to invalidate cached round authority */
    private ?int $protectedModeReportTerm = null;

    private int $protectedModeReportEpoch = 0;
    private ?ReadyWork $nodeReportWake = null;

    /** @var ?Generator<int, int, mixed, array{PeerProtectedModeNodeReportDTO, ProtectedModeNodeReportWire}> Local report preparation */
    private ?Generator $nodeReportPreparation = null;
    /** @var ?array{?string, ?int, ?FreezeBarrierRoster, ?string, ?int} Exact local facts being prepared */
    private ?array $nodeReportPreparingBasis = null;
    private ?ProtectedModeNodeReportWire $nodeReportWire = null;
    /** @var ?Generator<int, int> Current visits to working master links */
    private ?Generator $nodeReportFanout = null;
    private ?int $nodeReportFanoutRoute = null;
    private bool $nodeReportNeedsSend = false;

    private ?ProtectedModeDiagnosticWrite $nodeReportProjection = null;
    /** @var ?array{array, array} Source change facts and destination field captured for the current projection */
    private ?array $nodeReportProjectionBasis = null;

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

    /** @var array<string, PeerPlacementTopic> Explicitly installed placement topic bindings */
    private array $placementTopics = [];

    /** Placement owner holding the exact-session cutoff and local snapshot barrier. */
    private ?ClusterPlacement $hostedStopPlacement = null;

    /** Local complete source interest, initially empty at version one. */
    private readonly PeerTopicPublisher $sourceInterestTopic;
    /** @var WeakMap<PeerNodeSession, true> Initial source-interest subscriptions queued for the FIFO */
    private readonly WeakMap $sourceInterestStarts;
    /** @var WeakMap<PeerNodeSession, PeerTopicCopy> Original readers, including during an announced leave */
    private readonly WeakMap $sourceInterestCopies;
    /** @var WeakMap<PeerNodeSession, array<string, true>> Accepted RT interest, retained while live fan-out is withdrawn */
    private readonly WeakMap $sourceInterestRtKeys;
    /** @var WeakMap<PeerNodeSession, true> Initial holder queries taken after the session's subscription */
    private readonly WeakMap $sourceInterestQueries;
    /** Whether the local union has been published beyond the initial empty picture. */
    private bool $sourceInterestPublished = false;

    /** Per-node session resend window ceiling in bytes. */
    private readonly int $sessionResendWindowBytes;

    /** Per-node incoming after-hold byte ceiling. */
    private readonly int $sessionAfterHoldLimitBytes;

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
     * @param ?Closure(): float $rtSnapshotNow Monotonic seconds for local RT answer deadlines
     * @param ?LocalVoterSet $localVoterSet Master file identity and snapshot prepared at boot
     * @param ?Closure(HilosException): void $stopAfterVoterSetFailure Requests the daemon's failed departure
     * @param list<string> $initialVoters Initial voter names prepared at startup
     * @throws EnvException When the peer session resend window or incoming after-hold env values are missing or invalid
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
        ?Closure $rtSnapshotNow = null,
        private readonly ?LocalVoterSet $localVoterSet = null,
        private readonly ?Closure $stopAfterVoterSetFailure = null,
        private readonly array $initialVoters = [],
    ) {
        parent::__construct($host, $port, $tls->certificateFile, $tls->trustFile);

        $clusterCeilings = Hilos::$env->nodeMemoryCeilings()?->requireCluster();
        $this->sessionResendWindowBytes = $clusterCeilings?->sessionResendWindowBytes
            ?? Hilos::$env[EnvConstants::CLUSTER_SESSION_RESEND_WINDOW_BYTES]->int();
        $this->sessionAfterHoldLimitBytes = $clusterCeilings?->sessionAfterHoldMaxBytes
            ?? Hilos::$env[EnvConstants::CLUSTER_SESSION_AFTER_HOLD_MAX_BYTES]->int();
        $this->localIdentity = $localIdentity;
        $this->localStart = RandomHelper::hex(self::START_BYTES);
        $server = WeakReference::create($this);
        $this->membershipTopic = new MembershipTopic(
            PeerNodeEntry::fromIdentity($localIdentity, $this->localStart),
            Hilos::$cluster?->localPlacementMode() ?? NodePlacementModeState::initial(),
            static fn (PeerNodeSession $held): bool => $server->get()?->isCurrentPeerSession($held) ?? false,
            static fn (PeerNodeSession $held, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame, string $json): bool =>
                $server->get()?->sendMembershipFrame($held, $frame, $json) === PeerSendAdmission::Accepted,
            $this->localVoterSet === null ? null : MembershipVoting::fromLocal($this->localVoterSet, $this->initialVoters),
            Hilos::$cluster?->localBrowserEntrance(),
        );
        $this->uploadActionReplies = new WeakMap();
        $this->positionedFreezeIntents = new WeakMap();
        $this->freezeBootstrap = new WeakMap();
        $this->freezeTopic = new FreezeTopic(
            static fn (PeerNodeSession $held): bool => $server->get()?->isCurrentPeerSession($held) ?? false,
            static fn (PeerNodeSession $held, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame): bool =>
                $server->get()?->queueFreezePublication($held, $frame) ?? false,
            static fn (): iterable => $server->get()?->peerTopicSessionCandidates() ?? [],
            static fn (): bool => $server->get()?->hasProtectedModeSyncDemand() ?? false,
            static fn (PeerNodeSession $held, ?int $version, FreezePicture|FreezeChange|null $value) =>
                $server->get()?->onFreezeReadAdvanced($held, $version, $value),
            static fn (PeerNodeSession $held, PeerTransportException $failure) => $server->get()?->rejectFreezeInput($held, $failure),
            static fn (PeerNodeSession $held, FreezePeerTurn $turn) => $held->reservePeerFreezeTurn($turn),
            static fn (PeerNodeSession $held, FreezePeerTurn $turn, bool $bootstrap) =>
                $server->get()?->releaseFreezeTurn($held, $turn, $bootstrap),
            static fn (
                PeerNodeSession $held, PeerFreezePartDTO $part, string $json, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame,
            ): PeerSendAdmission => $server->get()?->numberFreezePart($held, $part, $json, $frame) ?? PeerSendAdmission::Refused,
        );
        $this->connectionsOrders = new ConnectionsOrders($localIdentity->nodeId);
        $orders = $this->connectionsOrders;
        $this->connectionsTopic = new PeerTopicPublisher(
            PeerTopicName::BrowserConnections,
            static fn (): ConnectionsPicture => $orders->picture(Hilos::$cluster?->clientConnections()?->announcedLocalKeys() ?? []),
            static fn (PeerNodeSession $held, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame, string|PeerPreparedPayload $json): bool =>
                $server->get()?->sendConnectionsTopicFrame($held, $frame, $json) === PeerSendAdmission::Accepted,
            static fn (): iterable => $server->get()?->peerTopicSessionCandidates() ?? [],
            static fn (Generator $delivery) => $server->get()?->continueConnectionsTopicDelivery($delivery),
            reservePreparedVisit: static fn (): bool => $server->get()?->reserveConnectionsTopicVisit() ?? true,
            reservePreparedSend: static fn (PeerNodeSession $recipient): bool => $server->get()?->reserveConnectionsTopicVisit($recipient) ?? true,
        );
        $this->sourceInterestTopic = new PeerTopicPublisher(
            PeerTopicName::SourceInterest,
            new SourceInterestPicture([], []),
            static fn (PeerNodeSession $held, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame, string $json): Generator|bool =>
                $server->get()?->sendSourceInterestTopicFrameDelivery($held, $frame, $json) ?? false,
            static fn (): iterable => $server->get()?->peerTopicSessionCandidates() ?? [],
            static fn (Generator $delivery) => $server->get()?->continueBroadcastDelivery($delivery),
        );
        $this->sourceInterestStarts = new WeakMap();
        $this->sourceInterestCopies = new WeakMap();
        $this->sourceInterestRtKeys = new WeakMap();
        $this->sourceInterestQueries = new WeakMap();
        $this->connectionsTopicStarts = new WeakMap();
        $this->connectionsCopies = new WeakMap();
        $this->connectionsInput = new WeakMap();
        $this->deferredConnectionsOrders = new WeakMap();
        $this->rtClaimsTopicStarts = new WeakMap();
        $this->rtClaimsCopies = new WeakMap();
        $this->rtClaimsAdmissions = new WeakMap();
        $this->rtClaimRefusalsCopies = new WeakMap();
        $this->rtClaimRefusalVersions = new WeakMap();
        $this->pendingRtClaimRefusals = new WeakMap();
        $this->seeds = $seeds;
        $this->tls = $tls;
        $this->localMarkers = $localMarkers;
        $this->connectionPolicy = $connectionPolicy ?? new FullMeshConnectionPolicy();
        $this->agentRestartDoor = $agentRestartDoor;
        $this->nodeReaderMap = new SourceReaderMap();
        $this->peerCleanup = new PeerCleanup($this->freezeTopic->queueRetirement(...));
        $this->sessionOutcomes = new PeerSessionOutcomes();
        $this->requests = new PeerRequests($requestNowMs);
        $this->signalDeadlines = new PeerSignalDeadlines($requestNowMs ?? TimeHelper::nowMs(...));
        $this->rtSnapshotDeadlines = new PeerRtSnapshotDeadlines($rtSnapshotNow);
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
     * @internal Bound by the master that dispatches command deadlines.
     * @param Closure(Closure): void $run Guard for the first deadline arm after a placement outcome
     */
    public function setPlacementDuty(Closure $run): void
    {
        $this->placementDuty = $run;
    }

    /**
     * @param PeerDTO $frame Original frame at packing
     * @param PeerWriteLane $lane Writer destination from the instance declaration
     * @return string|PeerFrameReply|null Type and any waiter of a numbered frame, null for a link-local line
     */
    public function frameSlot(PeerDTO $frame, PeerWriteLane $lane): string|PeerFrameReply|null
    {
        if ($lane !== PeerWriteLane::Control) {
            return null;
        }
        if (($frame instanceof PeerClientSignalDTO || $frame instanceof PeerSignalDTO) && $frame->localReply !== null) {
            return $frame->localReply;
        }
        if ($frame instanceof PeerSignalDTO && PeerUploadFileOrder::actionFile($frame) !== null) {
            return PeerUploadActionReply::forAction($frame->signal->data);
        }
        $refuse = $this->prepareRefusal === null ? null : ($this->prepareRefusal)($frame);
        if ($refuse === null) {
            return $frame->getType();
        }
        $source = $frame instanceof PeerSignalDTO && $frame->actionRefusalAllowed ? $frame->signal->signalSource : null;
        $origin = $source instanceof PeerActionRequestSource ? $source->origin : null;
        return new PeerFrameReply($frame->getType(), $refuse, actionOrigin: $origin === null ? null : WeakReference::create($origin));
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
     * the listener is open, and beside it the command that changes its voter set.
     * A slave installs its membership reader at the same point.
     *
     * @throws HilosException When boot preparation, consensus or placement cannot start
     */
    protected function onStart(): void
    {
        Hilos::$cluster?->registerLocalAnnouncer($this);
        Hilos::$cluster?->registerPeerSessionInspector($this);
        $agents = Hilos::appClass()::AGENTS;
        if (AgentRegistry::workerClass($agents[HilosAgentType::HILOS_PROBE_SENDER] ?? null) === SenderProbeAgent::class
            && AgentRegistry::workerClass($agents[HilosAgentType::HILOS_PROBE_ADDRESSEE] ?? null) === AddresseeProbeAgent::class
            && ClusterProbe::mayRunHere()) {
            $this->probeSignalGate = new ProbeSignalGate();
            $this->probeSignalGate->bind($this->dialLoop);
            Hilos::$cluster->registerProbeSignalGate($this->probeSignalGate);
            if (AgentRegistry::workerClass($agents[HilosAgentType::HILOS_PROBE_FLEET] ?? null) === FleetProbeAgent::class) {
                $this->probeHostedGate = new ProbeHostedGate($this->hostedGateSession(...));
                $this->probeHostedGate->bind($this->dialLoop);
                Hilos::$cluster->registerProbeHostedGate($this->probeHostedGate);
            }
        }

        if (AgentRegistry::workerClass($agents[HilosAgentType::HILOS_SITE_MCP] ?? null) !== null && ClusterProbe::mayRunHere()) {
            $this->probeMcpGate = new ProbeMcpGate();
            $this->probeMcpGate->bind($this->dialLoop);
            Hilos::$cluster->registerProbeMcpGate($this->probeMcpGate);
        }

        if ($this->localIdentity->role === NodeRole::Master && ClusterProbe::mayRunHere()) {
            $this->probePageGate = new ProbePageGate(
                fn (string $hash): ?BrowserDeliveryTarget => ($this->pageProbeTargetLookup)?->__invoke($hash),
                $this->pageDeliverySession(...),
            );
            $this->probePageGate->bind($this->dialLoop);
            Hilos::$cluster->registerProbePageGate($this->probePageGate);
        }

        if ($this->localIdentity->role === NodeRole::Master && Hilos::$cluster !== null) {
            $this->coordinator = new ClusterCoordinator(
                ClusterConsensusConfig::fromEnv($this->localIdentity),
                $this,
                Hilos::$cluster->leadershipObserver(),
                $this->localVoterSet ?? throw new FrameworkLogicException('A clustered master needs boot voter-set preparation'),
                $this->stopAfterVoterSetFailure ?? throw new FrameworkLogicException('A clustered master needs a voter-set failure stop'),
            );
            Hilos::$cluster->registerLeadership($this->coordinator);
            $this->bindConsensusEventLoop();
            $this->bindVoterSetControl();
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
                policy: Hilos::$cluster->placementPolicy(),
                restartSink: Hilos::$cluster->placementRestartSink(),
                peerCleanup: $this->peerCleanup,
            );
            $this->registerHostedAgentsTopic($this->placement, rejoinStops: true);
            $this->registerPlacementViewTopic($this->placement);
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
            $this->bindNodeAdmission();
            $this->bindLeaderCommands();
            $this->reportProtectedModeFreshness(false);
            $protectedMode = new ClusterProtectedMode(
                $this->localIdentity->nodeId,
                $this,
                new DaemonProtectedModeExecutor(afterLiftProjection: $this->deferDirectLift(...)),
                $this->freezeRtWork,
                $this->reportProtectedModeFreshness(...),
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

        try {
            $this->reconcileVoterSet();
        } catch (NativeInvalidArgumentException | RandomException $failure) {
            throw new ClusterException('Could not establish the local voter set at startup', previous: $failure);
        }
        Logger::info("Peer server listening as node {$this->localIdentity->nodeId}");
        $this->logDeclaredCapacity();
    }

    /**
     * Gives the cluster facade the start of this master and the command that admits nodes by their starts.
     *
     * @internal Public for the scripted peer nodes of the tests, which build a server and open no listener.
     */
    public function bindNodeAdmission(): void
    {
        Hilos::$cluster?->registerLocalStart($this->localStart);
        Hilos::$cluster?->registerNodeAdmissionControl(new NodeAdmissionControl($this->localIdentity->nodeId, $this));
    }

    /**
     * Gives the cluster facade the command that changes the voter set, on a master that has its consensus.
     *
     * @internal Public for the scripted peer nodes of the tests, which build a server and open no listener.
     */
    public function bindVoterSetControl(): void
    {
        if ($this->coordinator !== null) {
            Hilos::$cluster?->registerVoterSetControl(
                new VoterSetControl($this->localIdentity->nodeId, $this->coordinator, $this, $this->linkedMasterIds(...)),
            );
        }
    }

    /**
     * Installs the placement mode control and the route to the current leader after leadership is registered.
     *
     * @internal Also used by scripted peers that start without a listener.
     */
    public function bindLeaderCommands(): void
    {
        $cluster = Hilos::$cluster;
        if ($cluster === null) {
            return;
        }
        $control = new NodePlacementModeControl($this->localIdentity->nodeId, $this);
        $cluster->registerPlacementModeControl($control);
        $cluster->registerLeaderCommands(new ClusterLeaderCommands($cluster, $this->localIdentity->nodeId, $this, $control));
        if ($this->placement !== null) {
            $nodeId = $this->localIdentity->nodeId;
            $state = new NodeDrainState($nodeId, Hilos::appClass()::AGENTS);
            $this->drainSource = new NodeDrainSource($nodeId, $state, $this->sessionResendWindowBytes, placement: $this->placement);
            $drains = new NodeDrainControl($nodeId, $control, $this, $state, $this->placement);
            $this->placement->bindNodeDrain($drains, $this->drainSource);
            $cluster->registerNodeDrainControl($drains);
        }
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

    /** @param ClientInterface $client Client vacating its exact server slot */
    public function removeClient(ClientInterface $client): void
    {
        if ($client instanceof PeerLink) {
            $slot = $this->peerSlots[$client] ?? null;
            $nodeId = $client->remoteIdentity()?->nodeId;
            if ($slot !== null && ($this->clients[$slot] ?? null) === $client && $nodeId !== null
                && ($this->activeLinks[$nodeId] ?? null) === $client) {
                $this->onWorkingFreezeWriterLost($client->nodeSession());
                ++$this->protectedModeRouteRevision;
                unset($this->protectedModeNodeReports[$nodeId]);
                $this->nodeReportWake?->markReady();
            }
        }
        parent::removeClient($client);
    }

    /** @param PeerLink $link Exact link whose closing flag just made it ineligible */
    public function onLinkMarkedClosing(PeerLink $link): void
    {
        $nodeId = $link->remoteIdentity()?->nodeId;
        if ($nodeId !== null && ($this->activeLinks[$nodeId] ?? null) === $link) {
            if ($link->remoteIdentity()?->role === NodeRole::Master) {
                $this->coordinator?->noteWorkingLinkClosing();
            }
            $this->onWorkingFreezeWriterLost($link->nodeSession());
            ++$this->protectedModeRouteRevision;
            $this->nodeReportWake?->markReady();
        }
        if ($nodeId !== null) {
            ($this->candidateLinks[$nodeId] ?? null)?->wakeResumeAfter($link);
        }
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

        return new PeerNodeEntry($entry->nodeId, $name, $role, $entry->capabilities, $entry->address, $entry->start);
    }

    /** @return ?MembershipVoting The local voting fact advertised on every link */
    public function localVoting(): ?MembershipVoting
    {
        $conflict = $this->coordinator?->voterSetConflicted()
            ?? $this->membershipTopic->localVoting()?->state === MembershipVoting::STATE_CONFLICT;
        return $this->localVoterSet === null ? null : MembershipVoting::fromLocal($this->localVoterSet, $this->initialVoters, $conflict);
    }

    /**
     * Folds observations from accepted working links before their pairs may count.
     *
     * @internal
     * @param ?Closure(string, string, Closure): mixed $run Replacement filesystem operation runner for tests
     * @throws NativeInvalidArgumentException When an observation cannot form a consistent snapshot
     * @throws HilosException When leadership, quorum or the voting fact cannot be published
     * @throws RandomException When a publication ends a peer session and entropy is unavailable
     */
    public function reconcileVoterSet(?Closure $run = null): void
    {
        if ($this->peerOwnersRetired || $this->preparingShutdown || $this->coordinator === null || $this->coordinator->voterSetFailed()) {
            return;
        }

        $peers = [];
        $knownTerm = 0;
        foreach ($this->sessions as $held) {
            $writer = $this->consensusWriter($held);
            if ($writer === null) {
                continue;
            }
            $knownTerm = max($knownTerm, $writer->remoteKnownTerm());
            $handshake = $this->peerHandshakeVoting($held);
            if ($handshake !== null) {
                $peers[$held->nodeId][] = $handshake;
            }
            $membership = $this->peerMembershipVoting($held);
            if ($membership !== null) {
                $peers[$held->nodeId][] = $membership;
            }
        }
        $this->coordinator->reconcileVoterSet($peers, $knownTerm, $this->publishLocalVoting(...), $run);
    }

    /**
     * @param PeerNodeSession $held Session whose direct voting observations may be used
     * @return ?PeerLink Accepted current writer while the membership stream is continuous
     */
    private function consensusWriter(PeerNodeSession $held): ?PeerLink
    {
        $writer = $held->writer();
        $slot = $writer === null ? null : ($this->peerSlots[$writer] ?? null);
        return $slot !== null && ($this->activeLinks[$held->nodeId] ?? null) === $writer && $this->isCurrentClient($slot, $writer)
            && !$held->announcedLeave && $this->isCurrentPeerSession($held, $writer)
            && !$this->membershipTopic->copyFor($held)?->hasMembershipGapFor($held) ? $writer : null;
    }

    /**
     * @internal Publish after a successful local voter-set save or when a local conflict is established.
     * @param bool $conflict Whether a conflict blocks local participation
     * @throws ClusterException When the voting fact cannot be published
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    public function publishLocalVoting(bool $conflict = false): void
    {
        if ($this->localVoterSet !== null && $this->hasPeerParticipation()) {
            $this->membershipTopic->publishVoting(MembershipVoting::fromLocal($this->localVoterSet, $this->initialVoters, $conflict));
        }
    }

    /**
     * @internal Resume can announce a record ahead of the membership messages still to be replayed.
     * @param PeerNodeSession $held Generation whose handshake was accepted
     * @return ?MembershipVoting Accepted handshake fact while the generation has no known membership gap
     */
    public function peerHandshakeVoting(PeerNodeSession $held): ?MembershipVoting
    {
        $copy = $this->membershipTopic->copyFor($held);
        return $copy === null || $copy->hasMembershipGapFor($held) ? null : $held->handshakeVoting;
    }

    /**
     * @internal Read this separately from the handshake so reconciliation sees both records on resume.
     * @param PeerNodeSession $held Generation supplying its own complete or updated fact
     * @return ?MembershipVoting Latest contiguous membership fact for that generation
     */
    public function peerMembershipVoting(PeerNodeSession $held): ?MembershipVoting
    {
        $copy = $this->membershipTopic->copyFor($held);
        $picture = $copy?->isFreshFor($held) === true ? $copy->picture : null;
        return $picture instanceof MembershipPicture ? $picture->voting : null;
    }

    /** @return ?VoterSetRecord The worker's current leader's own saved record */
    public function leaderVoterRecord(): ?VoterSetRecord
    {
        $leader = $this->membershipLeadership?->leaderId();
        $held = $leader === null ? null : ($this->sessions[$leader] ?? null);
        return $held === null || $this->consensusWriter($held) === null ? null : $this->membershipTopic->leaderVoterRecord($held);
    }

    /** @return string Start announced by every handshake from this master process */
    public function localStart(): string
    {
        return $this->localStart;
    }

    /** @return int Resend window applied to sessions created by this server */
    public function sessionResendWindowBytes(): int
    {
        return $this->sessionResendWindowBytes;
    }

    /**
     * Reads the term when forming a hello or welcome.
     *
     * @return int Highest term known to local consensus, membership leadership or placement
     */
    public function localKnownTerm(): int
    {
        return max($this->coordinator?->voterSetTermFloor() ?? 0, $this->placement?->highestKnownTerm() ?? 0,
            $this->membershipLeadership?->term() ?? 0);
    }

    /**
     * Services legacy link timers, then only ready consensus work; dials have their own cues.
     *
     * The coordinator dispatches after the links are serviced so any request-vote,
     * vote-reply, or heartbeat that arrived this iteration is already folded in
     * before its ready role duty runs. Registry mutations have already updated quorum.
     *
     * @throws RandomException When a link or live outcome callback encounters an entropy refusal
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
            if ($this->dialLoop === null) {
                $this->requests->advanceDeadlines();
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
        if (!$this->hasConsensusParticipation()) {
            return;
        }
        try {
            $this->reconcilePlacementEventLoop();
            if ($this->placement?->hasReadyWork()) {
                $this->runPlacementDuty($this->placement->dispatchReady(...));
            }
        } catch (Throwable $failure) {
            $this->placement?->detachEventLoop();
            throw $failure;
        }
        if (!$this->hasConsensusParticipation()) {
            return;
        }
        // A leader that has just told its masters it leads orders them here.
        Hilos::$cluster?->placementModeControl()?->restoreLostModes();
        $now = microtime(true);
        if ($this->protectedMode instanceof ProtectedModeSyncScheduler && $this->protectedMode->hasSlaveSyncReadyWork()) {
            $this->protectedMode->dispatchSlaveSyncReady(budget: $this->freezeTopic->syncBudget());
        }
        try {
            $this->tickProtectedModeNodeReports($now);
        } catch (JsonException $failure) {
            throw new PeerTransportException('Could not encode the local protected-mode report', previous: $failure);
        } catch (LogicException $failure) {
            throw new FrameworkLogicException($failure->getMessage(), previous: $failure);
        }
    }

    /** @param Closure(): void $operation Native placement work or its synchronous manual counterpart */
    private function runPlacementDuty(Closure $operation): void
    {
        if ($this->dialLoop === null || $this->placementDuty === null) {
            $operation();
            return;
        }
        ($this->placementDuty)($operation);
    }

    /**
     * Announces a planned graceful-leave before the transport begins shutting down.
     *
     * Publishes a membership departure so peers can tell an orderly departure
     * (announced) from a crash (silence) and skip the failover panic. A leaving leader
     * names as the successor the most-recently-heard online voter of those that confirmed its
     * record, or of all when none did. The successor campaigns at once
     * on receipt (raft TimeoutNow-style); the frame is fire-and-forget and the ordinary
     * HIL-339 election remains the fallback. Intake closes before the announcement.
     *
     * The node is already leaving. A failed publication, including an entropy refusal, is logged before shutdown continues.
     */
    public function prepareShutdown(): void
    {
        parent::prepareShutdown();
        $this->closeNodeReportWake();
        $this->nodeReportPreparation = null;
        $this->nodeReportFanout = null;
        $this->clearNodeReportProjection();
        $this->directLiftNotice = null;
        $this->nodeReportPreparingBasis = null;
        $this->nodeReportWire = null;
        if ($this->protectedMode instanceof ProtectedModeSyncScheduler) {
            $this->protectedMode->prepareSlaveSyncShutdown();
        }
        $this->placement?->refusePlacementAskers();
        $successor = $this->coordinator?->amLeader() ? $this->pickDesignatedSuccessor() : null;
        try {
            $this->membershipTopic->publishLeaving($successor);
            Logger::info("Announced graceful leave for node {$this->localIdentity->nodeId}"
                . ($successor !== null ? " with designated successor {$successor}" : ''));
        } catch (ClusterException | RandomException $failure) {
            Logger::warning("Could not announce graceful leave: {$failure->getMessage()}");
        }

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
            $writer = $held->writer();
            if ($writer === null) {
                continue;
            }
            if (($this->isCurrentPeerSession($held) && $held->hasKnownActionRefusal()) || $held->hasKnownUploadRefusal()
                || ($held->rtSyncStream?->hasPendingAnswer() && $writer->hasRtWriteSlot())
                || ($held->leavingPosition !== null
                    && ($held->leavingPosition === 0 || $held->session->admittedThrough() < $held->leavingPosition))) {
                return false;
            }
        }
        return !$this->freezeTopic->hasDelivery()
            && !($this->protectedMode instanceof ProtectedModeSyncScheduler && $this->protectedMode->hasSlaveSyncDiagnosticWork())
            && !$this->requests->hasPending() && !$this->sessionOutcomes->hasPending()
            && !array_any($this->clients, static fn(PeerLink $link): bool => $link->hasPendingWrite());
    }

    /**
     * Picks the successor a leaving leader designates: the most-recently-heard online
     * master peer with a vote, excluding self, first among those that confirmed the leader's record.
     *
     * Voters refuse a candidate whose record is older than theirs, so a master known to hold the
     * current one comes before a fresher link. Among equals the freshest peer is the most likely to be
     * reachable. A master without a vote never campaigns, so naming it would only lose the fast hand-over.
     * Returns null when no other online master with a vote is known, leaving the ordinary
     * election as the sole path to a new leader.
     *
     * @return ?string Successor node id, or null when no online master peer with a vote is known
     */
    private function pickDesignatedSuccessor(): ?string
    {
        $registry = $this->registry();
        if ($registry === null) {
            return null;
        }

        $confirmed = $this->coordinator?->confirmedVoterIds() ?? [];
        $best = null;
        $bestConfirmed = false;
        foreach ($registry->snapshot() as $node) {
            if (!$node->online || $node->role !== NodeRole::Master || $node->nodeId === $this->localIdentity->nodeId) {
                continue;
            }

            if ($this->coordinator !== null && !$this->coordinator->isVoter($node->nodeId)) {
                continue;
            }

            $nodeConfirmed = in_array($node->nodeId, $confirmed, true);
            if ($best === null || [$nodeConfirmed, $node->lastSeen] > [$bestConfirmed, $best->lastSeen]) {
                $best = $node;
                $bestConfirmed = $nodeConfirmed;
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
     * @throws RandomException When cleanup of a closing peer cannot obtain entropy
     */
    public function stop(): void
    {
        $this->peerOwnersRetired = true;
        foreach ($this->pageRelays as $relay) {
            $relay->opening->release();
        }
        $this->closeNodeReportWake();
        $this->freezeTopic->retireDelivery();
        $this->sessionOutcomes->retire();
        $this->requests->bind(null);
        $this->signalDeadlines->bind(null);
        $this->rtSnapshotDeadlines->bind(null);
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
                self::dropClientAfterIo($this, $client);
            } catch (RandomException $fatal) {
                if (!$failure instanceof RandomException) {
                    $failure = $fatal;
                }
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
        $this->freezeTopic->retireDelivery();
        $this->requests->bind(null);
        foreach ([$this->readerSessions, $this->sessions] as $sessions) {
            foreach ($sessions as $session) {
                $this->requests->end($session, $session->session->writtenThrough());
            }
        }
        $failure = null;
        foreach ([
            $this->requests->retire(...),
            $this->sessionOutcomes->retire(...),
            $this->signalDeadlines->retire(...),
            $this->rtSnapshotDeadlines->retire(...),
            $this->retirePeerSessions(...),
            fn () => $this->placement?->retireStopOrders(terminal: true),
            $this->sessionOutcomes->finish(...),
            fn () => $this->peerCleanup->finish($this->uploadMemory === null ? null : $this->uploadMemory->settlePeerTransfers(...)),
        ] as $finish) {
            try {
                $finish();
            } catch (Throwable $raised) {
                $failure ??= $raised;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** @throws Throwable First failed session release after retiring the remaining sessions */
    private function retirePeerSessions(): void
    {
        $failure = null;
        foreach ([$this->readerSessions, $this->sessions] as $sessions) {
            foreach ($sessions as $session) {
                $this->retireConnectionsTopic($session);
                $this->retireRtClaimsTopic($session);
                $this->retireRtClaimRefusalsTopic($session);
                $this->probeHostedGate?->retire($session);
                $this->probePageGate?->retireSession($session);
                try {
                    $session->retirePlacementTopics();
                } catch (Throwable $raised) {
                    $failure ??= $raised;
                }
                try {
                    $session->retire();
                } catch (Throwable $raised) {
                    $failure ??= $raised;
                }
                try {
                    $this->uploadMemory?->onPeerClosed($session);
                } catch (RandomException $fatal) {
                    if (!$failure instanceof RandomException) {
                        $failure = $fatal;
                    }
                } catch (Throwable $raised) {
                    $failure ??= $raised;
                }
            }
        }
        $this->sessions = [];
        $this->sessionsBySlot = [];
        $this->rtClaimRefusalsTopics = [];
        $this->appliedRtClaimRefusals = null;
        $this->localRtClaimRefusalVersion = null;
        $this->retiredPeerStarts = [];
        $this->sessionIndex = null;
        $this->sessionSlots = null;
        $this->freezeRouteCohort = null;
        $this->readerSessions = [];
        $this->waitingForReaders = [];
        $this->candidateLinks = [];
        $this->activeLinks = [];
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** Terminal entrance retirement also cancels dial watches before closing their raw sockets. */
    public function closeListener(): void
    {
        $this->peerOwnersRetired = true;
        $this->freezeTopic->retireDelivery();
        $this->sessionOutcomes->retire();
        $this->requests->bind(null);
        $this->signalDeadlines->bind(null);
        $this->rtSnapshotDeadlines->bind(null);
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

    /** @param FreezeDispatchBudget $budget Shared allowance for this master's freeze work */
    public function shareFreezeWorkBudget(FreezeDispatchBudget $budget): void
    {
        $this->freezeTopic->shareWorkBudget($budget);
    }

    /** @param ?WorkerCircleWork $work Master owner of the ordinary RT capacity wake */
    public function shareFreezeRtWork(?WorkerCircleWork $work): void
    {
        if ($this->freezeRtWork !== $work) {
            $this->clearNodeReportProjection();
        }
        $this->freezeRtWork = $work;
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
        foreach ($this->pageRelays as $relay) {
            $relay->bind($loop);
        }
        $this->probeSignalGate?->bind($loop);
        $this->probeHostedGate?->bind($loop);
        $this->probeMcpGate?->bind($loop);
        $this->probePageGate?->bind($loop);
        $this->peerCleanup->bind($loop);
        $this->freezeTopic->bindDeliveryLoop($loop);
        $this->nodeReportWake = $loop->createReadyWork(static function (): void {});
        if ($this->directLiftNotice !== null) {
            $this->nodeReportWake->markReady();
        }
        $this->sessionOutcomes->bind($loop);
        $this->requests->bind($loop);
        $this->signalDeadlines->bind($loop);
        $this->rtSnapshotDeadlines->bind($loop);
        foreach ($this->sessions as $held) {
            $held->bindPlacementTopics($loop);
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
        foreach ($this->pageRelays as $relay) {
            $relay->detach();
        }
        $this->probeSignalGate?->bind(null);
        $this->probeHostedGate?->bind(null);
        $this->probeMcpGate?->bind(null);
        $this->probePageGate?->bind(null);
        $this->releaseDisconnectTimers(keepDeadline: true);
        foreach ($this->sessions as $held) {
            $held->bindPlacementTopics(null);
        }
        $this->sessionOutcomes->bind(null);
        $this->requests->bind(null);
        $this->signalDeadlines->bind(null);
        $this->rtSnapshotDeadlines->bind(null);
        $this->boundCoordinator?->detachEventLoop();
        $this->boundCoordinator = null;
        $this->boundPlacement?->detachEventLoop();
        $this->boundPlacement = null;
        if ($this->protectedMode instanceof ProtectedModeSyncScheduler) {
            $this->protectedMode->detachSlaveSyncEventLoop();
        }
        $this->releaseDialWork();
        $this->peerCleanup->bind(null);
        $this->freezeTopic->bindDeliveryLoop(null);
        $this->clearNodeReportProjection();
        $this->closeNodeReportWake();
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

    /** @return ?ClusterPlacement Source for page mirror facts on a socket master */
    public function pageMirrorPlacement(): ?ClusterPlacement
    {
        return $this->localIdentity->role === NodeRole::Master ? $this->placement : null;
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
        if (!$this->hasConsensusParticipation()) {
            $this->boundPlacement?->detachEventLoop();
            return;
        }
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

    /** Releases probe holds, disconnected session timers and dial cues before closing pending sockets. */
    private function closePeerWaits(): void
    {
        $this->probeSignalGate?->bind(null);
        $this->probeHostedGate?->bind(null);
        $this->probeMcpGate?->bind(null);
        $this->probePageGate?->bind(null);
        $this->releaseDisconnectTimers(keepDeadline: false);
        $failure = null;
        try {
            $this->releaseDialWork(closeSockets: true);
        } catch (Throwable $raised) {
            $failure = $raised;
        }
        try {
            if ($this->peerOwnersRetired && $this->protectedMode instanceof ProtectedModeSyncScheduler) {
                $this->protectedMode->retireSlaveSync();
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
     * @throws PeerTransportException When the placement snapshot metadata is invalid
     * @throws EnvException When the leadership configuration is invalid
     * @throws HilosException When adopting a term or handling a quorum change fails
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     * @throws NativeInvalidArgumentException When the observed voter facts cannot form a snapshot
     */
    public function onHandshakeComplete(PeerLink $link, NodeIdentity $remote): void
    {
        $held = $link->nodeSession();
        if ($held !== null && !$this->isCurrentPeerSession($held, $link)) {
            return;
        }
        $this->installWorkingLink($remote->nodeId, $link);
        $this->reconcileVoterSet();
        if ($held !== null && !$this->isCurrentPeerSession($held, $link)) {
            return;
        }
        $this->wakeNodeDials($remote->nodeId);
        if ($this->protectedMode instanceof ProtectedModeSyncScheduler) {
            $this->protectedMode->noteSlaveSyncChanged();
            if ($held !== null && !$this->isCurrentPeerSession($held, $link)) {
                return;
            }
        }
        $this->uploadMemory?->onPeerChanged();
        $this->completeHandshake($link, $remote, $held);
    }

    /**
     * Completes membership registration and the hand-over for an installed link.
     * A live replacement can repair its link-bound reports even while registration is unavailable.
     *
     * @param PeerLink $link Installed link
     * @param NodeIdentity $remote Certified peer identity
     * @param ?PeerNodeSession $held Exact generation, or null for a direct handshake callback
     * @param bool $replacingWriter Whether recovering another writer of this session
     * @param bool $restoringLeave Whether the exact session returns after announcing its departure
     * @throws PeerTransportException When placement or protected mode has invalid snapshot metadata
     * @throws EnvException When the leadership configuration is invalid
     * @throws HilosException When term, membership or a join observer fails
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When the executor cannot arm the stop deadline
     */
    private function completeHandshake(
        PeerLink $link,
        NodeIdentity $remote,
        ?PeerNodeSession $held,
        bool $replacingWriter = false,
        bool $restoringLeave = false,
    ): void {
        if ($held !== null && !$this->isCurrentPeerSession($held, $link)) {
            return;
        }
        $leaveCount = $held?->announcedLeaves;
        if ($restoringLeave && $held !== null) {
            $held->announcedLeave = false;
            $this->hostedStopPlacement?->noteHostedHolderChange($held->nodeId);
        }
        $registry = $this->registry();
        $isCurrentReturn = fn (): bool => $held !== null && $this->hasPeerParticipation()
            && $this->isCurrentPeerSession($held) && !$held->announcedLeave && $held->announcedLeaves === $leaveCount;
        if ($restoringLeave && !$isCurrentReturn()) {
            return;
        }
        if ($registry === null) {
            $duties = [];
            if ($restoringLeave && $held !== null) {
                $duties[] = $this->reconcileVoterSet(...);
                $duties[] = fn () => $this->queueSourceInterest($held, null, $leaveCount);
            }
            $duties[] = function () use ($link, $remote, $held, $replacingWriter, $restoringLeave, $isCurrentReturn): void {
                if ($replacingWriter) {
                    $this->handOverPeerState($link, $remote, $held, full: false, canContinue: $restoringLeave ? $isCurrentReturn : null);
                } elseif ($held !== null && !$this->sourceInterestTopic->serves($held)) {
                    $this->startSourceInterestTopic($held);
                }
            };
            $this->runMembershipDuties(fn (): bool => !$restoringLeave || $isCurrentReturn(), $duties, $restoringLeave);
            return;
        }

        $now = microtime(true);
        $changed = $registry->merge($remote, true, $now, $held?->remoteStart ?? $link->remoteStart());
        $this->clearHandshakeRefusal($remote->nodeId);
        $placementDuties = $restoringLeave ? [] : null;
        if ($held !== null) {
            $this->alignPlacementStatement($held, $placementDuties);
        }
        // A return belongs to the session and its accepted row even when the writer that restored them is cut.
        $online = $held === null ? null : $registry->node($remote->nodeId);
        $online = $online?->online === true ? $online : null;
        $canCompleteJoin = fn (): bool => $held === null || ($this->isCurrentMembershipObservation($held, $registry, $online)
            && (!$restoringLeave || ($online?->start === $held->remoteStart && $isCurrentReturn())));
        $duties = [];
        if ($restoringLeave) {
            $duties[] = $this->reconcileVoterSet(...);
            if ($changed) {
                $duties[] = fn () => $this->coordinator?->noteMembershipChanged();
            }
        }
        $duties = [...$duties, ...($placementDuties ?? [])];
        if ($restoringLeave && $held !== null) {
            $duties[] = fn () => $this->queueSourceInterest($held, null, $leaveCount);
            $duties[] = function () use ($held): void {
                $copy = $this->connectionsCopies[$held] ?? null;
                if ($copy?->fresh && $copy->picture instanceof ConnectionsPicture) {
                    Hilos::$cluster?->clientConnections()?->applySnapshot($held->nodeId, $copy->picture->acceptKeys);
                }
            };
        }
        if ($changed) {
            if (!$restoringLeave) {
                $duties[] = fn () => $this->coordinator?->noteMembershipChanged();
            }
            $duties[] = fn () => $this->reconcilePeerDial(ClusterNode::fromIdentity($remote, true, $now));
        }

        $handover = [];
        $returnGuard = $restoringLeave ? $canCompleteJoin : null;
        if ($restoringLeave && $held !== null) {
            $handover[] = function () use ($held): void {
                $copy = $this->rtClaimsCopies[$held] ?? null;
                if ($copy?->fresh) {
                    $this->applyRtClaimsObservation($held, $copy);
                }
            };
            $handover[] = fn () => $this->restoreRtClaimRefusalOrders($held);
        }
        if ($held !== null) {
            $handover[] = fn () => $this->startPlacementSubscriptions($held, $returnGuard);
        }
        if ($changed) {
            $handover[] = static fn () => Logger::info("Peer joined: {$remote->nodeId} role={$remote->role->value}");
            $handover[] = fn () => $this->notifyJoined($remote, $now);
        }
        if ($held !== null && $this->hostedStopPlacement !== null) {
            $handover[] = function () use ($held, $restoringLeave, $canCompleteJoin): void {
                if (!$restoringLeave) {
                    $this->hostedStopPlacement->replayHostedStops($held, $this->hostedRefusalStopRoute($held));
                    return;
                }
                $this->runPlacementDuty(function () use ($held, $canCompleteJoin): void {
                    if ($canCompleteJoin()
                        && ($picture = $this->freshPlacementTopicPicture($held, PeerTopicName::HostedAgents)) instanceof HostedAgentsPicture) {
                        $this->hostedStopPlacement->observeHostedAgents($held, $picture, null, restored: true);
                    }
                });
            };
        }
        $handover[] = fn () => $this->handOverPeerState($link, $remote, $held, full: true, canContinue: $returnGuard);
        if ($restoringLeave) {
            $this->runMembershipDuties($canCompleteJoin, [...$duties, ...$handover], finishAfterFailure: true);
        } else {
            $this->runMembershipDuties($canCompleteJoin, $duties, finishAfterFailure: false);
            $this->runMembershipDuties(
                fn (): bool => $this->hasPeerParticipation() && $canCompleteJoin(),
                $handover,
                finishAfterFailure: false,
            );
        }
    }

    /**
     * @param Closure(): bool $isCurrent Whether the session still owns the transition
     * @param list<Closure(): void> $duties Observers and local work, in delivery order
     * @param bool $finishAfterFailure Whether current independent duties are owed after an ordinary failure
     * @throws Throwable The first ordinary failure or the fatal entropy refusal
     */
    private function runMembershipDuties(Closure $isCurrent, array $duties, bool $finishAfterFailure): void
    {
        $failure = null;
        foreach ($duties as $duty) {
            if (!$isCurrent()) {
                break;
            }
            try {
                $duty();
            } catch (RandomException $fatal) {
                throw $fatal;
            } catch (Throwable $raised) {
                if (!$finishAfterFailure) {
                    throw $raised;
                }
                $failure ??= $raised;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** @param string $nodeId Node whose handshake succeeded, which makes an earlier refusal stale */
    private function clearHandshakeRefusal(string $nodeId): void
    {
        unset($this->handshakeRefusals[$nodeId]);
    }

    /**
     * Starts the source topic once and recovers link-bound page and protected mode state.
     * Only the full path can settle the exact session's database re-read.
     *
     * @param PeerLink $link Writer receiving the transfers
     * @param NodeIdentity $remote Certified peer identity
     * @param ?PeerNodeSession $held Exact generation, or null for a direct handshake callback
     * @param bool $full Whether registration and placement preceded the transfers
     * @param ?Closure(): bool $canContinue Guard of the exact membership return, when applicable
     * @throws PeerTransportException When the protected mode snapshot is invalid
     * @throws EnvException When the leadership or timeout configuration is invalid
     */
    private function handOverPeerState(
        PeerLink $link, NodeIdentity $remote, ?PeerNodeSession $held, bool $full, ?Closure $canContinue = null,
    ): void {
        $isCurrent = fn (): bool => ($held === null || $this->isCurrentPeerSession($held, $link)) && ($canContinue === null || $canContinue());
        if (!$isCurrent()) {
            return;
        }
        if (!$full) {
            Hilos::$cluster?->clientSignalSink()?->recoverPeerPageHandoffs($remote->nodeId);
            if (!$isCurrent()) {
                return;
            }
        }
        if ($held !== null && !$this->sourceInterestTopic->serves($held)) {
            $this->startSourceInterestTopic($held);
            if (!$isCurrent()) {
                // A replacement may have completed activation while the same snapshot was being admitted.
                if (!$held->owesDbReRead() && ($canContinue === null || $canContinue())) {
                    $this->startSourceInterestQuery($held);
                }
                return;
            }
        }

        if ($full) {
            // The router row thaws here. Replica marks stay until their own confirmation.
            Hilos::$cluster?->rtSyncSink()?->noteNodeReachable($remote->nodeId);
            if (!$isCurrent()) {
                return;
            }
        }
        if ($held !== null && ($full || !$held->owesDbReRead())) {
            $this->startSourceInterestQuery($held);
            if (!$isCurrent()) {
                return;
            }
        }
        if (!$full) {
            return;
        }
        Hilos::$cluster?->clientSignalSink()?->recoverPeerPageHandoffs($remote->nodeId);
        if ($held !== null && $isCurrent() && $held->owesDbReRead()) {
            $this->finishFirstHandOver($held, $link);
        }
    }

    /**
     * Records the peer's node id on the seed dial that owns this link, if any.
     *
     * The certified result also gives other TLS-ready dials a chance to offer their hello.
     * A kept candidate can still hold them until it finishes activation.
     *
     * @param PeerLink $link Link that just handshaked
     * @param string $nodeId Remote node id learned from the handshake
     */
    public function stampDialRemote(PeerLink $link, string $nodeId): void
    {
        $dial = $this->dialForLink($link);
        $previousNodeId = $dial?->remoteNodeId;
        if ($dial !== null) {
            $dial->remoteNodeId = $nodeId;
            // The target took this node's handshake to the end: a series of closes before
            // welcome, if one was running, is over.
            $dial->unwelcomedReported = false;
        }
        $this->wakeNodeDials($nodeId);
        if ($previousNodeId !== null && $previousNodeId !== $nodeId) {
            $this->wakeNodeDials($previousNodeId);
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
     * Serializes claims to a held session after TLS identifies late seed dials.
     *
     * @param PeerLink $link TLS-ready dial about to build hello
     * @param string $nodeId Known or certified target of the dial
     * @return bool Whether another outgoing handshake must settle before this one advertises the session
     */
    public function shouldWaitToClaimSession(PeerLink $link, string $nodeId): bool
    {
        if (!isset($this->sessions[$nodeId])) {
            return false;
        }

        $candidate = $this->candidateLinks[$nodeId] ?? null;
        if ($candidate !== null && $candidate !== $link && $candidate->isDialer() && !$candidate->shouldClose()) {
            return true;
        }
        foreach ($this->getClients() as $client) {
            if ($client instanceof PeerLink && $client !== $link && $client->hasHelloInFlight() && $this->dialedNodeId($client) === $nodeId) {
                return true;
            }
        }

        return false;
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
     * @internal Called after a bounded read and the accepting link's certificate, marker and limit checks.
     * @param PeerLink $link Acceptor retaining the hello's read time through the resume exchange
     * @param PeerHelloDTO $hello Hello whose claim supplies an input observation
     * @return ?PeerNodeSession Exact generation the hello can resume, if any
     */
    public function observeResumeHello(PeerLink $link, PeerHelloDTO $hello): ?PeerNodeSession
    {
        $held = $this->sessions[$hello->nodeId] ?? null;
        $claim = $hello->session;
        if ($this->peerOwnersRetired || $claim === null || !self::canResumeSession($held, $hello->start, $claim->id, $claim->receivedThrough)) {
            return null;
        }

        $held->pendingHelloReadTimes ??= new WeakMap();
        $held->pendingHelloReadTimes[$link] = $link->lastHeardAt();
        return $held;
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
        if ($claimed?->id === $offer->id && self::canResumeSession($held, $remoteStart, $offer->id, $offer->receivedThrough)) {
            return PeerSessionPlan::resume($offer->id, $offer->receivedThrough);
        }
        if ($offer->receivedThrough === 0 && $offer->id !== $claimed?->id && $offer->id !== $held?->id) {
            return PeerSessionPlan::fresh($offer->id);
        }
        throw new PeerTransportException("Invalid peer session offer from {$nodeId}");
    }

    /**
     * Reserves the certified candidate slot before application traffic. A different start can take the slot
     * from a candidate of the held session before the direction tie-break.
     *
     * @param PeerLink $link Candidate connection
     * @param NodeIdentity $remote Identity certified by the peer transport
     * @throws PeerTransportException When the start was retired, the slot is held by a preferred candidate or admission has stopped
     * @throws EventLoopException When the superseded candidate's silence deadline cannot be armed
     */
    public function registerCandidate(PeerLink $link, NodeIdentity $remote): void
    {
        if (!$this->hasPeerParticipation()) {
            throw new PeerTransportException('Peer activation has stopped');
        }

        if ($this->peerOwnersRetired) {
            throw new PeerTransportException('Cannot register a candidate after peer shutdown');
        }
        $candidateStart = $link->remoteStart();
        if ($candidateStart !== null && isset($this->retiredPeerStarts[$remote->nodeId][$candidateStart])) {
            throw new PeerTransportException("Peer start already retired for {$remote->nodeId}");
        }
        $existing = $this->candidateLinks[$remote->nodeId] ?? null;
        if ($existing !== null && $existing !== $link) {
            $held = $this->sessions[$remote->nodeId] ?? null;
            $existingStart = $existing->remoteStart();
            $replacesHeldStart = $held !== null && $existingStart === $held->remoteStart
                && $candidateStart !== null && $candidateStart !== $existingStart;
            $dialedWins = PeerProtocol::dialedLinkWinsTieBreak($this->localIdentity->nodeId, $remote->nodeId);
            if (!$replacesHeldStart && ($existing->isDialer() === $dialedWins || $link->isDialer() !== $dialedWins)) {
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
     * The candidate can continue when its session plan still applies and it wins the local tie-break
     * ({@see self::candidateGivesWay()}). Check this again before accepting a resume confirmation.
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
     * @internal Called only after revalidating the confirming candidate's session plan.
     * @param string $nodeId Certified peer
     * @return ?PeerLink Writer the peer can still be using while the decision is in flight
     */
    public function resumeFallbackFor(string $nodeId): ?PeerLink
    {
        return ($this->sessions[$nodeId] ?? null)?->writer();
    }

    /**
     * Judges the candidate against the links that stand to the same start of the peer - the working link and another
     * live candidate - and against this node's own dial. Against a link of the other dialer, the one dialed by the
     * smaller node id wins ({@see PeerProtocol::dialedLinkWinsTieBreak()}); a candidate dialed by the larger id also
     * gives way to a dial of this node's own to the peer in progress, dialed by the smaller id. Against a link of the
     * same dialer, the candidate wins only by resuming their session. A late seed with a live session claim waits
     * for the preceding outgoing handshake after TLS identifies the peer. Two first-contact hellos can still meet;
     * the one that offers a fresh session against a standing link gives way. A kept welcome with a fresh session
     * against the dialing node's own working link is taken: the accepting node would have refused it had it still
     * held that link, so the link is lost and the new session ends the old one. A new peer start ends the previous
     * start's session. The dialing node applies the accepting node's rule to its own state.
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
        $link->activate($remote);
        if (!$this->applySession($link, $remote->nodeId, $start, $plan)) {
            $link->dropForEndedSession();
            return;
        }
        $held = $link->nodeSession();
        if ($held === null || !$this->isCurrentPeerSession($held, $link)) {
            return;
        }
        if (!$plan->resume) {
            $this->retireGroupOrdersForNewPublisher($held);
            $removed = $this->connectionsOrders->beginPublisher($held);
            $cancellations = $this->connectionsOrders->settleReplacedAdmissionRecipients($held);
            $this->publishConnectionsChange(new ConnectionsChange([], [], removeOrders: $cancellations, removeApplied: $removed));
            if (!$this->isCurrentPeerSession($held, $link)) {
                return;
            }
            $previous = $this->rtClaimRefusalsTopics[$held->nodeId] ?? null;
            if ($previous !== null && $previous[self::REFUSAL_START] !== $held->remoteStart) {
                unset($this->rtClaimRefusalsTopics[$held->nodeId]);
                Hilos::$cluster?->rtClaimSink()?->forgetRemoteRtClaims($held->nodeId, newStart: true);
            }
            // A state named after this server was built and before its start had nobody to announce it.
            $this->announceBrowserEntrance();
            $this->membershipTopic->subscribe($held);
            if (!$this->isCurrentPeerSession($held, $link)) {
                return;
            }
            $this->freezeBootstrap[$held] = false;
            $held->expectBootstrapFreeze();
            $this->freezeTopic->subscribe($held);
            if (!$this->isCurrentPeerSession($held, $link)) {
                return;
            }
        }
        if (isset($this->freezeBootstrap[$held])) {
            $this->freezeBootstrap[$held] = true;
            return;
        }
        if ($held->hasPendingBootstrapMembership()) {
            $this->freezeBootstrap[$held] = true;
            $this->queueBootstrapActivation($held);
            return;
        }
        $this->finishWorkingActivation($link, $remote, $held);
    }

    /**
     * @param PeerLink $link Current writer completing the hand-over
     * @param NodeIdentity $remote Certified remote identity
     * @param PeerNodeSession $held Session whose freeze snapshot has a position
     * @throws HilosException When a link, RT recovery or membership observer fails
     * @throws RandomException When a peer callback encounters an entropy refusal
     * @throws Throwable The original observer failure from an accepted return after an announced leave
     */
    private function finishWorkingActivation(PeerLink $link, NodeIdentity $remote, PeerNodeSession $held): void
    {
        $entry = PeerNodeEntry::fromIdentity($remote);
        // The first-hand Membership publication precedes the working-link callbacks.
        $this->membershipTopic->recordFirstHand($held, $entry);
        if ($this->isCurrentPeerSession($held, $link)) {
            $restoringLeave = $held->announcedLeave;
            $leaveCount = $held->announcedLeaves;
            try {
                $this->runMembershipDuties(
                    fn (): bool => $this->isCurrentPeerSession($held, $link) && $held->announcedLeaves === $leaveCount,
                    [
                        fn () => $held->duringWorkingActivation(
                            fn () => $this->handOverWorkingLink($link, $remote, $held, $entry),
                            $this->dialLoop !== null,
                        ),
                        function () use ($held): void {
                            if ($this->hasPeerParticipation() && !$held->announcedLeave) {
                                Hilos::$cluster?->nodeDrainControl()?->sourceChanged($held->nodeId);
                            }
                        },
                    ],
                    finishAfterFailure: $restoringLeave,
                );
            } catch (HilosException | RandomException $failure) {
                throw $failure;
            } catch (Throwable $failure) {
                if ($restoringLeave) {
                    throw $failure;
                }
                throw new PeerTransportException("Could not finish the hand-over to {$held->nodeId}", previous: $failure);
            }
        }
    }

    /**
     * @param PeerLink $link Current writer completing the hand-over
     * @param NodeIdentity $remote Certified remote identity
     * @param PeerNodeSession $held Exact session taking the working route
     * @param PeerNodeEntry $entry First-hand Membership observation before the hand-over
     * @throws Throwable The first ordinary failure or the first entropy refusal
     */
    private function handOverWorkingLink(PeerLink $link, NodeIdentity $remote, PeerNodeSession $held, PeerNodeEntry $entry): void
    {
        $old = $this->activeLinkToNode($remote->nodeId);
        // A writer that takes the session after the node announced its leave brings the node back on it.
        $restoringLeave = $held->announcedLeave;
        $leaveCount = $held->announcedLeaves;
        if (($this->candidateLinks[$remote->nodeId] ?? null) === $link) {
            unset($this->candidateLinks[$remote->nodeId]);
        }
        $this->installWorkingLink($remote->nodeId, $link);
        $dial = $this->dialForLink($link);
        if ($dial !== null) {
            $dial->linkActivated = true;
        }

        $failure = null;
        try {
            $this->reconcileVoterSet();
        } catch (Throwable $raised) {
            $failure = $raised;
        }
        $reconciliationFailed = $failure !== null;
        try {
            // Both writers belong to one session. Retiring the old writer does not depart the node.
            $old?->markReplaced(close: $link->isDialer());
        } catch (Throwable $raised) {
            if ($failure === null || ($raised instanceof RandomException && !$failure instanceof RandomException)) {
                $failure = $raised;
            }
        }
        if ($failure instanceof RandomException || ($reconciliationFailed && !$restoringLeave)) {
            throw $failure;
        }

        $duties = [
            $this->refreshMembershipLeadership(...),
            function () use ($held, $link): void {
                if (isset($this->connectionsTopicStarts[$held])) {
                    $this->startConnectionsTopic($held, $link);
                } elseif (($copy = $this->connectionsCopies[$held] ?? null) !== null) {
                    $this->queueConnectionsOrders($held, $copy, retry: true);
                }
            },
            fn () => $this->wakeNodeDials($remote->nodeId),
            fn () => $this->protectedMode?->onFreezeSessionReady($held),
        ];
        if ($old !== null) {
            $duties[] = fn () => $this->reconcilePeerDial(ClusterNode::fromIdentity($remote, true, microtime(true)));
        }
        $duties[] = fn () => $this->uploadMemory?->onPeerChanged();
        $duties[] = fn () => $this->startRtClaimsTopic($held);
        $duties[] = fn () => $this->startRtClaimRefusalsTopic($held);
        $duties[] = fn () => $this->finishWorkingLinkRegistration($link, $remote, $held, $entry, $old !== null, $restoringLeave);
        try {
            $this->runMembershipDuties(
                fn (): bool => $this->hasPeerParticipation()
                    && $this->isCurrentPeerSession($held, $link) && $held->announcedLeaves === $leaveCount,
                $duties,
                finishAfterFailure: $restoringLeave,
            );
        } catch (RandomException $fatal) {
            throw $fatal;
        } catch (Throwable $raised) {
            $failure ??= $raised;
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param PeerLink $link Installed writer completing registration
     * @param NodeIdentity $remote Certified remote identity
     * @param PeerNodeSession $held Exact session taking the working route
     * @param PeerNodeEntry $entry First-hand Membership observation
     * @param bool $replacingWriter Whether the previous writer was still active
     * @param bool $restoringLeave Whether this writer returns the session from an announced leave
     * @throws Throwable When the current session's registration or writer hand-over fails
     */
    private function finishWorkingLinkRegistration(
        PeerLink $link, NodeIdentity $remote, PeerNodeSession $held, PeerNodeEntry $entry, bool $replacingWriter, bool $restoringLeave,
    ): void {
        if (!$replacingWriter) {
            $this->completeHandshake($link, $remote, $held, restoringLeave: $restoringLeave);
            return;
        }

        Logger::info("Replaced duplicate peer link to {$remote->nodeId}");
        // An online row can belong to an earlier generation. The first full hand-over belongs to this session.
        if ($held->owesDbReRead() || $restoringLeave) {
            $this->completeHandshake($link, $remote, $held, replacingWriter: true, restoringLeave: $restoringLeave);
            return;
        }

        $registry = $this->registry();
        if ($registry !== null && $this->onlineNodeById($registry, $remote->nodeId) === null) {
            $this->completeHandshake($link, $remote, $held, replacingWriter: true);
            return;
        }
        $this->mergeEntry($held, $entry, $link);
        if ($registry !== null && $this->isCurrentPeerSession($held)) {
            $this->startPlacementSubscriptions($held);
        }
        $this->handOverPeerState($link, $remote, $held, full: false);
    }

    /**
     * All writer-bound hand-overs have returned. If the first picture is still in the source FIFO,
     * finish behind it. A cut leaves the debt for the next writer of this session.
     *
     * @param PeerNodeSession $held Exact session whose hand-over is ready to finish
     * @param PeerLink $link Writer that completed the other hand-overs
     */
    private function finishFirstHandOver(PeerNodeSession $held, PeerLink $link): void
    {
        if ($this->hasAdmittedSourceInterest($held)) {
            $this->reReadIfOwed($held, $link);
            return;
        }
        if (!isset($this->sourceInterestStarts[$held])) {
            return;
        }
        $server = WeakReference::create($this);
        $writer = WeakReference::create($link);
        $guard = $this->sourceInterestSessionGuard($held);
        $this->queueSourceInterestWork(static function () use ($server, $writer, $held, $guard): Generator {
            yield;
            $link = $writer->get();
            if ($link !== null && $guard()) {
                $server->get()?->reReadIfOwed($held, $link);
            }
        }, defer: true);
    }

    /**
     * @param PeerNodeSession $held Session owing its one database re-read
     * @param PeerLink $link Writer whose other hand-overs completed
     */
    private function reReadIfOwed(PeerNodeSession $held, PeerLink $link): void
    {
        if ($this->isCurrentPeerSession($held, $link) && $this->hasAdmittedSourceInterest($held) && $held->takeOwedDbReRead()) {
            Hilos::$cluster?->dbSyncSink()?->reReadOnNewSession($held->nodeId);
        }
    }

    /**
     * @param PeerLink $link Candidate awaiting the handshake decision or activation
     * @param string $nodeId Certified peer on the candidate
     * @return bool Whether the plan still names a live session and a possible receive position
     */
    private function canApplySession(PeerLink $link, string $nodeId): bool
    {
        $plan = $link->sessionPlan();
        $start = $link->remoteStart();
        if ($this->peerOwnersRetired || $plan === null || $start === null || $link->shouldClose()
            || ($this->candidateLinks[$nodeId] ?? null) !== $link) {
            return false;
        }
        $held = $this->sessionForAdmission($nodeId);
        if (!$plan->resume) {
            return $held?->id !== $plan->id;
        }
        return self::canResumeSession($held, $start, $plan->id, $plan->peerReceivedThrough);
    }

    /**
     * @param ?PeerNodeSession $held Current generation for the certified peer
     * @param string $remoteStart Peer master start
     * @param string $id Claimed session id
     * @param int $receivedThrough Claimed receive prefix
     * @return bool Whether the claim matches the generation and its handed prefix
     */
    private static function canResumeSession(?PeerNodeSession $held, string $remoteStart, string $id, int $receivedThrough): bool
    {
        return $held !== null && $held->id === $id && $held->remoteStart === $remoteStart
            && $receivedThrough <= $held->session->writtenThrough();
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
     * @throws PeerTransportException If a resume exceeds the handed prefix or changes the voter's file
     * @throws InvalidArgumentException If a buffered position cannot form a numbered envelope
     */
    private function applySession(PeerLink $link, string $nodeId, string $start, PeerSessionPlan $plan): bool
    {
        $held = $this->sessions[$nodeId] ?? null;
        if ($plan->resume && $held->handshakeVoting?->fileId !== $link->remoteVoting()?->fileId) {
            throw new PeerTransportException('Peer resume changed the voter file identity');
        }
        $this->hostedStopPlacement?->noteHostedHolderChange($nodeId);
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
            $slot,
            $this->sessionResendWindowBytes,
            $this->sessionAfterHoldLimitBytes,
        );
        $this->sessionsBySlot[$slot] = $session;
        $this->sessionSlots ??= new WeakMap();
        $this->sessionSlots[$session] = $slot;
        // All session readers include writerless slots. Only entry uses the writer revision as a cutoff.
        ($this->sessionIndex ??= new SignalHoldIndex())->add($slot, PHP_INT_MAX);
        $this->sessions[$nodeId] = $session;
        $this->readerSessions[$nodeId] = $session;
        $this->hostedStopPlacement?->openHostedStopSession($session);
        if (Hilos::$cluster?->clientConnections() !== null) {
            $this->connectionsTopicStarts[$session] = true;
        }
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
     * A handshake read or a sender can run ahead of the disconnect timer in the master's FIFO.
     * Whoever finds the window run out first - one of them, or the timer - ends the session here, and none of them ended it by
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
     * leave. The upload owner settles this generation's windows after departure. An interruption failure
     * is reported on the ended session, including when a route lookup discovers the end between writers.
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
        if ($reason === PeerSessionEndReason::NewStart) {
            $this->retiredPeerStarts[$ended->nodeId][$ended->remoteStart] = true;
        }
        $ended->pendingHelloReadTimes = null;
        $this->onWorkingFreezeWriterLost($ended);
        $ended->closeUploadStream();
        $failure = null;
        try {
            $this->finishSessionDeparture($slot, $ended, $reason, $leftover);
        } catch (Throwable $raised) {
            $failure = $raised;
        }
        try {
            $this->uploadMemory?->onPeerClosed($ended);
        } catch (RandomException $fatal) {
            throw $failure instanceof RandomException ? $failure : $fatal;
        } catch (Throwable $raised) {
            if (!$failure instanceof RandomException) {
                $this->reportSessionEndFailure($ended, $raised);
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param int $slot Index of the ending transport generation
     * @param PeerNodeSession $ended Session ending its streams, readers and membership
     * @param PeerSessionEndReason $reason Reason reported to the departure observers
     * @param PeerSessionRemainder $leftover Frames whose outcomes still need disposal
     * @throws RandomException When cleanup or departure cannot obtain entropy
     * @throws HilosException When membership or stream cleanup fails
     */
    private function finishSessionDeparture(int $slot, PeerNodeSession $ended, PeerSessionEndReason $reason, PeerSessionRemainder $leftover): void
    {
        $failure = null;
        $freezeFailure = null;
        $rtSync = Hilos::$cluster?->rtSyncSink();
        if (!$this->peerCleanup->terminal && $rtSync !== null && ($this->sessions[$ended->nodeId] ?? null) === $ended) {
            $at = microtime(true);
            $ended->noteRtReplicaLoss($at);
            try {
                $rtSync->freezeRtSessionReplicas($ended, $at);
            } catch (Throwable $raised) {
                if ($raised instanceof RandomException) {
                    $failure = $raised;
                } else {
                    $freezeFailure = $raised;
                }
            }
        }
        $leaderId = !$this->peerCleanup->terminal && $this->prepareRefusal !== null && count($leftover) > 0
            ? $this->leaderAtSessionEnd() : null;
        $this->membershipTopic->markStale($ended);
        $this->membershipTopic->publisher->unsubscribe($ended);
        $this->freezeTopic->markStale($ended);
        $this->freezeTopic->unsubscribe($ended);
        unset($this->positionedFreezeIntents[$ended], $this->freezeBootstrap[$ended]);
        $this->retireConnectionsTopic($ended);
        Hilos::$cluster?->clientSignalSink()?->retirePeerPageReturns($ended);
        $this->sourceInterestTopic->unsubscribe($ended);
        unset(
            $this->sourceInterestStarts[$ended], $this->sourceInterestCopies[$ended],
            $this->sourceInterestRtKeys[$ended], $this->sourceInterestQueries[$ended],
        );
        if (($this->sessions[$ended->nodeId] ?? null) === $ended) {
            $this->nodeReaderMap->release($ended->nodeId);
        }
        $this->retireRtClaimRefusalsTopic($ended);
        $this->retireRtClaimsTopic($ended);
        $this->hostedStopPlacement?->closeHostedSnapshotWait($ended);
        $this->probeHostedGate?->retire($ended);
        $this->probePageGate?->retireSession($ended);
        try {
            $ended->retirePlacementTopics();
        } catch (RandomException $raised) {
            $failure ??= $raised;
        } catch (Throwable $raised) {
            $this->reportSessionEndFailure($ended, $raised);
        }
        try {
            $this->refreshMembershipLeadership();
            $this->protectedMode?->onFreezeTopicChanged(revoked: true);
        } catch (Throwable $raised) {
            if ($failure === null || $raised instanceof RandomException) {
                $failure = $raised;
            }
        }
        $this->endedPeerSessions[$ended->nodeId] = self::peerSessionRow($ended, $reason);
        $ended->releaseDisconnectTimer();
        $this->requests->end($ended, $leftover->writtenThrough);
        $ended->releaseDeferredReplies();
        unset($this->sessionsBySlot[$slot]);
        unset($this->sessionSlots[$ended]);
        $this->sessionIndex?->remove($slot);
        if (($this->sessions[$ended->nodeId] ?? null) === $ended) {
            unset($this->sessions[$ended->nodeId]);
            // A detached session has no writer close to wake its pending hellos.
            $this->wakeNodeDials($ended->nodeId);
        }
        $this->reHydrateBarrier?->endReHydratePeerSession($ended, $reason);
        if ($this->peerCleanup->terminal) {
            // A writer's final offer can return after retiring its master. Only physical disposal survives.
            $leftover->discard();
        } else {
            $end = new PeerSessionEnd($ended->nodeId, $ended->id, $reason);
            $this->sessionOutcomes->enqueue($leftover->releaseOutcomes($end, $leaderId));
        }
        $unsent = $ended->takeUnsentTurns(
            $this->dialLoop === null || $this->peerCleanup->terminal ? null : $this->retireUnsentWindowTurns(...),
        );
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
        try {
            if (!$this->peerCleanup->terminal) {
                try {
                    $this->departNode($ended, $reason);
                } catch (RandomException $fatal) {
                    throw $fatal;
                } catch (Throwable $raised) {
                    $this->reportSessionEndFailure($ended, $raised);
                }
            }
        } finally {
            if ($this->peerCleanup->terminal) {
                $ended->endRtSnapshotRepairs();
            } elseif ($ended->rtReplicaLossAt === null || $ended->rtReplicasFrozen) {
                $this->queueSourceInterestWork($ended->endRtSnapshotRepairsDelivery(...), defer: true);
            }
        }
        if ($closeFailure !== null && !$failure instanceof RandomException) {
            $this->reportSessionEndFailure($ended, $closeFailure);
        }
        if ($freezeFailure !== null && !$failure instanceof RandomException) {
            $this->reportSessionEndFailure($ended, $freezeFailure);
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
     * Reports the session's failed answer wait, departure observer, upload cleanup or membership recipient's stream close
     * through the same sink as a failed restart cleanup. The failure is named by the session's node and addressed
     * as any peer connection of this server is.
     *
     * @param PeerNodeSession $ended Session whose cleanup raised
     * @param Throwable $failure Failure during cleanup of this generation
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
     * Binds the node's hosted facts after placement exists.
     *
     * @param ClusterPlacement $placement Owner of the local hosted picture
     * @param ?Closure(PeerNodeSession, ?HostedAgentsPicture, int): void $observe Optional observation sink
     * @param bool $rejoinStops Enable Stop replay and the hosted snapshot barrier
     * @return PeerPlacementTopic Publication port for local facts and retained recovery
     * @throws PeerTransportException When the hosted topic already has a binding
     */
    public function registerHostedAgentsTopic(ClusterPlacement $placement, ?Closure $observe = null, bool $rejoinStops = false): PeerPlacementTopic
    {
        $topic = $this->registerPlacementTopic(
            PeerTopicName::HostedAgents,
            $placement->hostedAgentsPicture(),
            function (
                PeerNodeSession $held, ?PeerTopicPicture $picture, int $version, ?PeerTopicChange $change = null,
                ?PeerTopicPicture $previous = null,
            ) use ($placement, $observe): void {
                $fresh = $held->placementTopic(PeerTopicName::HostedAgents)?->freshPicture();
                if ($picture !== $fresh || ($picture !== null && !$this->isCurrentPeerSession($held))) {
                    return;
                }
                $hosted = $picture instanceof HostedAgentsPicture ? $picture : null;
                $this->runPlacementDuty(fn () => $placement->observeHostedAgents(
                    $held, $hosted, $change instanceof HostedAgentsChange ? $change : null,
                    $previous instanceof HostedAgentsPicture ? $previous : null,
                ));
                $observe?->__invoke($held, $hosted, $version);
            },
            static fn (PeerNodeSession $held, PeerTopicSnapshotDTO $frame): array =>
                $frame->picture instanceof HostedAgentsPicture ? $frame->picture->entriesByOrderKey() : [],
            $placement->captureHostedRecovery(...),
            $rejoinStops ? $placement->afterHostedStopWrites(...) : null,
            $placement->needsHostedStopCover(...),
            $placement->hasHostedSnapshotWork(...),
        );
        $placement->bindHostedAgentsTopic(
            $topic, $this->peerTopicSessionCandidates(...), $this->hostedRefusalStopRoute(...), $this->hostedPlacementIdentity(...),
            $this->hostedGateSession(...),
        );
        if ($rejoinStops) {
            $this->hostedStopPlacement = $placement;
            $placement->enableHostedStopRejoin();
        }
        return $topic;
    }

    /**
     * @param string $nodeId Possible former host
     * @param string $agentId Address whose prior hosting would prevent exclusion
     * @return ?NodeIdentity First-hand identity of the current start when the session has no contrary address evidence
     */
    private function hostedPlacementIdentity(string $nodeId, string $agentId): ?NodeIdentity
    {
        $writer = $this->activeLinkToNode($nodeId);
        $held = $writer?->nodeSession();
        $identity = $writer?->remoteIdentity();
        if ($held === null || $held->nodeId !== $nodeId || $identity?->nodeId !== $nodeId || $held->announcedLeave
            || $writer->remoteStart() !== $held->remoteStart || !$this->isCurrentPeerSession($held, $writer)
            || $held->placementTopic(PeerTopicName::HostedAgents)?->hasObservedHostedAddress($agentId)) {
            return null;
        }
        return $identity;
    }

    /**
     * @param ClusterPlacement $placement Owner of the original and the authority check for mirrors
     * @return PeerPlacementTopic Publication port for the current leader's complete view
     * @throws PeerTransportException When the view topic already has a binding
     */
    public function registerPlacementViewTopic(ClusterPlacement $placement): PeerPlacementTopic
    {
        $topic = $this->registerPlacementTopic(
            PeerTopicName::PlacementView,
            new PlacementViewPicture(null),
            function (PeerNodeSession $held, ?PeerTopicPicture $picture, int $version) use ($placement): void {
                if ($picture === $this->freshPlacementTopicPicture($held, PeerTopicName::PlacementView)) {
                    $placement->observePlacementView($held, $picture instanceof PlacementViewPicture ? $picture : null, $version);
                }
            },
        );
        $placement->bindPlacementViewTopic($topic, function (string $nodeId): ?PeerNodeSession {
            $held = $this->sessions[$nodeId] ?? null;
            return $held !== null && !$held->announcedLeave && $this->isCurrentPeerSession($held) ? $held : null;
        });
        return $topic;
    }

    /**
     * Installs the transport binding. The placement owner chooses when and to whom the local picture is served.
     *
     * @param PeerTopicName $topic Placement topic to opt into
     * @param PeerTopicPicture|Closure(): PeerTopicPicture $picture Local picture or a coherent read from its author
     * @param Closure(PeerNodeSession, ?PeerTopicPicture, int, ?PeerTopicChange=, ?PeerTopicPicture=): void $observe
     *     Applies or withdraws the exact peer's copy
     * @param ?Closure(PeerNodeSession, PeerTopicSnapshotDTO): array<string, PeerPlacedAgentEntry> $snapshotKeys Entries indexed by agent order key
     * @param ?Closure(): void $beforeFirstSnapshot Freezes the author's recovery basis before selecting the snapshot version
     * @param ?Closure(PeerNodeSession, Closure(): void): void $snapshotBarrier Holds a full picture behind the author's local stops
     * @param ?Closure(PeerNodeSession): bool $needsStopCover Whether acceptance needs to keep the picture's exact orders
     * @param ?Closure(string): bool $hasHostedWork Address with local work relevant to the next hosted snapshot
     * @return PeerPlacementTopic The owner's publication port
     * @throws PeerTransportException When the topic is unsupported or already bound
     */
    public function registerPlacementTopic(
        PeerTopicName $topic,
        PeerTopicPicture|Closure $picture,
        Closure $observe,
        ?Closure $snapshotKeys = null,
        ?Closure $beforeFirstSnapshot = null,
        ?Closure $snapshotBarrier = null,
        ?Closure $needsStopCover = null,
        ?Closure $hasHostedWork = null,
    ): PeerPlacementTopic {
        if (isset($this->placementTopics[$topic->value])) {
            throw new PeerTransportException("Peer topic {$topic->value} already has a placement binding");
        }
        return $this->placementTopics[$topic->value] = new PeerPlacementTopic(
            $topic, $picture, $observe, $snapshotKeys, $this->peerTopicSessionCandidates(...), $this->continueTopicDelivery(...),
            $beforeFirstSnapshot, $snapshotBarrier, $needsStopCover, $hasHostedWork,
        );
    }

    /**
     * @param Generator<int, int|true|null> $delivery Walk with the author's address barriers already installed
     * @throws Throwable When a direct broadcast's delivery fails
     */
    private function continueTopicDelivery(Generator $delivery): void
    {
        if ($this->capturedBroadcasts !== null || $this->sourceInterestDelivery === null) {
            $this->continueBroadcastDelivery($delivery);
        } else {
            $this->queueSourceInterestWork(static fn (): Generator => $delivery, defer: true);
        }
    }

    /**
     * A cut writer does not undo the session's membership or prevent its first snapshot from taking a position.
     * @param PeerNodeSession $held Session whose membership and welcome term have been accepted
     * @param ?Closure(): bool $canContinue Guard of the exact membership return, when applicable
     * @throws PeerTransportException When starting an exact subscription fails
     * @throws RandomException When session cleanup cannot obtain entropy
     */
    private function startPlacementSubscriptions(PeerNodeSession $held, ?Closure $canContinue = null): void
    {
        foreach ([PeerTopicName::HostedAgents, PeerTopicName::PlacementView] as $topic) {
            if (!$this->isCurrentPeerSession($held) || ($canContinue !== null && !$canContinue())) {
                return;
            }
            try {
                $this->startPlacementTopic($held, $topic);
            } catch (RandomException $fatal) {
                throw $fatal;
            } catch (Throwable $raised) {
                throw new PeerTransportException("Could not start {$topic->value} for {$held->nodeId}", previous: $raised);
            }
        }
    }

    /**
     * @param PeerNodeSession $held Exact recipient that should receive the local picture
     * @param PeerTopicName $topic Installed placement topic
     * @throws PeerTransportException When the author's picture belongs to another topic
     * @throws Throwable When the sender fails
     */
    public function startPlacementTopic(PeerNodeSession $held, PeerTopicName $topic): void
    {
        $this->placementTopicSession($held, $topic)?->subscribe();
    }

    /**
     * @param PeerNodeSession $held Exact session that accepted the numbered request
     * @param PeerTopicResyncDTO $request Request to repeat this exact recipient's snapshot
     */
    private function onPlacementTopicResyncReceived(PeerNodeSession $held, PeerTopicResyncDTO $request): void
    {
        $held->placementTopic($request->topic)?->requestSnapshot();
    }

    /**
     * @param PeerNodeSession $held Exact source used for this read
     * @param PeerTopicName $topic Installed placement topic
     * @return ?PeerTopicPicture Complete usable copy, or null until this session has one
     */
    public function freshPlacementTopicPicture(PeerNodeSession $held, PeerTopicName $topic): ?PeerTopicPicture
    {
        if ($held->announcedLeave || !$this->isCurrentPeerSession($held)) {
            return null;
        }
        return $held->placementTopic($topic)?->freshPicture();
    }

    /**
     * @param string $nodeId Publisher of hosted facts
     * @return ?PeerNodeSession Current logical session, including during a writer handover
     */
    private function hostedGateSession(string $nodeId): ?PeerNodeSession
    {
        $held = $this->sessions[$nodeId] ?? null;
        return $held !== null && !$held->announcedLeave && $this->isCurrentPeerSession($held) ? $held : null;
    }

    /**
     * @param PeerNodeSession $held Exact source or recipient
     * @param PeerTopicName $topic Installed placement topic
     * @return ?PeerPlacementTopicSession Transport state for this live exact session
     */
    private function placementTopicSession(PeerNodeSession $held, PeerTopicName $topic): ?PeerPlacementTopicSession
    {
        $binding = $this->placementTopics[$topic->value] ?? null;
        if ($binding === null || !$this->isCurrentPeerSession($held)) {
            return null;
        }
        $delivery = $held->placementTopic($topic);
        if ($delivery === null) {
            $delivery = new PeerPlacementTopicSession($binding, $held, $this->admitPlacementTopicFrame(...), $this->discardPeerData(...));
            $held->storePlacementTopic($topic, $delivery);
            $delivery->bind($this->dialLoop);
        }
        return $delivery;
    }

    /**
     * @param PeerNodeSession $held Source that already took the transport position
     * @param PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame Numbered placement fact
     * @throws PeerTransportException When the frame does not belong to this copy
     */
    private function receivePlacementTopic(PeerNodeSession $held, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame): void
    {
        $reader = $this->placementTopicSession($held, $frame->topic);
        if ($reader !== null && $this->probeHostedGate?->suppresses($held, $reader, $frame) !== true) {
            $reader->receive($frame);
        }
    }

    /**
     * @param PeerLink|PeerNodeSession $source Authenticated frame source
     * @param PeerTopicSnapshotDTO $frame Complete picture at the start of this session
     * @throws HilosException When applying a peer fact or publishing membership fails
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     * @throws NativeInvalidArgumentException When the observed voter facts cannot form a snapshot
     */
    public function onTopicSnapshotReceived(PeerLink|PeerNodeSession $source, PeerTopicSnapshotDTO $frame): void
    {
        $this->dispatchTopicPublication($source, $frame);
    }

    /**
     * @param PeerLink|PeerNodeSession $source Authenticated frame source
     * @param PeerTopicChangeDTO $frame One change at the topic's next version
     * @throws HilosException When applying a peer fact or publishing membership fails
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     * @throws NativeInvalidArgumentException When the observed voter facts cannot form a snapshot
     */
    public function onTopicChangeReceived(PeerLink|PeerNodeSession $source, PeerTopicChangeDTO $frame): void
    {
        $this->dispatchTopicPublication($source, $frame);
    }

    /**
     * @param PeerLink|PeerNodeSession $source Authenticated frame source
     * @param PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame Ordered topic publication
     * @throws HilosException When applying a peer fact or publishing membership fails
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    private function dispatchTopicPublication(PeerLink|PeerNodeSession $source, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame): void
    {
        $held = $source instanceof PeerNodeSession ? $source : $source->nodeSession();
        if ($held === null || ($source instanceof PeerLink && ($source->remoteIdentity()?->nodeId !== $held->nodeId
            || ($frame->topic === PeerTopicName::Membership && !$this->isCurrentPeerSession($held, $source))))) {
            return;
        }

        match ($frame->topic) {
            PeerTopicName::HostedAgents, PeerTopicName::PlacementView => $this->receivePlacementTopic($held, $frame),
            PeerTopicName::SourceInterest => $this->queueSourceInterest($held, $frame),
            PeerTopicName::BrowserConnections => $frame instanceof PeerTopicSnapshotDTO
                ? $this->acceptConnectionsSnapshot($held, $frame)
                : $this->acceptConnectionsChange($held, $frame),
            PeerTopicName::RtClaims => $this->queueRtClaimsFrame($held, $frame),
            PeerTopicName::RtClaimRefusals => $frame instanceof PeerTopicSnapshotDTO
                ? $this->acceptRtClaimRefusalsSnapshot($held, $frame)
                : $this->acceptRtClaimRefusalsChange($held, $frame),
            PeerTopicName::Membership => $frame instanceof PeerTopicSnapshotDTO
                ? $this->acceptMembershipSnapshot($held, $frame)
                : $this->acceptMembershipChange($held, $frame),
            // Freeze publications arrive as parts and are assembled separately.
            PeerTopicName::Freeze => null,
        };
    }

    /**
     * @param PeerNodeSession $held Session from the authenticated publisher
     * @param PeerTopicSnapshotDTO $frame Complete membership picture
     * @throws HilosException When applying the snapshot or publishing membership fails
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    private function acceptMembershipSnapshot(PeerNodeSession $held, PeerTopicSnapshotDTO $frame): void
    {
        $copy = $this->membershipTopic->copyFor($held);
        if ($copy === null || !$copy->acceptsMembershipSnapshot($held, $frame->version)) {
            return;
        }
        /** @var MembershipPicture $picture */
        $picture = $frame->picture;
        $this->requirePeerVoting($held, $picture->voting);
        $revokedTerm = $this->placementReleaseTerm($held, $frame);
        $copy->applySnapshot($held, $frame);
        $this->reconcileVoterSet();
        if (!$this->isCurrentPeerSession($held) || !$this->hasPeerParticipation()) {
            return;
        }
        $this->refreshMembershipLeadership();
        foreach ($picture->nodes as $entry) {
            $this->acceptMembershipEntry($held, $entry);
        }
        $this->alignPlacementStatement($held);
        if ($picture->leadership !== null) {
            $this->acceptLeadershipClaim($held, $picture->leadership, $revokedTerm, snapshot: true);
        }
    }

    /**
     * @param PeerNodeSession $held Session from the authenticated publisher
     * @param PeerTopicChangeDTO $frame Next membership version
     * @throws HilosException When applying the change or publishing membership fails
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    private function acceptMembershipChange(PeerNodeSession $held, PeerTopicChangeDTO $frame): void
    {
        $copy = $this->membershipTopic->copyFor($held);
        if ($copy === null) {
            return;
        }
        if ($copy->isFreshFor($held) && $frame->version === $copy->version + 1
            && $frame->change instanceof MembershipChange && $frame->change->value instanceof MembershipVoting) {
            $this->requirePeerVoting($held, $frame->change->value);
        }
        $revokedTerm = $this->placementReleaseTerm($held, $frame);
        $wasFresh = $copy->isFreshFor($held);
        $hadGap = $copy->hasMembershipGapFor($held);
        $change = $copy->applyChange($held, $frame);
        $value = $change instanceof MembershipChange ? $change->value : null;
        if (!$hadGap && $copy->hasMembershipGapFor($held)) {
            if ($wasFresh) {
                $this->withdrawStaleMembership($held, $copy);
            } else {
                $this->reconcileVoterSet();
            }
            return;
        }
        if ($value instanceof MembershipVoting) {
            $this->reconcileVoterSet();
            if (!$this->isCurrentPeerSession($held) || !$this->hasPeerParticipation()) {
                return;
            }
        }
        if (!$wasFresh) {
            return;
        }
        if ($value instanceof MembershipLeaving) {
            $this->onNodeLeaving($held, $value->successor);
            return;
        }
        $this->alignPlacementStatement($held);
        if ($value !== null) {
            $this->refreshMembershipLeadership();
        }
        if ($value instanceof PeerNodeEntry) {
            $this->acceptMembershipEntry($held, $value);
        } elseif ($value instanceof MembershipLeadershipClaim) {
            $this->acceptLeadershipClaim($held, $value, $revokedTerm);
        }
    }

    /**
     * A claim of a later term raises the local election term first, whether or not its master leads:
     * a leader cut off from its successor learns of it from a neighbor they share. The effects of that
     * term can end this very session.
     *
     * @param PeerNodeSession $held Session whose master supplied the claim
     * @param MembershipLeadershipClaim $claim Authority in its accepted snapshot or change
     * @param ?int $revokedTerm Term of the leading claim withdrawn by this version
     * @param bool $snapshot Whether the claim also establishes the current state after a handshake
     * @throws HilosException When leadership, quorum or the placement effects of the claim cannot be applied
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    private function acceptLeadershipClaim(
        PeerNodeSession $held, MembershipLeadershipClaim $claim, ?int $revokedTerm, bool $snapshot = false,
    ): void {
        $this->coordinator?->noteTermSeen($claim->term, $held->nodeId);
        if ($this->isCurrentPeerSession($held) && $this->hasPeerParticipation()) {
            $this->applyPlacementClaim($held, $claim, $revokedTerm, $snapshot);
        }
    }

    /**
     * Withdraws the stale registry facts before quorum observers see the gap.
     *
     * @param PeerNodeSession $held Session whose previously fresh picture missed a version
     * @param PeerTopicCopy $copy Stale copy waiting for a covering snapshot
     * @throws Throwable The first ordinary failure or the fatal entropy refusal
     */
    private function withdrawStaleMembership(PeerNodeSession $held, PeerTopicCopy $copy): void
    {
        $placementDuties = [];
        $this->alignPlacementStatement($held, $placementDuties);
        $version = $copy->version;
        $leaveCount = $held->announcedLeaves;
        $announcedLeave = $held->announcedLeave;
        $this->runMembershipDuties(
            fn (): bool => $this->isCurrentPeerSession($held) && $this->hasPeerParticipation()
                && $held->announcedLeaves === $leaveCount && $held->announcedLeave === $announcedLeave
                && $copy->hasMembershipGapFor($held) && $copy->version === $version,
            [
                $this->reconcileVoterSet(...),
                ...$placementDuties,
                fn () => $this->forgetRtClaimRefusalVersion($held),
                $this->refreshMembershipLeadership(...),
            ],
            finishAfterFailure: true,
        );
    }

    /**
     * @param PeerNodeSession $held Current generation whose role and file were named in the handshake
     * @param ?MembershipVoting $voting Voting fact at the accepted membership version
     * @throws PeerTransportException When the fact disagrees with the source role or file identity
     */
    private function requirePeerVoting(PeerNodeSession $held, ?MembershipVoting $voting): void
    {
        $role = $held->identity?->role;
        if ($role !== null) {
            MembershipVoting::requireRole($role, $voting);
        }
        if ($held->handshakeVoting !== null && $held->handshakeVoting->fileId !== $voting?->fileId) {
            throw new PeerTransportException('Membership voting file differs from the accepted handshake');
        }
    }

    /**
     * @param PeerLink $link Authenticated writer that handed up the numbered freeze part
     * @param PeerFreezePartDTO $part Exact wire position already accepted by the session
     * @throws HilosException When the session cannot accept or refuse the part
     * @throws RandomException When a peer callback encounters an entropy refusal
     */
    public function onFreezePartReceived(PeerLink $link, PeerFreezePartDTO $part): void
    {
        $held = $link->nodeSession();
        if ($held === null || !$this->isCurrentPeerSession($held, $link) || $link->remoteIdentity()?->nodeId !== $held->nodeId) {
            return;
        }
        try {
            $this->freezeTopic->receivePart($held, $part);
        } catch (PeerTransportException $failure) {
            $this->rejectFreezeInput($held, $failure);
        } catch (HilosException | RandomException $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            throw new PeerTransportException('Failed to accept peer freeze part', previous: $failure);
        }
    }

    /**
     * @param PeerNodeSession $held Current owner whose read may be parked
     * @return bool Whether the owner's last accepted part still has parser work
     */
    public function holdsFreezeRead(PeerNodeSession $held): bool
    {
        return $this->freezeTopic->holdsRead($held);
    }

    /**
     * @return ?RtWorkBudget Native allowance shared by the link, topic, worker photographs and coordinator
     * @throws InvalidArgumentException Never: the fixed allowances are nonnegative
     */
    public function freezeTransportBudget(): ?RtWorkBudget
    {
        return $this->dialLoop === null ? null : $this->freezeTopic->transportBudget();
    }

    /**
     * @param string $bytes Physical buffer whose link ended before consuming it
     * @param ?int $freezeBytes Freeze bytes held by a mixed read buffer, or null when the whole buffer is freeze
     */
    public function retireFreezeTransportBytes(string $bytes, ?int $freezeBytes = null): void
    {
        $this->freezeTopic->queueRetirement((static function () use ($bytes, $freezeBytes): Generator {
            yield from FreezePayloadRetirement::portions($freezeBytes ?? strlen($bytes));
        })());
    }

    /** @param Generator<int, int> $turns Abandoned reassessments detached from the ended session */
    private function retireUnsentWindowTurns(Generator $turns): void
    {
        $this->freezeTopic->queueRetirement((static function () use ($turns): Generator {
            foreach ($turns as $bytes) {
                yield from FreezePayloadRetirement::portions($bytes);
            }
        })());
    }

    /**
     * @param PeerNodeSession $held Owner of the partial picture
     * @param PeerTransportException $failure Reason this logical session cannot continue the freeze topic
     * @throws HilosException When closing the exact generation fails
     * @throws RandomException When a peer callback encounters an entropy refusal
     */
    public function rejectFreezeInput(PeerNodeSession $held, PeerTransportException $failure): void
    {
        if ($this->isCurrentPeerSession($held)) {
            Logger::warning("Peer freeze from {$held->nodeId}: {$failure->getMessage()}");
            try {
                $this->refuseTopicAdmission($held);
            } catch (HilosException | RandomException $closeFailure) {
                throw $closeFailure;
            } catch (Throwable $closeFailure) {
                throw new PeerTransportException('Failed to close peer freeze session', previous: $closeFailure);
            }
        }
    }

    /**
     * @param PeerNodeSession $held Source whose one pending part finished
     * @param ?int $version Version of a completed publication
     * @param FreezePicture|FreezeChange|null $value Fully checked fact, or null between parts
     * @throws HilosException When applying or reacting to a freeze fact fails
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function onFreezeReadAdvanced(PeerNodeSession $held, ?int $version, FreezePicture|FreezeChange|null $value): void
    {
        if ($version !== null && $value !== null) {
            $copy = $this->freezeTopic->copyFor($held);
            if ($copy === null) {
                return;
            }
            if ($value instanceof FreezePicture) {
                $copy->applySnapshot($held, new PeerTopicSnapshotDTO(PeerTopicName::Freeze, $version, $value));
                if ($value->intent !== null) {
                    $this->protectedMode?->onFreezeIntentAccepted($held, $value->intent);
                }
                if ($value->applied !== null) {
                    $this->protectedMode?->onFreezeAppliedAccepted($held, $value->applied);
                }
                $this->protectedMode?->onFreezeTopicChanged(revoked: true);
            } else {
                $copy->applyChange($held, new PeerTopicChangeDTO(PeerTopicName::Freeze, $version, $value));
                if ($value->value instanceof FreezeApplied) {
                    $this->protectedMode?->onFreezeAppliedAccepted($held, $value->value);
                }
                if ($value->value instanceof FreezeIntent) {
                    $this->protectedMode?->onFreezeIntentAccepted($held, $value->value);
                }
                $this->protectedMode?->onFreezeTopicChanged(windowChanged: $value->kind === FreezeChange::KIND_WINDOW_INPUT);
            }
        }
        $held->writer()?->resumeFreezeRead();
    }

    /**
     * Wakes placement and freeze synchronization when a slave learns or loses authority.
     * @throws EnvException When placement cannot read the cluster leadership configuration
     */
    private function refreshMembershipLeadership(): void
    {
        if ($this->membershipLeadership?->refresh($this->membershipTopic->freshMasterClaims($this->sessions)) && !$this->peerOwnersRetired) {
            $term = $this->membershipLeadership->term();
            $leader = $this->membershipLeadership->leaderId();
            $this->discardEarlierRtClaimRefusalOrders($term, $leader);
            if ($leader !== null) {
                $this->hostedStopPlacement?->recognizeHostedPlacementLeader($leader, $term);
            }
            $this->placement?->onMembershipLeadershipChanged();
            $this->protectedMode?->onFreezeTopicChanged();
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
        if ($this->isCurrentPeerSession($held)) {
            $this->mergeEntry($held, $entry);
        }
    }

    /**
     * Brings what the registry holds as the node's own word - the statement of its placement mode and the
     * state of its browser entrance - in line with the picture of its current session.
     *
     * Both go when that session has nothing to rely on: no snapshot yet, a gap in the
     * versions - the lost change may have been either of them - or an announced leave. A node that comes
     * back after its leave on the same session sends no second snapshot, so both return
     * from the picture already held. The end of the session is not told here ({@see self::departNode()}).
     * A statement that makes the node open to new placed work also wakes the work that waits for a node.
     * The entrance alone wakes neither placement nor the node roster, which do not depend on it: only the drain
     * control hears of its change.
     *
     * @param PeerNodeSession $held Session of the node; one that is no longer current changes nothing
     * @param ?list<Closure(): void> $deferred Collected effects when the vote must be reconciled before they run
     */
    private function alignPlacementStatement(PeerNodeSession $held, ?array &$deferred = null): void
    {
        $registry = $this->registry();
        if ($registry === null || !$this->isCurrentPeerSession($held)) {
            return;
        }
        $stated = $held->announcedLeave ? null : $this->membershipTopic->freshPlacementOf($held);
        $before = $registry->placementReading($held->nodeId);
        $entrance = $registry->noteBrowserEntrance(
            $held->nodeId, $held->announcedLeave ? null : $this->membershipTopic->freshBrowserEntranceOf($held),
        );
        $changed = $stated === null
            ? $registry->withdrawPlacementStatement($held->nodeId)
            : $registry->notePlacementMode($held->nodeId, $stated->mode, $stated->revision, microtime(true));
        $duties = $changed ? [
            fn () => $this->notifyRecordChanged($registry, $held->nodeId),
            fn () => $this->wakePlacementOnceOpen($held->nodeId, $before),
            static fn () => Hilos::$cluster?->nodeDrainControl()?->sourceChanged($held->nodeId),
        ] : [];
        if ($entrance) {
            $duties[] = static fn () => Hilos::$cluster?->nodeDrainControl()?->browserEntranceChanged($held->nodeId);
        }
        if ($deferred !== null) {
            $deferred = [...$deferred, ...$duties];
            return;
        }
        foreach ($duties as $duty) {
            $duty();
        }
    }

    /**
     * Tells placement that a node became open to new placed work. A node that read open before, and one that
     * does not read open now, tell nothing.
     *
     * @param string $nodeId Node whose placement mode or its confirmation may have changed
     * @param NodePlacementReading $before What the registry answered about the node before that
     */
    private function wakePlacementOnceOpen(string $nodeId, NodePlacementReading $before): void
    {
        if ($before !== NodePlacementReading::Open && $this->nodePlacementReading($nodeId) === NodePlacementReading::Open) {
            $this->placement?->notePlacementOpen($nodeId, self::monotonicNow());
        }
    }

    /**
     * @param PeerNodeSession $held Exact generation to check
     * @param ?PeerLink $writer Exact writer to check while activating a link
     * @return bool Whether the exact generation still participates, including across a writer cut
     */
    private function isCurrentPeerSession(PeerNodeSession $held, ?PeerLink $writer = null): bool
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
        $record = $registry->node($held->nodeId);

        return $this->isCurrentPeerSession($held) && ($record?->online === true ? $record : null) === $online;
    }

    /**
     * @param PeerNodeSession $held Exact recipient chosen by the publisher
     * @param PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame Snapshot or change taking its numbered control position
     * @param string $json Wire payload shared by all recipients of this version
     * @return PeerSendAdmission Disposition of the publication, refused if the accepted frame lost its session
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws Throwable When the transport callback fails independently of the recipient's stream close
     */
    private function sendMembershipFrame(PeerNodeSession $held, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame, string $json): PeerSendAdmission
    {
        if ($frame->topic !== PeerTopicName::Membership || !$this->isCurrentPeerSession($held)) {
            return PeerSendAdmission::Refused;
        }
        $value = $frame instanceof PeerTopicChangeDTO && $frame->change instanceof MembershipChange ? $frame->change->value : null;
        $picture = $frame instanceof PeerTopicSnapshotDTO && $frame->picture instanceof MembershipPicture ? $frame->picture : null;
        $claim = $value instanceof MembershipLeadershipClaim ? $value : $picture?->leadership;
        $leaving = $value instanceof MembershipLeaving ? $value : $picture?->leaving;
        $mayAdmit = match (true) {
            $leaving?->successor !== null => $this->hasConsensusParticipation(...),
            $claim?->leads === true => $this->hasPeerParticipation(...),
            default => null,
        };
        if ($mayAdmit !== null && !$mayAdmit()) {
            return PeerSendAdmission::Refused;
        }

        $assigned = null;
        if ($value instanceof MembershipLeaving) {
            $held->leavingPosition = 0;
            $assigned = static function (PeerSession $session, int $position) use ($held): void {
                $held->leavingPosition = $position;
            };
        }
        $turn = PeerPackedFrame::pack($this, $held, $frame, $json, null);
        if ($turn === null) {
            return PeerSendAdmission::Refused;
        }
        $write = fn (): PeerSendAdmission => $this->admitMembershipPublication($held, $frame, $turn, $claim, $assigned, $mayAdmit);
        if ($frame instanceof PeerTopicChangeDTO && (isset($this->freezeBootstrap[$held]) || $held->hasPendingBootstrapMembership())) {
            $held->writeBootstrapMembership($write);
            return PeerSendAdmission::Accepted;
        }
        $admission = $write();
        return $admission === PeerSendAdmission::Accepted && !$this->isCurrentPeerSession($held) ? PeerSendAdmission::Refused : $admission;
    }

    /**
     * @param PeerNodeSession $held Exact generation receiving this membership version
     * @param PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame Original publication
     * @param PeerPackedFrame $turn Payload prepared when the publication was offered
     * @param ?MembershipLeadershipClaim $claim Leadership included in the publication
     * @param ?Closure(PeerSession, int): void $assigned Receives the position of a leaving notice
     * @param ?Closure(): bool $mayAdmit Guard for an authoritative publication
     * @return PeerSendAdmission Disposition in the recipient's resend window
     * @throws RandomException When admission or writer cleanup cannot obtain entropy
     */
    private function admitMembershipPublication(
        PeerNodeSession $held, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame, PeerPackedFrame $turn,
        ?MembershipLeadershipClaim $claim, ?Closure $assigned, ?Closure $mayAdmit,
    ): PeerSendAdmission {
        if (!$this->isCurrentPeerSession($held)) {
            return PeerSendAdmission::Refused;
        }
        if ($claim?->leads === true && $this->coordinator !== null
            && ($claim->term !== $this->coordinator->term() || !$this->coordinator->amLeader())) {
            // The recipient already owes this version. Replace only the unnumbered claim, keeping the replay prefix intact.
            $withdrawn = new MembershipChange(new MembershipLeadershipClaim($claim->term, false));
            $frame = $frame instanceof PeerTopicSnapshotDTO
                ? new PeerTopicSnapshotDTO($frame->topic, $frame->version, $frame->picture->withChange($withdrawn))
                : new PeerTopicChangeDTO($frame->topic, $frame->version, $withdrawn);
            $turn = PeerPackedFrame::pack($this, $held, $frame, $frame->toJson(), null);
            if ($turn === null) {
                return PeerSendAdmission::Refused;
            }
        }
        return $this->membershipWrite($held, $turn, $assigned, $mayAdmit);
    }

    /**
     * @param PeerNodeSession $held Exact recipient chosen by the freeze publisher
     * @param PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame Pinned logical version
     * @return bool Whether this session remains a recipient
     * @throws Throwable When synchronous unbound output fails
     */
    private function queueFreezePublication(PeerNodeSession $held, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame): bool
    {
        if (!$this->isCurrentPeerSession($held)) {
            return false;
        }
        $this->freezeTopic->queuePublication($held, $frame);

        return $this->isCurrentPeerSession($held);
    }

    /**
     * @param PeerNodeSession $held Exact recipient chosen by the freeze publisher
     * @param PeerFreezePartDTO $part Next part eligible to take a position in the open RT turn
     * @param string $json Packed part
     * @param PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame Pinned logical version
     * @return PeerSendAdmission Disposition of the numbered part
     * @throws RandomException When the publication or its writer cleanup cannot obtain entropy
     */
    private function numberFreezePart(
        PeerNodeSession $held,
        PeerFreezePartDTO $part,
        string $json,
        PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame,
    ): PeerSendAdmission {
        if (!$this->isCurrentPeerSession($held)) {
            return PeerSendAdmission::Refused;
        }
        $turn = PeerPackedFrame::pack($this, $held, $part, $json, null, freezeTransport: true);
        if ($turn === null) {
            return PeerSendAdmission::Refused;
        }
        $carriesIntent = $part->last && ($frame instanceof PeerTopicSnapshotDTO
            || ($frame->change instanceof FreezeChange && $frame->change->kind === FreezeChange::KIND_INTENT));
        $version = $frame->version;
        $intent = $carriesIntent ? $this->freezeIntentInFrame($frame)?->position : null;
        $assigned = $carriesIntent ? function () use ($held, $version, $intent): void {
            $previous = $this->positionedFreezeIntents[$held]['version'] ?? 0;
            if ($this->isCurrentPeerSession($held) && $previous < $version) {
                $this->positionedFreezeIntents[$held] = ['version' => $version, 'intent' => $intent];
                $this->protectedMode?->onFreezeIntentPositioned($held, $intent);
            }
        } : null;
        return $this->membershipWrite($held, $turn, $assigned, null);
    }

    /**
     * @param PeerNodeSession $held Recipient of the final numbered part
     * @param FreezePeerTurn $turn Exact ordered turn now complete
     * @param bool $bootstrap Whether to finish the handshake behind the freeze snapshot
     * @throws Throwable When the stream cannot release its following work
     */
    private function releaseFreezeTurn(PeerNodeSession $held, FreezePeerTurn $turn, bool $bootstrap): void
    {
        if ($bootstrap && $this->isCurrentPeerSession($held) && isset($this->freezeBootstrap[$held])) {
            if ($this->freezeBootstrap[$held]) {
                $this->queueBootstrapActivation($held);
            } else {
                unset($this->freezeBootstrap[$held]);
            }
        }
        $held->releasePeerFreezeTurn($turn);
    }

    /** @param PeerNodeSession $held Exact session owing the hand-over, including between writers */
    private function queueBootstrapActivation(PeerNodeSession $held): void
    {
        $held->writeBootstrapMembership(function () use ($held): void {
            if (!$this->isCurrentPeerSession($held)) {
                return;
            }
            unset($this->freezeBootstrap[$held]);
            $writer = $held->writer();
            $remote = $writer?->remoteIdentity();
            if ($writer !== null && $remote !== null) {
                $this->finishWorkingActivation($writer, $remote, $held);
            }
        });
    }

    /**
     * @param PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame Numbered freeze publication
     * @return ?FreezeIntent Decision carried by this publication
     */
    private function freezeIntentInFrame(PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame): ?FreezeIntent
    {
        return match (true) {
            $frame instanceof PeerTopicSnapshotDTO && $frame->picture instanceof FreezePicture => $frame->picture->intent,
            $frame instanceof PeerTopicChangeDTO && $frame->change instanceof FreezeChange
                && $frame->change->value instanceof FreezeIntent => $frame->change->value,
            default => null,
        };
    }

    /**
     * @internal Binds a stream-close report to the topic recipient only while its frame takes a position.
     * @param PeerNodeSession $held Exact recipient, including between writers
     * @param PeerPackedFrame $turn Packed topic snapshot or change
     * @param ?Closure(PeerSession, int): void $positionAssigned Receives the numbered position of the frame
     * @param ?Closure(): bool $mayAdmit Permission checked before the frame takes its position
     * @return PeerSendAdmission Disposition in the recipient's resend window
     * @throws RandomException When the publication or its writer cleanup cannot obtain entropy
     */
    public function membershipWrite(PeerNodeSession $held, PeerPackedFrame $turn, ?Closure $positionAssigned, ?Closure $mayAdmit): PeerSendAdmission
    {
        $previous = $this->membershipRecipient;
        $this->membershipRecipient = $held;
        try {
            return $this->admitToSession($held, $turn, $positionAssigned, $mayAdmit);
        } finally {
            $this->membershipRecipient = $previous;
        }
    }

    /**
     * @param PeerRequestVoteDTO $frame Received request-vote frame
     * @param PeerLink $link Direct writer presenting the candidate
     * @throws HilosException When the vote or resulting term cannot be applied
     * @throws RandomException When a publication ends a session and entropy is unavailable
     */
    public function onRequestVote(PeerRequestVoteDTO $frame, PeerLink $link): void
    {
        if ($this->isConsensusInput($link, $frame->candidateId)) {
            $this->coordinator?->onRequestVote($frame, fn (): bool => $this->isConsensusInput($link, $frame->candidateId));
        }
    }

    /**
     * @param PeerVoteReplyDTO $frame Received vote-reply frame
     * @param PeerLink $link Direct writer presenting its own grant
     * @throws HilosException When this node's leadership duties fail
     * @throws RandomException When a publication ends a session and entropy is unavailable
     */
    public function onVoteReply(PeerVoteReplyDTO $frame, PeerLink $link): void
    {
        if ($this->isConsensusInput($link, $frame->voterId)) {
            $held = $link->nodeSession();
            $this->coordinator?->onVoteReply($frame, fn (): bool => $this->consensusWriter($held) !== null);
        }
    }

    /**
     * Saves the record a leader wrote in its own term and answers with what is on disk. The leader asks
     * so to confirm the record it won with or changed by one vote, and to learn the state of a master
     * that is to get a vote. A master without a vote takes it as well, and so does one that still waits
     * for its first record.
     *
     * A node that prepares to stop, a slave, a master whose file failed or is in conflict, and a sender
     * whose live pair the record does not name are refused as not from a leader.
     *
     * @param PeerNodeSession $held Authenticated source generation
     * @param PeerVoterRecordDTO $frame Received voter record request
     * @param PeerRequestReply $reply Answer on the requesting session
     * @throws HilosException When leadership, quorum or the voting fact cannot be published
     * @throws RandomException When a publication ends a session and entropy is unavailable
     */
    private function onVoterRecordReceived(PeerNodeSession $held, PeerVoterRecordDTO $frame, PeerRequestReply $reply): void
    {
        $accepts = fn (): bool => !$this->preparingShutdown && $this->coordinator?->acceptsVoterRecord($held->nodeId, $frame->record) === true;
        if ($accepts()) {
            $this->coordinator->onVoterRecord($held->nodeId, $frame->record, $this->publishLocalVoting(...));
        }
        // The save can fail, find a conflict, or end the link that proves the sender's pair.
        if (!$accepts()) {
            $reply->refuse(DeliveryRefusalReason::NotLeader);
            return;
        }
        $reply->done($this->coordinator->voterRecordStatus($this->linkedMasterIds()));
    }

    /** @return list<string> Other masters with a live pair here, voters or not, in ascending order */
    private function linkedMasterIds(): array
    {
        $linked = [];
        foreach ($this->sessions as $held) {
            if ($this->liveMasterFileId($held->nodeId) !== null) {
                $linked[] = $held->nodeId;
            }
        }
        sort($linked, SORT_STRING);
        return $linked;
    }

    /**
     * @param PeerLink $link Writer delivering the frame
     * @param string $nodeId Claimed sender of the consensus frame
     * @return bool Whether the frame belongs to the accepted direct master
     */
    private function isConsensusInput(PeerLink $link, string $nodeId): bool
    {
        $held = $link->nodeSession();
        return $held?->nodeId === $nodeId && $held->identity?->role === NodeRole::Master
            && $this->consensusWriter($held) === $link && $this->liveMasterFileId($nodeId) !== null;
    }

    /**
     * @param PeerHeartbeatDTO $frame Received heartbeat frame
     * @param PeerLink $link Exact writer carrying the leader's heartbeat
     * @throws HilosException When leadership or its observer cannot be updated
     * @throws RandomException When a publication ends a session and entropy is unavailable
     */
    public function onHeartbeat(PeerHeartbeatDTO $frame, PeerLink $link): void
    {
        if (!$this->isConsensusInput($link, $frame->leaderId)) {
            return;
        }
        $source = $link->nodeSession();
        $previousLeader = $this->coordinator?->leaderId();
        $previousTerm = $this->coordinator?->term();
        $this->coordinator?->onHeartbeat($frame, fn (): bool => $this->isConsensusInput($link, $frame->leaderId));
        $authority = $this->coordinator ?? $this->membershipLeadership ?? Hilos::$cluster?->leadership();
        if (!$this->hasConsensusParticipation() || !$this->isConsensusInput($link, $frame->leaderId)
            || !$authority instanceof LeadershipTerm || $authority->leaderId() !== $frame->leaderId || $authority->term() !== $frame->term) {
            return;
        }
        $this->hostedStopPlacement?->recognizeHostedPlacementLeader($source->nodeId, $frame->term);
        if (($previousLeader !== $source->nodeId || $previousTerm !== $frame->term)
            && $this->placement?->acceptsLeaderCommand($source->nodeId, $frame->term) === true) {
            $this->discardEarlierRtClaimRefusalOrders($frame->term, $source->nodeId);
        }
        $pending = $this->pendingRtClaimRefusals[$source] ?? null;
        if ($pending?->term === $frame->term && ($pending->applied !== $pending->version || $pending->orders !== [])) {
            $this->applyPendingRtClaimRefusals($source, $pending, $pending->version, $pending->lastOrder);
        }
    }

    /** @return bool Whether a local consensus failure or retirement has closed authoritative effects */
    private function hasConsensusParticipation(): bool
    {
        return $this->hasPeerParticipation() && $this->coordinator?->voterSetReady() !== false;
    }

    /** @return bool Whether ordinary peer work is still available, including during initial assembly */
    private function hasPeerParticipation(): bool
    {
        return !$this->peerOwnersRetired && $this->coordinator?->voterSetFailed() !== true;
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
        if (!$this->isCurrentPeerSession($held) || $held->announcedLeave) {
            return;
        }
        $leaderTerm = $this->coordinator?->leaderId() === $held->nodeId ? $this->coordinator->term() : null;
        $held->announcedLeave = true;
        $leaveCount = ++$held->announcedLeaves;
        $this->hostedStopPlacement?->noteHostedHolderChange($held->nodeId);
        $registry = $this->registry();
        $isCurrentLeave = fn (): bool => $this->isCurrentPeerSession($held) && $held->announcedLeave && $held->announcedLeaves === $leaveCount;
        if (!$isCurrentLeave()) {
            return;
        }
        $leaving = $registry?->node($held->nodeId);
        $now = microtime(true);
        $placementDuties = [];
        $changed = $registry?->markOffline($held->nodeId, $now);
        if ($changed !== true && $registry !== null) {
            // A node still completing its handshake can be offline with a confirmed mode.
            $this->alignPlacementStatement($held, $placementDuties);
        }
        $offline = $registry?->node($held->nodeId);
        $ownsOfflineRow = fn (): bool => !$this->peerCleanup->terminal
            && $held->announcedLeave && $held->announcedLeaves === $leaveCount
            && ($this->sessions[$held->nodeId] ?? $held) === $held && $registry?->node($held->nodeId) === $offline;
        $isCurrent = fn (): bool => $isCurrentLeave() && $ownsOfflineRow();

        $notification = null;
        $duties = [
            $this->reconcileVoterSet(...),
            $this->refreshMembershipLeadership(...),
            fn () => $this->nodeReaderMap->release($held->nodeId),
            fn () => $this->discardRtClaimRefusalOrders($held),
            static fn () => Hilos::$cluster?->clientConnections()?->forgetNode($held->nodeId),
            function () use ($held): void {
                if ($this->rtClaimsCopies[$held]->fresh ?? false) {
                    Hilos::$cluster?->rtClaimSink()?->forgetRemoteRtClaims($held->nodeId);
                }
            },
        ];
        if ($changed && $leaving !== null) {
            $identity = NodeIdentity::of($leaving->nodeId, $leaving->name, $leaving->role, $leaving->capabilities, $leaving->address);
            // Reconciliation can end this session before the notification gets its turn.
            $held->pendingLeaveNotification = $notification = function () use ($ownsOfflineRow, $identity, $now): void {
                $this->runMembershipDuties($ownsOfflineRow, [
                    fn () => $this->notifyLeft($identity, $now),
                    static fn () => Hilos::$cluster?->nodeDrainControl()?->browserEntranceChanged($identity->nodeId),
                ], finishAfterFailure: true);
            };
            $duties[] = fn () => $this->coordinator?->noteMembershipChanged();
            $duties[] = fn () => $this->reconcilePeerDial(ClusterNode::fromIdentity($identity, false, $now));
            $duties[] = fn () => $this->wakeNodeDials($held->nodeId);
        }
        $placementDuties[] = function () use ($leaderTerm, $successor): void {
            if ($leaderTerm !== null && $leaderTerm === $this->coordinator?->term()
                && $successor === $this->localIdentity->nodeId && $this->hasConsensusParticipation()) {
                $this->coordinator?->triggerDesignatedElection();
            }
        };
        try {
            $this->runMembershipDuties($ownsOfflineRow, [
                fn () => $this->runMembershipDuties($isCurrent, $duties, finishAfterFailure: true),
                fn () => $this->notifyAnnouncedDeparture($held),
                fn () => $this->runMembershipDuties($isCurrent, $placementDuties, finishAfterFailure: true),
            ], finishAfterFailure: true);
        } finally {
            if ($held->pendingLeaveNotification === $notification) {
                $held->pendingLeaveNotification = null;
            }
        }
    }

    /**
     * Routes a received place-agent request to the placement coordinator to launch locally.
     *
     * @param PeerNodeSession $held Authenticated source generation
     * @param PeerPlaceAgentDTO $frame Received place-agent frame
     * @param PeerRequestReply $reply Outcome on the requesting session
     * @throws InvalidFormatException When an abandoned start has an invalid stop completion address
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws EventLoopException When the existing executor cannot arm an abandoned start stop deadline
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     * @throws PeerTransportException When the request outcome cannot carry the placement status
     */
    private function onPlaceAgentReceived(PeerNodeSession $held, PeerPlaceAgentDTO $frame, PeerRequestReply $reply): void
    {
        if ($this->preparingShutdown || $this->placement === null) {
            $reply->refuse(DeliveryRefusalReason::NotLeader);
            return;
        }
        $this->placement->onPlaceAgent($held->nodeId, $frame, $reply);
    }

    /**
     * @param PeerNodeSession $held Session that supplied the host and launch
     * @param PeerVisitClaimDTO $frame Numbered visit request
     * @param PeerRequestReply $reply Reply on that session
     * @throws HilosException When the replacement placement cannot be issued
     * @throws RandomException When ordering a placement cannot obtain entropy
     * @throws LogicException When a resource declaration is invalid
     */
    private function onVisitClaimReceived(PeerNodeSession $held, PeerVisitClaimDTO $frame, PeerRequestReply $reply): void
    {
        if ($this->preparingShutdown || $this->placement === null || $held->remoteStart !== $frame->claim->masterStart) {
            $reply->refuse(DeliveryRefusalReason::StartRefused);
            return;
        }
        $this->placement->confirmVisitClaim($frame->claim, $frame->authorityTerm, $held, $reply,
            fn (): bool => !$this->preparingShutdown && $this->isCurrentPeerSession($held));
    }

    /**
     * Routes a received stop-agent request to the placement coordinator to stop locally.
     *
     * @param PeerNodeSession $held Authenticated source generation
     * @param PeerStopAgentDTO $frame Received stop-agent frame
     * @param PeerRequestReply $reply Answer on the requesting session
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws PeerTransportException When the request outcome cannot carry the stopped status
     */
    private function onStopAgentReceived(PeerNodeSession $held, PeerStopAgentDTO $frame, PeerRequestReply $reply): void
    {
        if ($this->preparingShutdown || $this->placement === null) {
            $reply->refuse(DeliveryRefusalReason::NotLeader);
            return;
        }
        if ($this->holdRtClaimRefusalOrder($held, $frame, $reply)) {
            return;
        }
        $this->placement->onStopAgent($held->nodeId, $frame, $reply);
    }

    /**
     * Answers in the accepting session. A cordon and an uncordon change the placement mode of the node, a grant
     * and a removal of a vote change the voter set, a join and a vote status request change neither.
     *
     * @param PeerNodeSession $held Authenticated source generation
     * @param PeerLeaderCommandDTO $frame Command addressed to this node in a specific term
     * @param PeerRequestReply $reply Reply on the requesting session
     * @throws PeerTransportException When the request has no deadline or the reply is invalid
     * @throws ClusterDisabledException When cluster mode is disabled
     * @throws ClusterConfigurationException When the node config is missing or invalid
     * @throws EnvException When a cluster env value cannot be read
     * @throws RandomException When the peer transport cannot obtain entropy
     */
    private function onLeaderCommandReceived(PeerNodeSession $held, PeerLeaderCommandDTO $frame, PeerRequestReply $reply): void
    {
        $deadlineAtMs = $reply->deadlineAtMs ?? throw new PeerTransportException('Leader command has no deadline');
        $commands = Hilos::$cluster?->leaderCommands();
        if ($commands === null) {
            $reply->refuse(DeliveryRefusalReason::NotLeader);
            return;
        }

        $reply->defer();
        $commands->execute(
            $frame,
            $deadlineAtMs,
            function (
                NodeAdmissionOutcome|NodePlacementModeOutcome|NodeUncordonOutcome|VoterChangeOutcome|ClusterLeaderCommandEnd $outcome,
            ) use ($held, $frame, $reply, $deadlineAtMs): void {
                if (!$this->isCurrentPeerSession($held)) {
                    return;
                }
                if (!$outcome instanceof ClusterLeaderCommandEnd) {
                    $reply->done(
                        new PeerLeaderCommandResultDTO($frame, $outcome),
                        ClusterLeaderCommands::refusedBeforeEffect($outcome) ? null : fn (): bool =>
                            $this->requestTimeMs() < $deadlineAtMs && $this->leadsCommandTerm($frame->authorityTerm),
                    );
                    return;
                }
                match ($outcome) {
                    ClusterLeaderCommandEnd::Expired => $reply->expired(),
                    ClusterLeaderCommandEnd::NotLeader => $reply->refuse(DeliveryRefusalReason::NotLeader),
                    default => $reply->unknown(),
                };
            },
        );
    }

    /**
     * Carries out a placement mode order of the leader and answers with the mode this node is in.
     *
     * A node that prepares to stop, a node without placement and a sender that is not the leader of
     * the term it names are refused as not from a leader, and nothing is written.
     *
     * @param PeerNodeSession $held Authenticated source generation
     * @param PeerPlacementModeDTO $frame Received placement mode order
     * @param PeerRequestReply $reply Answer on the requesting session
     * @throws PeerTransportException When the request outcome cannot carry the placement mode status
     */
    private function onPlacementModeReceived(PeerNodeSession $held, PeerPlacementModeDTO $frame, PeerRequestReply $reply): void
    {
        if ($this->placement?->acceptsLeaderCommand($held->nodeId, $frame->authorityTerm) !== true) {
            $reply->refuse(DeliveryRefusalReason::NotLeader);
            return;
        }
        $outcome = $this->carryOutPlacementMode($frame, $held->nodeId);
        try {
            $this->announcePlacementMode();
        } catch (RandomException) {
            // The journal has it. Left to travel, it would stop nobody: the reply answers what its handler
            // throws with a refusal, and a refusal says that the mode did not change.
        }
        if ($outcome->reason === null) {
            $reply->done($outcome->reply);
        } else {
            $reply->refuse($outcome->reason);
        }
    }

    /**
     * Brings this node into the ordered placement mode, for a received order and for the leader's own node alike.
     *
     * An order no later than the revision this node is at changes nothing and is answered with the
     * present state. A later one is written to disk first; a failed write leaves the mode as it was
     * and refuses the order. Once the file is written the mode has changed: the memory of the node
     * follows, and the answer is the new state. Announcing it ({@see self::announcePlacementMode()}) is
     * left to the caller, because no failure of it may change this answer.
     *
     * @param PeerPlacementModeDTO $order Mode, revision and authority term of the order
     * @param string $leaderId Leader that ordered, for the log
     * @return PeerRequestOutcome Done with the state this node is in, or the refusal
     */
    private function carryOutPlacementMode(PeerPlacementModeDTO $order, string $leaderId): PeerRequestOutcome
    {
        if ($this->preparingShutdown || $this->placement === null || Hilos::$cluster === null) {
            return new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader);
        }
        $state = Hilos::$cluster->localPlacementMode();
        if ($order->revision > $state->revision) {
            $ordered = new NodePlacementModeState($order->mode, $order->revision);
            $by = "by order of leader '{$leaderId}', term {$order->authorityTerm}";
            try {
                new NodePlacementModeStore()->save($ordered);
            } catch (EnvException | FileWriteException | FileMoveException | JsonException $failure) {
                Logger::warning(
                    "Placement mode: this node stays {$state->mode->value}, revision {$state->revision}: "
                    . "{$ordered->mode->value}, revision {$ordered->revision}, {$by} could not be written down: {$failure->getMessage()}",
                );
                return new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed);
            }
            Hilos::$cluster->registerLocalPlacementMode($ordered);
            Logger::info(
                "Placement mode: this node went from {$state->mode->value} to {$ordered->mode->value}, revision {$ordered->revision}, {$by}",
            );
            $state = $ordered;
        }

        return new PeerRequestOutcome(DeliveryOutcome::Done, reply: new PeerPlacementModeStatusDTO($state->mode, $state->revision));
    }

    /**
     * Publishes the placement mode this node is in. A mode already published is not published again, so an
     * order that was refused or changed nothing announces nothing.
     *
     * Every failure is written to the log, and only an entropy refusal goes on to the caller.
     *
     * @throws RandomException When the end of a recipient's session cannot obtain entropy
     */
    private function announcePlacementMode(): void
    {
        $state = Hilos::$cluster?->localPlacementMode() ?? NodePlacementModeState::initial();
        try {
            $this->membershipTopic->publishPlacement($state->mode, $state->revision);
        } catch (ClusterException | RandomException $failure) {
            Logger::warning(
                "Placement mode: this node is {$state->mode->value}, revision {$state->revision}, "
                . "and could not announce it to its peers: {$failure->getMessage()}",
            );
            if ($failure instanceof RandomException) {
                throw $failure;
            }
        }
    }

    /**
     * {@inheritDoc}
     *
     * @param string $nodeId Node whose placement mode is ordered
     * @param PeerPlacementModeDTO $order Mode, revision and authority term of the order
     * @param Closure(PeerRequestOutcome): void $onOutcome Told once, on a later master turn
     * @param Closure(): bool $mayAdmit Whether the leader that decided the order still stands behind it
     * @throws RandomException When peer request admission or writer cleanup cannot obtain entropy
     */
    public function orderPlacementMode(string $nodeId, PeerPlacementModeDTO $order, Closure $onOutcome, Closure $mayAdmit): void
    {
        $held = $this->sessions[$nodeId] ?? null;
        $this->request(
            $nodeId,
            $order,
            $onOutcome,
            fn (): bool => !$this->preparingShutdown && $held !== null && $this->isCurrentPeerSession($held) && $mayAdmit(),
        );
    }

    /**
     * @internal Sends one command to the selected leader on the session chosen here.
     *
     * @param string $leaderId Leader selected by the caller
     * @param PeerLeaderCommandDTO $frame Command and the authority term that was selected
     * @param int $deadlineAtMs Caller's absolute UTC upper limit for entering the decision
     * @param Closure(NodeAdmissionOutcome|NodePlacementModeOutcome|NodeUncordonOutcome|VoterChangeOutcome|ClusterLeaderCommandEnd): void $onOutcome
     *        Told once on a later master turn
     * @throws RandomException When session lookup or peer request admission cannot obtain entropy
     */
    public function forwardLeaderCommand(string $leaderId, PeerLeaderCommandDTO $frame, int $deadlineAtMs, Closure $onOutcome): void
    {
        $held = $this->sessionForAdmission($leaderId);
        if ($this->deliveryNodeId === $leaderId && $this->deliverySession !== $held) {
            $held = null;
        }
        $admissionEnd = ClusterLeaderCommandEnd::NotDelivered;
        $sentWire = null;
        $sameAuthority = static function () use ($leaderId, $frame): bool {
            $leadership = Hilos::$cluster?->leadership();
            return $leadership instanceof LeadershipTerm && $leadership->leaderId() === $leaderId
                && $leadership->term() === $frame->authorityTerm;
        };
        $this->sendRequest(
            $held,
            $frame,
            function (PeerRequestOutcome $result) use ($held, $frame, $sameAuthority, $onOutcome, &$admissionEnd, &$sentWire): void {
                $reply = $result->reply;
                $onOutcome(match (true) {
                    $result->outcome === DeliveryOutcome::NotDelivered => $admissionEnd,
                    $result->outcome === DeliveryOutcome::Expired => ClusterLeaderCommandEnd::Expired,
                    $result->outcome === DeliveryOutcome::Refused && $result->reason === DeliveryRefusalReason::NotLeader =>
                        ClusterLeaderCommandEnd::NotLeader,
                    $result->outcome === DeliveryOutcome::Done && $reply instanceof PeerLeaderCommandResultDTO && $reply->matchesRequest($frame)
                        => $this->leaderCommandOutcome($reply, $held, $sentWire, $sameAuthority),
                    default => ClusterLeaderCommandEnd::Unknown,
                });
            },
            function (PeerRequestWire $wire, PeerPendingRequest $pending) use ($held, $frame, $sameAuthority, &$admissionEnd, &$sentWire): bool {
                $sentWire = $wire;
                return $this->sendPackedToSession(
                    $held,
                    $frame,
                    $wire->line($frame),
                    mayAdmit: function () use ($held, $wire, $sameAuthority, &$admissionEnd): bool {
                        if (!$sameAuthority()) {
                            $admissionEnd = ClusterLeaderCommandEnd::NotLeader;
                            return false;
                        }
                        if ($this->requestTimeMs() >= $wire->deadlineAtMs) {
                            $admissionEnd = ClusterLeaderCommandEnd::Expired;
                            return false;
                        }
                        return !$this->preparingShutdown && $this->isCurrentPeerSession($held);
                    },
                    request: $pending,
                ) !== PeerSendAdmission::Refused;
            },
            deadlineAtMs: $deadlineAtMs,
        );
    }

    /**
     * A proved refusal survives the transport allowance. An acceptance must still agree with
     * any direct observation of the target's run at the node that opened the request.
     *
     * @param PeerLeaderCommandResultDTO $reply Reply matching the command, term, exact target and the fields of that command
     * @param ?PeerNodeSession $held Session selected for the request
     * @param ?PeerRequestWire $wire Coordinates actually sent
     * @param Closure(): bool $sameAuthority Whether the selected leader and term still hold
     * @return NodeAdmissionOutcome|NodePlacementModeOutcome|NodeUncordonOutcome|VoterChangeOutcome|ClusterLeaderCommandEnd
     *     Decision or lost confirmation
     */
    private function leaderCommandOutcome(
        PeerLeaderCommandResultDTO $reply, ?PeerNodeSession $held, ?PeerRequestWire $wire, Closure $sameAuthority,
    ): NodeAdmissionOutcome|NodePlacementModeOutcome|NodeUncordonOutcome|VoterChangeOutcome|ClusterLeaderCommandEnd {
        $outcome = $reply->outcome;
        $matches = match ($reply->request->command) {
            CliCommands::CLUSTER_CORDON => $outcome instanceof NodePlacementModeOutcome,
            CliCommands::CLUSTER_UNCORDON => $outcome instanceof NodeUncordonOutcome,
            CliCommands::CLUSTER_JOIN => $outcome instanceof NodeAdmissionOutcome,
            CliCommands::CLUSTER_VOTE_GRANT, CliCommands::CLUSTER_VOTE_REVOKE, ClusterCommandConstants::VOTE_STATUS_COMMAND =>
                $outcome instanceof VoterChangeOutcome,
        };
        if (!$matches) {
            return ClusterLeaderCommandEnd::Unknown;
        }
        if (ClusterLeaderCommands::refusedBeforeEffect($outcome)) {
            return $outcome;
        }
        if ($held === null || !$this->isCurrentPeerSession($held) || $wire === null
            || $this->requestTimeMs() >= $wire->deadlineAtMs || !$sameAuthority()) {
            return ClusterLeaderCommandEnd::Unknown;
        }
        if ($outcome instanceof NodeAdmissionOutcome && $outcome->isAccepted()) {
            $nodeId = $reply->request->nodeId;
            $start = match (true) {
                $nodeId === $this->localIdentity->nodeId => $this->localStart,
                $this->hasActiveRoute($nodeId) => $this->registry()?->node($nodeId)?->start,
                default => null,
            };
            if ($start !== null && !$outcome->matchesAccepted($nodeId, $start)) {
                return ClusterLeaderCommandEnd::Unknown;
            }
        }
        return $outcome;
    }

    /**
     * @internal Tests local leadership before a decision and before confirming its effect.
     *
     * @param int $term Term addressed by the command
     * @return bool Whether this node can answer as leader of that term
     * @throws EnvException When a cluster env value cannot be read
     */
    public function leadsCommandTerm(int $term): bool
    {
        $leadership = Hilos::$cluster?->leadership();
        return $this->hasConsensusParticipation() && !$this->preparingShutdown && $leadership instanceof LeadershipTerm && $leadership->amLeader()
            && $leadership->leaderId() === $this->localIdentity->nodeId && $leadership->term() === $term;
    }

    /**
     * {@inheritDoc}
     *
     * @param string $nodeId Node to ask about
     * @return ?object The same object for as long as that session lives, null without a session
     */
    public function placementModeSession(string $nodeId): ?object
    {
        $held = $this->sessions[$nodeId] ?? null;

        return $held !== null && $this->isCurrentPeerSession($held) ? $held : null;
    }

    /**
     * @param string $nodeId Drain source
     * @return ?string Start of the local process or the current working peer
     */
    public function drainStart(string $nodeId): ?string
    {
        if ($this->preparingShutdown || $this->drainSource === null) {
            return null;
        }
        if ($nodeId === $this->localIdentity->nodeId) {
            return $this->localStart;
        }
        $held = $this->sessions[$nodeId] ?? null;
        return $held !== null && !$held->announcedLeave && $this->isCurrentPeerSession($held) && $this->hasActiveRoute($nodeId)
            ? $held->remoteStart : null;
    }

    /**
     * @param string $nodeId Drain source
     * @param PeerNodeDrainDTO $request Exact operation and block
     * @param Closure(PeerRequestOutcome): void $reply Outcome, possibly inline on this node
     * @param Closure(): bool $mayAdmit Confirmation by the leader of the term, majority and source facts
     * @throws RandomException When request admission cannot obtain entropy
     */
    public function requestDrain(string $nodeId, PeerNodeDrainDTO $request, Closure $reply, Closure $mayAdmit): void
    {
        if (!$mayAdmit() || $this->drainStart($nodeId) !== $request->start) {
            $reply(new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
            return;
        }
        if ($nodeId === $this->localIdentity->nodeId) {
            $apply = function () use ($request, $reply, $mayAdmit): void {
                if (!$mayAdmit() || !$this->acceptsDrain($request, null)) {
                    $reply(new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
                    return;
                }
                $reply($this->drainSource->apply($request));
            };
            if ($request->action === PeerNodeDrainDTO::READ && $this->drainSource?->collecting()) {
                $this->drainSource->afterCollection($apply);
                return;
            }
            if ($request->cursor === 0 || $this->dialLoop === null) {
                $apply();
                return;
            }
            $work = $this->dialLoop->createReadyWork(static function () use ($apply, &$work): void {
                $work->close();
                $apply();
            });
            $work->markReady();
            return;
        }

        $held = $this->sessions[$nodeId];
        $current = fn (): bool => $this->isCurrentPeerSession($held) && $this->drainStart($nodeId) === $request->start && $mayAdmit();
        $this->request($nodeId, $request, static function (PeerRequestOutcome $outcome) use ($reply, $request, $current): void {
            $answer = $outcome->reply;
            if ($outcome->outcome === DeliveryOutcome::Done
                && (!$current() || !$answer instanceof PeerNodeDrainStatusDTO || !$answer->matchesRequest($request))) {
                $outcome = new PeerRequestOutcome(DeliveryOutcome::Unknown);
            }
            $reply($outcome);
        }, $current);
    }

    /**
     * @param PeerNodeSession $held Session that supplied the request
     * @param PeerNodeDrainDTO $request Leader's operation
     * @param PeerRequestReply $reply Answer on that session
     * @throws PeerTransportException When the reply cannot carry the source status
     */
    private function onNodeDrainReceived(PeerNodeSession $held, PeerNodeDrainDTO $request, PeerRequestReply $reply): void
    {
        if (!$this->acceptsDrain($request, $held)) {
            $reply->refuse(DeliveryRefusalReason::NotLeader);
            return;
        }
        if ($request->action === PeerNodeDrainDTO::READ && $this->drainSource->collecting()) {
            $withdraw = $this->drainSource->afterCollection(function () use ($held, $request, $reply): void {
                if ($reply->isDeferredInSession() && !$this->expireIncomingRequestIfDue($reply)) {
                    $reply->handle(fn () => $this->onNodeDrainReceived($held, $request, $reply), resume: true);
                }
            });
            $reply->defer($withdraw);
            return;
        }
        $outcome = $this->drainSource->apply($request);
        if ($outcome->reason !== null) {
            $reply->refuse($outcome->reason);
        } elseif ($outcome->outcome === DeliveryOutcome::Done) {
            $reply->done($outcome->reply, fn (): bool => $this->acceptsDrain($request, $held)
                && $this->drainSource->stillCurrent($outcome->reply));
        } else {
            $reply->unknown();
        }
    }

    private function acceptsDrain(PeerNodeDrainDTO $request, ?PeerNodeSession $held): bool
    {
        $mode = Hilos::$cluster?->localPlacementMode();
        if ($this->preparingShutdown || $this->drainSource === null || $request->start !== $this->localStart
            || $mode?->mode !== NodePlacementMode::Blocked || $mode->revision !== $request->revision) {
            return false;
        }
        if ($held !== null) {
            return !$held->announcedLeave && $this->isCurrentPeerSession($held) && $this->hasActiveRoute($held->nodeId)
                && $this->placement?->acceptsLeaderCommand($held->nodeId, $request->authorityTerm) === true;
        }
        try {
            return $this->leadsCommandTerm($request->authorityTerm) && Hilos::$cluster->leadership()->hasQuorum();
        } catch (EnvException) {
            return false;
        }
    }

    /**
     * {@inheritDoc}
     *
     * @return int Heartbeats sent so far, in every term this node led; 0 on a node with no consensus
     */
    public function leaderHeartbeatsSent(): int
    {
        return $this->coordinator?->heartbeatsSent() ?? 0;
    }

    /**
     * A link becomes the working one at the end of the hand-over, so a session still in it has no route yet;
     * nor has a session that lost its writer.
     *
     * @param string $nodeId Node to ask about
     * @return bool Whether a working link carries the current session with the node; always true for the local node
     */
    public function hasActiveRoute(string $nodeId): bool
    {
        return $nodeId === $this->localIdentity->nodeId || $this->hasActiveLinkToNode($nodeId);
    }

    /**
     * Joins the stages of one handshake: this node's own dial, the candidate, its wait for the end of the
     * previous session, and the new session until its node is online.
     *
     * @param string $nodeId Node to ask about
     * @return bool Whether a link or a session with the node is on its way to work
     */
    public function hasHandshakeInProgress(string $nodeId): bool
    {
        $candidate = $this->candidateLinks[$nodeId] ?? null;

        return ($candidate !== null && !$candidate->shouldClose())
            || isset($this->waitingForReaders[$nodeId])
            || (isset($this->sessions[$nodeId]) && $this->registry()?->isOnline($nodeId) !== true)
            || $this->hasDialInProgressTo($nodeId);
    }

    /**
     * Remembers why this node refused a handshake. A later refusal under the same name takes its place, at the
     * end of the order, and a handshake that brings the node in clears it.
     *
     * @param string $nodeId Name that both the peer's certificate and its handshake frame give
     * @param string $reason Reason the link was refused with
     */
    public function recordHandshakeRefusal(string $nodeId, string $reason): void
    {
        unset($this->handshakeRefusals[$nodeId]);
        $this->handshakeRefusals[$nodeId] = $reason;
        if (count($this->handshakeRefusals) > self::MAX_HANDSHAKE_REFUSALS) {
            unset($this->handshakeRefusals[array_key_first($this->handshakeRefusals)]);
        }
    }

    /**
     * Knows only what this node refused itself: a peer that refuses this node closes the link and gives no reason.
     *
     * @param string $nodeId Node to ask about
     * @return ?string Reason of the last refusal still remembered, null without one
     */
    public function lastHandshakeRefusal(string $nodeId): ?string
    {
        return $this->handshakeRefusals[$nodeId] ?? null;
    }

    /**
     * A seed is known by its name once a link has named it, and by its address from the start.
     *
     * @param string $nodeId Node to ask about
     * @return bool True for this node, an initial voter or a seed
     */
    public function isStartupKnownNode(string $nodeId): bool
    {
        $initialVoter = $this->coordinator?->isInitialVoter($nodeId) ?? in_array($nodeId, $this->initialVoters, true);
        if ($nodeId === $this->localIdentity->nodeId || $initialVoter
            || array_any($this->seedDials, static fn (PeerDial $dial): bool => $dial->remoteNodeId === $nodeId)) {
            return true;
        }
        $address = $this->registry()?->node($nodeId)?->address?->toString();

        return $address !== null && array_any($this->seeds, static fn (PeerAddress $seed): bool => $seed->toString() === $address);
    }

    /**
     * @param string $nodeId Node to ask about
     * @return bool Whether the saved set names the live pair; false on a node that runs no consensus
     */
    public function isVoter(string $nodeId): bool
    {
        return $this->coordinator?->isVoter($nodeId) ?? false;
    }

    /**
     * Carries the order out on this node and announces the mode, then tells the outcome. An entropy refusal of
     * the announcement goes on up to stop the node, after the outcome was told. Work waiting for a node is woken
     * last, when the order opened this one, so that nothing about it can change or withhold the outcome.
     *
     * @param PeerPlacementModeDTO $order Mode, revision and authority term of the order
     * @param Closure(PeerRequestOutcome): void $onOutcome Told once, inside this call
     * @throws RandomException When announcing the new mode to the peers cannot obtain entropy
     */
    public function applyPlacementModeOrder(PeerPlacementModeDTO $order, Closure $onOutcome): void
    {
        if (!$this->hasConsensusParticipation()) {
            $onOutcome(new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader));
            return;
        }
        $before = $this->nodePlacementReading($this->localIdentity->nodeId);
        $outcome = $this->carryOutPlacementMode($order, $this->localIdentity->nodeId);
        try {
            $this->announcePlacementMode();
        } finally {
            $onOutcome($outcome);
        }
        $this->wakePlacementOnceOpen($this->localIdentity->nodeId, $before);
    }

    /**
     * An exact-session withdrawal can pass held orders at the next membership version.
     *
     * @internal
     * @param PeerNodeSession $held Authenticated source generation
     * @param PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame Membership frame awaiting application
     * @return ?int Term of the accepted leading claim this frame withdraws
     */
    public function placementReleaseTerm(PeerNodeSession $held, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame): ?int
    {
        if ($frame->topic !== PeerTopicName::Membership || $held->identity?->role !== NodeRole::Master || !$this->isCurrentPeerSession($held)) {
            return null;
        }
        $claim = match (true) {
            $frame instanceof PeerTopicChangeDTO && $frame->change instanceof MembershipChange => $frame->change->value,
            $frame instanceof PeerTopicSnapshotDTO && $frame->picture instanceof MembershipPicture => $frame->picture->leadership,
            default => null,
        };
        if (!$claim instanceof MembershipLeadershipClaim || $claim->leads) {
            return null;
        }
        $copy = $this->membershipTopic->copyFor($held);
        if ($copy?->isFreshFor($held) !== true || $frame->version !== $copy->version + 1 || !$copy->picture instanceof MembershipPicture) {
            return null;
        }
        $current = $copy->picture->leadership;
        if ($current?->leads !== true || $current->term > $claim->term) {
            return null;
        }
        // A newer membership observation can precede the takeover of the hosted work.
        if ($this->placement?->isPlacingAuthority($held->nodeId, $current->term) === true) {
            return $current->term;
        }
        $authority = $this->membershipLeadership ?? $this->coordinator;
        if ($authority !== null && ($authority->term() > $claim->term
            || ($authority->leaderId() !== null && $authority->leaderId() !== $held->nodeId))) {
            return null;
        }
        return $current->term;
    }

    /**
     * @param PeerNodeSession $held Session whose master supplied the claim
     * @param MembershipLeadershipClaim $claim Authority in its accepted snapshot or change
     * @param ?int $revokedTerm Term of the leading claim withdrawn by this version
     * @param bool $snapshot Whether the claim also establishes the current state after a handshake
     * @throws EventLoopException When a native placement deadline cannot be armed
     */
    private function applyPlacementClaim(
        PeerNodeSession $held, MembershipLeadershipClaim $claim, ?int $revokedTerm, bool $snapshot = false,
    ): void {
        if ($held->identity?->role !== NodeRole::Master || !$this->isCurrentPeerSession($held)) {
            return;
        }
        $version = $this->rtClaimRefusalVersions[$held] ?? null;
        if ($version !== null && (!$claim->leads || $version->term !== $claim->term)) {
            $this->forgetRtClaimRefusalVersion($held);
        }
        $applied = $this->appliedRtClaimRefusals;
        if ($applied !== null && ($claim->term > $applied->term || ($applied->nodeId === $held->nodeId
            && ($applied->start !== $held->remoteStart || (!$claim->leads && $claim->term === $applied->term))))) {
            $this->retireAppliedRtClaimRefusals();
        }
        if ($claim->leads) {
            if ($this->membershipLeadership !== null) {
                $this->placement?->onPlacingLeaderReturn($held->nodeId, $claim->term);
            }
            return;
        }
        // A winning heartbeat can overtake its campaign's numbered announcement.
        if (!$snapshot && $revokedTerm === null && $this->coordinator?->leaderId() === $held->nodeId
            && $this->coordinator->term() === $claim->term) {
            return;
        }
        $this->placement?->onPlacementRelease(
            $held->nodeId, self::monotonicNow(), $snapshot ? null : $claim->term, $revokedTerm,
        );
        if ($this->protectedMode instanceof ProtectedModeSyncScheduler) {
            $this->protectedMode->noteSlaveSyncChanged();
        }
    }

    /**
     * Routes a received placement request to the placement coordinator for the leader to place.
     *
     * @param PeerNodeSession $held Authenticated source generation
     * @param PeerPlacementRequestDTO $frame Received placement-request frame
     * @param PeerRequestReply $reply Answer on the requesting session
     * @throws Throwable When placement leaves the request handler with an unhandled failure
     */
    private function onPlacementRequestReceived(PeerNodeSession $held, PeerPlacementRequestDTO $frame, PeerRequestReply $reply): void
    {
        if ($this->preparingShutdown || $this->placement === null) {
            $reply->refuse(DeliveryRefusalReason::NotLeader);
            return;
        }
        $this->placement->onPlacementRequest($held->nodeId, $frame, $reply);
    }

    /**
     * Hands an authenticated peer restart request to this node's master.
     *
     * @param PeerNodeSession $held Authenticated source generation
     * @param PeerAgentRestartDTO $frame Received restart request
     * @param PeerRequestReply $reply Answer on the requesting session
     * @throws EnvException When the leader id cannot be read
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws PeerTransportException When the reply declares the data lane
     */
    private function onAgentRestartReceived(PeerNodeSession $held, PeerAgentRestartDTO $frame, PeerRequestReply $reply): void
    {
        if ($this->preparingShutdown || $this->placement === null) {
            $reply->refuse(DeliveryRefusalReason::NotLeader);
            return;
        }
        if ($frame->nodeId === $this->localIdentity->nodeId && $this->holdRtClaimRefusalOrder($held, $frame, $reply)) {
            return;
        }
        $this->runPeerAgentRestart($held->nodeId, $frame, $reply, null);
    }

    /**
     * @param string $from Authenticated node that sent the request
     * @param PeerAgentRestartDTO $frame Request that reached its executing node
     * @param PeerRequestReply $reply Answer on the requesting session
     * @param ?Closure(): bool $route Original return session for the command result
     * @throws EnvException When the leader id cannot be read
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws PeerTransportException When the reply declares the data lane
     */
    private function runPeerAgentRestart(string $from, PeerAgentRestartDTO $frame, PeerRequestReply $reply, ?Closure $route): void
    {
        if (!$this->hasConsensusParticipation()) {
            $reply->refuse(DeliveryRefusalReason::NotLeader);
            return;
        }
        if ($frame->inPlace && $from !== $this->placement?->knownLeaderId()) {
            Logger::warning("Dropping in-place agent restart from non-leader node '{$from}'");
            $reply->refuse(DeliveryRefusalReason::NotLeader);
            return;
        }
        if ($this->agentRestartDoor === null) {
            $reply->refuse(DeliveryRefusalReason::HandlerFailed);
            return;
        }
        $this->agentRestartDoor->requestPeerAgentRestart($frame, $route);
        // The leader reads the answer as "this node's picture already shows the restart".
        $reply->done(afterAgent: PeerLink::orderAgentId($frame->agentType, $frame->agentIndex));
    }

    /**
     * @param PeerLink $link Link the probe arrived on
     * @param PeerClockProbeDTO $frame Incoming correlated question
     * @throws RandomException When sending the clock reply encounters an entropy refusal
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
        if ($this->protectedMode !== $coordinator) {
            if ($this->protectedMode instanceof ProtectedModeSyncScheduler) {
                $remaining = $this->protectedMode->retireSlaveSync();
                if ($remaining !== null) {
                    $this->freezeTopic->queueRetirement($remaining);
                }
            }
            $this->directLiftNotice = null;
            $this->localProtectedModeReportBasis = null;
        }
        $this->protectedMode = $coordinator;
        if ($coordinator instanceof ProtectedModeSyncScheduler) {
            if ($this->preparingShutdown) {
                $coordinator->prepareSlaveSyncShutdown();
            } elseif ($this->dialLoop !== null) {
                $coordinator->attachSlaveSyncEventLoop($this->dialLoop);
            }
        }
    }

    /** @return bool Finite slave-sync work that the master must dispatch before waiting */
    public function hasProtectedModeSyncReadyWork(): bool
    {
        return $this->protectedMode instanceof ProtectedModeSyncScheduler && $this->protectedMode->hasSlaveSyncReadyWork();
    }

    /** @return bool Whether a ready or already queued coordinator needs its share of this dispatch */
    private function hasProtectedModeSyncDemand(): bool
    {
        return $this->protectedMode instanceof ProtectedModeSyncScheduler && $this->protectedMode->hasSlaveSyncReadyWork(includeQueued: true);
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
        foreach ($this->acceptProtectedModeNodeReport($link, $frame, $this->protectedModeReportEpoch()) as $_) {
        }
    }

    /**
     * @return int Authority epoch at the boundary of one exact link's diagnostic assembly
     * @throws EnvException When the consensus configuration is invalid
     * @throws PeerTransportException When the cached phase cannot form a report
     */
    public function protectedModeReportEpoch(): int
    {
        $this->refreshProtectedModeReportAuthority();
        return $this->protectedModeReportEpoch;
    }

    /** @return Closure(Generator<int, ?int>): void Stable freeze retirement owner for this peer reader */
    public function protectedModeReportRetirement(): Closure
    {
        return $this->freezeTopic->retirementOwner() ?? static function (Generator $release): void {};
    }

    /**
     * @param PeerLink $link Exact link whose complete diagnostic report was prepared
     * @param PeerProtectedModeNodeReportDTO $frame Complete checked diagnostic facts
     * @param int $epoch Authority that held while the original report was received
     * @return Generator<int, int> Paid comparison and atomic publication if the original basis survives
     * @throws EnvException When the consensus configuration is invalid
     * @throws PeerTransportException When invalidating a malformed cached snapshot
     */
    public function acceptProtectedModeNodeReport(PeerLink $link, PeerProtectedModeNodeReportDTO $frame, int $epoch): Generator
    {
        yield 0;
        $from = $link->remoteIdentity()?->nodeId;
        if ($this->localIdentity->role !== NodeRole::Master || $from === null || $this->activeLinkToNode($from) !== $link) {
            return;
        }

        $previous = $this->protectedModeNodeReports[$from] ?? null;
        if ($from !== $this->protectedModeReportLeaderId || $this->protectedModeReportTerm === null || $frame->term !== $this->protectedModeReportTerm
            || !$frame->hasPendingList()) {
            if ($previous?->hasPendingList() !== true && $previous?->phase === $frame->phase) {
                return;
            }
            $frame = new PeerProtectedModeNodeReportDTO($frame->phase, null, null, null, null);
        } elseif ($previous !== null && (yield from $frame->sameFacts($previous))) {
            return;
        }
        yield 0;
        if ($this->protectedModeReportEpoch() !== $epoch || $this->activeLinkToNode($from) !== $link) {
            return;
        }
        $this->protectedModeNodeReports[$from] = $frame;
        ++$this->protectedModeInboxRevision;
        $this->nodeReportWake?->markReady();
    }

    /**
     * @param PeerNodeSession $held Authenticated source generation
     * @param PeerProtectedModeEnableDTO $frame Incoming enable request
     * @param PeerRequestReply $reply Answer on the requesting session
     * @throws EnvException When current leadership cannot be read
     * @throws RtActionsCollectionNameNullException When the collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws EventLoopException When local work cannot be scheduled
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     */
    private function onProtectedModeEnableReceived(PeerNodeSession $held, PeerProtectedModeEnableDTO $frame, PeerRequestReply $reply): void
    {
        if (!$this->acceptsProtectedModeRequest($held, $frame->authorityTerm)) {
            $reply->refuse(DeliveryRefusalReason::NotLeader);
            return;
        }
        if ($this->protectedMode === null) {
            $reply->refuse(DeliveryRefusalReason::FreezeUnavailable);
            return;
        }
        $this->protectedMode->onEnable($held->nodeId, $frame->data, $held, $reply);
    }

    /**
     * @param PeerNodeSession $held Authenticated source generation
     * @param PeerProtectedModeDisableDTO $frame Incoming release request
     * @param PeerRequestReply $reply Answer on the requesting session
     * @throws EnvException When current leadership cannot be read
     * @throws RtActionsCollectionNameNullException When the collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function onProtectedModeDisableReceived(PeerNodeSession $held, PeerProtectedModeDisableDTO $frame, PeerRequestReply $reply): void
    {
        if (!$this->acceptsProtectedModeRequest($held, $frame->authorityTerm)) {
            $reply->refuse(DeliveryRefusalReason::NotLeader);
            return;
        }
        if (!$frame->data->hasReleaseCondition(clustered: true)) {
            $reply->refuse(DeliveryRefusalReason::FreezeMismatch);
            return;
        }
        if ($this->protectedMode === null) {
            $reply->refuse(DeliveryRefusalReason::FreezeUnavailable);
            return;
        }
        $this->protectedMode->onPeerDisable($held, $frame->authorityTerm, $frame->data, $reply);
    }

    /**
     * @param PeerNodeSession $held Exact requesting session
     * @param int $term Authority named by the request
     * @return bool Whether this node can admit the request under that authority
     * @throws EnvException When current leadership cannot be read
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     * @throws EventLoopException When the local work deadline cannot be scheduled
     */
    private function acceptsProtectedModeRequest(PeerNodeSession $held, int $term): bool
    {
        return !$this->preparingShutdown && $this->isCurrentPeerSession($held)
            && $this->freezeTerm() === $term && $this->freezeAuthorityId() === $this->localIdentity->nodeId;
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

    /** @return Generator<int, ?PeerNodeSession> Exact session slots present at the start of freeze observation */
    public function freezeObserverCandidates(): Generator
    {
        return $this->peerTopicSessionCandidates();
    }

    /**
     * @param Closure(Generator<int, ?int>): void $retire Retirement on the entry coordinator's budget
     * @return Generator<int, string> Ordered nodes with an exact working route at the start of this entry
     */
    public function freezeEntryCandidates(Closure $retire): Generator
    {
        $cohort = new FreezeRouteCohort($this->sessionSequence, $this->protectedModeRouteRevision, $retire);
        $this->freezeRouteCohort = WeakReference::create($cohort);

        return $cohort->participants(
            $this->sessionIndex ??= new SignalHoldIndex(),
            fn (int $slot): string => $this->sessionsBySlot[$slot]->nodeId,
        );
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
        $leader = $this->freezeAuthorityId();
        if ($this->localIdentity->role === NodeRole::Slave && $leader !== null && !$this->hasActiveLinkToNode($leader)) {
            return null;
        }
        return $leader;
    }

    /**
     * @return ?string Authority from consensus or fresh membership, including between session writers
     * @throws EnvException When the cluster-enabled flag value is invalid
     */
    public function freezeAuthorityId(): ?string
    {
        return $this->localIdentity->role === NodeRole::Master
            ? Hilos::$cluster?->leadership()->leaderId() : $this->membershipLeadership?->leaderId();
    }

    /** @return ?int Current positive term on a slave or a master with quorum */
    public function freezeTerm(): ?int
    {
        $term = $this->localIdentity->role === NodeRole::Slave
            ? $this->membershipLeadership?->term()
            : ($this->coordinator?->hasQuorum() ? $this->coordinator->term() : null);
        return $term !== null && $term > 0 ? $term : null;
    }

    /** @return NodeRole Local role, which determines whether to import slave window rights */
    public function localFreezeNodeRole(): NodeRole
    {
        return $this->localIdentity->role;
    }

    /**
     * @param string $nodeId Owner of the freeze facts
     * @return ?PeerNodeSession Exact current logical session, including while its writer is replaced
     */
    public function freezeSession(string $nodeId): ?PeerNodeSession
    {
        $held = $this->sessions[$nodeId] ?? null;
        return $held !== null && $this->isCurrentPeerSession($held) ? $held : null;
    }

    /**
     * @param string $nodeId Proposed recipient of a new enable
     * @return ?PeerNodeSession Exact current session with an active writer
     */
    public function workingFreezeSession(string $nodeId): ?PeerNodeSession
    {
        $writer = $this->activeLinkToNode($nodeId);
        $held = $writer?->nodeSession();
        return $held !== null && $this->isCurrentPeerSession($held, $writer) ? $held : null;
    }

    /**
     * @param PeerNodeSession $held Owner of the freeze facts
     * @return ?FreezePicture Fresh snapshot and changes from its exact session
     */
    public function freezePicture(PeerNodeSession $held): ?FreezePicture
    {
        return $this->freezeTopic->freshPictureFor($held);
    }

    /**
     * @param ?FreezeIntent $intent Current authority, target and explicit releases
     * @param ?Closure(int): void $onAccepted Registers the assigned version before fan-out
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function publishFreezeIntent(?FreezeIntent $intent, ?Closure $onAccepted = null): void
    {
        $this->freezeTopic->publishIntent($intent, $onAccepted);
    }

    /**
     * @param ?FreezeApplied $applied Fact after a local effect, or null until one exists
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function publishFreezeApplied(?FreezeApplied $applied): void
    {
        $this->freezeTopic->publishApplied($applied);
    }

    /** @return ?FreezeWindowInput Facts of this master retained by its freeze topic */
    public function localFreezeWindowInput(): ?FreezeWindowInput
    {
        return $this->freezeTopic->localWindowInput();
    }

    /**
     * @internal
     * @param PeerNodeSession $held Exact recipient of the local verification contribution
     * @return ?Closure(Closure(): void, ?Closure(): void=): void Registers a visit behind that contribution
     */
    public function pendingFreezeWindowInputVisit(PeerNodeSession $held): ?Closure
    {
        return $this->freezeTopic->pendingWindowInputVisit($held);
    }

    /**
     * @param ?FreezeWindowInput $input This node's facts, or null when their generation ends
     * @throws PeerTransportException When the local input cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function retainLocalFreezeWindowInput(?FreezeWindowInput $input): void
    {
        $this->freezeTopic->retainLocalWindowInput($input);
        $this->protectedMode?->onFreezeTopicChanged(windowChanged: true);
    }

    /**
     * @param PeerNodeSession $held Exact recipient of ready
     * @param FreezeIntent $intent Current closed target, already published by the leader
     * @return bool Whether that target has taken a position in the recipient session
     */
    public function hasPositionedFreezeIntent(PeerNodeSession $held, FreezeIntent $intent): bool
    {
        if (!$this->isCurrentPeerSession($held)) {
            return false;
        }
        return ($this->positionedFreezeIntents[$held]['intent'] ?? null) === $intent->position;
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
     * @param PeerNodeSession $held Exact working session of the current leader
     * @param int $term Authority seen when the initiator opened the request
     * @param ProtectedModeEnableSignalData $data Initiator identity and operation
     * @param Closure(PeerRequestOutcome): void $onOutcome Completion on the initiator master
     * @param ?int $deadlineAtMs Absolute upper bound supplied by the initiator
     * @throws RandomException When peer request admission or writer cleanup cannot obtain entropy
     */
    public function sendEnable(
        PeerNodeSession $held, int $term, ProtectedModeEnableSignalData $data, Closure $onOutcome, ?int $deadlineAtMs = null,
    ): void {
        $this->sendProtectedModeRequest($held, $term, new PeerProtectedModeEnableDTO($data, $term), $onOutcome, $deadlineAtMs);
    }

    /**
     * @param PeerNodeSession $held Exact working session of the current leader
     * @param int $term Authority seen when the initiator opened the request
     * @param ProtectedModeDisableSignalData $data Initiator identity and release condition
     * @param Closure(PeerRequestOutcome): void $onOutcome Completion on the initiator master
     * @param ?int $deadlineAtMs Absolute upper bound supplied by the initiator
     * @throws RandomException When peer request admission or writer cleanup cannot obtain entropy
     */
    public function sendDisable(
        PeerNodeSession $held, int $term, ProtectedModeDisableSignalData $data, Closure $onOutcome, ?int $deadlineAtMs = null,
    ): void {
        if (!$data->hasReleaseCondition(clustered: true)) {
            $onOutcome(new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::FreezeMismatch));
            return;
        }
        $this->sendProtectedModeRequest($held, $term, new PeerProtectedModeDisableDTO($data, $term), $onOutcome, $deadlineAtMs);
    }

    /**
     * @param PeerNodeSession $held Original leader session
     * @param int $term Original leader term
     * @param PeerDTO $frame Protected-mode request for that authority
     * @param Closure(PeerRequestOutcome): void $onOutcome Delivers the outcome once
     * @param ?int $deadlineAtMs Absolute upper bound supplied by the initiator
     * @throws RandomException When peer request admission or writer cleanup cannot obtain entropy
     */
    private function sendProtectedModeRequest(
        PeerNodeSession $held, int $term, PeerDTO $frame, Closure $onOutcome, ?int $deadlineAtMs,
    ): void {
        $this->sendRequest(
            $this->workingFreezeSession($held->nodeId) === $held ? $held : null,
            $frame,
            $onOutcome,
            fn (PeerRequestWire $wire, PeerPendingRequest $request): bool =>
                $this->sendPackedToSession(
                    $held,
                    $frame,
                    $wire->line($frame),
                    mayAdmit: function () use ($held, $term): bool {
                        try {
                            return !$this->preparingShutdown && $this->freezeSession($held->nodeId) === $held
                                && $this->freezeTerm() === $term && $this->freezeAuthorityId() === $held->nodeId;
                        } catch (EnvException $failure) {
                            Logger::warning("Protected mode: cannot read the request's authority: {$failure->getMessage()}");
                            return false;
                        }
                    },
                    request: $request,
                ) !== PeerSendAdmission::Refused,
            deadlineAtMs: $deadlineAtMs,
        );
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
     * @throws RandomException When a recipient cannot obtain entropy during admission or writer cleanup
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
     * @throws RandomException When peer frame admission or writer cleanup cannot obtain entropy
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

        // A cut does not change the generation that owns the reply.
        $this->sendPackedToSession($peer, $frame, $frame->toJson());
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

        // A close observer can replace the route before this writer detaches.
        $remote = $link->remoteIdentity();
        if ($remote !== null) {
            $held = $this->sessions[$remote->nodeId] ?? null;
            if ($held?->link() === $link) {
                $this->onWorkingFreezeWriterLost($held);
                $held->detachFrom($link);
                try {
                    $this->reconcileVoterSet();
                } catch (Throwable $raised) {
                    $failure ??= $raised;
                }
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
     * start number - the writer that closed, the links still bound to the session, the candidate, or an eligible
     * resume hello through its TLS continuation and confirmation - plus the link timeout,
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
        $candidate = $this->candidateLinks[$held->nodeId] ?? null;
        // An observed resume hello contributes its original time below, even after more bytes arrived.
        $liveCandidate = $candidate?->candidateIdentity() !== null && !$candidate->shouldClose()
            && !isset($held->pendingHelloReadTimes[$candidate])
            ? $candidate : null;
        foreach ([$liveCandidate, ...$held->boundLinks()] as $link) {
            if ($link?->remoteStart() === $held->remoteStart && ($heardBy === null || $link->lastHeardAt() <= $heardBy)) {
                $deadline = max($deadline, $link->silenceDeadline());
            }
        }
        foreach ($held->pendingHelloReadTimes ?? [] as $link => $heardAt) {
            if (!$link->shouldClose() && ($heardBy === null || $heardAt <= $heardBy)) {
                $deadline = max($deadline, $link->silenceDeadline($heardAt));
            }
        }

        return $deadline;
    }

    /**
     * @param string $nodeId Node reached by the new working writer
     * @param PeerLink $link Writer just installed
     */
    private function installWorkingLink(string $nodeId, PeerLink $link): void
    {
        if (($this->activeLinks[$nodeId] ?? null) !== $link) {
            $this->activeLinks[$nodeId] = $link;
            $this->hostedStopPlacement?->noteHostedHolderChange($nodeId);
            unset($this->protectedModeNodeReports[$nodeId]);
            ++$this->protectedModeRouteRevision;
            $this->nodeReportWake?->markReady();
            $held = $link->nodeSession();
            $clientSlot = $this->peerSlots[$link] ?? null;
            if ($held !== null && $clientSlot !== null && $this->isCurrentClient($clientSlot, $link)
                && $this->isCurrentPeerSession($held, $link)) {
                $slot = $this->sessionSlots[$held] ?? null;
                if ($slot !== null) {
                    $this->sessionIndex?->add($slot, $this->protectedModeRouteRevision);
                }
            }
        }
    }

    /**
     * @internal The route can be withdrawn before the session or physical link is removed.
     * @param ?PeerNodeSession $held Exact session whose working writer left or was replaced
     */
    public function onWorkingFreezeWriterLost(?PeerNodeSession $held): void
    {
        if ($held !== null) {
            $this->hostedStopPlacement?->noteHostedHolderChange($held->nodeId);
        }
        $slot = $held === null ? null : ($this->sessionSlots[$held] ?? null);
        if ($slot === null || $this->sessionIndex === null) {
            return;
        }
        $since = $this->sessionIndex->positionOf($slot);
        if ($since !== null && $since !== PHP_INT_MAX) {
            $this->freezeRouteCohort?->get()?->retainWithdrawal($slot, $since, $held->nodeId);
            $this->sessionIndex->add($slot, PHP_INT_MAX);
        }
    }

    /**
     * Takes the node's working link off the route: frames to the node no longer go out on it. This alone is no
     * departure of the node ({@see self::departNode()}).
     *
     * @param string $nodeId Node whose working link closed or whose session ended
     */
    private function dropRoute(string $nodeId): void
    {
        $this->onWorkingFreezeWriterLost(($this->activeLinks[$nodeId] ?? null)?->nodeSession());
        ++$this->protectedModeRouteRevision;
        unset($this->activeLinks[$nodeId]);
        Hilos::$cluster?->nodeDrainControl()?->sourceChanged($nodeId);
        unset($this->protectedModeNodeReports[$nodeId]);
        $this->nodeReportWake?->markReady();
        $this->protectedMode?->onFreezeTopicChanged();
    }

    /**
     * The node's session ended, and the node departs with it: once per session, whatever the reason. A working link of
     * that session still on the route - a resend buffer that overflowed, a session ended under a live link - leaves the
     * route here. The membership identity is the one its writers last certified ({@see PeerNodeSession::$identity}).
     * The replica freeze can use the session's node id even when membership is unavailable. A node that already
     * announced its own leave is offline, and the membership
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
        $now = $ended->rtReplicaLossAt ?? microtime(true);
        if ($remote !== null && $registry !== null) {
            Logger::info("Peer left: {$remote->nodeId} ({$reason->value})");
        }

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
        $notify($this->reconcileVoterSet(...));
        // The node's session is over, so its RT deltas stop arriving here and the copies this node
        // holds of its rows stop being current (HIL-711). Told outside the branch below on purpose:
        // that one is silent when the node was already marked offline by its own graceful leave, and
        // the end of a session under a node believed offline is precisely the case where replication
        // has just stopped and nothing else would say so.
        if ($ended->rtReplicaLossAt !== null || !isset($this->sessions[$ended->nodeId])) {
            $notify(static fn () => Hilos::$cluster?->rtSyncSink()?->noteNodeUnreachable($ended->nodeId, $now, $ended));
        }
        if ($remote === null || $registry === null || isset($this->sessions[$ended->nodeId])) {
            if ($failure !== null) {
                throw $failure;
            }
            return;
        }

        if ($registry->markOffline($remote->nodeId, $now)) {
            $notify(fn () => $this->coordinator?->noteMembershipChanged());
            $notify(fn () => $this->reconcilePeerDial(ClusterNode::fromIdentity($remote, false, $now)));
            $notify(fn () => $this->notifyLeft($remote, $now));
            $notify(static fn () => Hilos::$cluster?->nodeDrainControl()?->browserEntranceChanged($remote->nodeId));
        } else {
            $notify(fn () => $this->notifyAnnouncedDeparture($ended));
            // The session ended before its handshake completed, so the node was never online on it.
            if (!isset($this->sessions[$ended->nodeId]) && $registry->noteBrowserEntrance($remote->nodeId, null)) {
                $notify(static fn () => Hilos::$cluster?->nodeDrainControl()?->browserEntranceChanged($remote->nodeId));
            }
            if (!isset($this->sessions[$ended->nodeId]) && $registry->withdrawPlacementStatement($remote->nodeId)) {
                $notify(fn () => $this->notifyRecordChanged($registry, $remote->nodeId));
            }
        }

        // Fast-path leader-loss: the end of the node's session marks it offline at once, so
        // a follower can react then instead of waiting out the election timeout.
        if (!isset($this->sessions[$ended->nodeId])) {
            $notify(fn () => $this->coordinator?->noteNodeOffline($remote->nodeId));
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Claims the pending notification before an observer can reenter either departure path.
     *
     * @param PeerNodeSession $held Session whose announced leave wrote the offline row
     * @throws Throwable The original observer failure
     */
    private function notifyAnnouncedDeparture(PeerNodeSession $held): void
    {
        $notification = $held->pendingLeaveNotification;
        $held->pendingLeaveNotification = null;
        $notification?->__invoke();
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
        Hilos::$cluster?->notifyNodeLeft(ClusterNode::fromIdentity($identity, false, $now));
    }

    /**
     * Reports a stored record whose placement mode or its confirmation changed; neither a join nor a departure.
     *
     * @param ClusterRegistry $registry Registry that holds the record
     * @param string $nodeId Node whose record changed
     */
    private function notifyRecordChanged(ClusterRegistry $registry, string $nodeId): void
    {
        $record = $registry->node($nodeId);
        if ($record !== null) {
            Hilos::$cluster?->notifyNodeRecordChanged($record);
        }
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
            || ($writer !== null && !$this->isCurrentPeerSession($source, $writer))
            || ($direct !== null && $direct !== $source && $this->isCurrentPeerSession($direct))) {
            return;
        }
        $now = microtime(true);
        $identity = $entry->toIdentity();
        if (!$registry->mergeMembership($identity, $now)) {
            return;
        }

        $record = $registry->node($identity->nodeId);
        $online = $record?->online === true ? $record : null;
        $canNotify = fn (): bool => $writer === null || $this->isCurrentMembershipObservation($source, $registry, $online);
        $failure = null;
        try {
            $this->coordinator?->noteMembershipChanged();
            if (!$canNotify()) {
                return;
            }
            $this->reconcilePeerDial(ClusterNode::fromIdentity($identity, $registry->isOnline($identity->nodeId), $now));
            if (!$canNotify()) {
                return;
            }
            $this->wakeNodeDials($identity->nodeId);
        } catch (RandomException $fatal) {
            throw $fatal;
        } catch (Throwable $raised) {
            $failure = $raised;
        }

        // Synchronous effects can replace this exact record, including by completing a direct join.
        if ($record !== null && $registry->node($identity->nodeId) === $record) {
            if ($record->online && $failure === null) {
                $this->notifyJoined($identity, $now);
            } elseif (!$record->online && $canNotify()) {
                // The observer is owed the stored record even if a later membership step failed.
                try {
                    Hilos::$cluster?->notifyNodeRecordChanged($record);
                } catch (RandomException $fatal) {
                    throw $fatal;
                } catch (Throwable $raised) {
                    $failure ??= $raised;
                }
            }
        }
        if ($failure !== null) {
            throw $failure;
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
                $this->membershipTopic->recordLocal(PeerNodeEntry::fromNode($node, $this->localStart));
                return;
            }
        }
    }

    /**
     * Publishes the state this node's browser entrance is in. A state already published is not published again,
     * and a node without an entrance publishes none.
     *
     * Every failure is written to the log, and only an entropy refusal goes on to the caller.
     *
     * @throws RandomException When the end of a recipient's session cannot obtain entropy
     */
    public function announceBrowserEntrance(): void
    {
        $state = Hilos::$cluster?->localBrowserEntrance();
        if ($state === null) {
            return;
        }
        try {
            $this->membershipTopic->publishBrowserEntrance($state);
        } catch (ClusterException | RandomException $failure) {
            Logger::warning("Browser entrance: could not announce the state {$state->value} to the peers: {$failure->getMessage()}");
            if ($failure instanceof RandomException) {
                throw $failure;
            }
        }
    }

    /**
     * @param string $nodeId Master whose identity is being counted
     * @return ?string The reconciled direct master's file ID
     */
    public function liveMasterFileId(string $nodeId): ?string
    {
        $held = $this->sessions[$nodeId] ?? null;
        $node = $this->registry()?->node($nodeId);
        if ($node?->online !== true || $node->role !== NodeRole::Master || $held === null || $this->consensusWriter($held) === null) {
            return null;
        }
        $handshake = $this->peerHandshakeVoting($held);
        $membership = $this->peerMembershipVoting($held);
        if ($handshake?->state === MembershipVoting::STATE_CONFLICT || $membership?->state === MembershipVoting::STATE_CONFLICT) {
            return null;
        }
        return $handshake?->fileId;
    }

    /**
     * @param int $term Local coordinator's current term
     * @param bool $leads Leadership claim for the membership picture
     * @throws ClusterException When the local leadership claim or its addressed pictures cannot be published
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    public function publishLeadership(int $term, bool $leads): void
    {
        if (!$this->hasPeerParticipation() || ($leads && $this->coordinator?->amLeader() === false)) {
            return;
        }
        if ($this->coordinator !== null) {
            $this->observeProtectedModeReportAuthority($this->coordinator->leaderId(), $term);
        }
        $previous = $this->localRtClaimLeadership();
        $this->membershipTopic->publishLeadership($term, $leads);
        if (!$this->hasConsensusParticipation()) {
            return;
        }
        $this->protectedMode?->onFreezeTopicChanged();
        if (!$this->hasConsensusParticipation()) {
            return;
        }
        if ($previous?->term !== $term || ($leads && !$previous->leads)) {
            $this->discardEarlierRtClaimRefusalOrders($term, $leads ? $this->localIdentity->nodeId : null);
        }
        if (!$this->hasConsensusParticipation() || $previous === null || ($previous->term === $term && $previous->leads === $leads)) {
            return;
        }
        $current = $this->localRtClaimLeadership();
        if ($current?->term !== $term || $current->leads !== $leads) {
            return;
        }

        $local = $this->localRtClaimRefusalVersion;
        $this->localRtClaimRefusalVersion = null;
        $applied = $this->appliedRtClaimRefusals;
        if ($applied !== null && ($leads || $applied->term < $term || $applied->nodeId === $this->localIdentity->nodeId)) {
            $this->retireAppliedRtClaimRefusals();
        }
        if ($local?->localEffectsComplete) {
            $this->scheduleRtClaimRefusalCleanup($this->retireLocalRtClaimRefusals($local, null));
        }
        foreach ($this->rtClaimRefusalsTopics as $topic) {
            $this->replaceRtClaimRefusals($topic[self::REFUSAL_PUBLISHER], []);
        }
        if ($leads) {
            foreach ($this->sessions as $held) {
                $this->startRtClaimRefusalsTopic($held);
            }
        }
    }

    /**
     * @return ?MembershipLeadershipClaim Authority in this master's own published membership
     * @throws PeerTransportException When the local membership picture belongs to another topic
     */
    private function localRtClaimLeadership(): ?MembershipLeadershipClaim
    {
        if (!$this->hasConsensusParticipation()) {
            return null;
        }
        /** @var MembershipPicture $picture */
        $picture = $this->membershipTopic->publisher->snapshot()->picture;
        return $picture->leadership;
    }

    /**
     * Sends a consensus frame to every handshaked master peer.
     *
     * @param PeerDTO $frame Consensus frame to broadcast
     * @throws ClusterException When sending after a pending voting publication fails
     * @throws RandomException When a recipient cannot obtain entropy during admission or writer cleanup
     */
    public function broadcastToMasters(PeerDTO $frame): void
    {
        if (!$frame instanceof PeerRequestVoteDTO && !$frame instanceof PeerHeartbeatDTO) {
            $this->fanOutFrame(
                $frame, static fn (NodeIdentity $node): bool => $node->role === NodeRole::Master, $this->hasPeerParticipation(...),
            );
            return;
        }

        $send = fn () => $this->fanOutFrame(
            $frame,
            fn (NodeIdentity $node): bool => $node->role === NodeRole::Master && $this->liveMasterFileId($node->nodeId) !== null
                && (!$frame instanceof PeerRequestVoteDTO || $this->isVoter($node->nodeId)),
            fn (): bool => $this->maySendConsensusFrame($frame),
        );
        if ($frame instanceof PeerRequestVoteDTO && $this->coordinator?->voterRecord()?->term === 0) {
            $this->membershipTopic->afterVotingPublication($send);
        } else {
            $send();
        }
    }

    /** @param UploadMemoryMaster $master Existing node-wide upload owner */
    public function setUploadMemoryMaster(UploadMemoryMaster $master): void
    {
        $this->uploadMemory = $master;
        $master->setPeerServer($this, $this->localIdentity->nodeId);
    }

    /**
     * @param string $nodeId Receiver identity captured by ordered acquisition
     * @return ?PeerNodeSession Addressable upload generation, including its disconnect window
     */
    public function uploadSessionToNode(string $nodeId): ?PeerNodeSession
    {
        $held = $this->peerOwnersRetired ? null : $this->sessionForAdmission($nodeId);
        if (!$held?->acceptsUploads() || ($this->deliveryNodeId === $nodeId && $this->deliverySession !== $held)) {
            return null;
        }
        return $held;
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
     * @throws ClusterException When sending after a pending voting publication fails
     * @throws RandomException When peer frame admission or writer cleanup cannot obtain entropy
     */
    public function sendToMaster(string $nodeId, PeerDTO $frame): void
    {
        if (!$frame instanceof PeerVoteReplyDTO) {
            $this->sendToNode($nodeId, $frame, $this->hasPeerParticipation(...));
            return;
        }
        $held = $this->sessions[$nodeId] ?? null;
        $writer = $held === null ? null : $this->consensusWriter($held);
        if ($writer === null) {
            return;
        }
        $send = fn () => $this->sendToNode($nodeId, $frame, fn (): bool =>
            $this->consensusWriter($held) === $writer && $this->maySendConsensusFrame($frame));
        if ($this->coordinator?->voterRecord()?->term === 0) {
            $this->membershipTopic->afterVotingPublication($send, $held);
        } else {
            $send();
        }
    }

    /**
     * Admission needs the exact session chosen here and the leadership that wrote the record. A node
     * that prepares to stop opens no request: its peers would refuse it, and a new one at every
     * heartbeat would keep the shutdown waiting for outcomes.
     *
     * @param string $nodeId Target master node id, a voter of the record or not
     * @param VoterSetRecord $record Record to save
     * @param Closure(PeerRequestOutcome): void $onOutcome Told once, on a later master turn, unless this node prepares to stop
     * @throws RandomException When peer request admission or writer cleanup cannot obtain entropy
     */
    public function sendVoterRecord(string $nodeId, VoterSetRecord $record, Closure $onOutcome): void
    {
        if ($this->preparingShutdown) {
            return;
        }
        $held = $this->sessions[$nodeId] ?? null;
        $this->request(
            $nodeId,
            new PeerVoterRecordDTO($record),
            $onOutcome,
            fn (): bool => !$this->preparingShutdown && $held !== null && $this->isCurrentPeerSession($held)
                && $this->coordinator?->ownsVoterRecord($record) === true,
        );
    }

    /**
     * @param PeerDTO $frame Frame waiting for transport admission
     * @return bool Whether the poll, campaign, leadership or answer behind the frame still stands
     */
    private function maySendConsensusFrame(PeerDTO $frame): bool
    {
        if (!$this->hasPeerParticipation() || $this->coordinator === null) {
            return false;
        }
        return match (true) {
            $frame instanceof PeerRequestVoteDTO => $this->coordinator->ownsVoteRequest($frame),
            $frame instanceof PeerHeartbeatDTO => $frame->term === $this->coordinator->term() && $this->coordinator->amLeader(),
            $frame instanceof PeerVoteReplyDTO => $this->coordinator->ownsVoteReply($frame),
            default => false,
        };
    }

    /**
     * A probe-held request can be discarded before admission. For a held MCP reply, peer detach
     * or shutdown calls the original outcome callback with NotDelivered during cleanup.
     *
     * @param string $nodeId Destination of this request
     * @param PeerDTO $frame Request payload
     * @param Closure(PeerRequestOutcome): void $onOutcome Called once, normally on a later master turn
     * @param ?Closure(): bool $mayAdmit Permission checked when this request can enter its session
     * @param ?Closure(): void $positionAssigned Told once the request takes its session position
     * @param ?Closure(int): PeerSendAdmission $onWorking Returns a fresh work declaration to an original peer request
     * @throws RandomException When peer request admission or writer cleanup cannot obtain entropy
     */
    public function request(
        string $nodeId, PeerDTO $frame, Closure $onOutcome, ?Closure $mayAdmit = null, ?Closure $positionAssigned = null,
        ?Closure $onWorking = null,
    ): void {
        if ($frame instanceof PeerSignalDTO && $this->probeSignalGate?->matches($frame)) {
            $this->probeSignalGate->hold(
                $frame,
                fn (Closure $onOpened, Closure $onSettled): ?string => $this->admitRequest(
                    $nodeId, $frame, $onOutcome, $mayAdmit, $positionAssigned, $onOpened, $onSettled,
                    onWorking: $onWorking,
                ),
                $onOutcome,
            );
            return;
        }
        if ($frame instanceof PeerSignalDTO && ($reply = $this->probeMcpGate?->matchingReply($frame)) !== null) {
            $this->probeMcpGate->hold(
                $nodeId,
                $reply->correlationId,
                fn (Closure $onOpened): ?string => $this->admitRequest(
                    $nodeId, $frame, $onOutcome, $mayAdmit, $positionAssigned, $onOpened, onWorking: $onWorking,
                ),
                $onOutcome,
            );
            return;
        }
        $this->admitRequest($nodeId, $frame, $onOutcome, $mayAdmit, $positionAssigned, onWorking: $onWorking);
    }

    /**
     * @param string $nodeId Destination of this request
     * @param PeerDTO $frame Request payload
     * @param Closure(PeerRequestOutcome): void $onOutcome Called once on a later master turn
     * @param ?Closure(): bool $mayAdmit Permission checked when this request can enter its session
     * @param ?Closure(): void $positionAssigned Told once the request takes its session position
     * @param ?Closure(?string, int): void $onOpened Test probe records the session and opened request
     * @param ?Closure(PeerRequestOutcome, bool): void $onSettled Test probe records whether the original callback finished the send
     * @param ?Closure(int): PeerSendAdmission $onWorking Returns a fresh work declaration through the original reply
     * @return ?string Id of the session chosen for admission, or null when none was available
     * @throws RandomException When peer request admission or writer cleanup cannot obtain entropy
     */
    private function admitRequest(
        string $nodeId, PeerDTO $frame, Closure $onOutcome, ?Closure $mayAdmit, ?Closure $positionAssigned,
        ?Closure $onOpened = null, ?Closure $onSettled = null, ?Closure $onWorking = null,
    ): ?string {
        $session = $this->sessionForAdmission($nodeId);
        if ($this->deliveryNodeId === $nodeId && $this->deliverySession !== $session) {
            $session = null;
        }
        $this->sendRequest(
            $session, $frame, $onOutcome,
            fn (PeerRequestWire $wire, PeerPendingRequest $request): bool => $this->sendPackedToSession(
                $session, $frame, $wire->line($frame), $mayAdmit, $request, $positionAssigned,
            ) !== PeerSendAdmission::Refused,
            $onOpened,
            $onSettled,
            deadlineAtMs: $frame instanceof PeerVisitClaimDTO ? $frame->deadlineAtMs : null,
            onWorking: $onWorking,
        );
        return $session?->id;
    }

    /**
     * @param ?PeerNodeSession $session Exact destination selected at admission
     * @param PeerDTO $frame Request payload
     * @param Closure(PeerRequestOutcome): void $onOutcome Called once on a later master turn
     * @param Closure(PeerRequestWire, PeerPendingRequest): bool $send Packs and admits the exact request in its transport turn
     * @param ?Closure(?string, int): void $onOpened Test probe observation of the opened request
     * @param ?Closure(PeerRequestOutcome, bool): void $onSettled Test probe observation of the completed callback
     * @param ?int $deadlineAtMs Caller's absolute deadline, which can only shorten the transport deadline
     * @param ?Closure(int): PeerSendAdmission $onWorking Returns a fresh work declaration through the original reply
     * @throws RandomException When peer request admission or writer cleanup cannot obtain entropy
     */
    private function sendRequest(
        ?PeerNodeSession $session, PeerDTO $frame, Closure $onOutcome, Closure $send,
        ?Closure $onOpened = null, ?Closure $onSettled = null, ?int $deadlineAtMs = null, ?Closure $onWorking = null,
    ): void {
        $workerSend = $frame instanceof PeerSignalDTO ? $frame->signal->localSend : null;
        $acceptsWorking = $frame instanceof PeerSignalDTO && $frame->uploadReservation === null
            && PeerRequestWire::confirmsSignal($frame->signal);
        if ($onSettled !== null) {
            $onOutcome = static function (PeerRequestOutcome $result) use ($onOutcome, $onSettled, $workerSend): void {
                $unfinished = $workerSend?->finished === false;
                $onOutcome($result);
                $onSettled($result, $unfinished && $workerSend->finished);
            };
        }
        $request = $this->requests->open($session, $onOutcome, $workerSend, $acceptsWorking, onWorking: $onWorking);
        if ($session === null) {
            $onOpened?->__invoke(null, $request->id);
            return;
        }
        try {
            $wire = null;
            try {
                if ($acceptsWorking || PeerRequestWire::isApplicationRequest($frame->getType())) {
                    $deadline = self::addRequestMilliseconds(
                        $this->requestTimeMs(), $frame->frameDelivery()->requestDeadlineMs ?? PeerFrameDelivery::DEFAULT_REQUEST_DEADLINE_MS,
                    );
                    $wire = new PeerRequestWire($request->id, min($deadline, $deadlineAtMs ?? $deadline));
                    $this->requests->watch($session, $request, $this->requestExpiryMs($wire->deadlineAtMs));
                }
            } finally {
                $onOpened?->__invoke($session->id, $request->id);
            }
            if (!$this->requests->isOpen($session, $request) || ($wire !== null && $send($wire, $request))) {
                return;
            }
        } catch (Throwable $failure) {
            if ($request->sequence === null) {
                $this->refuseRequestAdmission($session, $request);
            }
            if ($failure instanceof RandomException || $request->sequence !== null) {
                throw $failure;
            }
            Logger::warning("Peer request admission failed: {$failure->getMessage()}");
            return;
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
        $this->requests->refuseAdmission($session, $request);
    }

    /**
     * @internal Shares the peer request clock with the local leader decision.
     * @return int Current UTC milliseconds on this node
     */
    public function requestTimeMs(): int
    {
        return $this->requestNowMs === null ? TimeHelper::nowMs() : ($this->requestNowMs)();
    }

    /**
     * @param int $wireAtMs Effective UTC deadline already chosen for the request envelope
     * @return int Initial sender expiry in UTC milliseconds
     * @throws EnvException When a configured allowance cannot be read as an integer
     */
    private function requestExpiryMs(int $wireAtMs): int
    {
        $skewMs = Hilos::$env[EnvConstants::CLUSTER_CLOCK_SKEW_THRESHOLD_MS]->int();
        $linkMs = Hilos::$env[EnvConstants::CLUSTER_LINK_TIMEOUT_MS]->int();
        $linkAtMs = self::addRequestMilliseconds($wireAtMs, $linkMs);
        $skewAtMs = self::addRequestMilliseconds($linkAtMs, $skewMs);
        return self::addRequestMilliseconds($skewAtMs, self::REQUEST_WORKER_STOP_ALLOWANCE_MS);
    }

    /**
     * @param int $at UTC basis in milliseconds
     * @param int $offsetMs Milliseconds to add
     * @return int Sum bounded by the range of integer milliseconds
     */
    private static function addRequestMilliseconds(int $at, int $offsetMs): int
    {
        if ($offsetMs > 0 && $at > PHP_INT_MAX - $offsetMs) {
            return PHP_INT_MAX;
        }
        if ($offsetMs < 0 && $at < PHP_INT_MIN - $offsetMs) {
            return PHP_INT_MIN;
        }
        return $at + $offsetMs;
    }

    /**
     * @internal Dispatches ordered control on the accepting generation, including during a writer cut.
     *
     * @param PeerNodeSession $held Generation that admitted the frame
     * @param PeerDTO $frame Validated control frame
     * @param ?PeerRequestReply $reply Reply allocated at admission and owned by this generation
     * @param bool $signal Whether the request deadline follows the signal through local handoff
     * @param int $bytes Original ingress charge before releasing the ordered turn
     * @param ?PeerGroupRequestSource $groupSource Authenticated browser admission from the original receive turn
     * @param ?PeerPageOpening $opening Authenticated opening from the original receive turn
     * @param ?PeerDirectPageReplySource $directReply Ordinary direct reply admitted before waiting for RT
     * @throws Throwable When a subsystem handler refuses or fails to apply a frame
     */
    public function dispatchSessionControl(
        PeerNodeSession $held, PeerDTO $frame, ?PeerRequestReply $reply, bool $signal, int $bytes = 0,
        ?PeerGroupRequestSource $groupSource = null, ?PeerPageOpening $opening = null, ?PeerDirectPageReplySource $directReply = null,
    ): void {
        if (!$this->isCurrentPeerSession($held)) {
            $reply?->discardBeforeHandler();
            return;
        }
        if (self::carriesClusterAuthority($frame) && !$this->hasConsensusParticipation()) {
            if ($reply !== null) {
                $this->handleRequest($reply, static fn (PeerRequestReply $reply) => $reply->refuse(DeliveryRefusalReason::NotLeader));
            }
            return;
        }
        $handle = fn (?PeerRequestReply $reply) => match (true) {
            $frame instanceof PeerTopicSnapshotDTO => $this->onTopicSnapshotReceived($held, $frame),
            $frame instanceof PeerTopicChangeDTO => $this->onTopicChangeReceived($held, $frame),
            $frame instanceof PeerVisitClaimDTO => $this->onVisitClaimReceived(
                $held, $frame, $reply ?? throw new PeerTransportException('Visit claim has no request'),
            ),
            $frame instanceof PeerPlaceAgentDTO => $this->onPlaceAgentReceived($held, $frame, $reply),
            $frame instanceof PeerStopAgentDTO => $this->onStopAgentReceived($held, $frame, $reply),
            $frame instanceof PeerPlacementModeDTO => $this->onPlacementModeReceived(
                $held, $frame, $reply ?? throw new PeerTransportException('Placement mode order has no request'),
            ),
            $frame instanceof PeerNodeDrainDTO => $this->onNodeDrainReceived(
                $held, $frame, $reply ?? throw new PeerTransportException('Drain operation has no request'),
            ),
            $frame instanceof PeerVoterRecordDTO => $this->onVoterRecordReceived(
                $held, $frame, $reply ?? throw new PeerTransportException('Voter record has no request'),
            ),
            $frame instanceof PeerLeaderCommandDTO => $this->onLeaderCommandReceived(
                $held, $frame, $reply ?? throw new PeerTransportException('Leader command has no request'),
            ),
            $frame instanceof PeerTopicResyncDTO => $this->onPlacementTopicResyncReceived($held, $frame),
            $frame instanceof PeerPlacementRequestDTO => $this->onPlacementRequestReceived($held, $frame, $reply),
            $frame instanceof PeerAgentRestartDTO => $this->onAgentRestartReceived($held, $frame, $reply),
            $frame instanceof PeerRequestOutcomeDTO => $this->receiveRequestOutcome($held, $frame),
            $frame instanceof PeerRequestWorkingDTO => $this->requests->extendWorking(
                $held, $frame->requestId, $frame->until, self::addRequestMilliseconds($frame->until, self::REQUEST_WORKER_STOP_ALLOWANCE_MS),
            ),
            $frame instanceof PeerSignalDTO => $this->onSignalReceived($held, $frame, $reply, $bytes, $groupSource, $opening, $directReply),
            $frame instanceof PeerSourceInterestAnsweredDTO => $this->onSourceInterestAnsweredReceived($held, $frame),
            $frame instanceof PeerRtReplicaOfferDTO => $this->onRtReplicaOfferReceived($held, $frame),
            $frame instanceof PeerCommandReplyDTO => $this->onCommandReplyReceived($held, $frame),
            $frame instanceof PeerDbSyncDTO => $this->onDbSyncReceived($held, $frame),
            $frame instanceof PeerProtectedModeEnableDTO => $this->onProtectedModeEnableReceived(
                $held, $frame, $reply ?? throw new PeerTransportException('Protected-mode enable has no request'),
            ),
            $frame instanceof PeerProtectedModeDisableDTO => $this->onProtectedModeDisableReceived(
                $held, $frame, $reply ?? throw new PeerTransportException('Protected-mode disable has no request'),
            ),
            default => throw new PeerTransportException('Unexpected ordered peer frame type: ' . $frame->getType()),
        };
        if ($reply === null) {
            $handle(null);
        } elseif ($frame instanceof PeerLeaderCommandDTO) {
            if (!$this->expireIncomingRequestIfDue($reply)) {
                $reply->handleLeaderCommand($handle);
            }
        } else {
            $this->handleRequest($reply, $handle, $signal);
        }
    }

    /**
     * @param PeerNodeSession $session Exact generation to which the outcome belongs
     * @param PeerRequestWire $wire Sender's request coordinates
     * @param Closure(PeerRequestReply): void $handle Subsystem handler after validation of the handshake and payload
     * @param bool $signal Whether the recipient owns the deadline through the first worker byte
     */
    public function receiveRequest(PeerNodeSession $session, PeerRequestWire $wire, Closure $handle, bool $signal = false): void
    {
        $this->handleRequest($this->newRequestReply($session, $wire), $handle, $signal);
    }

    /**
     * @param PeerNodeSession $session Exact generation to which the outcome belongs
     * @param PeerRequestWire $wire Sender's request coordinates
     * @param ?PeerDTO $request Request carrying a cluster order or ordinary delivery
     * @return PeerRequestReply Reply that can wait for the incoming RT prefix before dispatch
     */
    public function newRequestReply(PeerNodeSession $session, PeerRequestWire $wire, ?PeerDTO $request = null): PeerRequestReply
    {
        $original = WeakReference::create($session);
        $authority = $request !== null && self::carriesClusterAuthority($request);
        $send = function (
            PeerRequestOutcome $outcome, ?Closure $mayAdmit = null, ?Closure $acceptedPlacement = null,
        ) use ($original, $wire, $authority): PeerSendAdmission {
            $held = $original->get();
            if ($held === null || !$this->isCurrentPeerSession($held) || $this->sessionForAdmission($held->nodeId) !== $held) {
                return PeerSendAdmission::Refused;
            }
            $frame = new PeerRequestOutcomeDTO(
                $wire->requestId, $outcome->outcome, $outcome->reason, $outcome->reply, $outcome->until, $outcome->afterAgent,
            );
            if ($authority && $outcome->outcome === DeliveryOutcome::Done) {
                $originalGuard = $mayAdmit;
                $mayAdmit = fn (): bool => $this->mayAdmitAuthority($originalGuard);
            }
            if ($acceptedPlacement !== null) {
                // A declined placement offer leaves its original request open.
                return $this->sendPackedToSession($held, $frame, $frame->toJson(), mayAdmit: $mayAdmit, positionAssigned: $acceptedPlacement);
            }
            $guard = $mayAdmit === null ? null : function () use ($held, $wire, $mayAdmit): bool {
                try {
                    if ($mayAdmit()) {
                        return true;
                    }
                } catch (Throwable $failure) {
                    Logger::warning("Peer reply admission failed: {$failure->getMessage()}");
                }
                if ($this->isCurrentPeerSession($held) && $this->sessionForAdmission($held->nodeId) === $held) {
                    $unknown = new PeerRequestOutcomeDTO($wire->requestId, DeliveryOutcome::Unknown);
                    $this->sendPackedToSession($held, $unknown, $unknown->toJson());
                }
                return false;
            };
            return $this->sendPackedToSession($held, $frame, $frame->toJson(), mayAdmit: $guard);
        };
        $sendWorking = function (int $until, Closure $mayAdmit) use ($original, $wire, $authority): PeerSendAdmission {
            $held = $original->get();
            if ($held === null || !$this->isCurrentPeerSession($held) || $this->sessionForAdmission($held->nodeId) !== $held) {
                return PeerSendAdmission::Refused;
            }
            $frame = new PeerRequestWorkingDTO($wire->requestId, $until);
            return $this->sendPackedToSession(
                $held, $frame, $frame->toJson(),
                mayAdmit: $authority ? fn (): bool => $this->mayAdmitAuthority($mayAdmit) : $mayAdmit,
            );
        };
        return new PeerRequestReply(
            $send, $session->deferredReplies, $wire->deadlineAtMs, $this->requestNowMs, sendPlacement: $send, sendWorking: $sendWorking,
        );
    }

    /**
     * @param PeerRequestReply $reply Reply made on admission to the exact generation
     * @param Closure(PeerRequestReply): void $handle Subsystem handler after validation and any incoming hold
     * @param bool $signal Whether the recipient owns the deadline through the first worker byte
     */
    public function handleRequest(PeerRequestReply $reply, Closure $handle, bool $signal = false): void
    {
        if ($this->expireIncomingRequestIfDue($reply)) {
            return;
        }
        $deadline = $reply->deadlineAtMs;
        $reply->handle(function (PeerRequestReply $reply) use ($deadline, $handle, $signal): void {
            if ($signal && $deadline !== null) {
                $reply->watchSignal($this->signalDeadlines, $deadline);
            }
            if (!$reply->withdrawSignalIfDue()) {
                $handle($reply);
            }
        });
    }

    /**
     * @param PeerRequestReply $reply Request about to enter its handler
     * @return bool Whether expiry ended the request before dispatch
     */
    private function expireIncomingRequestIfDue(PeerRequestReply $reply): bool
    {
        $deadline = $reply->deadlineAtMs;
        if ($deadline === null || !$this->signalDeadlines->isDue($deadline)) {
            return false;
        }

        $reply->expireBeforeHandler();
        return true;
    }

    /** @return PeerSignalDeadlines Deadline owner shared by incoming request holds and signal dispatch */
    public function incomingRequestDeadlines(): PeerSignalDeadlines
    {
        return $this->signalDeadlines;
    }

    /**
     * @param PeerNodeSession $session Generation on which the outcome arrived
     * @param PeerRequestOutcomeDTO $frame Recipient decision for one outstanding request
     */
    public function receiveRequestOutcome(PeerNodeSession $session, PeerRequestOutcomeDTO $frame): void
    {
        $request = $this->requests->settle(
            $session, $frame->requestId, new PeerRequestOutcome($frame->outcome, $frame->reason, $frame->reply, $frame->until),
        );
        if ($request === null) {
            Logger::warning('Late or unmatched peer request outcome', [
                'nodeId' => $session->nodeId,
                'requestId' => $frame->requestId,
                'outcome' => $frame->outcome->value,
            ]);
        }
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
     * @return bool Whether the transport accepted the frame or it was withdrawn by the caller
     * @throws RandomException When peer frame admission or writer cleanup cannot obtain entropy
     */
    public function sendToNode(string $nodeId, PeerDTO $frame, ?Closure $mayAdmit = null): bool
    {
        return $this->sendNodeFrame($nodeId, $frame, $mayAdmit) !== PeerSendAdmission::Refused;
    }

    /**
     * @param string $nodeId Addressed peer
     * @param PeerDTO $frame Payload supplying the delivery declaration
     * @param ?Closure(): bool $mayAdmit Local permission at admission
     * @param ?Closure(PeerSession, int): void $positionAssigned Receives the actual numbered position
     * @return PeerSendAdmission Disposition on the addressed generation
     * @throws RandomException When peer frame admission or writer cleanup cannot obtain entropy
     */
    private function sendNodeFrame(string $nodeId, PeerDTO $frame, ?Closure $mayAdmit, ?Closure $positionAssigned = null): PeerSendAdmission
    {
        $link = $this->activeLinkToNode($nodeId);
        if ($link !== null) {
            return $link->sendPackedFrame($frame, $frame->toJson(), positionAssigned: $positionAssigned, mayAdmit: $mayAdmit);
        }
        $held = $this->sessions[$nodeId] ?? null;
        if ($this->peerOwnersRetired || $held === null || ($this->deliveryNodeId === $nodeId && $this->deliverySession !== $held)
            || (!$frame->frameDelivery()->isNumbered() && !PeerUploadStream::carries($frame))) {
            return PeerSendAdmission::Refused;
        }
        return $this->sendPackedToSession($held, $frame, $frame->toJson(), $mayAdmit, positionAssigned: $positionAssigned);
    }

    /**
     * @param PeerNodeSession $held Exact generation receiving the frame
     * @param PeerDTO $frame Main frame determining RT order and session numbering
     * @param string $json Main frame encoded by the sender
     * @param ?Closure(): bool $mayAdmit Local permission checked by the writer, or as the frame takes its position without one
     * @param ?PeerPendingRequest $request Request waiting for its numbered position
     * @param ?Closure(PeerSession, int): void $positionAssigned Receives the numbered position at admission
     * @return PeerSendAdmission Disposition on the current writer or in the resend buffer
     * @throws RandomException When peer frame admission or writer cleanup cannot obtain entropy
     */
    private function sendPackedToSession(
        PeerNodeSession $held, PeerDTO $frame, string $json, ?Closure $mayAdmit = null, ?PeerPendingRequest $request = null,
        ?Closure $positionAssigned = null,
    ): PeerSendAdmission {
        if (self::carriesClusterAuthority($frame)) {
            $originalGuard = $mayAdmit;
            $mayAdmit = fn (): bool => $this->mayAdmitAuthority($originalGuard);
        }
        if (PeerUploadStream::carries($frame)) {
            return $held->admitUpload($frame, $json, $mayAdmit);
        }
        $writer = $held->writer();
        if ($writer !== null) {
            return $writer->sendPackedFrame($frame, $json, positionAssigned: $positionAssigned, mayAdmit: $mayAdmit, request: $request);
        }
        $turn = PeerPackedFrame::pack($this, $held, $frame, $json, $request);
        if ($turn === null) {
            return PeerSendAdmission::Refused;
        }
        return PeerLink::queueForSession($this, $held, $frame, $turn, $mayAdmit, $positionAssigned);
    }

    /**
     * @param PeerDTO $frame Frame that may ask for an authoritative cluster effect
     * @return bool Whether a failed consensus owner must refuse the order and its affirmative outcome
     */
    private static function carriesClusterAuthority(PeerDTO $frame): bool
    {
        return $frame instanceof PeerPlaceAgentDTO || $frame instanceof PeerStopAgentDTO
            || $frame instanceof PeerPlacementModeDTO || $frame instanceof PeerPlacementRequestDTO
            || $frame instanceof PeerLeaderCommandDTO || $frame instanceof PeerAgentRestartDTO
            || $frame instanceof PeerProtectedModeEnableDTO || $frame instanceof PeerProtectedModeDisableDTO;
    }

    /**
     * @param ?Closure(): bool $guard Earlier admission condition, which can run peer callbacks
     * @return bool Whether both the original condition and live consensus permit admission
     */
    private function mayAdmitAuthority(?Closure $guard): bool
    {
        return $this->hasConsensusParticipation() && ($guard === null || ($guard() && $this->hasConsensusParticipation()));
    }

    /**
     * Takes a position for an opted-in frame at its actual turn. Capacity refusal leaves both queues intact.
     *
     * @param PeerNodeSession $held Exact recipient
     * @param PeerTopicSnapshotDTO|PeerTopicChangeDTO|PeerTopicResyncDTO $frame Opted-in control frame
     * @param string $json Original encoding
     * @param list<string> $additionalAgentKeys Agent addresses covered by this recipient's full snapshot
     * @param Closure(PeerSession, int): void $positionAssigned Receives the actual session position
     * @return PeerSendAdmission Disposition of the numbered frame
     * @throws RandomException When the publication or its writer cleanup cannot obtain entropy
     */
    private function admitPlacementTopicFrame(
        PeerNodeSession $held,
        PeerTopicSnapshotDTO|PeerTopicChangeDTO|PeerTopicResyncDTO $frame,
        string $json,
        array $additionalAgentKeys,
        Closure $positionAssigned,
    ): PeerSendAdmission {
        if (!$this->isCurrentPeerSession($held)) {
            return PeerSendAdmission::Refused;
        }
        $turn = PeerPackedFrame::pack($this, $held, $frame, $json, null, additionalAgentKeys: $additionalAgentKeys);
        if ($turn === null || $held->writer()?->hasPlacementTopicWriteSpace() === false
            || !$held->session->canRetainPayload(strlen($turn->json))) {
            return PeerSendAdmission::Refused;
        }
        return $this->admitToSession($held, $turn, $positionAssigned, null);
    }

    /**
     * @internal Numbers one packed turn into the exact session. Its writer carries it now or on the next connection.
     *
     * @param PeerNodeSession $held Exact generation receiving the turn
     * @param PeerPackedFrame $turn Packed frame
     * @param ?Closure(PeerSession, int): void $positionAssigned Reports the numbered position of the frame
     * @param ?Closure(): bool $mayAdmit Local permission checked before numbering
     * @return PeerSendAdmission Disposition of the main frame in the resend buffer
     * @throws RandomException When numbering or closing a failed writer encounters an entropy refusal
     */
    public function admitToSession(PeerNodeSession $held, PeerPackedFrame $turn, ?Closure $positionAssigned, ?Closure $mayAdmit): PeerSendAdmission
    {
        return $this->admitNumbered(
            $held,
            function (Closure $record, Closure $offerFailed) use ($held, $turn, $mayAdmit): PeerSendAdmission {
                if ($mayAdmit !== null && !$mayAdmit()) {
                    return $turn->request === null ? PeerSendAdmission::Accepted : PeerSendAdmission::Refused;
                }
                if ($this->peerOwnersRetired || $this->sessionForAdmission($held->nodeId) !== $held) {
                    return PeerSendAdmission::Refused;
                }
                return $turn->sendTo($held->session, $record, $offerFailed);
            },
            $positionAssigned === null ? null : static fn (int $first) => $positionAssigned($held->session, $first),
        );
    }

    /**
     * The session-end observer keeps its own exception contract. Admission also
     * propagates an entropy failure even after the session has taken the frame.
     *
     * @param PeerNodeSession $held Exact generation receiving the turn
     * @param Closure(Closure(?int, PeerSendAdmission): void, Closure(Throwable, bool): void): PeerSendAdmission $send Admits the span
     * @param ?Closure(int): void $positionAssigned Records acceptance before the writer is notified
     * @return PeerSendAdmission Disposition recorded by the session
     * @throws RandomException When numbering or closing a failed writer encounters an entropy refusal
     */
    private function admitNumbered(PeerNodeSession $held, Closure $send, ?Closure $positionAssigned): PeerSendAdmission
    {
        $numbered = false;
        $writer = null;
        $record = static function (?int $first, PeerSendAdmission $admission) use ($held, $positionAssigned, &$numbered, &$writer): void {
            $numbered = $first !== null;
            if ($admission === PeerSendAdmission::Accepted) {
                $writer = $held->writer();
                if ($first !== null) {
                    $positionAssigned?->__invoke($first);
                }
                $writer = $held->writer();
            }
        };
        $offerFailed = static function (Throwable $failure, bool $overflow) use (&$writer): void {
            $entropy = self::entropyCause($failure);
            Logger::warning("Peer offer failed after numbering: {$failure->getMessage()}");
            // Overflow already ends the session and withdraws its bindings.
            if (!$overflow && $writer !== null) {
                try {
                    $writer->close();
                } catch (Throwable $closeFailure) {
                    $closeEntropy = self::entropyCause($closeFailure);
                    if ($entropy === null && $closeEntropy !== null) {
                        throw $closeEntropy;
                    }
                    Logger::warning("Peer writer close failed: {$closeFailure->getMessage()}");
                }
            }
            if ($entropy !== null) {
                throw $entropy;
            }
        };
        try {
            return $send($record, $offerFailed);
        } catch (Throwable $failure) {
            $entropy = self::entropyCause($failure);
            if ($entropy !== null) {
                throw $entropy;
            }
            if ($numbered) {
                throw $failure;
            }
            Logger::warning("Peer admission refused before numbering: {$failure->getMessage()}");
            return PeerSendAdmission::Refused;
        }
    }

    /**
     * @param Throwable $failure Admission or close failure
     * @return ?RandomException Original entropy failure, including one carried by a peer close
     */
    private static function entropyCause(Throwable $failure): ?RandomException
    {
        $cause = $failure instanceof ClusterException ? $failure->getPrevious() : $failure;
        return $cause instanceof RandomException ? $cause : null;
    }

    /**
     * Forwards one resolved signal to an agent on another node over the peer channel.
     *
     * The router already resolved the final target on this node; this wraps it in a
     * {@see PeerSignalDTO} stamped with the local node as origin and hands it to the target
     * through the addressed transport. A budgeted upload needs its original session and reservation.
     *
     * @param string $targetNodeId Id of the node hosting the target agent
     * @param string $agentType Resolved target agent type
     * @param ?string $agentIndex Resolved target agent index, or null for a singleton agent
     * @param SignalDTO $signal Signal to deliver on the target node
     * @param bool $placementRecoveryRelay Whether this frame has already crossed to an earlier placement
     * @param ?Closure(PeerRequestOutcome): void $onOutcome Receives the confirmed signal's final outcome
     * @param ?Closure(): bool $mayAdmit Local permission for the numbered signal at its admission turn
     * @param ?PeerPageAdmission $pageAdmission Socket admission tied to the original destination generation
     * @param ?Closure(): bool $windowAdmissionCurrent Local verification authority for an original Maintenance subscribe
     * @param ?PageReturnAdmission $windowSubscribeReturn Exact unnumbered Maintenance subscription's return address
     * @param ?Closure(int): PeerSendAdmission $onWorking Original peer reply's work notice path for a confirmed relay
     * @param ?Closure(PeerSession, int): void $positionAssigned Notified once an ordinary agent frame takes its numbered position
     * @return bool True when the transport took responsibility for the request, or accepted or skipped an ordinary send
     * @throws RandomException When peer frame admission or writer cleanup cannot obtain entropy
     */
    public function sendSignalToNode(
        string $targetNodeId,
        string $agentType,
        ?string $agentIndex,
        SignalDTO $signal,
        bool $placementRecoveryRelay = false,
        ?Closure $onOutcome = null,
        ?Closure $mayAdmit = null,
        ?PeerPageAdmission $pageAdmission = null,
        ?Closure $windowAdmissionCurrent = null,
        ?PageReturnAdmission $windowSubscribeReturn = null,
        ?Closure $onWorking = null,
        ?Closure $positionAssigned = null,
    ): bool
    {
        if ($signal->data instanceof WebSocketFrameBinarySignalDTO && $this->uploadMemory?->isBudgeted($signal->data)) {
            if ($placementRecoveryRelay) {
                return false;
            }
            $session = $this->uploadSessionToNode($targetNodeId);
            if ($session === null) {
                return false;
            }
            try {
                $this->uploadMemory->sendPeerSignal($session, $agentType, $agentIndex, $signal);
            } catch (HilosException $e) {
                Logger::warning('Budgeted upload peer delivery refused: ' . $e->getMessage());
                return false;
            }
            return true;
        }

        if ($pageAdmission !== null) {
            if ($placementRecoveryRelay || $pageAdmission->id === '' || !PeerSignalDTO::admitsPageCorrelation($signal)
                || $this->pageDeliverySession($targetNodeId) !== $pageAdmission->session) {
                return false;
            }
            $original = $mayAdmit;
            $mayAdmit = fn (): bool => $this->isCurrentPeerSession($pageAdmission->session) && ($original === null || $original());
        }
        $opening = $placementRecoveryRelay ? PeerPageOpening::fromSource($signal->signalSource) : null;
        if ($placementRecoveryRelay) {
            $signal = self::addressPageRelay($signal, $opening, $agentType, $agentIndex);
            if ($signal === null) {
                return false;
            }
        }
        if ($opening !== null) {
            $previous = $mayAdmit;
            $mayAdmit = static fn (): bool => !$opening->isRevoked() && ($previous === null || $previous());
            $positionAssigned = self::pageRelayPosition($opening, $positionAssigned);
        }
        $actionPage = $signal->signalSource instanceof ActionRequestSource && !$signal->signalSource instanceof PeerActionRequestSource
            && !$placementRecoveryRelay ? $signal->signalSource->pageDelivery : null;
        $agentId = $agentIndex === null ? $agentType : $agentType . AgentConstants::ID_SEPARATOR . $agentIndex;
        $frame = new PeerSignalDTO(
            $this->localIdentity->nodeId,
            $targetNodeId,
            $agentType,
            $agentIndex,
            $signal,
            placementRecoveryRelay: $placementRecoveryRelay,
            localReply: $placementRecoveryRelay ? ($this->uploadActionReplies[$signal->data] ?? null) : null,
            pageAdmissionId: $pageAdmission?->id,
            actionRefusalAllowed: $signal->signalSource instanceof ActionRequestSource && $signal->signalSource->refusalAllowed
                && ActionRequestSource::trackedAction($signal) !== null,
            windowAdmissionCurrent: $windowAdmissionCurrent,
            windowSubscribeReturn: $windowSubscribeReturn,
            actionPageDeliveryId: $actionPage?->wasSentTo($this->pageDeliverySession($targetNodeId), $agentId) ? $actionPage->deliveryId : null,
        );
        if ($onOutcome !== null && PeerRequestWire::confirmsSignal($signal)) {
            $this->request($targetNodeId, $frame, $onOutcome, $mayAdmit, $positionAssigned, onWorking: $onWorking);
            return true;
        }
        $file = PeerUploadFileOrder::actionFile($frame);
        if ($file === null) {
            return $this->sendNodeFrame($targetNodeId, $frame, $mayAdmit, $positionAssigned) !== PeerSendAdmission::Refused;
        }
        $reply = $frame->localReply ?? PeerUploadActionReply::forAction($signal->data);
        $session = $this->uploadSessionToNode($targetNodeId);
        if ($session === null) {
            $reply->reportUnwritten($targetNodeId, null);
            return true;
        }
        $frame->localReply?->relayingUploadTo($session);
        if (!$placementRecoveryRelay && $signal->signalSource->getSource() === SignalSource::WEBSOCKET
            && $this->uploadMemory?->rememberInit($signal->data, $session) === false) {
            $reply->reportUnwritten($targetNodeId, null);
            return true;
        }
        $packed = PeerPackedFrame::pack($this, $session, $frame, $frame->toJson(), null);
        if ($packed === null) {
            $reply->reportUnwritten($targetNodeId, null);
            return true;
        }
        $deliver = function (bool $live) use ($session, $packed, $mayAdmit, $reply): void {
            if (!$live || $this->uploadSessionToNode($session->nodeId) !== $session) {
                $reply->reportUnwritten($session->nodeId, null);
                return;
            }
            $admission = $packed->slot !== null ? $this->admitToSession($session, $packed, null, $mayAdmit)
                : ($session->writer()?->queueLinkLocal($packed, $mayAdmit) ?? PeerSendAdmission::Refused);
            if ($admission === PeerSendAdmission::Refused) {
                $reply->reportUnwritten($session->nodeId, null);
            }
        };
        $admission = $session->sentUploadFiles->defer($file, $packed->json, $deliver);
        if ($admission !== PeerSendAdmission::Accepted) {
            $deliver($admission === null);
        }
        return true;
    }

    /**
     * @internal Capture the same logical generation as the addressed transport.
     * @param string $nodeId Original agent destination
     * @return ?PeerNodeSession Live session selected for this delivery turn
     */
    public function pageDeliverySession(string $nodeId): ?PeerNodeSession
    {
        $session = $this->sessionForAdmission($nodeId);
        return $session !== null && $this->isCurrentPeerSession($session)
            && ($this->deliveryNodeId !== $nodeId || $this->deliverySession === $session) ? $session : null;
    }

    /**
     * @internal Relayed page attempts keep their ledger until their numbered position settles.
     * @param string $nodeId Next serving node
     * @param string $agentType Agent hosting the original attempt
     * @param ?string $agentIndex Index of its instance
     * @param SignalDTO $signal Original relayed request
     * @param PeerFrameReply $reply First-writer or unwritten outcome
     * @param Closure(): bool $current Original selected address still owns the attempt
     * @return PeerSendAdmission Disposition of the relay on the captured session
     * @throws RandomException When peer frame admission or writer cleanup cannot obtain entropy
     */
    public function sendPageRelayToNode(
        string $nodeId, string $agentType, ?string $agentIndex, SignalDTO $signal, PeerFrameReply $reply, Closure $current,
    ): PeerSendAdmission {
        $opening = PeerPageOpening::fromSource($signal->signalSource);
        $signal = self::addressPageRelay($signal, $opening, $agentType, $agentIndex);
        if ($signal === null) {
            return PeerSendAdmission::Refused;
        }
        $frame = new PeerSignalDTO(
            $this->localIdentity->nodeId, $nodeId, $agentType, $agentIndex, $signal, placementRecoveryRelay: true, localReply: $reply,
        );
        return $this->sendExactPageFrame($nodeId, $frame, $reply,
            static fn (): bool => $opening?->isRevoked() !== true && $current(), self::pageRelayPosition($opening),
        );
    }

    /**
     * @param SignalDTO $signal Held request leaving the original serving master
     * @param ?PeerPageOpening $opening Direct socket witness from before the hold
     * @param string $agentType Original serving agent type
     * @param ?string $agentIndex Original instance
     * @return ?SignalDTO Relay with an authenticated return address, absent if that address was lost
     */
    private static function addressPageRelay(
        SignalDTO $signal, ?PeerPageOpening $opening, string $agentType, ?string $agentIndex,
    ): ?SignalDTO {
        $request = $signal->data;
        if (!$request instanceof WebSocketPageSubscribeSignalDTO || $request->deliveryId === null
            || PageHandoffIdentity::fromMeta($signal->meta) === null || isset($signal->meta[PageHandoffIdentity::META_PROOF])) {
            return $signal;
        }
        $agentId = $agentIndex === null ? $agentType : $agentType . AgentConstants::ID_SEPARATOR . $agentIndex;
        if ($opening?->originStart === null || $opening->originStart === '' || $opening->originNode === ''
            || $opening->agentId !== $agentId || (ClusterAcceptKey::nodeOf($request->acceptKey) ?? $opening->originNode) !== $opening->originNode
            || $opening->deliveryId !== $request->deliveryId || $opening->acceptKey !== $request->acceptKey
            || $opening->page !== ($request->page ?? $signal->signalName->getName())) {
            return null;
        }
        try {
            return new SignalDTO($signal->signalSource, $signal->signalType, $signal->signalName, $request, [
                ...$signal->meta,
                PageHandoffIdentity::META_SOCKET_NODE => $opening->originNode,
                PageHandoffIdentity::META_SOCKET_START => $opening->originStart,
            ]);
        } catch (InvalidArgumentException $failure) {
            Logger::warning('Invalid page relay envelope: ' . $failure->getMessage());
            return null;
        }
    }

    /**
     * @param ?PeerPageOpening $opening Original attempt being relayed
     * @param ?Closure(PeerSession, int): void $previous Existing numbering observer
     * @return ?Closure(PeerSession, int): void Observer called as the session takes over the frame
     */
    private static function pageRelayPosition(?PeerPageOpening $opening, ?Closure $previous = null): ?Closure
    {
        return $opening === null ? $previous : static function (PeerSession $session, int $position) use ($opening, $previous): void {
            $opening->finishAdmission();
            $previous?->__invoke($session, $position);
        };
    }

    /**
     * @param PeerNodeSession $session Generation that admitted the action before any placement recovery
     * @param WebSocketActionSignalDTO $action Browser coordinates that the transport refusal must echo
     * @return PeerFrameReply One refusal on the original session, including on its replacement writer
     */
    private function incomingUploadReply(PeerNodeSession $session, WebSocketActionSignalDTO $action): PeerFrameReply
    {
        $origin = WeakReference::create($session);
        $refusal = PeerUploadActionReply::refusal($action);
        return new PeerFrameReply(PeerSignalDTO::MESSAGE_TYPE, function () use ($origin, $refusal): void {
            $held = $origin->get();
            if ($held !== null && $this->isCurrentPeerSession($held)) {
                $error = new SignalDTO(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::WS_USER),
                    new SignalName(SignalConstants::ACTION_ERROR), $refusal);
                $reply = new PeerClientSignalDTO($this->localIdentity->nodeId, $held->nodeId, $refusal->targetAcceptKey, $error);
                $this->sendPackedToSession($held, $reply, $reply->toJson(), positionAssigned:
                    static function (PeerSession $session, int $position) use ($held): void {
                        $held->uploadRefusalPosition = max($held->uploadRefusalPosition, $position);
                    });
            }
        }, uploadOrigin: $origin);
    }

    /** @param Closure(string, string): ?PendingPageDelivery $lookup Master-local registration of an exact worker probe */
    public function setPageHandoffLookup(Closure $lookup): void
    {
        $this->pageHandoffLookup = $lookup;
    }

    /** @param Closure(string): ?BrowserDeliveryTarget $lookup Exact tab for an unambiguous browser session */
    public function setPageProbeTargetLookup(Closure $lookup): void
    {
        $this->pageProbeTargetLookup = $lookup;
    }

    /** @return ?Generator<int, PageRelayAttempt> Candidates present before a session or placement notification */
    public function pageRelayCandidates(): ?Generator
    {
        if ($this->pageRelays === []) {
            return null;
        }
        $candidates = $this->pageRelayIndex->candidates();
        return (function () use ($candidates): Generator {
            foreach ($candidates as $id) {
                yield $this->pageRelays[$this->pageRelayKeys[$id]];
            }
        })();
    }

    /**
     * @param PeerNodeSession $session Authenticated direct socket session
     * @param string $key Original accept key
     * @param SignalDTO $signal Master or worker question
     * @param Closure(): bool $current Authority checked before numbering
     * @return PeerSendAdmission Disposition on the original direct session
     * @throws PeerTransportException When the addressed frame cannot be formed
     * @throws RandomException When session cleanup cannot obtain entropy
     */
    public function sendPageProbe(PeerNodeSession $session, string $key, SignalDTO $signal, Closure $current): PeerSendAdmission
    {
        if ($session->announcedLeave || !$this->isCurrentPeerSession($session)) {
            return PeerSendAdmission::Refused;
        }
        $frame = new PeerClientSignalDTO($this->localIdentity->nodeId, $session->nodeId, $key, $signal);
        return $this->sendPackedToSession($session, $frame, $frame->toJson(), $current);
    }

    /**
     * @param PeerNodeSession $session Authenticated source of this answer
     * @param PeerSignalDTO $frame Master answer, consumed without entering the ordinary proof path
     * @throws InvalidArgumentException When the original page cannot be named
     * @throws RandomException When delivery cannot obtain entropy
     */
    private function receivePageRelayReply(PeerNodeSession $session, PeerSignalDTO $frame): void
    {
        $request = $frame->signal->data;
        if (!$request instanceof WebSocketPageSubscribeSignalDTO) {
            return;
        }
        $relay = $this->pageRelays[serialize([$request->acceptKey, $request->deliveryId])] ?? null;
        if ($relay === null || !$relay->accepts($session, $frame)) {
            return;
        }
        if ($frame->signal->meta[PageHandoffIdentity::META_PROOF] === PageHandoffIdentity::RELAY_REFUSED) {
            $relay->opening->release();
            return;
        }
        $relay->granted = true;
        Hilos::$cluster?->agentSignalSink()?->deliverSignalToAgent($frame->agentType, $frame->agentIndex, $relay->workerSignal(), true);
    }

    /**
     * @internal Checks a sender's handoff proof on admission, before it can enter the session hold.
     *
     * @param ?string $origin Authenticated sending node
     * @param PeerSignalDTO $frame Signal with any original handoff coordinates
     * @return bool Whether the sender may supply those coordinates
     */
    public function acceptsSignalOrigin(?string $origin, PeerSignalDTO $frame): bool
    {
        $signal = $frame->signal;
        if (!$signal->data instanceof WebSocketPageSubscribeSignalDTO || PageHandoffIdentity::fromMeta($signal->meta) === null) {
            return true;
        }
        if ($origin === null || $origin !== $frame->originNodeId) {
            return false;
        }
        $acceptKey = $signal->data->acceptKey;
        if (PageHandoffIdentity::isRelayProof($signal)) {
            return ($this->pageRelays[serialize([$acceptKey, $signal->data->deliveryId])] ?? null)?->opening->originNode === $origin;
        }
        if (PageHandoffIdentity::isReply($signal, $signal->data)) {
            $pending = $this->pageHandoffLookup?->__invoke($acceptKey, $signal->data->deliveryId);
            if ($pending?->peerOpening?->relayWorker !== null) {
                $agent = $frame->agentIndex === null ? $frame->agentType : $frame->agentType . AgentConstants::ID_SEPARATOR . $frame->agentIndex;
                return $pending->workerProbePending && $pending->probeSession !== null && !$pending->probeSession->announcedLeave
                    && $pending->agentId === $agent && !$frame->placementRecoveryRelay && $frame->pageAdmissionId === null
                    && $pending->peerOpening->originNode === $origin && $pending->probeSession === ($this->sessions[$origin] ?? null)
                    && $pending->probeSession->remoteStart === $pending->peerOpening->originStart
                    && $pending->workerChallenge === $signal->meta[PageHandoffIdentity::META_CHALLENGE]
                    && ($signal->meta[PageHandoffIdentity::META_PROOF] !== PageHandoffIdentity::GRANTED
                        || $pending->placementOrder?->equals(PageHandoffIdentity::workerOrder($signal->meta)) === true)
                    && $pending->handoffRequest?->toArray() === $signal->data->toArray()
                    && $pending->identity == PageHandoffIdentity::fromMeta($signal->meta);
            }
        }
        return !isset($signal->meta[PageHandoffIdentity::META_PROOF])
            || $origin === (ClusterAcceptKey::nodeOf($acceptKey) ?? Hilos::$cluster?->clientLocation()?->nodeFor($acceptKey));
    }

    /**
     * @internal Captures a direct reply after the caller has authenticated its origin.
     *
     * @param PeerNodeSession $session Peer session that admitted the frame
     * @param PeerSignalDTO $frame Validated application signal
     * @return ?PeerDirectPageReplySource Exact direct attempt whose reply can survive the RT hold
     */
    public function witnessDirectPageReply(PeerNodeSession $session, PeerSignalDTO $frame): ?PeerDirectPageReplySource
    {
        $signal = $frame->signal;
        $request = $signal->data;
        if ($frame->placementRecoveryRelay || $frame->pageAdmissionId !== null || !$request instanceof WebSocketPageSubscribeSignalDTO
            || !PageHandoffIdentity::isReply($signal, $request) || $session->nodeId !== $frame->originNodeId
            || $session->announcedLeave || !$this->isCurrentPeerSession($session)) {
            return null;
        }
        $pending = $this->pageHandoffLookup?->__invoke($request->acceptKey, $request->deliveryId);
        $opening = $pending?->peerOpening;
        if ($opening === null || $opening->relay !== null || $opening->relayWorker !== null || $opening->isRevoked()
            || $opening->originNode !== $session->nodeId || $opening->originStart !== $session->remoteStart) {
            return null;
        }
        return new PeerDirectPageReplySource($signal->signalSource, $session, $pending);
    }

    /**
     * @param PeerNodeSession $session Authenticated receive turn for the original signal
     * @param PeerSignalDTO $frame Received application signal
     * @return ?PeerGroupRequestSource Exact browser admission when this frame carries one
     */
    public function witnessPeerGroupRequest(PeerNodeSession $session, PeerSignalDTO $frame): ?PeerGroupRequestSource
    {
        $signal = $frame->signal;
        $generation = $signal->meta[SignalDTO::GROUP_MEMBERSHIP_GENERATION] ?? null;
        $id = $signal->meta[SignalDTO::GROUP_JOIN_ATTEMPT_ID] ?? null;
        if (!$signal->data instanceof WebSocketGroupSubscribeSignalDTO || !is_string($id) || !is_int($generation)
            || $frame->targetNodeId !== $this->localIdentity->nodeId || $session->nodeId !== $frame->originNodeId
            || !$this->isCurrentPeerSession($session)) {
            return null;
        }
        $key = $signal->data->acceptKey;
        $socketNode = ClusterAcceptKey::nodeOf($key) ?? Hilos::$cluster?->clientConnections()?->announcingNode($key);
        if ($socketNode !== null && $socketNode !== $session->nodeId) {
            return null;
        }
        return new PeerGroupRequestSource($signal->signalSource, $session, $key, $generation, $id);
    }

    /**
     * @param PeerNodeSession $session Authenticated receive turn before waiting for RT
     * @param PeerSignalDTO $frame Incoming browser opening or its placement relay
     * @param int $bytes Number of bytes charged to this receive turn
     * @return ?PeerPageOpening Exact direct or relayed opening
     * @throws EventLoopException When the relay deadline cannot be armed
     */
    public function witnessPeerPageOpening(PeerNodeSession $session, PeerSignalDTO $frame, int $bytes = 0): ?PeerPageOpening
    {
        $signal = $frame->signal;
        $request = $signal->data;
        $type = $signal->signalType->getType();
        if (!$request instanceof WebSocketPageSubscribeSignalDTO || $request->deliveryId === null
            || ($type !== SignalTypeConstants::PAGE_SUBSCRIBE && $type !== SignalTypeConstants::PAGE_ACCESS_REASSESS)
            || isset($signal->meta[PageHandoffIdentity::META_PROOF])
            || $frame->targetNodeId !== $this->localIdentity->nodeId || $frame->originNodeId !== $session->nodeId
            || !$this->isCurrentPeerSession($session)) {
            return null;
        }
        $identity = $frame->placementRecoveryRelay ? PageHandoffIdentity::fromMeta($signal->meta) : null;
        $minted = ClusterAcceptKey::nodeOf($request->acceptKey);
        if ($identity !== null) {
            $socketNode = $signal->meta[PageHandoffIdentity::META_SOCKET_NODE] ?? null;
            $start = $signal->meta[PageHandoffIdentity::META_SOCKET_START] ?? null;
            $order = PageHandoffIdentity::relayOrder($signal->meta);
            $token = serialize([$request->acceptKey, $request->deliveryId]);
            $bytes = $bytes > 0 ? $bytes : strlen($frame->toJson());
            if (!is_string($socketNode) || $socketNode === '' || !is_string($start) || $start === '' || $order === null
                || $identity->collectionKey === '' || $request->acceptKey === '' || $session->remoteStart === ''
                || $session->announcedLeave || $frame->agentType === '' || $frame->pageAdmissionId !== null || $frame->uploadReservation !== null
                || isset($this->retiredPeerStarts[$socketNode][$start]) || $frame->actionRefusalAllowed || $frame->actionPageDeliveryId !== null
                || ($minted !== null && $minted !== $socketNode) || $socketNode === $session->nodeId
                || ($socketNode === $this->localIdentity->nodeId && $start !== $this->localStart)
                || ($request->page !== null && $request->page !== $signal->signalName->getName())
                || isset($this->pageRelays[$token]) || count($this->pageRelays) >= PeerAfterHold::FRAME_LIMIT
                || $bytes > PeerAfterHold::LIMIT_BYTES - $this->pageRelayBytes) {
                return null;
            }
        } else {
            $socketNode = $minted ?? Hilos::$cluster?->clientConnections()?->announcingNode($request->acceptKey);
            $socketNode ??= $frame->placementRecoveryRelay ? null : $session->nodeId;
            if ($socketNode === null || (!$frame->placementRecoveryRelay && $socketNode !== $session->nodeId)) {
                return null;
            }
            $start = $socketNode === $session->nodeId ? $session->remoteStart : $this->pageDeliverySession($socketNode)?->remoteStart;
        }
        $agentId = $frame->agentIndex === null ? $frame->agentType : $frame->agentType . AgentConstants::ID_SEPARATOR . $frame->agentIndex;
        $key = self::pageOpeningSocketKey($socketNode, $request->acceptKey);
        $startKey = serialize($start);
        $admission = ($this->pageOpeningAdmissions[$key][$startKey] ?? null)?->get();
        if ($admission === null) {
            $server = WeakReference::create($this);
            $admission = new PeerPageOpeningAdmission(static function (PeerPageOpeningAdmission $retired) use ($server, $key, $startKey): void {
                $server->get()?->forgetPageOpeningAdmission($key, $startKey, $retired);
            });
            $this->pageOpeningAdmissions[$key][$startKey] = WeakReference::create($admission);
        }
        $page = $request->page ?? $signal->signalName->getName();
        $opening = new PeerPageOpening(
            $signal->signalSource, $socketNode, $start, $request->acceptKey, $agentId, $page, $request->deliveryId, $admission,
            identityRouted: Hilos::$sr?->pageAgentIndexRoute($page)?->source?->followsConnectionIdentity() === true,
        );
        if ($identity !== null) {
            $id = ++$this->pageRelaySequence;
            $attempt = new PageRelayAttempt(
                $opening, $session, $frame, $identity, $order, $socketNode === $this->localIdentity->nodeId,
                function () use ($token, $bytes, $id): void {
                    $this->pageRelayIndex->remove($id);
                    unset($this->pageRelays[$token], $this->pageRelayKeys[$id]);
                    $this->pageRelayBytes -= $bytes;
                },
            );
            if ($this->dialLoop !== null) {
                $attempt->bind($this->dialLoop);
            }
            ($this->pageRelayIndex ??= new SignalHoldIndex())->add($id);
            $this->pageRelayKeys[$id] = $token;
            $this->pageRelayBytes += $bytes;
            $this->pageRelays[$token] = $opening->relay = $attempt;
        }
        return $opening;
    }

    private static function pageOpeningSocketKey(string $nodeId, string $acceptKey): string
    {
        return serialize([$nodeId, $acceptKey]);
    }

    private function forgetPageOpeningAdmission(string $key, string $startKey, PeerPageOpeningAdmission $retired): void
    {
        $current = ($this->pageOpeningAdmissions[$key][$startKey] ?? null)?->get();
        if ($current === null || $current === $retired) {
            unset($this->pageOpeningAdmissions[$key][$startKey]);
            if (($this->pageOpeningAdmissions[$key] ?? []) === []) {
                unset($this->pageOpeningAdmissions[$key]);
            }
        }
    }

    /**
     * @param PeerNodeSession $held Current direct publisher
     * @param list<string> $closed Original addresses confirmed closed by the accepted version
     * @param bool $completePicture Whether the snapshot confirms absence across the publisher's starts
     */
    private function revokeClosedPageOpenings(PeerNodeSession $held, array $closed, bool $completePicture = false): void
    {
        $currentStart = serialize($held->remoteStart);
        foreach ($closed as $acceptKey) {
            if ((ClusterAcceptKey::nodeOf($acceptKey) ?? $held->nodeId) !== $held->nodeId) {
                continue;
            }
            $key = self::pageOpeningSocketKey($held->nodeId, $acceptKey);
            foreach ($this->pageOpeningAdmissions[$key] ?? [] as $startKey => $reference) {
                if (!$completePicture && $startKey !== $currentStart) {
                    continue;
                }
                $admission = $reference->get();
                if ($admission !== null) {
                    $admission->close();
                    $this->forgetPageOpeningAdmission($key, $startKey, $admission);
                }
            }
        }
    }

    /**
     * @param PeerNodeSession $held Publisher whose accepted copy owns the orders
     * @param iterable<ConnectionsOrder> $orders Orders arriving with this version
     */
    private function observePageReleases(PeerNodeSession $held, iterable $orders): void
    {
        if ($held->announcedLeave || $this->pageOpeningAdmissions === []) {
            return;
        }
        foreach ($orders as $incoming) {
            if ($incoming->kind !== ConnectionsOrderKind::ReleasePage || $incoming->to !== $this->localIdentity->nodeId
                || $incoming->toStart !== $this->localStart
                || (ClusterAcceptKey::nodeOf($incoming->acceptKey) ?? $held->nodeId) !== $held->nodeId) {
                continue;
            }
            $order = $this->connectionsOrders->observedOrder($held, $incoming->id);
            if ($order === null) {
                continue;
            }
            $key = self::pageOpeningSocketKey($held->nodeId, $order->acceptKey);
            $admission = ($this->pageOpeningAdmissions[$key][serialize($held->remoteStart)] ?? null)?->get();
            $release = $order->pageRelease;
            $admission?->revoke($release->agentId, $release->page, $release->deliveryId);
        }
    }

    /**
     * Delivers a received cross-node signal to the resolved agent on this node.
     *
     * Verifies the frame is addressed to this node, then hands the already-resolved target
     * straight to the local delivery sink with its relay and session-bound upload state.
     * A confirmed request keeps its original session's reply until local delivery settles.
     *
     * @param PeerLink|PeerNodeSession $source Authenticated frame source
     * @param PeerSignalDTO $frame Received signal-forward frame
     * @param ?PeerRequestReply $peerReply Answer owed by a confirmed delivery on this session
     * @param int $bytes Original line size when admitted to the session's ordered control stream
     * @param ?PeerGroupRequestSource $groupSource Browser admission authenticated before the RT hold
     * @param ?PeerPageOpening $opening Page opening authenticated before the RT hold
     * @param ?PeerDirectPageReplySource $directReply Ordinary direct reply authenticated before the RT hold
     * @throws RandomException When the delivery cannot obtain entropy
     */
    public function onSignalReceived(
        PeerLink|PeerNodeSession $source, PeerSignalDTO $frame, ?PeerRequestReply $peerReply = null, int $bytes = 0,
        ?PeerGroupRequestSource $groupSource = null, ?PeerPageOpening $opening = null, ?PeerDirectPageReplySource $directReply = null,
    ): void {
        if ($frame->targetNodeId !== $this->localIdentity->nodeId) {
            $peerReply?->refuse(DeliveryRefusalReason::NoAgent);
            SignalDelivery::of($frame->signal)->logDrop(
                "Dropping peer signal addressed to node '{$frame->targetNodeId}' received on node '{$this->localIdentity->nodeId}'",
            );
            return;
        }

        $link = $source instanceof PeerLink ? $source : null;
        $session = $source instanceof PeerNodeSession ? $source : $source->nodeSession();
        $origin = $link === null ? $session->nodeId : $link->remoteIdentity()?->nodeId;
        try {
            if (PageHandoffIdentity::isRelayProof($frame->signal)) {
                if ($session !== null && $this->isCurrentPeerSession($session, $link) && $origin === $frame->originNodeId) {
                    $this->receivePageRelayReply($session, $frame);
                }
                return;
            }
            if ($frame->uploadReservation !== null) {
                if ($link === null || $origin !== $frame->originNodeId || $this->uploadMemory === null) {
                    throw new PeerTransportException('Budgeted peer upload has no matching link identity or master ledger');
                }
                if ($this->uploadMemory->acceptPeerSignal($link, $frame) === null) {
                    return;
                }
            }
            $signal = $frame->signal;
            if ($signal->data instanceof WebSocketGroupSubscribeSignalDTO
                && isset($signal->meta[SignalDTO::GROUP_JOIN_ATTEMPT_ID])) {
                if ($session === null || !$this->isCurrentPeerSession($session, $link)) {
                    return;
                }
                $groupSource ??= $this->witnessPeerGroupRequest($session, $frame);
                if ($groupSource === null || $groupSource->canceled) {
                    return;
                }
                if (ClusterAcceptKey::nodeOf($groupSource->acceptKey) === null) {
                    $socketNode = Hilos::$cluster?->clientConnections()?->announcingNode($groupSource->acceptKey);
                    if ($socketNode !== null && $socketNode !== $session->nodeId) {
                        return;
                    }
                }
                $signal = new SignalDTO($groupSource, $signal->signalType, $signal->signalName, $signal->data, $signal->meta);
            }
            if ($signal->signalType->getType() === SignalTypeConstants::ACTION && $signal->signalSource->getSource() === SignalSource::WEBSOCKET) {
                $action = $signal->data;
                $socketSession = !$frame->placementRecoveryRelay && $frame->uploadReservation === null && $frame->pageAdmissionId === null
                    && !isset($signal->meta[PageHandoffIdentity::META_PROOF]) && $action instanceof WebSocketActionSignalDTO
                    && $session !== null && $session->nodeId === $frame->originNodeId && $session->nodeId !== $this->localIdentity->nodeId
                    && $session->nodeId === ClusterAcceptKey::nodeOf($action->acceptKey) && $this->isCurrentPeerSession($session, $link)
                    ? $session : null;
                $actionOrigin = $frame->actionRefusalAllowed && $peerReply === null && ActionRequestSource::trackedAction($signal) !== null
                    ? $socketSession : null;
                $signal = new SignalDTO(
                    new PeerActionRequestSource($signal->signalSource, $actionOrigin, $frame->actionRefusalAllowed,
                        $socketSession, $frame->actionPageDeliveryId),
                    $signal->signalType, $signal->signalName, $action, $signal->meta,
                );
            }
            if ($signal->data instanceof WebSocketPageSubscribeSignalDTO && PageHandoffIdentity::fromMeta($signal->meta) !== null) {
                if (($directReply === null && !$this->acceptsSignalOrigin($origin, $frame))
                    || ($directReply !== null && ($directReply->session !== $session || $session->announcedLeave))
                    || ($session !== null && PageHandoffIdentity::isReply($signal, $signal->data) && !$this->isCurrentPeerSession($session, $link))) {
                    return;
                }
                if ($directReply === null && $link !== null && $session !== null) {
                    $directReply = $this->witnessDirectPageReply($session, $frame);
                }
                $meta = $signal->meta;
                unset($meta[PageHandoffIdentity::META_RELAY_FROM], $meta[PageHandoffIdentity::META_REPLY_NODE],
                    $meta[PageHandoffIdentity::META_SOCKET_NODE], $meta[PageHandoffIdentity::META_SOCKET_START],
                    $meta[PageHandoffIdentity::META_RELAY_START]);
                if ($frame->placementRecoveryRelay) {
                    $meta[PageHandoffIdentity::META_RELAY_FROM] = $origin;
                } else {
                    unset($meta[PageHandoffIdentity::META_RELAY_LEADER], $meta[PageHandoffIdentity::META_RELAY_TERM],
                        $meta[PageHandoffIdentity::META_RELAY_SEQUENCE]);
                }
                $signal = new SignalDTO($directReply ?? $signal->signalSource, $signal->signalType, $signal->signalName, $signal->data, $meta);
            }
            $name = $signal->signalName->getName();
            if ($name === HilosSignalConstants::HILOS_UPLOAD_OWNER_CHECK || $name === HilosSignalConstants::HILOS_UPLOAD_OWNER_CHECK_RESULT) {

                $destination = $name === HilosSignalConstants::HILOS_UPLOAD_OWNER_CHECK ? HilosAgentType::HILOS_UPLOADS : SignalSource::DAEMON;
                if ($session === null || !$this->isCurrentPeerSession($session, $link) || $session->nodeId !== $frame->originNodeId
                    || $peerReply === null || $this->uploadMemory === null || $frame->agentType !== $destination || $frame->agentIndex !== null
                    || $frame->placementRecoveryRelay || $signal->signalSource->getSource() !== SignalSource::DAEMON
                    || $signal->signalType->getType() !== SignalTypeConstants::AGENT_SIGNAL || !$signal->data instanceof AgentSignalData) {
                    $peerReply?->refuse(DeliveryRefusalReason::NoAgent);
                    return;
                }
                if ($name === HilosSignalConstants::HILOS_UPLOAD_OWNER_CHECK_RESULT) {
                    if ($signal->data->data instanceof UploadOwnerCheckResultSignalData) {
                        $this->uploadMemory->acceptOwnerResult($signal->data->data, $session);
                    } else {
                        $peerReply->refuse(DeliveryRefusalReason::HandlerFailed);
                    }
                    return;
                }
                $signal = $this->uploadMemory->bindOwnerCheck($signal, $session);
                if ($signal === null) {
                    $peerReply->refuse(DeliveryRefusalReason::NoAgent);
                    return;
                }
            }
            $sink = Hilos::$cluster?->agentSignalSink();
            if ($sink === null) {
                $peerReply?->refuse(DeliveryRefusalReason::NoAgent);
                SignalDelivery::of($frame->signal)->logDrop(
                    "Dropping peer signal for agent '{$frame->agentType}': no local agent signal sink registered",
                );
                return;
            }
            $file = PeerUploadFileOrder::actionFile($frame);

            if ($file !== null && $session !== null) {
                $reply = $this->incomingUploadReply($session, $signal->data);
                $this->uploadActionReplies[$signal->data] = $reply;
                $admission = $session->receivedUploadFiles->defer($file, $frame->toJson(...),
                    static function (bool $live) use ($sink, $frame, $signal): void {
                        // The source may already have the transport receipt. An ended session leaves its browser waiting.
                        if ($live) {
                            $sink->deliverSignalToAgent($frame->agentType, $frame->agentIndex, $signal, $frame->placementRecoveryRelay);
                        }
                    },
                );
                if ($admission !== null) {
                    if ($admission === PeerSendAdmission::Refused) {
                        $reply->reportUnwritten($session->nodeId, null);
                    }
                    return;
                }
            }
            $pageAdmission = null;
            if ($frame->pageAdmissionId !== null) {

                $owner = ClusterAcceptKey::nodeOf($signal->data->acceptKey);
                if ($session === null || !$this->isCurrentPeerSession($session, $link) || ($owner !== null && $owner !== $session->nodeId)) {
                    $peerReply?->refuse(DeliveryRefusalReason::NoAgent);
                    return;
                }
                $pageAdmission = new PeerPageAdmission($frame->pageAdmissionId, $session, $bytes);
            }
            if ($link !== null && $session !== null) {
                $opening ??= $this->witnessPeerPageOpening($session, $frame, $bytes);
            }
            if ($frame->placementRecoveryRelay && $signal->data instanceof WebSocketPageSubscribeSignalDTO
                && $signal->data->deliveryId !== null && PageHandoffIdentity::fromMeta($signal->meta) !== null
                && ($opening?->relay === null || $session === null || $opening->relay->sender !== $session
                    || !$this->isCurrentPeerSession($session, $link))) {
                return;
            }
            if ($opening !== null) {
                if (!$frame->placementRecoveryRelay && $opening->isRevoked()) {
                    return;
                }
                $signal = new SignalDTO($opening, $signal->signalType, $signal->signalName, $signal->data, $signal->meta);
            }
            $sink->deliverSignalToAgent(
                $frame->agentType,
                $frame->agentIndex,
                $signal,
                $frame->placementRecoveryRelay,
                $frame->uploadReservation !== null,
                $peerReply,
                $pageAdmission,
            );
            $peerReply?->defer();
        } catch (RandomException $fatal) {
            throw $fatal;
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
        $this->continueBroadcastDelivery($delivery);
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
     * @param SourceInterestPicture $picture Replacement for both collection lists
     * @param Closure(?int): void $begin Registers the version before addressing begins, null when unchanged
     * @param Closure(int): (void|Generator<int, void>) $complete Releases the barrier after the version's original walk
     * @param ?bool $unchanged Ordered comparison already prepared on the source FIFO
     * @throws ClusterException When the interest topic cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function announceSourceInterest(SourceInterestPicture $picture, Closure $begin, Closure $complete, ?bool $unchanged = null): void
    {
        $this->sourceInterestPublished = true;
        try {
            if ($unchanged === null) {
                $current = $this->sourceInterestTopic->snapshot()->picture;
                $unchanged = $current instanceof SourceInterestPicture && $current->rtCollections === $picture->rtCollections
                    && $current->dbCollections === $picture->dbCollections;
            }
            if ($unchanged) {
                $begin(null);
                return;
            }
            $this->sourceInterestTopic->change(new SourceInterestChange($picture), $begin, $complete);
        } catch (RandomException $fatal) {
            throw $fatal;
        } catch (Throwable $failure) {
            throw new ClusterException("Could not publish reader interest: {$failure->getMessage()}", previous: $failure);
        }
    }

    /**
     * @param SourceInterestPicture $picture Complete pair about to be published
     * @return Generator<int, void, mixed, bool> Ordered comparison against the publisher's present picture
     * @throws PeerTransportException When the publisher holds a different topic
     */
    public function compareSourceInterest(SourceInterestPicture $picture): Generator
    {
        $current = $this->sourceInterestTopic->snapshot()->picture;
        if (!$current instanceof SourceInterestPicture) {
            return false;
        }
        foreach ([[$current->rtCollections, $picture->rtCollections], [$current->dbCollections, $picture->dbCollections]] as [$before, $next]) {
            if (count($before) !== count($next)) {
                return false;
            }
            foreach ($before as $position => $collectionKey) {
                if ($collectionKey !== $next[$position]) {
                    return false;
                }
                yield;
            }
        }
        return true;
    }

    /** @return bool Whether a reader change is owed to an existing exact subscriber */
    public function hasSourceInterestRecipients(): bool
    {
        return $this->sourceInterestTopic->hasRecipients();
    }

    /**
     * @param PeerNodeSession $held Exact new subscriber
     * @throws ClusterException When the initial picture cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function startSourceInterestTopic(PeerNodeSession $held): void
    {
        $guard = $this->sourceInterestSessionGuard($held);
        if (!$guard() || isset($this->sourceInterestStarts[$held])) {
            return;
        }
        $server = WeakReference::create($this);
        $this->sourceInterestStarts[$held] = true;
        $sink = $this->sourceInterestDelivery === null ? null : Hilos::$cluster?->rtSyncSink();
        $sink?->beginSourceInterestSubscription($held);
        $sink = $sink === null ? null : WeakReference::create($sink);
        $this->queueSourceInterestWork(static function (SignalDispatch $dispatch) use ($server, $held, $guard, $sink): Generator {
            try {
                if ($guard()) {
                    yield from $server->get()?->sourceInterestSubscriptionDelivery($held) ?? [];
                }
            } catch (Throwable $failure) {
            }
            $owner = $server->get();
            if ($owner !== null) {
                unset($owner->sourceInterestStarts[$held]);
            }
            yield from $sink?->get()?->finishSourceInterestSubscription($held, $dispatch) ?? [];
            if (isset($failure)) {
                throw $failure;
            }
        }, defer: true);
    }

    /**
     * @param PeerNodeSession $held Exact new subscriber
     * @return Generator<int, void> Registers the initial picture's debts before handing it to the session
     * @throws ClusterException When the initial picture cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function sourceInterestSubscriptionDelivery(PeerNodeSession $held): Generator
    {
        try {
            yield from $this->sourceInterestTopic->subscribeDelivery($held);
        } catch (RandomException $fatal) {
            throw $fatal;
        } catch (Throwable $failure) {
            throw new ClusterException("Could not publish reader interest to {$held->nodeId}: {$failure->getMessage()}", previous: $failure);
        }
    }

    /** @param PeerNodeSession $held Initial query recipient, queued behind the session's subscription */
    private function startSourceInterestQuery(PeerNodeSession $held): void
    {
        if (isset($this->sourceInterestQueries[$held]) || !$this->isCurrentPeerSession($held)) {
            return;
        }
        if (Hilos::$cluster?->rtSyncSink() === null) {
            $this->askInitialSourceInterestQuery($held);
            return;
        }
        $server = WeakReference::create($this);
        $guard = $this->sourceInterestSessionGuard($held);
        $this->queueSourceInterestWork(static function () use ($server, $held, $guard): Generator {
            yield;
            if ($guard()) {
                $server->get()?->askInitialSourceInterestQuery($held);
            }
        }, defer: true);
    }

    /**
     * @internal Current admission of this node's initial reader picture.
     * @param PeerNodeSession $held Exact recipient
     * @return bool Whether the live session has taken the initial picture
     */
    public function hasAdmittedSourceInterest(PeerNodeSession $held): bool
    {
        return $this->isCurrentPeerSession($held) && $this->sourceInterestTopic->serves($held);
    }

    /** @param PeerNodeSession $held Initial query recipient after its source interest snapshot */
    private function askInitialSourceInterestQuery(PeerNodeSession $held): void
    {
        if ($this->hasAdmittedSourceInterest($held) && !isset($this->sourceInterestQueries[$held])) {
            $this->sourceInterestQueries[$held] = true;
            Hilos::$cluster?->rtSyncSink()?->askRtSnapshotsFromNode($held);
        }
    }

    /**
     * @param PeerNodeSession $held Exact recipient, even without a writer
     * @param PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame Version being addressed
     * @param string $json Encoded version shared by its recipients
     * @return Generator<int, void, mixed, bool> Debt registration and whether this session remains a recipient
     * @throws RandomException When the publication or its writer cleanup cannot obtain entropy
     */
    private function sendSourceInterestTopicFrameDelivery(
        PeerNodeSession $held, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame, string $json,
    ): Generator
    {
        $guard = $this->sourceInterestSessionGuard($held);
        if (!$guard()) {
            return false;
        }
        $picture = $frame instanceof PeerTopicSnapshotDTO ? $frame->picture
            : ($frame->change instanceof SourceInterestChange ? $frame->change->picture : null);
        if (!$picture instanceof SourceInterestPicture) {
            return false;
        }
        $sink = Hilos::$cluster?->rtSyncSink();
        $attempt = $held->beginSourceInterestAdmission($frame->version, $frame instanceof PeerTopicSnapshotDTO);
        foreach ($picture->rtCollections as $collectionKey) {
            if (!$guard()) {
                return false;
            }
            $held->visitSourceInterest($collectionKey);
            $sink?->addressSourceInterest($held, $frame->version, [$collectionKey], $attempt->snapshot);
            if ($sink !== null) {
                yield;
            }
        }
        if (!$guard()) {
            return false;
        }
        try {
            $admission = $this->sendPackedToSession($held, $frame, $json);
        } catch (Throwable $failure) {
            $admission = PeerSendAdmission::Refused;
        }
        if ($guard()) {
            if ($admission === PeerSendAdmission::Accepted) {
                $wasStale = $held->sourceInterestIsStale();
                $held->acceptSourceInterest($attempt);
                $confirmation = $sink?->rtCopyConfirmation();
                if (!$wasStale && $held->sourceInterestIsStale() && $confirmation !== null) {
                    yield from $confirmation->retireStaleSessionCues($held);
                } elseif ($attempt->usable && $confirmation !== null) {
                    foreach ($picture->rtCollections as $collectionKey) {
                        if (!$guard()) {
                            return false;
                        }
                        $repairs = $confirmation->takeDeferredRepairs($held, $collectionKey);
                        foreach ($repairs as $resume) {
                            $resume();
                        }
                        if ($repairs !== [] || $confirmation->hasDeferredHolderQueries($held, $collectionKey)) {
                            $sink->noteRtInterestAdmissionProgress($held, $collectionKey, reconsideredRepair: $repairs !== []);
                        }
                        yield;
                    }
                }
            } else {
                $this->rtSnapshotDeadlines->refuseAdmission($attempt);
                yield from $sink?->refuseSourceInterest($held, $frame->version, $picture->rtCollections) ?? [];
            }
        }
        if (isset($failure)) {
            throw $failure;
        }
        // Keep the subscription after a missed change so that a later version exposes the gap.
        return $this->isCurrentPeerSession($held) && ($admission === PeerSendAdmission::Accepted || $frame instanceof PeerTopicChangeDTO);
    }

    /**
     * @param PeerNodeSession $held Authenticated source generation
     * @param PeerSourceInterestAnsweredDTO $frame Version or repair disposition
     */
    private function onSourceInterestAnsweredReceived(PeerNodeSession $held, PeerSourceInterestAnsweredDTO $frame): void
    {
        if ($frame->nodeId === $held->nodeId && $this->isCurrentPeerSession($held)) {
            $sink = Hilos::$cluster?->rtSyncSink();
            if ($sink !== null) {
                $sink->noteSourceInterestAnswered($held, $frame);
            } elseif ($frame->repairId !== null) {
                $held->takeRtSnapshotRepair($frame->repairId)?->answer(
                    $frame->refused ? PeerRtSnapshotOutcome::ProducerRefused : PeerRtSnapshotOutcome::Answered,
                );
            }
        }
    }

    /**
     * @param PeerNodeSession $session Exact reader receiving the disposition
     * @param int $version Reader interest version processed
     * @param list<string> $refusedCollections Collections whose snapshots could not be taken
     * @throws RandomException When peer frame admission or writer cleanup cannot obtain entropy
     */
    public function sendSourceInterestAnswered(PeerNodeSession $session, int $version, array $refusedCollections): void
    {
        $this->sendSourceAnswer(
            $session,
            PeerSourceInterestAnsweredDTO::forVersion($this->localIdentity->nodeId, $version, $refusedCollections),
        );
    }

    /**
     * @param PeerNodeSession $session Exact node that asked for the repair
     * @param int $repairId Attempt that was served
     * @param bool $refused Whether the snapshot could not be taken
     * @throws RandomException When peer frame admission or writer cleanup cannot obtain entropy
     */
    public function sendRtRepairAnswered(PeerNodeSession $session, int $repairId, bool $refused): void
    {
        $this->sendSourceAnswer($session, PeerSourceInterestAnsweredDTO::forRepair($this->localIdentity->nodeId, $repairId, $refused));
    }

    /**
     * @param PeerNodeSession $session Exact recipient of the answer behind the same stream's snapshots
     * @param PeerSourceInterestAnsweredDTO $answer Final disposition
     * @throws RandomException When peer frame admission or writer cleanup cannot obtain entropy
     */
    private function sendSourceAnswer(PeerNodeSession $session, PeerSourceInterestAnsweredDTO $answer): void
    {
        if ($this->isCurrentPeerSession($session)) {
            $this->sendPackedToSession($session, $answer, $answer->toJson());
        }
    }

    /**
     * @internal
     * @param PeerNodeSession $session Exact session taking the obligation
     * @param string $collectionKey Collection owed
     * @param ?int $version Version of the interest
     * @param ?int $repairId Addressed repair
     * @param ?PeerSourceInterestAdmission $admission Physical publication owing the collection
     * @return PeerRtSnapshotWait Attempt registered on the master's deadline index
     */
    public function startRtSnapshotWait(
        PeerNodeSession $session, string $collectionKey, ?int $version, ?int $repairId, ?PeerSourceInterestAdmission $admission = null,
    ): PeerRtSnapshotWait {
        return $this->rtSnapshotDeadlines->start($session, $collectionKey, $version, $repairId, $admission);
    }

    /**
     * @internal
     * @param PeerNodeSession $session Exact generation whose end just took effect
     */
    public function recordRtSnapshotEnd(PeerNodeSession $session): void
    {
        $this->rtSnapshotDeadlines->recordEnd($session->rtSnapshotEnd);
    }

    /**
     * @return ?RtCopyConfirmation Master's gate shared by transport and worker snapshot admission
     */
    public function rtCopyConfirmation(): ?RtCopyConfirmation
    {
        return Hilos::$cluster?->rtSyncSink()?->rtCopyConfirmation();
    }

    /**
     * @param PeerNodeSession $session Exact session whose stream released its row holds
     * @param string $collectionKey Collection restored by the stream
     */
    public function noteRtRowHoldRecovered(PeerNodeSession $session, string $collectionKey): void
    {
        $sink = Hilos::$cluster?->rtSyncSink();
        if ($sink?->rtCopyConfirmation()?->forgetHeldRowsRepair($session, $collectionKey)) {
            $sink->noteRtInterestAdmissionProgress($session, $collectionKey, reconsideredRepair: true);
        }
    }

    /**
     * @param string $collectionKey Read collection being considered for a repair
     * @return bool Whether a remote snapshot can still fill a gap in its copy
     */
    public function needsRemoteRtSnapshot(string $collectionKey): bool
    {
        return Hilos::$cluster?->rtSyncSink()?->canQueryRtHolder($collectionKey, true) ?? true;
    }

    /**
     * @param PeerNodeSession $session Exact source of the missing area
     * @param string $collectionKey Collection the repair owes
     * @param int $repairId Coordinate already registered on the session
     */
    public function registerRtSnapshotRepair(PeerNodeSession $session, string $collectionKey, int $repairId): void
    {
        Hilos::$cluster?->rtSyncSink()?->noteRtSnapshotRepair($session, $collectionKey, $repairId);
    }

    /**
     * @internal
     * @param PeerNodeSession $session Exact recipient of a request already registered in the session
     * @param string $collectionKey Collection whose area is missing
     * @param int $repairId Registered attempt
     * @throws RandomException When peer frame admission or writer cleanup cannot obtain entropy
     */
    public function sendRtSnapshotRepair(PeerNodeSession $session, string $collectionKey, int $repairId): void
    {
        $wait = $session->rtSnapshotRepair($repairId);
        if (!$this->isCurrentPeerSession($session) || $wait === null) {
            return;
        }
        $confirmation = $this->rtCopyConfirmation();
        $read = $confirmation?->readInterest($collectionKey);
        $request = new PeerRtSnapshotRequestDTO($this->localIdentity->nodeId, $collectionKey, $repairId);
        $admission = PeerSendAdmission::Refused;
        try {
            $admission = $this->sendPackedToSession(
                $session, $request, $request->toJson(),
                mayAdmit: function () use ($session, $wait, $collectionKey, $repairId, $confirmation, $read): bool {
                    if ($session->rtSnapshotRepair($repairId) === $wait && $this->needsRemoteRtSnapshot($collectionKey)
                        && ($confirmation === null || ($read !== null && $confirmation->readInterest($collectionKey) === $read
                            && $session->hasAdmittedRtInterest($collectionKey, $read->version)))) {
                        return true;
                    }
                    $session->cancelUnsentRtSnapshotRepair($wait);
                    return false;
                },
            );
        } finally {
            if ($admission !== PeerSendAdmission::Accepted && $this->isCurrentPeerSession($session)
                && $session->rtSnapshotRepair($repairId) === $wait) {
                $session->takeRtSnapshotRepair($repairId)?->answer(PeerRtSnapshotOutcome::AdmissionRefused);
            }
        }
    }

    /**
     * @param string $nodeId Node asked
     * @param string $collectionKey Collection whose snapshot was canceled
     * @param bool $byLiveChange Whether a local change canceled its snapshot
     * @return bool Whether the exact session still awaits a repair
     * @throws RandomException When sending the snapshot repair request encounters an entropy refusal
     */
    public function requestRtSnapshotAgain(string $nodeId, string $collectionKey, bool $byLiveChange): bool
    {
        return ($this->sessions[$nodeId] ?? null)?->requestRtSnapshotAgain($collectionKey, $byLiveChange) ?? false;
    }

    /** @param Closure(Closure(SignalDispatch): Generator<int, void>, bool=, bool=, ?SignalDispatch=): void $deliver Guarded source FIFO */
    public function setSourceInterestDelivery(Closure $deliver): void
    {
        $this->sourceInterestDelivery = $deliver;
    }

    /** @param Closure(Closure(SignalDispatch): Generator<int, void>, bool=, bool=, ?SignalDispatch=): void $deliver Original FIFO binding */
    public function removeSourceInterestDelivery(Closure $deliver): void
    {
        if ($this->sourceInterestDelivery === $deliver) {
            $this->sourceInterestDelivery = null;
        }
    }

    /** @param DeliveryCleanup $cleanup Master's retirement queue, including during connection drain */
    public function setRtClaimRefusalCleanup(DeliveryCleanup $cleanup): void
    {
        $this->rtClaimRefusalCleanup = $cleanup;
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
        if ($operation instanceof RtSyncStreamOperation && $this->sourceInterestPublished
            && !in_array($operation->collectionKey, $this->localRtReaderInterest(), true)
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

    /** @return list<string> RT side of the current published reader picture */
    public function localRtReaderInterest(): array
    {
        try {
            $picture = $this->sourceInterestTopic->snapshot()->picture;
        } catch (PeerTransportException $failure) {
            Logger::warning("Could not read the local source interest: {$failure->getMessage()}");
            return [];
        }

        return $picture instanceof SourceInterestPicture ? $picture->rtCollections : [];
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
     * @param bool $fresh Whether this master has installed the current authority's freeze decision
     */
    private function reportProtectedModeFreshness(bool $fresh): void
    {
        $row = Hilos::$rt?->hilosProtectedModeRuntime;
        if ($row === null || $this->rtSyncStreamHold === null) {
            return;
        }
        $key = StateProtectedModeRuntime::RT_ITEM;
        $id = $row->getId();
        $wasFresh = RtStaleness::staleSince($key, $id) === null;
        if ($fresh !== $wasFresh) {
            ($this->rtSyncStreamHold)(null, $key, [$id], $fresh ? null : microtime(true), null);
        }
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
     * @throws RandomException When a recipient cannot obtain entropy during admission or writer cleanup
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
     * @param PeerLink|PeerNodeSession $source Authenticated frame source
     * @param PeerDbSyncDTO $frame Received DB sync frame
     */
    public function onDbSyncReceived(PeerLink|PeerNodeSession $source, PeerDbSyncDTO $frame): void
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
     * Implements {@see RtSyncMesh}. Immediate callers address a node by id. Retained work
     * captures its session and calls {@see streamRtSnapshotToSession()}. A session between
     * writers can take the snapshot and carry it when its next writer attaches.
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
        if ($held !== null) {
            $this->streamRtSnapshotToSession($held, $collectionKey, $scope, $partialOwner, $origin);
        }
    }

    /**
     * @param PeerNodeSession $session Exact recipient with current RT interest, including between writers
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
    ): PeerSendAdmission {
        if (!$this->nodeReaderMap->holds($session->nodeId, SourceChange::KIND_RT, $collectionKey)) {
            return PeerSendAdmission::Refused;
        }
        return $this->streamAcceptedRtSnapshotToSession($session, $collectionKey, $scope, $partialOwner, $origin);
    }

    /**
     * @internal A version or repair already accepted by the source FIFO uses the exact session's retained interest.
     * @param PeerNodeSession $session Exact reader whose work was accepted
     * @param string $collectionKey Collection being handed over
     * @param RtSnapshotScope $scope Area this node owns
     * @param bool $partialOwner Whether this node holds only part of the collection
     * @param ?SignalDispatch $origin Causal operation
     * @return PeerSendAdmission Whether the session took the snapshot
     * @throws InvalidFormatException When a standalone row's set field is malformed
     * @throws LogicException When the source's version pages have closed
     */
    public function streamAcceptedRtSnapshotToSession(
        PeerNodeSession $session,
        string $collectionKey,
        RtSnapshotScope $scope,
        bool $partialOwner,
        ?SignalDispatch $origin,
    ): PeerSendAdmission {
        if (!$this->isCurrentPeerSession($session) || !isset($this->sourceInterestRtKeys[$session][$collectionKey])) {
            return PeerSendAdmission::Refused;
        }
        $session->rtSyncStream()->sendSnapshot($collectionKey, $scope, $this->localIdentity->nodeId, $partialOwner, origin: $origin);
        return PeerSendAdmission::Accepted;
    }

    /**
     * Asks one node for the collections this node holds nothing of.
     *
     * Implements {@see RtSyncMesh}. The exact session takes the query after this node's interest.
     * The holder filters its answer through the reader map filled by that picture.
     *
     * An empty list is not a frame. It would say nothing a holder could act on — it does not
     * know what this node is missing — and read generously it would ask for the whole runtime
     * of every peer.
     *
     * @param PeerNodeSession $session Exact recipient after its interest picture
     * @param list<string> $collectionKeys RT collections this node holds nothing of
     * @param ?RtCopyConfirmation $firstCopy Shared admission of initial and first-confirmation queries
     * @param ?list<RtHolderQuery> $queries Exact cues with their original selection conditions
     * @throws RandomException When peer frame admission or writer cleanup cannot obtain entropy
     */
    public function sendRtSnapshotQueryToNode(
        PeerNodeSession $session, array $collectionKeys, ?RtCopyConfirmation $firstCopy = null, ?array $queries = null,
    ): void {
        if (!$this->isCurrentPeerSession($session)) {
            return;
        }
        if ($queries !== null) {
            $this->sendSelectedRtHolderQueries($session, $queries);
            return;
        }
        if ($firstCopy !== null && !$this->sourceInterestTopic->serves($session)) {
            return;
        }
        $collectionKeys = Hilos::$cluster?->rtSyncSink()?->rtCopiesAvailableForQuery($collectionKeys) ?? $collectionKeys;
        if ($firstCopy !== null) {
            $collectionKeys = array_values(array_filter($collectionKeys,
                static fn (string $key): bool => $firstCopy->isRead($key) && $firstCopy->mayAskHolderOnFirstCopy($session, $key)));
        }
        if ($collectionKeys === []) {
            return;
        }

        $frame = new PeerRtSnapshotQueryDTO($this->localIdentity->nodeId, $collectionKeys);
        if ($this->sendPackedToSession($session, $frame, $frame->toJson()) === PeerSendAdmission::Accepted) {
            $firstCopy?->noteFirstHolderQuery($session, $collectionKeys);
        }
    }

    /**
     * @param PeerNodeSession $session Exact holder at this slot or on a deferred pass
     * @param list<RtHolderQuery> $queries Original questions still owed at the slot
     * @throws RandomException When peer frame admission or writer cleanup cannot obtain entropy
     */
    private function sendSelectedRtHolderQueries(PeerNodeSession $session, array $queries): void
    {
        $sink = Hilos::$cluster?->rtSyncSink();
        $confirmation = $sink?->rtCopyConfirmation();
        if ($confirmation === null) {
            return;
        }
        $canAdmit = static fn (RtHolderQuery $query): bool => $sink->canQueryRtHolder($query->collectionKey, $query->evenHeld)
            && $confirmation->admitsHolderQuery(
                $session, $query, $session->hasAdmittedRtInterest($query->collectionKey, $query->read->version),
            );
        $ready = array_filter($queries, $canAdmit);
        if ($ready === []) {
            return;
        }
        $selected = [];
        $first = [];
        foreach ($ready as $query) {
            $selected[] = $query->collectionKey;
            if ($query->first) {
                $first[] = $query->collectionKey;
            }
        }

        $frame = new PeerRtSnapshotQueryDTO($this->localIdentity->nodeId, array_values(array_unique($selected)));
        $this->sendPackedToSession(
            $session, $frame, $frame->toJson(),
            mayAdmit: function () use ($canAdmit, $ready, $confirmation, $session, $sink): bool {
                if (!$this->isCurrentPeerSession($session)) {
                    return false;
                }
                $stillReady = array_filter($ready, $canAdmit);
                if (count($stillReady) === count($ready)) {
                    return true;
                }
                // The packed names can no longer go together. Reconsider any surviving cues on the FIFO.
                foreach ($stillReady as $query) {
                    $confirmation->deferHolderQuery($session, $query);
                    $sink->noteRtInterestAdmissionProgress($session, $query->collectionKey);
                }
                return false;
            },
            positionAssigned: static function () use ($confirmation, $session, $first): void {
                $confirmation->noteFirstHolderQuery($session, $first);
            },
        );
    }

    /** @return Generator<int, int> Original session slots for a broad holder query */
    public function rtHolderQuerySlots(): Generator
    {
        return ($this->sessionIndex ??= new SignalHoldIndex())->candidates();
    }

    /**
     * @param Generator<int, int> $slots Original session slots captured before selection
     * @param list<RtHolderQuery> $queries Selected cues, still to be checked at each slot
     * @return Generator<int, void> One bounded group per admission visit
     * @throws RandomException When a recipient visit cannot obtain entropy during admission or writer cleanup
     */
    public function rtHolderQueryDelivery(Generator $slots, array $queries): Generator
    {
        if ($queries === []) {
            return;
        }
        foreach ($this->walkSessionSlots($slots) as $session) {
            yield;
            if ($session === null) {
                continue;
            }
            for ($offset = 0; $offset < count($queries) && $this->isCurrentPeerSession($session); $offset += self::RT_HOLDER_QUERY_KEYS_PER_FRAME) {
                $this->sendSelectedRtHolderQueries($session, array_slice($queries, $offset, self::RT_HOLDER_QUERY_KEYS_PER_FRAME));
                yield;
            }
        }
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
     * @param ?RtCopyConfirmation $firstCopy Shared admission when this broadcast follows first confirmation
     * @throws RandomException When a recipient cannot obtain entropy during admission or writer cleanup
     */
    public function broadcastRtSnapshotQuery(array $collectionKeys, ?RtCopyConfirmation $firstCopy = null): void
    {
        if ($collectionKeys === []) {
            return;
        }

        $frame = new PeerRtSnapshotQueryDTO($this->localIdentity->nodeId, $collectionKeys);
        if ($firstCopy === null) {
            $this->broadcastToNodes($frame);
            return;
        }
        $this->continueBroadcastDelivery($this->walkSessionFanout(
            ($this->sessionIndex ??= new SignalHoldIndex())->candidates(), $frame, null, $firstCopy,
        ));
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
     * @param PeerNodeSession $session Exact session that asked for the collection
     * @param ?string $originNodeId Node that wrote these rows, or null when this node wrote them
     * @param string $collectionKey RT collection the rows belong to
     * @param array<string, array<string, mixed>> $rows Rows by state id, as this node holds them
     * @param bool $acceptedQuery Whether the offer answers the query currently at the head of the source FIFO
     * @throws RandomException When peer frame admission or writer cleanup cannot obtain entropy
     */
    public function sendRtReplicaOfferToNode(
        PeerNodeSession $session,
        ?string $originNodeId,
        string $collectionKey,
        array $rows,
        bool $acceptedQuery = false,
    ): void {
        if ($rows === [] || !$this->isCurrentPeerSession($session)) {
            return;
        }
        // Later topic work cannot change this query's retained position while it is being answered.
        $reads = $acceptedQuery ? isset($this->sourceInterestRtKeys[$session][$collectionKey])
            : $this->nodeReaderMap->holds($session->nodeId, SourceChange::KIND_RT, $collectionKey);
        if (!$reads) {
            return;
        }

        $frame = new PeerRtReplicaOfferDTO(
            $originNodeId ?? $this->localIdentity->nodeId,
            $collectionKey,
            $rows,
        );
        $this->sendPackedToSession($session, $frame, $frame->toJson());
    }

    /**
     * Publishes the local picture and folds it here without a frame. A session takes every
     * replacement behind its previously streamed RT writes, including the last write of a released claim.
     *
     * @param list<PeerRtClaimEntry> $claims What each agent of this node owns
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @throws ClusterException When folding or publishing the picture fails
     * @throws PeerTransportException When the existing picture has the wrong type
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function announceRtClaims(array $claims, ?SignalDispatch $origin = null): void
    {
        $published = $this->rtClaimsTopic?->snapshot()->picture;
        if (!$published instanceof RtClaimsPicture || !$published->matches($claims)) {
            $this->publishRtClaims($claims, $origin);
        }
    }

    /**
     * @param list<PeerRtClaimEntry> $claims Complete local report
     * @param SignalDispatch $origin Causal operation of the announcement
     * @param Closure(): bool $isCurrent Whether the claim report is still the source's basis
     * @return Generator<int, void> Compares and publishes the local report on the source FIFO
     * @throws PeerTransportException When the existing picture has the wrong type
     */
    public function announceRtClaimsDelivery(array $claims, SignalDispatch $origin, Closure $isCurrent): Generator
    {
        do {
            $published = $this->rtClaimsTopic?->snapshot()->picture;
            $unchanged = $published instanceof RtClaimsPicture && (yield from $published->matchesDelivery($claims));
            if (!$isCurrent()) {
                return;
            }
        } while ($published !== $this->rtClaimsTopic?->snapshot()->picture);
        if (!$unchanged) {
            yield from $this->captureBroadcastDelivery(fn () => $this->publishRtClaims($claims, $origin));
        }
    }

    /**
     * @param list<PeerRtClaimEntry> $claims Changed local report
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @throws ClusterException When folding or publishing the picture fails
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function publishRtClaims(array $claims, ?SignalDispatch $origin): void
    {
        if ($this->peerOwnersRetired) {
            return;
        }
        try {
            if ($this->rtClaimsTopic !== null) {
                Hilos::$cluster?->rtClaimSink()?->applyRemoteRtClaims($this->localIdentity->nodeId, $claims, $origin);
                $this->rtClaimsTopic->change(new RtClaimsChange($claims));
                return;
            }

            $server = WeakReference::create($this);
            $this->rtClaimsTopic = new PeerTopicPublisher(
                PeerTopicName::RtClaims,
                new RtClaimsPicture($claims),
                static fn (PeerNodeSession $held, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame, string $json): bool =>
                    $server->get()?->sendRtTopicFrame($held, $frame, $json) === PeerSendAdmission::Accepted,
                static fn (): iterable => $server->get()?->peerTopicSessionCandidates() ?? [],
                static fn (Generator $delivery) => $server->get()?->continueBroadcastDelivery($delivery),
            );
            $candidates = $this->peerTopicSessionCandidates();
            Hilos::$cluster?->rtClaimSink()?->applyRemoteRtClaims($this->localIdentity->nodeId, $claims, $origin);
            $this->continueBroadcastDelivery($this->walkRtClaimsTopicStarts($candidates));
        } catch (RandomException $fatal) {
            throw $fatal;
        } catch (Throwable $failure) {
            throw new ClusterException("Could not publish RT claims: {$failure->getMessage()}", previous: $failure);
        }
    }

    /** @return Generator<int, ?PeerNodeSession> Exact session slots present at publication */
    private function peerTopicSessionCandidates(): Generator
    {
        return $this->walkSessionSlots(($this->sessionIndex ??= new SignalHoldIndex())->candidates($this->sessionSequence));
    }

    /**
     * @param Generator<int, int> $slots Original finite session roster
     * @return Generator<int, ?PeerNodeSession> Current occupant of each original slot, if still present
     */
    private function walkSessionSlots(Generator $slots): Generator
    {
        foreach ($slots as $slot) {
            yield $this->sessionsBySlot[$slot] ?? null;
        }
    }

    /**
     * @param Generator<int, ?PeerNodeSession> $candidates Peers present when the first picture was published
     * @return Generator<int, void> One waiting recipient visit per step
     * @throws ClusterException When admitting a snapshot fails
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function walkRtClaimsTopicStarts(Generator $candidates): Generator
    {
        yield;
        foreach ($candidates as $held) {
            if ($held !== null && isset($this->rtClaimsTopicStarts[$held])) {
                // A snapshot admission can itself publish a new picture during session cleanup.
                yield from $this->captureBroadcastDelivery(fn () => $this->startRtClaimsTopic($held));
            } else {
                yield;
            }
        }
    }

    /**
     * Starts after membership on every fresh session, even if the first picture is empty.
     *
     * @param PeerNodeSession $held Exact recipient that already took its membership snapshot
     * @throws ClusterException When admitting the snapshot fails
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function startRtClaimsTopic(PeerNodeSession $held): void
    {
        if (!$this->isCurrentPeerSession($held) || !$this->membershipTopic->publisher->serves($held)) {
            return;
        }
        if ($this->rtClaimsTopic === null) {
            $this->rtClaimsTopicStarts[$held] = true;
            return;
        }
        unset($this->rtClaimsTopicStarts[$held]);
        try {
            $this->rtClaimsTopic->subscribe($held);
        } catch (RandomException $fatal) {
            throw $fatal;
        } catch (Throwable $failure) {
            throw new ClusterException("Could not publish RT claims to {$held->nodeId}: {$failure->getMessage()}", previous: $failure);
        }
    }

    /**
     * @param PeerNodeSession $held Exact recipient, including between writers
     * @param PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame Snapshot or consecutive change
     * @param string $json Encoded topic frame shared by the recipients
     * @return PeerSendAdmission Disposition on the exact session, after numbering
     * @throws RandomException When the publication or its writer cleanup cannot obtain entropy
     */
    private function sendRtTopicFrame(
        PeerNodeSession $held, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame, string $json,
    ): PeerSendAdmission {
        if (!$this->isCurrentPeerSession($held)) {
            return PeerSendAdmission::Refused;
        }
        $admission = PeerSendAdmission::Refused;
        try {
            $admission = $this->sendPackedToSession($held, $frame, $json);
        } finally {
            if ($admission !== PeerSendAdmission::Accepted) {
                $this->refuseTopicAdmission($held);
            }
        }
        return $this->isCurrentPeerSession($held) ? $admission : PeerSendAdmission::Refused;
    }

    /**
     * @internal Ends a current session that missed a topic version, at admission.
     * @param PeerNodeSession $held Exact recipient whose topic frame was refused
     */
    public function refuseTopicAdmission(PeerNodeSession $held): void
    {
        if ($this->isCurrentPeerSession($held)) {
            $held->session->end(PeerSessionEndReason::TopicAdmissionRefused);
        }
    }

    /**
     * @param PeerNodeSession $held Exact owner on the numbered source FIFO
     * @param PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame Snapshot or consecutive change
     */
    private function queueRtClaimsFrame(PeerNodeSession $held, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame): void
    {
        $exact = $this->sourceInterestSessionGuard($held);
        if (!$exact()) {
            return;
        }
        $previous = $this->rtClaimsAdmissions[$held] ?? null;
        if ($frame instanceof PeerTopicSnapshotDTO) {
            if ($previous !== null) {
                return;
            }
        } elseif (!is_int($previous) || $frame->version <= $previous) {
            return;
        } elseif ($frame->version !== $previous + 1) {
            $this->rtClaimsAdmissions[$held] = false;
            $this->retireRtClaimsCopy($held);
            Logger::warning("Peer topic {$frame->topic->value} from {$held->nodeId}: version {$frame->version} after {$previous}, "
                . 'copy is stale until the next session');
            return;
        }
        $this->rtClaimsAdmissions[$held] = $frame->version;
        $server = WeakReference::create($this);
        $isCurrent = static fn (): bool => $exact() && is_int($server->get()?->rtClaimsAdmissions[$held] ?? null);
        $this->queueSourceInterestWork(static function (SignalDispatch $dispatch) use ($server, $held, $frame, $isCurrent): Generator {
            yield from $server->get()?->acceptRtClaimsFrame($held, $frame, $dispatch, $isCurrent) ?? [];
        }, defer: true);
    }

    /**
     * @param PeerNodeSession $held Exact owner at this FIFO position
     * @param PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame Complete list at this version
     * @param SignalDispatch $dispatch Causal operation of the observation
     * @param Closure(): bool $isCurrent Exact session and FIFO binding
     * @return Generator<int, void> Bounded preparation before committing the accepted version
     * @throws PeerTransportException When the frame belongs to another copy
     * @throws ClusterException When the addressed picture cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When the executor cannot arm the stop deadline
     */
    private function acceptRtClaimsFrame(
        PeerNodeSession $held, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame, SignalDispatch $dispatch, Closure $isCurrent,
    ): Generator {
        if (!$isCurrent()) {
            return;
        }
        $copy = $this->rtClaimsCopies[$held] ?? null;
        $basis = $copy?->version;
        if ($frame instanceof PeerTopicSnapshotDTO) {
            $picture = $frame->picture;
            if ($copy !== null || !$picture instanceof RtClaimsPicture) {
                return;
            }
        } elseif (!$copy?->fresh || !$frame->change instanceof RtClaimsChange || $frame->version <= $basis) {
            return;
        } elseif ($frame->version !== $basis + 1) {
            $copy->applyChange($held, $frame);
            if (!$copy->fresh) {
                $this->retireRtClaimsCopy($held);
            }
            return;
        } else {
            $picture = $frame->change->picture;
        }
        foreach ($picture->prepareRepairCollections() as $_) {
            if (!$isCurrent()) {
                return;
            }
            yield;
        }
        if (!$isCurrent() || ($this->rtClaimsCopies[$held] ?? null) !== $copy
            || ($copy !== null && (!$copy->fresh || $copy->version !== $basis))) {
            return;
        }
        if ($frame instanceof PeerTopicSnapshotDTO) {
            $copy = new PeerTopicCopy(PeerTopicName::RtClaims, $held->nodeId);
            $copy->applySnapshot($held, $frame);
        } else {
            $copy->applyChange($held, $frame);
        }
        unset($this->rtClaimsCopies[$held]);
        $this->rtClaimsCopies[$held] = $copy;
        if (!$held->announcedLeave) {
            $this->applyRtClaimsObservation($held, $copy, $dispatch);
        }
    }

    /**
     * @param PeerNodeSession $held Exact owner of an available picture
     * @param PeerTopicCopy $copy Accepted claims, also reused after an announced leave
     * @param ?SignalDispatch $origin Causal operation when the copy was accepted on the source FIFO
     * @throws ClusterException When the addressed picture cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When the executor cannot arm the stop deadline
     */
    private function applyRtClaimsObservation(PeerNodeSession $held, PeerTopicCopy $copy, ?SignalDispatch $origin = null): void
    {
        $observation = $this->observeRtClaims($held, $copy);
        Hilos::$cluster?->rtClaimSink()?->applyRemoteRtClaims(
            $observation->nodeId, $observation->picture->claims, $origin, $observation->isCurrent,
        );
    }

    /** @param PeerNodeSession $held Exact generation ending or being retired with this master */
    private function retireRtClaimsTopic(PeerNodeSession $held): void
    {
        $this->rtClaimsTopic?->unsubscribe($held);
        unset($this->rtClaimsTopicStarts[$held], $this->rtClaimsAdmissions[$held]);
        $this->retireRtClaimsCopy($held);
        unset($this->rtClaimsCopies[$held]);
    }

    /** @param PeerNodeSession $held Exact generation that lost the freshness of its copy */
    private function retireRtClaimsCopy(PeerNodeSession $held): void
    {
        $copy = $this->rtClaimsCopies[$held] ?? null;
        if ($copy === null) {
            return;
        }
        $copy->markStale($held);
        if (($this->sessions[$held->nodeId] ?? null) === $held) {
            Hilos::$cluster?->rtClaimSink()?->forgetRemoteRtClaims($held->nodeId);
        }
    }

    /**
     * Captures the current pictures together with their exact session guards.
     *
     * @param ?string $nodeId One owner to observe, or null for all fresh copies
     * @return list<RtClaimsObservation> Fresh pictures in order of acceptance
     */
    public function freshRtClaims(?string $nodeId = null): array
    {
        if ($nodeId !== null) {
            $held = $this->sessions[$nodeId] ?? null;
            $copy = $held === null ? null : $this->freshRtClaimsCopy($held);

            return $copy === null ? [] : [$this->observeRtClaims($held, $copy)];
        }
        $observations = [];
        foreach ($this->freshRtClaimsDelivery() as $observation) {
            if ($observation !== null) {
                $observations[] = $observation;
            }
        }
        return $observations;
    }

    /** @return Generator<int, ?RtClaimsObservation> One copy slot per step, in order of acceptance */
    public function freshRtClaimsDelivery(): Generator
    {
        foreach ($this->rtClaimsCopies as $held => $copy) {
            yield $copy->fresh && $this->isCurrentPeerSession($held) && !$held->announcedLeave ? $this->observeRtClaims($held, $copy) : null;
        }
    }

    /**
     * @param PeerNodeSession $held Exact owner whose claim can supply a repair
     * @return ?RtClaimsPicture Its current accepted picture, if still available
     */
    public function freshRtClaimPicture(PeerNodeSession $held): ?RtClaimsPicture
    {
        $picture = $this->freshRtClaimsCopy($held)?->picture;

        return $picture instanceof RtClaimsPicture ? $picture : null;
    }

    /**
     * @param PeerNodeSession $held Exact owner of the copy
     * @return ?PeerTopicCopy Fresh claims of the session if it still participates
     */
    private function freshRtClaimsCopy(PeerNodeSession $held): ?PeerTopicCopy
    {
        $copy = $this->rtClaimsCopies[$held] ?? null;

        return $copy?->fresh && $this->isCurrentPeerSession($held) && !$held->announcedLeave ? $copy : null;
    }

    /**
     * @param PeerNodeSession $held Session that supplied the claims
     * @param PeerTopicCopy $copy Exact copy the work depends on, even after its next version arrives
     * @return RtClaimsObservation One accepted picture and the freshness of its copy
     */
    private function observeRtClaims(PeerNodeSession $held, PeerTopicCopy $copy): RtClaimsObservation
    {
        /** @var RtClaimsPicture $picture */
        $picture = $copy->picture;
        $server = WeakReference::create($this);
        $source = WeakReference::create($held);
        $announcedLeaves = $held->announcedLeaves;
        return new RtClaimsObservation($held->nodeId, $picture, static function () use ($copy, $server, $source, $announcedLeaves): bool {
            $original = $source->get();
            return $copy->fresh && $original !== null && !$original->announcedLeave && $original->announcedLeaves === $announcedLeaves
                && $server->get()?->isCurrentPeerSession($original) === true;
        });
    }

    /**
     * Captures the same recipient generation for the refusal and the Stops it requires.
     * A Stop counts as sent when its marked request takes a numbered position.
     * Its outcome callback can receive a new route after a same-start rejoin.
     *
     * @internal
     * @param string $nodeId Recipient of both the picture and the dependent order
     * @return Closure(PeerStopAgentDTO, Closure(PeerRequestOutcome, ?Closure=): void, Closure(): void, Closure(): bool): void
     *     Exact route, admission mark and permission at the write turn
     */
    public function rtClaimRefusalStopRoute(string $nodeId): Closure
    {
        $held = $this->sessions[$nodeId] ?? null;
        if ($held !== null && (!$this->isCurrentPeerSession($held) || !$this->membershipTopic->publisher->serves($held))) {
            $held = null;
        }
        return function (PeerStopAgentDTO $stop, Closure $outcome, Closure $admitted, Closure $current) use ($held): void {
            $session = $held !== null && $this->sessionForAdmission($held->nodeId) === $held && $this->isCurrentPeerSession($held)
                ? $held : null;
            $this->sendRequest(
                $session,
                $stop,
                function (PeerRequestOutcome $result) use ($outcome, $session): void {
                    $retryRoute = $result->outcome === DeliveryOutcome::Expired && $session !== null && $this->isCurrentPeerSession($session)
                        ? $this->hostedRefusalStopRoute($session) : null;
                    $outcome($result, $retryRoute);
                },
                fn (PeerRequestWire $wire, PeerPendingRequest $request): bool => $this->sendPackedToSession(
                    $session, $stop, $wire->line($stop), mayAdmit: $current, request: $request, positionAssigned: $admitted,
                ) !== PeerSendAdmission::Refused,
            );
        };
    }

    /**
     * @param PeerNodeSession $held Exact session whose refusal publication precedes a repeated dependent Stop
     * @return ?Closure The existing refusal request route for the current published refusal picture
     */
    private function hostedRefusalStopRoute(PeerNodeSession $held): ?Closure
    {
        $topic = $this->rtClaimRefusalsTopics[$held->nodeId] ?? null;
        if (!$this->isCurrentPeerSession($held) || $topic === null || $topic[self::REFUSAL_START] !== $held->remoteStart
            || !$topic[self::REFUSAL_PUBLISHER]->serves($held)) {
            return null;
        }
        $publisher = $topic[self::REFUSAL_PUBLISHER];
        $route = $this->rtClaimRefusalStopRoute($held->nodeId);
        return static function (PeerStopAgentDTO $stop, Closure $outcome, Closure $admitted, Closure $current) use ($held, $publisher, $route): void {
            $mayAdmit = static function () use ($held, $publisher, $stop, $current): bool {
                if (!$current() || !$publisher->serves($held)) {
                    return false;
                }
                $picture = $publisher->snapshot()->picture;
                return $picture instanceof RtClaimRefusalsPicture && array_any(
                    $picture->refusals,
                    static fn (RtClaimRefusal $refusal): bool => $refusal->authorityTerm === $stop->authorityTerm
                        && $refusal->agentType === $stop->agentType && $refusal->agentIndex === $stop->agentIndex,
                );
            };
            $route($stop, $outcome, $admitted, $mayAdmit);
        };
    }

    /**
     * Publishes the complete current list for one remote node start.
     *
     * @param string $nodeId Node whose claims were judged
     * @param list<RtClaimRefusal> $refusals Current decisions, including an empty replacement
     * @throws ClusterException When the addressed picture cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function publishRtClaimRefusals(string $nodeId, array $refusals): void
    {
        try {
            $authority = $this->localRtClaimLeadership();
            if ($this->peerOwnersRetired || $authority?->leads !== true) {
                return;
            }
            if (array_any($refusals, static fn (RtClaimRefusal $refusal): bool => $refusal->authorityTerm !== $authority->term)) {
                return;
            }

            $held = $this->sessions[$nodeId] ?? null;
            $topic = $this->rtClaimRefusalsTopics[$nodeId] ?? null;
            if ($held !== null && $topic !== null && $topic[self::REFUSAL_START] !== $held->remoteStart) {
                return;
            }
            if ($topic === null && $held !== null) {
                $this->startRtClaimRefusalsTopic($held);
                $topic = $this->rtClaimRefusalsTopics[$nodeId] ?? null;
            }
            if ($topic !== null) {
                $this->replaceRtClaimRefusals($topic[self::REFUSAL_PUBLISHER], $refusals);
            }
        } catch (RandomException $fatal) {
            throw $fatal;
        } catch (Throwable $failure) {
            throw new ClusterException("Could not publish RT claim refusals to {$nodeId}: {$failure->getMessage()}", previous: $failure);
        }
    }

    /**
     * Retains a leader's local decisions at the claim fold's position. A withdrawal without
     * an executing fold takes its own position in the same FIFO.
     *
     * @param RtClaimRefusalList $refusals Current decisions shared with the registry
     * @param Closure(RtClaimRefusal): bool $retains Whether the registry supplies this exact judgment now
     * @param Closure(RtClaimRefusal, ?SignalDispatch, Closure(): void): void $afterRefusal Dependent Stop with its admission mark
     * @param ?SignalDispatch $origin Exact claim apply, absent for an independent withdrawal
     * @throws ClusterException When the local decision cannot be scheduled
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function publishLocalRtClaimRefusals(
        RtClaimRefusalList $refusals, Closure $retains, Closure $afterRefusal, ?SignalDispatch $origin,
    ): void {
        try {
            $authority = $this->localRtClaimLeadership();
            if ($this->peerOwnersRetired || $authority?->leads !== true) {
                return;
            }
            $previous = $this->localRtClaimRefusalVersion;
            $retired = $previous?->localEffectsComplete ? $previous : null;
            $version = new RtClaimRefusalVersion($refusals, $authority->term);
            $this->localRtClaimRefusalVersion = $version;
            $applied = $this->appliedRtClaimScope($this->localIdentity->nodeId, $this->localStart, $authority->term);
            $server = WeakReference::create($this);
            $this->dispatchRtClaimRefusalWork(static function (?SignalDispatch $dispatch = null) use (
                $server, $version, $applied, $retains, $afterRefusal,
            ): Generator {
                $stop = static fn (RtClaimRefusal $refusal, Closure $admitted) => $afterRefusal($refusal, $dispatch, $admitted);
                yield from $server->get()?->walkLocalRtClaimRefusals($version, $applied, $retains, $stop) ?? [];
            }, $origin, $this->retireLocalRtClaimRefusals($version, $retired));
        } catch (RandomException $fatal) {
            throw $fatal;
        } catch (Throwable $failure) {
            throw new ClusterException("Could not publish local RT claim refusals: {$failure->getMessage()}", previous: $failure);
        }
    }

    /**
     * @param string $agentType Agent type of the operation
     * @param ?string $agentIndex Address of the instance, or null for a singleton
     * @return bool Whether the leader has refused this local agent's claim
     * @throws PeerTransportException When the local membership picture belongs to another topic
     */
    public function localRtClaimRefusesRestart(string $agentType, ?string $agentIndex): bool
    {
        $version = $this->localRtClaimRefusalVersion;
        if (!$version?->picture instanceof RtClaimRefusalList || !$version->picture->concerns($agentType, $agentIndex)) {
            return false;
        }
        $claim = $this->localRtClaimLeadership();
        return !$this->peerOwnersRetired && $claim?->leads === true && $claim->term === $version->term;
    }

    /**
     * @param RtClaimRefusalVersion $version Local publication admitted at this position in the source FIFO
     * @param RtClaimRefusalDecisions $applied Exact decision history of the leadership that published it
     * @param Closure(RtClaimRefusal): bool $retains Whether the registry supplies this exact judgment now
     * @param Closure(RtClaimRefusal, Closure(): void): void $stop Dependent local Stop and its admission mark
     * @return Generator<int, void> Bounded preparation, withdrawal and local effects
     * @throws PeerTransportException When the local membership picture belongs to another topic
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When the executor cannot arm the stop deadline
     */
    private function walkLocalRtClaimRefusals(
        RtClaimRefusalVersion $version, RtClaimRefusalDecisions $applied, Closure $retains, Closure $stop,
    ): Generator {
        $authorityCurrent = function () use ($applied): bool {
            if ($this->peerOwnersRetired || $this->appliedRtClaimRefusals !== $applied) {
                return false;
            }
            $claim = $this->localRtClaimLeadership();
            return $claim?->leads === true && $claim->term === $applied->term;
        };
        yield from $version->prepare($authorityCurrent);
        if ($version->valid) {
            yield from $applied->withdrawMissing($version, $authorityCurrent);
            yield from $this->applyRtClaimRefusals($version, $applied, $authorityCurrent, $stop, $retains);
        }
    }

    /**
     * @param RtClaimRefusalVersion $version Publication whose local work has ended
     * @param ?RtClaimRefusalVersion $retired Previously settled picture displaced by this publication
     * @return Generator<int, void> Effect-free admission followed by bounded release of detached storage
     */
    private function retireLocalRtClaimRefusals(RtClaimRefusalVersion $version, ?RtClaimRefusalVersion $retired): Generator
    {
        yield;
        yield from $version->releaseIndexes();
        yield from $version->picture->releaseResolvedPredecessors();
        if ($this->localRtClaimRefusalVersion === $version) {
            // The next replacement owns this picture once the current retirement has released its indexes.
            $version->finishLocalEffects();
        } else {
            yield from $version->releaseLocalPicture();
        }
        if ($retired !== null) {
            yield from $retired->releaseLocalPicture();
        }
    }

    /**
     * @param PeerTopicPublisher $publisher Addressed topic for this recipient's start
     * @param list<RtClaimRefusal> $refusals Complete replacement
     * @throws ClusterException When the addressed picture cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function replaceRtClaimRefusals(PeerTopicPublisher $publisher, array $refusals): void
    {
        try {
            /** @var RtClaimRefusalsPicture $picture */
            $picture = $publisher->snapshot()->picture;
            if (!RtClaimRefusal::sameList($picture->refusals, $refusals)) {
                $publisher->change(new RtClaimRefusalsChange($refusals));
            }
        } catch (RandomException $fatal) {
            throw $fatal;
        } catch (Throwable $failure) {
            throw new ClusterException("Could not replace RT claim refusals: {$failure->getMessage()}", previous: $failure);
        }
    }

    /**
     * @param PeerNodeSession $held Recipient whose membership snapshot already has its turn
     * @throws ClusterException When the addressed snapshot cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws PeerTransportException When the local membership picture belongs to another topic
     */
    private function startRtClaimRefusalsTopic(PeerNodeSession $held): void
    {
        if (!$this->isCurrentPeerSession($held) || !$this->membershipTopic->publisher->serves($held)) {
            return;
        }
        $topic = $this->rtClaimRefusalsTopics[$held->nodeId] ?? null;
        if ($this->localRtClaimLeadership()?->leads !== true) {
            return;
        }
        if ($topic === null) {
            $server = WeakReference::create($this);
            $topic = [
                self::REFUSAL_START => $held->remoteStart,
                self::REFUSAL_PUBLISHER => new PeerTopicPublisher(
                    PeerTopicName::RtClaimRefusals,
                    new RtClaimRefusalsPicture([]),
                    static fn (PeerNodeSession $held, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame, string $json): bool =>
                        $server->get()?->sendRtTopicFrame($held, $frame, $json) === PeerSendAdmission::Accepted,
                ),
            ];
            $this->rtClaimRefusalsTopics[$held->nodeId] = $topic;
        }
        try {
            $topic[self::REFUSAL_PUBLISHER]->subscribe($held);
        } catch (RandomException $fatal) {
            throw $fatal;
        } catch (Throwable $failure) {
            throw new ClusterException("Could not start RT claim refusals for {$held->nodeId}: {$failure->getMessage()}", previous: $failure);
        }
    }

    /** @param PeerNodeSession $held Exact generation that lost its topic copies */
    private function retireRtClaimRefusalsTopic(PeerNodeSession $held): void
    {
        ($this->rtClaimRefusalsTopics[$held->nodeId][self::REFUSAL_PUBLISHER] ?? null)?->unsubscribe($held);
        ($this->rtClaimRefusalsCopies[$held] ?? null)?->markStale($held);
        unset($this->rtClaimRefusalsCopies[$held]);
        $this->forgetRtClaimRefusalVersion($held);
    }

    /**
     * @param PeerNodeSession $held Session from the authenticated publisher to this recipient
     * @param PeerTopicSnapshotDTO $frame Complete addressed picture
     * @throws PeerTransportException When the snapshot belongs to another copy
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When the executor cannot arm the stop deadline
     */
    private function acceptRtClaimRefusalsSnapshot(PeerNodeSession $held, PeerTopicSnapshotDTO $frame): void
    {
        if (!$this->isCurrentPeerSession($held) || isset($this->rtClaimRefusalsCopies[$held])) {
            return;
        }
        $copy = new PeerTopicCopy(PeerTopicName::RtClaimRefusals, $held->nodeId);
        $copy->applySnapshot($held, $frame);
        $this->rtClaimRefusalsCopies[$held] = $copy;
        /** @var RtClaimRefusalsPicture $picture */
        $picture = $frame->picture;
        $this->acceptRtClaimRefusals($held, $picture);
    }

    /**
     * @param PeerNodeSession $held Session from the authenticated publisher to this recipient
     * @param PeerTopicChangeDTO $frame Replacement for the previous list
     * @throws PeerTransportException When the change belongs to another copy
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When the executor cannot arm the stop deadline
     */
    private function acceptRtClaimRefusalsChange(PeerNodeSession $held, PeerTopicChangeDTO $frame): void
    {
        $copy = $this->rtClaimRefusalsCopies[$held] ?? null;
        if (!$this->isCurrentPeerSession($held) || !$copy?->fresh) {
            return;
        }
        $change = $copy->applyChange($held, $frame);
        if ($change instanceof RtClaimRefusalsChange) {
            $this->acceptRtClaimRefusals($held, $change->picture);
        } elseif (!$copy->fresh) {
            $this->forgetRtClaimRefusalVersion($held);
        }
    }

    /**
     * @param PeerNodeSession $held Current addressed session that supplied this version
     * @param RtClaimRefusalsPicture $picture Complete list carried by the accepted version
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When the executor cannot arm the stop deadline
     */
    private function acceptRtClaimRefusals(PeerNodeSession $held, RtClaimRefusalsPicture $picture): void
    {
        $membership = $this->membershipTopic->copyFor($held)?->picture;
        $authority = $membership instanceof MembershipPicture ? $membership->leadership : null;
        $term = $authority !== null && $this->canAwaitRtClaimRefusalOrders($held, $authority->term, allowLeaving: true)
            ? $authority->term : null;
        $version = new RtClaimRefusalVersion($picture, $term);
        $previous = $this->rtClaimRefusalVersions[$held] ?? null;
        $this->rtClaimRefusalVersions[$held] = $version;

        $pending = $this->pendingRtClaimRefusals[$held] ?? null;
        if ($pending !== null && $pending->term !== $term) {
            $this->discardRtClaimRefusalOrders($held);
            $pending = null;
        }
        if (!$held->announcedLeave && $term !== null) {
            if ($pending === null) {
                $pending = new RtClaimRefusalWork($term, $held->announcedLeaves, $version);
                $this->pendingRtClaimRefusals[$held] = $pending;
            } else {
                $pending->replace($version);
            }
        }

        $end = $pending?->lastOrder;
        $authorized = $term !== null && $this->placement?->acceptsLeaderCommand($held->nodeId, $term) === true;
        $session = WeakReference::create($held);
        $server = WeakReference::create($this);
        $nodeId = $held->nodeId;
        $start = $held->remoteStart;
        $this->dispatchRtClaimRefusalWork(static function () use (
            $server, $session, $nodeId, $start, $version, $previous, $pending, $end, $authorized,
        ): Generator {
            $owner = $server->get();
            if ($owner === null || $owner->peerOwnersRetired) {
                return;
            }
            yield from $owner->prepareRtClaimRefusalVersion($session, $nodeId, $start, $version, $previous, $pending, $end, $authorized);
        });
    }

    /**
     * @param WeakReference<PeerNodeSession> $session Publisher of the accepted version
     * @param string $nodeId Publisher's identity for decision history
     * @param string $start Publisher's process start for decision history
     * @param RtClaimRefusalVersion $version Version admitted at this position in the source FIFO
     * @param ?RtClaimRefusalVersion $previous Prior receipt to retire after its admitted work
     * @param ?RtClaimRefusalWork $pending Leave generation eligible to use this version
     * @param ?int $end Last order at receipt, absent without a leave generation
     * @param bool $authorized Whether execution was already permitted at receipt
     * @return Generator<int, void> Bounded preparation, withdrawal, release and application
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When the executor cannot arm the stop deadline
     */
    private function prepareRtClaimRefusalVersion(
        WeakReference $session, string $nodeId, string $start, RtClaimRefusalVersion $version,
        ?RtClaimRefusalVersion $previous, ?RtClaimRefusalWork $pending, ?int $end, bool $authorized,
    ): Generator {
        $term = $version->term;
        $held = $session->get();
        $publisherCurrent = $held !== null && $this->isCurrentPeerSession($held);
        unset($held);
        if ($publisherCurrent || ($term !== null && $this->hasAppliedRtClaimScope($nodeId, $start, $term))) {
            yield from $version->prepare();
        }
        // A leave closes orders immediately. It does not erase the accepted withdrawal from the decision history.
        if ($version->valid && $term !== null && $this->hasAppliedRtClaimScope($nodeId, $start, $term)) {
            $applied = $this->appliedRtClaimRefusals;
            yield from $applied->withdrawMissing($version, fn (): bool => $this->appliedRtClaimRefusals === $applied);
        }
        if ($previous !== null) {
            yield from $previous->release();
        }
        $held = $session->get();
        if ($pending !== null && $end !== null && $held !== null && ($this->pendingRtClaimRefusals[$held] ?? null) === $pending) {
            yield from $this->reviewRtClaimRefusalOrders($held, $pending, $version, $end);
            if ($authorized) {
                yield from $this->walkRtClaimRefusalWork($held, $pending, $version, $end);
            }
        }
        if (!$version->valid && ($held === null || ($this->rtClaimRefusalVersions[$held] ?? null) !== $version)) {
            yield from $version->release();
        }
    }

    /**
     * @param PeerNodeSession $held Session restored by a winning writer after a leave announcement
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When the executor cannot arm the stop deadline
     */
    private function restoreRtClaimRefusalOrders(PeerNodeSession $held): void
    {
        $version = $this->rtClaimRefusalVersions[$held] ?? null;
        $term = $version?->term;
        if ($term === null || !$this->canAwaitRtClaimRefusalOrders($held, $term)) {
            return;
        }
        $pending = new RtClaimRefusalWork($term, $held->announcedLeaves, $version);
        $this->pendingRtClaimRefusals[$held] = $pending;
        $this->applyPendingRtClaimRefusals($held, $pending, $version, $pending->lastOrder);
    }

    /**
     * @param PeerNodeSession $held Exact authenticated source of the order
     * @param PeerStopAgentDTO|PeerAgentRestartDTO $order Operation addressed to this node
     * @param PeerRequestReply $reply Answer owned by the source session
     * @return bool Whether an accepted refusal owns the order's delivery
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When the executor cannot arm the stop deadline
     */
    private function holdRtClaimRefusalOrder(
        PeerNodeSession $held, PeerStopAgentDTO|PeerAgentRestartDTO $order, PeerRequestReply $reply,
    ): bool {
        $pending = $this->pendingRtClaimRefusals[$held] ?? null;
        if ($pending === null || !$this->isCurrentRtClaimRefusalWork($held, $pending, $pending->version)
            || ($order instanceof PeerStopAgentDTO && $order->authorityTerm !== $pending->term)) {
            return false;
        }
        $version = $pending->version;
        if ($version->prepared && !$version->concerns($order->agentType, $order->agentIndex)) {
            return false;
        }

        $route = $order instanceof PeerAgentRestartDTO ? $this->rtClaimRestartReturnRoute($order->originNodeId) : null;
        $index = $pending->hold($order, $reply, $route);
        // Refusal work owns this reply until handoff, including its physical release after a session ends.
        $reply->defer();
        $authorized = $this->placement?->acceptsLeaderCommand($held->nodeId, $pending->term) === true;
        if ($version->prepared && !$authorized) {
            return true;
        }
        $session = WeakReference::create($held);
        $server = WeakReference::create($this);
        $this->dispatchRtClaimRefusalWork(static function () use ($server, $session, $pending, $version, $index, $authorized): Generator {
            $owner = $server->get();
            $held = $session->get();
            if ($owner === null || $owner->peerOwnersRetired || !isset($pending->orders[$index])) {
                return;
            }
            [$order, $reply, $route] = $pending->orders[$index];
            if (!$version->concerns($order->agentType, $order->agentIndex)) {
                if ($held === null || ($owner->pendingRtClaimRefusals[$held] ?? null) !== $pending) {
                    return;
                }
                $pending->remove($index);
                if (!$version->valid) {
                    $owner->refuseRtClaimRefusalOrder($held, $reply, DeliveryRefusalReason::HandlerFailed);
                } elseif (!$owner->isCurrentRtClaimRefusalWork($held, $pending, $pending->version)) {
                    $owner->refuseRtClaimRefusalOrder($held, $reply, DeliveryRefusalReason::NotLeader);
                } else {
                    $owner->runRtClaimRefusalOrder($held, $order, $reply, $route);
                }
                yield;
            } elseif ($authorized && $held !== null) {
                yield from $owner->walkRtClaimRefusalWork($held, $pending, $version, $index);
            }
        });
        return true;
    }

    /**
     * @param string $nodeId Original caller's node
     * @return ?Closure(): bool Exact return route across writer replacement, or null for a local caller
     */
    private function rtClaimRestartReturnRoute(string $nodeId): ?Closure
    {
        if ($nodeId === $this->localIdentity->nodeId) {
            return null;
        }
        $held = $this->sessions[$nodeId] ?? null;
        $session = $held === null ? null : WeakReference::create($held);
        $server = WeakReference::create($this);
        return static function () use ($session, $server): bool {
            $original = $session?->get();
            return $original !== null && $server->get()?->isCurrentPeerSession($original) === true;
        };
    }

    /**
     * @param int $term Recognized local term
     * @param ?string $leader Known leader in that term, if any
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When the executor cannot arm the stop deadline
     */
    private function discardEarlierRtClaimRefusalOrders(int $term, ?string $leader): void
    {
        $applied = $this->appliedRtClaimRefusals;
        if ($applied !== null && ($applied->term < $term || ($applied->term === $term && $leader !== null && $applied->nodeId !== $leader))) {
            $this->retireAppliedRtClaimRefusals();
        }
        if (count($this->rtClaimRefusalVersions) === 0 || $this->sessionIndex === null) {
            return;
        }
        $sessions = $this->walkSessionSlots($this->sessionIndex->candidates());
        $server = WeakReference::create($this);
        $this->dispatchRtClaimRefusalWork(static function () use ($sessions, $server, $term, $leader): Generator {
            foreach ($sessions as $held) {
                $owner = $server->get();
                if ($owner === null || $owner->peerOwnersRetired) {
                    return;
                }
                $version = $held === null ? null : ($owner->rtClaimRefusalVersions[$held] ?? null);
                if ($version?->term !== null && ($version->term < $term
                    || ($version->term === $term && $leader !== null && $held->nodeId !== $leader))) {
                    $owner->forgetRtClaimRefusalVersion($held);
                }
                yield;
            }
        });
    }

    /**
     * @param PeerNodeSession $held Publisher whose accepted copy cannot become active again
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When the executor cannot arm the stop deadline
     */
    private function forgetRtClaimRefusalVersion(PeerNodeSession $held): void
    {
        $this->discardRtClaimRefusalOrders($held);
        $version = $this->rtClaimRefusalVersions[$held] ?? null;
        unset($this->rtClaimRefusalVersions[$held]);
        if ($version !== null && !$this->peerOwnersRetired) {
            $this->dispatchRtClaimRefusalWork($version->release(...));
        }
    }

    /**
     * @param PeerNodeSession $held Owner of the retired leave generation
     * @param DeliveryRefusalReason $reason Why a live request can no longer be admitted
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When the executor cannot arm the stop deadline
     */
    private function discardRtClaimRefusalOrders(
        PeerNodeSession $held, DeliveryRefusalReason $reason = DeliveryRefusalReason::NotLeader,
    ): void {
        $pending = $this->pendingRtClaimRefusals[$held] ?? null;
        unset($this->pendingRtClaimRefusals[$held]);
        if (!$this->peerOwnersRetired && $pending !== null && $pending->orders !== []) {
            if (!$this->isCurrentPeerSession($held)) {
                $this->dispatchRtClaimRefusalWork(null, retirement: $pending->release());
                return;
            }
            $server = WeakReference::create($this);
            $session = WeakReference::create($held);
            $this->dispatchRtClaimRefusalWork(static function () use ($server, $session, $pending, $reason): Generator {
                while (($index = $pending->orderIndex->successor(null)) !== null) {
                    [, $reply] = $pending->orders[$index];
                    $pending->remove($index);
                    $held = $session->get();
                    if ($held !== null) {
                        $server->get()?->refuseRtClaimRefusalOrder($held, $reply, $reason);
                    }
                    yield;
                }
            });
        }
    }

    /**
     * @param PeerNodeSession $held Exact publisher of the pending decision
     * @param RtClaimRefusalWork $pending Orders in the original leave generation
     * @param RtClaimRefusalVersion $version Exact picture at this wake
     * @param int $end Last order at this wake
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When the executor cannot arm the stop deadline
     */
    private function applyPendingRtClaimRefusals(PeerNodeSession $held, RtClaimRefusalWork $pending, RtClaimRefusalVersion $version, int $end): void
    {
        $session = WeakReference::create($held);
        $server = WeakReference::create($this);
        $this->dispatchRtClaimRefusalWork(static function () use ($session, $server, $pending, $version, $end): Generator {
            $held = $session->get();
            if ($held !== null) {
                yield from $server->get()?->walkRtClaimRefusalWork($held, $pending, $version, $end) ?? [];
            }
        });
    }

    /**
     * @param ?Closure(?SignalDispatch): Generator<int, void> $work Finite receipt or withdrawal, absent for retirement alone
     * @param ?SignalDispatch $origin Exact executing claim effect, absent for an independent source
     * @param ?Generator<int, void> $retirement Effect-free cleanup retained independently of the effects
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When the executor cannot arm the stop deadline
     */
    private function dispatchRtClaimRefusalWork(?Closure $work, ?SignalDispatch $origin = null, ?Generator $retirement = null): void
    {
        if ($this->sourceInterestDelivery !== null) {
            $admitted = false;
            ($this->sourceInterestDelivery)(static function (SignalDispatch $dispatch) use ($work, $retirement, &$admitted): Generator {
                $admitted = true;
                $armed = self::armRtClaimRefusalWork($work, $dispatch);
                return $retirement === null ? $armed : $dispatch->withRetirement($armed, $retirement);
            }, false, true, $origin);
            if (!$admitted && $retirement !== null) {
                $this->scheduleRtClaimRefusalCleanup($retirement);
            }
            return;
        }
        try {
            foreach ($work?->__invoke(null) ?? [] as $_) {
            }
        } finally {
            foreach ($retirement ?? [] as $_) {
            }
        }
    }

    /**
     * @param ?Closure(?SignalDispatch): Generator<int, void> $work Original effects, absent for retirement alone
     * @param SignalDispatch $dispatch Lifetime executing the work
     * @return Generator<int, void> Effect-free admission followed by the original work
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When the executor cannot arm the stop deadline
     */
    private static function armRtClaimRefusalWork(?Closure $work, SignalDispatch $dispatch): Generator
    {
        yield;
        yield from $work?->__invoke($dispatch) ?? [];
    }

    /**
     * @param PeerNodeSession $held Publisher of the original dependencies
     * @param RtClaimRefusalWork $pending Exact generation of the original dependencies
     * @param RtClaimRefusalVersion $version Picture pinned when this work entered the FIFO
     * @param int $end Last order this entry can release
     * @return Generator<int, void> One decision or order per dispatcher step
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When the executor cannot arm the stop deadline
     */
    private function walkRtClaimRefusalWork(
        PeerNodeSession $held, RtClaimRefusalWork $pending, RtClaimRefusalVersion $version, int $end,
    ): Generator {
        $current = fn (): bool => $version->valid && $this->isCurrentRtClaimRefusalWork($held, $pending, $version)
            && $this->placement?->acceptsLeaderCommand($held->nodeId, $pending->term) === true;
        if (!$current()) {
            return;
        }
        if ($pending->applied !== $version) {
            $applied = $this->appliedRtClaimScope($held->nodeId, $held->remoteStart, $pending->term);
            try {
                yield from $this->applyRtClaimRefusals($version, $applied, $current);
            } catch (Throwable $raised) {
                if ($this->isCurrentRtClaimRefusalWork($held, $pending, $version)) {
                    $this->discardRtClaimRefusalOrders($held, DeliveryRefusalReason::HandlerFailed);
                }
                throw $raised;
            }
            if ($current()) {
                $pending->applied = $version;
            }
        }
        foreach ($pending->orderIndex->candidates($end) as $index) {
            if (!$current()) {
                break;
            }
            [$order, $reply, $route] = $pending->orders[$index];
            $pending->remove($index);
            $this->runRtClaimRefusalOrder($held, $order, $reply, $route);
            yield;
        }
    }

    /**
     * @param PeerNodeSession $held Publisher of the replacement
     * @param RtClaimRefusalWork $pending Original leave generation
     * @param RtClaimRefusalVersion $version Replacement pinned at receipt
     * @param int $end Last original order this version can withdraw
     * @return Generator<int, void> One order rechecked per dispatcher step
     */
    private function reviewRtClaimRefusalOrders(
        PeerNodeSession $held, RtClaimRefusalWork $pending, RtClaimRefusalVersion $version, int $end,
    ): Generator {
        foreach ($pending->orderIndex->candidates($end) as $index) {
            if (($this->pendingRtClaimRefusals[$held] ?? null) !== $pending) {
                return;
            }
            [$order, $reply] = $pending->orders[$index];
            if (!$version->concerns($order->agentType, $order->agentIndex)) {
                $pending->remove($index);
                $reason = $version->valid ? DeliveryRefusalReason::NotLeader : DeliveryRefusalReason::HandlerFailed;
                $this->refuseRtClaimRefusalOrder($held, $reply, $reason);
            }
            yield;
        }
    }

    /**
     * @param PeerNodeSession $held Authenticated source of the command
     * @param PeerStopAgentDTO|PeerAgentRestartDTO $order Operation addressed to this node
     * @param PeerRequestReply $reply Exact answer withdrawn by the source session
     * @param ?Closure(): bool $route Original restart return route, or null for a local caller
     */
    private function runRtClaimRefusalOrder(
        PeerNodeSession $held, PeerStopAgentDTO|PeerAgentRestartDTO $order, PeerRequestReply $reply, ?Closure $route,
    ): void {
        if (!$this->isCurrentPeerSession($held)) {
            return;
        }
        $reply->handle(function (PeerRequestReply $reply) use ($held, $order, $route): void {
            if ($this->sessionForAdmission($held->nodeId) !== $held) {
                return;
            }
            if ($reply->deadlineAtMs !== null && $this->requestTimeMs() >= $reply->deadlineAtMs) {
                $reply->expired();
                return;
            }
            if ($this->preparingShutdown || $this->placement === null) {
                $reply->refuse(DeliveryRefusalReason::NotLeader);
            } elseif ($order instanceof PeerStopAgentDTO) {
                $this->placement->onStopAgent($held->nodeId, $order, $reply);
            } else {
                $this->runPeerAgentRestart($held->nodeId, $order, $reply, $route);
            }
        }, resume: true);
    }

    /**
     * @param PeerNodeSession $held Original session of the withdrawn request
     * @param PeerRequestReply $reply Exact answer owned by the source session
     * @param DeliveryRefusalReason $reason Why a live request can no longer be admitted
     */
    private function refuseRtClaimRefusalOrder(PeerNodeSession $held, PeerRequestReply $reply, DeliveryRefusalReason $reason): void
    {
        if ($this->isCurrentPeerSession($held) && $reply->isPendingDeferred()) {
            $reply->refuse($reason);
        }
    }

    /**
     * @param PeerNodeSession $held Exact publisher of the pending decision
     * @param RtClaimRefusalWork $pending Orders tied to one term and leave generation
     * @param RtClaimRefusalVersion $version Picture pinned at receipt
     * @return bool Whether this continuation still owns the latest fresh picture
     */
    private function isCurrentRtClaimRefusalWork(PeerNodeSession $held, RtClaimRefusalWork $pending, RtClaimRefusalVersion $version): bool
    {
        return !$this->peerOwnersRetired && ($this->pendingRtClaimRefusals[$held] ?? null) === $pending
            && $held->announcedLeaves === $pending->announcedLeaves && $pending->version === $version
            && ($this->rtClaimRefusalsCopies[$held]->fresh ?? false) && $this->canAwaitRtClaimRefusalOrders($held, $pending->term);
    }

    /**
     * @param PeerNodeSession $held Authenticated publisher of the addressed picture
     * @param int $term Authority recorded at admission
     * @param bool $allowLeaving Whether receipt is for network decision history only
     * @return bool Whether fresh membership and the local term and leader permit this publisher
     */
    private function canAwaitRtClaimRefusalOrders(PeerNodeSession $held, int $term, bool $allowLeaving = false): bool
    {
        if (!$this->hasConsensusParticipation()) {
            return false;
        }
        $copy = $this->membershipTopic->copyFor($held);
        $picture = $copy?->picture;
        if ((!$allowLeaving && $held->announcedLeave) || !$this->isCurrentPeerSession($held) || $held->identity?->role !== NodeRole::Master
            || !$copy?->fresh || !$picture instanceof MembershipPicture || $picture->leadership?->leads !== true
            || $picture->leadership->term !== $term) {
            return false;
        }
        try {
            $leadership = Hilos::$cluster?->leadership();
        } catch (EnvException) {
            return false;
        }
        if (!$leadership instanceof LeadershipTerm) {
            return true;
        }
        $knownTerm = $leadership->term();
        $leader = $leadership->leaderId();
        return $term > $knownTerm || ($term === $knownTerm && ($leader === null || $leader === $held->nodeId));
    }

    /**
     * @param RtClaimRefusalVersion $version Prepared decisions in publication order
     * @param RtClaimRefusalDecisions $applied Continuous decision history for this authority
     * @param Closure(): bool $current Whether the accepted picture and its authority are still current
     * @param ?Closure(RtClaimRefusal, Closure(): void): void $stop Local dependent Stop and its admission mark
     * @param ?Closure(RtClaimRefusal): bool $retains Exact judgment in the current local registry picture
     * @return Generator<int, void> One decision applied or recognized per step
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When the executor cannot arm the stop deadline
     */
    private function applyRtClaimRefusals(
        RtClaimRefusalVersion $version, RtClaimRefusalDecisions $applied, Closure $current, ?Closure $stop = null,
        ?Closure $retains = null,
    ): Generator {
        $sink = Hilos::$cluster?->rtClaimSink();
        if ($sink === null) {
            return;
        }
        $failure = null;
        foreach ($version->decisions as $key => $position) {
            if (!$current()) {
                break;
            }
            try {
                $refusal = $version->refusalAt($position);
                if ($retains !== null) {
                    yield from $this->applyLocalRtClaimRefusal(
                        $version->picture->localAt($position), $key, $applied, $current, $retains, $stop, $sink,
                    );
                } elseif (!$applied->contains($key)) {
                    $sink->applyRtClaimRefusal($refusal);
                    if ($this->appliedRtClaimRefusals === $applied) {
                        $applied->remember($key);
                    }
                }
            } catch (InvalidFormatException | EventLoopException $raised) {
                $failure ??= $raised;
            }
            yield;
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param RtClaimRefusalLocalDecision $decision Exact judgment owned by this FIFO position
     * @param string $key Prepared decision key in the applied history
     * @param RtClaimRefusalDecisions $applied Continuous history for this authority
     * @param Closure(): bool $current Whether this authority can still apply the refusal
     * @param Closure(RtClaimRefusal): bool $retains Exact judgment in the current registry picture
     * @param Closure(RtClaimRefusal, Closure(): void): void $stop Dependent Stop and its admission mark
     * @param RtClaimSink $sink Owner of the start prohibition
     * @return Generator<int, void> Finite comparison before the eligible sink and Stop
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When the executor cannot arm the stop deadline
     */
    private function applyLocalRtClaimRefusal(
        RtClaimRefusalLocalDecision $decision, string $key, RtClaimRefusalDecisions $applied,
        Closure $current, Closure $retains, Closure $stop, RtClaimSink $sink,
    ): Generator {
        $refusal = $decision->refusal;
        $eligible = static fn (): bool => $current() && $retains($refusal);
        if (!$eligible()) {
            return;
        }
        $generation = yield from $decision->resolveGeneration($eligible);
        if ($generation === null || !$eligible()) {
            return;
        }
        // The FIFO grants this attempt. Earlier canceled or failed positions own no remaining effects.
        if (!$applied->contains($key, $generation)) {
            $sink->applyRtClaimRefusal($refusal);
            if ($this->appliedRtClaimRefusals === $applied) {
                $applied->remember($key, $generation);
            }
        }
        if ($eligible() && !$applied->hasLocalStop($key)) {
            $stop($refusal, static fn () => $applied->admitLocalStop($key));
        }
    }

    /**
     * @param string $nodeId Publisher of the decision
     * @param string $start Publisher's process start
     * @param int $term Term of the decision
     * @return RtClaimRefusalDecisions Continuous history for this authority
     */
    private function appliedRtClaimScope(string $nodeId, string $start, int $term): RtClaimRefusalDecisions
    {
        if (!$this->hasAppliedRtClaimScope($nodeId, $start, $term)) {
            $this->retireAppliedRtClaimRefusals();
            $this->appliedRtClaimRefusals = new RtClaimRefusalDecisions($nodeId, $start, $term);
        }
        return $this->appliedRtClaimRefusals;
    }

    /**
     * @param string $nodeId Publisher of an applied decision
     * @param string $start Publisher's process start
     * @param int $term Term of the decision
     * @return bool Whether the applied decisions belong to that authority
     */
    private function hasAppliedRtClaimScope(string $nodeId, string $start, int $term): bool
    {
        $applied = $this->appliedRtClaimRefusals;
        return $applied?->nodeId === $nodeId && $applied->start === $start && $applied->term === $term;
    }

    /** Detaches the old scope before paying for the release of its keys in the dispatcher. */
    private function retireAppliedRtClaimRefusals(): void
    {
        $applied = $this->appliedRtClaimRefusals;
        $this->appliedRtClaimRefusals = null;
        if ($applied !== null && !$this->peerOwnersRetired) {
            $this->scheduleRtClaimRefusalCleanup($applied->release());
        }
    }

    /** @param Generator<int, void> $cleanup Detached bookkeeping with no application effects */
    private function scheduleRtClaimRefusalCleanup(Generator $cleanup): void
    {
        if ($this->rtClaimRefusalCleanup === null) {
            foreach ($cleanup as $_) {
            }
            return;
        }
        $this->rtClaimRefusalCleanup->schedule((static function () use ($cleanup): Generator {
            yield;
            yield from $cleanup;
        })());
    }

    /**
     * @param PeerLink $link Link that carried the request
     * @param PeerRtSnapshotRequestDTO $frame Addressed request in the same session's source FIFO
     */
    public function onRtSnapshotRequestReceived(PeerLink $link, PeerRtSnapshotRequestDTO $frame): void
    {
        $held = $link->nodeSession();
        if ($held === null || $frame->nodeId !== $held->nodeId || $link->remoteIdentity()?->nodeId !== $held->nodeId
            || !$this->isCurrentPeerSession($held)) {
            return;
        }
        $guard = $this->sourceInterestSessionGuard($held);
        $this->queueSourceInterestWork(static function (SignalDispatch $dispatch) use ($guard, $held, $frame): Generator {
            yield;
            if ($guard()) {
                Hilos::$cluster?->rtSyncSink()?->answerRtSnapshotRequest($held, $frame->collectionKey, $frame->repairId, $dispatch);
            }
        }, defer: true);
    }

    /**
     * Routes a received request for a collection to the local sink so this node answers it.
     *
     * The accepting session is the asker. Its query takes a place behind the interest
     * picture in the source FIFO and keeps that session through preparation and delivery.
     *
     * @param PeerLink $link Link the request arrived on
     * @param PeerRtSnapshotQueryDTO $frame Received RT-snapshot-query frame
     */
    public function onRtSnapshotQueryReceived(PeerLink $link, PeerRtSnapshotQueryDTO $frame): void
    {
        $held = $link->nodeSession();
        if ($held === null || $frame->nodeId !== $held->nodeId || !$this->isCurrentPeerSession($held)) {
            return;
        }
        $guard = $this->sourceInterestSessionGuard($held);
        $this->queueSourceInterestWork(static function () use ($guard, $held, $frame): Generator {
            yield;
            if (!$guard()) {
                return;
            }
            $sink = Hilos::$cluster?->rtSyncSink();
            if ($sink === null) {
                Logger::warning("Dropping peer RT snapshot query from node '{$held->nodeId}': no local RT sync sink registered");
                return;
            }
            try {
                $delivery = $sink->answerRtSnapshotQuery($held, $frame->collectionKeys);
                unset($sink);
                yield from $delivery;
            } catch (Throwable $failure) {
                Logger::warning("Failed to answer peer RT snapshot query from node '{$held->nodeId}': {$failure->getMessage()}");
            }
        }, defer: true);
    }

    /**
     * Tops this node's copy of a collection up with the rows a holder offered.
     *
     * The holder's session orders and owns the offer. The origin names whose rows it holds.
     * The sink queues the apply behind the work already accepted from the RT stream.
     *
     * @param PeerNodeSession $held Authenticated source generation
     * @param PeerRtReplicaOfferDTO $frame Received RT-replica-offer frame
     */
    private function onRtReplicaOfferReceived(PeerNodeSession $held, PeerRtReplicaOfferDTO $frame): void
    {
        if (!$this->isCurrentPeerSession($held)) {
            return;
        }
        $sink = Hilos::$cluster?->rtSyncSink();
        if ($sink === null) {
            Logger::warning(
                "Dropping peer RT replica offer from node '{$frame->originNodeId}': no local RT sync sink registered",
            );
            return;
        }

        try {
            $sink->applyRemoteRtReplicaOffer($held, $frame->originNodeId, $frame->collectionKey, $frame->rows);
        } catch (Throwable $e) {
            Logger::warning(
                "Failed to apply peer RT replica offer from node '{$frame->originNodeId}': {$e->getMessage()}",
            );
        }
    }

    /**
     * Delivers one signal to a browser attached to another node.
     *
     * A confirmed frame can wait in the peer session; an unconfirmed frame uses only the active
     * connection. Neither delivery class returns a browser delivery outcome to the sending agent.
     *
     * @param string $nodeId Id of the node holding the connection
     * @param string $acceptKey Accept key of the connection to deliver to
     * @param SignalDTO $signal Signal to deliver on that node
     * @param ?string $pageRecoveryDeliveryId Original socket token for terminal page recovery
     * @return bool True when the peer transport accepted the frame
     * @throws PeerTransportException When the recovery metadata is invalid for the signal
     * @throws RandomException When peer frame admission or writer cleanup cannot obtain entropy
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
     * @internal Use the existing browser return on the exact session that can still answer the original action.
     * @param PeerNodeSession $origin Original browser node's session selected for this delivery turn
     * @param string $acceptKey Original socket address
     * @param SignalDTO $signal Correlated refusal proved by this master
     * @param Closure(): void $finish Releases the shutdown obligation after the first offer or failed admission
     * @throws PeerTransportException When the addressed reply cannot be formed
     * @throws RandomException When peer frame admission or writer cleanup cannot obtain entropy
     */
    public function sendActionRefusal(PeerNodeSession $origin, string $acceptKey, SignalDTO $signal, Closure $finish): void
    {
        if ($this->pageDeliverySession($origin->nodeId) !== $origin) {
            $finish();
            return;
        }
        $reply = new PeerFrameReply(PeerClientSignalDTO::MESSAGE_TYPE, $finish, $finish);
        $frame = new PeerClientSignalDTO($this->localIdentity->nodeId, $origin->nodeId, $acceptKey, $signal, localReply: $reply);
        if ($this->sendPackedToSession($origin, $frame, $frame->toJson()) !== PeerSendAdmission::Accepted) {
            $finish();
            SignalDelivery::of($signal)->logDrop("Peer action refusal could not enter the session for node '{$origin->nodeId}'");
        }
    }

    /**
     * @internal Page outcomes use the exact writer boundary of the captured session.
     * @param string $nodeId Holding node of the original connection
     * @param string $acceptKey Original socket address
     * @param SignalDTO $signal One application outcome phase
     * @param ?string $deliveryId Original socket recovery token
     * @param PeerFrameReply $reply First-writer or unwritten outcome
     * @param Closure(): bool $current Application authority checked when the position is taken
     * @param ?PeerPageAdmission $pageAdmission Original socket session, including for a completion without an admission id on the wire
     * @param ?string $pageMirrorGeneration Actual execution that completed the ordinary FULL
     * @return PeerSendAdmission Exact disposition, including a retained overflow
     * @throws PeerTransportException When the recovery metadata is invalid for the signal
     * @throws RandomException When peer frame admission or writer cleanup cannot obtain entropy
     */
    public function sendPageOutcomeToClientNode(
        string $nodeId, string $acceptKey, SignalDTO $signal, ?string $deliveryId, PeerFrameReply $reply, Closure $current,
        ?PeerPageAdmission $pageAdmission = null,
        ?string $pageMirrorGeneration = null,
    ): PeerSendAdmission {
        if (($pageMirrorGeneration !== null && $pageAdmission === null)
            || ($pageAdmission !== null && $this->pageDeliverySession($nodeId) !== $pageAdmission->session)) {
            return PeerSendAdmission::Refused;
        }
        $admissionId = $signal->signalName->getName() === SignalConstants::DELIVERY_COMPLETE ? null : $pageAdmission?->id;
        $frame = new PeerClientSignalDTO(
            $this->localIdentity->nodeId, $nodeId, $acceptKey, $signal, $deliveryId, $reply, $admissionId, $pageMirrorGeneration,
        );
        return $this->sendExactPageFrame($nodeId, $frame, $reply, $current);
    }

    /**
     * @param string $nodeId Remote destination
     * @param PeerClientSignalDTO|PeerSignalDTO $frame Local application phase addressed to that node
     * @param PeerFrameReply $reply Owner of the outcome if the send is skipped before numbering
     * @param Closure(): bool $current Original application admission check
     * @param ?Closure(PeerSession, int): void $positionAssigned Receives the actual numbered position
     * @return PeerSendAdmission Transport disposition of the exact frame
     * @throws RandomException When peer frame admission or writer cleanup cannot obtain entropy
     */
    private function sendExactPageFrame(
        string $nodeId, PeerClientSignalDTO|PeerSignalDTO $frame, PeerFrameReply $reply, Closure $current,
        ?Closure $positionAssigned = null,
    ): PeerSendAdmission {
        $session = $this->deliveryNodeId === $nodeId ? $this->deliverySession : ($this->sessions[$nodeId] ?? null);
        if ($frame instanceof PeerClientSignalDTO) {
            $reply->afterUnwritten(function () use ($nodeId, $session): void {
                $current = $this->sessions[$nodeId] ?? null;
                if ($current !== null && $current !== $session) {
                    Hilos::$cluster?->clientSignalSink()?->recoverPeerPageReturns($nodeId);
                }
            });
        }
        $withdrawn = false;
        $admission = $this->sendNodeFrame($nodeId, $frame, function () use ($nodeId, $session, $current, $reply, &$withdrawn): bool {
            if (($this->sessions[$nodeId] ?? null) === $session && $current()) {
                return true;
            }
            $withdrawn = true;
            $reply->reportUnwritten($nodeId, null);
            return false;
        }, $positionAssigned);
        return $withdrawn ? PeerSendAdmission::Refused : $admission;
    }

    /**
     * @param PeerClientSignalDTO $frame Direct question addressed to this socket master
     * @return bool Whether both nested envelopes carry the agreed question and no other correlation
     * @throws InvalidArgumentException When the service signal cannot be named
     */
    private function isDirectRelayProbe(PeerClientSignalDTO $frame): bool
    {
        $signal = $frame->signal;
        $request = $signal->data instanceof WebSocketSignalData ? $signal->data->data : null;
        $identity = PageHandoffIdentity::fromMeta($signal->meta);
        $order = PageHandoffIdentity::relayOrder($signal->meta);
        $challenge = $signal->meta[PageHandoffIdentity::META_CHALLENGE] ?? null;
        $from = $signal->meta[PageHandoffIdentity::META_RELAY_FROM] ?? null;
        $start = $signal->meta[PageHandoffIdentity::META_RELAY_START] ?? null;
        $type = $signal->signalSource->getType();
        return $request instanceof WebSocketPageSubscribeSignalDTO && $request->page !== null && $request->deliveryId !== null
            && $frame->acceptKey !== '' && $request->acceptKey === $frame->acceptKey && $type !== null && $type !== ''
            && $identity !== null && $identity->collectionKey !== '' && $order !== null && PageHandoffIdentity::isChallenge($challenge)
            && is_string($from) && $from !== '' && is_string($start) && $start !== ''
            && $frame->pageRecoveryDeliveryId === null && $frame->pageAdmissionId === null && $frame->pageMirrorGeneration === null
            && $signal->toArray() === $identity->relayProbe(
                $request, $type, $signal->signalSource->getIndex(), $from, $start, $order, $challenge,
            )->toArray();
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
     * @throws RandomException When the addressed delivery cannot obtain entropy
     */
    public function onClientSignalReceived(PeerLink $link, PeerClientSignalDTO $frame): void
    {
        if ($frame->targetNodeId !== $this->localIdentity->nodeId) {
            SignalDelivery::of($frame->signal)->logDrop("Dropping peer client signal addressed to node '{$frame->targetNodeId}'"
                . " received on node '{$this->localIdentity->nodeId}'");
            return;
        }

        $sink = Hilos::$cluster?->clientSignalSink();
        if ($sink === null) {
            SignalDelivery::of($frame->signal)->logDrop(
                "Dropping peer client signal for '{$frame->acceptKey}': no local client signal sink registered",
            );
            return;
        }

        try {
            $signal = $frame->signal;
            $proof = $signal->meta[PageHandoffIdentity::META_PROOF] ?? null;
            $sender = null;
            if (PageHandoffIdentity::isRelayProof($signal) || $proof === PageHandoffIdentity::PROBE) {
                $sender = $link->nodeSession();
                if ($link->remoteIdentity()?->nodeId !== $frame->originNodeId
                    || ($sender !== null && ($sender->nodeId !== $frame->originNodeId || $sender->announcedLeave
                        || $sender->remoteStart === '' || !$this->isCurrentPeerSession($sender, $link)))) {
                    return;
                }
                if ($proof !== PageHandoffIdentity::PROBE && ($sender === null || $proof !== PageHandoffIdentity::RELAY_PROBE
                    || (ClusterAcceptKey::nodeOf($frame->acceptKey) ?? $this->localIdentity->nodeId) !== $this->localIdentity->nodeId
                    || !$this->isDirectRelayProbe($frame))) {
                    return;
                }
                $signal = new SignalDTO(
                    $signal->signalSource, $signal->signalType, $signal->signalName, $signal->data,
                    [...$signal->meta, PageHandoffIdentity::META_REPLY_NODE => $frame->originNodeId],
                );
            }
            if ($this->uploadMemory !== null && $signal->data instanceof WebSocketSignalData
                && $signal->data->data instanceof UploadStateSignalData) {
                $session = $link->nodeSession();
                $write = fn (SignalDTO $state) => $sink->deliverSignalToClient($frame->acceptKey, $state);
                if ($session === null || !$this->isCurrentPeerSession($session, $link) || $session->nodeId !== $frame->originNodeId
                    || $signal->data->targetAcceptKey !== $frame->acceptKey || !$this->uploadMemory->acceptsUploadState($signal, $session, $write)) {
                    return;
                }
            }
            $result = $signal->data instanceof WebSocketSignalData ? $signal->data->data : null;
            if (($result instanceof PageActionSuccessSignalData || $result instanceof PageActionErrorSignalData)
                && in_array($result->action, [HilosSignalConstants::HILOS_UPLOAD_INIT, HilosSignalConstants::HILOS_UPLOAD_CANCEL], true)) {
                $session = $link->nodeSession();
                if ($session === null || !$this->isCurrentPeerSession($session, $link) || $session->nodeId !== $frame->originNodeId
                    || $signal->data->targetAcceptKey !== $frame->acceptKey || $this->uploadMemory?->observeInitReply($signal, $session,
                        fn (SignalDTO $state) => $sink->deliverSignalToClient($frame->acceptKey, $state)) === false) {
                    return;
                }
            }
            $completion = $signal->signalName->getName() === SignalConstants::DELIVERY_COMPLETE;
            if (PeerClientSignalDTO::admitsPageCorrelation($signal, $frame->acceptKey) || $completion) {
                $sender = $link->nodeSession();
                if (($frame->pageAdmissionId !== null || $frame->pageMirrorGeneration !== null)
                    && ($sender === null || !$this->isCurrentPeerSession($sender, $link))) {
                    return;
                }
                if ($completion && $sender !== null
                    && ($sender->nodeId !== $frame->originNodeId || !$this->isCurrentPeerSession($sender, $link))) {
                    return;
                }
            } elseif (ActionRequestSource::isUndeliveredRefusal($signal, $frame->acceptKey)) {
                $session = $link->nodeSession();
                if ($session !== null && $session->nodeId === $frame->originNodeId && $this->isCurrentPeerSession($session, $link)) {
                    $sender = $session;
                }
            }
            $sink->deliverSignalToClient(
                $frame->acceptKey, $signal, $frame->pageRecoveryDeliveryId, $frame->pageAdmissionId, $sender, $frame->pageMirrorGeneration,
            );
        } catch (RandomException $fatal) {
            throw $fatal;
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
     * @throws RandomException When peer frame admission or writer cleanup cannot obtain entropy
     */
    public function sendHttpReplyToNode(string $nodeId, SignalDTO $signal): bool
    {
        return $this->sendToNode($nodeId, new PeerHttpReplyDTO($this->localIdentity->nodeId, $nodeId, $signal));
    }

    /**
     * @param string $nodeId Node holding the console connection
     * @param SignalDTO $signal COMMAND_REPLY signal to write there
     * @return bool True when the peer transport accepted the reply
     * @throws RandomException When peer frame admission or writer cleanup cannot obtain entropy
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
        $sink = $this->resolvePeerReplyClientSignalSink($frame);
        if ($sink === null) {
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
     * @param PeerLink|PeerNodeSession $source Authenticated frame source
     * @param PeerCommandReplyDTO $frame Received command reply frame
     */
    public function onCommandReplyReceived(PeerLink|PeerNodeSession $source, PeerCommandReplyDTO $frame): void
    {
        $sink = $this->resolvePeerReplyClientSignalSink($frame);
        if ($sink === null) {
            return;
        }

        try {
            $sink->deliverCommandReply($frame->signal);
        } catch (Throwable $e) {
            Logger::warning("Failed to deliver peer command reply from node '{$frame->originNodeId}': {$e->getMessage()}");
        }
    }

    /**
     * Logs invalid destinations and returns the registered sink for an addressed reply.
     *
     * @param PeerHttpReplyDTO|PeerCommandReplyDTO $frame Received reply frame
     * @return ?ClientSignalSink Local sink, or null when the reply is dropped
     */
    private function resolvePeerReplyClientSignalSink(
        PeerHttpReplyDTO|PeerCommandReplyDTO $frame,
    ): ?ClientSignalSink {
        $replyType = $frame instanceof PeerHttpReplyDTO ? 'HTTP' : 'command';
        if ($frame->targetNodeId !== $this->localIdentity->nodeId) {
            Logger::warning(
                "Dropping peer {$replyType} reply addressed to node '{$frame->targetNodeId}'"
                . " received on node '{$this->localIdentity->nodeId}'",
            );
            return null;
        }

        $sink = Hilos::$cluster?->clientSignalSink();
        if ($sink === null) {
            Logger::warning(
                "Dropping peer {$replyType} reply from node '{$frame->originNodeId}':"
                . " no local client signal sink registered",
            );
            return null;
        }

        return $sink;
    }

    /**
     * Asks every other node to fan one signal out to the browsers it holds.
     *
     * Implements {@see ClientMesh}. The unaddressed twin of {@see sendSignalToClientNode()},
     * and unaddressed by necessity rather than by convenience: only the node a browser hangs
     * on can say whether it is subscribed, so the frame names the signal and leaves the
     * resolving to each receiver. Confirmed fan-outs can wait in peer sessions; unconfirmed
     * fan-outs use only active connections and have no backlog. Neither class returns a browser
     * delivery outcome to the sending agent.
     *
     * @param SignalDTO $signal Signal every node expands against its own subscription registry
     * @throws RandomException When a recipient cannot obtain entropy during admission or writer cleanup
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
     * @throws RandomException When a recipient visit cannot obtain entropy during admission or writer cleanup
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
     * Records close orders for the masters responsible for the sibling sockets.
     *
     * @param list<string> $acceptKeys Sibling keys not held by this master
     */
    public function broadcastConnectionDrop(array $acceptKeys): void
    {
        if ($this->peerOwnersRetired || $acceptKeys === []) {
            return;
        }

        $masters = [];
        foreach ($this->registry()?->snapshot() ?? [] as $node) {
            if ($node->role === NodeRole::Master) {
                $masters[$node->nodeId] = $this->membershipTopic->directStart($node->nodeId);
            }
        }
        foreach ($this->candidateLinks as $link) {
            $candidate = $link->candidateIdentity();
            if ($candidate !== null && !$link->shouldClose()) {
                if ($candidate->role === NodeRole::Master) {
                    $masters[$candidate->nodeId] = $link->remoteStart();
                } else {
                    unset($masters[$candidate->nodeId]);
                }
            }
        }
        foreach ($this->sessions as $held) {
            if (!$this->isCurrentPeerSession($held)) {
                continue;
            }
            if ($held->identity?->role === NodeRole::Master) {
                $masters[$held->nodeId] = $held->remoteStart;
            } elseif ($held->identity !== null) {
                unset($masters[$held->nodeId]);
            }
        }
        unset($masters[$this->localIdentity->nodeId]);

        $this->queueSourceInterestWork(fn (): Generator => $this->issueConnectionCloses($acceptKeys, $masters), defer: true);
    }

    /**
     * @param list<string> $acceptKeys Keys supplied by the session rotation
     * @param array<string, ?string> $masters Remote masters known at issue time
     * @return Generator<int, void> One recipient's close order per portion
     * @throws ClusterException When the topic publication fails
     * @throws PeerTransportException When a close target is invalid
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function issueConnectionCloses(array $acceptKeys, array $masters): Generator
    {
        foreach ($acceptKeys as $acceptKey) {
            $nodeId = ClusterAcceptKey::nodeOf($acceptKey);
            $recipients = $nodeId === null ? $masters : [
                $nodeId => $masters[$nodeId] ?? $this->membershipTopic->directStart($nodeId),
            ];
            foreach ($recipients as $recipient => $start) {
                if ($this->peerOwnersRetired) {
                    return;
                }
                if ((string) $recipient !== $this->localIdentity->nodeId) {
                    $order = $this->connectionsOrders->request(
                        (string) $recipient, $start ?? $this->membershipTopic->directStart((string) $recipient),
                        ConnectionsOrderKind::Close, $acceptKey,
                    );
                    if ($order !== null) {
                        $this->publishConnectionsChange(new ConnectionsChange([], [], putOrders: [$order]));
                    }
                }
                yield;
            }
        }
    }

    /** Revisit outstanding local work when the client port becomes available. */
    public function resumeConnectionsOrders(): void
    {
        foreach ($this->connectionsCopies as $held => $copy) {
            $this->queueConnectionsOrders($held, $copy, retry: true);
        }
        $this->resumeConnectionsOrdersOnLocalFact(false);
    }

    /**
     * Coalesces RT readiness and worker progress into a retry of deferred work. A write can
     * complete before the current pass records that it needs a retry.
     *
     * @param bool $deliveryInProgress Whether a local order may still be visiting its original IPCs
     */
    public function resumeConnectionsOrdersOnLocalFact(bool $deliveryInProgress): void
    {
        if ($this->peerOwnersRetired || $this->connectionsLocalFactQueued
            || (!$deliveryInProgress && count($this->deferredConnectionsOrders) === 0
                && $this->unroutedGroupRequests === [] && $this->localGroupRequests === [])) {
            return;
        }
        $this->connectionsLocalFactQueued = true;
        $this->queueSourceInterestWork(function (): Generator {
            $this->connectionsLocalFactQueued = false;
            yield from $this->resumeSocketGroupRequests();
            foreach ($this->deferredConnectionsOrders as $held => $_) {
                if (isset($this->connectionsCopies[$held])) {
                    $this->queueConnectionsOrders($held, $this->connectionsCopies[$held], retry: true);
                }
                yield;
            }
        }, defer: true);
    }

    /**
     * @param string $acceptKey Connection named by a group operation
     * @return ?string Socket master, absent when a legacy key has no fresh route
     */
    public function resolveGroupOrderNode(string $acceptKey): ?string
    {
        return ClusterAcceptKey::nodeOf($acceptKey)
            ?? (Hilos::$cluster?->clientSignalSink()?->hasLocalConnection($acceptKey) === true
                ? $this->localIdentity->nodeId : Hilos::$cluster?->clientConnections()?->nodeFor($acceptKey));
    }

    /**
     * Admits one group operation for the socket master. Its result has the lifetime of the original request.
     *
     * @param ConnectionsGroupRequest $request Original operation and its result wait
     * @param ?PeerNodeSession $socketMaster Authenticated sender of the original browser subscribe
     * @throws ClusterException When the topic publication fails
     * @throws PeerTransportException When the addressed debt cannot be formed
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function requestSocketGroupOrder(ConnectionsGroupRequest $request, ?PeerNodeSession $socketMaster = null): void
    {
        if ($this->peerOwnersRetired) {
            $request->finish(ConnectionOrderResult::Absent);
            return;
        }
        if ($socketMaster !== null) {
            $node = $socketMaster->nodeId;
            $start = ($this->sessions[$node] ?? null)?->remoteStart ?? $this->membershipTopic->directStart($node);
            if ($start !== null && $start !== $socketMaster->remoteStart) {
                $request->finish(ConnectionOrderResult::Absent);
                return;
            }
            $request->witnessSocketAddress($node, $socketMaster->remoteStart);
            $this->addressSocketGroupRequest($request, $node);
            $this->resumeConnectionsOrdersOnLocalFact(false);
            return;
        }
        $key = $request->acceptKey;
        $node = $this->resolveGroupOrderNode($key);
        if ($node === null || isset($this->unroutedGroupRequests[$key])) {
            ($this->unroutedGroupRequests[$key] ??= new SplQueue())->enqueue($request);
        } else {
            $this->addressSocketGroupRequest($request, $node);
        }
        $this->resumeConnectionsOrdersOnLocalFact(false);
    }

    /**
     * @param ConnectionsGroupRequest $revocation Exact browser join to end at its socket
     * @param ?ConnectionsOrder $order Exact debt when the join was published
     * @throws ClusterException When the topic publication fails
     * @throws PeerTransportException When the addressed debt cannot be formed
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function revokeSocketGroupJoin(ConnectionsGroupRequest $revocation, ?ConnectionsOrder $order): void
    {
        if ($order === null || $this->peerOwnersRetired) {
            $this->requestSocketGroupOrder($revocation);
            return;
        }

        $debt = $this->connectionsOrders->issueGroup($order->to, $order->toStart, $revocation);
        $remove = ($this->connectionsOrders->orders[$order->id] ?? null) === $order;
        if ($remove) {
            $this->connectionsOrders->settle($order->id);
        }
        $this->publishConnectionsChange(new ConnectionsChange(
            [], [], putOrders: [$debt], removeOrders: $remove ? [$order->id] : [],
        ));
        $this->resumeConnectionsOrdersOnLocalFact(false);
    }

    /**
     * @param PeerNodeSession $recipient Original agent master or socket master selected for the handoff
     * @param ConnectionsGroupRequest $request Cancellation for that exact process
     * @throws ClusterException When the topic publication fails
     * @throws PeerTransportException When the addressed debt cannot be formed
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function publishAddressedGroupCancellation(PeerNodeSession $recipient, ConnectionsGroupRequest $request): void
    {
        $start = ($this->sessions[$recipient->nodeId] ?? null)?->remoteStart ?? $this->membershipTopic->directStart($recipient->nodeId);
        if ($this->peerOwnersRetired || ($start !== null && $start !== $recipient->remoteStart)) {
            return;
        }
        $order = $this->connectionsOrders->issueGroup($recipient->nodeId, $recipient->remoteStart, $request);
        $this->publishConnectionsChange(new ConnectionsChange([], [], putOrders: [$order]));
    }

    /**
     * @param string $nodeId Node that received the browser opening
     * @param string $start Authenticated start at the opening's admission
     * @param string $acceptKey Connection that opened the page
     * @param ConnectionsPageRelease $release Exact agent, page and opening id
     * @throws ClusterException When the topic publication fails
     * @throws PeerTransportException When the addressed debt cannot be formed
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function publishAddressedPageRelease(string $nodeId, string $start, string $acceptKey, ConnectionsPageRelease $release): void
    {
        if ($this->peerOwnersRetired) {
            return;
        }
        $order = $this->connectionsOrders->requestPageRelease($nodeId, new ConnectionsPageReleaseRequest($start, $acceptKey, $release));
        if ($order !== null) {
            $this->publishConnectionsChange(new ConnectionsChange([], [], putOrders: [$order]));
        }
    }

    /**
     * @param ConnectionsGroupRequest $request Original operation whose single recipient is now known
     * @param string $node Socket master resolved at issue time
     * @throws ClusterException When the topic publication fails
     * @throws PeerTransportException When the addressed debt cannot be formed
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function addressSocketGroupRequest(ConnectionsGroupRequest $request, string $node): void
    {
        if ($node === $this->localIdentity->nodeId) {
            $order = $this->connectionsOrders->bindLocalGroup($this->localStart, $request);
            ($this->localGroupRequests[$request->acceptKey] ??= new SplQueue())->enqueue([$order, $request]);
            return;
        }
        $order = $this->connectionsOrders->requestGroup($node, $request->witnessedStart ?? $this->membershipTopic->directStart($node), $request);
        if ($order !== null) {
            $this->publishConnectionsChange(new ConnectionsChange([], [], putOrders: [$order]));
        }
    }

    /**
     * @return Generator<int, ?true> One route or local order visit, including budget waits
     * @throws ClusterException When the topic publication fails
     * @throws PeerTransportException When the addressed debt or local identity cannot be formed
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function resumeSocketGroupRequests(): Generator
    {
        foreach ($this->unroutedGroupRequests as $key => $requests) {
            while (!$requests->isEmpty() && !$this->peerOwnersRetired) {
                if (!$requests->bottom()->isCurrent()) {
                    $requests->dequeue();
                    yield;
                    continue;
                }
                $node = $this->resolveGroupOrderNode((string)$key);
                if ($node === null) {
                    break;
                }
                $this->addressSocketGroupRequest($requests->dequeue(), $node);
                yield;
            }
            if ($requests->isEmpty() && ($this->unroutedGroupRequests[$key] ?? null) === $requests) {
                unset($this->unroutedGroupRequests[$key]);
            }
            yield;
        }
        foreach ($this->localGroupRequests as $key => $requests) {
            while (!$requests->isEmpty() && !$this->peerOwnersRetired) {
                $sink = Hilos::$cluster?->clientSignalSink();
                if ($sink === null) {
                    break;
                }
                [$order, $request] = $requests->bottom();
                if (!$request->isCurrent()) {
                    $requests->dequeue();
                    yield;
                    continue;
                }
                $current = fn (): bool => $request->isCurrent() && !$this->peerOwnersRetired && Hilos::$cluster?->clientSignalSink() === $sink;
                $identity = new ConnectionsApplied($this->localIdentity->nodeId, $this->localStart, $order->id);
                $result = yield from $sink->applyConnectionOrder($order, $identity, $current);
                if ($result === ConnectionOrderResult::Deferred && !$request->canceled) {
                    break;
                }
                $requests->dequeue();
                $request->finish($order->kind->requiresGroupResult() ? $result : ConnectionOrderResult::Applied, $identity);
                yield;
            }
            if ($requests->isEmpty() && ($this->localGroupRequests[$key] ?? null) === $requests) {
                unset($this->localGroupRequests[$key]);
            }
            yield;
        }
    }

    /**
     * Records page reassessments for every known remote node, including offline nodes and slaves.
     *
     * @param SignalDTO $signal By-user or by-connection announcement
     * @throws Throwable When a direct broadcast cannot publish its orders
     */
    public function broadcastPageAccessReassess(SignalDTO $signal): void
    {
        $this->continueTopicDelivery($this->pageAccessReassessDelivery($signal));
    }

    /**
     * Captures the known recipients before the first visit, including those without a route.
     *
     * @param SignalDTO $signal By-user or by-connection announcement
     * @param Closure|FreezeWindowReassessment|null $permission Original tab authority for a window publication
     * @return Generator<int, ?int> Effect-free initial yield followed by the costs of captured visits
     * @throws Throwable When one of the resulting publications fails
     */
    public function pageAccessReassessDelivery(SignalDTO $signal, Closure|FreezeWindowReassessment|null $permission = null): Generator
    {
        $data = $signal->data;
        $type = $signal->signalType->getType();
        if ($type === SignalTypeConstants::PAGE_ACCESS_REASSESS_USER && $data instanceof PageAccessReassessUserSignalData) {
            $kind = ConnectionsOrderKind::ReassessUser;
            $targets = [$data->userId];
        } elseif ($type === SignalTypeConstants::PAGE_ACCESS_REASSESS_CONNECTIONS && $data instanceof PageAccessReassessConnectionsSignalData) {
            $kind = ConnectionsOrderKind::ReassessConnection;
            $targets = $data->acceptKeys;
        } else {
            return (static function (): Generator {
                yield;
            })();
        }
        return $this->issuePageReassessments(
            $kind, $targets, $this->registry()?->knownNodeIds() ?? [], $this->candidateLinks, $this->sessions, $permission,
        );
    }

    /**
     * @param ConnectionsOrderKind $kind User or connection scope of the reassessment
     * @param list<string|int> $targets Accept keys or one user id
     * @param iterable<string> $nodes Original known membership
     * @param array<string, PeerLink> $candidates Original authenticated candidate links
     * @param array<string, PeerNodeSession> $sessions Original authenticated peers
     * @param Closure|FreezeWindowReassessment|null $permission Original tab authority for a window publication
     * @return Generator<int, ?int> One recipient discovery or order per portion
     * @throws ClusterException When the topic publication fails
     * @throws PeerTransportException When an order target is invalid
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function issuePageReassessments(
        ConnectionsOrderKind $kind, array $targets, iterable $nodes, array $candidates, array $sessions,
        Closure|FreezeWindowReassessment|null $permission,
    ): Generator {
        $recipients = [];
        yield;
        foreach ($nodes as $nodeId) {
            yield strlen($nodeId);
            $recipients[$nodeId] = true;
        }
        foreach ($candidates as $nodeId => $_) {
            yield strlen((string)$nodeId);
            $recipients[$nodeId] = true;
        }
        foreach ($sessions as $nodeId => $_) {
            yield strlen((string)$nodeId);
            $recipients[$nodeId] = true;
        }
        unset($recipients[$this->localIdentity->nodeId]);

        $seen = [];
        foreach ($targets as $target) {
            if (isset($seen[$target])) {
                yield;
                continue;
            }
            $seen[$target] = true;
            foreach ($recipients as $recipient => $_) {
                if ($this->peerOwnersRetired) {
                    return;
                }
                $start = $this->membershipTopic->directStart((string)$recipient);
                if ($permission !== null) {
                    $this->queueWindowReassessment((string)$recipient, $start, $kind, $target, $permission);
                    yield;
                    continue;
                }
                $order = $this->connectionsOrders->request((string)$recipient, $start, $kind, $target);
                if ($order !== null) {
                    $this->publishConnectionsChange(new ConnectionsChange([], [], putOrders: [$order]));
                }
                yield;
            }
        }
    }

    /**
     * @param string $recipient Original recipient, even when its logical session ends before publication
     * @param ?string $start Last authenticated start, or null until the first direct handshake
     * @param ConnectionsOrderKind $kind Scope of the reassessment
     * @param string|int $target Original tab key or person
     * @param Closure|FreezeWindowReassessment $permission Authority retained until publication
     * @param ?ConnectionsReassessmentPublication $prepared Original fragments retained across a budget wake
     * @throws InvalidArgumentException Never: publication charges are nonnegative
     * @throws PeerTransportException When the original address or target is invalid
     * @throws ClusterException When publication fails
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function queueWindowReassessment(
        string $recipient, ?string $start, ConnectionsOrderKind $kind, string|int $target, Closure|FreezeWindowReassessment $permission,
        ?ConnectionsReassessmentPublication $prepared = null,
    ): void {
        if ($this->peerOwnersRetired || $this->peerCleanup->terminal) {
            return;
        }
        $held = $this->sessionForAdmission($recipient);
        if ($held !== null && !$this->isCurrentPeerSession($held)) {
            $held = null;
        }
        $start = $held?->remoteStart ?? $this->membershipTopic->directStart($recipient) ?? $start;
        $retainedBytes = strlen($recipient) + strlen((string)$start) + strlen((string)$target);
        $addressed = false;
        $reserve = function () use ($recipient, $start, $kind, $target, $retainedBytes, &$prepared, &$addressed): bool {
            $addressed = $start !== null && !$this->connectionsOrders->hasUnboundRequests($recipient);
            if (!$addressed) {
                $budget = $this->freezeTransportBudget();
                return $budget === null || $budget->takeExact($retainedBytes) !== null;
            }
            return $this->reserveWindowReassessment($recipient, $start, $kind, $target, $prepared);
        };
        $resume = function () use ($recipient, $start, $kind, $target, $permission, &$prepared): void {
            $this->queueWindowReassessment($recipient, $start, $kind, $target, $permission, $prepared);
        };
        $publish = function () use ($permission, $resume, $retainedBytes, $recipient, $start, $kind, $target, &$prepared, &$addressed): void {
            if ($this->peerOwnersRetired || $this->peerCleanup->terminal) {
                return;
            }
            $allowed = $permission instanceof FreezeWindowReassessment
                ? $permission->allows($resume, $retainedBytes)
                : $permission();
            if (!$allowed) {
                return;
            }
            if (!$addressed) {
                $this->connectionsOrders->request($recipient, null, $kind, $target, window: true);
                return;
            }
            $order = $this->connectionsOrders->prepare($recipient, $start, $kind, $target);
            $this->connectionsOrders->issue($order);
            $this->publishWindowReassessment($order, $prepared);
        };
        if ($held !== null) {
            $held->writeWindowInTurn($publish, $this->dialLoop, $reserve, $retainedBytes, $resume);
        } elseif ($reserve()) {
            $publish();
        } else {
            $work = $this->dialLoop->createReadyWork(static function () use ($resume, &$work): void {
                $work->close();
                $resume();
            });
            $work->markReady();
        }
    }

    /**
     * @param string $recipient Original recipient
     * @param string $start Authenticated recipient start
     * @param ConnectionsOrderKind $kind Scope of the reassessment
     * @param string|int $target Original tab key or person
     * @param ?ConnectionsReassessmentPublication $prepared Fragments kept even when publication does not fit
     * @return bool Whether the next version is prepared and paid
     * @throws InvalidArgumentException Never: the byte charges are nonnegative
     * @throws PeerTransportException When the original address or target is invalid or cannot be serialized
     */
    private function reserveWindowReassessment(
        string $recipient, string $start, ConnectionsOrderKind $kind, string|int $target, ?ConnectionsReassessmentPublication &$prepared,
    ): bool {
        $budget = $this->freezeTransportBudget();
        $version = $this->connectionsTopic->currentVersion() + 1;
        if ($prepared === null) {
            $bytes = strlen($recipient) + strlen($start) + strlen((string)$target);
            if ($budget !== null && $budget->takeExact($bytes) === null) {
                return false;
            }
            $order = $this->connectionsOrders->prepare($recipient, $start, $kind, $target);
            $prepared = new ConnectionsReassessmentPublication(
                $this->windowReassessmentChange($order, $version), $this->freezeTopic->retirementOwner(),
            );
        } elseif ($prepared->start !== $start) {
            if ($budget !== null && $budget->takeExact(strlen($start)) === null) {
                return false;
            }
            $prepared->replaceStart($start);
        }

        return $budget === null || $budget->takeExact($prepared->bytes($version, $this->connectionsOrders->nextId())) !== null;
    }

    /**
     * @param ConnectionsOrder $order Reassessment whose number has been proposed or issued
     * @param int $version Resulting topic version
     * @return PeerTopicChangeDTO Change with a process-local freeze mark
     * @throws PeerTransportException When the topic version is invalid
     */
    private function windowReassessmentChange(ConnectionsOrder $order, int $version): PeerTopicChangeDTO
    {
        return new PeerTopicChangeDTO(
            PeerTopicName::BrowserConnections, $version, new ConnectionsChange([], [], putOrders: [$order], freezeTransport: true),
        );
    }

    /**
     * @param ConnectionsOrder $order Just-issued debt
     * @param ConnectionsReassessmentPublication $prepared Original data paid for before release
     * @throws PeerTransportException When the topic version is invalid
     * @throws ClusterException When publication fails
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function publishWindowReassessment(ConnectionsOrder $order, ConnectionsReassessmentPublication $prepared): void
    {
        $frame = $this->windowReassessmentChange($order, $this->connectionsTopic->currentVersion() + 1);
        try {
            $this->connectionsTopic->publishPreparedChange(
                $frame, $prepared->payload($frame->version, $order->id, $this->freezeTopic->retirementOwner()),
            );
        } catch (RandomException $fatal) {
            throw $fatal;
        } catch (Throwable $failure) {
            throw new ClusterException("Could not publish a browser connections change: {$failure->getMessage()}", previous: $failure);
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
            SignalDelivery::of($frame->signal)->logDrop("Dropping peer client fanout from node '{$frame->originNodeId}':"
                . " no local client signal sink registered");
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
     * Starts the announced browser picture on the first ready writer of the exact session.
     *
     * @param PeerNodeSession $held Fresh recipient
     * @param PeerLink $link Writer that just opened the route
     * @throws ClusterException When the picture cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function startConnectionsTopic(PeerNodeSession $held, PeerLink $link): void
    {
        if ($this->activeLinkToNode($held->nodeId) !== $link || !$this->isCurrentPeerSession($held, $link)) {
            return;
        }
        unset($this->connectionsTopicStarts[$held]);
        if (Hilos::$cluster?->clientConnections() === null) {
            return;
        }
        if ($this->connectionsOrders->hasUnboundRequests($held->nodeId)) {
            $exact = $this->sourceInterestSessionGuard($held);
            $this->queueSourceInterestWork(fn (): Generator => $this->bindConnectionsRequests($held, $exact), defer: true);
            return;
        }
        $this->subscribeConnectionsTopic($held);
    }

    /**
     * @param PeerNodeSession $held Recipient whose start can bind new orders
     * @param Closure(): bool $exact Whether the session still owns this publication
     * @return Generator<int, void> One previously unbound order per portion
     * @throws ClusterException When the topic publication fails
     * @throws PeerTransportException When an order's address or target is invalid
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function bindConnectionsRequests(PeerNodeSession $held, Closure $exact): Generator
    {
        while ($exact() && ($head = $this->connectionsOrders->unboundHead($held->nodeId)) !== null) {
            if ($head instanceof ConnectionsGroupRequest) {
                if (!$head->isCurrent()) {
                    $this->connectionsOrders->takeUnboundHead($held->nodeId);
                } elseif ($head->witnessedStart !== null
                    && ($head->witnessedStart !== $held->remoteStart || $head->witnessedNodeId !== $held->nodeId)) {
                    $this->connectionsOrders->takeUnboundHead($held->nodeId);
                    $head->finish(ConnectionOrderResult::Absent);
                } else {
                    $order = $head->bind($this->connectionsOrders->nextId(), $held->nodeId, $head->witnessedStart ?? $held->remoteStart);
                    $this->connectionsOrders->bindRequest($held, $order);
                    $this->publishConnectionsChange(new ConnectionsChange([], [], putOrders: [$order]));
                }
                yield;
                continue;
            }
            if ($head instanceof ConnectionsPageReleaseRequest) {
                $order = $head->bind($this->connectionsOrders->nextId(), $held->nodeId);
                $this->connectionsOrders->bindRequest($held, $order);
                $this->publishConnectionsChange(new ConnectionsChange([], [], putOrders: [$order]));
                yield;
                continue;
            }
            [$kind, $target, $window] = $head;
            if ($window) {
                $prepared = null;
                $completed = false;
                $returned = false;
                $reserve = function () use ($held, $exact, $kind, $target, &$prepared): bool {
                    return !$exact() || $this->reserveWindowReassessment($held->nodeId, $held->remoteStart, $kind, $target, $prepared);
                };
                $bind = function () use ($held, $exact, $kind, $target, &$prepared, &$completed, &$returned): void {
                    if (!$exact()) {
                        return;
                    }
                    $order = $this->connectionsOrders->prepare($held->nodeId, $held->remoteStart, $kind, $target);
                    $this->connectionsOrders->bindRequest($held, $order);
                    $this->publishWindowReassessment($order, $prepared);
                    $completed = true;
                    if ($returned) {
                        if ($this->connectionsOrders->hasUnboundRequests($held->nodeId)) {
                            $this->queueSourceInterestWork(fn (): Generator => $this->bindConnectionsRequests($held, $exact), defer: true);
                        } elseif ($exact()) {
                            $this->subscribeConnectionsTopic($held);
                        }
                    }
                };
                $held->writeWindowInTurn($bind, $this->dialLoop, $reserve, strlen((string)$target), static function (): void {
                    // The released head stays with the publisher until the next exact session binds it.
                });
                $returned = true;
                if (!$completed) {
                    return;
                }
            } else {
                $order = $this->connectionsOrders->prepare($held->nodeId, $held->remoteStart, $kind, $target);
                $this->connectionsOrders->bindRequest($held, $order);
                $this->publishConnectionsChange(new ConnectionsChange([], [], putOrders: [$order]));
            }
            yield;
        }
        if ($exact()) {
            $this->subscribeConnectionsTopic($held);
        }
    }

    /**
     * @param ?PeerNodeSession $held Active recipient when preparing its session field, null before visiting the next slot
     * @return bool Whether this operation fits the current budget
     * @throws InvalidArgumentException Never: the mark has a nonnegative byte count
     */
    private function reserveConnectionsTopicVisit(?PeerNodeSession $held = null): bool
    {
        $budget = $this->freezeTransportBudget();
        $bytes = $held === null ? 0 : PeerSessionWire::afterBytes($held->outgoingRtRevision());
        return $budget === null || $budget->takeExact($bytes) !== null;
    }

    /**
     * @param Generator<int, ?true> $delivery Browser topic FIFO, with true marking a budget wait
     * @throws Throwable When the topic fan-out fails
     */
    private function continueConnectionsTopicDelivery(Generator $delivery): void
    {
        if ($this->capturedBroadcasts !== null || $this->sourceInterestDelivery !== null || $this->dialLoop === null) {
            $this->continueTopicDelivery($delivery);
            return;
        }

        $this->runConnectionsDelivery($delivery);
    }

    /**
     * @param Generator<int, ?bool> $delivery Null continues inline, false needs an ordinary step and true waits for another dispatch
     * @throws Throwable When the held work fails
     */
    private function runConnectionsDelivery(Generator $delivery): void
    {
        while ($delivery->valid()) {
            if ($delivery->current() === false && $this->dialLoop !== null) {
                $this->peerCleanup->start(function () use ($delivery): bool {
                    $delivery->next();
                    if ($delivery->valid() && $delivery->current() === false) {
                        return true;
                    }
                    $this->runConnectionsDelivery($delivery);
                    return false;
                });
                return;
            }
            if ($delivery->current() === true && $this->dialLoop !== null) {
                $work = $this->dialLoop->createReadyWork(function () use ($delivery, &$work): void {
                    $work->close();
                    $delivery->next();
                    $this->runConnectionsDelivery($delivery);
                });
                $work->markReady();
                return;
            }
            $delivery->next();
        }
    }

    /**
     * @param PeerNodeSession $held Exact recipient of the first picture
     * @throws ClusterException When the picture cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function subscribeConnectionsTopic(PeerNodeSession $held): void
    {
        try {
            $this->connectionsTopic->subscribe($held);
        } catch (RandomException $fatal) {
            throw $fatal;
        } catch (Throwable $failure) {
            throw new ClusterException("Could not publish browser connections to {$held->nodeId}: {$failure->getMessage()}", previous: $failure);
        }
    }

    /** @param PeerNodeSession $held Only this generation's subscription, copy and pending snapshot */
    private function retireConnectionsTopic(PeerNodeSession $held): void
    {
        $this->connectionsTopic->unsubscribe($held);
        unset($this->connectionsTopicStarts[$held], $this->deferredConnectionsOrders[$held]);
        $copy = $this->connectionsCopies[$held] ?? null;
        if ($copy === null) {
            return;
        }
        $copy->markStale($held);
        unset($this->connectionsCopies[$held]);
        if (($this->sessions[$held->nodeId] ?? null) === $held) {
            Hilos::$cluster?->clientConnections()?->forgetNode($held->nodeId);
        }
    }

    /**
     * A skipped version invalidates the session even if no subsequent version exposes the gap.
     *
     * @param PeerNodeSession $held Exact recipient, including between writers
     * @param PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame Snapshot or consecutive change
     * @param string|PeerPreparedPayload $json Encoded topic frame shared by the recipients
     * @return PeerSendAdmission Disposition on the exact session
     * @throws RandomException When the publication or its writer cleanup cannot obtain entropy
     */
    private function sendConnectionsTopicFrame(
        PeerNodeSession $held, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame, string|PeerPreparedPayload $json,
    ): PeerSendAdmission {
        if (!$this->isCurrentPeerSession($held)) {
            return PeerSendAdmission::Refused;
        }
        if ($frame instanceof PeerTopicChangeDTO && $frame->change instanceof ConnectionsChange && $frame->change->freezeTransport) {
            $turn = PeerPackedFrame::pack($this, $held, $frame, $json, null, freezeTransport: true);
            $admission = $turn === null ? PeerSendAdmission::Refused : PeerLink::queueForSession($this, $held, $frame, $turn, null);
        } else {
            $admission = $this->sendPackedToSession($held, $frame, $json);
        }
        if (!$this->isCurrentPeerSession($held)) {
            return PeerSendAdmission::Refused;
        }
        if ($admission !== PeerSendAdmission::Accepted) {
            $held->session->end(PeerSessionEndReason::TopicAdmissionRefused);
        }
        return $admission;
    }

    /**
     * Announces which browser connections this node has gained and lost to every other node.
     *
     * The owner advances the version even without recipients. Each subscribed session keeps
     * its changes across a writer cut.
     *
     * @param list<string> $opened Accept keys this node has gained since its last announcement
     * @param list<string> $closed Accept keys this node has lost since its last announcement
     * @throws ClusterException When the change cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function broadcastConnectionsDelta(array $opened, array $closed): void
    {
        $this->publishConnectionsChange(new ConnectionsChange($opened, $closed));
    }

    /**
     * @param ConnectionsChange $change Facts to add to the browser connections topic
     * @throws ClusterException When the change cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function publishConnectionsChange(ConnectionsChange $change): void
    {
        if ($change->isEmpty()) {
            return;
        }
        try {
            $this->connectionsTopic->change($change);
        } catch (RandomException $fatal) {
            throw $fatal;
        } catch (Throwable $failure) {
            throw new ClusterException("Could not publish a browser connections change: {$failure->getMessage()}", previous: $failure);
        }
    }

    /**
     * Keeps the received version as the head of the existing after-hold group until it has a checked local index.
     *
     * @param PeerNodeSession $held Exact publisher of the frame
     * @param PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame Ordered frame ready for its local acceptance work
     * @param Closure(): void $wake Makes this head eligible for ordinary dispatch again
     * @return bool Whether the numbered topic frame must remain held
     * @throws Throwable When the checked input cannot be accepted
     */
    public function awaitConnectionsAcceptance(PeerNodeSession $held, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame, Closure $wake): bool
    {
        if (isset($this->connectionsInput[$frame])) {
            return $this->connectionsInput[$frame] === false;
        }
        if ($this->dialLoop === null || !$this->metersReceivedReassessment() || !$this->isCurrentPeerSession($held)) {
            return false;
        }
        $copy = $this->connectionsCopies[$held] ?? null;
        $input = $frame instanceof PeerTopicSnapshotDTO ? $frame->picture : $frame->change;
        if ($input instanceof ConnectionsPicture && $copy === null && $input->carriesReassessment()) {
            $freeze = true;
        } elseif ($input instanceof ConnectionsChange && $copy?->isFreshFor($held) && $frame->version === $copy->version + 1) {
            $freeze = $input->carriesReassessment();
            if (!$freeze && $input->removeOrders === []) {
                return false;
            }
        } else {
            return false;
        }

        $this->connectionsInput[$frame] = false;
        $this->runConnectionsDelivery($this->prepareConnectionsInput($held, $frame, $input, $copy, $freeze, $wake));
        return ($this->connectionsInput[$frame] ?? null) === false;
    }

    /**
     * @param PeerNodeSession $held Exact publisher kept by the after-hold
     * @param PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame The same frame returned to normal dispatch upon completion
     * @param ConnectionsPicture|ConnectionsChange $input Snapshot or successive order changes
     * @param ?PeerTopicCopy $copy Preceding version on this session, absent before a snapshot
     * @param bool $freeze Whether the frame's new orders already require freeze accounting
     * @param Closure(): void $wake Restores the head to the after-hold's release index
     * @return Generator<int, bool> Ordinary steps and freeze waits before accepting the version
     * @throws Throwable When the exact session cannot terminate after refusing an invalid order
     */
    private function prepareConnectionsInput(
        PeerNodeSession $held, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame, ConnectionsPicture|ConnectionsChange $input,
        ?PeerTopicCopy $copy, bool $freeze, Closure $wake,
    ): Generator {
        $current = fn (): bool => $this->isCurrentPeerSession($held) && ($this->connectionsCopies[$held] ?? null) === $copy
            && ($copy === null || ($copy->isFreshFor($held) && $copy->version + 1 === $frame->version));
        $check = $this->connectionsOrders->prepareObservation($held, $input, $freeze);
        try {
            foreach ($check as $bytes) {
                if ($bytes === null || ($input instanceof ConnectionsChange && !$this->metersReceivedReassessment())) {
                    yield false;
                } else {
                    foreach (FreezePayloadRetirement::portions($bytes) as $portion) {
                        while ($current() && !$this->reserveReceivedReassessment($portion)) {
                            yield true;
                        }
                        if (!$current()) {
                            break 2;
                        }
                    }
                }
                if (!$current()) {
                    break;
                }
            }
        } catch (PeerTransportException $failure) {
            unset($this->connectionsInput[$frame]);
            $this->refuseConnectionsInput($held, $failure);
            return;
        }
        if ($current()) {
            $this->connectionsInput[$frame] = $check->getReturn();
        } else {
            unset($this->connectionsInput[$frame]);
        }
        $wake();
    }

    /** @return bool Whether local reassessment work shares this dispatch's freeze allowance */
    private function metersReceivedReassessment(): bool
    {
        return Hilos::$rt?->hilosProtectedModeRuntime?->phase === StateProtectedModeRuntime::PHASE_VERIFYING;
    }

    /**
     * @param int $bytes Useful bytes processed by this portion of local application
     * @return bool Whether the local phase and current dispatch permit this step
     * @throws InvalidArgumentException Never: the byte count is nonnegative
     */
    private function reserveReceivedReassessment(int $bytes): bool
    {
        $budget = $this->metersReceivedReassessment() ? $this->freezeTransportBudget() : null;
        return $budget === null || $budget->takeExact($bytes) !== null;
    }

    /** @param PeerNodeSession $held Exact source whose current picture was refused */
    private function markConnectionsCopyStale(PeerNodeSession $held): void
    {
        ($this->connectionsCopies[$held] ?? null)?->markStale($held);
        unset($this->deferredConnectionsOrders[$held]);
        Hilos::$cluster?->clientConnections()?->forgetNode($held->nodeId);
    }

    /**
     * @param PeerNodeSession $held Exact publisher of the rejected version
     * @param PeerTransportException $failure Rejected observation
     */
    private function refuseConnectionsInput(PeerNodeSession $held, PeerTransportException $failure): void
    {
        if ($this->isCurrentPeerSession($held)) {
            Logger::warning("Peer browser connections from {$held->nodeId}: {$failure->getMessage()}");
            $this->markConnectionsCopyStale($held);
            $this->refuseTopicAdmission($held);
        }
    }

    /**
     * @param PeerNodeSession $held Exact publisher of the received frame
     * @param PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame Ordered input now ready for ordinary dispatch
     * @param ConnectionsPicture|ConnectionsChange $input Original body
     * @return ConnectionsOrderObservation Complete checked order indexes
     * @throws PeerTransportException When the input changes the identity of an existing order
     */
    private function checkedConnectionsOrders(
        PeerNodeSession $held, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame, ConnectionsPicture|ConnectionsChange $input,
    ): ConnectionsOrderObservation {
        $ready = $this->connectionsInput[$frame] ?? null;
        unset($this->connectionsInput[$frame]);
        if ($ready instanceof ConnectionsOrderObservation) {
            return $ready;
        }
        $check = $this->connectionsOrders->prepareObservation($held, $input);
        foreach ($check as $_) {
        }
        return $check->getReturn();
    }

    /**
     * @param PeerNodeSession $held Session identifying the owner of the picture
     * @param PeerTopicSnapshotDTO $frame First picture on that session
     * @throws PeerTransportException When the snapshot belongs to another copy
     */
    private function acceptConnectionsSnapshot(PeerNodeSession $held, PeerTopicSnapshotDTO $frame): void
    {
        $connections = Hilos::$cluster?->clientConnections();
        if ($connections === null || !$this->isCurrentPeerSession($held) || isset($this->connectionsCopies[$held])) {
            return;
        }

        $copy = new PeerTopicCopy(PeerTopicName::BrowserConnections, $held->nodeId);
        /** @var ConnectionsPicture $picture */
        $picture = $frame->picture;
        try {
            $orders = $this->checkedConnectionsOrders($held, $frame, $picture);
        } catch (PeerTransportException $failure) {
            $this->refuseConnectionsInput($held, $failure);
            return;
        }
        $picture = $picture->withOrderIndex($orders->all);
        $copy->applySnapshot($held, new PeerTopicSnapshotDTO($frame->topic, $frame->version, $picture));
        $this->connectionsOrders->observe($held, $orders);
        $this->connectionsCopies[$held] = $copy;
        $this->observePageReleases($held, $orders->local->orders());
        if (!$held->announcedLeave) {
            $closed = $connections->applySnapshot($held->nodeId, $picture->acceptKeys);
            $this->revokeClosedPageOpenings($held, $closed, completePicture: true);
            $sink = Hilos::$cluster?->clientSignalSink();
            $sink?->retirePeerGroupConnections($held->nodeId, $closed);
            $sink?->recoverPeerPageReturns($held->nodeId, $closed);
            if ($this->unroutedGroupRequests !== [] && $picture->acceptKeys !== []) {
                $this->resumeConnectionsOrdersOnLocalFact(false);
            }
        }
        $this->queueConnectionsOrders($held, $copy, reconcile: true);
    }

    /** @param PeerNodeSession $held Newly authenticated publisher */
    private function retireGroupOrdersForNewPublisher(PeerNodeSession $held): void
    {
        $sink = Hilos::$cluster?->clientSignalSink();
        $orders = $this->connectionsOrders->replacedPublisherOrders($held);
        if ($sink !== null && $orders !== null) {
            $this->queueSourceInterestWork(function () use ($orders, $sink): Generator {
                foreach ($orders as $order) {
                    if ($order->toStart === $this->localStart && $order->kind === ConnectionsOrderKind::JoinGroup
                        && $order->groupOperation?->groupJoinAttemptId !== null) {
                        $sink->retirePeerGroupJoin($order);
                    }
                    yield;
                }
            });
        }
    }

    /**
     * @param PeerNodeSession $held Session identifying the owner of the change
     * @param PeerTopicChangeDTO $frame Version received from that owner
     * @throws PeerTransportException When the change belongs to another picture
     */
    private function acceptConnectionsChange(PeerNodeSession $held, PeerTopicChangeDTO $frame): void
    {
        $copy = $this->connectionsCopies[$held] ?? null;
        $connections = Hilos::$cluster?->clientConnections();
        if ($connections === null || !$this->isCurrentPeerSession($held) || !$copy?->fresh) {
            return;
        }

        $orders = null;
        $change = $frame->change;
        if ($change instanceof ConnectionsChange && $frame->version === $copy->version + 1
            && ($change->putOrders !== [] || $change->removeOrders !== [])) {
            try {
                $orders = $this->checkedConnectionsOrders($held, $frame, $change);
            } catch (PeerTransportException $failure) {
                $this->refuseConnectionsInput($held, $failure);
                return;
            }
        }
        $change = $copy->applyChange($held, $frame, $orders?->all);
        if ($change instanceof ConnectionsChange) {
            if ($orders !== null) {
                $this->connectionsOrders->observe($held, $orders);
                $this->observePageReleases($held, $change->putOrders);
            }
            $closed = array_values(array_filter($change->closed, static function (string $key) use ($held, $connections): bool {
                $mintedNode = ClusterAcceptKey::nodeOf($key);
                return $mintedNode === null ? $connections->witnessedConnection($held->nodeId, $key) : $mintedNode === $held->nodeId;
            }));
            $sink = Hilos::$cluster?->clientSignalSink();
            if (!$held->announcedLeave && ($change->opened !== [] || $change->closed !== [])) {
                $connections->applyDelta($held->nodeId, $change->opened, $change->closed);
                $this->revokeClosedPageOpenings($held, $closed);
                $sink?->recoverPeerPageReturns($held->nodeId, $closed);
                if ($this->unroutedGroupRequests !== [] && $change->opened !== []) {
                    $this->resumeConnectionsOrdersOnLocalFact(false);
                }
            }
            if ($closed !== []) {
                $sink?->retirePeerGroupConnections($held->nodeId, $closed);
            }
            if ($change->putOrders !== [] || $change->removeOrders !== [] || $change->putApplied !== []) {
                $this->queueConnectionsOrders(
                    $held, $copy, reconcile: $change->removeOrders !== [] || $change->putApplied !== [], apply: $change->putOrders !== [],
                );
            }
        } elseif (!$copy->fresh) {
            $this->markConnectionsCopyStale($held);
        }
    }

    /**
     * @param PeerNodeSession $held Exact publisher session
     * @param PeerTopicCopy $copy Accepted connection state for that session
     * @param bool $reconcile Whether the peer's orders or applied records may retire local state
     * @param bool $apply Whether this cue can start local work
     * @param bool $retry Whether this cue restores a previously unavailable route or port
     */
    private function queueConnectionsOrders(
        PeerNodeSession $held, PeerTopicCopy $copy, bool $reconcile = false, bool $apply = true, bool $retry = false,
    ): void {
        $exact = $this->sourceInterestSessionGuard($held);
        $current = static fn (): bool => $exact() && $copy->isFreshFor($held);
        if ($current()) {
            $delivery = fn (): Generator => $this->walkConnectionsOrders($held, $copy, $current, $reconcile, $apply, $retry);
            if ($this->sourceInterestDelivery === null && $this->dialLoop !== null) {
                $this->runConnectionsDelivery($delivery());
            } else {
                $this->queueSourceInterestWork($delivery, defer: true);
            }
        }
    }

    /**
     * @param PeerNodeSession $held Publisher of the accepted state
     * @param PeerTopicCopy $copy Connection state for that exact publisher session
     * @param Closure(): bool $current Whether the accepted state is still fresh
     * @param bool $reconcile Whether to reconcile existing local records
     * @param bool $apply Whether to start local work
     * @param bool $retry Whether the previously deferred orders have a new readiness cue
     * @return Generator<int, ?true> Record or local effect portions, with true marking a budget wait
     * @throws InvalidArgumentException Never: the byte charges are nonnegative
     * @throws ClusterException When publishing browser connections fails
     * @throws PeerTransportException When an applied record cannot be formed
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function walkConnectionsOrders(
        PeerNodeSession $held, PeerTopicCopy $copy, Closure $current, bool $reconcile, bool $apply, bool $retry,
    ): Generator {
        $picture = $copy->picture;
        if (!$current() || !$picture instanceof ConnectionsPicture) {
            return;
        }
        if ($reconcile) {
            foreach ($picture->applied as $record) {
                if (!$current()) {
                    return;
                }
                $order = $this->connectionsOrders->orders[$record->id] ?? null;
                if ($record->originNodeId === $this->localIdentity->nodeId && $record->originStart === $this->localStart
                    && $order?->to === $held->nodeId
                    && $copy->picture->appliedRecord($record) !== null) {
                    if (!$order->kind->acceptsGroupResult($record->groupResult)
                        || ($record->groupResult !== null && $record->groupResult !== ConnectionOrderResult::Absent
                            && $order->toStart !== $held->remoteStart)) {
                        $this->refuseConnectionsInput($held, new PeerTransportException("Invalid outcome for connections order {$order->id}"));
                        return;
                    }
                    $request = $this->connectionsOrders->settle($order->id);
                    try {
                        $this->publishConnectionsChange(new ConnectionsChange([], [], removeOrders: [$order->id]));
                    } finally {
                        $request?->finish($record->groupResult ?? ConnectionOrderResult::Applied, $record);
                    }
                }
                yield;
            }
            foreach ($this->connectionsOrders->applied[$held->nodeId] ?? [] as $record) {
                if (!$current()) {
                    return;
                }
                if ($record->originStart === $held->remoteStart && $copy->picture->order($record->id) === null) {
                    $this->connectionsOrders->forgetApplied($record);
                    $this->publishConnectionsChange(new ConnectionsChange([], [], removeApplied: [$record]));
                }
                yield;
            }
        }

        if (!$apply) {
            return;
        }
        if ($retry) {
            unset($this->deferredConnectionsOrders[$held]);
        }
        $blocked = [];
        $userBlocked = false;
        foreach ($this->connectionsOrders->addressedOrders($held) as $order) {
            yield;
            if ($order->kind->requiresAfterWrites()) {
                foreach (FreezePayloadRetirement::portions($order->usefulBytes()) as $portion) {
                    while ($current() && !$this->reserveReceivedReassessment($portion)) {
                        yield true;
                    }
                }
            }
            if (!$current()) {
                return;
            }
            $acceptKey = $order->acceptKey;
            if (isset($this->connectionsOrders->applied[$held->nodeId][$order->id])) {
                continue;
            }

            $id = $order->id;
            $orderCurrent = static fn (): bool => $current() && $copy->picture->order($id) !== null;
            if (!$orderCurrent()) {
                continue;
            }
            // The master cannot know which keys the workers' by-user search will find.
            $deferred = $userBlocked || ($acceptKey === null ? $blocked !== [] : isset($blocked[$acceptKey]))
                || isset($this->deferredConnectionsOrders[$held][$order]);
            if (!$deferred || $order->kind === ConnectionsOrderKind::RevokeGroupJoin
                || $order->kind === ConnectionsOrderKind::CancelGroupAdmission) {
                $deferred = (yield from $this->applyConnectionsOrder($held, $order, $orderCurrent)) === ConnectionOrderResult::Deferred;
                if ($deferred && $orderCurrent()) {
                    $this->deferredConnectionsOrders[$held] ??= new WeakMap();
                    $this->deferredConnectionsOrders[$held][$order] = true;
                }
            }
            if ($deferred) {
                if ($acceptKey === null) {
                    $userBlocked = true;
                } else {
                    $blocked[$acceptKey] = true;
                }
            }
        }
    }

    /**
     * @param PeerNodeSession $held Issuer of the order
     * @param ConnectionsOrder $order Current order addressed here
     * @param Closure(): bool $current Guard for the exact copy and order, including across yields
     * @return Generator<int, ?true, mixed, ConnectionOrderResult> Result of carrying out this order, with true marking a budget wait
     * @throws ClusterException When publishing the outcome fails
     * @throws PeerTransportException When an applied record cannot be formed
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function applyConnectionsOrder(PeerNodeSession $held, ConnectionsOrder $order, Closure $current): Generator
    {
        $order = $this->connectionsOrders->observedOrder($held, $order->id);
        if ($order === null || !$current()) {
            return ConnectionOrderResult::Deferred;
        }
        $record = new ConnectionsApplied($held->nodeId, $held->remoteStart, $order->id);
        $result = ConnectionOrderResult::Absent;
        $socketNode = $order->kind === ConnectionsOrderKind::ReleasePage ? ClusterAcceptKey::nodeOf($order->acceptKey) : null;
        // A reassessment can still address a live subscription served by the new process.
        if (($socketNode === null || $socketNode === $held->nodeId)
            && ($order->toStart === $this->localStart || $order->kind->requiresAfterWrites())) {
            $sink = Hilos::$cluster?->clientSignalSink();
            if ($sink === null) {
                return ConnectionOrderResult::Deferred;
            }
            $heldAdmissionResult = $order->kind === ConnectionsOrderKind::CancelGroupAdmission
                ? $held->cancelHeldGroupAdmission(
                    $order->acceptKey, $order->groupOperation->membershipGeneration, $order->groupOperation->groupJoinAttemptId,
                )
                : null;
            $result = yield from $sink->applyConnectionOrder(
                $order, $record, static fn (): bool => $current() && Hilos::$cluster?->clientSignalSink() === $sink,
            );
            if ($result === ConnectionOrderResult::Stale && $heldAdmissionResult !== null) {
                $result = $heldAdmissionResult;
            }
        }
        if (!$current() && (!$order->kind->requiresGroupResult() || $this->connectionsOrders->observedOrder($held, $order->id) !== $order)) {
            return ConnectionOrderResult::Deferred;
        }
        if ($result !== ConnectionOrderResult::Deferred) {
            if ($order->kind->requiresGroupResult()) {
                $record = new ConnectionsApplied($held->nodeId, $held->remoteStart, $order->id, $result);
            }
            $this->connectionsOrders->markApplied($record);
            $this->publishConnectionsChange(new ConnectionsChange([], [], putApplied: [$record]));
        }
        return $result;
    }

    /**
     * Delivers a peer frame to every handshaked peer, master or slave alike.
     *
     * The peer server uses this for DB sync without a collection key, RT snapshot queries
     * without a candidate copy, and client-signal fan-out.
     *
     * @param PeerDTO $frame Peer frame to broadcast
     * @throws RandomException When a recipient cannot obtain entropy during admission or writer cleanup
     */
    public function broadcastToNodes(PeerDTO $frame): void
    {
        $this->fanOutFrame($frame);
    }

    /**
     * Delivers a frame about one collection only to the peers that said they read it.
     *
     * Collection replicas use reader interest; placement and client fan-out use every handshaked
     * peer. Keeping those recipient rules explicit avoids waking an irrelevant node or omitting
     * a reader.
     *
     * A node absent from the map reads nothing of this kind and is skipped, which is the same
     * answer the map gives for a node that has not spoken yet. That silence is not a gap: a node
     * publishes an initial interest picture on its session and changes it when the union moves.
     *
     * @param PeerDTO $frame Frame to deliver
     * @param string $kind Source kind of the collection, KIND_DB or KIND_RT of {@see SourceChange}
     * @param string $collectionKey Collection the frame is about
     * @throws RandomException When a recipient cannot obtain entropy during admission or writer cleanup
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
     * @param ?Closure(): bool $mayAdmit Permission at each recipient's admission turn
     */
    private function fanOutFrame(PeerDTO $frame, ?callable $reaches = null, ?Closure $mayAdmit = null): void
    {
        $this->continueBroadcastDelivery($this->fanoutDelivery($frame, $reaches, $mayAdmit));
    }

    /**
     * @param Generator<int, void> $delivery Physical visits in original order
     * @throws Throwable When a direct broadcast's delivery fails
     */
    private function continueBroadcastDelivery(Generator $delivery): void
    {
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
     * @param ?Closure(): bool $mayAdmit Permission at each recipient's admission turn
     * @return Generator<int, void> Finite walk bounded at this call, before the first yield
     */
    private function fanoutDelivery(PeerDTO $frame, ?callable $reaches = null, ?Closure $mayAdmit = null): Generator
    {
        if ($frame->frameDelivery()->isNumbered()) {
            return $this->walkSessionFanout(
                ($this->sessionIndex ??= new SignalHoldIndex())->candidates(), $frame, $reaches, mayAdmit: $mayAdmit,
            );
        }
        return $this->walkFanoutFrame(
            $this->clientCandidates(),
            $frame,
            static fn(PeerLink $link): bool => $reaches === null || $reaches($link->remoteIdentity()),
            $mayAdmit,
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
     * @param PeerNodeSession $held Exact session whose topic work is accepted
     * @return Closure(): bool Whether that session and the accepting FIFO still own the work, including between writers
     */
    public function sourceInterestSessionGuard(PeerNodeSession $held): Closure
    {
        $server = WeakReference::create($this);
        $binding = $this->sourceInterestDelivery === null ? null : WeakReference::create($this->sourceInterestDelivery);
        return static function () use ($server, $held, $binding): bool {
            $owner = $server->get();
            return $owner !== null && $owner->isCurrentPeerSession($held)
                && ($binding === null || $binding->get() !== null && $owner->sourceInterestDelivery === $binding->get());
        };
    }

    /**
     * @param Closure(SignalDispatch): Generator<int, int|true|null> $delivery Work accepted by the source FIFO
     * @param bool $defer Whether admission leaves the first portion for the dispatch pass
     */
    private function queueSourceInterestWork(Closure $delivery, bool $defer = false): void
    {
        if ($this->sourceInterestDelivery !== null) {
            ($this->sourceInterestDelivery)($delivery, false, $defer);
            return;
        }
        foreach ($delivery(new SignalDispatch(null, static function (): Generator {
            yield from [];
        })) as $_) {
        }
    }

    /**
     * @param PeerNodeSession $held Exact source, retained across writer changes
     * @param PeerTopicSnapshotDTO|PeerTopicChangeDTO|null $frame Accepted wire fact, or null to restore the current filter
     * @param ?int $returnLeaveCount Leave being restored, if this is a return
     */
    private function queueSourceInterest(
        PeerNodeSession $held, PeerTopicSnapshotDTO|PeerTopicChangeDTO|null $frame, ?int $returnLeaveCount = null,
    ): void {
        $bound = $this->sourceInterestSessionGuard($held);
        $guard = $returnLeaveCount === null ? $bound : static fn (): bool => $bound()
            && !$held->announcedLeave && $held->announcedLeaves === $returnLeaveCount;
        if (!$guard()) {
            return;
        }
        $server = WeakReference::create($this);
        $this->queueSourceInterestWork(static function (SignalDispatch $dispatch) use ($server, $held, $frame, $guard): Generator {
            yield;
            $owner = $server->get();
            if ($owner !== null && $guard()) {
                yield from $owner->sourceInterestFrameDelivery($held, $frame, $dispatch, $guard);
            }
        }, defer: true);
    }

    /**
     * @param PeerNodeSession $held Reader whose work reached the head of the FIFO
     * @param PeerTopicSnapshotDTO|PeerTopicChangeDTO|null $frame Version to apply, or null to restore after a leave
     * @param SignalDispatch $dispatch Causal operation for the snapshots and answer
     * @param Closure(): bool $isCurrent Exact generation and binding are still active
     * @return Generator<int, void> Prepares both filter halves before publishing the version
     * @throws PeerTransportException When a topic body cannot be applied to its copy
     */
    private function sourceInterestFrameDelivery(
        PeerNodeSession $held, PeerTopicSnapshotDTO|PeerTopicChangeDTO|null $frame, SignalDispatch $dispatch, Closure $isCurrent,
    ): Generator {
        $previous = $this->sourceInterestCopies[$held] ?? null;
        if ($frame instanceof PeerTopicSnapshotDTO) {
            if ($previous !== null) {
                return;
            }
            $copy = new PeerTopicCopy(PeerTopicName::SourceInterest, $held->nodeId);
            $copy->applySnapshot($held, $frame);
        } elseif ($frame instanceof PeerTopicChangeDTO) {
            $copy = $previous === null ? new PeerTopicCopy(PeerTopicName::SourceInterest, $held->nodeId) : clone $previous;
            if ($copy->applyChange($held, $frame) === null) {
                if (!$copy->fresh) {
                    $this->sourceInterestCopies[$held] = $copy;
                    unset($this->sourceInterestRtKeys[$held]);
                    $this->nodeReaderMap->release($held->nodeId);
                }
                return;
            }
        } else {
            $copy = $previous;
        }
        if (!$copy?->fresh || !$copy->picture instanceof SourceInterestPicture) {
            return;
        }
        $picture = $copy->picture;
        $added = [];
        $rtKeys = [];
        if ($frame !== null) {
            $before = $this->sourceInterestRtKeys[$held] ?? [];
            foreach ($picture->rtCollections as $collectionKey) {
                if (!$isCurrent()) {
                    return;
                }
                if (!isset($before[$collectionKey])) {
                    $added[] = $collectionKey;
                }
                $rtKeys[$collectionKey] = true;
                yield;
            }
        }
        if (!$held->announcedLeave) {
            yield from $this->nodeReaderMap->noteReportDelivery(
                $held->nodeId,
                $picture->rtCollections,
                $picture->dbCollections,
                static fn (): bool => $isCurrent() && !$held->announcedLeave,
            );
        }
        if (!$isCurrent()) {
            return;
        }
        $this->sourceInterestCopies[$held] = $copy;
        if ($frame !== null) {
            $this->sourceInterestRtKeys[$held] = $rtKeys;
            Hilos::$cluster?->rtSyncSink()?->answerSourceInterest($held, $added, $copy->version, $dispatch);
        }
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
     * @param ?Closure(): bool $mayAdmit Permission at each recipient's admission turn
     * @return Generator<int, void> One physical visit after the effect-free initial yield
     */
    private function walkFanoutFrame(Generator $clients, PeerDTO $frame, callable $reaches, ?Closure $mayAdmit = null): Generator
    {
        $encoded = null;
        yield;
        foreach ($clients as $client) {
            $nodeId = $client?->remoteIdentity()?->nodeId;
            if ($nodeId !== null && ($this->activeLinks[$nodeId] ?? null) === $client && $reaches($client)) {
                $encoded ??= $frame->toJson();
                // The link chooses its turn as for a frame of its own: one the node acts on trusting the
                // writes streamed there before it goes behind them.
                $client->sendPackedFrame($frame, $encoded, mayAdmit: $mayAdmit);
            }
            yield;
        }
    }

    /**
     * @param Generator<int, int> $slots Original generation slots, each assigned once
     * @param PeerDTO $frame Shared numbered frame
     * @param ?callable(NodeIdentity): bool $reaches Recipient filter evaluated at the visit
     * @param ?RtCopyConfirmation $firstCopy Shared admission for a first-confirmation query
     * @param ?Closure(): bool $mayAdmit Permission at each recipient's admission turn
     * @return Generator<int, void> One session visit per step after the initial yield
     * @throws RandomException When peer frame admission or writer cleanup cannot obtain entropy
     */
    private function walkSessionFanout(
        Generator $slots, PeerDTO $frame, ?callable $reaches, ?RtCopyConfirmation $firstCopy = null, ?Closure $mayAdmit = null,
    ): Generator {
        $encoded = null;
        yield;
        foreach ($slots as $slot) {
            $held = $this->sessionsBySlot[$slot] ?? null;
            $node = $held?->identity;
            if (!$this->peerOwnersRetired && $node !== null && ($this->sessions[$node->nodeId] ?? null) === $held
                && ($reaches === null || $reaches($node))) {
                if ($frame instanceof PeerRtSnapshotQueryDTO) {
                    $this->sendRtSnapshotQueryToNode($held, $frame->collectionKeys, $firstCopy);
                } else {
                    $encoded ??= $frame->toJson();
                    $this->sendPackedToSession($held, $frame, $encoded, $mayAdmit);
                }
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
        $node = $this->registry()?->node($nodeId);
        return $node?->online ? $node->capabilities : null;
    }

    /**
     * Returns the confirmed placement mode of a node from the registry. A registry hiccup reads as
     * Unknown, so the node takes no new placed work until the registry answers.
     *
     * @param string $nodeId Node id to look up
     * @return NodePlacementReading Confirmed placement mode, or Unknown without a confirmation
     */
    public function nodePlacementReading(string $nodeId): NodePlacementReading
    {
        return $this->registry()?->placementReading($nodeId) ?? NodePlacementReading::Unknown;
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

    /** @return list<PeerNodeSession> Live recipients of an ownership change, including between writers */
    public function rtSnapshotSessions(): array
    {
        return array_values(array_filter($this->sessions, $this->isCurrentPeerSession(...)));
    }

    /** @return Generator<int, ?PeerNodeSession> Exact original slots for a bounded ownership visit */
    public function rtSnapshotSessionCandidates(): Generator
    {
        return $this->walkSessionSlots($this->rtHolderQuerySlots());
    }

    /** @return bool Whether ownership release can have an exact peer recipient */
    public function hasRtSnapshotSessions(): bool
    {
        return $this->sessionIndex?->isEmpty() === false;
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
     * A dial is in progress through its resume decision. Before a welcome, its target is known from
     * the dial address or the peer's certificate on a seed.
     *
     * @param string $nodeId Remote node id
     * @return bool Whether this node is dialing the peer
     */
    private function hasDialInProgressTo(string $nodeId): bool
    {
        $candidate = $this->candidateLinks[$nodeId] ?? null;
        if ($candidate !== null && $candidate->isDialer() && !$candidate->shouldClose()) {
            return true;
        }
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
        foreach ($this->getClients() as $client) {
            if ($client instanceof PeerLink) {
                $client->wakePendingHelloTo($nodeId);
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
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     * @throws HilosException When the runtime write or its publication fails
     */
    private function tickProtectedModeNodeReports(float $now): void
    {
        if ($this->preparingShutdown) {
            return;
        }
        $this->refreshProtectedModeReportAuthority();
        $port = Hilos::$cluster?->leadership()->amLeader() && $this->protectedMode instanceof ProtectedModeQuiesceRoster
            ? $this->protectedMode : null;
        $participants = $port?->quiesceRoster();
        $runtime = Hilos::$rt?->hilosProtectedModeRuntime;
        $phase = $runtime?->phase;
        if ($phase !== StateProtectedModeRuntime::PHASE_INACTIVE) {
            $this->directLiftNotice = null;
        }
        $initiator = $participants !== null ? $runtime?->initiatorNodeId : null;
        $localBasis = [
            $phase,
            $this->protectedModeReportTerm,
            $participants,
            $initiator,
            $participants !== null ? $port->pendingNodesRevision() : null,
        ];
        if ($this->dialLoop !== null) {
            $this->advanceLocalNodeReport($now, $localBasis, $port);
            return;
        }
        $previous = $this->lastProtectedModeNodeReport;
        $report = $previous;
        if ($report === null || $localBasis !== $this->localProtectedModeReportBasis) {
            $this->freezeTopic->retainRoster($participants);
            $report = new PeerProtectedModeNodeReportDTO(
                $phase,
                $this->protectedModeReportTerm,
                $participants,
                $participants !== null ? $port->pendingNodeIds() : null,
                $initiator,
            );
        }
        $routeRevision = $this->protectedModeRouteRevision;
        if (($previous !== $report && $previous != $report) || $this->sentProtectedModeRouteRevision !== $routeRevision
            || $this->lastProtectedModeNodeReportAt === null
            || $now - $this->lastProtectedModeNodeReportAt >= self::PROTECTED_MODE_NODE_REPORT_INTERVAL_SEC
        ) {
            $this->broadcastToMasters($report);
            $this->lastProtectedModeNodeReportAt = $now;
            $this->sentProtectedModeRouteRevision = $routeRevision;
        }
        $this->lastProtectedModeNodeReport = $report;
        $this->localProtectedModeReportBasis = $localBasis;
        $this->publishProtectedModeNodes($report);
    }

    /**
     * Keeps only the browser effect once the direct lift has completed locally.
     *
     * @param Closure(): bool $isCurrent Checks the release, generation and exact authority session
     * @param Closure(Closure): Closure $prepare Captures the original tabs and their guarded notification
     * @throws InvalidArgumentException When the lift signal cannot be named
     */
    private function deferDirectLift(Closure $isCurrent, Closure $prepare): void
    {
        if ($this->dialLoop === null || $this->localIdentity->role !== NodeRole::Master) {
            $prepare($isCurrent)();
            return;
        }

        $epoch = $this->protectedModeReportEpoch;
        $owner = WeakReference::create($this);
        $mayNotify = static function () use ($owner, $epoch, $isCurrent): bool {
            $server = $owner->get();
            return $server !== null && !$server->preparingShutdown && $server->protectedModeReportEpoch === $epoch && $isCurrent();
        };
        $this->directLiftNotice = [$mayNotify, $prepare($mayNotify)];
        $this->nodeReportWake?->markReady();
    }

    /**
     * Joins the signal FIFO after the completed projection has queued its ordinary RT sync.
     * The subsequent subscription takes its worker turn after that write and waits for application.
     *
     * @throws InvalidArgumentException Never: the continuation has no payload cost
     */
    private function releaseDirectLiftNotice(): void
    {
        if ($this->directLiftNotice === null) {
            return;
        }
        if ($this->freezeTransportBudget()?->takeExact() === null) {
            $this->nodeReportWake?->markReady();
            return;
        }
        [$isCurrent, $notify] = $this->directLiftNotice;
        if (!$isCurrent()) {
            $this->directLiftNotice = null;
        } elseif ($this->protectedModeNodesLiftReady) {
            $this->directLiftNotice = null;
            $notify();
        }
    }

    /**
     * @param float $now Current diagnostic tick
     * @param array{?string, ?int, ?FreezeBarrierRoster, ?string, ?int} $basis Local report facts at this tick
     * @param ?ProtectedModeQuiesceRoster $port Leader that owns those facts during an open or closed round
     * @throws EnvException When the leader or initiator cannot be read
     * @throws InvalidArgumentException Never: diagnostic step costs are nonnegative
     * @throws PeerTransportException When the local snapshot is malformed
     * @throws JsonException When the local diagnostic fields cannot be serialized
     * @throws InvalidFormatException When the projected rows violate the RT contract
     * @throws RtActionsCollectionNameNullException When the runtime action lacks its collection name
     * @throws RtTruthSourceWriteNotAllowedException When this process does not own the local row
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     * @throws HilosException When the runtime write or its publication fails
     */
    private function advanceLocalNodeReport(float $now, array $basis, ?ProtectedModeQuiesceRoster $port): void
    {
        if ($this->nodeReportPreparation !== null && $this->nodeReportPreparingBasis !== $basis) {
            $this->nodeReportPreparation = null;
            $this->nodeReportPreparingBasis = null;
        }
        if ($this->nodeReportWire === null || $this->localProtectedModeReportBasis !== $basis) {
            if ($this->nodeReportPreparation === null) {
                $this->nodeReportFanout = null;
                $this->clearNodeReportProjection();
                $this->nodeReportPreparingBasis = $basis;
                $this->freezeTopic->retainRoster($basis[2]);
                $pending = $basis[2] !== null ? $port->pendingRoster() : null;
                $this->freezeTopic->retainRoster($pending);
                $previous = $this->localProtectedModeReportBasis !== null && $this->localProtectedModeReportBasis[2] === $basis[2]
                    ? $this->nodeReportWire : null;
                $this->nodeReportPreparation = $this->prepareLocalNodeReport($basis, $pending, $previous);
            }
            $prepare = $this->nodeReportPreparation;
            $this->advanceNodeReportCursor($prepare);
            if ($prepare->valid()) {
                $this->nodeReportWake?->markReady();
                return;
            }
            [$this->lastProtectedModeNodeReport, $this->nodeReportWire] = $prepare->getReturn();
            $this->nodeReportPreparation = null;
            $this->nodeReportPreparingBasis = null;
            $this->localProtectedModeReportBasis = $basis;
            $this->nodeReportNeedsSend = true;
        }
        $route = $this->protectedModeRouteRevision;
        if ($this->nodeReportFanout !== null && $this->nodeReportFanoutRoute !== $route) {
            $this->nodeReportFanout = null;
        }
        if ($this->nodeReportFanout === null && ($this->nodeReportNeedsSend || $this->sentProtectedModeRouteRevision !== $route
            || $this->lastProtectedModeNodeReportAt === null
            || $now - $this->lastProtectedModeNodeReportAt >= self::PROTECTED_MODE_NODE_REPORT_INTERVAL_SEC)) {
            $this->nodeReportFanout = $this->walkNodeReportRecipients($this->nodeReportWire, $route, $this->protectedModeReportEpoch);
            $this->nodeReportFanoutRoute = $route;
        }
        $send = $this->nodeReportFanout;
        if ($send !== null) {
            $this->advanceNodeReportCursor($send);
            if ($send->valid()) {
                $this->nodeReportWake?->markReady();
            } else {
                $this->nodeReportFanout = null;
                $this->nodeReportNeedsSend = false;
                $this->lastProtectedModeNodeReportAt = $now;
                $this->sentProtectedModeRouteRevision = $route;
            }
        }
        $this->publishProtectedModeNodes($this->lastProtectedModeNodeReport);
    }

    /**
     * @param array{?string, ?int, ?FreezeBarrierRoster, ?string, ?int} $basis Captured local diagnostic facts
     * @param ?FreezeBarrierRoster $pending Published outstanding participants pinned to that revision
     * @param ?ProtectedModeNodeReportWire $previous Encoding with the same roster, when available
     * @return Generator<int, int, mixed, array{PeerProtectedModeNodeReportDTO, ProtectedModeNodeReportWire}> Prepared diagnostic version
     * @throws PeerTransportException When the local snapshot is malformed
     * @throws InvalidArgumentException Never: the fixed wire piece length is positive
     * @throws JsonException When the diagnostic fields cannot be serialized
     */
    private function prepareLocalNodeReport(array $basis, ?FreezeBarrierRoster $pending, ?ProtectedModeNodeReportWire $previous): Generator
    {
        [$phase, $term, $participants, $initiator] = $basis;
        $retire = $this->protectedModeReportRetirement();
        yield 0;
        $report = new PeerProtectedModeNodeReportDTO($phase, $term, $participants, $participants === null ? null : $pending ?? [], $initiator);
        $report->deferRelease($retire);
        return [$report, yield from ProtectedModeNodeReportWire::prepare($report, $retire, $previous)];
    }

    /**
     * @param ProtectedModeNodeReportWire $wire Packed line shared by its current working recipients
     * @param int $route Captured working route revision
     * @param int $epoch Captured authority epoch
     * @return Generator<int, int> Paid physical visits in the existing client order
     */
    private function walkNodeReportRecipients(ProtectedModeNodeReportWire $wire, int $route, int $epoch): Generator
    {
        $owner = WeakReference::create($this);
        $guard = static function () use ($owner, $wire, $route, $epoch): bool {
            $server = $owner->get();
            return $server !== null && $server->nodeReportWire === $wire && $server->nodeReportPreparingBasis === null
                && $server->protectedModeRouteRevision === $route
                && $server->protectedModeReportEpoch === $epoch;
        };
        foreach ($this->clientCandidates() as $client) {
            yield 0;
            if (!$guard()) {
                return;
            }
            $identity = $client instanceof PeerLink ? $client->remoteIdentity() : null;
            if ($identity?->role === NodeRole::Master && $this->activeLinkToNode($identity->nodeId) === $client) {
                $client->sendProtectedModeNodeReport($wire, $guard);
            }
        }
    }

    /**
     * @param Generator<int, int> $work Report cursor suspended before its next actual operation
     * @throws InvalidArgumentException Never: diagnostic costs are nonnegative
     */
    private function advanceNodeReportCursor(Generator $work): void
    {
        $budget = $this->freezeTransportBudget();
        while ($work->valid() && $budget?->takeExact($work->current()) !== null) {
            $work->next();
        }
    }

    /**
     * @param PeerProtectedModeNodeReportDTO $report This node's current diagnostic facts
     * @throws InvalidFormatException When the projected rows violate the RT contract
     * @throws RtActionsCollectionNameNullException When the runtime action lacks its collection name
     * @throws RtTruthSourceWriteNotAllowedException When this process does not own the local row
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     * @throws HilosException When the runtime write or its publication fails
     */
    private function publishProtectedModeNodes(PeerProtectedModeNodeReportDTO $report): void
    {
        $runtime = Hilos::$rt?->hilosProtectedModeRuntime;
        if ($this->localIdentity->role !== NodeRole::Master || $runtime === null) {
            $this->clearNodeReportProjection();
            return;
        }
        $registry = $this->registry();
        if ($registry === null) {
            $this->clearNodeReportProjection();
            return;
        }
        $basis = [
            WeakReference::create($report),
            $this->protectedModeRouteRevision,
            $this->protectedModeInboxRevision,
            $this->protectedModeReportLeaderId,
            WeakReference::create($registry),
            $registry->version(),
            Hilos::$rt->hilosClusterNodes->maintenanceNodeNamesBasis(),
        ];
        $target = $runtime->maintenanceNodesBasis();
        if ($basis === $this->protectedModeNodesBasis && $target === $this->protectedModeNodesTarget) {
            $this->clearNodeReportProjection();
            $this->releaseDirectLiftNotice();
            return;
        }
        if ($this->dialLoop !== null) {
            if ($this->nodeReportProjectionBasis !== [$basis, $target]) {
                $this->clearNodeReportProjection();
                $owner = WeakReference::create($this);
                $this->nodeReportProjection = new ProtectedModeDiagnosticWrite(
                    $this->prepareNodeReportProjection($report, $registry, $runtime),
                    $this->freezeRtWork,
                    static fn () => $owner->get()?->nodeReportWake?->markReady(),
                );
                $this->nodeReportProjectionBasis = [$basis, $target];
            }
            $this->nodeReportProjection->advance($this->freezeTransportBudget());
            if (!$this->nodeReportProjection->isComplete()) {
                if (!$this->nodeReportProjection->isWaiting()) {
                    $this->nodeReportWake?->markReady();
                }
                return;
            }
            $this->clearNodeReportProjection();
            $this->protectedModeNodesBasis = $basis;
            $this->protectedModeNodesTarget = $runtime->maintenanceNodesBasis();
            $this->releaseDirectLiftNotice();
            return;
        }
        $linkedNodeIds = [$this->localIdentity->nodeId];
        foreach ($this->activeLinks as $nodeId => $link) {
            if ($this->activeLinkToNode((string) $nodeId) === $link) {
                $linkedNodeIds[] = (string) $nodeId;
            }
        }
        $nodeIds = [];
        foreach ($registry->snapshot() as $node) {
            $nodeIds[] = $node->nodeId;
        }
        $reports = $this->protectedModeNodeReports;
        $reports[$this->localIdentity->nodeId] = $report;
        $nodes = ProtectedModeNodesCollector::project(
            $nodeIds,
            $linkedNodeIds,
            $reports,
            $this->protectedModeReportLeaderId,
            $this->protectedModeReportTerm,
        );
        if ($runtime->maintenanceNodes !== $nodes) {
            $runtime->actions->updateMaintenanceNodes($nodes);
        }
        $this->protectedModeNodesBasis = $basis;
        $this->protectedModeNodesTarget = $runtime->maintenanceNodesBasis();
    }

    /**
     * @param PeerProtectedModeNodeReportDTO $report This node's complete diagnostic facts
     * @param ClusterRegistry $registry Exact source of membership
     * @param ProtectedModeRuntimeView $runtime Exact local destination row
     * @return Generator<int, int|RtPreparedDraft> Paid projection and its exact draft if blocked on RT capacity
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When caller is not the truth source
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     * @throws RtRowCodecNotSupportedException Never: the protected-mode row is bound
     * @throws InvalidFormatException When stored pages are malformed
     * @throws InvalidArgumentException When the prepared row basis has changed
     * @throws LogicException When a backing lease is inconsistent
     * @throws HilosException When the draft or its sync cannot be published
     */
    private function prepareNodeReportProjection(
        PeerProtectedModeNodeReportDTO $report, ClusterRegistry $registry, ProtectedModeRuntimeView $runtime,
    ): Generator {
        $self = $this->localIdentity->nodeId;
        [$rows, $liftReady] = yield from ProtectedModeNodesCollector::prepare(
            $registry,
            fn (string $nodeId): bool => $nodeId === $self || $this->activeLinkToNode($nodeId) !== null,
            fn (string $nodeId): ?PeerProtectedModeNodeReportDTO => $nodeId === $self ? $report : ($this->protectedModeNodeReports[$nodeId] ?? null),
            $this->protectedModeReportLeaderId,
            $this->protectedModeReportTerm,
            $this->protectedModeReportRetirement(),
        );
        try {
            $values = yield from WorkerCircleWork::paidRtSteps(RtRowWriter::encode($rows, RtRowArena::process()));
        } finally {
            $this->freezeTopic->queueRetirement(self::retireNodeReportRows($rows));
            unset($rows);
        }
        do {
            $draft = yield from WorkerCircleWork::paidRtSteps($runtime->actions->prepareMaintenanceNodes($values));
            while ($draft->isCurrent()) {
                yield 0;
                if (!$draft->isCurrent()) {
                    break;
                }
                try {
                    $runtime->actions->publishDiagnostics($draft);
                    $this->protectedModeNodesLiftReady = $liftReady;
                    return;
                } catch (RtWriteBackpressureException) {
                    yield $draft;
                }
            }
        } while (true);
    }

    /** Revokes a projection and any queued wake for its old source or row. */
    private function clearNodeReportProjection(): void
    {
        $this->nodeReportProjection?->cancelWait();
        $this->nodeReportProjection = null;
        $this->nodeReportProjectionBasis = null;
    }

    /** Permanently releases the loop handle and any queued diagnostic wake. */
    private function closeNodeReportWake(): void
    {
        $this->nodeReportWake?->close();
        $this->nodeReportWake = null;
    }

    /**
     * @param list<array<string, string|bool|null>> $rows Native rows no longer needed after packing
     * @return Generator<int, int> Release each row and its text in paid portions
     */
    private static function retireNodeReportRows(array $rows): Generator
    {
        yield 0;
        while ($rows !== []) {
            $last = $rows[array_key_last($rows)];
            $bytes = 0;
            foreach ($last as $value) {
                if (is_string($value)) {
                    $bytes += strlen($value);
                }
            }
            yield from FreezePayloadRetirement::portions($bytes);
            array_pop($rows);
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
        $this->observeProtectedModeReportAuthority(
            $leadership?->leaderId(),
            $leadership instanceof ConsensusInspection ? $leadership->term() : null,
        );
    }

    /**
     * @param ?string $leaderId Recognized leader at the consensus transition
     * @param ?int $term Recognized term at the consensus transition
     * @throws PeerTransportException When the cached phase cannot form a report
     */
    private function observeProtectedModeReportAuthority(?string $leaderId, ?int $term): void
    {
        if ($leaderId === $this->protectedModeReportLeaderId && $term === $this->protectedModeReportTerm) {
            return;
        }
        $previousLeader = $this->protectedModeReportLeaderId;
        $previousRound = $previousLeader === null ? null : ($this->protectedModeNodeReports[$previousLeader] ?? null);
        if ($previousRound?->hasPendingList() === true) {
            $this->protectedModeNodeReports[$previousLeader] = new PeerProtectedModeNodeReportDTO($previousRound->phase, null, null, null, null);
            ++$this->protectedModeInboxRevision;
        }
        $this->protectedModeReportLeaderId = $leaderId;
        $this->protectedModeReportTerm = $term;
        ++$this->protectedModeReportEpoch;
        $this->directLiftNotice = null;
        $this->nodeReportPreparation = null;
        $this->nodeReportPreparingBasis = null;
        $this->nodeReportFanout = null;
        $this->nodeReportNeedsSend = true;
        $this->clearNodeReportProjection();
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
