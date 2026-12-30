<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Hilos\Cluster\Peer\DTO\PeerVisitClaimDTO;
use Hilos\Core\Analytics\VisitClaimData;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\EventLoop\Exception\EventLoopPollException;
use Closure;
use Generator;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Agent\Daemon\AgentStartSink;
use WeakMap;
use WeakReference;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\ReadyWork;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Cluster\ClusterRegistry;
use Hilos\Cluster\Consensus\ConsensusInspection;
use Hilos\Cluster\Exception\ClusterConfigurationException;
use Hilos\Cluster\Exception\ClusterDisabledException;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Exception\PlacementCapabilityException;
use Hilos\Cluster\Exception\PlacementRetryRegistrationException;
use Hilos\Cluster\PlacementVerdictSink;
use Hilos\Cluster\WorkerPlacement;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerPlacementRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementVerdictDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\PeerCleanup;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Topic\HostedAgentFailure;
use Hilos\Cluster\Peer\Topic\HostedAgentFailureKey;
use Hilos\Cluster\Peer\Topic\HostedAgentRemoval;
use Hilos\Cluster\Peer\Topic\HostedAgentsChange;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\Topic\MembershipLeadership;
use Hilos\Cluster\Peer\Topic\PeerPlacementTopic;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\Topic\PlacementView;
use Hilos\Cluster\Peer\Topic\PlacementViewChange;
use Hilos\Cluster\Peer\Topic\PlacementViewPicture;
use Hilos\Cluster\Leadership;
use Hilos\Cluster\LeadershipTerm;
use Hilos\Cluster\NodeIdentity;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\AgentConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Agent\AgentId;
use Hilos\Core\Agent\AgentRegistry;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Core\Agent\Exception\AgentDaemonCreationFailedException;
use Hilos\Core\Agent\Exception\AgentNotLinkedToWorkerException;
use Hilos\Core\Agent\Exception\NoSuitableWorkerException;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Utils\Helpers\RandomHelper;
use Hilos\Utils\Logger;
use InvalidArgumentException;
use LogicException;
use Random\RandomException;
use Throwable;

/**
 * The mechanism to launch and track an agent-of-type-X on a named node over the peer
 * channel — the leader placement side and the node execution side in one flat unit.
 *
 * Every clustered node builds one (the peer transport does so at start, wiring the
 * transport as its {@see PlacementMesh} and the worker server as its
 * {@see PlacementExecutor}). Two sides share it:
 *
 * The leader issues exact Place and Stop requests and keeps their assignments in the
 * {@see PlacementRegistry}. A host checks its own capacity before executing a Place. It
 * answers the exact request and publishes changes to its worker facts through hosted_agents.
 * The current leader publishes the complete routing and recovery view through placement_view.
 *
 * On-demand placement (HIL-628) is a third way in, and it spans both sides: an instance agent is
 * started by being ADDRESSED, so a node that finds no address for one asks through
 * {@see requirePlacement()} and the leader answers through {@see onPlacementRequest()}; when that
 * agent later stops itself after its declared silence, the node it ran on reports it back through
 * {@see noteAgentStopped()} so the view stops naming a host that has none.
 *
 * Automatic node-choosing is HIL-182's {@see PlacementPolicy}, which this coordinator
 * delegates the "which node" question to for both {@see placeAgentOnBestNode()} and failover.
 * It also serves as the read side of {@see WorkerPlacement}: the signal router asks
 * {@see locate()} where an agent lives so HIL-180 can forward work signals cross-node.
 *
 * Capacity accounting (HIL-448) has no state of its own. What a node's placements hold is derived
 * from the registry every time a node is chosen ({@see placementCandidates()}): the cost of every
 * Placing or Started record on it, read from the executor at that moment. With no counter to keep
 * in step, a stop, a move or a node loss frees the capacity simply by moving the record, and a
 * fresh leader has it back the moment it rebuilds the registry ({@see onBecameLeader()}). Every
 * cost is read as placement charges it ({@see placementCost()}, HIL-447): the agent's own cost
 * plus one mandatory `slots`, so the slots a node declares cap how many placed agents it runs,
 * the ones that declare no cost of their own included. Neither a slot count nor a remembered
 * cost is kept anywhere.
 *
 * An ended session starts the existing failover grace for placements on its node.
 * A host isolated from its placing authority self-fences before the failover grace expires.
 * On election the leader imports local facts, exact peer copies and the newest usable history.
 * An unresolved former host holds the addresses it could still own. Rejoin reconciles a Stop
 * using its exact outcome or a hosted observation made after the relevant stop and writes.
 *
 * Why work is not running is kept in two shapes (HIL-447), both the leader's soft state. The
 * original clears with the term; full snapshots retain and recover waiting diagnoses. A waiting record carries the gate's refusals per
 * node ({@see PlacementRefusal}); and every agent keeps its last failed attempt as a
 * {@see PlacementRefusalSnapshot} ({@see placementRefusals()}), because a new agent no node could
 * take has an Unplaced record with no host. Failed and Unplaced share the leader's bounded retry
 * pass: one attempt per tick, normally at least five seconds apart for each agent. The refusals
 * travel between nodes inside the failed status and
 * the not-placed verdict, so the leader holds the node's own words, never a parse of its message.
 * Explicit cancellation stays in the registry as a Stopped tombstone, outside the derived retry
 * schedule and the working placements inspection. A real host must confirm its stop before newer
 * explicit demand is released. Ordinary idle stops still forget the record. Full term/revision
 * snapshots carry waiting intent and tombstones beside the address map. Followers retain confirmed
 * immutable copies, and a departing leader retains its original before clearing it. The latest
 * usable complete copy restores waiting intent and its retry schedule. These are memory replicas, not a quorum-committed or durable log:
 * an undelivered last edit or the loss of every copy can lose intent.
 */
final class ClusterPlacement implements WorkerPlacement
{
    /** Bytes identifying one exact Stop across leader restarts. */
    private const int STOP_ID_BYTES = 16;

    /** Bytes of identity for one lifetime of page mirrors, drawn to avoid collisions. */
    private const int PAGE_MIRROR_GENERATION_BYTES = 16;

    /** Accepted peer commands still waiting on the local stop barrier. */
    private const string LOCAL_STOP_RECEIVED = 'received';

    /** @var int Default leader failover grace in ms when none is configured */
    private const int DEFAULT_FAILOVER_GRACE_MS = 8000;

    /** @var int Default slave self-fence grace in ms when none is configured */
    private const int DEFAULT_SLAVE_WORK_GRACE_MS = 6000;

    /** @var float Seconds before retrying an unanswered placement after its transport outcome or a missing leader */
    private const float PLACEMENT_ASK_INTERVAL_SEC = 5.0;

    /** Maximum retired deadline entries released by one addressed placement request. */
    private const int PLACEMENT_ASK_EXPIRATIONS_PER_CALL = 16;

    /** @var float Minimum seconds between ordinary attempts of one waiting agent */
    private const float PLACEMENT_RETRY_INTERVAL_SEC = 5.0;

    private const string RETRY_PERIODIC = 'periodic';
    private const string RETRY_NODE_ONLINE = 'node_online';
    private const string RETRY_PLACEMENT_OPEN = 'placement_open';
    private const string RETRY_CAPACITY_RELEASED = 'capacity_released';
    private const string RETRY_REQUEST = 'request';
    private const string RETRY_NEW_LEADER = 'new_leader';

    private const string PLACEMENT_CANCELED_REASON = 'placement canceled';

    private const string PLACEMENT_FAILURE_WITHOUT_REASON = 'the node reported a failed placement';

    private const string PLACEMENT_REFUSED_REASON = 'placement refused by the truth-source guard';

    private const string PLACEMENT_SUPERSEDED_REASON = 'another placement superseded the restart';

    private const string LEADERSHIP_LOST_REASON = 'leadership changed during the move';

    private const string ROLLBACK_AWAITS_REPORT = 'awaitsReport';

    /** Maximum addressed entries visited by each scheduling phase. */
    private const int SCHEDULING_PORTION_SIZE = 32;

    /** Maximum exact Stop comparisons inside the hosted snapshot portion. */
    private const int HOSTED_STOP_CHECKS_PER_PORTION = 16;

    /** @var string Id of the node this coordinator runs on */
    private string $selfNodeId;

    /** @var PlacementMesh Outbound port to reach nodes and read their advertised capabilities */
    private PlacementMesh $mesh;

    private ?VisitPlace $visitPlace = null;

    /** @var PlacementExecutor Local port to launch, stop, and describe agents on this node */
    private PlacementExecutor $executor;

    /** @var PlacementObserver Seam that receives placement-degradation events */
    private PlacementObserver $observer;

    /** @var PlacementRestartSink Master waiting for POLICY restart outcomes */
    private PlacementRestartSink $restartSink;

    /** @var PlacementPolicy Node-selection policy that ranks capable nodes for best-fit placement */
    private PlacementPolicy $policy;

    /** @var float Leader failover grace in seconds */
    private float $failoverGraceSec;

    /** @var float Slave self-fence grace in seconds */
    private float $slaveWorkGraceSec;

    /** @var PlacementRegistry Leader-side soft-state view of every placement, cluster-wide */
    private PlacementRegistry $registry;

    private ?NodeDrainControl $drains = null;
    private ?NodeDrainSource $drainSource = null;

    /** @var array<string, PlacementRecord> Agents this node currently hosts, keyed by agent id */
    private array $hosted = [];

    private PlacementAddressIndex $localDrainWorking;
    private PlacementAddressIndex $localDrainPublished;

    /** @var array<string, HostedAgentFact> Local facts that may outlive the executor's slot through a stop */
    private array $hostedFacts = [];

    /** @var array<string, HostedAgentFact> Exact starts whose writes settled during temporary isolation */
    private array $isolatedHostedFacts = [];

    /** @var WeakMap<AgentDaemonInterface, PeerPlacedAgentEntry> Mirror proof retained only by its live roster execution */
    private readonly WeakMap $executionMirrorProofs;

    /** @var array<string, HostedAgentFailure> Exact failed orders still owed to the leader */
    private array $hostedFailures = [];

    private ?PeerPlacementTopic $hostedAgentsTopic = null;

    /** @var ?Closure(): iterable<?PeerNodeSession> Transport's exact source roster at election */
    private ?Closure $hostedPlacementSources = null;

    /** @var ?Closure(PeerNodeSession): ?Closure Refusal-dependent Stop route on the observed session */
    private ?Closure $hostedRefusalRoute = null;

    /** @var ?Closure(string, string): ?NodeIdentity First-hand identity of an unconfirmed former host */
    private ?Closure $hostedPlacementIdentity = null;

    private ?HostedPlacementBasis $hostedPlacement = null;

    /** @var array<string, PlacementId> Exclusive local admissions made while this process held the preceding authority */
    private array $previousLocalAdmissions = [];

    private ?int $previousHostedTerm = null;

    private bool $buildingHostedPlacement = false;

    /** @var array<string, array<int, true>> Local executions that still protect the published address */
    private array $hostedStops = [];

    /** @var array<string, array{PeerNodeSession, Closure(): void}> Snapshot continuations held by local stops, by recipient */
    private array $hostedSnapshotWaits = [];

    /** @var array<string, array{PlacementId, PeerRequestReply}> First status still owed by a local placement */
    private array $localPlaceReplies = [];

    /** @var bool True while this node holds leadership and owns the placement view */
    private bool $isLeader = false;

    /**
     * Failover deadline per orphaned agent id awaiting re-placement, with the node it was armed
     * for: by the time it elapses the agent may sit on another node, and only the armed node
     * tells the leader whether that deadline still speaks about where the agent is. A placement
     * the leader sends over the mesh calls it off at once ({@see callOffFailoverOf()}).
     *
     * @var array<string, PlacementFailover>
     */
    private array $failoverDeadlines = [];

    /** @var array<int, true> Unplaced records still being published by a degradation */
    private array $publishingFailoverRefusals = [];

    /**
     * When each node this node sees offline went away, by node id: kept on every node, not only
     * on the leader, because a node that wins a term has to know which of its neighbours left
     * less than a failover grace ago.
     *
     * @var array<string, PlacementDeparture>
     */
    private array $offlineDepartures = [];

    /** @var array<string, PlacementRecord> New explicit demand waiting for stop-ack; null node lets policy choose */
    private array $afterStopTargets = [];

    /** @var array<string, PlacementStop> Remote stop obligations, keyed by agent */
    private array $peerStops = [];
    private int $peerStopSendSequence = 0;

    private bool $hostedStopRejoin = false;

    /** @var array<string, array<string, PlacementStop>> Current Stop duties by host and agent address */
    private array $hostedStopDuties = [];

    /** @var array<string, HostedStopRejoin> Current exact session and its issuance cutoff by peer */
    private array $hostedStopSessions = [];

    /** @var array<string, array<string, HostedCleanupStop>> Last cleanup command for each stray address and host */
    private array $cleanupStops = [];

    /** Last sequence issued locally or discovered on a surviving order. */
    private int $placementSequence = 0;

    /**
     * @var array<string, array{
     *     host: string, target: string, placing: bool, returning: ?string, stopping: ?PlacementId, order: ?PlacementId,
     *     direct: bool, assignment: ?PlacementId, rejoin: ?RestartPlacementRejoin, intent: PlacementRestartIntent
     * }> Pending POLICY moves, with separate orders for the old stop and the replacement; the intent of a planned one names its caller.
     *     A planned move whose start elsewhere failed keeps why in `returning` while it puts the agent back on `host`, and in
     *     `stopping` the failed order whose stop it waits for first
     */
    private array $restartsElsewhere = [];

    /** @var array<string, DrainRestartSearch> Destination work owed by accepted drain stops */
    private array $drainRestartSearches = [];

    /** @var array<string, DrainStopReplay> Addressed Stop rechecks ready for the guarded drain phase */
    private array $drainStopReplays = [];

    /** @var array<string, DrainStopReplay> Rechecks waiting for a source's drain timer */
    private array $waitingDrainStopReplays = [];

    /** @var array<string, array<int, true>> In-place restarts sent to the agent's remote host and still unanswered, by agent id */
    private array $forwardedRestarts = [];
    private int $forwardedRestartSequence = 0;

    /** @var array<string, array{?PlacementId, ?Closure(?string, ?string): void}> POLICY orders retained across their old stop report */
    private array $restartsInPlace = [];

    /** @var array<string, string> Hosting node id per agent id, as the leader last published it; empty on the leader */
    private array $placementView = [];

    /** @var array<string, array{PlacementAsk, string}> Address hints from exact accepted asks */
    private array $placementHints = [];

    /** @var array<string, WeakReference<LocalPlacementAnswers>> Positive answers tracked while local holds observe the address */
    private array $localPlacementAnswers = [];

    /** Exact accepted ordinary requests, keyed by address and request identity. */
    private readonly PlacementProofMap $placementVerdictEffects;

    /** Current FIFO request at each address. */
    private readonly PlacementProofMap $signalRecoveryAsks;

    private readonly PlacementVerdictOrders $acceptedSignalOrders;

    /** @var array<string, array{PlacementAsk, string, PlacementId}> Remote starts announced to a local recovery request */
    private array $signalStartHints = [];

    /** @var ?array{Closure, PlacementVerdictBasis} IPC proof lent to the synchronous sink of this exact ordinary guard */
    private ?array $signalRecoveryVerdictSlot = null;

    /** @var WeakReference<self> Shared by proofs for this placement's lifetime */
    private readonly WeakReference $verdictOwner;

    /** @var ?int Registry revision this leader last published; null before its first complete publication */
    private ?int $publishedViewRevision = null;

    /** @var int Consensus term of this node's current leader-owned registry */
    private int $leaderTerm = 0;

    /** @var int Term-local offset keeping a restarted leader above its own previously accepted revision */
    private int $snapshotRevisionOffset = 0;

    /** @var ?PlacementSnapshot Last complete original or confirmed mirror, retained across leadership loss */
    private ?PlacementSnapshot $retainedSnapshot = null;

    /** @var ?PlacementSnapshot Last complete view accepted from a confirmed leader */
    private ?PlacementSnapshot $acceptedPlacementSnapshot = null;

    /** @var array<string, PlacementRecord> Per-agent records from the accepted complete view */
    private array $acceptedPlacementRecords = [];

    /** @var array<string, PlacementRecovery|WeakReference<PlacementRecovery>> Local replays and any remaining holds after proof */
    private array $placementRecoveries = [];

    private ?PeerPlacementTopic $placementViewTopic = null;

    /** @var ?Closure(string): ?PeerNodeSession Resolves only the independently recognized publisher */
    private ?Closure $placementViewSource = null;

    private ?PeerNodeSession $acceptedViewSource = null;
    private ?int $acceptedViewVersion = null;
    private ?PlacementView $confirmedViewHistory = null;
    private ?PlacementView $publishedOriginal = null;
    private bool $placementViewRoutesDirty = false;
    private ?PlacementSnapshot $capturedHostedRecovery = null;

    /**
     * Leader whose placement authority this node follows for its hosted agents. Null on a leader
     * or after that authority is fenced, released, or lost with quorum. Losing its peer session
     * arms the self-fence.
     *
     * @var ?string
     */
    private ?string $placingLeaderId = null;

    /** Last authority that took over the hosted set, retained while fenced. */
    private ?int $placingAuthorityTerm = null;

    /** Node that held the last term, including while the local self-fence is armed. */
    private ?string $placingAuthorityNodeId = null;

    /** Highest authority term explicitly released by the placing leader. */
    private ?int $releasedAuthorityTerm = null;

    /**
     * @var ?float Self-fence deadline (monotonic seconds) after the placing leader was lost, released this
     * node or the quorum was, or null when not isolated
     */
    private ?float $selfFenceDeadline = null;

    /** @var ?string Why the armed self-fence was armed, as its firing line names it; null when none is armed */
    private ?string $selfFenceCause = null;

    /** Local ask suppression and expiry metadata; contains no shared placement or waiting payload. */
    private ?PlacementAsks $placementAsks = null;

    /** Local notification order shared by delayed hold visits and the pauses they can lift. */
    private int $placementFactSequence = 0;

    private int $globalPlacementFact = 0;

    private bool $observingUploads = false;

    private ?UploadWorkerAssignment $uploadAssignment = null;

    /** @var ?Closure(?string): void Address fact, or newly available placement basis for unresolved demand */
    private ?Closure $holdWake = null;

    /** @var ?Closure(?string, ?PeerNodeSession): void Socket master's independent page mirror source */
    private ?Closure $pageMirrorWake = null;

    /** @var ?Closure(string): ?PeerNodeSession Exact current hosted topic source for a node */
    private ?Closure $pageMirrorSource = null;

    private int $pageMirrorAuthorityEpoch = 0;
    private ?int $acceptedPageMirrorViewFloor = null;

    /** @var ?Closure(string, bool=, bool=): void Updates hold and IPC owners with the address, due flag and direct error disposition */
    private ?Closure $retryWake = null;

    /** @var ?Closure(string): bool Confirmed signals still depending on this address's placement */
    private ?Closure $awaitsPeerPlacement = null;

    /**
     * @var array<string, array<int, array{int, PeerRequestReply}|PlacementAsk>> Remote answers by handle, with slot zero for local demand
     */
    private array $placementVerdictWaiters = [];

    /** @var array<int, PlacementCancellation> Detached peer waiters still subject to their own session withdrawal */
    private array $cancelingPlacementWaiters = [];

    /** @var array<string, array<int, true>> Waiters whose positive verdict needs a live reservation after a rollback */
    private array $rollbackPlacementWaiters = [];

    /**
     * The last failed placement attempt of each agent, by agent id (HIL-447): one per agent,
     * replaced by its next failure and dropped by an accepted attempt, a start or a re-adoption,
     * an explicit stop, and a change of leadership. Inheritance restores waiting diagnoses from
     * the winning snapshot. This map serves inspection and negative request verdicts.
     *
     * @var array<string, PlacementRefusalSnapshot>
     */
    private array $lastPlacementRefusals = [];

    /** @var array<string, float> Leader-local retry deadlines in round-robin order, derived from the registry */
    private array $retryAt = [];

    /** @var array<string, string> Event that made a waiting record eligible */
    private array $retryTriggers = [];

    /** @var int Last observed release of a live registry reservation */
    private int $capacityReleaseRevision = 0;

    /** @var array<string, PlacementTimer> Drain deadlines still owed a native handle */
    private array $drainRegistrations = [];

    /** @var ?float Supplied tick time for all work inside that pass; null outside a tick */
    private ?float $tickNow = null;

    private ?EventLoop $eventLoop = null;

    private ?ReadyWork $placementWork = null;

    private int $bindingGeneration = 0;

    private bool $placementReady = true;

    private bool $dispatching = false;

    private ?int $dispatchBinding = null;

    /** @var array<int, array<string, PlacementTimer>> Native waits, indexed by duty and exact address */
    private array $timers = [];

    /** @var array<int, array<string, PlacementTimer>> Fired waits awaiting their placement duty */
    private array $readyTimers = [];

    /** @var array<string, array{PlacementTimer, PlacementSelection}> Final registration attempt for the original waiting placement */
    private array $retryRegistrations = [];

    /** @var WeakMap<PlacementRecord, PlacementTimer> Last exhausted registration until this record requests another Retry */
    private readonly WeakMap $retiredRetries;

    /** @var WeakMap<PlacementRecord, array{int, int}> Release revision and wake boundary already considered by a rejoin diagnosis */
    private readonly WeakMap $rejoinReleaseRevisions;

    /** @var array<string, int> Changed registry keys and original admission order */
    private array $dirtyAgents = [];

    /** @var array<string, true|PlacementSelection> Pending negative results, with the exact basis when a final Retry was retired */
    private array $pendingPlacementDiagnoses = [];

    private int $dirtySequence = 0;

    /** Last dirty address owed by the pending view after its addressed work ran. */
    private ?int $viewDirtyThrough = null;

    /** @var array<string, true> Previously indexed keys awaiting reset reconciliation */
    private array $resetAgents = [];

    /** @var array<string, true> Current indexed registry keys */
    private array $indexedAgents = [];

    /** @var array<string, true> Current waiting records eligible for capacity release */
    private array $unplacedAgents = [];

    private bool $registryIndexed = false;

    /** @var ?float Latest actual capacity fact awaiting its own finite cohort */
    private ?float $capacityWakeAt = null;

    private string $capacityWakeTrigger = self::RETRY_CAPACITY_RELEASED;

    private int $capacityPrepareThrough = 0;

    private ?float $capacityFollowupAt = null;

    private string $capacityFollowupTrigger = self::RETRY_CAPACITY_RELEASED;

    private int $capacityFollowupThrough = 0;

    /** @var array<string, true> Original capacity cohort; later facts cannot reset its prefix */
    private array $capacityCohort = [];

    private float $capacityCohortAt = 0.0;

    private string $capacityCohortTrigger = self::RETRY_CAPACITY_RELEASED;

    /** @var int Local authority decisions, including synchronous loss and takeover */
    private int $authorityGeneration = 0;

    private int $placementAttemptSequence = 0;

    /** @var array<string, int> Exact in-flight placement/stop incarnations across synchronous ports */
    private array $placementAttempts = [];

    /** @var array<string, PendingPeerPlacement> Admission and rollback facts while the remote order is current */
    private array $pendingPeerPlacements = [];

    /** @var array<string, array{PlacementRecord, ?PlacementRecord, awaitsReport?: true}> Restored order, diagnosis and pending report */
    private array $restoredPeerPlacements = [];

    /** @var array<string, int> Last issued sequence at each host departure still awaiting reconciliation */
    private array $rollbackRejoinWatermarks = [];

    private int $stopSequence = 0;

    /**
     * @var array<string, array{
     *     pending: array<int, true>,
     *     facts: list<Closure(): void>,
     *     received?: array<string, ReceivedPlacementStop>
     * }>
     */
    private array $localStops = [];

    /** @var array<string, ReceivedPlacementStop> Most recent accepted Stop at this address in the current authority */
    private array $receivedStops = [];

    private ?WeakReference $observedLeadership = null;

    private ?int $observedTerm = null;

    private ?string $observedLeaderId = null;

    private readonly PeerCleanup $peerCleanup;
    private readonly bool $ownsPeerCleanup;

    /**
     * @param string $selfNodeId Id of the node this coordinator runs on
     * @param PlacementMesh $mesh Outbound port to reach nodes and read capabilities
     * @param PlacementExecutor $executor Local port to launch and stop agents on this node
     * @param ?PlacementObserver $observer Degradation seam; a no-op observer when null
     * @param int $failoverGraceMs Leader failover grace in ms
     * @param int $slaveWorkGraceMs Slave self-fence grace in ms
     * @param ?PlacementPolicy $policy Node-selection policy; the best-fit policy when null
     * @param ?PlacementRestartSink $restartSink Master restart callback; inert when null
     * @param ?PeerCleanup $peerCleanup Shared peer server release queue, or null for a standalone placement
     */
    public function __construct(
        string $selfNodeId,
        PlacementMesh $mesh,
        PlacementExecutor $executor,
        ?PlacementObserver $observer = null,
        int $failoverGraceMs = self::DEFAULT_FAILOVER_GRACE_MS,
        int $slaveWorkGraceMs = self::DEFAULT_SLAVE_WORK_GRACE_MS,
        ?PlacementPolicy $policy = null,
        ?PlacementRestartSink $restartSink = null,
        ?PeerCleanup $peerCleanup = null,
    ) {
        $this->ownsPeerCleanup = $peerCleanup === null;
        $this->peerCleanup = $peerCleanup ?? new PeerCleanup();
        $this->verdictOwner = WeakReference::create($this);
        $this->placementVerdictEffects = new PlacementProofMap();
        $this->retiredRetries = new WeakMap();
        $this->rejoinReleaseRevisions = new WeakMap();
        $this->executionMirrorProofs = new WeakMap();
        $this->signalRecoveryAsks = new PlacementProofMap();
        $this->acceptedSignalOrders = new PlacementVerdictOrders($this->peerCleanup);
        $this->selfNodeId = $selfNodeId;
        $this->mesh = $mesh;
        $this->executor = $executor;
        $this->observer = $observer ?? new NullPlacementObserver();
        $this->restartSink = $restartSink ?? new NullPlacementRestartSink();
        $this->failoverGraceSec = $failoverGraceMs / TimeConstants::MS_PER_SECOND;
        $this->slaveWorkGraceSec = $slaveWorkGraceMs / TimeConstants::MS_PER_SECOND;
        $this->policy = $policy ?? new BestFitPlacementPolicy();
        $this->localDrainWorking = new PlacementAddressIndex($this->peerCleanup);
        $this->localDrainPublished = new PlacementAddressIndex($this->peerCleanup);
        $this->registry = new PlacementRegistry(function (?string $agentId, ?PlacementRecord $released = null): void {
            $this->noteRegistryChanged($agentId);
            // Returning moves would otherwise wake one another on the same temporary destination slot.
            if ($released?->nodeId !== null && $this->drains !== null && !isset($this->restartsElsewhere[$released->agentId()]['intent']->drain)
                && $this->mesh->nodePlacementReading($released->nodeId) === NodePlacementReading::Open) {
                $this->drains->destinationChanged($released->nodeId);
            }
            if ($agentId !== null) {
                $this->drains?->changed($agentId);
                $this->updatePlacementRecovery($agentId, $this->registry->get($agentId));
                $this->pageMirrorWake?->__invoke($agentId, null);
            }
            $this->holdWake?->__invoke($agentId);
        }, fn (string $nodeId): bool => $this->drains === null || $this->mesh->nodePlacementReading($nodeId) === NodePlacementReading::Open,
            $this->peerCleanup);
    }

    /**
     * Binds process-private timers to the peer's existing base, retaining every original due.
     * Callbacks record readiness only; effects remain in the guarded placement phase.
     *
     * @param EventLoop $loop Existing master event loop
     * @throws EventLoopException When an original placement deadline cannot be armed
     */
    public function attachEventLoop(EventLoop $loop): void
    {
        if ($this->eventLoop === $loop) {
            return;
        }
        $this->detachEventLoop();
        $this->eventLoop = $loop;
        if ($this->ownsPeerCleanup) {
            $this->peerCleanup->bind($loop);
        }
        $owner = WeakReference::create($this);
        $generation = $this->bindingGeneration;
        $this->placementWork = $loop->createReadyWork(static function () use ($owner, $generation): void {
            $placement = $owner->get();
            if ($placement !== null && $placement->bindingGeneration === $generation) {
                $placement->placementReady = true;
            }
        });
        if (!$this->registryIndexed) {
            $this->registryIndexed = true;
            foreach ($this->registry->all() as $record) {
                $this->dirtyAgents[$record->agentId()] ??= ++$this->dirtySequence;
            }
        }
        foreach ($this->timers as $duty => $timers) {
            foreach ($timers as $key => $timer) {
                if ($this->bindingGeneration !== $generation) {
                    return;
                }
                $this->registerTimer(PlacementDuty::from($duty), (string)$key, $timer);
                if ($duty === PlacementDuty::Retry->value && isset($this->pendingPlacementDiagnoses[$key])) {
                    $this->queuePlacementDiagnosis((string)$key);
                }
            }
        }
        $this->markPlacementReady();
    }

    /** Releases native handles and queued notifications, retaining domain waits and ready facts. */
    public function detachEventLoop(): void
    {
        ++$this->bindingGeneration;
        $this->viewDirtyThrough = null;
        $this->hostedPlacement?->resetViewWait();
        $this->retryRegistrations = [];
        $this->drainRegistrations = [];
        foreach ($this->timers as $timers) {
            foreach ($timers as $timer) {
                $timer->handle?->close();
                $timer->handle = null;
            }
        }
        $this->placementWork?->close();
        $this->placementWork = null;
        if ($this->ownsPeerCleanup) {
            $this->peerCleanup->bind(null);
        }
        $this->eventLoop = null;
    }

    /** @return bool Runnable facts or due work */
    public function hasReadyWork(): bool
    {
        return $this->eventLoop !== null && ($this->placementReady || $this->hasRunnableTimers());
    }

    /**
     * @throws EnvException When early-view authority cannot be read
     * @throws PeerTransportException When snapshot metadata is invalid
     * @throws InvalidFormatException When a tracked completion address is invalid
     * @throws EventLoopException When a placement or restart deadline cannot be armed or canceled
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws RtCollectionNotReadableException When the restart reply cannot read the runtime roster
     * @throws RandomException When admitting a peer stop request or closing its writer encounters an entropy refusal
     */
    public function dispatchReady(): void
    {
        if ($this->dispatching || !$this->hasReadyWork()) {
            return;
        }
        $this->dispatching = true;
        $this->dispatchBinding = $this->bindingGeneration;
        $this->placementReady = false;
        $this->placementWork?->cancel();
        $previousNow = $this->tickNow;
        $this->tickNow = $this->placementTime();
        try {
            $this->advancePlacement($this->tickNow, true);
        } finally {
            $this->tickNow = $previousNow;
            $this->dispatching = false;
            $this->dispatchBinding = null;
            if ($this->dirtyAgents !== [] || $this->resetAgents !== [] || $this->capacityCohort !== []
                || $this->capacityWakeAt !== null || $this->hasRunnableTimers()) {
                $this->markPlacementReady();
            }
        }
    }

    /**
     * Reconciles the view's independent authority, without requiring a browser
     * recovery consumer or claiming its epoch callback. The peer calls this before guarded work
     * and the master must do so before a later native wait.
     * @throws EnvException When the current cluster leadership configuration cannot be read
     */
    public function reconcileAuthority(): void
    {
        $this->drains?->reconcile($this->isLeader ? $this->leaderTerm : null);
        if ($this->placementViewTopic === null) {
            return;
        }
        $leadership = Hilos::$cluster?->leadership();
        $term = $leadership instanceof LeadershipTerm ? $leadership->term() : null;
        $leaderId = $leadership?->leaderId();
        if ($this->observedLeadership?->get() !== $leadership || $this->observedTerm !== $term
            || $this->observedLeaderId !== $leaderId) {
            $changedAuthority = $this->observedTerm !== $term || $this->observedLeaderId !== $leaderId;
            $this->observedLeadership = $leadership !== null ? WeakReference::create($leadership) : null;
            $this->observedTerm = $term;
            $this->observedLeaderId = $leaderId;
            $this->markPlacementReady();
            if ($changedAuthority && $this->isLeader) {
                ++$this->pageMirrorAuthorityEpoch;
                $this->pageMirrorWake?->__invoke(null, null);
            }
            if ($this->placementViewTopic !== null && $changedAuthority && !$this->isLeader
                && ($this->acceptedPlacementSnapshot?->term !== $term || $this->acceptedPlacementSnapshot?->leaderNodeId !== $leaderId)) {
                $this->captureHostedRecovery();
            }
        }
    }

    /**
     * A new membership leader or term can confirm an early view and unblock held requests.
     * @throws EnvException When the cluster leadership configuration cannot be read
     */
    public function onMembershipLeadershipChanged(): void
    {
        $this->reconcileAuthority();
        $this->holdWake?->__invoke(null);
    }

    /**
     * @param ?string $agentId Address at notification, absent for a fact affecting every placement wait
     * @return int Order captured before dispatch queues either of its hold walks
     */
    public function captureOnDemandFact(?string $agentId): int
    {
        $fact = ++$this->placementFactSequence;
        if ($this->observingUploads && ($agentId === null || $agentId === HilosAgentType::HILOS_UPLOADS)) {
            $this->refreshUploadAssignment();
        }
        if ($agentId === null) {
            $this->globalPlacementFact = $fact;
        } elseif (($pause = $this->placementAsks?->pauseOf($agentId)) !== null) {
            $pause->addressedFact = $fact;
        }
        return $fact;
    }

    /** @return ?UploadWorkerAssignment Continuous worker confirmation observed by this master's upload ledger */
    public function uploadWorkerAssignment(): ?UploadWorkerAssignment
    {
        if (!$this->observingUploads) {
            $this->observingUploads = true;
            $this->refreshUploadAssignment();
        }
        return $this->uploadAssignment;
    }

    /** Sample the upload address on the placement fact itself, including transitions within one dispatch pass. */
    private function refreshUploadAssignment(): void
    {
        $agent = HilosAgentType::HILOS_UPLOADS;
        $entry = Hilos::appClass()::AGENTS[$agent] ?? null;
        $order = null;
        if ($entry !== null && AgentRegistry::scope($entry) === AgentScope::NODE) {
            $node = $this->selfNodeId;
            $leader = null;
            $term = null;
        } elseif ($entry !== null && AgentRegistry::placement($entry) === AgentPlacement::LEADER) {
            try {
                [$leader, $term] = $this->onDemandAuthority();
            } catch (EnvException $failure) {
                Logger::warning('Cannot confirm upload leadership: ' . $failure->getMessage());
                $leader = null;
            }
            $node = $leader;
        } else {
            $record = $this->confirmedPlacementRecord($agent);
            $node = $record?->nodeId;
            $order = $record?->placementId;
            if ($record?->state !== PlacementState::Started || !$record->workerStarted || $order === null
                || $node !== $this->hostingNode($agent)) {
                $node = null;
            }
            $leader = $this->isLeader ? $this->selfNodeId : $this->acceptedPlacementSnapshot?->leaderNodeId;
            $term = $this->isLeader ? $this->leaderTerm : $this->acceptedPlacementSnapshot?->term;
            $localOrder = $this->confirmedLocalWorkerOrder($agent);
            if ($localOrder !== null && ($node !== $this->selfNodeId || !$localOrder->equals($order))) {
                // This worker confirmed its start before the leader's complete view reached this node.
                $node = $this->selfNodeId;
                $order = $localOrder;
                $leader = $order->leaderNodeId;
                $term = $order->term;
            }
        }
        if ($node === null) {
            $this->uploadAssignment = null;
            return;
        }
        $previous = $this->uploadAssignment;
        if ($previous === null || $previous->nodeId !== $node || $previous->leader !== $leader || $previous->term !== $term
            || ($order === null ? $previous->order !== null : !$order->equals($previous->order))) {
            $this->uploadAssignment = new UploadWorkerAssignment($node, $node === $this->selfNodeId, $order, $leader, $term);
        }
    }

    /** @return int Most recent common placement fact, including one received while the IPC wait set was detached */
    public function globalPlacementFact(): int
    {
        return $this->globalPlacementFact;
    }

    /** @param ?Closure(?string): void $wake Local hold owner, null to detach */
    public function setHoldWake(?Closure $wake): void
    {
        $this->holdWake = $wake;
    }

    /** @param Closure(?string): void $wake Exact departing binding; a replacement stays installed */
    public function removeHoldWake(Closure $wake): void
    {
        if ($this->holdWake === $wake) {
            $this->holdWake = null;
        }
    }

    /** @param Closure(?string, ?PeerNodeSession): void $wake Exact socket-master source reader */
    public function setPageMirrorWake(Closure $wake): void
    {
        $this->pageMirrorWake = $wake;
    }

    /** @param Closure(?string, ?PeerNodeSession): void $wake Departing binding */
    public function removePageMirrorWake(Closure $wake): void
    {
        if ($this->pageMirrorWake === $wake) {
            $this->pageMirrorWake = null;
        }
    }

    /**
     * @param ?Closure(string, bool=, bool=): void $wake Local retry owner; a direct caller can also receive its registration error
     * @param ?Closure(string): bool $awaitsPeerPlacement Whether an unsent ask must hand off a peer wait
     */
    public function setRetryWake(?Closure $wake, ?Closure $awaitsPeerPlacement = null): void
    {
        $this->retryWake = $wake;
        $this->awaitsPeerPlacement = $awaitsPeerPlacement;
    }

    /** @param Closure(string): void $wake Exact retry binding being retired */
    public function removeRetryWake(Closure $wake): void
    {
        if ($this->retryWake === $wake) {
            $this->retryWake = null;
            $this->awaitsPeerPlacement = null;
        }
    }

    /**
     * @param string $agentId Unresolved address
     * @return ?float Monotonic retry deadline, present only during a follower's pause
     */
    public function onDemandRetryAt(string $agentId): ?float
    {
        return $this->onDemandPause($agentId)?->at;
    }

    /**
     * @param string $agentId Unresolved address
     * @param bool $dueOnly Whether the discovery can already consume the pause
     * @return ?PlacementPause Current follower pause in this coordinator's clock
     */
    public function onDemandPause(string $agentId, bool $dueOnly = false): ?PlacementPause
    {
        $pause = $this->isLeader ? null : $this->placementAsks?->pauseOf($agentId);
        return $dueOnly && $pause !== null && $this->placementTime() < $pause->at ? null : $pause;
    }

    /**
     * @param string $agentId Unresolved address whose demand will be renewed
     * @param ?int $fact Original notification visited by a deferred walk, absent for a synchronous fact
     * @return bool Whether discovery should attempt a fresh request
     * @throws EnvException When the cluster-enabled flag value is invalid
     */
    public function invalidateOnDemandAsk(string $agentId, ?int $fact = null): bool
    {
        [$leaderId, $term] = $this->onDemandAuthority();
        $scope = $this->signalRecoveryAsks->get($agentId);
        if ($scope !== null && $scope->generation === $this->authorityGeneration
            && $scope->request->leaderNodeId === $leaderId && $scope->request->authorityTerm === $term) {
            // A discovery cue cannot replace the IPC head's exact ask or preempt its accepted refusal.
            return false;
        }
        if (!$this->placementAsks?->matchesAuthority($agentId, $leaderId, $term)
            && ($fact === null || !$this->placementAsks?->pausedSinceFact($agentId, $fact))) {
            $paused = $this->onDemandRetryAt($agentId) !== null;
            $this->forgetOnDemandAsk($agentId);
            if ($paused) {
                $this->retryWake?->__invoke($agentId);
            }
        }
        return true;
    }

    /** @param string $agentId Address whose pending demand and IPC recovery scope are being cleared */
    private function forgetOnDemandAsk(string $agentId): void
    {
        $this->placementAsks?->forget($agentId);
        $this->signalRecoveryAsks->set($agentId, null);
        unset($this->signalStartHints[$agentId]);
    }

    /**
     * Returns the leader-side placement view for inspection.
     *
     * @return PlacementRegistry Placement registry
     */
    public function registry(): PlacementRegistry
    {
        return $this->registry;
    }

    /**
     * @param NodeDrainControl $control Term-local work, serviced after ordinary placement
     * @param NodeDrainSource $source Owner of the local process record
     */
    public function bindNodeDrain(NodeDrainControl $control, NodeDrainSource $source): void
    {
        $this->drains = $control;
        $this->drainSource = $source;
        $control->reconcile($this->isLeader ? $this->leaderTerm : null);
    }

    /** Queue the existing guarded placement phase. */
    public function wakeDrain(): void
    {
        $this->markPlacementReady();
    }

    /**
     * @param string $nodeId Blocked source with a temporary obstacle
     * @throws EventLoopException When the native poll or another registration fails
     */
    public function waitForDrain(string $nodeId): void
    {
        if (!isset($this->timers[PlacementDuty::Drain->value][$nodeId])) {
            $this->armTimer(PlacementDuty::Drain, $nodeId, $this->placementTime() + self::PLACEMENT_RETRY_INTERVAL_SEC);
        }
    }

    /** @param ?string $nodeId Retiring source, or null when the leader loses authority */
    public function cancelDrainWait(?string $nodeId = null): void
    {
        if ($nodeId === null) {
            $this->clearTimers(PlacementDuty::Drain);
        } else {
            $this->cancelTimer(PlacementDuty::Drain, $nodeId);
        }
    }

    /**
     * @param string $nodeId Node in the initial membership walk
     * @return ?list<string> Advertised tags used to recognize a subsequent change
     */
    public function drainDestinationTags(string $nodeId): ?array
    {
        return $this->mesh->nodeCapabilities($nodeId);
    }

    /**
     * @param string $target Node offering room to the established drains
     * @return Generator<int, null, void, ?array{PlacementCandidate, DrainPlacementFit}> Addressed candidate and its read basis
     * @throws HilosException When a held agent's placement profile cannot be built
     * @throws LogicException When a declared cost is invalid
     */
    public function drainDestinationOffer(string $target): Generator
    {
        do {
            yield;
            $revision = $this->registry->reservationRevision($target);
            if ($this->mesh->nodePlacementReading($target) !== NodePlacementReading::Open
                || ($tags = $this->mesh->nodeCapabilities($target)) === null) {
                return null;
            }
            $live = yield from $this->walkPlacementReservations(null, [$target => true], drain: true);
            $records = $live[$target] ?? [];
            unset($live[$target]);
            try {
                yield;
                $candidate = yield from $this->walkPlacementCandidate($target, $tags, $records);
                $fit = new DrainPlacementFit($target, $tags, $revision);
            } finally {
                $this->retireDrainArray($records);
            }
        } while (!$this->drainFitIsCurrent($fit));
        return [$candidate, $fit];
    }

    /**
     * @param NodeDrainEntry $entry Address still running on its source
     * @param PlacementCandidate $candidate Capacity found for the node offering room
     * @param DrainPlacementFit $fit Facts behind the offer
     * @return bool Whether this offer fits the address under the ordinary placement gate
     * @throws HilosException When the agent's placement profile cannot be built
     * @throws LogicException When a declared cost is invalid
     */
    public function acceptsDrainOffer(NodeDrainEntry $entry, PlacementCandidate $candidate, DrainPlacementFit $fit): bool
    {
        return $candidate->accepts(
            $this->executor->requiredCapabilities($entry->agentType, $entry->agentIndex),
            $this->placementCost($entry->agentType, $entry->agentIndex),
        ) && $this->drainFitIsCurrent($fit);
    }

    /**
     * @param NodeDrainEntry $entry Address still running on its source
     * @param array<string, true> $excluded Nodes tried before a confirmed return
     * @param iterable<string> $nodeIds Known membership bounded at the start of this check, in registry order
     * @return Generator<int, null, void, bool> Portioned reservation, membership and fit checks
     * @throws HilosException When an agent's placement profile cannot be built
     * @throws LogicException When a declared cost is invalid
     * @throws ClusterDisabledException When the cluster registry is disabled
     * @throws ClusterConfigurationException When node configuration is invalid
     * @throws EnvException When a cluster setting cannot be read
     */
    public function checkDrainDestinations(NodeDrainEntry $entry, array $excluded, iterable $nodeIds): Generator
    {
        yield;
        $required = $this->executor->requiredCapabilities($entry->agentType, $entry->agentIndex);
        $cost = $this->placementCost($entry->agentType, $entry->agentIndex);
        $reservationCut = $this->registry->reservationRevision();
        $live = yield from $this->walkPlacementReservations($entry->agentId(), drain: true);
        $records = $candidates = [];
        try {
            $bestFit = $this->policy instanceof BestFitPlacementPolicy;
            $members = Hilos::$cluster->registry();
            foreach ($nodeIds as $nodeId) {
                if ($nodeId !== $entry->nodeId && !isset($excluded[$nodeId]) && ($tags = $this->mesh->nodeCapabilities($nodeId)) !== null) {
                    $revision = $this->registry->reservationRevision($nodeId);
                    $membership = $members->placementVersion($nodeId);
                    $records = $live[$nodeId] ?? [];
                    unset($live[$nodeId]);
                    $candidate = yield from $this->walkPlacementCandidate($nodeId, $tags, $records);
                    $this->retireDrainArray($records);
                    if ($bestFit) {
                        yield;
                        if ($revision > $reservationCut || $revision !== $this->registry->reservationRevision($nodeId)
                            || $membership !== $members->placementVersion($nodeId)) {
                            $offer = yield from $this->drainDestinationOffer($nodeId);
                            if ($offer !== null && $offer[0]->accepts($required, $cost)) {
                                return true;
                            }
                        } elseif ($candidate->accepts($required, $cost)
                            && $this->mesh->nodePlacementReading($nodeId) === NodePlacementReading::Open) {
                            return true;
                        }
                    } else {
                        $candidates[$nodeId] = $candidate;
                    }
                }
                yield;
            }
            if ($bestFit) {
                return false;
            }
            // A project policy receives the complete candidate map in ordinary placement order.
            return $this->policy->selectNode($required, $cost, $candidates) !== null;
        } finally {
            $this->retireDrainArray($records);
            $this->retireDrainArray($candidates);
            $this->retireDrainReservations($live);
        }
    }

    /**
     * Reads current placement refusals for a drain address from the online candidates left after excluding
     * the source and the already tried nodes supplied by its pass (HIL-2785).
     *
     * The ordinary placement gate measures current eligibility. The last failed attempt stays recorded as it was.
     *
     * @param NodeDrainEntry $entry Address still running on its source
     * @param array<string, true> $excluded Nodes tried before a confirmed return
     * @return ?list<PlacementRefusal> Refusals by node id, one `no_online_nodes` refusal when no candidate remains,
     *     an empty list when at least one candidate passes the checks, or null when the refusals cannot be computed
     */
    public function drainDestinationRefusals(NodeDrainEntry $entry, array $excluded): ?array
    {
        if ($entry->nodeId === null) {
            return null;
        }

        try {
            return $this->collectPlacementRefusals(
                $entry->agentType,
                $entry->agentIndex,
                $this->executor->requiredCapabilities($entry->agentType, $entry->agentIndex),
                $this->placementCost($entry->agentType, $entry->agentIndex),
                $entry->nodeId,
                $excluded,
            );
        } catch (LogicException|HilosException) {
            return null;
        }
    }

    /**
     * @param NodeDrainEntry $entry Source order whose first destination is being chosen
     * @param array<string, true> $excluded Nodes tried before a confirmed return
     * @return ?DrainPlacementSearch Bounded selection for the built-in policy
     * @throws ClusterDisabledException When the cluster registry is disabled
     * @throws ClusterConfigurationException When node configuration is invalid
     * @throws EnvException When a cluster setting cannot be read
     * @throws AgentDaemonCreationFailedException When a placement profile cannot be built
     * @throws HilosException When a project factory fails while building a profile
     * @throws LogicException When a declared cost is invalid
     */
    public function selectDrainDestination(NodeDrainEntry $entry, array $excluded): ?DrainPlacementSearch
    {
        return $this->policy instanceof BestFitPlacementPolicy
            ? $this->drainPlacementSearch($entry->agentType, $entry->agentIndex, $entry->nodeId, $excluded) : null;
    }

    /**
     * @param string $agentType Address being placed
     * @param ?string $agentIndex Indexed instance, if any
     * @param string $source Source excluded from the move
     * @param array<string, true> $excluded Targets excluded from this move
     * @param bool $diagnose Whether the fallback owes ordinary placement a no-fit diagnosis
     * @param ?string $namedTarget First destination rechecked after the old stop settled
     * @param bool $returning Whether to prepare the narrow return gate for the source alone
     * @return DrainPlacementSearch Walk with a freshness check independent of its binding
     * @throws ClusterDisabledException When the cluster registry is disabled
     * @throws ClusterConfigurationException When node configuration is invalid
     * @throws EnvException When a cluster setting cannot be read
     */
    private function drainPlacementSearch(
        string $agentType,
        ?string $agentIndex,
        string $source,
        array $excluded,
        bool $diagnose = false,
        ?string $namedTarget = null,
        bool $returning = false,
    ): DrainPlacementSearch {
        $members = Hilos::$cluster->registry();
        $excluded[$source] = true;
        $revision = function () use ($members, $namedTarget, $excluded, $returning): int {
            if ($namedTarget !== null) {
                return ($returning ? 0 : $members->placementVersion($namedTarget)) + $this->registry->reservationRevision($namedTarget);
            }
            $current = $members->placementVersion() + $this->registry->reservationChanges();
            foreach ($excluded as $nodeId => $unused) {
                $current -= $members->placementVersion((string)$nodeId) + $this->registry->reservationChanges((string)$nodeId);
            }
            return $current;
        };
        $steps = $this->walkDrainPlacement(
            $this->policy, $agentType, $agentIndex, $source, $excluded, $members, $revision, $diagnose, $namedTarget, $returning,
        );
        return new DrainPlacementSearch($steps, $revision, fn (DrainPlacementChoice $choice): bool =>
            ($choice->fit === null || $this->drainFitIsCurrent($choice->fit))
            && ($choice->returnFit === null || $this->drainFitIsCurrent($choice->returnFit)));
    }

    /**
     * @param BestFitPlacementPolicy $policy Built-in ranking shared with ordinary placement
     * @param string $agentType Address being placed
     * @param ?string $agentIndex Indexed instance, if any
     * @param string $source Source excluded from selection
     * @param array<string, true> $excluded Destinations excluded from this move, including the source
     * @param ClusterRegistry $members Owner of the online roster and advertisements
     * @param Closure(): int $revision Current revision of related placement facts
     * @param bool $diagnose Whether to collect the ordinary no-fit diagnosis
     * @param ?string $namedTarget First destination rechecked after Stop, if any
     * @param bool $returning Whether to prepare the narrow return gate for the source alone
     * @return Generator<int, ?DrainPlacementChoice> Decision keyed by revision, with one paid step before each visit
     * @throws HilosException When an agent's placement profile cannot be built
     * @throws LogicException When a declared cost is invalid
     */
    private function walkDrainPlacement(
        BestFitPlacementPolicy $policy,
        string $agentType,
        ?string $agentIndex,
        string $source,
        array $excluded,
        ClusterRegistry $members,
        Closure $revision,
        bool $diagnose,
        ?string $namedTarget,
        bool $returning,
    ): Generator {
        yield;
        $required = $this->executor->requiredCapabilities($agentType, $agentIndex);
        $cost = $this->placementCost($agentType, $agentIndex);
        $agentId = $this->agentId($agentType, $agentIndex);
        if ($returning) {
            while (true) {
                $basis = $revision();
                $fit = yield from $this->walkDrainReturn($agentId, $source);
                yield $basis => new DrainPlacementChoice(null, returnFit: $fit);
            }
        }

        $candidates = $ids = $order = $offsets = $winners = $refusals = $nextIds = $lexical = $orderedRefusals = [];
        $force = null;
        try {
            while (true) {
                $basis = $revision();
                $nextIds = [];
                $dirty = count($order);
                $orderChanged = false;
                foreach ($namedTarget === null ? $members->knownNodeIds() : [$namedTarget] as $nodeId) {
                    yield;
                    if (isset($excluded[$nodeId])) {
                        continue;
                    }
                    $membership = $members->placementVersion($nodeId);
                    $reservation = $this->registry->reservationRevision($nodeId);
                    $old = $candidates[$nodeId] ?? null;
                    if ($nodeId === $force || $old === null || $old['membership'] !== $membership || $old['reservation'] !== $reservation) {
                        $tags = $this->mesh->nodeCapabilities($nodeId);
                        $candidate = $tags === null ? null : yield from $this->walkDrainCandidate($agentId, $nodeId, $tags);
                        $candidates[$nodeId] = [
                            'membership' => $membership, 'reservation' => $reservation, 'tags' => $tags, 'candidate' => $candidate,
                        ];
                        $dirty = min($dirty, $offsets[$nodeId] ?? $dirty);
                    }
                    if ($candidates[$nodeId]['candidate'] !== null) {
                        // Match array_keys() on the ordinary candidate map, including numeric keys.
                        $key = array_key_first([$nodeId => true]);
                        $orderChanged = $orderChanged || ($ids[count($nextIds)] ?? null) !== $key;
                        $nextIds[] = $key;
                    }
                }
                $force = null;
                if ($orderChanged || count($ids) !== count($nextIds)) {
                    $this->retireDrainArray($ids);
                    $this->retireDrainArray($order);
                    $this->retireDrainArray($offsets);
                    $this->retireDrainArray($winners);
                    $this->retireDrainArray($refusals);
                    $ids = $nextIds;
                    $offsets = $winners = $refusals = [];
                    $order = yield from new PlacementNodeOrder($ids, retire: $this->retireDrainArray(...))->prepare();
                    $dirty = 0;
                } else {
                    $this->retireDrainArray($nextIds);
                }
                $nextIds = [];

                $chosen = $winners[$dirty - 1] ?? null;
                for ($i = $dirty, $count = count($order); $i < $count; ++$i) {
                    yield;
                    $id = $ids[$order[$i]];
                    $offsets[$id] = $i;
                    $candidate = $candidates[$id]['candidate'];
                    $refusal = $candidate->refusal($required, $cost);
                    if ($refusal === null) {
                        $chosen = $policy->prefer($candidate, $chosen, $cost);
                    }
                    $refusals[$id] = $refusal;
                    $winners[$i] = $chosen;
                }
                if ($chosen !== null) {
                    ['reservation' => $reservation, 'tags' => $tags] = $candidates[$chosen->nodeId];
                    $fit = new DrainPlacementFit($chosen->nodeId, $tags, $reservation);
                    yield $basis => new DrainPlacementChoice($fit);
                    if (!$this->drainFitIsCurrent($fit)) {
                        $force = $fit->nodeId;
                    }
                    continue;
                }
                if (!$diagnose) {
                    yield $basis => new DrainPlacementChoice(null);
                    continue;
                }
                $orderedRefusals = [];
                $lexical = yield from new PlacementNodeOrder($ids, lexical: true, retire: $this->retireDrainArray(...))->prepare();
                foreach ($lexical as $position) {
                    yield;
                    $orderedRefusals[] = $refusals[$ids[$position]];
                }
                $this->retireDrainArray($lexical);
                $returnFit = yield from $this->walkDrainReturn($agentId, $source);
                $failure = $this->placementFitRefusal(
                    $agentType, $agentIndex, $orderedRefusals === [] ? [PlacementRefusal::noOnlineNodes()] : $orderedRefusals,
                );
                $orderedRefusals = [];
                yield $basis => new DrainPlacementChoice(null, $failure, $returnFit);
            }
        } finally {
            $this->retireDrainArray($orderedRefusals);
            $this->retireDrainArray($nextIds);
            $this->retireDrainArray($lexical);
            $this->retireDrainArray($candidates);
            $this->retireDrainArray($ids);
            $this->retireDrainArray($order);
            $this->retireDrainArray($offsets);
            $this->retireDrainArray($winners);
            $this->retireDrainArray($refusals);
        }
    }

    /**
     * @param string $agentId Address whose own reservation is excluded
     * @param string $nodeId Candidate whose reservation set is read
     * @param list<string> $tags Current advertised tags and capacities
     * @param bool $returns Whether the exact source may receive its returning work despite the block
     * @return Generator<int, null, void, PlacementCandidate> Candidate after charging each live reservation
     * @throws HilosException When a held agent's placement profile cannot be built
     * @throws LogicException When a declared cost is invalid
     */
    private function walkDrainCandidate(string $agentId, string $nodeId, array $tags, bool $returns = false): Generator
    {
        $held = $records = $positions = $order = [];
        try {
            $insertionOrder = true;
            $last = null;
            foreach ($this->registry->walk($nodeId) as $record) {
                yield;
                if ($record === null || $record->agentId() === $agentId) {
                    continue;
                }
                $position = $this->registry->position($record->agentId());
                if ($position === null) {
                    continue;
                }
                $insertionOrder = $insertionOrder && ($last === null || $last < $position);
                $last = $position;
                $positions[] = $position;
                $records[] = $record;
            }
            $count = count($records);
            if (!$insertionOrder) {
                // A reservation that changed hosts keeps its original order in the ordinary registry.
                $order = yield from new PlacementNodeOrder($positions, retire: $this->retireDrainArray(...))->prepare();
            }
            for ($i = 0; $i < $count; ++$i) {
                yield;
                $index = $order[$i] ?? $i;
                $this->addPlacementCost($held, $records[$index]);
                unset($records[$index]);
            }
        } finally {
            $this->retireDrainArray($positions);
            $this->retireDrainArray($records);
            $this->retireDrainArray($order);
        }
        return new PlacementCandidate(
            $nodeId, NodeCapacities::fromTags($tags), $held, $count, $this->isLeader && $nodeId === $this->selfNodeId,
            $returns ? NodePlacementReading::Open : $this->mesh->nodePlacementReading($nodeId),
        );
    }

    /**
     * @param string $agentId Address whose own reservation is excluded
     * @param string $source Source eligible for the narrow return
     * @return Generator<int, null, void, DrainPlacementFit> Candidate retaining the facts for the return gate
     * @throws HilosException When a held agent's placement profile cannot be built
     * @throws LogicException When a declared cost is invalid
     */
    private function walkDrainReturn(string $agentId, string $source): Generator
    {
        yield;
        $tags = $this->mesh->nodeCapabilities($source);
        $reservation = $this->registry->reservationRevision($source);
        $candidate = yield from $this->walkDrainCandidate($agentId, $source, $tags ?? [], returns: true);
        return new DrainPlacementFit($source, $tags, $reservation, $candidate);
    }

    /** @param array $items Finished or abandoned walk data, released on the existing cleanup lane */
    private function retireDrainArray(array &$items): void
    {
        if ($items !== []) {
            $retired = $items;
            $items = [];
            $this->peerCleanup->discard(static function () use (&$retired): bool {
                unset($retired[array_key_first($retired)]);
                return $retired !== [];
            });
        }
    }

    /**
     * @param DrainPlacementFit $fit Destination with paid fit evidence
     * @return bool Whether it still fits without rereading other nodes or reservations
     */
    public function drainFitIsCurrent(DrainPlacementFit $fit): bool
    {
        return $this->registry->reservationRevision($fit->nodeId) === $fit->reservationRevision && $this->drainFitFactsHold($fit);
    }

    /**
     * @param DrainPlacementFit $fit Capacity evidence already checked at its reservation boundary
     * @return bool Whether the node's applicable mode and advertisement still agree
     */
    private function drainFitFactsHold(DrainPlacementFit $fit): bool
    {
        if ($fit->returnCandidate === null && $this->mesh->nodePlacementReading($fit->nodeId) !== NodePlacementReading::Open) {
            return false;
        }
        $tags = $this->mesh->nodeCapabilities($fit->nodeId);
        return $tags === $fit->tags || ($tags !== null && $fit->tags !== null
            && NodeCapacities::fromTags($tags)->sameAdvertisementAs(NodeCapacities::fromTags($fit->tags)));
    }

    /**
     * @param DrainPlacementFit $fit Fit calculated before the provisional order
     * @param int $revision Expected node revision including that provisional order
     * @return bool Whether the fit still permits admitting the exact order
     */
    private function drainFitAllowsAdmission(DrainPlacementFit $fit, int $revision): bool
    {
        return $this->drainFitFactsHold($fit) && $this->registry->reservationRevision($fit->nodeId) === $revision;
    }

    /** @return Generator<int, ?PlacementRecord> Bounded local admissions and facts retained through worker and write settlement */
    public function localDrainRecords(): Generator
    {
        $working = $this->localDrainWorking->addresses();
        $published = $this->localDrainPublished->addresses();
        $workingIndex = $this->localDrainWorking;
        return (function () use ($working, $published, $workingIndex): Generator {
            foreach ($working as $id) {
                if ($workingIndex !== $this->localDrainWorking) {
                    break;
                }
                yield $id === null ? null : ($this->hosted[$id] ?? null);
            }
            foreach ($published as $id) {
                yield $id === null ? null : ($this->hostedFacts[$id]->record ?? null);
            }
        })();
    }

    /**
     * @param NodeDrainEntry $entry Source evidence after a local observation or remote update
     * @return bool Whether any local work at this address is settled and accounted for in the remainder
     */
    public function accountsForLocalDrain(NodeDrainEntry $entry): bool
    {
        return !isset($this->hosted[$entry->agentId()]) || ($entry->state === NodeDrainEntry::REMAINING && $this->confirmsDrainOrder($entry));
    }

    /**
     * @param NodeDrainEntry $entry Source order the leader asks to move
     * @return bool Whether the executor and the published fact still agree on that worker
     */
    public function confirmsDrainOrder(NodeDrainEntry $entry): bool
    {
        $id = $entry->agentId();
        $working = $this->hosted[$id] ?? null;
        return $entry->nodeId === $this->selfNodeId && $working?->workerStarted && $working->placementId?->equals($entry->placementId)
            && ($this->hostedFacts[$id]->record ?? null) === $working && !$this->hasPendingLocalStop($id) && !isset($this->hostedStops[$id]);
    }

    /** @return bool Whether a local order or a retained publication still prevents settlement */
    public function localDrainInFlight(): bool
    {
        return $this->localStops !== [] || $this->hostedStops !== [] || $this->localPlaceReplies !== []
            || $this->isolatedHostedFacts !== [] || count($this->hosted) !== count($this->hostedFacts);
    }

    /**
     * @param string $nodeId Source whose positive hosted facts supplement the registry
     * @return Generator<int, PlacementRecord|PeerPlacedAgentEntry|null> One step per reservation or indexed address
     */
    public function drainRecords(string $nodeId): Generator
    {
        $records = $this->registry->walk();
        $basis = $this->hostedPlacement;
        $indexed = $basis?->drainAddresses($nodeId);
        return (static function () use ($records, $basis, $indexed, $nodeId): Generator {
            foreach ($records as $record) {
                yield $record?->nodeId === $nodeId && ($record->state->hostsAgent() || $record->state === PlacementState::Stopped)
                    ? $record : null;
            }
            if ($indexed !== null) {
                foreach ($indexed as $id) {
                    yield $id === null ? null : $basis->entry($id, $nodeId);
                }
            }
        })();
    }

    /**
     * @param string $nodeId Source being examined
     * @return bool Whether the leader has finished importing the source picture and inherited decisions
     */
    public function hasDrainPicture(string $nodeId): bool
    {
        $basis = $this->hostedPlacement;
        return $basis !== null && !$this->buildingHostedPlacement && $basis->recoveryWork === null
            && ($nodeId === $this->selfNodeId || $basis->picture($nodeId) !== null);
    }

    /**
     * @param string $nodeId Source node
     * @param string $agentId Address being reconciled
     * @param ?bool $awaitsCleanup Result of the built-in drain's cleanup check, absent for the ordinary path
     * @return bool Whether the address still owes placement evidence
     */
    public function drainOrderPending(string $nodeId, string $agentId, ?bool $awaitsCleanup = null): bool
    {
        $basis = $this->hostedPlacement;
        $record = $this->registry->get($agentId);
        return $basis === null || $basis->hasPendingAddressEvidence($nodeId, $agentId)
            || ($record?->nodeId !== null && $record->nodeId !== $nodeId && $basis->hasPendingAddressEvidence($record->nodeId, $agentId))
            || ($record?->state->hostsAgent() && !$this->hasLiveHostedPlacement($record, requireFact: true))
            || $basis->source($nodeId, $agentId)?->holdsHostedFact($agentId)
            || $this->hasUnfinishedOperation($basis, $agentId, $awaitsCleanup);
    }

    /**
     * @internal
     * @param string $agentId Address whose earlier cleanup Stops may hold a move
     * @param ?DrainHostedProof $proof Exact pass's previously examined cleanup evidence
     * @param int $budget Steps left in the drain portion
     * @param Closure(): bool $bound Whether the guarded pass still owns its binding
     * @return ?DrainHostedProof Current cleanup check, absent if there are no duties to walk
     */
    public function advanceDrainCleanup(string $agentId, ?DrainHostedProof $proof, int &$budget, Closure $bound): ?DrainHostedProof
    {
        $basis = $this->hostedPlacement;
        if ($basis === null || !$this->policy instanceof BestFitPlacementPolicy || !isset($this->cleanupStops[$agentId])) {
            return null;
        }
        $proof ??= $basis->beginDrainCleanup($agentId);
        if ($proof === null) {
            return null;
        }
        if ($proof->blocked !== null) {
            $proof->dirty[$proof->blocked] = true;
            $proof->blocked = null;
        }
        while ($budget > 0 && !$proof->isClear() && $bound() && $this->hostedPlacement === $basis) {
            --$budget;
            $nodeId = $proof->nextHost();
            $stop = $nodeId === null ? null : ($this->cleanupStops[$agentId][$nodeId] ?? null);
            if ($stop !== null && $this->strayCopyHolds($basis, $agentId, $nodeId, $stop)) {
                $proof->blocked = $nodeId;
                break;
            }
        }
        return $proof;
    }

    /**
     * @internal
     * @param string $agentId Address about to continue its drain
     * @param ?DrainHostedProof $proof Cleanup evidence already checked by the guarded pass
     * @return ?bool Whether cleanup still holds this built-in drain, absent for a project policy
     */
    public function drainAwaitsCleanup(string $agentId, ?DrainHostedProof $proof): ?bool
    {
        return $this->policy instanceof BestFitPlacementPolicy
            ? isset($this->cleanupStops[$agentId]) && $proof?->isClear() !== true : null;
    }

    /**
     * @param NodeDrainEntry $moving Exact source order still outstanding in the source record
     * @param ?bool $awaitsCleanup Result of the built-in drain's cleanup check, absent for the ordinary path
     * @return ?NodeDrainEntry Next conditional update, absent while the order or its successor is uncertain
     * @throws InvalidArgumentException When the resolved evidence is inconsistent
     */
    public function drainResolution(NodeDrainEntry $moving, ?bool $awaitsCleanup = null): ?NodeDrainEntry
    {
        $id = $moving->agentId();
        $source = $moving->nodeId;
        $previous = $moving->placementId;
        $record = $this->registry->get($id);
        if ($moving->state !== NodeDrainEntry::MOVING || $record?->placementId === null
            || !$this->hasDrainPicture($source) || $this->drainOrderPending($source, $id, $awaitsCleanup)
            || (!$previous->equals($record->placementId) && !$previous->precedes($record->placementId))) {
            return null;
        }
        $host = $record->nodeId;
        $order = $record->placementId;
        $copies = count($this->hostedPlacement->sources($id)) + (int)isset($this->hostedFacts[$id]);
        if ($copies !== ($record->state->hostsAgent() ? 1 : 0)) {
            return null;
        }
        if ($record->state === PlacementState::Stopped && $host === null) {
            return new NodeDrainEntry($moving->agentType, $moving->agentIndex, $order, NodeDrainEntry::WITHDRAWN, null, NodeDrainEntry::CANCELED);
        }
        if ($record->state === PlacementState::Refused) {
            return new NodeDrainEntry($moving->agentType, $moving->agentIndex, $previous, NodeDrainEntry::REMAINING, null, NodeDrainEntry::REFUSED);
        }
        if ($this->isWaiting($record) && isset($this->retryAt[$id])) {
            return new NodeDrainEntry($moving->agentType, $moving->agentIndex, $previous, NodeDrainEntry::REMAINING, null, NodeDrainEntry::WAITING);
        }
        if ($host === null || !$this->hasConfirmedState($id, $awaitsCleanup) || !$order->equals($this->confirmedWorkerOrder($id, $host))) {
            return null;
        }
        if ($previous->equals($order)) {
            return $host === $source ? $moving : null;
        }
        return $host === $source
            ? new NodeDrainEntry($moving->agentType, $moving->agentIndex, $order, NodeDrainEntry::REMAINING, $host, NodeDrainEntry::RETURNED)
            : new NodeDrainEntry($moving->agentType, $moving->agentIndex, $order, NodeDrainEntry::MOVED, $host);
    }

    /**
     * Reads the latest complete original or the retained copy used for recovery.
     *
     * @return ?PlacementSnapshot Complete registry, or null while no complete snapshot can be offered
     * @throws PeerTransportException When the leader's snapshot metadata is invalid
     */
    public function placementSnapshot(): ?PlacementSnapshot
    {
        if (!$this->isLeader || $this->hostedPlacement !== null) {
            return $this->retainedSnapshot;
        }
        if ($this->publishingFailoverRefusals !== []) {
            return null;
        }

        return new PlacementSnapshot(
            $this->selfNodeId,
            $this->leaderTerm,
            $this->registry->revision() + $this->snapshotRevisionOffset,
            $this->registry->all(),
        );
    }

    /**
     * Returns the last failed placement attempt of every agent that has one, for inspection
     * (HIL-447).
     *
     * The leader's own diagnosis: a node that does not lead answers an empty list, whatever it
     * may have noted while it ran a placement itself.
     *
     * @return list<PlacementRefusalSnapshot> Snapshots ordered by agent id
     */
    public function placementRefusals(): array
    {
        if (!$this->isLeader) {
            return [];
        }

        $snapshots = $this->lastPlacementRefusals;
        ksort($snapshots, SORT_STRING);

        return array_values($snapshots);
    }

    /**
     * Returns the placed agents this node itself holds, for inspection (HIL-2785).
     *
     * An agent whose slot the executor has already given up stays listed as stopping, under its last
     * published record, until the hosted fact is withdrawn.
     *
     * @return list<HostedAgentSnapshot> Snapshots ordered by agent id
     */
    public function hostedAgents(): array
    {
        $snapshots = [];
        foreach ($this->hostedFacts as $agentId => $fact) {
            $snapshots[$agentId] = new HostedAgentSnapshot($fact->record, true);
        }
        foreach ($this->hosted as $agentId => $record) {
            $snapshots[$agentId] = new HostedAgentSnapshot(
                $record, $this->hasPendingLocalStop($agentId) || isset($this->hostedStops[$agentId]),
            );
        }
        ksort($snapshots, SORT_STRING);

        return array_values($snapshots);
    }

    /**
     * Returns the moves to another node that have not ended yet, for inspection (HIL-2785).
     *
     * Whoever asked for it: a node drain, a restart elsewhere, or a placement that names another node,
     * the last one only until its old copy is stopped.
     *
     * @return ?list<PlacementMoveSnapshot> Snapshots ordered by agent id, or null on a node that does not lead
     */
    public function pendingMoves(): ?array
    {
        if (!$this->isLeader) {
            return null;
        }

        $snapshots = [];
        foreach ($this->restartsElsewhere as $agentId => $move) {
            $address = AgentId::fromId($agentId);
            $snapshots[$agentId] = new PlacementMoveSnapshot($address->type, $address->index, $move['host'], $move['target'], match (true) {
                $move['returning'] !== null => PlacementMoveStage::Returning,
                !$move['placing'] => PlacementMoveStage::Stopping,
                $move['assignment'] === null => PlacementMoveStage::Choosing,
                default => PlacementMoveStage::Starting,
            }, $move['returning']);
        }
        ksort($snapshots, SORT_STRING);

        return array_values($snapshots);
    }

    /**
     * @return ?string Leader identified by consensus on a master or membership on a slave
     * @throws EnvException When cluster mode cannot be read
     */
    public function knownLeaderId(): ?string
    {
        return Hilos::$cluster?->leadership()->leaderId();
    }

    /**
     * Answers where an agent runs, so the signal router can forward cross-node or refuse.
     *
     * The answer is derived from the agent's own declaration ({@see AgentScope} and
     * {@see AgentPlacement}, HIL-667) rather than guessed from whether a placement record
     * happens to exist, because the absence of a record means something different in each cell:
     *
     * - {@see AgentScope::NODE} — a replica runs on every node, so it always runs here, and no
     *   record is expected for it at all;
     * - {@see AgentScope::CLUSTER} + {@see AgentPlacement::LEADER} — it runs wherever leadership
     *   sits, which the placement view never carries because a leader-hosted singleton does not
     *   start through placement. Masters read consensus and slaves read membership. Before
     *   a leader is known the answer is unknown;
     * - {@see AgentScope::CLUSTER} + {@see AgentPlacement::POLICY} — the placement view answers,
     *   and a view with no entry for it is the honest "nobody has placed it, or nobody has told
     *   me yet".
     *
     * The leader reads the view it owns, every other node the copy that leader publishes to it
     * (HIL-668); {@see hostingNode()} is where the two are reconciled.
     *
     * @param string $agentType Agent type to look up
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @return AgentLocation Location of that agent as this node currently knows it
     * @throws EnvException When the cluster-enabled flag value is invalid
     */
    public function locate(string $agentType, ?string $agentIndex): AgentLocation
    {
        $registryEntry = Hilos::appClass()::AGENTS[$agentType] ?? null;
        if (AgentRegistry::scope($registryEntry) === AgentScope::NODE) {
            return AgentLocation::here();
        }

        if (AgentRegistry::placement($registryEntry) === AgentPlacement::LEADER) {
            return $this->locationOfNode($this->knownLeaderId());
        }

        return $this->locationOfNode($this->hostingNode($this->agentId($agentType, $agentIndex)));
    }

    /**
     * Places an agent of the given type on a named node: the permanent remote-placement
     * primitive.
     *
     * Passes the target node through the hard gate (its placement mode, required capability tags,
     * a declared capacity, free room for the agent's cost) first and rejects before anything is sent
     * when it does not fit. A placement at this node runs the local start path synchronously; any other node id sends a place frame
     * and records the placement as pending until the node's status reply lands. To let the
     * policy choose the node instead of naming one, use {@see placeAgentOnBestNode()}.
     *
     * A refusal of the gate is kept as the agent's last refusal. New work gets an Unplaced
     * record with no host; a move the target refused leaves its live record as it was (HIL-447). An
     * accepted attempt drops the last refusal and calls off the failover the agent's loss armed;
     * one the mesh could not carry is a failure of its own.
     * Named intent waits for its address to be reconciled with available hosting facts and history.
     *
     * A planned move that has stopped its source and has no order out yet gives the agent up to the
     * named node. Its caller hears so after this placement has been issued, held or refused.
     *
     * @param string $agentType Agent type to launch
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param string $nodeId Id of the node to place the agent on
     * @param ?AgentStartSink $immediateStartSink Synchronous reports for this call only; deferred reports use the registered sink
     * @param ?Closure(Throwable, bool, ?PlacementSelection=): void $onAttemptFailure Failure disposition and exact diagnosis when available
     * @throws PlacementCapabilityException When the node is not confirmed open, lacks a required tag, declares no capacity or has no room
     * @throws LogicException When the agent, or one already placed, declares a negative cost or the reserved slot
     * @throws AgentDaemonCreationFailedException When a local placement's daemon cannot be built
     * @throws NoSuitableWorkerException When a local placement has no worker to host it
     * @throws AgentNotLinkedToWorkerException When a local placement did not link to a worker
     * @throws EventLoopException When the native placement registration or a synchronous port fails
     * @throws HilosException Whatever the project's agent-daemon factory raises
     * @throws RandomException When admitting a peer stop request or closing its writer encounters an entropy refusal
     */
    public function placeAgentOnNode(string $agentType, ?string $agentIndex, string $nodeId, ?AgentStartSink $immediateStartSink = null,
        ?Closure $onAttemptFailure = null): void
    {
        $selection = null;
        $interrupted = null;
        if ($this->hostedPlacement !== null) {
            $agentId = $this->agentId($agentType, $agentIndex);
            $basis = $this->hostedPlacement;
            $basis->takeDemand($agentId);
            $previous = $basis->named[$agentId] ?? null;
            $pending = $this->pendingPeerPlacements[$agentId] ?? null;
            if ($previous !== null && $pending !== null && $previous->issued === $pending->order && !$pending->admitted) {
                $this->withdrawUnadmittedHostedPlace($pending, $previous);
            }
            $selection = $this->placementSelection($agentId, $this->bindingGeneration);
            $basis->named[$agentId] = $selection;
            $selection->hostedDemand = fn (): bool => ($basis->named[$agentId] ?? null) === $selection;
            $selection->resumeHostedPlacement = function () use ($agentId, $agentType, $agentIndex, $nodeId, $onAttemptFailure, $selection): void {
                $record = $this->registry->get($agentId);
                $previous = $selection->record;
                $resumesMove = $record?->nodeId !== null && $record->nodeId !== $nodeId && $record->nodeId === $previous?->nodeId
                    && ($record->placementId?->equals($previous->placementId) ?? $previous->placementId === null);
                if ($record?->state !== PlacementState::Refused
                    && ($resumesMove || !$record?->state->hostsAgent() || !$this->hasLiveHostedPlacement($record))) {
                    $this->placeAgentOnNode($agentType, $agentIndex, $nodeId, onAttemptFailure: $onAttemptFailure);
                } else {
                    unset($this->hostedPlacement->named[$agentId]);
                }
            };
            $interrupted = $this->plannedMoveWithoutOrder($agentId);
            if ($interrupted !== null) {
                unset($this->restartsElsewhere[$agentId]);
            }
        }
        try {
            $this->placeOnNamedNode($agentType, $agentIndex, $nodeId, $immediateStartSink, $onAttemptFailure, selection: $selection);
        } finally {
            if ($selection !== null && !isset($this->pendingPeerPlacements[$agentId])) {
                $this->retireNamedHostedDemand($selection);
            }
            if ($interrupted !== null) {
                $this->interruptPlannedMove($agentId, $interrupted->ended, self::PLACEMENT_SUPERSEDED_REASON);
            }
        }
    }

    /**
     * @param string $agentType Agent type to place
     * @param ?string $agentIndex Instance, absent for a singleton
     * @param string $nodeId Selected node
     * @param ?AgentStartSink $immediateStartSink Synchronous local start recipient
     * @param ?Closure(Throwable, bool, ?PlacementSelection=): void $onAttemptFailure Caller's disposition of an isolated failure
     * @param ?Throwable $sendFailure Receives the exact exception raised by this order's transport
     * @param bool $namedRestartTarget Whether refusal of admission may fall back to placement policy
     * @param ?PlacementSelection $selection Basis and result shared with the selecting caller
     * @param ?PlacementVerdictSink $immediateVerdict Local recipient while the issuing ask is still on the stack
     * @param ?PlacementId $restores Order the node stopped for a planned move that now returns the agent to it; a peer hears it in the frame
     * @param ?DrainPlacementFit $fit Fit already established by a bounded drain walk
     * @param ?DrainPlacementSearch $search Whole decision that must still hold when its winner reserves capacity
     * @throws HilosException When the agent, placement gate, transport or native registration fails
     * @throws LogicException When a resource declaration is invalid
     */
    private function placeOnNamedNode(
        string $agentType,
        ?string $agentIndex,
        string $nodeId,
        ?AgentStartSink $immediateStartSink,
        ?Closure $onAttemptFailure,
        ?Throwable &$sendFailure = null,
        bool $namedRestartTarget = false,
        ?PlacementSelection $selection = null,
        ?PlacementVerdictSink $immediateVerdict = null,
        ?PlacementId $restores = null,
        ?DrainPlacementFit $fit = null,
        ?DrainPlacementSearch $search = null,
    ): void {
        $agentId = $this->agentId($agentType, $agentIndex);
        $selection ??= $this->placementSelection($agentId);
        if (!$this->continuesPlacementSelection($selection)) {
            return;
        }
        $previous = $selection->record;
        if ($this->isRestartAssignment($previous)) {
            return;
        }
        $editingMove = false;
        if ($this->hostedPlacement !== null) {
            $move = $this->restartsElsewhere[$agentId] ?? null;
            $editingMove = $move !== null && $move['direct'] && !$move['placing'];
            $selection->resumeHostedPlacement ??= function () use ($agentType, $agentIndex, $nodeId, $selection, $namedRestartTarget): void {
                $this->placeOnNamedNode($agentType, $agentIndex, $nodeId, null, null, namedRestartTarget: $namedRestartTarget,
                    selection: $selection);
            };
        }
        if ($previous?->state === PlacementState::Stopped && $previous->nodeId !== null) {
            $this->afterStopTargets[$agentId] = new PlacementRecord($agentType, $agentIndex, $nodeId, PlacementState::Placing);
            return;
        }
        if ($fit !== null && $this->usesDrainHostedProof($selection)) {
            $selection->drainHostedTarget = $nodeId;
        }
        if (!$editingMove && $this->hostedPlacementHolds($selection)) {
            return;
        }
        if ($previous?->state === PlacementState::Stopped) {
            $selection->record = null;
            $this->registry->forget($agentId);
            if (!$this->continuesPlacementSelection($selection)) {
                return;
            }
            $previous = null;
        }
        $returns = $this->returnsPlannedMove($agentId) && $this->restartsElsewhere[$agentId]['intent'] === $selection->restart;
        try {
            if ($fit === null) {
                $this->requirePlacementFit($agentType, $agentIndex, $nodeId, $returns);
            } elseif ($fit->returnCandidate !== null) {
                if (!$returns || !$this->drainFitIsCurrent($fit)) {
                    return;
                }
                $this->requireCandidateFit($fit->returnCandidate, $agentType, $agentIndex);
            }
        } catch (PlacementCapabilityException $e) {
            if ($this->hostedPlacementHolds($selection)) {
                return;
            }
            if ($this->continuesPlacementSelection($selection)) {
                $this->recordSelectionRefusal($selection, $this->failedAttempt($agentType, $agentIndex, $e));
            }
            throw $e;
        } catch (Throwable $e) {
            $consumed = !$this->continuesPlacementSelection($selection) || $this->hostedPlacementHolds($selection);
            if (!$consumed) {
                $failure = $this->failedAttempt($agentType, $agentIndex, $e);
                if ($previous !== null && $previous->state->hostsAgent()) {
                    $this->rememberRefusal($failure);
                    $selection->noteRefusal($failure);
                } else {
                    $this->recordFailure(null, $failure, reportRetryFailure: true, attemptFailure: $e, selection: $selection);
                }
            }
            $this->finishPlacementAttemptFailure($e, $consumed, $onAttemptFailure);
            return;
        }

        if (!$this->continuesPlacementSelection($selection)) {
            return;
        }
        $managed = $this->isLeader && $previous?->placementId !== null && $previous->state->hostsAgent() && $previous->nodeId !== null;
        $move = $this->restartsElsewhere[$agentId] ?? null;
        if ($managed && $move !== null && !$move['placing']) {
            if ($move['direct'] && ($this->hostedPlacement === null || $this->ownsLocalPlacementAuthority())) {
                $this->restartsElsewhere[$agentId]['target'] = $nodeId;
            }
            return;
        }
        if ($this->hostedPlacementHolds($selection)
            || ($fit !== null && ($fit->nodeId !== $nodeId || !$this->drainFitIsCurrent($fit)))
            || $search?->isCurrent() === false) {
            return;
        }
        if ($managed && ($previous->nodeId !== $nodeId || isset($this->failoverDeadlines[$agentId]))) {
            $this->restartElsewhere($agentType, $agentIndex, $previous->nodeId, $nodeId, direct: true);
            return;
        }
        $failover = $this->timers[PlacementDuty::Failover->value][$agentId] ?? null;
        if ($nodeId === $this->selfNodeId) {
            $this->placeLocally($agentType, $agentIndex, $immediateStartSink, $onAttemptFailure, $selection, $immediateVerdict, $fit);
            if ($this->selectedHostedRecord($selection)?->nodeId === $nodeId) {
                $this->callOffFailoverOf($agentId, $nodeId, $failover);
            }
            return;
        }

        // Equivalent demand shares the unresolved order and its original rollback basis.
        if ($this->isLeader && $selection->attempt !== null && $previous?->state === PlacementState::Placing && $previous->nodeId === $nodeId
            && $previous->placementId?->leaderNodeId === $this->selfNodeId && $previous->placementId->term === $this->leaderTerm) {
            return;
        }

        $attempt = ++$this->placementAttemptSequence;
        $this->placementAttempts[$agentId] = $attempt;
        $generation = $this->authorityGeneration;
        $selection->previousHostedRecord = $previous;
        $selection->previousHostedOrder = $this->hostedPlacement?->orders[$agentId] ?? null;
        $placementId = $this->issuePlacementId();
        $order = new PlacementRecord($agentType, $agentIndex, $nodeId, PlacementState::Placing, placementId: $placementId);
        $submission = new PendingPeerPlacement($order, $previous?->state->hostsAgent() ? $previous : null, $generation, $attempt, $selection);
        $this->pendingPeerPlacements[$agentId] = $submission;
        // A synchronous reply or hosted fact must see the exact order it can settle.
        $this->trackRestartAssignment($order, $selection);
        if ($selection->continuation !== null) {
            $this->trackPlacementContinuation($selection);
        }
        $selection->noteOrder($order, $attempt);
        // The fit omits this address. Allow its own reservation to change the node's revision once.
        $admissionRevision = $previous?->nodeId === $nodeId && $previous->state->hostsAgent()
            ? $this->registry->reservationRevision($nodeId) : $this->registry->reservationRevision() + 1;
        $this->registry->put($order);
        if (!$this->isPendingPeerOrder($submission) || ($this->peerStops[$agentId] ?? null)?->matches($order)) {
            return;
        }
        $currentOrder = $selection->continuation === null
            ? $this->ownsSelectionAttempt($selection) : $this->continuesPlacementSelection($selection);
        if ($currentOrder && $this->hostedPlacementHolds($selection)) {
            $this->withdrawUnadmittedHostedPlace($submission, $selection);
            return;
        }
        if (!$currentOrder) {
            if (!$this->isPendingPeerOrder($submission)) {
                return;
            }
            unset($this->pendingPeerPlacements[$agentId]);
            if ($selection->failover !== null) {
                $this->registry->restoreUnadmittedOrder($order, $previous);
                return;
            }
            $current = $this->placementSelection($agentId, $this->bindingGeneration);
            try {
                $this->restoreDeclinedPlacement($submission, $this->unsubmittedOrderFailure($order), $current);
            } catch (PlacementRetryRegistrationException $registration) {
                if ($registration->selection->agentId === $agentId && $this->ownsRetryRegistration($registration->selection, $registration->timer)) {
                    $this->answerPlacementDiagnosis($registration->selection->record, $immediateVerdict, $registration->selection);
                }
                throw $registration;
            }
            $this->answerSelectionDiagnosis($current, $immediateVerdict);
            return;
        }
        $mayAdmit = null;
        if ($this->hostedPlacement === null) {
            $selection->restoreFailover = null;
            $selection->failover = null;
        } else {
            $mayAdmit = fn (): bool => $this->admitHostedPlace($submission, $selection, $fit, $admissionRevision);
        }
        $openingSelection = $selection;
        $handlingOutcome = false;
        if ($restores === null) {
            $selection->restart?->drain?->offered($order);
        }
        try {
            $onIssued = null;
            if ($agentId === HilosAgentType::HILOS_ANALYTICS_VISITS) {
                $recipient = ($this->placementViewSource)?->__invoke($nodeId);
                $onIssued = function () use ($recipient, $nodeId, $placementId, $generation): void {
                    if ($recipient !== null && $generation === $this->authorityGeneration
                        && ($this->placementViewSource)($nodeId) === $recipient) {
                        $this->visitPlace = new VisitPlace($placementId, $generation, $nodeId, $recipient->remoteStart, $recipient->id);
                    }
                };
            }
            $this->mesh->request($nodeId, new PeerPlaceAgentDTO($agentType, $agentIndex, $placementId, $restores),
                function (PeerRequestOutcome $outcome) use (
                    $submission, $namedRestartTarget, $selection, &$handlingOutcome, &$openingSelection,
                ): void {
                    $handlingOutcome = true;
                    $this->retireNamedHostedDemand($selection);
                    $this->onPlaceOutcome($submission, $outcome, $namedRestartTarget, $openingSelection);
                    $handlingOutcome = false;
                }, $mayAdmit, $onIssued);
        } catch (Throwable $e) {
            if ($handlingOutcome) {
                throw $e;
            }
            $sendFailure = $e;
            $consumed = !$this->ownsPendingPeerPlacement($submission, $selection);
            $fatal = $e instanceof EventLoopPollException || ($e instanceof EventLoopException && $onAttemptFailure === null);
            if (!$consumed) {
                unset($this->pendingPeerPlacements[$agentId]);
                $this->restoreDeclinedPlacement($submission, $e, $selection, registerRetry: !$fatal);
            }
            if ($fatal) {
                throw $e;
            }
            $this->finishPlacementAttemptFailure($e, $consumed, $onAttemptFailure);
            return;
        } finally {
            $openingSelection = null;
        }
        if (!$this->ownsSelectionAttempt($selection) || ($mayAdmit !== null && !$submission->admitted)) {
            return;
        }
        if ($this->selectedHostedRecord($selection) !== null) {
            $this->clearSelectionRefusal($selection);
            $this->callOffFailoverOf($agentId, $nodeId, $failover);
        }
        Logger::info("Placement requested for '{$agentId}' on node '{$nodeId}'");
    }

    /**
     * @param PendingPeerPlacement $submission Exact pending request and its rollback facts
     * @param PeerRequestOutcome $outcome Result on the submitting session
     * @param bool $namedRestartTarget Whether a declined admission may fall back to placement policy
     * @param ?PlacementSelection $selection Result holder while the submitting call is still open
     * @throws Throwable When a status, retry registration or restart completion fails
     */
    private function onPlaceOutcome(
        PendingPeerPlacement $submission,
        PeerRequestOutcome $outcome,
        bool $namedRestartTarget,
        ?PlacementSelection $selection,
    ): void {
        $order = $submission->order;
        $agentId = $order->agentId();
        // A separate status or rejoin proof can be applied before the queued outcome.
        if (!$this->isLeader || !$this->ownsPendingPeerPlacement($submission, $selection) || ($this->peerStops[$agentId] ?? null)?->matches($order)) {
            return;
        }
        unset($this->pendingPeerPlacements[$agentId]);
        $generation = $submission->generation;
        if ($this->isRestartAssignment($order)) {
            $this->restartsElsewhere[$agentId]['intent']->drain?->answered($order, $outcome);
        }

        if ($outcome->outcome === DeliveryOutcome::Done) {
            $status = $outcome->reply;
            if ($status instanceof PeerAgentStatusDTO && $status->agentType === $order->agentType && $status->agentIndex === $order->agentIndex
                && $status->authorityTerm === $this->leaderTerm && $status->answersOrder($order->placementId)
                && !($submission->hostDeparted && $status->state === PlacementState::Started)) {
                $this->applyAgentStatus($order->nodeId, $status, continuation: $selection);
            }
            return;
        }

        $handlerFailed = $outcome->reason === DeliveryRefusalReason::HandlerFailed;
        $reason = match ($outcome->outcome) {
            DeliveryOutcome::NotDelivered => "peer send refused for node '{$order->nodeId}'",
            DeliveryOutcome::Expired => "placement request expired on node '{$order->nodeId}'",
            DeliveryOutcome::Refused => match ($outcome->reason) {
                DeliveryRefusalReason::NotLeader => "placement request refused by node '{$order->nodeId}'",
                DeliveryRefusalReason::HandlerFailed => "placement handler failed on node '{$order->nodeId}'",
                default => null,
            },
            DeliveryOutcome::Unknown => null,
        };
        if ($reason === null) {
            if ($outcome->outcome === DeliveryOutcome::Unknown && $this->hostedPlacement !== null) {
                // The exact session's new picture may already have arrived before its request outcome ran.
                $this->hostedPlacement->wake($agentId);
                $this->markPlacementReady();
            }
            return;
        }

        if ($selection !== null && !$this->ownsSelectionAttempt($selection)) {
            $selection = null;
        }
        $opening = $selection !== null;
        $selection ??= $this->placementSelection($agentId);
        $intent = $this->isRestartAssignment($order) ? $this->restartsElsewhere[$agentId]['intent'] : null;
        if ($intent !== null) {
            $selection->restart = $intent;
            $this->trackPlacementContinuation($selection);
        }
        $failure = new PlacementRefusalSnapshot($order->agentType, $order->agentIndex, $reason, []);
        $portFailure = null;
        try {
            try {
                if ($handlerFailed) {
                    $this->recordFailure($order->nodeId, $failure, $order->placementId, selection: $selection);
                } else {
                    $this->restoreDeclinedPlacement($submission, $failure, $selection);
                }
            } catch (PlacementRetryRegistrationException $registration) {
                if ($opening || $registration->selection->agentId !== $agentId) {
                    throw $registration;
                }
                $this->answerRetryRegistrationFailure($agentId, $registration);
            }
        } catch (Throwable $raised) {
            $portFailure = $raised;
        }
        $failedMove = $this->restartsElsewhere[$agentId] ?? null;
        // A planned move sends this stop itself: it puts the agent back only once the stop is answered.
        $stopsForReturn = $handlerFailed && $intent?->ended !== null && $failedMove !== null && $failedMove['intent'] === $intent
            && $failedMove['returning'] === null && $failedMove['assignment'] === $order->placementId;
        if ($handlerFailed && !$stopsForReturn && $this->authorityGeneration === $generation && $this->ownsLocalPlacementAuthority()) {
            try {
                $this->revokePeerPlacement($order->agentType, $order->agentIndex, $order->nodeId, failedOrder: $order->placementId);
            } catch (Throwable $raised) {
                $portFailure ??= $raised;
            }
        }
        if ($opening && $portFailure !== null) {
            throw $portFailure;
        }
        $canPlace = $portFailure === null && $this->continuesPlacementSelection($selection);
        $waiting = $canPlace && $selection->record !== null && $this->isWaiting($selection->record);
        $move = $this->restartsElsewhere[$agentId] ?? null;
        // The rejected assignment can still owe its operator a result after the right to place moves on.
        if ($intent !== null && $move !== null && $move['intent'] === $intent && $move['assignment'] === $order->placementId
            && $this->authorityGeneration === $generation && $this->ownsLocalPlacementAuthority()) {
            if ($waiting && !$handlerFailed && $namedRestartTarget) {
                $this->placeRestartFallback($order->agentType, $order->agentIndex, $selection);
                return;
            }
            $superseded = !$handlerFailed && $portFailure === null && !$waiting;
            $restartFailure = match (true) {
                $handlerFailed, $portFailure !== null => $reason,
                $superseded => self::PLACEMENT_SUPERSEDED_REASON,
                // A planned move tells its caller what declined the order; an operator hears that nothing took the agent.
                $intent->ended !== null => $reason,
                default => 'no capable node is available',
            };
            try {
                $this->finishRestartAssignment($order, $restartFailure, $superseded, $stopsForReturn);
            } catch (Throwable $raised) {
                $portFailure ??= $raised;
            }
        }
        if ($portFailure !== null) {
            if (!$opening && $selection->diagnosis !== null && $this->ownsSelectionFacts($selection) && $this->ownsLocalPlacementAuthority()) {
                $this->queuePlacementDiagnosis($agentId, $selection);
            }
            throw $portFailure;
        }
        if (!$opening && $waiting) {
            $this->answerSelectionDiagnosis($selection);
        }
    }

    /**
     * @param PendingPeerPlacement $submission Request whose outcome or send error is being applied
     * @param ?PlacementSelection $selection Order admitted on the current stack, possibly after a completed Stop
     * @return bool Whether only this request can still change its pending order
     */
    private function ownsPendingPeerPlacement(PendingPeerPlacement $submission, ?PlacementSelection $selection = null): bool
    {
        return $this->isPendingPeerOrder($submission) && ($selection?->continuation === null
            ? $this->isCurrentPass($submission->generation) : $this->continuesPlacementSelection($selection));
    }

    /**
     * @param PendingPeerPlacement $submission Exact peer order and its authority
     * @return bool Whether the registry and pending slot still hold this order
     */
    private function isPendingPeerOrder(PendingPeerPlacement $submission): bool
    {
        $agentId = $submission->order->agentId();
        return $this->authorityGeneration === $submission->generation && ($this->placementAttempts[$agentId] ?? null) === $submission->attempt
            && ($this->pendingPeerPlacements[$agentId] ?? null) === $submission && $this->registry->get($agentId) === $submission->order;
    }

    /**
     * @param PendingPeerPlacement $submission Declined order and latest facts about its previous reservation
     * @param Throwable|PlacementRefusalSnapshot $cause Original send exception or refusal diagnosis
     * @param PlacementSelection $selection Result holder for this exact admission
     * @param bool $registerRetry Whether the calling port can still register its retry synchronously
     * @throws PlacementRetryRegistrationException When the retry cannot be armed
     * @throws EventLoopPollException When native polling fails during retry registration
     * @throws PeerTransportException When the restored placement verdict cannot be sent
     * @throws Throwable When continued demand propagates an attempt failure
     */
    private function restoreDeclinedPlacement(
        PendingPeerPlacement $submission,
        Throwable|PlacementRefusalSnapshot $cause,
        PlacementSelection $selection,
        bool $registerRetry = true,
    ): void {
        $order = $submission->order;
        $agentId = $order->agentId();
        $previous = $submission->previous;
        $decline = $cause instanceof Throwable ? $this->failedAttempt($order->agentType, $order->agentIndex, $cause) : $cause;
        $failed = new PlacementRecord($order->agentType, $order->agentIndex, $order->nodeId, PlacementState::Failed,
            $decline->reason, $decline->refusals, $order->placementId);
        $replacement = $previous?->state === PlacementState::Stopped ? null : ($previous ?? $failed);
        $restored = $previous?->state->hostsAgent() ? $previous : null;
        if ($restored?->placementId !== null) {
            $this->restoredPeerPlacements[$agentId] = [$restored, $submission->previousConfirmedIndependently ? null : $failed];
        }
        if ($restored !== null && isset($this->placementVerdictWaiters[$agentId])) {
            $this->rollbackPlacementWaiters[$agentId] = array_fill_keys(array_keys($this->placementVerdictWaiters[$agentId]), true);
        }
        $failure = $previous?->state === PlacementState::Failed
            ? new PlacementRefusalSnapshot($order->agentType, $order->agentIndex, $previous->reason, $previous->refusals)
            : $decline;
        $selection->record = $replacement;
        $this->rememberRefusal($failure);
        $selection->noteRefusal($failure);
        if ($restored !== null && isset($this->offlineDepartures[$restored->nodeId])) {
            $this->hostedPlacement?->inherit($agentId, $restored);
        }
        $this->registry->restoreUnadmittedOrder($order, $replacement, reservationLost: $restored === null && $submission->hadReservation);
        if (!$this->continuesPlacementSelection($selection)) {
            return;
        }
        if ($replacement === null) {
            $this->continueAfterIdleStop($order->agentType, $order->agentIndex, $selection);
        } elseif ($restored === null) {
            if ($registerRetry) {
                $this->recordFailure($replacement->nodeId, $failure, $replacement->placementId, reportRetryFailure: true,
                    attemptFailure: $cause instanceof Throwable ? $cause : null, selection: $selection);
            }
        } elseif ($restored->state === PlacementState::Started) {
            $this->answerPlacementAskers(
                $agentId, PeerPlacementVerdictDTO::placed($order->agentType, $order->agentIndex, $restored->nodeId),
                livePlacement: $restored, binding: $selection->binding,
            );
        }
    }

    /**
     * @param Throwable $failure Error at this attempt's selection, order or executor
     * @param bool $consumed Whether another owner already took the attempt
     * @param ?Closure(Throwable, bool, ?PlacementSelection=): void $onAttemptFailure Disposition for a recoverable on-demand attempt
     * @throws Throwable The original error for an ordinary caller, native poll failure or placement diagnosis
     */
    private function finishPlacementAttemptFailure(Throwable $failure, bool $consumed, ?Closure $onAttemptFailure): void
    {
        if ($onAttemptFailure === null || $failure instanceof EventLoopPollException || $failure instanceof PlacementRetryRegistrationException
            || (!$consumed && !$failure instanceof EventLoopException)) {
            throw $failure;
        }
        $onAttemptFailure($failure, $consumed);
    }

    /**
     * @param PlacementRecord $order Order that could not be delivered
     * @param ?PlacementRecord $previous Previous registry record
     * @param Throwable|PlacementRefusalSnapshot $cause Executor or send exception, or a declined send
     * @param PlacementSelection $selection Issuing call whose exact local order is still held
     * @param ?PlacementVerdictSink $immediateVerdict Local recipient while the issuing ask is still on the stack
     * @param ?Closure(Throwable, bool, ?PlacementSelection=): void $onAttemptFailure Reports an original error alongside an exact rebound verdict
     * @throws EventLoopException When the pending retry cannot register or native polling fails
     * @throws PeerTransportException When the order's verdict cannot be sent
     */
    private function recordUndeliveredOrder(
        PlacementRecord $order,
        ?PlacementRecord $previous,
        Throwable|PlacementRefusalSnapshot $cause,
        PlacementSelection $selection,
        ?PlacementVerdictSink $immediateVerdict,
        ?Closure $onAttemptFailure,
    ): void {
        $agentId = $order->agentId();
        $rebound = !$this->ownsSelectionAttempt($selection);
        if ($selection->continuation !== null && !$this->continuesPlacementSelection($selection)) {
            return;
        }
        $this->forgetHosted($agentId);
        $foreignFailure = $cause instanceof PlacementRetryRegistrationException && $cause->selection->agentId !== $agentId;
        if ($rebound && $selection->continuation === null) {
            // The executor's order still belongs to this authority. Its result uses the current binding.
            $selection = $this->placementSelection($agentId, $this->bindingGeneration);
        }
        $failure = $cause instanceof Throwable ? $this->failedAttempt($order->agentType, $order->agentIndex, $cause) : $cause;
        if ($previous !== null && $previous->state->hostsAgent()) {
            $selection->record = $previous;
            $this->registry->put($previous);
            if ($this->ownsPlacementSelection($selection)) {
                $this->rememberRefusal($failure);
                $selection->noteRefusal($failure);
            }
            return;
        }
        try {
            $this->recordFailure($order->nodeId, $failure, $order->placementId, reportRetryFailure: true,
                attemptFailure: $cause instanceof Throwable ? $cause : null, selection: $selection);
        } catch (PlacementRetryRegistrationException $registration) {
            if ($rebound && !$foreignFailure && $registration->selection->agentId === $agentId
                && $this->ownsRetryRegistration($registration->selection, $registration->timer) && $this->ownsPlacementSelection($selection)) {
                $this->answerPlacementDiagnosis($registration->selection->record, $immediateVerdict, $registration->selection);
                if ($registration->attemptFailure instanceof EventLoopException) {
                    if (!$registration->attemptFailure instanceof EventLoopPollException) {
                        $onAttemptFailure?->__invoke($registration->attemptFailure, true, $registration->selection);
                    }
                    throw $registration->attemptFailure;
                }
            }
            if ($cause instanceof EventLoopPollException || $foreignFailure) {
                throw $cause;
            }
            if ($rebound && $cause instanceof EventLoopException && $registration->attemptFailure === $cause
                && $registration->selection->agentId === $agentId && $selection->authority !== $this->authorityGeneration) {
                $onAttemptFailure?->__invoke($cause, true, $registration->selection);
                throw $cause;
            }
            throw $registration;
        }
        if ($rebound && !$foreignFailure) {
            $this->answerSelectionDiagnosis($selection, $immediateVerdict);
            if ($cause instanceof Throwable && !$cause instanceof EventLoopPollException) {
                $onAttemptFailure?->__invoke($cause, true, $selection);
            }
        }
    }

    /**
     * @param PlacementRecord $order Published order whose binding was retired before dispatch
     * @return PlacementRefusalSnapshot Diagnosis for the unsubmitted order
     */
    private function unsubmittedOrderFailure(PlacementRecord $order): PlacementRefusalSnapshot
    {
        return new PlacementRefusalSnapshot($order->agentType, $order->agentIndex, 'event loop changed before placement was dispatched', []);
    }

    /** @return PlacementId Unique order for this leader and term */
    private function issuePlacementId(): PlacementId
    {
        // A new process can lead the same term. Live reports and donors also advance the floor.
        $this->placementSequence = max($this->placementSequence + 1, hrtime(true));
        return new PlacementId($this->selfNodeId, $this->leaderTerm, $this->placementSequence);
    }

    /** @param ?PlacementId $placementId Order supplied by a report or snapshot */
    private function observePlacementId(?PlacementId $placementId): void
    {
        if ($placementId?->leaderNodeId === $this->selfNodeId && $placementId->term === $this->leaderTerm) {
            $this->placementSequence = max($this->placementSequence, $placementId->sequence);
        }
    }

    /**
     * Places an agent on the node the policy picks as the best fit: the automatic
     * node-selection entry (HIL-182) layered on the named-node primitive.
     *
     * Reads the agent's required tags and resource cost, asks the {@see PlacementPolicy} to
     * rank the online nodes by fit, and places on the winner via {@see placeAgentOnNode()}.
     * When no online node clears the hard gate, null is returned and one Unplaced record keeps
     * the work and its diagnosis for the leader's shared retry. A heavy worker thus lands where
     * it is the smaller share of the free capacity, a free one wherever fewest agents run.
     *
     * The leader holds this address while a possible old host remains unresolved. Explicit demand
     * for a canceled agent waits for the old host's Stop to settle. Automatic declarations leave
     * canceled records in place. A planned move held at this address starts the agent itself.
     *
     * @param string $agentType Agent type to launch
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param ?AgentStartSink $immediateStartSink Synchronous reports for this call only; deferred reports use the registered sink
     * @return ?string Chosen node id, or null when no node fits or the address is held
     * @throws PlacementCapabilityException When the chosen node no longer clears the hard gate
     * @throws LogicException When the agent, or one already placed, declares a negative cost or the reserved slot
     * @throws AgentDaemonCreationFailedException When a local placement's daemon cannot be built
     * @throws NoSuitableWorkerException When a local placement has no worker to host it
     * @throws AgentNotLinkedToWorkerException When a local placement did not link to a worker
     * @throws EventLoopException When the native placement registration or a synchronous port fails
     * @throws HilosException Whatever the project's agent-daemon factory raises
     * @throws RandomException When admitting a peer stop request or closing its writer encounters an entropy refusal
     */
    public function placeAgentOnBestNode(string $agentType, ?string $agentIndex, ?AgentStartSink $immediateStartSink = null): ?string
    {
        $agentId = $this->agentId($agentType, $agentIndex);
        $selection = $this->placementSelection($agentId);
        $record = $selection->record;
        if ($record?->state === PlacementState::Stopped && $record->nodeId !== null) {
            $this->afterStopTargets[$agentId] = new PlacementRecord($agentType, $agentIndex, null, PlacementState::Placing);
            return null;
        }
        if ($this->hostedPlacement !== null) {
            if ($record?->state->hostsAgent() && $this->hasLiveHostedPlacement($record)) {
                return $record->nodeId;
            }
            if (isset($this->hostedPlacement->named[$agentId])) {
                return null;
            }
            $selection->resumeHostedPlacement = fn () => $this->placeAgentOnBestNode($agentType, $agentIndex);
            if ($this->hostedPlacementHolds($selection)) {
                return null;
            }
        }
        if ($record?->state === PlacementState::Stopped) {
            $selection->record = null;
            $this->registry->forget($agentId);
            if (!$this->ownsPlacementSelection($selection)) {
                return null;
            }
        }
        if ($selection->record?->state === PlacementState::Refused) {
            return null;
        }

        return $this->placeOnBestFitNode($agentType, $agentIndex, immediateStartSink: $immediateStartSink, selection: $selection);
    }

    /**
     * Places an agent on the best-fit node after its hosting evidence is ready.
     *
     * The body of {@see placeAgentOnBestNode()}, also used by reconciliation after settlement:
     * a node no longer hosts a known agent, so its emptied reservation is released before choosing.
     *
     * When no node is a fit, why is kept as the agent's last refusal (HIL-447): every online
     * node's own refusal, judged on the same set and at the same cost the policy saw
     * ({@see noFittingNode()}). New work gets an Unplaced record with null nodeId; a failure before
     * choosing a host gets Failed with null nodeId. A live move keeps its working record.
     *
     * @param string $agentType Agent type to launch
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param ?AgentStartSink $immediateStartSink Synchronous reports for this call only; deferred reports use the registered sink
     * @param ?Closure(Throwable, bool, ?PlacementSelection=): void $onAttemptFailure Failure disposition and exact diagnosis when available
     * @param ?Throwable $sendFailure Receives the exception of a synchronous remote send during this selection
     * @param ?PlacementSelection $selection Basis and result retained by the continuation, including on an exception
     * @param ?PlacementVerdictSink $immediateVerdict Local recipient while the issuing ask is still on the stack
     * @param string $excludeNodeId Node the policy may not pick: the source of a planned move, or '' to exclude none
     * @return ?string Chosen node id the agent was placed on, or null when no node is a fit
     * @throws PlacementCapabilityException When the chosen node no longer clears the hard gate
     * @throws LogicException When the agent, or one already placed, declares a negative cost or the reserved slot
     * @throws AgentDaemonCreationFailedException When a local placement's daemon cannot be built
     * @throws NoSuitableWorkerException When a local placement has no worker to host it
     * @throws AgentNotLinkedToWorkerException When a local placement did not link to a worker
     * @throws EventLoopException When the native placement registration or a synchronous port fails
     * @throws HilosException Whatever the project's agent-daemon factory raises
     */
    private function placeOnBestFitNode(
        string $agentType,
        ?string $agentIndex,
        ?AgentStartSink $immediateStartSink = null,
        ?Closure $onAttemptFailure = null,
        ?Throwable &$sendFailure = null,
        ?PlacementSelection $selection = null,
        ?PlacementVerdictSink $immediateVerdict = null,
        string $excludeNodeId = '',
    ): ?string {
        $selection ??= $this->placementSelection($this->agentId($agentType, $agentIndex));
        if (!$this->continuesPlacementSelection($selection)) {
            return null;
        }
        if ($this->hostedPlacement !== null) {
            $record = $selection->record;
            if ($record?->state->hostsAgent() && $this->hasLiveHostedPlacement($record)) {
                return $record->nodeId;
            }
            $selection->resumeHostedPlacement ??= fn () => $this->placeOnBestFitNode(
                $agentType, $agentIndex, selection: $selection, excludeNodeId: $excludeNodeId,
            );
        }
        if ($this->hostedPlacementHolds($selection)) {
            return null;
        }
        try {
            $required = $this->executor->requiredCapabilities($agentType, $agentIndex);
            $cost = $this->placementCost($agentType, $agentIndex);
            $excluded = $selection->restart?->drain?->excluded ?? [];
            $target = $this->pickBestNode($agentType, $agentIndex, $required, $cost, $excludeNodeId, $excluded);
            if (!$this->continuesPlacementSelection($selection)) {
                return null;
            }
            $failure = $target === null || isset($excluded[$target])
                ? $this->noFittingNode($agentType, $agentIndex, $required, $cost, $excludeNodeId, $excluded) : null;
        } catch (Throwable $e) {
            if ($e instanceof EventLoopPollException || ($e instanceof EventLoopException && $onAttemptFailure === null)) {
                throw $e;
            }
            $consumed = !$this->continuesPlacementSelection($selection) || $this->hostedPlacementHolds($selection);
            if (!$consumed && !($selection->record?->state->hostsAgent() ?? false)) {
                $this->recordFailure(null, $this->failedAttempt($agentType, $agentIndex, $e), reportRetryFailure: true,
                    attemptFailure: $e, selection: $selection);
            }
            $this->finishPlacementAttemptFailure($e, $consumed, $onAttemptFailure);
            return null;
        }
        if ($this->hostedPlacementHolds($selection)) {
            return null;
        }
        if ($failure !== null) {
            if ($this->continuesPlacementSelection($selection)) {
                $this->recordSelectionRefusal($selection, $failure);
                if ($selection->diagnosis === $failure) {
                    $this->queuePlacementDiagnosis($selection->agentId);
                }
            }
            return null;
        }
        $this->placeOnNamedNode($agentType, $agentIndex, $target, $immediateStartSink, $onAttemptFailure, $sendFailure,
            selection: $selection, immediateVerdict: $immediateVerdict);

        return $this->hostedAgentsTopic !== null && $selection->issued === null ? null : $target;
    }

    /**
     * @param string $agentId Address being placed
     * @param ?int $binding Current binding for settling an exact order independently of its issuing pass
     * @return PlacementSelection Basis for this call and its synchronous continuation
     */
    private function placementSelection(string $agentId, ?int $binding = null): PlacementSelection
    {
        return new PlacementSelection(
            $agentId, $this->authorityGeneration, $binding ?? $this->dispatchBinding ?? $this->bindingGeneration,
            $this->placementAttempts[$agentId] ?? null,
            $this->registry->get($agentId), $this->lastPlacementRefusals[$agentId] ?? null,
        );
    }

    /**
     * @param PlacementSelection $selection Placement call checking its authority and attempt after a port
     * @return bool Whether the same attempt still owns this address
     */
    private function ownsSelectionAttempt(PlacementSelection $selection): bool
    {
        return $this->authorityGeneration === $selection->authority && $this->bindingGeneration === $selection->binding
            && ($this->placementAttempts[$selection->agentId] ?? null) === $selection->attempt;
    }

    /**
     * @param PlacementSelection $selection Placement call checking the record it read or wrote
     * @return bool Whether the call still owns the exact registry and diagnosis basis
     */
    private function ownsPlacementSelection(PlacementSelection $selection): bool
    {
        return $this->bindingGeneration === $selection->binding && $this->ownsSelectionFacts($selection);
    }

    /**
     * @param PlacementSelection $selection Facts already established for this address
     * @return bool Whether the same authority and attempt still own the record and refusal
     */
    private function ownsSelectionFacts(PlacementSelection $selection): bool
    {
        $agentId = $selection->agentId;
        return $this->authorityGeneration === $selection->authority && ($this->placementAttempts[$agentId] ?? null) === $selection->attempt
            && $this->registry->get($agentId) === $selection->record && ($this->lastPlacementRefusals[$agentId] ?? null) === $selection->refusal;
    }

    /**
     * @param PlacementSelection $diagnosis Negative decision and any Retry slot it depends on
     * @return bool Whether that decision still owns the effect
     */
    private function ownsPlacementDiagnosis(PlacementSelection $diagnosis): bool
    {
        $grace = $diagnosis->record?->state === PlacementState::Unplaced ? $diagnosis->failover : null;
        return $this->ownsPlacementSelection($diagnosis) && (!$diagnosis->checksRetry || $this->ownsDiagnosisRetry($diagnosis))
            && ($grace === null || ($this->offlineDepartures[$grace->nodeId] ?? null) === $grace->departure);
    }

    /**
     * @param PlacementSelection $diagnosis Diagnosis bound to a live or exhausted registration
     * @return bool Whether that exact logical registration still supports this verdict
     */
    private function ownsDiagnosisRetry(PlacementSelection $diagnosis): bool
    {
        return ($this->timers[PlacementDuty::Retry->value][$diagnosis->agentId] ?? null) === $diagnosis->retry
            && ($diagnosis->retry !== null || ($diagnosis->record === null ? null
                : ($this->retiredRetries[$diagnosis->record] ?? null)) === $diagnosis->retiredRetry);
    }

    /**
     * Capture the slots that can change without rewriting the placement record.
     *
     * @param PlacementSelection $selection Accepted continuation about to enter a port
     */
    private function trackPlacementContinuation(PlacementSelection $selection): void
    {
        $agentId = $selection->agentId;
        $stop = $this->peerStops[$agentId] ?? null;
        $target = $this->afterStopTargets[$agentId] ?? null;
        $move = $this->restartsElsewhere[$agentId] ?? null;
        $duty = $this->failoverDeadlines[$agentId] ?? null;
        $selection->continuation = fn (): bool => ($this->peerStops[$agentId] ?? null) === $stop
            && ($this->afterStopTargets[$agentId] ?? null) === $target
            && ($this->restartsElsewhere[$agentId] ?? null) === $move
            && ($this->failoverDeadlines[$agentId] ?? null) === $duty;
    }

    /**
     * @param PlacementSelection $selection Decision that may carry an already accepted continuation
     * @return bool Whether its exact basis may proceed, including across a loop rebind
     * @throws EventLoopException When the next departure's Failover cannot be armed
     */
    private function continuesPlacementSelection(PlacementSelection $selection): bool
    {
        if ($selection->restart?->drain?->mayContinue() === false) {
            return false;
        }
        if ($selection->continuation === null) {
            return $this->ownsPlacementSelection($selection);
        }
        if ($selection->transferredFailover || !$this->ownsSelectionFacts($selection)
            || !$this->ownsLocalPlacementAuthority() || !($selection->continuation)()) {
            return false;
        }
        $grace = $selection->failover;
        if ($grace !== null && ($departure = $this->offlineDepartures[$grace->nodeId] ?? null) !== $grace->departure) {
            if ($departure !== null) {
                $selection->restoreFailover?->__invoke($selection, $departure);
            }
            return false;
        }
        $selection->binding = $this->bindingGeneration;
        return true;
    }

    /**
     * @param PlacementSelection $selection Call that may have issued an order and received synchronous admission
     * @return ?PlacementRecord Live record of this call's order
     */
    private function selectedHostedRecord(PlacementSelection $selection): ?PlacementRecord
    {
        $issued = $selection->issued;
        $current = $this->registry->get($selection->agentId);
        if ($issued === null || !$this->ownsSelectionAttempt($selection) || $current?->nodeId !== $issued->nodeId
            || !$current->state->hostsAgent() || !$issued->placementId->equals($current->placementId)) {
            return null;
        }

        return $current;
    }

    /**
     * @param PlacementSelection $selection Admitted call whose earlier refusal can be retired
     */
    private function clearSelectionRefusal(PlacementSelection $selection): void
    {
        if (($this->lastPlacementRefusals[$selection->agentId] ?? null) === $selection->refusal) {
            unset($this->lastPlacementRefusals[$selection->agentId]);
            $selection->refusal = null;
        }
    }

    /**
     * @param PlacementSelection $selection Exact selection that still owns its basis
     * @param PlacementRefusalSnapshot $failure Fit refusal authored by that selection
     * @throws PlacementRetryRegistrationException When the retry cannot be armed
     * @throws EventLoopPollException When the native poll fails during retry registration
     */
    private function recordSelectionRefusal(PlacementSelection $selection, PlacementRefusalSnapshot $failure): void
    {
        $record = $selection->record;
        if ($record !== null && $record->state->hostsAgent()) {
            $this->rememberRefusal($failure);
            $selection->noteRefusal($failure);
        } else {
            $this->writeWaiting($record?->nodeId, PlacementState::Unplaced, $failure, selection: $selection);
        }
    }

    /**
     * Chooses where an agent would fit now without changing the placement view.
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index
     * @return ?string Best capable online node, or null
     * @throws AgentDaemonCreationFailedException When an agent's placement profile cannot be built
     * @throws HilosException When the project factory cannot describe an agent
     * @throws LogicException When an agent declares a negative cost or the reserved slot
     */
    public function bestNodeFor(string $agentType, ?string $agentIndex): ?string
    {
        return $this->pickBestNode(
            $agentType,
            $agentIndex,
            $this->executor->requiredCapabilities($agentType, $agentIndex),
            $this->placementCost($agentType, $agentIndex),
            '',
        );
    }

    /**
     * Answers whether a planned move may take the agent off its node, without changing anything.
     *
     * An obstacle of the declaration is named before one that passes, and is named on any node.
     * Everything else is the leader's to confirm. The host's long operation and the room on other
     * nodes are not in this picture, so {@see MoveObstacle::Busy} and {@see MoveObstacle::NoDestination}
     * are never this method's answer.
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index
     * @return MoveVerdict One obstacle at most, and the single-writer mark
     */
    public function moveVerdict(string $agentType, ?string $agentIndex): MoveVerdict
    {
        return $this->drainMoveVerdict($agentType, $agentIndex, null);
    }

    /**
     * @internal
     * @param string $agentType Agent type
     * @param ?string $agentIndex Indexed address, when required
     * @param ?bool $awaitsCleanup Result of the built-in drain's cleanup check, absent for the ordinary path
     * @return MoveVerdict Current obstacles to the move of the original worker
     */
    public function drainMoveVerdict(string $agentType, ?string $agentIndex, ?bool $awaitsCleanup): MoveVerdict
    {
        $registryEntry = Hilos::appClass()::AGENTS[$agentType] ?? null;
        $obstacle = match (true) {
            $registryEntry === null => MoveObstacle::StateUnknown,
            AgentRegistry::scope($registryEntry) === AgentScope::NODE => MoveObstacle::NodeDuty,
            AgentRegistry::placement($registryEntry) === AgentPlacement::LEADER => MoveObstacle::LeaderDuty,
            AgentRegistry::pinned($registryEntry) => MoveObstacle::Pinned,
            !$this->hasConfirmedState($this->agentId($agentType, $agentIndex), $awaitsCleanup) => MoveObstacle::StateUnknown,
            default => null,
        };

        return new MoveVerdict($obstacle, $this->writesCollections(AgentRegistry::workerClass($registryEntry)));
    }

    /**
     * Starts a planned move of one agent: picks a node for it, stops it on its host, then places it there.
     *
     * An obstacle starts nothing and is the whole answer. The policy picks among every node but the
     * host, by the rules of any placement, and the pick reserves nothing: a node that cannot take the
     * agent once the stop is done gives way to another pick.
     *
     * A started move has exactly one end, told to its caller after the move is forgotten, so the
     * caller may start the next one from there. The move is done only when the new host's worker
     * confirms the agent. A node that declines the order before accepting it gives way to one more
     * pick, never the host. An accepted order proven to have failed, or no node left to pick, sends
     * the agent back to its host once; a host that cannot take it leaves it to the ordinary retry.
     *
     * A remote host answers for its worker only when the stop reaches it, so an allowed verdict can
     * still be followed by {@see MoveOutcome::CalledOff}. An operator's restart, a cancellation, a
     * refused claim, a lost node and a lost term take the address over and end the move as
     * {@see MoveOutcome::Interrupted}, and so does another placement that gets there before an order
     * of the move is out. A request for the agent is no such placement: it waits for the move.
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index
     * @param Closure(MoveEnd): void $ended Told once how a started move ended; it can run before this call returns
     * @param ?NodeDrainMove $drain Source order and permissions for a drain, including any previously tried destinations
     * @param ?DrainPlacementChoice $choice Decision already paid for by a built-in drain
     * @param ?Closure(): bool $current Whether the drain's selection basis and running binding still hold
     * @return MoveVerdict Allowed when the move has started, otherwise what stands in the way
     * @throws AgentDaemonCreationFailedException When an agent's placement profile cannot be built
     * @throws HilosException When the project factory cannot describe an agent
     * @throws LogicException When an agent declares a negative cost or the reserved slot
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    public function movePlanned(
        string $agentType,
        ?string $agentIndex,
        Closure $ended,
        ?NodeDrainMove $drain = null,
        ?DrainPlacementChoice $choice = null,
        ?Closure $current = null,
    ): MoveVerdict {
        $cleanup = $drain?->cleanupCurrent;
        $verdict = $this->drainMoveVerdict($agentType, $agentIndex, $cleanup === null ? null : !$cleanup());
        if (!$verdict->isAllowed()) {
            return $verdict;
        }
        $hostNodeId = $this->registry->get($this->agentId($agentType, $agentIndex))->nodeId;
        // Asking why no node fits would overwrite the last refusal of an agent that keeps running.
        $targetNodeId = $choice !== null ? $choice->fit?->nodeId : $this->pickBestNode(
            $agentType,
            $agentIndex,
            $this->executor->requiredCapabilities($agentType, $agentIndex),
            $this->placementCost($agentType, $agentIndex),
            $hostNodeId,
            $drain?->excluded ?? [],
        );
        if ($current !== null && !$current()) {
            return new MoveVerdict(MoveObstacle::StateUnknown, $verdict->singleWriter);
        }
        if ($targetNodeId === null || isset($drain?->excluded[$targetNodeId])) {
            return new MoveVerdict(MoveObstacle::NoDestination, $verdict->singleWriter);
        }
        if ($hostNodeId === $this->selfNodeId) {
            $busyUntilMs = $this->executor->busyUntilMs($agentType, $agentIndex);
            if ($busyUntilMs !== null) {
                return new MoveVerdict(MoveObstacle::Busy, $verdict->singleWriter, $busyUntilMs);
            }
        }
        // The policy and executor can reenter placement before the stop.
        if ($drain !== null && (!$drain->mayStop() || $drain->source->nodeId !== $hostNodeId
            || !$drain->source->placementId->equals($this->confirmedWorkerOrder($this->agentId($agentType, $agentIndex), $hostNodeId))
            || !$this->hasConfirmedState($this->agentId($agentType, $agentIndex), $cleanup === null ? null : !$cleanup()))) {
            return new MoveVerdict(MoveObstacle::StateUnknown, $verdict->singleWriter);
        }
        if ($current !== null && !$current()) {
            return new MoveVerdict(MoveObstacle::StateUnknown, $verdict->singleWriter);
        }
        $this->restartElsewhere($agentType, $agentIndex, $hostNodeId, $targetNodeId, ended: $ended, drain: $drain);

        return $verdict;
    }

    /**
     * Makes sure an agent somebody just addressed is placed somewhere, on whichever node the
     * frame that addressed it happened to land (HIL-628).
     *
     * An instance agent is started by being addressed, and on a cluster the address is answered
     * before the agent exists: {@see locate()} says {@see AgentLocationKind::Unknown} and there is
     * nothing to forward to. This is what the caller does about it — the leader places the agent
     * itself, any other node asks the leader to, because the placement view is leader-owned and a
     * node that placed on its own initiative would be a second placer.
     *
     * Frames for the same address share one open request to the current leader and term.
     * A missing leader or an outcome without an applicable verdict starts the retry interval.
     * A placement fact lets a paused holder ask again immediately.
     *
     * The frame that provoked this is held by its caller until the agent is up - here, or on the
     * node the placement names - and answered by the placement verdict when nobody could host it
     * (HIL-1041); there is no clock. On the leader that verdict comes back inside this very call,
     * so the caller holds the frame before it asks.
     *
     * @param string $agentType Agent type that was addressed
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param ?PlacementVerdictSink $immediateVerdict Self answer for this call only; deferred verdicts use the registered sink
     * @param ?AgentStartSink $immediateStartSink Synchronous reports for this call only; deferred reports use the registered sink
     * @param ?PlacementId $admittedOrder Last local worker order of the IPC FIFO requesting recovery
     * @param ?Closure(Throwable, bool, ?PlacementSelection=): void $onAttemptFailure Disposition of a failure for the live caller
     * @return ?PlacementVerdictBasis Local proof for a newly sent recovery request
     * @throws EnvException When the cluster-enabled flag value is invalid
     * @throws EventLoopException When a native placement deadline cannot be armed
     */
    public function requirePlacement(
        string $agentType,
        ?string $agentIndex,
        ?PlacementVerdictSink $immediateVerdict = null,
        ?AgentStartSink $immediateStartSink = null,
        ?PlacementId $admittedOrder = null,
        ?Closure $onAttemptFailure = null,
    ): ?PlacementVerdictBasis
    {
        $agentId = $this->agentId($agentType, $agentIndex);
        if ($this->isLeader) {
            $this->signalRecoveryAsks->set($agentId, null);
            $this->rememberPlacementAsker($agentId);
            $this->placeOnDemand($agentType, $agentIndex, $immediateVerdict, $immediateStartSink,
                $onAttemptFailure ?? function (Throwable $failure, bool $consumed) use ($agentId): never {
                    if (!$consumed) {
                        $this->forgetPlacementAsker($agentId, 0);
                    }
                    throw $failure;
                });

            return null;
        }

        [$leaderId, $term] = $this->onDemandAuthority();
        $now = $this->placementTime();
        $asks = $this->placementAsks ??= new PlacementAsks();
        foreach ($asks->expire($now, self::PLACEMENT_ASK_EXPIRATIONS_PER_CALL) as $expired) {
            if ($expired !== $agentId) {
                $this->retryWake?->__invoke($expired, true);
            }
        }
        $pause = $asks->pauseOf($agentId);
        if (($pause !== null && ($now < $pause->at || $pause->awaitsPeerRefusals())) || $asks->matchesAuthority($agentId, $leaderId, $term)) {
            return null;
        }
        unset($this->placementHints[$agentId], $this->signalStartHints[$agentId]);
        $this->signalRecoveryAsks->set($agentId, null);
        if ($leaderId === null || $term === null) {
            $this->pausePlacementAsk($asks, $agentId, direct: $onAttemptFailure === null);
            Logger::info("No leader to ask for the placement of agent '{$agentId}'");

            return null;
        }

        $ask = $asks->open($agentId, $leaderId, $term,
            $this->placementView[$agentId] ?? null, $this->acceptedPlacementRecords[$agentId] ?? null);
        $recoveryBasis = $admittedOrder === null ? null : $this->bindSignalRecoveryAsk($ask, $admittedOrder);
        $handlingOutcome = false;
        try {
            $this->mesh->request($leaderId, new PeerPlacementRequestDTO($agentType, $agentIndex, $term),
                function (PeerRequestOutcome $outcome) use ($ask, $recoveryBasis, &$handlingOutcome): void {
                    $handlingOutcome = true;
                    $this->onPlacementOutcome($ask, $outcome, $recoveryBasis);
                    $handlingOutcome = false;
                });
        } catch (Throwable $failure) {
            if ($failure instanceof EventLoopPollException) {
                throw $failure;
            }
            $consumed = $this->placementAsks !== $asks || !$asks->isCurrent($ask);
            if (!$consumed) {
                $asks->forget($agentId);
                if ($this->signalRecoveryAsks->get($agentId)?->request === $ask) {
                    $this->signalRecoveryAsks->set($agentId, null);
                }
                if ($this->awaitsPeerPlacement?->__invoke($agentId)) {
                    $this->pausePlacementAsk($asks, $agentId);
                }
            }
            if ($handlingOutcome || $onAttemptFailure === null) {
                throw $failure;
            }
            $onAttemptFailure($failure, $consumed);
        }
        return $recoveryBasis;
    }

    /**
     * @param PlacementAsks $asks Current follower demand
     * @param string $agentId Address whose next attempt belongs to its retry timer
     * @param bool $direct Whether the immediate caller propagates an ordinary registration error
     */
    private function pausePlacementAsk(PlacementAsks $asks, string $agentId, bool $direct = false): void
    {
        $asks->pauseUntil($agentId, $this->placementTime() + self::PLACEMENT_ASK_INTERVAL_SEC, $this->placementFactSequence);
        $this->retryWake?->__invoke($agentId, false, $direct);
    }

    /**
     * @return array{?string, ?int} Leader and term followed for new and outstanding requests
     * @throws EnvException When the cluster-enabled flag value is invalid
     */
    private function onDemandAuthority(): array
    {
        $leadership = Hilos::$cluster?->leadership();
        $leaderId = $leadership?->leaderId();
        $term = $leaderId === null ? null : $this->commandAuthorityTerm($leadership);
        return $this->releasedAuthorityTerm !== null && $term !== null && $term <= $this->releasedAuthorityTerm
            ? [null, null] : [$leaderId, $term];
    }

    /**
     * @param PlacementAsk $ask Exact outgoing ask for the address whose IPC head requested placement
     * @param PlacementId $admittedOrder Last worker-confirmed local order of that FIFO
     * @return PlacementVerdictBasis Process-local proof retained through the answer and its guarded effects
     */
    private function bindSignalRecoveryAsk(PlacementAsk $ask, PlacementId $admittedOrder): PlacementVerdictBasis
    {
        $agentId = $ask->agentId;
        $generation = $this->authorityGeneration;
        $owner = $this->verdictOwner;
        $key = PlacementVerdictOrders::key($ask, $admittedOrder);
        $basis = new PlacementVerdictBasis(
            static function () use ($owner, $agentId, $ask, $admittedOrder, $generation, $key): bool {
                $placement = $owner->get();
                $scope = $placement?->signalRecoveryAsks->get($agentId);
                $pending = $scope?->request === $ask && !$scope->superseded;
                if ((!$pending && !$placement?->acceptedSignalOrders->contains($key))
                    || !$placement->isCurrentPass($generation) || !$placement->acceptsLeaderCommand($ask->leaderNodeId, $ask->authorityTerm)) {
                    return false;
                }
                $order = $placement->localPlacementId($agentId);
                if ($order !== null && $placement->isLocalPlacementCurrent($agentId, $order)) {
                    return false;
                }
                $host = $placement->hostingNode($agentId);
                return $host === null || ($host !== $placement->selfNodeId
                    && $placement->confirmedWorkerOrder($agentId, $host)?->precedes($admittedOrder) === true);
            },
            static function () use ($owner, $agentId, $ask, $key): void {
                $placement = $owner->get();
                $placement?->acceptedSignalOrders->remove($agentId, $key);
                if ($placement?->signalRecoveryAsks->get($agentId)?->request === $ask) {
                    $placement->signalRecoveryAsks->set($agentId, null);
                }
            },
        );
        $this->signalRecoveryAsks->set($agentId, new PlacementSignalRecoveryAsk($ask, $admittedOrder, $generation));
        return $basis;
    }

    /**
     * @param string $agentId Address whose local IPC or signal hold is waiting for placement
     * @param PlacementId $previous Last local worker of that wait
     * @return bool Whether demand already has a remote start to wait for under this authority
     */
    public function awaitsAnnouncedSignalStart(string $agentId, PlacementId $previous): bool
    {
        $hint = $this->signalStartHints[$agentId] ?? null;
        if ($hint !== null && $hint[1] === $this->hostingNode($agentId) && $previous->equals($hint[2])
            && $this->acceptsLeaderCommand($hint[0]->leaderNodeId, $hint[0]->authorityTerm)) {
            return true;
        }
        $record = $this->confirmedPlacementRecord($agentId);
        return $record?->nodeId !== null && $record->nodeId === $this->publishedRemoteHost($agentId) && $record->state->hostsAgent()
            && ($this->isLeader || ($record->placementId !== null && $previous->precedes($record->placementId)));
    }

    /**
     * @param string $agentId Address whose recovering signals need the published assignment
     * @return ?string Remote host in the placement picture under current authority
     */
    public function publishedRemoteHost(string $agentId): ?string
    {
        $node = $this->hostingNode($agentId, includeHint: false);
        return $node === $this->selfNodeId ? null : $node;
    }

    /** @param string $agentId Address whose wait ended or whose host or assignment changed */
    public function retireSignalStartWait(string $agentId): void
    {
        unset($this->signalStartHints[$agentId]);
        if (($scope = $this->signalRecoveryAsks->get($agentId)) !== null) {
            $scope->waitsForStart = false;
        }
    }

    /**
     * @param Closure(): bool $current Original guard delivered to the verdict sink
     * @return ?Closure(): bool Additional IPC scope only for an accepted recovery verdict
     */
    public function signalRecoveryVerdict(Closure $current): ?Closure
    {
        $slot = $this->signalRecoveryVerdictSlot;
        return $slot !== null && $slot[0] === $current ? $slot[1]->isCurrent(...) : null;
    }

    /**
     * Cancels the existing intent and answers its waiters before revoking a real host.
     * A Stopped tombstone survives the acknowledgement; new explicit demand waits for it.
     * Null cancels work with no addressee without sending a stop frame. A stop on this node is
     * confirmed once the stopped instance is gone and the peers answered its RT writes (HIL-2108).
     *
     * @param string $agentType Agent type to stop
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param ?string $nodeId Host to revoke, or null for work that runs nowhere
     * @throws Throwable The first error raised by the accepted cancellation's ports
     */
    public function stopAgentOnNode(string $agentType, ?string $agentIndex, ?string $nodeId): void
    {
        $agentId = $this->agentId($agentType, $agentIndex);
        $existing = $this->registry->get($agentId);
        // Repeating a cancellation cannot acknowledge a stop that is still in flight.
        if ($existing?->state === PlacementState::Stopped && $existing->nodeId !== null) {
            $nodeId = $existing->nodeId;
        }
        $cancellation = $this->detachCanceledPlacementAskers($agentId);
        $stop = $this->peerStops[$agentId] ?? null;
        $move = $this->restartsElsewhere[$agentId] ?? null;
        $inPlace = $this->restartsInPlace[$agentId] ?? null;
        $this->placementAttempts[$agentId] = ++$this->placementAttemptSequence;
        unset($this->lastPlacementRefusals[$agentId]);
        unset($this->retryAt[$agentId], $this->retryTriggers[$agentId]);
        $this->cancelTimer(PlacementDuty::Retry, $agentId);
        $this->acceptedSignalOrders->forget($agentId);
        $this->forgetOnDemandAsk($agentId);
        unset($this->afterStopTargets[$agentId]);
        $this->hostedPlacement?->takeDemand($agentId);
        if ($this->hostedPlacement !== null) {
            unset($this->hostedPlacement->named[$agentId]);
        }
        unset($this->failoverDeadlines[$agentId]);
        $this->cancelTimer(PlacementDuty::Failover, $agentId);
        unset($this->restartsElsewhere[$agentId], $this->restartsInPlace[$agentId]);

        $selection = $this->placementSelection($agentId, $this->bindingGeneration);
        $selection->checksRetry = true;
        $failure = null;
        try {
            if ($existing?->state !== PlacementState::Refused) {
                $stopped = new PlacementRecord($agentType, $agentIndex, $nodeId, PlacementState::Stopped, placementId: $existing?->placementId);
                $selection->record = $existing?->sameAs($stopped) ? $existing : $stopped;
                $this->registry->put($selection->record);
            }
            Logger::info("Placement canceled: '{$agentId}'");
        } catch (Throwable $error) {
            $failure = $error;
        }
        try {
            $this->answerCanceledPlacementAskers($selection, $cancellation, PeerPlacementVerdictDTO::notPlaced(
                $agentType, $agentIndex, PlacementState::Failed, self::PLACEMENT_CANCELED_REASON,
            ));
        } catch (Throwable $error) {
            $failure ??= $error;
        }

        try {
            if ($move !== null && !$move['direct']) {
                $this->replyToInterruptedRestart($agentType, $agentIndex, self::PLACEMENT_CANCELED_REASON, $move['intent']);
            } elseif ($inPlace !== null) {
                $this->replyToRestartFailure($agentType, $agentIndex, self::PLACEMENT_CANCELED_REASON, $inPlace[1]);
            }
        } catch (Throwable $error) {
            $failure ??= $error;
        }
        $revoked = null;
        try {
            if ($nodeId !== null && $this->ownsCancellation($selection) && ($this->peerStops[$agentId] ?? null) === $stop) {
                if ($nodeId === $this->selfNodeId) {
                    $this->revokeOnNode($agentType, $agentIndex, $nodeId, $this->localCancellationCompleted($agentId));
                } else {
                    $this->revokePeerPlacement($agentType, $agentIndex, $nodeId, revoked: $revoked);
                }
            }
        } catch (Throwable $error) {
            $failure ??= $error;
        }
        try {
            if ($revoked !== null && ($this->peerStops[$agentId] ?? null) === $revoked && $this->ownsCancellation($selection)) {
                $this->armFailover($agentId, $nodeId);
            }
        } catch (Throwable $error) {
            $failure ??= $error;
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param PlacementSelection $selection Record and attempt committed by the stop
     * @param bool $completed Whether the worker and RT barriers have already released the stop
     * @return bool Whether the exact cancellation still owns the addressed stop
     */
    private function ownsCancellation(PlacementSelection $selection, bool $completed = false): bool
    {
        $agentId = $selection->agentId;
        return $this->authorityGeneration === $selection->authority
            && ($this->placementAttempts[$agentId] ?? null) === $selection->attempt
            && $this->registry->get($agentId) === $selection->record
            && ($this->isLeader ? $this->ownsLocalPlacementAuthority()
                : ($completed ? $this->isCurrentPass($selection->authority) : $selection->binding === $this->bindingGeneration));
    }

    /**
     * Revokes a POLICY agent but retains its old record until the host confirms the stop.
     * This node, as the host, confirms once the stopped instance is gone and the peers answered
     * its RT writes (HIL-2108), the moment a peer host answers {@see onStopAgent()} in.
     * An unconfirmed remote stop remains open through rejoin or failover.
     *
     * A planned move still open at this address is over: its caller hears so once the new stop is out,
     * and an exception it raises is logged instead of failing this restart.
     * When the stop cannot be issued, the exception is the whole answer: the move never started and
     * has no end to tell.
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index
     * @param string $hostNodeId Current host
     * @param string $targetNodeId Policy's selected target
     * @param bool $direct Whether placement demand initiated the move without a restart caller
     * @param ?Closure(?string, ?string): void $reply Completion scoped to the operator's original live run
     * @param ?Closure(MoveEnd): void $ended Marks a planned move and hears its end in place of $reply
     * @param ?NodeDrainMove $drain Exact drain attempt, if this restart belongs to one
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    public function restartElsewhere(
        string $agentType,
        ?string $agentIndex,
        string $hostNodeId,
        string $targetNodeId,
        bool $direct = false,
        ?Closure $reply = null,
        ?Closure $ended = null,
        ?NodeDrainMove $drain = null,
    ): void {
        $agentId = $this->agentId($agentType, $agentIndex);
        $order = $this->registry->get($agentId);
        if ($direct && $order?->state === PlacementState::Refused) {
            return;
        }
        if ($drain !== null && ($order?->nodeId !== $hostNodeId || $order->state !== PlacementState::Started
            || !$drain->source->placementId->equals($order->placementId))) {
            if ($ended !== null) {
                $this->interruptPlannedMove($agentId, $ended, self::PLACEMENT_SUPERSEDED_REASON);
            }
            return;
        }
        $displaced = $this->restartsElsewhere[$agentId]['intent'] ?? null;
        $intent = $ended === null ? new PlacementRestartIntent($reply)
            : new PlacementRestartIntent($this->plannedMoveReply($agentId, $ended), $ended, $drain);
        $this->restartsElsewhere[$agentId] = [
            'host' => $hostNodeId, 'target' => $targetNodeId, 'placing' => false, 'returning' => null, 'stopping' => null,
            'order' => $order?->placementId, 'direct' => $direct, 'assignment' => null, 'rejoin' => null,
            'intent' => $intent,
        ];
        try {
            $this->revokeForRestart($agentType, $agentIndex, $order);
        } finally {
            if ($displaced?->ended !== null) {
                $this->interruptPlannedMove($agentId, $displaced->ended, self::PLACEMENT_SUPERSEDED_REASON);
            }
        }
    }

    /**
     * Takes the agent off the host of the restart just opened at its address.
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index
     * @param ?PlacementRecord $order Record the host has to release
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    private function revokeForRestart(string $agentType, ?string $agentIndex, ?PlacementRecord $order): void
    {
        $agentId = $this->agentId($agentType, $agentIndex);
        ['host' => $hostNodeId, 'direct' => $direct, 'intent' => $intent] = $this->restartsElsewhere[$agentId];
        if ($direct && isset($this->offlineDepartures[$hostNodeId])) {
            if ($order?->placementId !== null) {
                // A named move opened by the failover reply still uses the original isolation deadline.
                $this->armFailover($agentId, $hostNodeId);
            }
            return;
        }
        // A peer host answers with its own stopped status; this node answers for itself the same way.
        $generation = $this->authorityGeneration;
        $stopped = $hostNodeId === $this->selfNodeId
            ? function () use ($hostNodeId, $agentType, $agentIndex, $agentId, $generation, $order): void {
                if ($this->isCurrentPass($generation) && $this->registry->get($agentId) === $order) {
                    $this->completeStoppedPlacement($hostNodeId, $agentType, $agentIndex, $order);
                }
            }
            : null;
        try {
            $drain = $intent->drain;
            if ($hostNodeId === $this->selfNodeId && $drain?->cleanupCurrent !== null) {
                $admitted = false;
                $this->revokeLocalPlacement($agentType, $agentIndex, $order?->placementId, $stopped,
                    cancelRecovery: true, admitted: static function () use (&$admitted): void {
                        $admitted = true;
                    }, planned: true, mayRevoke: fn (): bool => $drain->mayStop(checkWorker: false)
                        && ($this->restartsElsewhere[$agentId]['intent'] ?? null) === $intent && $this->registry->get($agentId) === $order
                        && $drain->source->placementId->equals($this->hosted[$agentId]->placementId ?? null)
                        && $drain->source->placementId->equals($this->hostedFacts[$agentId]->record->placementId ?? null));
                if (!$admitted && ($this->restartsElsewhere[$agentId]['intent'] ?? null) === $intent) {
                    unset($this->restartsElsewhere[$agentId]);
                    try {
                        $this->placeOnDemand($agentType, $agentIndex);
                    } finally {
                        $this->endPlannedMove($agentId, $intent->ended, new MoveEnd(MoveOutcome::Interrupted,
                            reason: NodeDrainMove::DESTINATION_CHANGED));
                    }
                }
                return;
            }
            $this->revokeOnNode($agentType, $agentIndex, $hostNodeId, $stopped, planned: $intent->ended !== null,
                drain: $drain?->stopCondition);
        } catch (Throwable $failure) {
            if (!$direct && ($this->restartsElsewhere[$agentId]['intent'] ?? null) === $intent) {
                unset($this->restartsElsewhere[$agentId]);
                $this->forgetPeerStop($agentId);
            }
            throw $failure;
        }
    }

    /**
     * Rechecks the named destination after the old host's stop. A failed delivery or lost
     * fit leaves the ordinary waiting record for the placement retry to choose a new host.
     *
     * @param PlacementRecord $order Managed assignment whose host just stopped
     * @param string $target Destination proposed while the old host still ran
     * @param PlacementSelection $selection Empty address left by the exact stop
     * @throws EventLoopException When native polling or a replacement deadline other than Retry fails
     */
    private function continueDirectMove(PlacementRecord $order, string $target, PlacementSelection $selection): void
    {
        if (!$this->isLeader || !$this->continuesPlacementSelection($selection) || isset($this->restartsElsewhere[$selection->agentId])) {
            return;
        }
        try {
            $this->placeOnNamedNode($order->agentType, $order->agentIndex, $target, null, null, selection: $selection);
        } catch (PlacementRetryRegistrationException $failure) {
            if ($failure->selection->agentId !== $selection->agentId || $this->continuesPlacementSelection($selection)) {
                $this->answerRetryRegistrationFailure($selection->agentId, $failure);
            }
            return;
        } catch (EventLoopException $e) {
            throw $e;
        } catch (Throwable $e) {
            if ($selection->record === null && $this->continuesPlacementSelection($selection)) {
                $this->recordFailure($target, $this->failedAttempt($order->agentType, $order->agentIndex, $e), $order->placementId,
                    selection: $selection);
            }
        }
        $this->answerSelectionDiagnosis($selection);
    }

    /**
     * Holds an address while its remote host has an in-place restart this leader sent and has not answered.
     *
     * The host answers after the facts the restart published, so by the release this leader has
     * received them, applied or not. Losing leadership releases every hold.
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index
     * @return Closure(): void Releases this one hold; every outcome of the request has to call it
     */
    public function holdForwardedRestart(string $agentType, ?string $agentIndex): Closure
    {
        $agentId = $this->agentId($agentType, $agentIndex);
        $hold = ++$this->forwardedRestartSequence;
        $this->forwardedRestarts[$agentId][$hold] = true;

        return function () use ($agentId, $hold): void {
            unset($this->forwardedRestarts[$agentId][$hold]);
            if (($this->forwardedRestarts[$agentId] ?? []) === []) {
                unset($this->forwardedRestarts[$agentId]);
            }
        };
    }

    /**
     * Retains a POLICY agent's placement while its local old worker reports stopped.
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index
     * @param ?Closure(?string, ?string): void $reply Completion scoped to the operator's original live run
     */
    public function beginInPlaceRestart(string $agentType, ?string $agentIndex, ?Closure $reply = null): void
    {
        $agentId = $this->agentId($agentType, $agentIndex);
        $placementId = $this->localPlacementId($agentId);
        $this->restartsInPlace[$agentId] = [$placementId, $reply];
        if ($placementId !== null) {
            $this->suspendLocalPlacement($agentId, $placementId);
        }
    }

    /**
     * Releases an in-place hold and reports a failed restart to the placing leader.
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index
     * @param bool $running Whether an instance is running after the attempt
     * @param string $reason Failure reason when no instance runs
     * @param ?Closure(?string, ?string): void $reply Exact restart whose hold may be released
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws EventLoopException When a native placement deadline cannot be armed
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    public function endInPlaceRestart(string $agentType, ?string $agentIndex, bool $running, string $reason, ?Closure $reply = null): void
    {
        $agentId = $this->agentId($agentType, $agentIndex);
        $restart = $this->restartsInPlace[$agentId] ?? null;
        if ($reply !== null && ($restart[1] ?? null) !== $reply) {
            return;
        }
        unset($this->restartsInPlace[$agentId]);
        if ($running || $restart === null) {
            return;
        }
        [$order] = $restart;
        if ($order !== null) {
            $this->noteAgentStartFailed($agentType, $agentIndex, $reason, placementId: $order);
        } elseif ($this->localPlacementId($agentId) === null) {
            $this->forgetHosted($agentId);
            if ($this->isLeader) {
                $failed = $this->recordFailure($this->selfNodeId, new PlacementRefusalSnapshot($agentType, $agentIndex, $reason, []));
                $this->answerPlacementDiagnosis($failed);
            }
        }
    }

    /**
     * Stops an agent whose claim over an RT collection lost, and never puts it back (HIL-696).
     *
     * Unlike an explicit cancellation, a refusal cannot be lifted by new placement demand: the
     * configuration must be fixed first. The Refused record keeps reconciliation and the retry
     * queue from moving the same two-owner split onto another node.
     *
     * The stop itself is the ordinary revoke, over the frame the leader already uses to take a
     * placement back. Nothing new brings an agent down.
     *
     * A planned move of the agent is over with the refusal itself: neither its stop nor its start can
     * end it once the record names a refused claim.
     *
     * Terminal only for as long as this term lasts, deliberately: the mark is soft state like the
     * rest of the view, and a fresh leader re-derives the whole conflict from the reports. The
     * price is one start-stop per election, paid instead of a persisted block that a person would
     * have to lift by hand.
     *
     * @param string $agentType Agent type whose claim lost
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param string $nodeId Node the agent runs on
     * @param ?AgentStartSink $immediateStartSink Synchronous reports for this call only; deferred reports use the registered sink
     * @param ?Closure(PeerStopAgentDTO, Closure(PeerRequestOutcome, ?Closure=): void, Closure(): void, Closure(): bool): void $sendRefusedStop
     *     Route tied to admission of the refusal picture
     * @param ?Closure(): void $localStopAdmitted Marks handoff to the local executor with its completion registered
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws RandomException When admitting a peer stop request or closing its writer encounters an entropy refusal
     */
    public function refusePlacement(
        string $agentType,
        ?string $agentIndex,
        string $nodeId,
        ?AgentStartSink $immediateStartSink = null,
        ?Closure $sendRefusedStop = null,
        ?Closure $localStopAdmitted = null,
    ): void {
        $agentId = $this->agentId($agentType, $agentIndex);
        $record = $this->registry->get($agentId);
        $generation = $this->authorityGeneration;
        $refused = new PlacementRecord(
            $agentType, $agentIndex, $nodeId, PlacementState::Refused,
            placementId: $record?->nodeId === $nodeId ? $record->placementId : null,
        );
        if ($record?->sameAs($refused)) {
            $refused = $record;
        }
        $interrupted = null;
        try {
            $this->registry->put($refused);
            if ($this->authorityGeneration === $generation && $this->registry->get($agentId) === $refused) {
                unset($this->retryAt[$agentId], $this->retryTriggers[$agentId]);
                $interrupted = $this->takePlannedMove($agentId);
                $entry = Hilos::appClass()::AGENTS[$agentType] ?? null;
                if ($nodeId === $this->selfNodeId) {
                    $this->revokeOnNode(
                        $agentType, $agentIndex, $nodeId, immediateStartSink: $immediateStartSink, localStopAdmitted: $localStopAdmitted,
                    );
                } elseif (AgentRegistry::placement($entry) !== AgentPlacement::POLICY
                    || ($record?->nodeId === $nodeId && $record->placementId !== null)) {
                    $this->revokePeerPlacement($agentType, $agentIndex, $nodeId, sendRefusedStop: $sendRefusedStop, dependsOnRefusal: true);
                }
            }
        } finally {
            try {
                if ($this->isCurrentPass($generation)) {
                    $this->answerPlacementDiagnosis($refused);
                } elseif ($this->authorityGeneration === $generation && $this->registry->get($agentId) === $refused) {
                    $this->queuePlacementDiagnosis($agentId);
                }
            } finally {
                if ($interrupted !== null) {
                    $this->replyToInterruptedRestart($agentType, $agentIndex, self::PLACEMENT_REFUSED_REASON, $interrupted);
                }
            }
        }
    }

    /**
     * @param string $agentId Address something else takes over
     * @return ?PlacementRestartIntent Planned move forgotten here, still owed its end; null when none was open
     */
    private function takePlannedMove(string $agentId): ?PlacementRestartIntent
    {
        $intent = $this->restartsElsewhere[$agentId]['intent'] ?? null;
        if ($intent?->ended === null) {
            return null;
        }
        unset($this->restartsElsewhere[$agentId]);
        return $intent;
    }

    /**
     * @param string $agentId Address somebody asks to place
     * @return ?PlacementRestartIntent Planned move that has stopped the source and has no order out yet, or null
     */
    private function plannedMoveWithoutOrder(string $agentId): ?PlacementRestartIntent
    {
        $move = $this->restartsElsewhere[$agentId] ?? null;
        return $move !== null && $move['placing'] && $move['intent']->ended !== null
            && !$this->isRestartAssignment($this->registry->get($agentId)) ? $move['intent'] : null;
    }

    /**
     * @param string $agentType Agent barred from its RT claim on this host
     * @param ?string $agentIndex Agent instance, or null for a singleton
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When the executor cannot arm the stop deadline
     */
    public function revokeRefusedLocalPlacement(string $agentType, ?string $agentIndex): void
    {
        $entry = Hilos::appClass()::AGENTS[$agentType] ?? null;
        if ($this->isLeader || AgentRegistry::placement($entry) !== AgentPlacement::POLICY) {
            return;
        }
        $id = $this->localPlacementId($this->agentId($agentType, $agentIndex));
        if ($id !== null) {
            $this->revokeLocalPlacement($agentType, $agentIndex, $id, cancelRecovery: true);
        }
    }

    /**
     * Takes one agent off the node running it, locally or over the stop frame.
     *
     * @param string $agentType Agent type to stop
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param string $nodeId Id of the node the agent is placed on
     * @param ?Closure(): void $stopped Told once the local stopped instance is gone, or null when nobody waits
     *     for it; the response from a peer host goes through the peer request
     * @param ?AgentStartSink $immediateStartSink Synchronous reports for this call only; deferred reports use the registered sink
     * @param ?PlacementSelection $cancellation Exact imported stop, when publication crossed an external port
     * @param ?PlacementRecord $expectedHosted Local instance captured before publishing the imported stop
     * @param ?Closure(): void $localStopAdmitted Marks handoff to the local executor
     * @param bool $planned Whether a peer host may refuse the stop while its worker is busy
     * @param ?NodeDrainStopCondition $drain Confirmed condition for stopping the remote drain source
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When the executor cannot arm the stop deadline
     */
    private function revokeOnNode(
        string $agentType,
        ?string $agentIndex,
        string $nodeId,
        ?Closure $stopped = null,
        ?AgentStartSink $immediateStartSink = null,
        ?PlacementSelection $cancellation = null,
        ?PlacementRecord $expectedHosted = null,
        ?Closure $localStopAdmitted = null,
        bool $planned = false,
        ?NodeDrainStopCondition $drain = null,
    ): void
    {
        if ($nodeId === $this->selfNodeId) {
            $agentId = $this->agentId($agentType, $agentIndex);
            $order = $cancellation === null ? ($this->hosted[$agentId] ?? null) : $expectedHosted;
            $this->revokeLocalPlacement(
                $agentType, $agentIndex, $order?->placementId, $stopped, $immediateStartSink,
                cancelRecovery: true, cancellation: $cancellation, admitted: $localStopAdmitted, planned: $planned,
            );

            return;
        }

        $this->revokePeerPlacement($agentType, $agentIndex, $nodeId, planned: $planned, drain: $drain);
    }

    /**
     * A host may refuse a planned Stop, so any other revocation issues a Stop of its own instead
     * of taking the planned one over.
     *
     * @param string $agentType Agent type to stop
     * @param ?string $agentIndex Agent index
     * @param string $nodeId Remote host to stop
     * @param ?PlacementId $failedOrder Exact placement whose handler may have left work running
     * @param ?PlacementStop $revoked Receives the tracked Stop before the request can call back
     * @param ?Closure(PeerStopAgentDTO, Closure(PeerRequestOutcome, ?Closure=): void, Closure(): void, Closure(): bool): void $sendRefusedStop
     *     Route tied to the refusal picture, when used
     * @param bool $dependsOnRefusal Whether this entry requires the refusal publication's route
     * @param bool $planned Whether the host may refuse the stop while its worker is busy
     * @param ?Closure(PeerRequestOutcome, PeerStopAgentDTO): void $failedOrderStopped Hears how the stop of the failed order ended
     * @param ?NodeDrainStopCondition $drain Confirmed condition for stopping the drain source
     */
    private function revokePeerPlacement(
        string $agentType,
        ?string $agentIndex,
        string $nodeId,
        ?PlacementId $failedOrder = null,
        ?PlacementStop &$revoked = null,
        ?Closure $sendRefusedStop = null,
        bool $dependsOnRefusal = false,
        bool $planned = false,
        ?Closure $failedOrderStopped = null,
        ?NodeDrainStopCondition $drain = null,
    ): void
    {
        if ($failedOrder !== null) {
            $this->sendStop($nodeId, $agentType, $agentIndex, $failedOrder, answered: $failedOrderStopped);
            return;
        }
        $agentId = $this->agentId($agentType, $agentIndex);
        $record = $this->registry->get($agentId);
        $id = $record?->nodeId === $nodeId ? $record->placementId : null;
        if ($record?->nodeId !== $nodeId || $record->state === PlacementState::Failed || $record->state === PlacementState::Unplaced) {
            $this->sendStop($nodeId, $agentType, $agentIndex, $id);
            return;
        }
        $stop = $this->peerStops[$agentId] ?? null;
        if ($stop === null || !$stop->matches($record) || ($stop->order->planned && !$planned)) {
            unset($this->pendingPeerPlacements[$agentId]);
            if (isset($this->restoredPeerPlacements[$agentId])) {
                $this->restoredPeerPlacements[$agentId][1] = null;
            }
            if ($stop !== null) {
                $this->unindexStop($agentId, $stop);
            }
            $stop = new PlacementStop($nodeId, $this->newStop($agentType, $agentIndex, $id, $planned, $drain));
            $this->peerStops[$agentId] = $stop;
            $this->noteRegistryChanged($agentId);
        }

        $stop->dependsOnRefusal = $stop->dependsOnRefusal || $dependsOnRefusal;
        $revoked = $stop;
        $this->requestStop($agentId, $stop, $sendRefusedStop);
    }

    /**
     * @param string $agentId Address whose obligation this request may settle
     * @param PlacementStop $stop Exact obligation, already registered before calling the mesh
     * @param ?Closure(PeerStopAgentDTO, Closure(PeerRequestOutcome, ?Closure=): void, Closure(): void, Closure(): bool): void $sendRefusedStop
     *     Route held by the refusal publication
     */
    private function requestStop(string $agentId, PlacementStop $stop, ?Closure $sendRefusedStop = null): void
    {
        $refused = $this->registry->get($agentId);
        if ($refused?->state !== PlacementState::Refused) {
            $refused = null;
            $sendRefusedStop = null;
        }
        if ($sendRefusedStop !== null) {
            $stop->dependsOnRefusal = true;
        } elseif ($stop->dependsOnRefusal) {
            // A move or cancellation cannot replace the dependent attempt with an ordinary Stop.
            return;
        }
        $sessionRef = $this->hostedStopSessions[$stop->nodeId]->session ?? null;
        $session = $sessionRef?->get();
        if ($this->hostedStopRejoin && ($session === null || !$this->ownsHostedStop($agentId, $stop, $session))) {
            return;
        }

        $leaves = $session?->announcedLeaves;
        if ($sendRefusedStop !== null && $session !== null && $stop->sent && $stop->positionedSession === $sessionRef
            && $stop->ordinaryPositionedLeaves === $leaves) {
            // The ordinary request already owns its outcome in this session and leave epoch.
            return;
        }

        $restart = $this->restartsElsewhere[$agentId] ?? null;
        $intent = $stop->order->drain === null ? null : ($restart['intent'] ?? null);
        $drain = $intent?->drain;
        if ($stop->order->drain !== null && $drain?->stopCondition !== $stop->order->drain) {
            return;
        }
        $replay = $drain !== null && $stop->unsettledDrainSends > 0 && $session !== null;
        $fit = $stop->replayFit ?? $drain?->fit;
        if ($replay) {
            if ($session->remoteStart !== $stop->order->drain->start || !$drain->mayContinue()) {
                return;
            }
            if (!$this->canReplayDrainStop($stop, $fit)) {
                $this->queueDrainStopReplay($agentId, $stop, $intent, $session, $sendRefusedStop);
                return;
            }
            unset($this->drainStopReplays[$agentId], $this->waitingDrainStopReplays[$stop->nodeId]);
        }

        $generation = $this->authorityGeneration;
        $placementAttempt = $this->placementAttempts[$agentId] ?? null;
        $stop->sendAttempt = $attempt = ++$this->peerStopSendSequence;
        $stop->sent = $positioned = false;
        $settled = false;
        $ownsDuty = function () use ($agentId, $stop, $generation, $refused, $session, $placementAttempt, $intent): bool {
            $record = $this->registry->get($agentId);
            return $this->isCurrentPass($generation) && $this->ownsLocalPlacementAuthority()
                && $stop->order->authorityTerm === $this->leaderTerm && ($this->peerStops[$agentId] ?? null) === $stop
                && $stop->matches($record) && ($refused === null || $record === $refused)
                && ($intent === null || ($this->restartsElsewhere[$agentId]['intent'] ?? null) === $intent)
                && ($session === null || ($this->placementAttempts[$agentId] ?? null) === $placementAttempt);
        };
        $mayAdmit = fn (): bool => $ownsDuty() && $stop->sendAttempt === $attempt
            && ($drain === null || ($replay
                ? $stop->unsettledDrainSends > 0 && $drain->mayContinue() && $this->canReplayDrainStop($stop, $fit)
                : $drain->mayStop()))
            && ($session === null || ($session->announcedLeaves === $leaves && $this->ownsHostedStop($agentId, $stop, $session)))
            && ($sendRefusedStop !== null || !$stop->dependsOnRefusal);
        $outcome = function (PeerRequestOutcome $outcome, ?Closure $retryRoute = null) use (
            $agentId, $stop, $attempt, $ownsDuty, $mayAdmit, $sendRefusedStop, $session, $leaves, $drain, $intent, $replay, $fit,
            &$positioned, &$settled,
        ): void {
            if ($settled) {
                return;
            }
            $settled = true;
            if (!$ownsDuty()) {
                return;
            }
            // A transport failure can leave an earlier send with an unknown admission.
            if ($positioned && $stop->order->drain !== null && match ($outcome->outcome) {
                DeliveryOutcome::NotDelivered, DeliveryOutcome::Expired => true,
                DeliveryOutcome::Refused => in_array($outcome->reason, [DeliveryRefusalReason::Busy, DeliveryRefusalReason::DrainMismatch], true),
                DeliveryOutcome::Done, DeliveryOutcome::Unknown => false,
            }) {
                --$stop->unsettledDrainSends;
            }
            if ($outcome->outcome === DeliveryOutcome::Done && ($session === null || $positioned)) {
                $this->applyStopReply($stop, $outcome, $session);
                return;
            }
            if ($stop->sendAttempt !== $attempt) {
                return;
            }
            if ($outcome->outcome === DeliveryOutcome::NotDelivered || $outcome->outcome === DeliveryOutcome::Expired) {
                $stop->sent = false;
                if ($stop->unsettledDrainSends === 0 && ($replay || $drain?->destinationIsCurrent() === false)) {
                    $this->callOffPlannedMove($stop, new MoveEnd(MoveOutcome::Interrupted, reason: NodeDrainMove::DESTINATION_CHANGED));
                    return;
                }
                if ($replay && $stop->unsettledDrainSends > 0 && !$this->canReplayDrainStop($stop, $fit)
                    && $session->announcedLeaves === $leaves && $this->ownsHostedStop($agentId, $stop, $session)) {
                    $this->queueDrainStopReplay($agentId, $stop, $intent, $session, $sendRefusedStop);
                    return;
                }
                if ($outcome->outcome !== DeliveryOutcome::Expired) {
                    return;
                }
                if ($session !== null && $sendRefusedStop === null && $stop->dependsOnRefusal) {
                    if ($positioned && $session->announcedLeaves === $leaves && $this->ownsHostedStop($agentId, $stop, $session)) {
                        $route = $this->hostedRefusalRoute?->__invoke($session);
                        if ($route !== null) {
                            $this->requestStop($agentId, $stop, $route);
                        }
                    }
                } elseif ($mayAdmit() && ($sendRefusedStop === null || $retryRoute !== null)) {
                    $this->requestStop($agentId, $stop, $session === null ? $retryRoute : $sendRefusedStop);
                }
            } elseif ($outcome->reason === DeliveryRefusalReason::NotLeader) {
                // A later refusal publication may offer its own Stop after this definite refusal.
                $stop->ordinaryPositionedLeaves = null;
            } elseif ($outcome->reason === DeliveryRefusalReason::DrainMismatch && $positioned && $stop->unsettledDrainSends === 0
                && $drain !== null && $drain->stopCondition === $stop->order->drain
                && ($this->restartsElsewhere[$agentId]['intent']->drain ?? null) === $drain
                && ($session === null || ($session->announcedLeaves === $leaves && $this->ownsHostedStop($agentId, $stop, $session)))) {
                $this->callOffPlannedMove($stop, new MoveEnd(MoveOutcome::Interrupted, reason: DeliveryRefusalReason::DrainMismatch->value));
            } elseif ($outcome->reason === DeliveryRefusalReason::Busy && $stop->order->planned) {
                if ($stop->unsettledDrainSends === 0) {
                    $this->callOffPlannedMove($stop, new MoveEnd(
                        MoveOutcome::CalledOff, $stop->nodeId, obstacle: MoveObstacle::Busy, busyUntilMs: $outcome->until,
                    ));
                }
            } elseif ($outcome->reason === DeliveryRefusalReason::HandlerFailed) {
                Logger::warning("Stop of '{$agentId}' failed on '{$stop->nodeId}'");
            }
        };
        $admitted = static function () use ($stop, $mayAdmit, $sessionRef, $sendRefusedStop, $leaves, &$positioned): void {
            if ($mayAdmit()) {
                $stop->sent = $positioned = true;
                if ($stop->order->drain !== null) {
                    ++$stop->unsettledDrainSends;
                }
                $stop->ordinaryPositionedLeaves = $sendRefusedStop === null ? $leaves : null;
                if ($sessionRef !== null && $stop->positionedSession !== $sessionRef) {
                    $stop->previousPositionedSession = $stop->positionedSession;
                    $stop->positionedSession = $sessionRef;
                }
            }
        };
        if ($sendRefusedStop === null) {
            $this->mesh->request($stop->nodeId, $stop->order, $outcome, $mayAdmit, $admitted);
            return;
        }

        $sendRefusedStop($stop->order, $outcome, $admitted, $mayAdmit);
    }

    /**
     * @param PlacementStop $stop Exact obligation with a drain condition
     * @param ?DrainPlacementFit $fit Last paid proof for its selected destination
     * @return bool Whether a first admission has a suitable target, or the source can only resolve the old Stop
     */
    private function canReplayDrainStop(PlacementStop $stop, ?DrainPlacementFit $fit): bool
    {
        return ($fit !== null && $this->drainFitIsCurrent($fit))
            || ($this->drains?->blockWasReplaced($stop->nodeId, $stop->order->drain) ?? false);
    }

    /**
     * @param string $agentId Address whose exact Stop still needs a result
     * @param PlacementStop $stop Numbered obligation retained by placement
     * @param PlacementRestartIntent $intent Original restart that will continue after Stop
     * @param PeerNodeSession $session Current session of the same source process
     * @param ?Closure $route Admission tied to a refusal publication, when required
     */
    private function queueDrainStopReplay(
        string $agentId, PlacementStop $stop, PlacementRestartIntent $intent, PeerNodeSession $session, ?Closure $route,
    ): void {
        $this->drainStopReplays[$agentId] = new DrainStopReplay($stop, $intent, $session, $session->announcedLeaves, $route);
        unset($this->waitingDrainStopReplays[$stop->nodeId]);
        $this->wakeDrain();
    }

    /**
     * @param int $budget Steps reserved for exact Stop rechecks
     * @param Closure(): bool $bound Whether the guarded drain portion still owns its binding
     * @throws EventLoopException When the next check or request cannot register its deadline
     * @throws RandomException When peer admission cannot obtain entropy
     */
    private function advanceDrainStopReplays(int $budget, Closure $bound): void
    {
        foreach (array_slice($this->drainStopReplays, 0, $budget, true) as $agentId => $work) {
            if ($budget <= 0 || !$bound()) {
                return;
            }
            --$budget;
            $agentId = (string)$agentId;
            if (($this->drainStopReplays[$agentId] ?? null) !== $work) {
                continue;
            }
            $stop = $work->stop;
            $current = function () use ($agentId, $work, $stop): bool {
                return ($this->drainStopReplays[$agentId] ?? null) === $work
                    && ($this->restartsElsewhere[$agentId]['intent'] ?? null) === $work->intent
                    && $stop->unsettledDrainSends > 0 && $work->intent->drain->mayContinue()
                    && $work->session->announcedLeaves === $work->leaves && $this->ownsHostedStop($agentId, $stop, $work->session);
            };
            if (!$current()) {
                unset($this->drainStopReplays[$agentId]);
                continue;
            }
            if ($this->canReplayDrainStop($stop, $stop->replayFit ?? $work->intent->drain->fit)) {
                $this->requestStop($agentId, $stop, $work->route);
                continue;
            }
            $target = $this->restartsElsewhere[$agentId]['target'];
            $tags = $this->mesh->nodeCapabilities($target);
            if ($tags === null || $this->mesh->nodePlacementReading($target) !== NodePlacementReading::Open) {
                $this->waitForDrainStopReplay($agentId, $work);
                continue;
            }
            try {
                if ($work->search === null) {
                    $revision = fn (): int => $this->registry->reservationRevision($target);
                    $steps = $this->walkDrainStopFit($work->intent->drain->source, $target, $revision);
                    $work->search = new DrainPlacementSearch($steps, $revision,
                        fn (DrainPlacementChoice $choice): bool => $choice->fit === null || $this->drainFitIsCurrent($choice->fit));
                }
                $choice = $work->search->advance($budget, fn (): bool => $bound() && $current());
            } catch (EventLoopException $failure) {
                $work->search = null;
                throw $failure;
            } catch (Throwable $failure) {
                Logger::warning("Could not recheck the destination of Stop for '{$agentId}': {$failure->getMessage()}");
                $choice = new DrainPlacementChoice(null);
                $work->search = null;
            }
            if (!$bound() || !$current()) {
                continue;
            }
            if ($choice === null || $work->search?->isCurrent() === false) {
                unset($this->drainStopReplays[$agentId]);
                $this->drainStopReplays[$agentId] = $work;
            } elseif ($choice->fit === null) {
                $this->waitForDrainStopReplay($agentId, $work);
            } else {
                unset($this->drainStopReplays[$agentId]);
                $stop->replayFit = $choice->fit;
                $this->requestStop($agentId, $stop, $work->route);
            }
        }
    }

    /**
     * @param NodeDrainEntry $entry Source order whose Stop could first be admitted by a replay
     * @param string $target Original destination to recheck
     * @param Closure(): int $revision Current target reservation revision
     * @return Generator<int, ?DrainPlacementChoice> Verified fit for the original destination
     * @throws HilosException When an agent's placement profile cannot be built
     * @throws LogicException When a declared cost is invalid
     */
    private function walkDrainStopFit(NodeDrainEntry $entry, string $target, Closure $revision): Generator
    {
        while (true) {
            $offer = yield from $this->drainDestinationOffer($target);
            yield;
            $basis = $revision();
            if ($offer === null) {
                yield $basis => new DrainPlacementChoice(null);
            } elseif ($this->drainFitIsCurrent($offer[1])) {
                yield $basis => new DrainPlacementChoice($this->acceptsDrainOffer($entry, ...$offer) ? $offer[1] : null);
            }
        }
    }

    /**
     * @param string $agentId Address whose Stop still needs proof
     * @param DrainStopReplay $work Recheck unable to prove the destination fits
     * @throws EventLoopException When the drain wait cannot be armed
     */
    private function waitForDrainStopReplay(string $agentId, DrainStopReplay $work): void
    {
        $this->waitForDrain($work->stop->nodeId);
        $this->waitingDrainStopReplays[$work->stop->nodeId] = $work;
        unset($this->drainStopReplays[$agentId]);
    }

    /**
     * The agent never left its host, so its record stands as it was. Demand that came while the
     * Stop was out could not be offered that host and gets its answer now.
     *
     * @param PlacementStop $stop Current planned Stop its host refused
     * @param MoveEnd $end Why the host refused this move before stopping the worker
     * @throws EventLoopException When the resumed demand cannot arm a deadline
     * @throws Throwable When the move's caller or the resumed demand raises
     */
    private function callOffPlannedMove(PlacementStop $stop, MoveEnd $end): void
    {
        $order = $stop->order;
        $agentId = $this->agentId($order->agentType, $order->agentIndex);
        $ended = ($this->restartsElsewhere[$agentId]['intent'] ?? null)?->ended;
        unset($this->restartsElsewhere[$agentId]);
        $this->forgetPeerStop($agentId);
        try {
            $this->placeOnDemand($order->agentType, $order->agentIndex);
        } finally {
            if ($ended !== null) {
                $this->endPlannedMove($agentId, $ended, $end);
            }
        }
    }

    /**
     * @param PlacementStop $stop Order this request sent
     * @param PeerRequestOutcome $outcome Transport result carrying the recipient's stopped status
     * @param ?PeerNodeSession $session Exact request recipient on the hosted-topic path
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    private function applyStopReply(PlacementStop $stop, PeerRequestOutcome $outcome, ?PeerNodeSession $session): void
    {
        $status = $outcome->reply;
        $order = $stop->order;
        if ($status instanceof PeerAgentStatusDTO && $status->state === PlacementState::Stopped
            && $status->agentType === $order->agentType && $status->agentIndex === $order->agentIndex
            && $status->authorityTerm === $order->authorityTerm && $status->stopId === $order->stopId
            && $status->answersOrder($order->placementId)) {
            if ($session !== null) {
                $this->settleHostedStop($this->agentId($order->agentType, $order->agentIndex), $stop);
            } else {
                $this->onAgentStatus($stop->nodeId, $status);
            }
        }
    }

    /**
     * @param string $nodeId Host reporting the stray copy
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index
     * @param ?PlacementId $id Identity reported by that host
     * @param ?PeerNodeSession $source Exact session that still reports the stray copy
     * @param ?Closure(PeerRequestOutcome, PeerStopAgentDTO): void $answered Hears the outcome and exact stop that follows no session
     */
    private function sendStop(
        string $nodeId, string $agentType, ?string $agentIndex, ?PlacementId $id, ?PeerNodeSession $source = null, ?Closure $answered = null,
    ): void
    {
        $agentId = $this->agentId($agentType, $agentIndex);
        $stop = $this->cleanupStops[$agentId][$nodeId] ?? null;
        if ($stop === null || !$stop->matches($id)) {
            $stop = new HostedCleanupStop($this->newStop($agentType, $agentIndex, $id));
            $this->cleanupStops[$agentId][$nodeId] = $stop;
            $this->hostedPlacement?->noteCleanupStop($agentId, $nodeId, true);
        }

        if ($source === null) {
            $this->mesh->request(
                $nodeId, $stop->order, static function (PeerRequestOutcome $outcome) use ($answered, $stop): void {
                    $answered?->__invoke($outcome, $stop->order);
                },
            );
            return;
        }
        $basis = $this->hostedPlacement;
        $current = $this->registry->get($agentId);
        $topic = $source->placementTopic(PeerTopicName::HostedAgents);
        if ($basis === null || $current === null || $topic === null) {
            return;
        }
        $version = $topic->copyVersion();
        $leaves = $source->announcedLeaves;
        if ($stop->offeredOn?->get() === $source && ($stop->pending || $stop->positioned
            || ($stop->offeredVersion === $version && $stop->offeredLeaves === $leaves))) {
            return;
        }

        $attempt = ++$stop->offer;
        $stop->offeredOn = WeakReference::create($source);
        $stop->offeredVersion = $version;
        $stop->offeredLeaves = $leaves;
        $stop->pending = true;
        $stop->positioned = false;
        $ownsDestination = function () use ($basis, $source, $agentId, $nodeId, $stop): bool {
            $session = $this->hostedStopSessions[$nodeId] ?? null;
            return $this->hostedPlacement === $basis && $this->ownsLocalPlacementAuthority()
                && !$source->announcedLeave && $source->session->endReason() === null && !isset($this->offlineDepartures[$nodeId])
                && ($session === null ? $basis->accepted($source) !== null : $session->session->get() === $source)
                && ($this->cleanupStops[$agentId][$nodeId] ?? null) === $stop
                && $stop->order->authorityTerm === $this->leaderTerm;
        };
        $sameAssignment = function () use ($agentId, $current): bool {
            $record = $this->registry->get($agentId);
            return $record !== null && $record->nodeId === $current->nodeId
                && ($current->placementId?->equals($record->placementId) ?? $record->placementId === null)
                && ($record->state === $current->state || ($record->state->hostsAgent() && $current->state->hostsAgent()));
        };
        $mayAdmit = static function () use (
            $attempt, $source, $leaves, $topic, $basis, $agentId, $nodeId, $stop, $ownsDestination, $sameAssignment,
        ): bool {
            $entry = $basis->entry($agentId, $nodeId);
            return $stop->offer === $attempt && $stop->pending && $source->announcedLeaves === $leaves
                && $ownsDestination() && $basis->source($nodeId, $agentId) === $source && $sameAssignment()
                && $topic->freshPicture() === $basis->picture($nodeId, $agentId)
                && $entry !== null && $stop->matches($entry->placementId);
        };
        $positionAssigned = static function () use ($stop, $attempt): void {
            if ($stop->offer === $attempt) {
                $stop->pending = false;
                $stop->positioned = true;
            }
        };
        $outcome = function (PeerRequestOutcome $outcome) use (
            $attempt, $source, $leaves, $topic, $version, $basis, $agentId, $nodeId, $stop, $ownsDestination, $sameAssignment,
        ): void {
            if ($stop->offer !== $attempt) {
                return;
            }
            if (!$stop->positioned) {
                $stop->pending = false;
                // A fresh fact may have arrived while the attempt still owned its unnumbered turn.
                if (($topic->copyVersion() !== $version || $source->announcedLeaves !== $leaves)
                    && $ownsDestination() && $basis->source($nodeId, $agentId) === $source) {
                    $basis->queueReadyAddress($agentId);
                    $this->markPlacementReady();
                }
                return;
            }
            $status = $outcome->reply;
            $order = $stop->order;
            if ($outcome->outcome !== DeliveryOutcome::Done || !$status instanceof PeerAgentStatusDTO
                || $status->state !== PlacementState::Stopped || $status->agentType !== $order->agentType
                || $status->agentIndex !== $order->agentIndex || $status->authorityTerm !== $order->authorityTerm
                || $status->stopId !== $order->stopId || !$status->answersOrder($order->placementId)
                || $source->announcedLeaves !== $leaves || !$ownsDestination() || !$sameAssignment()) {
                return;
            }
            $this->forgetCleanupStop($agentId, $nodeId);
            $record = $this->registry->get($agentId);
            if ($record?->nodeId === $nodeId && $record->state->hostsAgent() && $stop->matches($record->placementId)) {
                return;
            }
            $basis->settleStop($agentId, $nodeId,
                new HostedAgentRemoval($order->agentType, $order->agentIndex, $order->placementId), confirmedReply: true);
            $this->markPlacementReady();
        };
        $this->mesh->request($nodeId, $stop->order, $outcome, $mayAdmit, $positionAssigned);
    }

    /**
     * @param string $agentId Address whose stray copy no longer needs that Stop
     * @param string $nodeId Host of the stray copy
     */
    private function forgetCleanupStop(string $agentId, string $nodeId): void
    {
        unset($this->cleanupStops[$agentId][$nodeId]);
        $this->hostedPlacement?->noteCleanupStop($agentId, $nodeId, false);
        if (($this->cleanupStops[$agentId] ?? []) === []) {
            unset($this->cleanupStops[$agentId]);
        }
    }

    /**
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index
     * @param ?PlacementId $id Assignment named by the stop
     * @param bool $planned Whether the host may refuse it while its worker is busy
     * @param ?NodeDrainStopCondition $drain Source record authorizing this planned stop
     * @return PeerStopAgentDTO Fresh command in this authority
     */
    private function newStop(
        string $agentType, ?string $agentIndex, ?PlacementId $id, bool $planned = false, ?NodeDrainStopCondition $drain = null,
    ): PeerStopAgentDTO {
        return new PeerStopAgentDTO($agentType, $agentIndex, $this->leaderTerm, RandomHelper::hex(self::STOP_ID_BYTES), $id, $planned, $drain);
    }

    /**
     * @param string $agentType Agent being revoked
     * @param ?string $agentIndex Agent index
     * @param ?PlacementId $placementId Exact local order, if managed
     * @param ?Closure(): void $stopped Fact to publish after the instance and its writes settle
     * @param ?AgentStartSink $immediateStartSink Sink for synchronous reports
     * @param bool $cancelRecovery Whether the revocation is terminal for this order
     * @param ?PlacementSelection $cancellation Exact imported stop whose worker has not been reached yet
     * @param ?Closure(): void $admitted Marks handoff to the executor
     * @param bool $planned Whether the completed stop can settle a drain move
     * @param ?Closure(): bool $mayRevoke Whether the local drain still owns the Stop at the executor boundary
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When the executor cannot arm the stop deadline
     */
    private function revokeLocalPlacement(
        string $agentType,
        ?string $agentIndex,
        ?PlacementId $placementId,
        ?Closure $stopped = null,
        ?AgentStartSink $immediateStartSink = null,
        bool $cancelRecovery = false,
        ?PlacementSelection $cancellation = null,
        ?Closure $admitted = null,
        bool $planned = false,
        ?Closure $mayRevoke = null,
    ): void {
        $agentId = $this->agentId($agentType, $agentIndex);
        $hosted = $this->hosted[$agentId] ?? null;
        if ($this->drainSource !== null && $placementId?->equals($hosted?->placementId)) {
            $stopped = $this->drainSource->afterStop($hosted, $stopped, $planned);
        }
        if ($admitted !== null && $cancelRecovery) {
            // A wake can fail before the executor accepts the stop.
            $this->cancelPlacementRecovery($agentId);
            $cancelRecovery = false;
        }
        $settle = $this->trackLocalStop($agentId, $cancellation === null && $mayRevoke === null ? $stopped : null);
        $failure = null;
        try {
            if ($placementId !== null) {
                if ($mayRevoke !== null) {
                    // Finish any reply port before the final guard while the original worker is still tracked.
                    $this->takeLocalPlaceReply($agentId, $placementId)?->refuse(DeliveryRefusalReason::NotLeader);
                } elseif ($cancellation === null) {
                    $this->discardLocalStart($agentId, $placementId);
                } else {
                    // A replacement in either port still needs the old worker as its predecessor.
                    $this->trackedPlacementRecovery($agentId)?->noteLocalOrder($placementId);
                    $this->takeLocalPlaceReply($agentId, $placementId)?->refuse(DeliveryRefusalReason::NotLeader);
                }
            } elseif ($cancellation === null && $this->localPlacementId($agentId) === null) {
                $this->forgetHosted($agentId);
            }
        } catch (Throwable $raised) {
            if ($cancellation === null) {
                if ($admitted !== null) {
                    $settle(false);
                }
                throw $raised;
            }
            $failure = $raised;
        }
        try {
            if ($cancelRecovery && ($cancellation === null || $this->ownsImportedLocalStop($cancellation, $hosted))) {
                $this->cancelPlacementRecovery($agentId);
            }
        } catch (Throwable $raised) {
            if ($cancellation === null) {
                throw $raised;
            }
            $failure ??= $raised;
        }
        try {
            if ($mayRevoke !== null && !$mayRevoke()) {
                $settle(false);
            } elseif ($cancellation !== null && !$this->ownsImportedLocalStop($cancellation, $hosted)) {
                // This hold never reached a worker and carries no Stop completion fact.
                $settle(false);
            } else {
                if ($mayRevoke !== null && $placementId !== null) {
                    $this->discardLocalStart($agentId, $placementId);
                } elseif ($cancellation !== null) {
                    $this->forgetHosted($agentId);
                }
                if (($cancellation !== null || $mayRevoke !== null) && $stopped !== null) {
                    $this->localStops[$agentId]['facts'][] = $stopped;
                }
                $admitted?->__invoke();
                $this->executor->revokePlacement($agentType, $agentIndex, $settle, $immediateStartSink);
            }
        } catch (Throwable $raised) {
            $failure ??= $raised;
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param PlacementSelection $cancellation Imported tombstone with an outstanding worker handoff
     * @param ?PlacementRecord $hosted Exact predecessor available before the handoff
     * @return bool Whether address-based revocation can still reach only the original worker
     */
    private function ownsImportedLocalStop(PlacementSelection $cancellation, ?PlacementRecord $hosted): bool
    {
        return $this->isLeader && $this->ownsCancellation($cancellation) && ($this->hosted[$cancellation->agentId] ?? null) === $hosted;
    }

    /**
     * @param string $agentId Address whose former worker is being replaced
     * @return bool Whether local execution, peer acknowledgements or the resulting stop facts still hold it
     */
    public function hasPendingLocalStop(string $agentId): bool
    {
        return isset($this->localStops[$agentId]);
    }

    /**
     * Takes the execution debt before dropping hosted or calling a synchronous sink.
     * The executor completes it for the exact worker after its streamed writes have been handed on.
     * A completed stop then waits for the peers' RT answers ({@see PlacementMesh::afterRtWritesAnswered()}):
     * behind them one continuation lifts the hold on the hosted removal and then settles the stop, so the
     * removal, a full picture without the copy and the exact Stop replies leave this node together.
     * A stop that never reached the executor waits for nothing.
     *
     * @param string $agentId Agent whose worker or writes are still outstanding
     * @param ?Closure(): void $fact Exact stop outcome, when the caller owes one
     * @param ?Closure(): void $afterSettled Continuation of the original stop cohort
     * @return Closure(bool=): void One-shot completion, with false for a stop that never reached the executor
     */
    private function trackLocalStop(string $agentId, ?Closure $fact = null, ?Closure $afterSettled = null): Closure
    {
        $stop = ++$this->stopSequence;
        $this->localStops[$agentId] = ($this->localStops[$agentId] ?? []) + ['pending' => [], 'facts' => []];
        $completeHostedStop = $this->holdHostedRemoval($agentId, $stop);
        $this->localStops[$agentId]['pending'][$stop] = true;
        if ($fact !== null) {
            $this->localStops[$agentId]['facts'][] = $fact;
        }

        return function (bool $completed = true) use ($agentId, $stop, $afterSettled, &$completeHostedStop): void {
            if ($completeHostedStop === null) {
                return;
            }
            $finish = $completeHostedStop;
            $completeHostedStop = null;
            $settle = function () use ($agentId, $stop, $afterSettled): void {
                try {
                    $this->settleLocalStop($agentId, $stop);
                } finally {
                    $afterSettled?->__invoke();
                }
            };
            $release = static function () use ($finish, $completed, $settle): void {
                try {
                    $finish($completed);
                } finally {
                    $settle();
                }
            };
            if ($completed) {
                $this->mesh->afterRtWritesAnswered($release);
            } else {
                $release();
            }
        };
    }

    /**
     * @param string $agentId Stopped address
     * @param int $stop Exact local execution whose older control outcomes can now settle
     */
    private function settleLocalStop(string $agentId, int $stop): void
    {
        if (!isset($this->localStops[$agentId]['pending'][$stop])) {
            return;
        }
        unset($this->localStops[$agentId]['pending'][$stop]);
        if ($this->localStops[$agentId]['pending'] !== []) {
            return;
        }
        $facts = $this->localStops[$agentId]['facts'];
        if ($this->isLeader) {
            // Registry continuations may now admit another local order. A follower still owes its direct peer outcomes.
            unset($this->localStops[$agentId]);
        } else {
            $this->localStops[$agentId]['facts'] = [];
        }
        $failure = null;
        try {
            foreach ($facts as $fact) {
                try {
                    $fact();
                } catch (Throwable $raised) {
                    $failure ??= $raised;
                }
            }
        } finally {
            if (($this->localStops[$agentId]['pending'] ?? []) === []) {
                unset($this->localStops[$agentId]);
                $this->wakeHostedPlacement($agentId);
                $this->holdWake?->__invoke($agentId);
            }
            if ($this->localStops === []) {
                $this->markPlacementReady();
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param string $agentId Address whose exact cancellation is being revoked locally
     * @param ?PlacementSelection $cancellation Basis captured before the imported tombstone was published
     * @return Closure(): void Completion scoped to this cancellation and authority
     */
    private function localCancellationCompleted(string $agentId, ?PlacementSelection $cancellation = null): Closure
    {
        $cancellation ??= $this->placementSelection($agentId, $this->bindingGeneration);
        return function () use ($cancellation): void {
            if ($this->ownsCancellation($cancellation, completed: true)) {
                $this->confirmCanceledStop($cancellation->agentId, $this->selfNodeId);
            }
        };
    }

    /**
     * @param string $agentType Agent whose actual start was refused by the master
     * @param ?string $agentIndex Agent index
     * @param PlacementId $placementId Order reported on the linked worker
     * @param ?Closure(Closure): void $stopOnLink Stops a managed orphan on its reporting worker
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When the executor cannot arm the stop deadline
     */
    public function stopRejectedLocalStart(
        string $agentType,
        ?string $agentIndex,
        PlacementId $placementId,
        ?Closure $stopOnLink = null,
    ): void {
        if ($stopOnLink === null) {
            $this->revokeLocalPlacement($agentType, $agentIndex, $placementId);
            return;
        }
        $agentId = $this->agentId($agentType, $agentIndex);
        $finished = $this->trackLocalStop($agentId);
        $this->discardLocalStart($agentId, $placementId);
        $stopOnLink($finished);
    }

    /**
     * Publishes the removal of an idle hosted agent behind its local worker writes and the
     * peers' RT answers to them. An exact Place still awaiting its first reply and local
     * registry settlement follow the removal behind the same answers.
     *
     * @param string $agentType Agent type that stopped
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param ?Closure(Closure): void $afterWrites Schedules the fact behind the worker's streamed writes
     */
    public function noteAgentStopped(string $agentType, ?string $agentIndex, ?Closure $afterWrites = null): void
    {
        $agentId = $this->agentId($agentType, $agentIndex);
        $order = $this->hosted[$agentId] ?? null;
        if ($order === null || isset($this->restartsInPlace[$agentId])) {
            return;
        }

        $generation = $this->authorityGeneration;
        $attempt = $this->placementAttempts[$agentId] ?? null;
        $record = $this->registry->get($agentId);
        $leader = $this->placingLeaderId;
        $term = $this->placingAuthorityTerm;
        $settled = $this->trackLocalStop($agentId, function () use ($agentId, $order, $generation, $attempt, $record, $leader, $term): void {
            if (!$this->isCurrentPass($generation) || ($this->placementAttempts[$agentId] ?? null) !== $attempt
                || isset($this->hosted[$agentId])) {
                $this->takeLocalPlaceReply($agentId, $order->placementId)?->refuse(DeliveryRefusalReason::NotLeader);
                return;
            }
            if ($this->isLeader) {
                if ($record?->nodeId !== $this->selfNodeId || !$record->state->hostsAgent()
                    || $this->registry->get($agentId) !== $record) {
                    return;
                }
                if ($this->isRestartAssignment($record) && $record->placementId->equals($order->placementId)) {
                    $this->loseRestartAssignment($record);
                    return;
                }
                if (isset($this->restartsElsewhere[$agentId])) {
                    return;
                }
                $this->registry->forget($agentId);
                unset($this->lastPlacementRefusals[$agentId]);
                unset($this->retryAt[$agentId], $this->retryTriggers[$agentId]);
            } elseif ($leader !== null && $term !== null && $this->retainsPlacingAuthority($leader, $term, stopReport: true)) {
                $this->finishLocalPlaceReply(PeerAgentStatusDTO::stopped(
                    $order->agentType, $order->agentIndex, $order->placementId, $order->placementId === null ? null : $term,
                ));
            } else {
                $this->takeLocalPlaceReply($agentId, $order->placementId)?->refuse(DeliveryRefusalReason::NotLeader);
            }
        });
        $this->forgetHosted($agentId);
        $this->cancelPlacementRecovery($agentId);
        if ($afterWrites === null) {
            $settled();
        } else {
            $afterWrites(static fn () => $settled());
        }
    }

    /**
     * @param string $agentId Agent whose worker may be starting
     * @return ?PlacementId Locally held order, including one waiting for a worker
     */
    public function localPlacementId(string $agentId): ?PlacementId
    {
        return ($this->hosted[$agentId] ?? null)?->placementId;
    }

    /**
     * @param string $agentId Address at which a delivery joined a managed local wait
     * @return ?Closure(self): bool Whether Here still names that assignment without a later placement answer
     */
    public function observeLocalSignalPlacement(string $agentId): ?Closure
    {
        if ($this->hostingNode($agentId) !== $this->selfNodeId) {
            return null;
        }
        $owner = WeakReference::create($this);
        $answers = ($this->localPlacementAnswers[$agentId] ?? null)?->get();
        if ($answers === null) {
            $answers = new LocalPlacementAnswers(static function () use ($owner, $agentId): void {
                $placement = $owner->get();
                if ($placement !== null) {
                    unset($placement->localPlacementAnswers[$agentId]);
                }
            });
            $this->localPlacementAnswers[$agentId] = WeakReference::create($answers);
        }
        $observed = $answers->latest;
        $order = $this->confirmedPlacementRecord($agentId)?->placementId;
        return static function (self $placement) use ($owner, $agentId, $order, $answers, $observed): bool {
            if ($owner->get() !== $placement || $answers->latest !== $observed) {
                return false;
            }
            $current = $placement->confirmedPlacementRecord($agentId)?->placementId;
            return $order === null ? $current === null : $order->equals($current);
        };
    }

    /**
     * @param string $agentId Agent selected by the protected-mode roster
     * @param PlacementId $placementId Assignment retained by that roster
     */
    public function beginLocalPlacementRecovery(string $agentId, PlacementId $placementId): void
    {
        if ($this->isLocalPlacementCurrent($agentId, $placementId)) {
            $recovery = $this->trackedPlacementRecovery($agentId) ?? new PlacementRecovery($placementId);
            $recovery->noteLocalOrder($placementId);
            $this->placementRecoveries[$agentId] = $recovery;
        }
    }

    /**
     * @param string $agentId Addressed agent
     * @return ?PlacementRecovery Current obligation available to newly held frames
     */
    public function placementRecovery(string $agentId): ?PlacementRecovery
    {
        $recovery = $this->trackedPlacementRecovery($agentId);
        return $recovery !== null && $this->startedPlacementRecovery($agentId, $recovery) === null ? $recovery : null;
    }

    /**
     * @param string $agentId Addressed agent
     * @param string $nodeId Node selected by the current placement route
     * @return bool Whether current placement authority records a confirmed worker on that node
     */
    public function hasConfirmedWorker(string $agentId, string $nodeId): bool
    {
        $record = $this->confirmedPlacementRecord($agentId);

        return $record?->nodeId === $nodeId && $record->state === PlacementState::Started && $record->workerStarted;
    }

    /**
     * @internal A repeat on a retained placement cannot inherit the first dispatch's proof.
     * @param PlacementId $order Order attached to the worker start
     * @param int $sequence Outgoing start number
     */
    public function bindVisitDispatch(PlacementId $order, int $sequence): void
    {
        $proof = $this->visitPlace;
        if ($proof !== null && $proof->nodeId === $this->selfNodeId && $proof->generation === $this->authorityGeneration
            && $order->equals($proof->order)) {
            $proof->dispatch ??= $sequence;
        }
    }

    /**
     * An earlier view may trail the local start. A successor can adopt this worker under its original order.
     *
     * @internal
     * @param PlacementId $order Order of the admitted visit execution
     * @return bool Whether the local worker survives without a confirmed cancellation or replacement
     */
    public function retainsVisitOrder(PlacementId $order): bool
    {
        $type = HilosAgentType::HILOS_ANALYTICS_VISITS;
        $local = $this->hosted[$type] ?? null;
        if (!$local?->workerStarted || !$order->equals($local->placementId)) {
            return false;
        }
        $record = $this->confirmedPlacementRecord($type);
        return $record === null || $record->placementId?->precedes($order) === true
            || ($order->equals($record->placementId) && $record->nodeId === $this->selfNodeId && $record->state->hostsAgent());
    }

    /**
     * @internal The worker link supplies the same check for peer admission and the first IPC byte.
     * @param VisitClaimData $claim Dispatch confirmed on this host
     * @param PeerRequestReply $reply Local worker outcome
     * @param Closure(): bool $current Original IPC and worker execution
     * @throws LogicException When a resource declaration is invalid
     * @throws HilosException When leadership, placement or the peer frame is unavailable
     * @throws RandomException When the transport cannot obtain entropy
     */
    public function requestVisitClaim(VisitClaimData $claim, PeerRequestReply $reply, Closure $current): void
    {
        [$leader, $term] = $this->onDemandAuthority();
        $order = $claim->placementId;
        if ($leader === null || $term === null || $order === null || !$current()
            || !$order->equals($this->confirmedLocalWorkerOrder($claim->agentId)) || $claim->masterStart !== Hilos::$cluster?->localStart()) {
            $reply->refuse(DeliveryRefusalReason::StartRefused);
            return;
        }
        if ($reply->nowMs() >= $reply->deadlineAtMs) {
            $reply->expired();
            return;
        }
        if ($leader === $this->selfNodeId) {
            $this->confirmVisitClaim($claim, $term, null, $reply, $current);
            return;
        }

        $session = ($this->placementViewSource)?->__invoke($leader);
        if ($session?->writer() === null || !$this->acceptsLeaderCommand($leader, $term)) {
            $reply->notDelivered();
            return;
        }
        $generation = $this->authorityGeneration;
        $live = fn (): bool => $generation === $this->authorityGeneration && $current()
            && $reply->nowMs() < $reply->deadlineAtMs && $session->writer() !== null
            && ($this->placementViewSource)($leader) === $session && $this->acceptsLeaderCommand($leader, $term)
            && $order->equals($this->confirmedLocalWorkerOrder($claim->agentId));
        $frame = new PeerVisitClaimDTO($claim, $term, $reply->deadlineAtMs);
        $reply->defer();
        $this->mesh->request($leader, $frame, function (PeerRequestOutcome $outcome) use ($claim, $reply, $session, $live): void {
            if ($outcome->outcome !== DeliveryOutcome::Done) {
                $reply->relay($outcome);
                return;
            }
            if ($outcome->reply !== null || !$live()) {
                $reply->unknown();
                return;
            }
            $proof = $this->visitPlace;
            if ($claim->requireNewPlace && ($proof?->dispatch !== $claim->startSequence
                || !$proof->matches($claim, $this->authorityGeneration, $this->selfNodeId, $session->id))) {
                // The issuer still has its evidence, but this host lost the acceptance.
                $reply->refuse(DeliveryRefusalReason::StartRefused);
                $this->stopRejectedLocalStart($claim->agentId, null, $claim->placementId);
                $this->requirePlacement($claim->agentId, null);
                return;
            }
            $reply->done(mayAdmit: fn (): bool => $live() && (!$claim->requireNewPlace || $this->visitPlace === $proof));
        }, $live);
    }

    /**
     * @internal Local and remote hosts ask the same leader. A missing issuance can only trigger a new Place.
     * @param VisitClaimData $claim Reported dispatch
     * @param int $term Authority named by the requester
     * @param ?PeerNodeSession $source Exact incoming session, null on the leader itself
     * @param PeerRequestReply $reply Outcome on the originating channel
     * @param Closure(): bool $current Physical channel still allowed to receive a success
     * @throws HilosException When issuing the replacement order or sending the reply fails
     * @throws RandomException When ordering a placement cannot obtain entropy
     * @throws LogicException When a resource declaration is invalid
     */
    public function confirmVisitClaim(
        VisitClaimData $claim, int $term, ?PeerNodeSession $source, PeerRequestReply $reply, Closure $current,
    ): void {
        $node = $source?->nodeId ?? $this->selfNodeId;
        $generation = $this->authorityGeneration;
        $live = function () use ($claim, $term, $source, $reply, $current, $node, $generation): bool {
            $authority = Hilos::$cluster?->leadership();
            return $generation === $this->authorityGeneration && $this->isLeader && $term === $this->leaderTerm
                && $authority instanceof LeadershipTerm && $authority->term() === $term && $authority->amLeader()
                && $authority->hasQuorum() && $authority->leaderId() === $this->selfNodeId
                && $current() && $reply->nowMs() < $reply->deadlineAtMs
                && Hilos::$rt?->hilosProtectedModeRuntime?->silencesUnstoppedWriters() !== true
                && ($source === null
                    ? Hilos::$cluster->localStart() === $claim->masterStart
                    : $source->remoteStart === $claim->masterStart && $source->writer() !== null
                        && ($this->placementViewSource)?->__invoke($node) === $source)
                && $claim->placementId?->equals($this->confirmedWorkerOrder($claim->agentId, $node)) === true;
        };
        if (!$live()) {
            $reply->refuse(DeliveryRefusalReason::NotLeader);
            return;
        }
        $proof = $this->visitPlace;
        if ($claim->requireNewPlace) {
            $issued = $proof?->matches($claim, $generation, $node, $source?->id);
            if ($issued && $source !== null) {
                // The remote dispatch number first reaches the issuer with the claim.
                $proof->dispatch ??= $claim->startSequence;
            }
            if (!$issued || $proof->dispatch !== $claim->startSequence) {
                $reply->refuse(DeliveryRefusalReason::StartRefused);
                if (!$issued || $proof->dispatch === null || $proof->dispatch < $claim->startSequence) {
                    $this->placeAgentOnNode($claim->agentId, null, $node);
                }
                return;
            }
        }
        $reply->done(mayAdmit: fn (): bool => $live() && (!$claim->requireNewPlace || $this->visitPlace === $proof));
    }

    /**
     * @param string $agentId Addressed agent
     * @param string $nodeId Destination proved by placement recovery
     * @return ?PlacementId Order that confirmed the worker's start on that node
     */
    public function confirmedWorkerOrder(string $agentId, string $nodeId): ?PlacementId
    {
        $record = $this->confirmedPlacementRecord($agentId);

        return $record?->nodeId === $nodeId && $record->state === PlacementState::Started && $record->workerStarted
            ? $record->placementId : null;
    }

    /**
     * @internal
     * @param PeerNodeSession $source Source captured by a hosted topic continuation
     * @return ?HostedAgentsPicture Fresh picture from that exact session
     */
    public function currentPageMirrorPicture(PeerNodeSession $source): ?HostedAgentsPicture
    {
        if (($this->pageMirrorSource)?->__invoke($source->nodeId) !== $source || isset($this->offlineDepartures[$source->nodeId])) {
            return null;
        }
        $picture = $source->placementTopic(PeerTopicName::HostedAgents)?->freshPicture();
        return $picture instanceof HostedAgentsPicture ? $picture : null;
    }

    /**
     * @param AgentId $address Effective page owner
     * @return ?PageMirrorProof Published start on the currently confirmed POLICY assignment
     */
    public function currentPageMirrorProof(AgentId $address): ?PageMirrorProof
    {
        $configuration = Hilos::appClass()::AGENTS[$address->type] ?? null;
        if (AgentRegistry::scope($configuration) !== AgentScope::CLUSTER || AgentRegistry::placement($configuration) !== AgentPlacement::POLICY
            || (!$this->isLeader && !$this->hasCurrentPageMirrorView())) {
            return null;
        }
        $agentId = $this->agentId($address->type, $address->index);
        $record = $this->confirmedPlacementRecord($agentId);
        if ($record?->nodeId === null || $record->state !== PlacementState::Started || !$record->workerStarted || $record->placementId === null) {
            return null;
        }
        $nodeId = $record->nodeId;
        $source = null;
        $floor = null;
        if ($nodeId === $this->selfNodeId) {
            $fact = $this->hostedFacts[$agentId] ?? null;
            $entry = $fact?->record === ($this->hosted[$agentId] ?? null) ? $fact?->entry : null;
        } else {
            $source = ($this->pageMirrorSource)?->__invoke($nodeId);
            $entry = $source === null ? null : ($this->currentPageMirrorPicture($source)?->entriesByOrderKey()[$agentId] ?? null);
            $floor = $source?->placementTopic(PeerTopicName::HostedAgents)?->freshSinceVersion();
        }
        if (!$entry?->workerStarted || $entry->state !== PlacementState::Started || !$record->placementId->equals($entry->placementId)
            || $entry->agentType !== $address->type || $entry->agentIndex !== $address->index) {
            return null;
        }
        return new PageMirrorProof(
            new AgentId($record->agentType, $record->agentIndex), $nodeId, $record->placementId, $entry->pageMirrorGeneration,
            $this->pageMirrorAuthorityEpoch, $source, $floor,
        );
    }

    /**
     * @param string $agentId Addressed agent
     * @param string $previousNode Original request's serving node
     * @param PlacementId $previousOrder Order under which that worker started
     * @param bool $returnedFromFifo Whether the original worker has already returned the request
     * @return bool Whether a later order confirms a worker eligible to serve the request
     */
    public function hasConfirmedWorkerReplacement(
        string $agentId, string $previousNode, PlacementId $previousOrder, bool $returnedFromFifo = false,
    ): bool {
        $local = !$returnedFromFifo && $previousNode === $this->selfNodeId ? null : $this->confirmedLocalWorkerOrder($agentId);
        if ($local !== null && $previousOrder->precedes($local)) {
            return true;
        }

        $record = $this->confirmedPlacementRecord($agentId);
        return $record?->nodeId !== null && ($returnedFromFifo || $record->nodeId !== $previousNode) && $record->state === PlacementState::Started
            && $record->workerStarted && $record->placementId !== null && $previousOrder->precedes($record->placementId);
    }

    /**
     * @param string $agentId Addressed agent
     * @param string $previousNode Original request's serving node
     * @param PlacementId $previousOrder Order under which that worker started
     * @return bool Whether a later view names a successor whose start can still arrive
     */
    public function hasWorkerReplacementCandidate(string $agentId, string $previousNode, PlacementId $previousOrder): bool
    {
        $record = $this->confirmedPlacementRecord($agentId);

        return $record?->nodeId !== null && $record->nodeId !== $previousNode && $record->state->hostsAgent()
            && !$record->workerStarted && $record->placementId !== null && $previousOrder->precedes($record->placementId);
    }

    /**
     * The authenticated previous holder can relay on a newer order before the socket sees it.
     *
     * @param string $agentId Addressed agent
     * @param string $nodeId Holder named by the forwarded order
     * @param PlacementId $order Order attached by the previous holder
     * @return bool Whether the order agrees with or advances this node's confirmed view
     */
    public function permitsWorkerRelay(string $agentId, string $nodeId, PlacementId $order): bool
    {
        $record = $this->confirmedPlacementRecord($agentId);
        $knownOrder = $record?->placementId;
        if ($order->equals($knownOrder)) {
            return $record->nodeId === $nodeId && $record->state === PlacementState::Started && $record->workerStarted;
        }

        return !$this->isLeader && ($record === null || $knownOrder?->precedes($order) === true) && $this->confirmsOrderAuthority($order);
    }

    /**
     * @param string $agentId Agent whose serving worker is being asked for proof
     * @return ?PlacementId This worker's started order, if still confirmed under current authority
     */
    public function confirmedLocalWorkerOrder(string $agentId): ?PlacementId
    {
        $hosted = $this->hosted[$agentId] ?? null;
        $order = $hosted?->placementId;
        if (!$hosted?->workerStarted || $order === null || !$this->isLocalPlacementCurrent($agentId, $order)) {
            return null;
        }

        $record = $this->confirmedPlacementRecord($agentId);
        if ($order->equals($record?->placementId)) {
            if ($record->nodeId === $this->selfNodeId && $record->state === PlacementState::Started && $record->workerStarted) {
                // The current leader may have adopted this exact order from another term.
                return $order;
            }
            // A local worker report can precede the placement view of the same assignment.
            return $record->nodeId === $this->selfNodeId && $record->state->hostsAgent() && $this->confirmsOrderAuthority($order)
                ? $order : null;
        }

        return ($record === null || $record->placementId?->precedes($order) === true) && $this->confirmsOrderAuthority($order) ? $order : null;
    }

    /**
     * An order ahead of the retained view still needs independent confirmation of its issuer.
     *
     * @param PlacementId $order Order issued ahead of this node's view
     * @return bool Whether its issuance term still owns placement authority
     */
    private function confirmsOrderAuthority(PlacementId $order): bool
    {
        if ($this->isLeader) {
            return $order->leaderNodeId === $this->selfNodeId && $order->term === $this->leaderTerm && $this->ownsLocalPlacementAuthority();
        }
        if ($this->acceptsLeaderCommand($order->leaderNodeId, $order->term)) {
            return true;
        }
        $snapshot = $this->acceptedPlacementSnapshot;
        try {
            return $snapshot !== null && !isset($this->offlineDepartures[$order->leaderNodeId])
                && ($this->placingAuthorityTerm === null || $order->term >= $this->placingAuthorityTerm)
                && $snapshot->leaderNodeId === $order->leaderNodeId && $snapshot->term === $order->term
                && $this->isConfirmedPlacementView($snapshot);
        } catch (EnvException $failure) {
            Logger::warning('Cannot confirm worker order authority: ' . $failure->getMessage());
            return false;
        }
    }

    /**
     * @param string $agentId Addressed agent
     * @return ?PlacementRecovery Source replay still awaiting proof or still carried by an original hold
     */
    private function trackedPlacementRecovery(string $agentId): ?PlacementRecovery
    {
        $recovery = $this->placementRecoveries[$agentId] ?? null;
        return $recovery instanceof WeakReference ? $recovery->get() : $recovery;
    }

    /**
     * @param string $agentId Addressed agent
     * @param PlacementRecovery $recovery Original obligation
     * @return ?AgentLocation Confirmed destination, including this node after its exact worker report
     */
    public function startedPlacementRecovery(string $agentId, PlacementRecovery $recovery): ?AgentLocation
    {
        if ($recovery->canceled) {
            return null;
        }

        $record = $this->confirmedPlacementRecord($agentId);
        $hosted = $this->hosted[$agentId] ?? null;
        if ($hosted?->workerStarted && $hosted->placementId !== null
            && ($recovery->origin->equals($hosted->placementId) || $recovery->origin->precedes($hosted->placementId))
            && ($record?->placementId === null || !$hosted->placementId->precedes($record->placementId))
            && $this->isLocalPlacementCurrent($agentId, $hosted->placementId)) {
            return AgentLocation::here();
        }

        if ($record?->state === PlacementState::Started && $record->workerStarted
            && $record->placementId !== null && $record->nodeId !== null && $record->nodeId !== $this->selfNodeId
            && $recovery->precedesRemoteOrder($record->placementId)
            && ($hosted?->placementId === null || $hosted->placementId->precedes($record->placementId))) {
            return AgentLocation::onNode($record->nodeId);
        }

        return null;
    }

    /**
     * @param string $agentId Addressed agent
     * @param PlacementRecovery $recovery Original obligation
     * @return bool Whether a revoke or authoritative terminal verdict ended the recovery
     */
    public function isPlacementRecoveryCanceled(string $agentId, PlacementRecovery $recovery): bool
    {
        return $recovery->canceled || $this->endsPlacementRecovery($recovery, $this->confirmedPlacementRecord($agentId));
    }

    /**
     * @param PlacementRecovery $recovery Obligation carrying the last known local order
     * @param ?PlacementRecord $record Confirmed placement verdict
     * @return bool Whether the verdict cancels the replay
     */
    private function endsPlacementRecovery(PlacementRecovery $recovery, ?PlacementRecord $record): bool
    {
        if ($record?->state !== PlacementState::Stopped && $record?->state !== PlacementState::Refused) {
            return false;
        }
        return $record->placementId !== null && $recovery->isAnsweredBy($record->placementId);
    }

    /**
     * @param string $agentId Addressed agent
     * @return ?PlacementRecord Current authority's record, with live evidence for any inherited placement
     */
    private function confirmedPlacementRecord(string $agentId): ?PlacementRecord
    {
        if ($this->isLeader) {
            $record = $this->registry->get($agentId);
            return $record === null || $this->buildingHostedPlacement || !$this->ownsLocalPlacementAuthority()
                || !$this->hasLiveHostedPlacement($record) ? null : $record;
        }
        $snapshot = $this->acceptedPlacementSnapshot;
        if ($snapshot === null) {
            return null;
        }
        try {
            $record = $this->acceptedPlacementRecords[$agentId] ?? null;
            if ($this->placementViewTopic !== null && $record?->state->hostsAgent()
                && ($this->placementView[$agentId] ?? null) !== $record->nodeId) {
                return null;
            }
            return $this->isConfirmedPlacementView($snapshot) ? $record : null;
        } catch (EnvException $failure) {
            Logger::warning('Cannot confirm placement recovery authority: ' . $failure->getMessage());
            return null;
        }
    }

    /** @param string $agentId Agent whose replay ended in a terminal refusal */
    public function cancelPlacementRecovery(string $agentId): void
    {
        $recovery = $this->trackedPlacementRecovery($agentId);
        unset($this->placementRecoveries[$agentId]);
        if ($recovery !== null) {
            $recovery->canceled = true;
            $this->holdWake?->__invoke($agentId);
        }
    }

    /**
     * @param string $agentId Agent whose record changed
     * @param ?PlacementRecord $record Current complete record, if present
     */
    private function updatePlacementRecovery(string $agentId, ?PlacementRecord $record): void
    {
        $recovery = $this->trackedPlacementRecovery($agentId);
        if ($recovery !== null && $this->endsPlacementRecovery($recovery, $record)) {
            $this->cancelPlacementRecovery($agentId);
            return;
        }
        if ($recovery === null) {
            unset($this->placementRecoveries[$agentId]);
        } elseif ($this->startedPlacementRecovery($agentId, $recovery) !== null) {
            // Once started, only an original hold can still need this basis across a dispatch yield.
            $this->placementRecoveries[$agentId] = WeakReference::create($recovery);
        }
    }

    /**
     * @param string $agentId Agent whose order is being checked
     * @param PlacementId $placementId Order captured before the wait
     * @return bool Whether this node still has authority to act on that order
     */
    public function isLocalPlacementCurrent(string $agentId, PlacementId $placementId): bool
    {
        return $placementId->equals($this->localPlacementId($agentId)) && $this->ownsLocalPlacementOrder($agentId, $placementId);
    }

    /**
     * @param string $agentId Address whose worker result is being settled
     * @param PlacementId $placementId Exact order held before the worker report
     * @param bool $allowIsolation Whether to check for supersession while waiting for the same authority to return
     * @return bool Whether authority and the registry still permit the result
     */
    private function ownsLocalPlacementOrder(string $agentId, PlacementId $placementId, bool $allowIsolation = false): bool
    {
        if ($this->isLeader) {
            $record = $this->registry->get($agentId);
            return $record?->nodeId === $this->selfNodeId && $record->state->hostsAgent() && $placementId->equals($record->placementId);
        }

        if ($this->placingLeaderId === null || $this->placingAuthorityTerm === null || (!$allowIsolation && $this->selfFenceDeadline !== null)
            || !$this->retainsPlacingAuthority($this->placingLeaderId, $this->placingAuthorityTerm)) {
            return false;
        }

        $record = $this->confirmedPlacementRecord($agentId);
        if ($record?->placementId === null) {
            return true;
        }
        if ($record->state === PlacementState::Stopped || $record->state === PlacementState::Refused) {
            return !$placementId->equals($record->placementId);
        }

        return !$record->state->hostsAgent() || $record->nodeId === $this->selfNodeId || !$placementId->precedes($record->placementId);
    }

    /**
     * Forgets the exact order whose local start was refused.
     *
     * @param string $agentId Agent whose wait ended
     * @param PlacementId $placementId Order captured by that wait
     * @param ?Closure(Closure): void $afterWrites Schedules the hosting fact after local worker cleanup
     */
    public function discardLocalStart(string $agentId, PlacementId $placementId, ?Closure $afterWrites = null): void
    {
        if ($placementId->equals($this->localPlacementId($agentId))) {
            $this->trackedPlacementRecovery($agentId)?->noteLocalOrder($placementId);
            $this->forgetHosted($agentId, $afterWrites);
            $this->takeLocalPlaceReply($agentId, $placementId)?->refuse(DeliveryRefusalReason::NotLeader);
        }
    }

    /**
     * Drops worker proof while retaining the assignment through the freeze.
     *
     * @param string $agentId Agent being frozen
     * @param PlacementId $placementId Order whose worker instance is stopping
     * @param bool $publishAddress Whether the worker still has an address to publish provisionally
     */
    public function suspendLocalPlacement(string $agentId, PlacementId $placementId, bool $publishAddress = true): void
    {
        $record = $this->hosted[$agentId] ?? null;
        if (!$placementId->equals($record?->placementId)) {
            return;
        }

        unset($this->isolatedHostedFacts[$agentId]);
        $this->hosted[$agentId] = $record->withState(PlacementState::Placing);
        if ($publishAddress) {
            $this->publishHostedRecord($this->hosted[$agentId]);
        }
        if ($this->isLeader && $this->isLocalPlacementCurrent($agentId, $placementId)) {
            // The address still belongs to this node; only the worker fact has changed.
            $current = $this->registry->get($agentId);
            $this->registry->put(new PlacementRecord(
                $record->agentType, $record->agentIndex, $this->selfNodeId, $current->state, placementId: $placementId,
            ));
        }
    }

    /**
     * @internal Reads the execution at the IPC writer, even before its placement view is confirmed.
     * @param AgentId $address Agent whose FULL started writing
     * @param AgentDaemonInterface $execution Exact roster execution at the writer
     * @return ?PageMirrorBasis Basis of that launch if the local order still owns the address
     */
    public function localPageMirrorExecution(AgentId $address, AgentDaemonInterface $execution): ?PageMirrorBasis
    {
        $start = $this->executionMirrorProofs[$execution] ?? null;
        $order = $this->confirmedLocalWorkerOrder($this->agentId($address->type, $address->index));
        return $order !== null && $order->equals($start?->placementId) && $start->agentType === $address->type
            && $start->agentIndex === $address->index
            ? new PageMirrorBasis($address, $this->selfNodeId, $order, $start->pageMirrorGeneration) : null;
    }

    /**
     * @internal Reads the proof before a KEEP stop, even if the restart already published Placing.
     * @param string $agentId Address whose exact worker link is issuing KEEP
     * @param AgentDaemonInterface $execution Current roster execution on that link
     * @return ?string Generation available to carry on the original IPC
     */
    public function pageMirrorGenerationForRestart(string $agentId, AgentDaemonInterface $execution): ?string
    {
        $proof = $this->executionMirrorProofs[$execution] ?? null;
        return $proof?->placementId !== null && $this->isLocalPlacementCurrent($agentId, $proof->placementId)
            ? $proof->pageMirrorGeneration : null;
    }

    /**
     * Publishes the accepted worker completion for the order that actually requested its start.
     *
     * @param string $agentType Agent type that started
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param ?AgentStartSink $immediateStartSink Synchronous reports for this call only
     * @param ?PlacementId $placementId Order attached to the exact worker request
     * @param ?Closure(Closure): void $afterWrites Worker writes that must reach the peer streams before the fact
     * @param ?AgentDaemonInterface $execution Exact roster execution that reported on its IPC
     * @param ?string $keptPageMirrorGeneration Original generation carried by KEEP on that IPC
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     * @throws RandomException When admitting a peer stop request or closing its writer encounters an entropy refusal
     */
    public function noteAgentStarted(
        string $agentType,
        ?string $agentIndex,
        ?AgentStartSink $immediateStartSink = null,
        ?PlacementId $placementId = null,
        ?Closure $afterWrites = null,
        ?AgentDaemonInterface $execution = null,
        ?string $keptPageMirrorGeneration = null,
    ): void {
        $agentId = $this->agentId($agentType, $agentIndex);
        if ($placementId === null) {
            if ($this->isLeader && $this->registry->get($agentId)?->state === PlacementState::Stopped) {
                $this->revokeOnNode($agentType, $agentIndex, $this->selfNodeId, immediateStartSink: $immediateStartSink);
            }
            return;
        }
        $local = $this->hosted[$agentId] ?? null;
        if (!$placementId->equals($local?->placementId) || $local->workerStarted) {
            return;
        }
        $workerId = $this->executor->placedWorkerId($agentType, $agentIndex);
        if ($workerId !== null && ($this->hosted[$agentId] ?? null) === $local) {
            $this->publishLocalStart(
                $local, $workerId, workerStarted: true, afterWrites: $afterWrites, execution: $execution,
                keptPageMirrorGeneration: $keptPageMirrorGeneration,
            );
            if ($this->isLocalPlacementCurrent($agentId, $placementId)) {
                $this->updatePlacementRecovery($agentId, $this->hosted[$agentId]);
                $this->holdWake?->__invoke($agentId);
            }
        }
    }

    /**
     * Consumes the local order before publishing its failed start or replay.
     *
     * @param string $agentType Agent type whose start failed
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param string $reason Why the start did not finish
     * @param ?PlacementVerdictSink $immediateVerdict Negative answer for this call only
     * @param ?PlacementId $placementId Order whose start failed
     * @param ?Closure(Closure): void $afterWrites Schedules the terminal fact and outcome after local worker cleanup and writes
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    public function noteAgentStartFailed(
        string $agentType,
        ?string $agentIndex,
        string $reason,
        ?PlacementVerdictSink $immediateVerdict = null,
        ?PlacementId $placementId = null,
        ?Closure $afterWrites = null,
    ): void {
        $agentId = $this->agentId($agentType, $agentIndex);
        if ($placementId === null || !$placementId->equals($this->localPlacementId($agentId))) {
            return;
        }

        $mayReport = $this->isLocalPlacementCurrent($agentId, $placementId);
        $term = $this->isLeader ? $this->leaderTerm : $this->placingAuthorityTerm;
        $failure = $term === null ? null : new HostedAgentFailure(
            new HostedAgentFailureKey($agentType, $agentIndex, $placementId), $reason, $term, $this->hosted[$agentId]->workerStarted,
        );
        $this->trackedPlacementRecovery($agentId)?->noteLocalOrder($placementId);
        if (!$mayReport) {
            $this->forgetHosted($agentId, $afterWrites, $failure);
            $this->takeLocalPlaceReply($agentId, $placementId)?->refuse(DeliveryRefusalReason::NotLeader);
            return;
        }
        $generation = $this->authorityGeneration;
        $binding = $this->bindingGeneration;
        $attempt = $this->placementAttempts[$agentId] ?? null;
        $status = PeerAgentStatusDTO::failed($agentType, $agentIndex, $reason, placementId: $placementId, authorityTerm: $term);
        $finish = function (?PlacementVerdictSink $verdict = null) use ($agentId, $placementId, $generation, $binding, $attempt, $status): void {
            if (!$this->isCurrentPass($generation, $binding) || ($this->placementAttempts[$agentId] ?? null) !== $attempt
                || isset($this->hosted[$agentId]) || !$this->ownsLocalPlacementOrder($agentId, $placementId)) {
                $this->takeLocalPlaceReply($agentId, $placementId)?->refuse(DeliveryRefusalReason::NotLeader);
                return;
            }
            Logger::warning("Placement of '{$agentId}' failed: {$status->error}");
            $this->publishLocalStatus($status, $verdict);
        };
        if ($afterWrites !== null) {
            $this->forgetHosted($agentId, $afterWrites, $failure, $finish);
        } else {
            $this->forgetHosted($agentId, failure: $failure);
            $finish($immediateVerdict);
        }
    }

    /**
     * Launches the accepted order and completes its peer request with the worker address as soon as one is available.
     *
     * @param string $fromNodeId Id of the leader node that requested the placement
     * @param PeerPlaceAgentDTO $frame Received place-agent frame
     * @param PeerRequestReply $reply Outcome on the requesting session
     * @throws InvalidFormatException When waiting placement work cannot be addressed
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws EventLoopException When the existing executor cannot arm a stop or restart deadline
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     * @throws PeerTransportException When the request outcome cannot carry the placement status
     */
    public function onPlaceAgent(string $fromNodeId, PeerPlaceAgentDTO $frame, PeerRequestReply $reply): void
    {
        $placementId = $frame->placementId;
        if ($placementId->leaderNodeId !== $fromNodeId || !$this->acceptsAuthority($fromNodeId, $placementId->term)
            || ($this->hostedStopRejoin && !$this->acceptsLeaderCommand($fromNodeId, $placementId->term))) {
            $reply->refuse(DeliveryRefusalReason::NotLeader);
            return;
        }
        $agentType = $frame->agentType;
        $agentIndex = $frame->agentIndex;
        $agentId = $this->agentId($agentType, $agentIndex);
        $pending = $this->localPlaceReplies[$agentId] ?? null;
        $oldId = $pending[0] ?? $this->localPlacementId($agentId);
        if ($oldId !== null && $oldId->leaderNodeId === $placementId->leaderNodeId
            && $oldId->term === $placementId->term && $oldId->sequence >= $placementId->sequence) {
            $reply->done(PeerAgentStatusDTO::failed(
                $agentType, $agentIndex, 'superseded by a newer order', placementId: $placementId, authorityTerm: $placementId->term,
            ));
            return;
        }
        $previousAttempt = $this->placementAttempts[$agentId] ?? null;
        $this->answerTo($fromNodeId, $placementId->term);
        if (!$this->isPlacingAuthority($fromNodeId, $placementId->term) || ($this->placementAttempts[$agentId] ?? null) !== $previousAttempt
            || ($this->hostedStopRejoin && !$this->acceptsLeaderCommand($fromNodeId, $placementId->term))) {
            $reply->refuse(DeliveryRefusalReason::NotLeader);
            return;
        }
        $this->acceptedSignalOrders->forget($agentId);
        $this->forgetPlacementVerdicts($agentId);
        $this->retireSignalStartWait($agentId);
        if (($scope = $this->signalRecoveryAsks->get($agentId)) !== null) {
            $scope->superseded = true;
        }
        $attempt = ++$this->placementAttemptSequence;
        $this->placementAttempts[$agentId] = $attempt;
        $generation = $this->authorityGeneration;
        $oldOrder = $this->hosted[$agentId] ?? null;

        $order = new PlacementRecord($agentType, $agentIndex, $this->selfNodeId, PlacementState::Placing, placementId: $placementId);
        $pending = $this->localPlaceReplies[$agentId] ?? null;
        $this->localPlaceReplies[$agentId] = [$placementId, $reply];
        $replyId = spl_object_id($reply);
        $reply->defer(function () use ($agentId, $replyId): void {
            $current = $this->localPlaceReplies[$agentId][1] ?? null;
            if ($current !== null && spl_object_id($current) === $replyId) {
                unset($this->localPlaceReplies[$agentId]);
            }
        });
        try {
            ($pending[1] ?? null)?->refuse(DeliveryRefusalReason::NotLeader);
            $this->startPeerPlacement($order, $oldOrder, $generation, $attempt, $this->restoresPlannedStop($agentId, $frame->restores));
        } catch (Throwable $failure) {
            $this->takeLocalPlaceReply($agentId, $placementId);
            throw $failure;
        }
    }

    /**
     * @param PlacementRecord $order Accepted host order
     * @param ?PlacementRecord $oldOrder Earlier local reservation
     * @param int $generation Authority that admitted the order
     * @param int $attempt Local attempt that owns the order
     * @param bool $returns Whether the order gives back a copy this node stopped for a planned move
     * @throws InvalidFormatException When waiting placement work cannot be addressed
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws EventLoopException When the existing executor cannot arm a stop or restart deadline
     * @throws PeerTransportException When the request outcome cannot carry the placement status
     */
    private function startPeerPlacement(
        PlacementRecord $order, ?PlacementRecord $oldOrder, int $generation, int $attempt, bool $returns,
    ): void {
        $agentId = $order->agentId();
        $agentType = $order->agentType;
        $agentIndex = $order->agentIndex;
        $placementId = $order->placementId;
        $fromNodeId = $placementId->leaderNodeId;
        if ($generation !== $this->authorityGeneration || ($this->placementAttempts[$agentId] ?? null) !== $attempt) {
            $this->takeLocalPlaceReply($agentId, $placementId)?->refuse(DeliveryRefusalReason::NotLeader);
            return;
        }
        try {
            $this->requireLocalFit($agentType, $agentIndex, $returns);
            if ($generation !== $this->authorityGeneration || ($this->placementAttempts[$agentId] ?? null) !== $attempt) {
                $this->takeLocalPlaceReply($agentId, $placementId)?->refuse(DeliveryRefusalReason::NotLeader);
                return;
            }
            if ($oldOrder !== null) {
                $this->revokeLocalPlacement($agentType, $agentIndex, $oldOrder->placementId);
            }
            if ($generation !== $this->authorityGeneration || ($this->placementAttempts[$agentId] ?? null) !== $attempt) {
                $this->takeLocalPlaceReply($agentId, $placementId)?->refuse(DeliveryRefusalReason::NotLeader);
                return;
            }
            $this->hosted[$agentId] = $order;
            $this->localDrainWorking->put($agentId);
            $this->publishHostedRecord($order);
            $this->trackedPlacementRecovery($agentId)?->noteLocalOrder($placementId);
            if ($agentId === HilosAgentType::HILOS_ANALYTICS_VISITS) {
                $source = ($this->placementViewSource)?->__invoke($fromNodeId);
                $start = Hilos::$cluster?->localStart();
                $this->visitPlace = $source === null || $start === null ? null
                    : new VisitPlace($placementId, $generation, $this->selfNodeId, $start, $source->id);
            }
            $workerId = $this->executor->executePlacement($agentType, $agentIndex);
        } catch (Throwable $e) {
            if ($generation !== $this->authorityGeneration || ($this->placementAttempts[$agentId] ?? null) !== $attempt) {
                $this->takeLocalPlaceReply($agentId, $placementId)?->refuse(DeliveryRefusalReason::NotLeader);
                return;
            }
            $reason = $e->getMessage();
            Logger::warning("Placement of '{$agentId}' failed: {$reason}");
            $failure = PeerAgentStatusDTO::failed(
                $agentType, $agentIndex, $reason, $e instanceof PlacementCapabilityException ? [$e->refusal] : [],
                $placementId, $placementId->term,
            );
            if ($oldOrder !== null && ($this->hosted[$agentId] ?? null) === $oldOrder) {
                // Reserve the failed order for the reply, retaining the old writer's hosting fact until it stops.
                $finished = $this->trackLocalStop($agentId,
                    function () use ($agentId, $order, $fromNodeId, $placementId, $failure, $generation, $attempt): void {
                        if (($this->hosted[$agentId] ?? null) !== $order) {
                            $this->takeLocalPlaceReply($agentId, $placementId)?->refuse(DeliveryRefusalReason::NotLeader);
                            return;
                        }
                        $this->forgetHosted($agentId);
                        if ($generation !== $this->authorityGeneration || ($this->placementAttempts[$agentId] ?? null) !== $attempt) {
                            $this->takeLocalPlaceReply($agentId, $placementId)?->refuse(DeliveryRefusalReason::NotLeader);
                        }
                        if ($this->placingLeaderId === $fromNodeId && $this->placingAuthorityTerm === $failure->authorityTerm) {
                            $this->finishLocalPlaceReply($failure);
                        }
                    },
                );
                unset($this->isolatedHostedFacts[$agentId]);
                $this->hosted[$agentId] = $order;
                $this->localDrainWorking->put($agentId);
                $this->trackedPlacementRecovery($agentId)?->noteLocalOrder($placementId);
                $this->executor->revokePlacement($agentType, $agentIndex, $finished);
                return;
            }
            if (($this->hosted[$agentId] ?? null) === $order) {
                $fact = new HostedAgentFailure(
                    new HostedAgentFailureKey($agentType, $agentIndex, $placementId), $reason, $placementId->term, false,
                );
                $binding = $this->bindingGeneration;
                $finish = function () use ($agentId, $order, $placementId, $failure, $fact, $generation, $binding, $attempt): void {
                    if (($this->hosted[$agentId] ?? null) === $order) {
                        $this->forgetHosted($agentId, failure: $fact);
                    } else {
                        $this->takeLocalPlaceReply($agentId, $placementId)?->refuse(DeliveryRefusalReason::NotLeader);
                        return;
                    }
                    if (!$this->isCurrentPass($generation, $binding) || ($this->placementAttempts[$agentId] ?? null) !== $attempt) {
                        $this->takeLocalPlaceReply($agentId, $placementId)?->refuse(DeliveryRefusalReason::NotLeader);
                        return;
                    }
                    $this->finishLocalPlaceReply($failure);
                };
                if (($this->localStops[$agentId]['pending'] ?? []) !== []) {
                    // The preceding worker still owns its stop. Keep the published order until its writes settle.
                    $this->localStops[$agentId]['facts'][] = $finish;
                } else {
                    $finish();
                }
                return;
            }
            $this->finishLocalPlaceReply($failure);
            return;
        }

        if ($generation !== $this->authorityGeneration || ($this->placementAttempts[$agentId] ?? null) !== $attempt) {
            $this->takeLocalPlaceReply($agentId, $placementId)?->refuse(DeliveryRefusalReason::NotLeader);
            $this->revokeAbandonedStart($order);
            return;
        }

        if ($workerId !== null && ($this->hosted[$agentId] ?? null) === $order) {
            $this->publishLocalStart($order, $workerId, workerStarted: false);
        }
    }

    /**
     * The leader names the stopped order, and only this node's own memory of that stop opens it to
     * the agent while it is blocked. The memory holds the last accepted stop of the address until a
     * leader of another term takes the node over; without it the order meets the ordinary gate.
     *
     * @param string $agentId Address the leader orders here
     * @param ?PlacementId $restores Stopped order the frame names, or null on any other order
     * @return bool Whether the last stop this node accepted there was the planned stop of that very order
     */
    private function restoresPlannedStop(string $agentId, ?PlacementId $restores): bool
    {
        $stop = $this->receivedStops[$agentId]->order ?? null;
        return $restores !== null && $stop !== null && $stop->planned && $restores->equals($stop->placementId);
    }

    /**
     * @param string $agentId Address whose first status is due
     * @param ?PlacementId $placementId Order that may settle the reply
     * @return ?PeerRequestReply Exact reply, taken before calling the transport
     */
    private function takeLocalPlaceReply(string $agentId, ?PlacementId $placementId): ?PeerRequestReply
    {
        $pending = $this->localPlaceReplies[$agentId] ?? null;
        if ($pending === null || !$pending[0]->equals($placementId)) {
            return null;
        }
        unset($this->localPlaceReplies[$agentId]);

        return $pending[1];
    }

    private function refuseLocalPlaceReplies(): void
    {
        $pending = $this->localPlaceReplies;
        $this->localPlaceReplies = [];
        foreach ($pending as [, $reply]) {
            $reply->refuse(DeliveryRefusalReason::NotLeader);
        }
    }

    /**
     * @param PlacementRecord $order Local placement being answered
     * @param int $workerId Worker that accepted it
     * @param bool $workerStarted Whether this is the actual worker confirmation
     * @param ?PlacementSelection $issuing Issuing attempt for the synchronous executor result
     * @param ?Closure(Closure): void $afterWrites Schedules the worker proof behind writes already received from the worker
     * @param ?AgentDaemonInterface $execution Exact roster execution confirmed by the worker
     * @param ?string $keptPageMirrorGeneration Original generation when KEEP continued on its IPC
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws EventLoopException When a live restart caller deadline cannot be canceled
     * @throws RtCollectionNotReadableException When the restart reply cannot read the runtime roster
     */
    private function publishLocalStart(
        PlacementRecord $order,
        int $workerId,
        bool $workerStarted,
        ?PlacementSelection $issuing = null,
        ?Closure $afterWrites = null,
        ?AgentDaemonInterface $execution = null,
        ?string $keptPageMirrorGeneration = null,
    ): void {
        $agentId = $order->agentId();
        $this->hosted[$agentId] = new PlacementRecord(
            $order->agentType, $order->agentIndex, $this->selfNodeId, PlacementState::Started,
            placementId: $order->placementId, workerStarted: $workerStarted,
        );
        $this->publishHostedRecord($this->hosted[$agentId], $afterWrites, $execution, $keptPageMirrorGeneration);
        if ($order->placementId !== null && $this->isLocalPlacementCurrent($agentId, $order->placementId)) {
            $this->publishLocalStatus(PeerAgentStatusDTO::started(
                $order->agentType, $order->agentIndex, $workerId, $order->placementId,
                $this->isLeader ? $this->leaderTerm : $this->placingAuthorityTerm, $workerStarted,
            ), issuing: $issuing);
        } else {
            $this->takeLocalPlaceReply($agentId, $order->placementId)?->refuse(DeliveryRefusalReason::NotLeader);
        }
    }

    /**
     * @param PeerAgentStatusDTO $frame Status of this node's order
     * @param ?PlacementVerdictSink $immediateVerdict Negative answer for this call only
     * @param ?PlacementSelection $issuing Issuing attempt for the synchronous executor result
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws RtCollectionNotReadableException When the restart reply cannot read the runtime roster
     */
    private function publishLocalStatus(
        PeerAgentStatusDTO $frame, ?PlacementVerdictSink $immediateVerdict = null, ?PlacementSelection $issuing = null,
    ): void
    {
        if ($this->isLeader) {
            $this->applyAgentStatus($this->selfNodeId, $frame, $immediateVerdict, $issuing);
        } elseif ($this->placingLeaderId !== null) {
            $this->finishLocalPlaceReply($frame);
        }
    }

    /**
     * @param PeerAgentStatusDTO $frame Status for the exact local order
     * @throws PeerTransportException When the request outcome cannot carry the placement status
     */
    private function finishLocalPlaceReply(PeerAgentStatusDTO $frame): void
    {
        $this->takeLocalPlaceReply($this->agentId($frame->agentType, $frame->agentIndex), $frame->placementId)?->done($frame);
    }

    /**
     * Node side: stops a leader-requested agent locally and confirms with a stopped status.
     *
     * The confirmation leaves, and the copy leaves this node's hosted picture, once the stopped
     * instance is gone and every live node session answered the RT operations this node handed it
     * before (HIL-2108), so the leader cannot start the agent elsewhere ahead of its last writes.
     * Each live request receives its own outcome.
     *
     * A planned stop this node has not accepted yet is refused while the agent's worker has a long
     * operation declared, and nothing here changes. An accepted one is never taken back: a worker
     * that declares its operation later reads the stop after it.
     *
     * @param string $fromNodeId Id of the leader node that requested the stop
     * @param PeerStopAgentDTO $frame Received stop-agent frame
     * @param PeerRequestReply $reply Answer on the requesting session
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws PeerTransportException When the request outcome cannot carry the stopped status
     */
    public function onStopAgent(string $fromNodeId, PeerStopAgentDTO $frame, PeerRequestReply $reply): void
    {
        if (!$this->acceptsLeaderCommand($fromNodeId, $frame->authorityTerm)) {
            $reply->refuse(DeliveryRefusalReason::NotLeader);
            return;
        }
        if ($this->hostedStopRejoin) {
            $this->answerTo($fromNodeId, $frame->authorityTerm);
            if (!$this->isPlacingAuthority($fromNodeId, $frame->authorityTerm) || !$this->acceptsLeaderCommand($fromNodeId, $frame->authorityTerm)) {
                $reply->refuse(DeliveryRefusalReason::NotLeader);
                return;
            }
        }
        $placingGeneration = $this->isPlacingAuthority($fromNodeId, $frame->authorityTerm)
            && ($this->hostedStopRejoin || $this->usesMembershipLeadership()) ? $this->authorityGeneration : null;
        $agentId = $this->agentId($frame->agentType, $frame->agentIndex);
        $pending = $this->localStops[$agentId][self::LOCAL_STOP_RECEIVED][$frame->stopId] ?? null;
        if ($pending?->matches($fromNodeId, $frame)) {
            $pending->await($reply, $placingGeneration);
            return;
        }
        $received = $this->receivedStops[$agentId] ?? null;
        if ($received?->matches($fromNodeId, $frame)) {
            $reply->done($frame->stoppedStatus());
            return;
        }
        if ($pending?->sharesId($fromNodeId, $frame) || $received?->sharesId($fromNodeId, $frame)) {
            $reply->refuse(DeliveryRefusalReason::HandlerFailed);
            return;
        }
        if ($frame->drain !== null && !($this->drainSource?->admitsStop($frame) ?? false)) {
            $reply->refuse(DeliveryRefusalReason::DrainMismatch);
            return;
        }
        $localOrder = $this->localPlacementId($agentId);
        $entry = Hilos::appClass()::AGENTS[$frame->agentType] ?? null;
        if (($localOrder !== null && !$localOrder->equals($frame->placementId))
            || ($frame->placementId === null && AgentRegistry::placement($entry) === AgentPlacement::POLICY)
            || ($frame->placementId !== null && AgentRegistry::scope($entry) === AgentScope::NODE)) {
            if ($this->hostedStopRejoin && $frame->placementId !== null
                && ($this->localStops[$agentId]['pending'] ?? []) !== []) {
                $generation = $this->authorityGeneration;
                $reply->defer();
                $this->localStops[$agentId]['facts'][] = function () use ($fromNodeId, $frame, $reply, $generation): void {
                    if ($this->isCurrentPass($generation) && $this->acceptsLeaderCommand($fromNodeId, $frame->authorityTerm)) {
                        $reply->done($frame->stoppedStatus());
                    } else {
                        $reply->refuse(DeliveryRefusalReason::NotLeader);
                    }
                };
            } else {
                $reply->done($frame->stoppedStatus());
            }
            return;
        }
        $busyUntilMs = $frame->planned ? $this->executor->busyUntilMs($frame->agentType, $frame->agentIndex) : null;
        if ($busyUntilMs !== null) {
            $reply->refuse(DeliveryRefusalReason::Busy, $busyUntilMs);
            return;
        }
        $stop = new ReceivedPlacementStop($fromNodeId, $frame);
        $this->receivedStops[$agentId] = $stop;
        $this->localStops[$agentId][self::LOCAL_STOP_RECEIVED][$frame->stopId] = $stop;
        $stop->await($reply, $placingGeneration);
        if ($localOrder !== null || $frame->placementId === null) {
            $this->placementAttempts[$agentId] = ++$this->placementAttemptSequence;
        }
        $canAnswer = fn (?int $generation): bool => $generation === null
            ? $this->acceptsLeaderCommand($fromNodeId, $frame->authorityTerm)
            : $this->isCurrentPass($generation) && $this->retainsPlacingAuthority($fromNodeId, $frame->authorityTerm, stopReport: true)
                && (!$this->hostedStopRejoin || $this->acceptsLeaderCommand($fromNodeId, $frame->authorityTerm));
        $answer = function () use ($stop, $frame, $agentId, $canAnswer): void {
            if (($this->localStops[$agentId][self::LOCAL_STOP_RECEIVED][$frame->stopId] ?? null) === $stop) {
                unset($this->localStops[$agentId][self::LOCAL_STOP_RECEIVED][$frame->stopId]);
            }
            $stop->answer($canAnswer);
        };

        $recovery = $this->trackedPlacementRecovery($agentId);
        $record = $this->confirmedPlacementRecord($agentId);
        $remoteReplacement = $recovery !== null && $record?->placementId !== null && $record->state->hostsAgent()
            && $record->nodeId !== $this->selfNodeId && $recovery->precedesRemoteOrder($record->placementId);
        if ($frame->placementId !== null && $localOrder === null) {
            if (!$remoteReplacement && $recovery?->isAnsweredBy($frame->placementId)) {
                $this->cancelPlacementRecovery($agentId);
            }
            // A rejected start or idle stop can drop hosted while the worker still owes its writes.
            if (($this->localStops[$agentId]['pending'] ?? []) !== []) {
                $this->localStops[$agentId]['facts'][] = $answer;
                return;
            }
            $this->revokeLocalPlacement($frame->agentType, $frame->agentIndex, $frame->placementId, $answer);
            return;
        }

        $this->revokeLocalPlacement($frame->agentType, $frame->agentIndex, $localOrder, $answer,
            cancelRecovery: !$remoteReplacement, planned: $frame->planned);
    }

    /**
     * Folds an exact placement result or local settlement into the placement view.
     *
     * A stopped status from an online host forgets the placement. An explicit cancellation keeps
     * its Stopped tombstone and clears only the acknowledged host; newer demand is released then.
     * Late starts of canceled work repeat the stop, and late failures cannot restore its intent.
     * Late stops cannot cancel Failed/Unplaced waiting intent. Followers ignore leader-side outcomes.
     *
     * Stops after a host's departure preserve its live placement until failover or fresh
     * HostedAgents facts from a returning host reconcile it. Graceful shutdown reports the workers' stops after node_leaving;
     * those stops end the hosted instances, not the work that must survive the node's restart.
     *
     * A failed status is recorded with its error and the node's refusals, kept as the agent's last
     * refusal, and handed on unchanged to the nodes waiting for a verdict (HIL-447); a started one
     * drops the last refusal, and so does a stopped one with the record.
     *
     * A status from a node the record no longer names moves nothing: the record was re-placed
     * while the status was in flight, so writing it by sender would point the agent back at the
     * node it left while the new copy runs unnamed. A late `started` earns the same stop
     * hosted_agents records another copy; a late `stopped` or `failed` is dropped in
     * silence. A stopped status already confirms its result and needs no stop retry. A failed status
     * already says that its start left no running instance.
     *
     * @param string $fromNodeId Node whose placement result is being applied
     * @param PeerAgentStatusDTO $frame Placement status to apply
     * @param ?PlacementVerdictSink $immediateVerdict Negative answer for this call only
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     * @throws RandomException When admitting a peer stop request or closing its writer encounters an entropy refusal
     */
    public function onAgentStatus(string $fromNodeId, PeerAgentStatusDTO $frame, ?PlacementVerdictSink $immediateVerdict = null): void
    {
        $this->applyAgentStatus($fromNodeId, $frame, $immediateVerdict);
    }

    /**
     * @param string $fromNodeId Node whose placement result is being applied
     * @param PeerAgentStatusDTO $frame Exact placement status to apply
     * @param ?PlacementVerdictSink $immediateVerdict Negative answer for this call only
     * @param ?PlacementSelection $continuation Issuing attempt for a synchronous admission
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws EventLoopException When a placement or restart deadline cannot be armed
     * @throws RtCollectionNotReadableException When the restart reply cannot read the runtime roster
     */
    private function applyAgentStatus(
        string $fromNodeId, PeerAgentStatusDTO $frame, ?PlacementVerdictSink $immediateVerdict = null, ?PlacementSelection $continuation = null,
    ): void {
        if (!$this->isLeader) {
            return;
        }

        if ($this->hostedStopRejoin && $frame->state === PlacementState::Stopped && $frame->stopId !== null) {
            return;
        }
        $agentId = $this->agentId($frame->agentType, $frame->agentIndex);
        $existing = $this->registry->get($agentId);
        if (!$this->acceptsPlacementStatus($fromNodeId, $frame, $existing)) {
            $this->observeRollbackStatus($agentId, $fromNodeId, $frame);
            return;
        }
        $restart = $this->restartsElsewhere[$agentId] ?? null;
        if ($frame->state === PlacementState::Started && $existing?->nodeId === $fromNodeId
            && $frame->answersOrder($existing->placementId) && $this->isRestartAssignment($existing) && $restart['rejoin'] !== null) {
            if (!isset($this->offlineDepartures[$fromNodeId])) {
                $restart['rejoin']->workerStarted = $frame->workerStarted;
            }
            return;
        }
        $authority = $this->authorityGeneration;
        $restored = $this->restoredPeerPlacements[$agentId] ?? null;
        if ($restored !== null && $fromNodeId === $existing?->nodeId && $frame->answersOrder($existing->placementId)) {
            if ($restored[1] !== null && $this->isRollbackTerminal($frame)) {
                $diagnosis = $restored[1];
                $selection = $this->placementSelection($agentId, $continuation?->binding);
                $record = $this->recordFailure($diagnosis->nodeId,
                    new PlacementRefusalSnapshot($diagnosis->agentType, $diagnosis->agentIndex, $diagnosis->reason, $diagnosis->refusals),
                    $diagnosis->placementId, selection: $selection);
                if ($this->ownsPlacementSelection($selection)) {
                    $this->answerPlacementDiagnosis($record, $immediateVerdict, $selection);
                }
                return;
            }
            if ($frame->state === PlacementState::Started) {
                if (isset($restored[self::ROLLBACK_AWAITS_REPORT]) || !$this->canApplyRollbackStart($existing, $frame)) {
                    return;
                }
                if ($this->isNewRollbackStatus($existing, $frame)) {
                    $this->restoredPeerPlacements[$agentId][1] = null;
                }
            }
        }
        if ($frame->state === PlacementState::Stopped) {
            if ($frame->stopId !== null) {
                $this->hostedPlacement?->settleStop(
                    $agentId, $fromNodeId, new HostedAgentRemoval($frame->agentType, $frame->agentIndex, $frame->placementId),
                );
            }
            $this->forgetPeerStop($agentId);
            if ($frame->stopId === null && $this->isRestartAssignment($existing)) {
                $this->loseRestartAssignment($existing);
            } else {
                $this->completeStoppedPlacement($fromNodeId, $frame->agentType, $frame->agentIndex, $existing);
            }
            return;
        }
        if ($existing?->state === PlacementState::Stopped) {
            if ($frame->state === PlacementState::Started) {
                if ($existing->nodeId === $fromNodeId && $frame->answersOrder($existing->placementId)) {
                    $this->revokeOnNode($frame->agentType, $frame->agentIndex, $fromNodeId,
                        $fromNodeId === $this->selfNodeId ? $this->localCancellationCompleted($agentId) : null,
                    );
                } else {
                    $this->sendStop($fromNodeId, $frame->agentType, $frame->agentIndex, $frame->placementId);
                }
            }
            return;
        }
        if ($existing?->state === PlacementState::Refused) {
            // A truth-source refusal must not be undone by the stop of a restart in flight.
            if ($restart !== null) {
                unset($this->restartsElsewhere[$agentId]);
                if (!$restart['direct']) {
                    $this->replyToInterruptedRestart(
                        $frame->agentType, $frame->agentIndex, self::PLACEMENT_REFUSED_REASON, $restart['intent'],
                    );
                }
            }
            return;
        }
        if ($frame->state === PlacementState::Failed && ($restart['direct'] ?? false) && !$restart['placing']) {
            return;
        }

        // Only a current host can make another node's status stale.
        if ($existing !== null && $existing->nodeId !== null
            && $existing->state->hostsAgent() && $existing->nodeId !== $fromNodeId) {
            if ($frame->state === PlacementState::Started) {
                $this->sendStop($fromNodeId, $frame->agentType, $frame->agentIndex, $frame->placementId);
                Logger::info("Telling node '{$fromNodeId}' to stop '{$agentId}': the leader places it on '{$existing->nodeId}'");
            }

            return;
        }

        $failed = null;
        $selection = null;
        $admission = null;
        if ($frame->state === PlacementState::Failed) {
            $selection = $this->placementSelection($agentId, $continuation?->binding);
            $failed = $this->recordFailure($fromNodeId, $this->placementStatusFailure($frame), $frame->placementId, selection: $selection);
            if (!$this->ownsPlacementSelection($selection)) {
                return;
            }
        } else {
            $status = new PlacementRecord(
                $frame->agentType,
                $frame->agentIndex,
                $fromNodeId,
                $frame->state,
                placementId: $frame->placementId,
                workerStarted: $frame->workerStarted,
            );
            $admission = $continuation ?? $this->placementSelection($agentId);
            $this->registry->put($status);
            if ($frame->state === PlacementState::Started) {
                if (!$this->ownsStartedPlacement($admission, $status)) {
                    return;
                }
                $this->placementStarted($agentId, $fromNodeId);
                if ($restored === null) {
                    unset($this->lastPlacementRefusals[$agentId]);
                }
            }
        }

        $replyFailure = null;
        try {
            if ($restart !== null && !$restart['direct'] && !$restart['placing'] && $failed !== null && $fromNodeId === $restart['host']
                && ($this->restartsElsewhere[$agentId] ?? null) === $restart) {
                unset($this->restartsElsewhere[$agentId]);
                $this->replyToRestartFailure($frame->agentType, $frame->agentIndex, $failed->reason, $restart['intent']->reply);
            }
            $current = $this->registry->get($agentId);
            $currentPass = $admission !== null
                || ($continuation === null ? $this->isCurrentPass($authority) : $this->ownsSelectionAttempt($continuation));
            if ($currentPass && $this->isRestartAssignment($existing) && $current?->nodeId === $fromNodeId
                && $existing->placementId->equals($current->placementId) && ($failed !== null
                    || ($current->workerStarted && $this->restartsElsewhere[$agentId]['rejoin'] === null))) {
                $this->finishRestartAssignment($existing, $failed?->reason);
            }
        } catch (EventLoopPollException $raised) {
            throw $raised;
        } catch (Throwable $raised) {
            $replyFailure = $raised;
        }

        try {
            $current = $this->registry->get($agentId);
            if ($frame->state === PlacementState::Started && $current?->nodeId === $fromNodeId
                && $current->state === PlacementState::Started && $frame->answersOrder($current->placementId)
                && !(($restart['direct'] ?? false) && !$restart['placing'])) {
                $this->answerPlacementAskers(
                    $agentId, PeerPlacementVerdictDTO::placed($frame->agentType, $frame->agentIndex, $fromNodeId), $immediateVerdict, $current,
                    admission: $admission,
                );
            }
            if ($failed !== null && $this->ownsPlacementSelection($selection)) {
                $this->answerPlacementDiagnosis($failed, $immediateVerdict, $selection);
            }
        } catch (EventLoopPollException $raised) {
            throw $raised;
        } catch (Throwable $raised) {
            $replyFailure ??= $raised;
        }
        if ($replyFailure !== null) {
            throw $replyFailure;
        }
    }

    /**
     * @param PlacementSelection $admission Authority and attempt that accepted Started
     * @param PlacementRecord $started Placement whose status was accepted
     * @return bool Whether this host and order can still answer for the admission
     */
    private function ownsStartedPlacement(PlacementSelection $admission, PlacementRecord $started): bool
    {
        $agentId = $admission->agentId;
        $current = $this->registry->get($agentId);
        return $this->authorityGeneration === $admission->authority && $this->ownsLocalPlacementAuthority()
            && ($this->placementAttempts[$agentId] ?? null) === $admission->attempt
            && $current?->nodeId === $started->nodeId && $current?->state === PlacementState::Started
            && ($started->placementId === null ? $current->sameAs($started) : $started->placementId->equals($current->placementId))
            && !($this->peerStops[$agentId] ?? null)?->matches($current);
    }

    /**
     * @param PeerAgentStatusDTO $frame Failed placement status
     * @return PlacementRefusalSnapshot Diagnosis used by the registry and retry
     */
    private function placementStatusFailure(PeerAgentStatusDTO $frame): PlacementRefusalSnapshot
    {
        $reason = $frame->error ?? self::PLACEMENT_FAILURE_WITHOUT_REASON;
        return new PlacementRefusalSnapshot($frame->agentType, $frame->agentIndex, $reason, $frame->refusals);
    }

    /**
     * @param string $agentId Address whose current order may have superseded the reported one
     * @param string $fromNodeId Host that supplied the previous order's status
     * @param PeerAgentStatusDTO $frame Exact fact about that order
     */
    private function observeRollbackStatus(string $agentId, string $fromNodeId, PeerAgentStatusDTO $frame): void
    {
        $submission = $this->pendingPeerPlacements[$agentId] ?? null;
        $basis = $submission?->previous;
        if ($basis?->placementId === null || !$basis->state->hostsAgent() || $basis->nodeId !== $fromNodeId
            || !$frame->answersOrder($basis->placementId) || $frame->authorityTerm !== $this->leaderTerm
            || !$this->ownsPendingPeerPlacement($submission)) {
            return;
        }
        if ($this->isRollbackTerminal($frame) && $this->acceptsPlacementStatus($fromNodeId, $frame, $basis)) {
            if ($submission->previousConfirmedIndependently) {
                // A numbered idle status is judged at receipt, even if the outcome runs after a leave or rejoin.
                if ($frame->state === PlacementState::Stopped && $this->retainsIdleReservation($fromNodeId, $basis)) {
                    return;
                }
                $failure = $frame->state === PlacementState::Failed ? $this->placementStatusFailure($frame) : null;
                $submission->previous = new PlacementRecord($basis->agentType, $basis->agentIndex, $fromNodeId, $frame->state,
                    $failure?->reason, $failure?->refusals ?? [], $basis->placementId);
            } else {
                $submission->previous = null;
            }
        } elseif ($frame->state === PlacementState::Started
            && $this->canApplyRollbackStart($basis, $frame) && $this->isNewRollbackStatus($basis, $frame)) {
            $submission->previousConfirmedIndependently = true;
            $submission->previous = new PlacementRecord($basis->agentType, $basis->agentIndex, $basis->nodeId, PlacementState::Started,
                placementId: $basis->placementId, workerStarted: $frame->workerStarted);
        }
    }

    /**
     * @param PeerAgentStatusDTO $frame Status for a placement with a rollback basis
     * @return bool Whether the status settles a placement rather than a particular Stop
     */
    private function isRollbackTerminal(PeerAgentStatusDTO $frame): bool
    {
        return $frame->state === PlacementState::Failed || ($frame->state === PlacementState::Stopped && $frame->stopId === null);
    }

    /**
     * @param string $nodeId Node reporting the ordinary idle stop
     * @param ?PlacementRecord $record Reservation at the time of the report
     * @return bool Whether grace still holds the reservation for ordinary reconciliation
     */
    private function retainsIdleReservation(string $nodeId, ?PlacementRecord $record): bool
    {
        return $record?->state->hostsAgent() === true && isset($this->offlineDepartures[$nodeId]);
    }

    /**
     * Repeating an admission or worker report leaves a nearby terminal status linked to the refusal.
     *
     * @param PlacementRecord $basis Previous exact reservation
     * @param PeerAgentStatusDTO $frame Separate Started fact accepted for that reservation
     * @return bool Whether the status changes the admission or worker proof
     */
    private function isNewRollbackStatus(PlacementRecord $basis, PeerAgentStatusDTO $frame): bool
    {
        return $basis->state === PlacementState::Placing || $basis->workerStarted !== $frame->workerStarted;
    }

    /**
     * @param PlacementRecord $record Exact reservation on the host
     * @param PeerAgentStatusDTO $frame Separate Started fact for that reservation
     * @return bool Whether the host can update its worker proof in this session
     */
    private function canApplyRollbackStart(PlacementRecord $record, PeerAgentStatusDTO $frame): bool
    {
        if (!$frame->workerStarted && $record->workerStarted) {
            // A live host can withdraw an existing proof while its rejoin report is in flight.
            return !isset($this->offlineDepartures[$record->nodeId]);
        }
        return $this->canConfirmRollbackPlacement($record);
    }

    /**
     * An order issued after the departure can be admitted on the live host while the report is still in flight.
     *
     * @param PlacementRecord $record Exact reservation used as a rollback or reply basis
     * @return bool Whether the host can supply a new positive fact for this order
     */
    private function canConfirmRollbackPlacement(PlacementRecord $record): bool
    {
        if (isset($this->offlineDepartures[$record->nodeId])) {
            return false;
        }
        $watermark = $this->rollbackRejoinWatermarks[$record->nodeId] ?? null;
        $order = $record->placementId;

        return $watermark === null || ($order !== null && $order->leaderNodeId === $this->selfNodeId
            && $order->term === $this->leaderTerm && $order->sequence > $watermark);
    }

    /**
     * Applies a stop whose worker and peer writes are settled.
     *
     * @param string $fromNodeId Host that finished
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index
     * @param ?PlacementRecord $existing Exact record, when known
     * @param ?PlacementFailover $grace Accepted isolation duty when the host could not answer
     * @param ?PlacementStop $isolationStop Exact Stop retired by accepting that grace
     * @throws EventLoopException When placement of the replacement cannot arm a deadline
     */
    private function completeStoppedPlacement(
        string $fromNodeId, string $agentType, ?string $agentIndex, ?PlacementRecord $existing, ?PlacementFailover $grace = null,
        ?PlacementStop $isolationStop = null,
    ): void {
        $agentId = $this->agentId($agentType, $agentIndex);
        if ($existing?->state === PlacementState::Stopped) {
            $this->confirmCanceledStop($agentId, $fromNodeId, $grace);
            return;
        }
        $restart = $this->restartsElsewhere[$agentId] ?? null;
        if ($existing?->state === PlacementState::Refused) {
            unset($this->restartsElsewhere[$agentId]);
            if ($restart !== null && !$restart['direct']) {
                $this->replyToInterruptedRestart($agentType, $agentIndex, self::PLACEMENT_REFUSED_REASON, $restart['intent']);
            }
            return;
        }
        if ($restart !== null && !$restart['placing']
            && $fromNodeId === $restart['host'] && ($restart['order'] === null
                || ($existing?->nodeId === $fromNodeId && $restart['order']->equals($existing->placementId)))) {
            // The old stop has finished. The release notification may give the address a new owner.
            unset($this->restartsElsewhere[$agentId]);
            $selection = $this->forgetPlacementForContinuation($agentId, true, $grace, $isolationStop, function () use ($agentId, $restart): void {
                $this->restartsElsewhere[$agentId] = $restart;
            });
            if (!$this->continuesPlacementSelection($selection)) {
                $leads = $this->authorityGeneration === $selection->authority && $this->ownsLocalPlacementAuthority();
                // Losing the term here cannot end a planned move: the release holds its memory outside the table.
                if (!$selection->transferredFailover && !$restart['direct'] && ($leads || $restart['intent']->ended !== null)) {
                    $this->replyToInterruptedRestart($agentType, $agentIndex,
                        $leads ? self::PLACEMENT_SUPERSEDED_REASON : self::LEADERSHIP_LOST_REASON, $restart['intent']);
                }
                return;
            }
            if ($restart['direct']) {
                $this->continueDirectMove($existing, $restart['target'], $selection);
                return;
            }
            $restart['placing'] = true;
            $this->restartsElsewhere[$agentId] = $restart;
            $selection->restart = $restart['intent'];
            $this->trackPlacementContinuation($selection);
            if (!$grace?->restartFallback) {
                if ($restart['intent']->drain !== null && $this->policy instanceof BestFitPlacementPolicy) {
                    $this->placeFirstDrainAssignment($agentType, $agentIndex, $selection, $restart['target'], $restart['intent']->drain->fit);
                    return;
                }
                try {
                    $this->placeOnNamedNode(
                        $agentType, $agentIndex, $restart['target'], null, null, namedRestartTarget: true, selection: $selection,
                    );
                } catch (Throwable) {
                    // A local refusal before accepting the order leaves the move eligible for fallback.
                }
            }
            $this->placeRestartFallback($agentType, $agentIndex, $selection);
            return;
        }
        if ($existing !== null && $this->isWaiting($existing)) {
            return;
        }
        if ($this->retainsIdleReservation($fromNodeId, $existing)) {
            Logger::info("Placement retained: '{$agentId}' stopped on departed node '{$fromNodeId}'; awaiting host reconciliation");
            return;
        }
        $restored = isset($this->restoredPeerPlacements[$agentId]);
        $selection = $this->forgetPlacementForContinuation($agentId, true, $grace);
        if (!$this->continuesPlacementSelection($selection)) {
            return;
        }
        if (!$restored) {
            unset($this->lastPlacementRefusals[$agentId]);
            $selection->refusal = null;
        }
        $this->continueAfterIdleStop($agentType, $agentIndex, $selection);
    }

    /**
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index
     * @param PlacementSelection $selection Empty address expected after the reservation was removed
     * @throws Throwable When continued demand propagates an attempt failure
     */
    private function continueAfterIdleStop(string $agentType, ?string $agentIndex, PlacementSelection $selection): void
    {
        if (!$this->continuesPlacementSelection($selection)) {
            return;
        }
        $agentId = $selection->agentId;
        unset($this->retryAt[$agentId], $this->retryTriggers[$agentId]);
        if (isset($this->placementVerdictWaiters[$agentId])) {
            $this->placeOnDemand($agentType, $agentIndex, selection: $selection->continuation === null ? null : $selection);
        }
    }

    /**
     * A planned move held here wakes in {@see self::continuePlannedMove()}, which reads the address anew, and
     * the one wait of the address becomes its own: a request left waiting before the stop was confirmed gives way.
     *
     * @param string $agentType Agent whose named replacement could not be admitted
     * @param ?string $agentIndex Agent index
     * @param PlacementSelection $selection Result and original operator of the named selection
     * @param ?DrainPlacementChoice $choice Already evaluated fallback, when the drain's built-in selection finished
     * @param ?DrainPlacementSearch $search Freshness of that fallback decision
     * @throws EventLoopException When the restart caller deadline cannot be canceled, or the return of a planned move cannot arm a retry
     */
    private function placeRestartFallback(
        string $agentType,
        ?string $agentIndex,
        PlacementSelection $selection,
        ?DrainPlacementChoice $choice = null,
        ?DrainPlacementSearch $search = null,
    ): void {
        $agentId = $selection->agentId;
        if (!$this->restartStillNeedsAssignment($selection) || $this->returnsPlannedMove($agentId)) {
            return;
        }
        $selection->restartFallback = true;
        if ($choice?->fit === null) {
            $selection->drainHostedTarget = null;
        }
        $intent = $selection->restart;
        $planned = $intent->ended !== null;
        if ($choice === null && $intent->drain !== null && $this->policy instanceof BestFitPlacementPolicy
            && $this->continuesPlacementSelection($selection)) {
            $this->queueDrainRestart($agentType, $agentIndex, $selection);
            return;
        }
        if ($this->hostedPlacement !== null) {
            if ($planned) {
                $this->hostedPlacement->takeDemand($agentId);
            }
            $selection->resumeHostedPlacement = $planned && $choice === null
                ? fn () => $this->continuePlannedMove($agentType, $agentIndex, $intent)
                : fn () => $this->placeRestartFallback($agentType, $agentIndex, $selection, $choice, $search);
        }
        if ($this->continuesPlacementSelection($selection)) {
            try {
                if ($choice === null) {
                    // The policy never puts the agent of a planned move back on its source: only the return does.
                    $this->placeOnBestFitNode($agentType, $agentIndex, selection: $selection,
                        excludeNodeId: $planned ? $this->restartsElsewhere[$agentId]['host'] : '');
                } elseif ($choice->fit !== null) {
                    $this->placeOnNamedNode(
                        $agentType, $agentIndex, $choice->fit->nodeId, null, null, selection: $selection, fit: $choice->fit, search: $search,
                    );
                } elseif ($choice->fault !== null && !$this->hostedPlacementHolds($selection)) {
                    $this->recordFailure(null, $this->failedAttempt($agentType, $agentIndex, $choice->fault),
                        attemptFailure: $choice->fault, selection: $selection);
                } elseif (!$this->hostedPlacementHolds($selection) && ($search === null || $search->isCurrent()) && $choice->failure !== null) {
                    $this->recordSelectionRefusal($selection, $choice->failure);
                    if ($selection->diagnosis === $choice->failure) {
                        $this->queuePlacementDiagnosis($agentId);
                    }
                }
            } catch (Throwable) {
                // The ordinary placement path retains the diagnosis.
            }
        }
        if ($this->hostedPlacement?->isWaiting($agentId)) {
            $this->recordHeldMove($agentType, $agentIndex, $selection);
            return;
        }
        if ($search !== null && $this->restartStillNeedsAssignment($selection) && $this->continuesPlacementSelection($selection)
            && (!$search->isCurrent() || ($choice->fit !== null && !$this->drainFitIsCurrent($choice->fit)))) {
            $this->queueDrainRestart($agentType, $agentIndex, $selection);
            $this->drainRestartSearches[$agentId]->search ??= $search;
            return;
        }
        if ($this->restartStillNeedsAssignment($selection)
            && $selection->authority === $this->authorityGeneration && $this->ownsLocalPlacementAuthority()) {
            $superseded = !$this->continuesPlacementSelection($selection);
            if ($selection->transferredFailover) {
                return;
            }
            if (!$superseded && $selection->restart->ended !== null) {
                $this->beginMoveReturn($agentType, $agentIndex, 'no capable node is available', fit: $choice?->returnFit);
                return;
            }
            unset($this->restartsElsewhere[$agentId]);
            try {
                if ($superseded) {
                    $this->replyToInterruptedRestart($agentType, $agentIndex, self::PLACEMENT_SUPERSEDED_REASON, $selection->restart);
                } else {
                    $this->replyToRestartFailure($agentType, $agentIndex, 'no capable node is available', $selection->restart->reply);
                }
            } finally {
                $this->answerSelectionDiagnosis($selection);
            }
        }
    }

    /**
     * @param string $agentType Address still owed an assignment by an accepted Stop
     * @param ?string $agentIndex Indexed instance, if any
     * @param PlacementSelection $selection Exact restart continuation, including the settled Stop
     * @param ?string $namedTarget First destination whose fit expired during Stop settlement
     * @param bool $returning Whether the source is being rechecked for the narrow return
     */
    private function queueDrainRestart(
        string $agentType, ?string $agentIndex, PlacementSelection $selection, ?string $namedTarget = null, bool $returning = false,
    ): void {
        $id = $selection->agentId;
        if (($this->drainRestartSearches[$id]->selection->restart ?? null) === $selection->restart) {
            return;
        }
        $this->drainRestartSearches[$id] = new DrainRestartSearch($selection, $agentType, $agentIndex, $namedTarget, $returning);
        $this->recordHeldMove($agentType, $agentIndex, $selection);
        $this->wakeDrain();
    }

    /**
     * @param int $budget Steps reserved for accepted drain restarts this turn
     * @param Closure(): bool $bound Whether this portion still owns its binding
     * @throws HilosException When checking or continuing a restart fails
     * @throws LogicException When a declared cost is invalid
     */
    private function advanceDrainRestarts(int $budget, Closure $bound): void
    {
        foreach (array_slice($this->drainRestartSearches, 0, $budget, true) as $id => $work) {
            if ($budget <= 0 || !$bound()) {
                break;
            }
            if (($this->drainRestartSearches[$id] ?? null) !== $work) {
                continue;
            }
            $selection = $work->selection;
            $intent = $selection->restart;
            if ($this->plannedMoveWithoutOrder((string)$id) !== $intent || $this->returnsPlannedMove((string)$id) !== $work->returning
                || !$intent->drain->mayContinue()) {
                --$budget;
                unset($this->drainRestartSearches[$id]);
                continue;
            }
            if (!$this->continuesPlacementSelection($selection)) {
                --$budget;
                unset($this->drainRestartSearches[$id]);
                if (!$work->returning) {
                    $this->placeRestartFallback($work->agentType, $work->agentIndex, $selection, new DrainPlacementChoice(null));
                } elseif (!$selection->transferredFailover && $this->ownsLocalPlacementAuthority()) {
                    unset($this->restartsElsewhere[$id]);
                    $this->replyToInterruptedRestart($work->agentType, $work->agentIndex, self::PLACEMENT_SUPERSEDED_REASON, $intent);
                }
                continue;
            }
            try {
                $work->search ??= $this->drainPlacementSearch(
                    $work->agentType, $work->agentIndex, $this->restartsElsewhere[$id]['host'], $intent->drain->excluded,
                    diagnose: $work->namedTarget === null, namedTarget: $work->namedTarget, returning: $work->returning,
                );
                $choice = $work->search->advance($budget, $bound);
            } catch (EventLoopException $failure) {
                $work->search = null;
                throw $failure;
            } catch (Throwable $failure) {
                $work->search = null;
                $choice = new DrainPlacementChoice(null, fault: $failure);
            }
            if (($this->drainRestartSearches[$id] ?? null) !== $work || !$bound()) {
                break;
            }
            unset($this->drainRestartSearches[$id]);
            if ($choice === null || $work->search?->isCurrent() === false || ($choice->fit !== null && !$this->drainFitIsCurrent($choice->fit))) {
                $this->drainRestartSearches[$id] = $work;
                continue;
            }
            if ($work->returning) {
                if ($choice->returnFit !== null) {
                    $this->orderMoveReturn($work->agentType, $work->agentIndex, $selection, $choice->returnFit);
                    if ($this->hostedPlacement !== null) {
                        $budget = $this->advanceDrainHostedAdmissions($this->hostedPlacement, $budget, $bound);
                    }
                } elseif ($this->continuesPlacementSelection($selection)) {
                    $this->failMoveReturn($work->agentType, $work->agentIndex, $choice->fault?->getMessage());
                }
                continue;
            }
            if ($work->namedTarget === null) {
                $this->placeRestartFallback($work->agentType, $work->agentIndex, $selection, $choice, $work->search);
                continue;
            }
            if ($choice->fit !== null) {
                $this->placeFirstDrainAssignment($work->agentType, $work->agentIndex, $selection, $work->namedTarget, $choice->fit);
            } else {
                $this->placeRestartFallback($work->agentType, $work->agentIndex, $selection);
            }
        }
    }

    /**
     * @param string $agentType Address whose source Stop settled
     * @param ?string $agentIndex Indexed instance, if any
     * @param PlacementSelection $selection Continuation that still owns the first assignment
     * @param string $target Named destination of the stopped move
     * @param ?DrainPlacementFit $fit Paid evidence for the first destination
     * @throws EventLoopException When the fallback cannot arm its retry
     */
    private function placeFirstDrainAssignment(
        string $agentType, ?string $agentIndex, PlacementSelection $selection, string $target, ?DrainPlacementFit $fit,
    ): void {
        if ($this->plannedMoveWithoutOrder($selection->agentId) !== $selection->restart
            || $this->returnsPlannedMove($selection->agentId) || !$this->continuesPlacementSelection($selection)
            || !$selection->restart->drain->mayContinue()) {
            return;
        }
        if ($fit === null || !$this->drainFitIsCurrent($fit)) {
            $this->queueDrainRestart($agentType, $agentIndex, $selection, $target);
            return;
        }
        if ($this->hostedPlacement !== null) {
            $selection->resumeHostedPlacement = fn () => $this->placeFirstDrainAssignment($agentType, $agentIndex, $selection, $target, $fit);
        }
        try {
            $this->placeOnNamedNode($agentType, $agentIndex, $target, null, null, namedRestartTarget: true, selection: $selection, fit: $fit);
        } catch (EventLoopPollException $failure) {
            throw $failure;
        } catch (Throwable) {
            // The first destination refused synchronously. The fallback still owns the address.
        }
        if (!$this->restartStillNeedsAssignment($selection) || $this->returnsPlannedMove($selection->agentId)) {
            return;
        }
        if ($this->hostedPlacement?->isWaiting($selection->agentId)) {
            $this->recordHeldMove($agentType, $agentIndex, $selection);
        } elseif ($this->continuesPlacementSelection($selection) && !$this->drainFitIsCurrent($fit)) {
            $this->queueDrainRestart($agentType, $agentIndex, $selection, $target);
        } else {
            $this->placeRestartFallback($agentType, $agentIndex, $selection);
        }
    }

    /**
     * Resumes a planned move that has stopped its source and has no order out, from what the move itself remembers.
     *
     * A selection kept across a wait goes stale with facts that are not the move's end: a failover deadline
     * dropped with its record, the departure of a node whose order was taken back. So a wake reads the address
     * anew. A failed move orders the agent back to its source, a copy that another placement put at the address
     * ends the move, and otherwise the policy picks again, never the source.
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index
     * @param PlacementRestartIntent $intent Move that left this wake behind
     * @throws EventLoopException When the caller deadline cannot be canceled, or the return of the move cannot arm a retry
     */
    private function continuePlannedMove(string $agentType, ?string $agentIndex, PlacementRestartIntent $intent): void
    {
        $agentId = $this->agentId($agentType, $agentIndex);
        if ($this->plannedMoveWithoutOrder($agentId) !== $intent) {
            return;
        }
        if ($this->returnsPlannedMove($agentId)) {
            $this->orderMoveReturn($agentType, $agentIndex);
            return;
        }
        $selection = $this->placementSelection($agentId, $this->bindingGeneration);
        if ($selection->record?->state->hostsAgent()) {
            unset($this->restartsElsewhere[$agentId]);
            $this->replyToInterruptedRestart($agentType, $agentIndex, self::PLACEMENT_SUPERSEDED_REASON, $intent);
            return;
        }
        $selection->restart = $intent;
        $this->trackPlacementContinuation($selection);
        $this->placeRestartFallback($agentType, $agentIndex, $selection);
    }

    /**
     * Pins the order before entering a port that can reply on the same stack.
     *
     * @param PlacementRecord $order Replacement about to be offered to its host
     * @param PlacementSelection $selection Selection that owns the restart, if one is active
     */
    private function trackRestartAssignment(PlacementRecord $order, PlacementSelection $selection): void
    {
        $agentId = $order->agentId();
        if ($selection->restart !== null && ($this->restartsElsewhere[$agentId]['intent'] ?? null) === $selection->restart) {
            $this->restartsElsewhere[$agentId]['target'] = $order->nodeId;
            $this->restartsElsewhere[$agentId]['assignment'] = $order->placementId;
            $this->restartsElsewhere[$agentId]['rejoin'] = null;
        }
    }

    /**
     * @param PlacementSelection $selection Selection carrying the original move
     * @return bool Whether that move still awaits its first accepted assignment
     */
    private function restartStillNeedsAssignment(PlacementSelection $selection): bool
    {
        $agentId = $selection->agentId;
        return !$selection->transferredFailover
            && $selection->restart !== null && ($this->restartsElsewhere[$agentId]['intent'] ?? null) === $selection->restart
            && !$this->isRestartAssignment($this->registry->get($agentId));
    }

    /**
     * @param string $agentId Address of the operator's pending move
     * @param ?PlacementRecord $record Assignment still held by the old host
     * @return bool Whether rejoin or failover still owes that move the old host's stop
     */
    private function awaitsRestartStop(string $agentId, ?PlacementRecord $record): bool
    {
        $move = $this->restartsElsewhere[$agentId] ?? null;
        return $move !== null && !$move['direct'] && !$move['placing'] && $record?->nodeId === $move['host']
            && $record->state->hostsAgent()
            && ($move['order'] === null ? $record->placementId === null : $move['order']->equals($record->placementId))
            && ($this->peerStops[$agentId] ?? null)?->matches($record) === true;
    }

    /**
     * @param ?PlacementRecord $record Assignment identified by an already-checked fact
     * @return bool Whether the record is the operator's current replacement
     */
    private function isRestartAssignment(?PlacementRecord $record): bool
    {
        if ($record === null || !$record->state->hostsAgent()) {
            return false;
        }
        $move = $this->restartsElsewhere[$record->agentId()] ?? null;
        return ($move['placing'] ?? false) && $move['target'] === $record->nodeId
            && ($move['assignment']?->equals($record->placementId) ?? false);
    }

    /**
     * @param PlacementRecord $order Exact replacement whose outcome was established
     * @param ?string $failure Diagnosis, or null after worker proof
     * @param bool $superseded Whether that diagnosis is another placement owning the address now
     * @param bool $unstopped Whether the failed order may have left work running, so a planned move first stops it
     * @throws EventLoopException When a live restart caller deadline cannot be canceled, or the return of a planned move cannot arm a retry
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws RtCollectionNotReadableException When the restart reply cannot read the runtime roster
     */
    private function finishRestartAssignment(
        PlacementRecord $order, ?string $failure = null, bool $superseded = false, bool $unstopped = false,
    ): void {
        $agentId = $order->agentId();
        $move = $this->restartsElsewhere[$agentId];
        $intent = $move['intent'];
        if ($intent->drain?->mayContinue() === false) {
            unset($this->restartsElsewhere[$agentId]);
            $this->replyToInterruptedRestart($order->agentType, $order->agentIndex, self::PLACEMENT_SUPERSEDED_REASON, $intent);
            $this->drains?->changed($agentId);
            return;
        }
        if ($failure !== null && !$superseded && $intent->ended !== null && $move['returning'] === null) {
            // The first proven failure of a planned move is not its end: the agent goes back to its source.
            $this->beginMoveReturn($order->agentType, $order->agentIndex, $failure, $unstopped ? $order : null);
            return;
        }
        if ($failure === null && $intent->drain !== null) {
            $intent->drain->confirmed = $order->placementId;
        }
        unset($this->restartsElsewhere[$agentId]);
        if ($failure !== null && $superseded) {
            $this->replyToInterruptedRestart($order->agentType, $order->agentIndex, $failure, $intent);
        } elseif ($failure !== null) {
            $this->replyToRestartFailure($order->agentType, $order->agentIndex, $failure, $intent->reply);
        } elseif ($move['returning'] !== null) {
            $this->endPlannedMove(
                $agentId, $intent->ended, new MoveEnd(MoveOutcome::Returned, $order->nodeId, reason: $move['returning']),
            );
        } elseif ($intent->reply !== null) {
            ($intent->reply)($order->nodeId, null);
        } else {
            $this->restartSink->onRestartPlaced($order->agentType, $order->agentIndex, $order->nodeId);
        }
    }

    /**
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index
     * @param string $failure Reason the restart did not finish
     * @param ?Closure(?string, ?string): void $reply Completion scoped to the original operator
     * @throws EventLoopException When a live restart caller deadline cannot be canceled
     */
    private function replyToRestartFailure(string $agentType, ?string $agentIndex, string $failure, ?Closure $reply): void
    {
        if (trim($failure) === '') {
            $failure = self::PLACEMENT_FAILURE_WITHOUT_REASON;
        }
        if ($reply !== null) {
            $reply(null, $failure);
        } else {
            $this->restartSink->onRestartNotPlaced($agentType, $agentIndex, $failure);
        }
    }

    /**
     * Answers a restart whose address something else took over. Only a planned move tells this from a
     * restart that failed: the agent is not left to the ordinary retry on its account.
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index
     * @param string $reason What took the address over
     * @param PlacementRestartIntent $intent Restart already removed from the pending ones
     * @throws EventLoopException When a live restart caller deadline cannot be canceled
     */
    private function replyToInterruptedRestart(string $agentType, ?string $agentIndex, string $reason, PlacementRestartIntent $intent): void
    {
        if ($intent->ended !== null) {
            $this->endPlannedMove(
                $this->agentId($agentType, $agentIndex), $intent->ended, new MoveEnd(MoveOutcome::Interrupted, reason: $reason),
            );
        } else {
            $this->replyToRestartFailure($agentType, $agentIndex, $reason, $intent->reply);
        }
    }

    /**
     * @param string $agentId Address being moved
     * @param Closure(MoveEnd): void $ended Caller of the move
     * @return Closure(?string, ?string): void Restart completion that tells the caller where the restart itself led
     */
    private function plannedMoveReply(string $agentId, Closure $ended): Closure
    {
        return function (?string $nodeId, ?string $failure) use ($agentId, $ended): void {
            $this->endPlannedMove($agentId, $ended, $failure === null
                ? new MoveEnd(MoveOutcome::Moved, $nodeId) : new MoveEnd(MoveOutcome::Waiting, reason: $failure));
        };
    }

    /**
     * The one way out of a planned move. Its memory is already gone, so the caller may open the next one.
     *
     * @param string $agentId Address that was being moved
     * @param Closure(MoveEnd): void $ended Caller of the move
     * @param MoveEnd $end How the move ended
     */
    private function endPlannedMove(string $agentId, Closure $ended, MoveEnd $end): void
    {
        Logger::info("Planned move of '{$agentId}' " . match ($end->outcome) {
            MoveOutcome::Moved => "done: it runs on '{$end->nodeId}'",
            MoveOutcome::CalledOff => "called off: its worker on '{$end->nodeId}' is busy",
            MoveOutcome::Returned => "returned it to '{$end->nodeId}': {$end->reason}",
            MoveOutcome::Waiting => "left it waiting for a node: {$end->reason}",
            MoveOutcome::Interrupted => "interrupted: {$end->reason}",
        });
        $ended($end);
    }

    /**
     * Ends a planned move whose address something else took over, on a path that has more to do than hear its caller out.
     *
     * @param string $agentId Address that was being moved
     * @param Closure(MoveEnd): void $ended Caller of the move
     * @param string $reason What took the address over
     * @throws EventLoopPollException When native polling fails while the caller reacts
     */
    private function interruptPlannedMove(string $agentId, Closure $ended, string $reason): void
    {
        $this->endPlannedMoveGuarded($agentId, $ended, new MoveEnd(MoveOutcome::Interrupted, reason: $reason));
    }

    /**
     * Ends a planned move and logs what its caller raises, so the path goes on with its own work.
     *
     * @param string $agentId Address that was being moved
     * @param Closure(MoveEnd): void $ended Caller of the move
     * @param MoveEnd $end How the move ended
     * @throws EventLoopPollException When native polling fails while the caller reacts
     */
    private function endPlannedMoveGuarded(string $agentId, Closure $ended, MoveEnd $end): void
    {
        try {
            $this->endPlannedMove($agentId, $ended, $end);
        } catch (EventLoopPollException $raised) {
            throw $raised;
        } catch (Throwable $raised) {
            Logger::error("The end of the planned move of '{$agentId}' was not handled: {$raised->getMessage()}");
        }
    }

    /**
     * @param string $agentId Address a placement or a retry is about to take
     * @return bool Whether a planned move that failed still decides there, so only its source may get the agent
     */
    private function returnsPlannedMove(string $agentId): bool
    {
        return ($this->restartsElsewhere[$agentId]['returning'] ?? null) !== null;
    }

    /**
     * Turns the proven failure of a planned move into its one order back to the source.
     *
     * The failed order stops being the move's assignment, so nothing it reports later ends the move,
     * and from here on neither the policy nor the retry places the agent. An order whose handler
     * failed may have left work running: its stop goes out first and the return waits for the answer.
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index
     * @param string $reason Why the start elsewhere failed
     * @param ?PlacementRecord $unstopped Failed order that has to be stopped before the agent goes back
     * @param ?DrainPlacementFit $fit Source candidate prepared by the no-fit selection
     * @throws EventLoopException When native polling fails or the waiting record of a failed return cannot arm its retry
     */
    private function beginMoveReturn(
        string $agentType, ?string $agentIndex, string $reason, ?PlacementRecord $unstopped = null, ?DrainPlacementFit $fit = null,
    ): void {
        $agentId = $this->agentId($agentType, $agentIndex);
        $move = $this->restartsElsewhere[$agentId];
        $move['returning'] = trim($reason) === '' ? self::PLACEMENT_FAILURE_WITHOUT_REASON : $reason;
        $move['stopping'] = $unstopped?->placementId;
        if ($move['intent']->drain !== null) {
            $move['intent']->drain->cleanup = $unstopped;
        }
        if ($move['intent']->drain !== null && $this->policy instanceof BestFitPlacementPolicy) {
            $move['intent']->drain->returnCapacityRevision = $this->capacityReleaseRevision;
        }
        $move['target'] = $move['host'];
        $move['assignment'] = null;
        $move['rejoin'] = null;
        $this->restartsElsewhere[$agentId] = $move;
        Logger::info("Planned move of '{$agentId}' failed, the agent goes back to '{$move['host']}': {$move['returning']}");
        if ($unstopped === null) {
            $this->orderMoveReturn($agentType, $agentIndex, fit: $fit);
            return;
        }
        $intent = $move['intent'];
        try {
            $this->revokePeerPlacement($agentType, $agentIndex, $unstopped->nodeId, failedOrder: $unstopped->placementId,
                failedOrderStopped: function (PeerRequestOutcome $outcome, PeerStopAgentDTO $stop) use ($unstopped, $intent): void {
                    $this->settleMoveReturnStop($unstopped, $intent, $stop, $outcome);
                });
        } catch (EventLoopPollException $raised) {
            throw $raised;
        } catch (Throwable $raised) {
            if (($this->restartsElsewhere[$agentId]['intent'] ?? null) === $intent) {
                $this->failMoveReturn(
                    $agentType, $agentIndex, "the stop of its failed start on node '{$unstopped->nodeId}' was not sent: {$raised->getMessage()}",
                );
            }
        }
    }

    /**
     * @param PlacementRecord $failed Order of the move whose handler failed
     * @param PlacementRestartIntent $intent Move that waits for the stop of that order
     * @param PeerStopAgentDTO $stop Exact command sent to clean up the failed order
     * @param PeerRequestOutcome $outcome How the stop ended on the submitting session
     * @throws EventLoopException When native polling fails or the waiting record of a failed return cannot arm its retry
     */
    private function settleMoveReturnStop(
        PlacementRecord $failed, PlacementRestartIntent $intent, PeerStopAgentDTO $stop, PeerRequestOutcome $outcome,
    ): void {
        $agentId = $failed->agentId();
        $move = $this->restartsElsewhere[$agentId] ?? null;
        if ($move === null || $move['intent'] !== $intent || !$failed->placementId->equals($move['stopping'])) {
            return;
        }
        $this->restartsElsewhere[$agentId]['stopping'] = null;
        $status = $outcome->reply;
        if ($outcome->outcome === DeliveryOutcome::Done && $status instanceof PeerAgentStatusDTO
            && $status->state === PlacementState::Stopped && $status->stopId === $stop->stopId
            && $status->authorityTerm === $stop->authorityTerm && $status->agentType === $failed->agentType
            && $status->agentIndex === $failed->agentIndex && $status->answersOrder($failed->placementId)) {
            if ($intent->drain !== null) {
                $intent->drain->cleanup = null;
            }
            $this->orderMoveReturn($failed->agentType, $failed->agentIndex);
        } else {
            // A copy may still run under the failed order, so the agent is started nowhere on the move's account.
            $this->failMoveReturn(
                $failed->agentType, $failed->agentIndex, "the stop of its failed start on node '{$failed->nodeId}' was not confirmed",
            );
        }
    }

    /**
     * Orders the agent of a failed planned move back to its source, once and to that node only.
     *
     * The order reads as the move's assignment, so its worker's confirmation, its failure and the
     * loss of its node end the move the way they end any other. A peer hears which stopped order
     * it takes back; this node, as the source, starts the agent itself. A source closed to new work
     * still takes its own agent back. One that cannot - offline, full or without a tag it needs -
     * leaves it to the ordinary retry, and so does an order the mesh could not carry.
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index
     * @param ?PlacementSelection $selection Empty address left by the stop of another copy, when the caller holds one
     * @param ?DrainPlacementFit $fit Source candidate prepared by the no-fit selection
     * @throws EventLoopException When native polling fails or the waiting record of a failed return cannot arm its retry
     */
    private function orderMoveReturn(
        string $agentType, ?string $agentIndex, ?PlacementSelection $selection = null, ?DrainPlacementFit $fit = null,
    ): void {
        $agentId = $this->agentId($agentType, $agentIndex);
        $move = $this->restartsElsewhere[$agentId] ?? null;
        $record = $this->registry->get($agentId);
        if ($move === null || $move['returning'] === null || $move['stopping'] !== null || $this->isRestartAssignment($record)
            || !$this->isLeader || !$this->ownsLocalPlacementAuthority() || $move['intent']->drain?->mayContinue() === false) {
            return;
        }
        if ($record?->state === PlacementState::Stopped && $record->nodeId !== null) {
            // Another copy the target still reports owes its stop first; the confirmation comes back here.
            return;
        }
        if (isset($this->offlineDepartures[$move['host']])) {
            $this->failMoveReturn($agentType, $agentIndex, "its source node '{$move['host']}' is offline");
            return;
        }
        $intent = $move['intent'];
        $selection ??= $this->placementSelection($agentId, $this->bindingGeneration);
        $selection->restart = $intent;
        $this->trackPlacementContinuation($selection);
        if ($intent->drain !== null && $this->policy instanceof BestFitPlacementPolicy
            && ($fit === null || !$this->drainFitIsCurrent($fit))) {
            $this->queueDrainRestart($agentType, $agentIndex, $selection, $move['host'], returning: true);
            return;
        }
        if ($this->hostedPlacement !== null) {
            $selection->resumeHostedPlacement = fn () => $this->orderMoveReturn($agentType, $agentIndex,
                $this->usesDrainHostedProof($selection) && $this->continuesPlacementSelection($selection) ? $selection : null, $fit);
        }
        $refused = false;
        try {
            $this->placeOnNamedNode(
                $agentType, $agentIndex, $move['host'], null, null, selection: $selection, restores: $move['order'], fit: $fit,
            );
        } catch (EventLoopPollException $raised) {
            throw $raised;
        } catch (Throwable $raised) {
            $refused = true;
            Logger::warning("Planned move of '{$agentId}' could not order it back to '{$move['host']}': {$raised->getMessage()}");
        }
        if (($this->restartsElsewhere[$agentId]['intent'] ?? null) !== $intent || $this->isRestartAssignment($this->registry->get($agentId))) {
            return;
        }
        if (!$refused && $this->hostedPlacement?->isWaiting($agentId)) {
            $this->recordHeldMove($agentType, $agentIndex, $selection);
            return;
        }
        if (!$refused && $fit !== null && !$this->drainFitIsCurrent($fit) && $this->continuesPlacementSelection($selection)) {
            $this->queueDrainRestart($agentType, $agentIndex, $selection, $move['host'], returning: true);
            return;
        }
        $this->failMoveReturn($agentType, $agentIndex);
    }

    /**
     * Keeps the agent of a held planned move in the registry as waiting for a node.
     *
     * A stop has emptied its address and no order is out, so without this record the next leader
     * would not know that the agent exists. It inherits the record and places the agent as any other
     * waiting one. In this term the move still decides the address: the record belongs to its selection.
     * An address that already has a record keeps it, and an operator's restart leaves none.
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index
     * @param PlacementSelection $selection Held selection of the restart
     */
    private function recordHeldMove(string $agentType, ?string $agentIndex, PlacementSelection $selection): void
    {
        if ($this->registry->get($selection->agentId) !== null || $this->plannedMoveWithoutOrder($selection->agentId) !== $selection->restart) {
            return;
        }
        $selection->record = new PlacementRecord(
            $agentType, $agentIndex, null, PlacementState::Unplaced, 'a planned move has stopped the agent and no node is named yet',
        );
        $this->registry->put($selection->record);
    }

    /**
     * Ends a planned move whose agent could not go back: the ordinary retry owns it from here.
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index
     * @param ?string $reason Why no order went back; null when the refused attempt has left its own waiting record
     * @param bool $guarded Whether the path has other agents to serve, so an exception of the move's caller is logged
     * @throws PlacementRetryRegistrationException When the retry of the waiting record cannot be armed
     * @throws EventLoopPollException When the native poll fails during retry registration or while a guarded caller reacts
     */
    private function failMoveReturn(string $agentType, ?string $agentIndex, ?string $reason = null, bool $guarded = false): void
    {
        $agentId = $this->agentId($agentType, $agentIndex);
        $intent = $this->restartsElsewhere[$agentId]['intent'];
        $ended = $intent->ended;
        $host = $this->restartsElsewhere[$agentId]['host'];
        unset($this->restartsElsewhere[$agentId]);
        $record = $this->registry->get($agentId);
        $waiting = $record === null || $this->isWaiting($record);
        if ($reason === null && $record !== null && $waiting) {
            $reason = $record->reason;
        }
        $told = $reason ?? "the agent could not be ordered back to node '{$host}'";
        try {
            if ($waiting && $record?->reason !== $told) {
                $this->recordFailure($record?->nodeId, new PlacementRefusalSnapshot($agentType, $agentIndex, $told, []));
            } elseif ($record?->state === PlacementState::Unplaced && $intent->drain?->returnCapacityRevision !== null
                && $this->registry->capacityReleaseRevision() > $intent->drain->returnCapacityRevision) {
                // A capacity event consumed during the narrow return is still available to the ordinary retry.
                $now = $this->placementTime();
                $this->retryAt[$agentId] = $now;
                $this->retryTriggers[$agentId] = self::RETRY_CAPACITY_RELEASED;
                $this->armTimer(PlacementDuty::Retry, $agentId, $now);
            }
        } finally {
            $this->queuePlacementDiagnosis($agentId);
            $end = new MoveEnd(MoveOutcome::Waiting, reason: $told);
            if ($guarded) {
                $this->endPlannedMoveGuarded($agentId, $ended, $end);
            } else {
                $this->endPlannedMove($agentId, $ended, $end);
            }
        }
    }

    /**
     * Retires the replacement before the reply. A different hosted order first owes its stop.
     *
     * @param PlacementRecord $order Exact replacement that no longer has a worker
     * @param ?PeerPlacedAgentEntry $remaining Different hosted order still requiring a stop
     * @param bool $reconciling Whether the caller is about to try another placement
     * @param ?Throwable $replyFailure First report reply failure to rethrow after its placement effects
     * @return PlacementRecord Failed or stop-pending record installed before answering the operator
     * @throws EventLoopException When a placement or caller deadline cannot be updated
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws RtCollectionNotReadableException When the restart reply cannot read the runtime roster
     */
    private function loseRestartAssignment(
        PlacementRecord $order,
        ?PeerPlacedAgentEntry $remaining = null,
        bool $reconciling = false,
        ?Throwable &$replyFailure = null,
    ): PlacementRecord {
        $generation = $this->authorityGeneration;
        $agentId = $order->agentId();
        $reason = 'its worker was lost';
        if ($remaining === null) {
            $retired = $this->recordFailure(
                $order->nodeId,
                new PlacementRefusalSnapshot($order->agentType, $order->agentIndex, $reason, []),
                $order->placementId,
            );
        } else {
            $retired = $this->holdForReportedStop($order, $remaining->placementId);
        }
        if (!$this->isCurrentPass($generation) || $this->registry->get($agentId) !== $retired || !$this->isRestartAssignment($order)) {
            return $retired;
        }
        try {
            $this->finishRestartAssignment($order, $reason);
        } catch (EventLoopPollException $raised) {
            throw $raised;
        } catch (Throwable $raised) {
            if (!$reconciling) {
                throw $raised;
            }
            $replyFailure ??= $raised;
        } finally {
            if (!$reconciling && $this->isCurrentPass($generation)) {
                $this->answerPlacementDiagnosis($retired);
            }
        }
        return $retired;
    }

    /**
     * Holds placement demand until the reported writer has stopped and its RT writes are settled.
     *
     * @param PlacementRecord $order Assignment the host no longer reports
     * @param ?PlacementId $remainingOrder Hosted order that still owes a stop
     * @return PlacementRecord Stop-pending record for that hosted order
     */
    private function holdForReportedStop(PlacementRecord $order, ?PlacementId $remainingOrder): PlacementRecord
    {
        $retired = new PlacementRecord(
            $order->agentType, $order->agentIndex, $order->nodeId, PlacementState::Stopped,
            placementId: $remainingOrder,
        );
        $this->afterStopTargets[$order->agentId()] = new PlacementRecord(
            $order->agentType, $order->agentIndex, null, PlacementState::Placing,
        );
        $this->registry->put($retired);
        return $retired;
    }

    /**
     * @param string $nodeId Node that supplied the start or refusal
     * @param PeerAgentStatusDTO $frame Placement status being checked
     * @param ?PlacementRecord $current Current record for the agent
     * @return bool Whether this result can be applied to the current registry
     */
    private function acceptsPlacementStatus(string $nodeId, PeerAgentStatusDTO $frame, ?PlacementRecord $current): bool
    {
        if ($frame->state === PlacementState::Stopped) {
            $stop = $this->peerStops[$this->agentId($frame->agentType, $frame->agentIndex)] ?? null;
            if ($stop?->matches($current)) {
                return $nodeId === $stop->nodeId && $frame->authorityTerm === $stop->order->authorityTerm
                    && $frame->stopId === $stop->order->stopId && $frame->answersOrder($stop->order->placementId);
            }
            if ($frame->stopId !== null || $current?->state === PlacementState::Stopped) {
                return false;
            }
            if ($current?->placementId === null) {
                return $frame->placementId === null && ($current?->nodeId === null || $current->nodeId === $nodeId);
            }
            return $current->nodeId === $nodeId && $current->state->hostsAgent()
                && $frame->authorityTerm === $this->leaderTerm && $current->placementId->equals($frame->placementId)
                && (!isset($this->restartsElsewhere[$current->agentId()]) || $this->isRestartAssignment($current));
        }
        if ($frame->state !== PlacementState::Started && $frame->state !== PlacementState::Failed) {
            return true;
        }
        if ($frame->placementId === null) {
            return $current?->placementId === null || ($frame->state === PlacementState::Started
                && ($current->state === PlacementState::Stopped || ($current->state->hostsAgent() && $current->nodeId !== $nodeId)));
        }
        if ($frame->authorityTerm !== $this->leaderTerm || $current === null
            || $frame->placementId->term > $this->leaderTerm) {
            return false;
        }
        if ($frame->state === PlacementState::Started && $current->state === PlacementState::Stopped
            && $current->nodeId === $nodeId && $current->placementId !== null) {
            return $current->placementId->equals($frame->placementId);
        }
        if ($frame->state === PlacementState::Started && ($current->state === PlacementState::Stopped
            || ($current->state->hostsAgent() && $current->nodeId !== $nodeId))) {
            // The ordinary stop path can still fence a different host. A stopped tombstone
            // cannot be a newer live assignment on the reporting node.
            return true;
        }

        return $current->nodeId === $nodeId && $current->state->hostsAgent() && $frame->placementId->equals($current->placementId);
    }

    /**
     * Peers announce the highest term known to placement so masters that all restarted
     * can elect above the term a surviving node took orders from (HIL-2368).
     *
     * @return int Highest term recorded by this node's placement, or zero when it knows none
     */
    public function highestKnownTerm(): int
    {
        $term = max(
            $this->leaderTerm,
            $this->placingAuthorityTerm ?? 0,
            $this->releasedAuthorityTerm ?? 0,
            $this->retainedSnapshot?->term ?? 0,
            $this->acceptedPlacementSnapshot?->term ?? 0,
        );
        foreach ($this->hosted as $record) {
            $term = max($term, $record->placementId?->term ?? 0);
        }

        return $term;
    }

    /**
     * Membership directs new commands. An accepted order still answers to the master that holds it.
     *
     * @param string $nodeId Placing master captured with the order
     * @param int $term Authority under which it holds the work
     * @param bool $stopReport Whether a settled stop needs a reachable recipient
     * @return bool Whether the captured placement authority still applies
     */
    private function retainsPlacingAuthority(string $nodeId, int $term, bool $stopReport = false): bool
    {
        if ($this->usesMembershipLeadership()) {
            return $stopReport ? $this->canReportToPlacingLeader($nodeId, $term) : $this->isPlacingAuthority($nodeId, $term);
        }
        return $stopReport ? $this->acceptsLeaderCommand($nodeId, $term) : $this->acceptsAuthority($nodeId, $term);
    }

    /**
     * @param string $nodeId Master whose placement was accepted
     * @param int $term Term in which it holds the work
     * @return bool Whether the slave still answers to that master for this term
     */
    public function isPlacingAuthority(string $nodeId, int $term): bool
    {
        return $this->placingLeaderId === $nodeId && $this->placingAuthorityTerm === $term;
    }

    /**
     * @param string $nodeId Master expecting the result of accepted work
     * @param int $term Placement term captured on acceptance
     * @return bool Whether the same placing master remains reachable outside a self-fence
     */
    private function canReportToPlacingLeader(string $nodeId, int $term): bool
    {
        return $this->isPlacingAuthority($nodeId, $term) && $this->selfFenceDeadline === null && !isset($this->offlineDepartures[$nodeId]);
    }

    /** @return bool Whether a slave's membership reader has been installed */
    private function usesMembershipLeadership(): bool
    {
        try {
            return Hilos::$cluster?->leadership() instanceof MembershipLeadership;
        } catch (EnvException) {
            // With no installed reader, the original placement checks apply.
            return false;
        }
    }

    /**
     * @param string $nodeId Sender claiming this term's existing authority
     * @param int $term Term carried by the incoming frame
     * @return bool Whether the sender already owns that term
     */
    public function acceptsLeaderCommand(string $nodeId, int $term): bool
    {
        if ($this->isLeader || isset($this->offlineDepartures[$nodeId])
            || ($this->releasedAuthorityTerm !== null && $term <= $this->releasedAuthorityTerm)
            || ($this->placingAuthorityTerm !== null && $term < $this->placingAuthorityTerm)) {
            return false;
        }
        try {
            $leadership = Hilos::$cluster?->leadership();
        } catch (EnvException $failure) {
            Logger::warning("Cannot confirm placement command authority: {$failure->getMessage()}");
            return false;
        }
        if ($leadership instanceof LeadershipTerm) {
            return $leadership->leaderId() === $nodeId && $leadership->term() === $term;
        }

        return $this->placingLeaderId === $nodeId && $this->placingAuthorityTerm === $term;
    }

    /**
     * @param ?Leadership $leadership Local role or consensus view
     * @return ?int Authority term carried by this turn, when known
     */
    private function commandAuthorityTerm(?Leadership $leadership): ?int
    {
        return $leadership instanceof LeadershipTerm ? $leadership->term() : $this->placingAuthorityTerm;
    }

    /**
     * @param string $nodeId Leader claiming authority
     * @param int $term Authority term on the incoming order
     * @return bool Whether it may take over placement on this node
     */
    private function acceptsAuthority(string $nodeId, int $term): bool
    {
        if ($this->isLeader || ($this->releasedAuthorityTerm !== null && $term <= $this->releasedAuthorityTerm)) {
            return false;
        }
        try {
            $leadership = Hilos::$cluster?->leadership();
        } catch (EnvException $failure) {
            Logger::warning("Cannot confirm placement authority: {$failure->getMessage()}");
            return false;
        }
        if ($leadership instanceof LeadershipTerm && ($term < $leadership->term()
            || ($term === $leadership->term() && $leadership->leaderId() !== null && $leadership->leaderId() !== $nodeId))) {
            return false;
        }

        return $this->placingAuthorityTerm === null || $term > $this->placingAuthorityTerm
            || ($term === $this->placingAuthorityTerm && $nodeId === $this->placingAuthorityNodeId);
    }

    /**
     * Node side: withdraw the admitted claim and fence work held by the releasing leader.
     *
     * That leader leads no more, so it is forgotten - its return says nothing, as after a lost
     * quorum - and placed work is fenced unless a leader takes it over ({@see answerTo()}) or this
     * node leads ({@see onBecameLeader()}). A release by a successor that has yet to take over
     * closes its term to new orders and leaves the current owner's work in place. The frame is
     * lost only with its session, and the end of the leader's session arms the isolation fence
     * anyway (HIL-1287).
     *
     * A node hosting nothing only forgets the leader, and a deadline already armed is not moved,
     * nor is what armed it.
     *
     * @param string $fromNodeId Id of the node that stopped leading
     * @param float $now Local monotonic observation in seconds
     * @param ?int $term Observed term carried by a membership change
     * @param ?int $revokedTerm Term of the exact admitted leadership claim that was withdrawn
     * @throws EventLoopException When a native placement deadline cannot be armed
     */
    public function onPlacementRelease(string $fromNodeId, float $now, ?int $term = null, ?int $revokedTerm = null): void
    {
        if ($revokedTerm !== null && !$this->isLeader) {
            $this->releasedAuthorityTerm = max($this->releasedAuthorityTerm ?? 0, $revokedTerm);
        }
        $fencingTerm = $revokedTerm ?? $term;
        if ($fromNodeId !== $this->placingLeaderId || ($fencingTerm !== null && $fencingTerm < $this->placingAuthorityTerm)) {
            return;
        }

        $this->releasedAuthorityTerm = max($this->releasedAuthorityTerm ?? 0, $this->placingAuthorityTerm);
        $this->placingLeaderId = null;
        $this->isolatedHostedFacts = [];
        $this->signalStartHints = [];
        ++$this->authorityGeneration;
        $this->refuseLocalPlaceReplies();
        $this->retirePlacementProofs();
        if ($this->hostsPlacedWork() && $this->selfFenceDeadline === null) {
            $this->selfFenceDeadline = $now + $this->slaveWorkGraceSec;
            $this->armTimer(PlacementDuty::SelfFence, $this->selfNodeId, $this->selfFenceDeadline);
            $this->selfFenceCause = "placing leader '{$fromNodeId}' stopped leading";
            Logger::info("Self-fence armed: {$this->selfFenceCause}, {$this->placedCount()} placed agent(s) stop in "
                . sprintf('%.1f', $this->slaveWorkGraceSec) . 's unless a leader takes them over');
        }
        $this->holdWake?->__invoke(null);
    }

    /**
     * Leader side: places an agent another node asked for, having been unable to address it.
     *
     * The receiving end of {@see requirePlacement()}. Only the current leader can serve the ask.
     *
     * @param string $fromNodeId Id of the node that asked
     * @param PeerPlacementRequestDTO $frame Received placement-request frame
     * @param PeerRequestReply $reply Handle for this particular ask
     * @throws Throwable When an isolated attempt fails before preparing this reply, or the native poll fails
     */
    public function onPlacementRequest(string $fromNodeId, PeerPlacementRequestDTO $frame, PeerRequestReply $reply): void
    {
        if (!$this->isLeader || $frame->authorityTerm !== $this->leaderTerm) {
            $reply->refuse(DeliveryRefusalReason::NotLeader);
            return;
        }

        $agentId = $this->agentId($frame->agentType, $frame->agentIndex);
        $key = spl_object_id($reply);
        $reply->defer(fn () => $this->forgetPlacementAsker($agentId, $key));
        $this->rememberPlacementAsker($agentId, $reply);
        try {
            $this->placeOnDemand($frame->agentType, $frame->agentIndex, incoming: $reply);
        } catch (Throwable $failure) {
            $this->forgetPlacementAsker($agentId, $key);
            throw $failure;
        }
    }

    /**
     * @param PlacementSnapshot $snapshot Incoming complete version
     * @param ?PlacementSnapshot $previous Version that must not be rolled back
     * @return bool Whether the incoming version advances the previous version without a same-term leader conflict
     */
    private function snapshotAdvances(PlacementSnapshot $snapshot, ?PlacementSnapshot $previous): bool
    {
        if ($previous === null || $snapshot->term > $previous->term) {
            return true;
        }
        if ($snapshot->term < $previous->term) {
            return false;
        }
        if ($snapshot->leaderNodeId !== $previous->leaderNodeId) {
            Logger::warning("Conflicting placement snapshot leaders '{$previous->leaderNodeId}' and '{$snapshot->leaderNodeId}'"
                . " at term {$snapshot->term}; keeping the previous copy");
            return false;
        }

        return $snapshot->revision > $previous->revision;
    }

    /**
     * @param PlacementSnapshot $snapshot Complete version to check
     * @return bool Whether independent leadership knowledge confirms its authority
     * @throws EnvException When cluster mode cannot be read
     */
    private function isConfirmedPlacementView(PlacementSnapshot $snapshot): bool
    {
        if (!$this->isLeader && (
            ($this->releasedAuthorityTerm !== null && $snapshot->term <= $this->releasedAuthorityTerm)
            || ($this->placingAuthorityTerm !== null && ($snapshot->term < $this->placingAuthorityTerm
                || ($snapshot->term === $this->placingAuthorityTerm && $snapshot->leaderNodeId !== $this->placingAuthorityNodeId)))
        )) {
            return false;
        }
        $leadership = Hilos::$cluster?->leadership();
        if ($leadership instanceof LeadershipTerm) {
            return $leadership->leaderId() === $snapshot->leaderNodeId && $leadership->term() === $snapshot->term;
        }

        return $leadership?->leaderId() === $snapshot->leaderNodeId;
    }

    /**
     * @param PlacementView $frame Source-confirmed complete version
     * @param bool $restored Whether an already applied version just regained usability
     * @throws PeerTransportException When a retained report's snapshot metadata is invalid
     */
    private function acceptPlacementView(PlacementView $frame, bool $restored = false): void
    {
        $previousAuthority = $this->acceptedPlacementSnapshot;
        $newLeader = $previousAuthority?->leaderNodeId !== $frame->placementSnapshot->leaderNodeId
            || $previousAuthority?->term !== $frame->placementSnapshot->term;
        if ($this->snapshotAdvances($frame->placementSnapshot, $this->retainedSnapshot)) {
            $this->retainedSnapshot = $frame->placementSnapshot;
        }
        $previousRecords = $this->acceptedPlacementRecords;
        $this->acceptedPlacementSnapshot = $frame->placementSnapshot;
        $this->acceptedPlacementRecords = [];
        foreach ($frame->placementSnapshot->records as $record) {
            $this->acceptedPlacementRecords[$record->agentId()] = $record;
        }
        $this->clearAcknowledgedHostedFailures($frame);
        if ($this->acceptedPlacementSnapshot !== $frame->placementSnapshot) {
            return;
        }
        $view = [];
        foreach ($frame->agents as $nodeId => $entries) {
            // Back to a string, because on the wire a node id spends a leg as an array KEY and
            // PHP has no string key that reads as a decimal integer: a node named "2" arrives
            // as int 2. What comes out of here is answered to {@see locate()} callers, whose
            // contract names a node id or none.
            $nodeId = (string)$nodeId;
            foreach ($entries as $entry) {
                $view[$this->agentId($entry->agentType, $entry->agentIndex)] = $nodeId;
            }
        }

        $previous = $this->placementView;
        foreach ($this->placementHints as $agentId => [, $nodeId]) {
            $previous[$agentId] = $nodeId;
        }
        $this->placementHints = [];
        $this->placementView = $view;
        foreach ($this->isolatedHostedFacts as $agentId => $fact) {
            if (!$this->ownsLocalPlacementOrder((string)$agentId, $fact->record->placementId, allowIsolation: true)) {
                unset($this->isolatedHostedFacts[$agentId]);
            }
        }
        if ($restored || $newLeader) {
            ++$this->pageMirrorAuthorityEpoch;
        }
        $this->pageMirrorWake?->__invoke(null, null);
        if ($restored) {
            $this->holdWake?->__invoke(null);
            return;
        }
        $this->placementAsks?->acceptView($view, $this->acceptedPlacementRecords);
        foreach ($view as $agentKey => $nodeId) {
            $agentId = (string)$agentKey;
            $this->forgetPlacementVerdicts($agentId);
            $scope = $this->signalRecoveryAsks->get($agentId);
            $admitted = $scope?->order;
            $waitingOrder = $admitted ?? $this->signalStartHints[$agentId][2] ?? null;
            $hasOrders = $this->acceptedSignalOrders->hasAddress($agentId);
            $confirmed = $waitingOrder !== null || $hasOrders ? $this->confirmedWorkerOrder($agentId, $nodeId) : null;
            if ($confirmed !== null && $hasOrders) {
                $this->acceptedSignalOrders->confirm($agentId, $this->acceptedPlacementRecords[$agentId], $nodeId === $this->selfNodeId);
            }
            if ($waitingOrder !== null && $confirmed !== null) {
                if ($admitted !== null && !($nodeId === $this->selfNodeId && $confirmed->equals($admitted)) && !$confirmed->precedes($admitted)) {
                    $scope->superseded = true;
                }
                if ($waitingOrder->precedes($confirmed)) {
                    $this->retireSignalStartWait((string)$agentId);
                }
            }
            if (($previous[$agentId] ?? null) !== $nodeId) {
                $this->holdWake?->__invoke($agentId);
                if ($this->acceptedPlacementSnapshot !== $frame->placementSnapshot) {
                    return;
                }
            }
        }
        foreach ($previous as $agentId => $nodeId) {
            $hint = $this->signalStartHints[$agentId] ?? null;
            $changedHost = ($view[$agentId] ?? null) !== $nodeId;
            if ($changedHost || ($hint !== null && ($hint[0]->leaderNodeId !== $frame->leaderNodeId
                || $hint[0]->authorityTerm !== $frame->placementSnapshot->term))) {
                $this->retireSignalStartWait((string)$agentId);
            }
            if ($changedHost) {
                $this->holdWake?->__invoke($agentId);
                if ($this->acceptedPlacementSnapshot !== $frame->placementSnapshot) {
                    return;
                }
                $this->holdWake?->__invoke(null);
                if ($this->acceptedPlacementSnapshot !== $frame->placementSnapshot) {
                    return;
                }
            }
        }
        foreach ($this->acceptedPlacementRecords as $agentKey => $record) {
            $agentId = (string)$agentKey;
            $old = $previousRecords[$agentId] ?? null;
            $changedOrder = $old !== null
                && ($old->placementId === null ? $record->placementId !== null : !$old->placementId->equals($record->placementId));
            if ($changedOrder && $old->state->hostsAgent() && $old->nodeId === ($previous[$agentId] ?? null)) {
                $this->retireSignalStartWait($agentId);
            }
            if ($changedOrder || ($newLeader && isset($this->placementRecoveries[$agentId]))
                || $old?->state !== $record->state || $old->workerStarted !== $record->workerStarted || $old->nodeId !== $record->nodeId) {
                $this->updatePlacementRecovery($agentId, $record);
                if ($this->acceptedPlacementSnapshot !== $frame->placementSnapshot) {
                    return;
                }
                $this->holdWake?->__invoke($agentId);
                if ($this->acceptedPlacementSnapshot !== $frame->placementSnapshot) {
                    return;
                }
            }
        }
        foreach ($previousRecords as $agentId => $record) {
            if (!isset($this->acceptedPlacementRecords[$agentId]) && $this->trackedPlacementRecovery((string)$agentId) === null) {
                unset($this->placementRecoveries[$agentId]);
            }
        }
        if ($newLeader) {
            $this->holdWake?->__invoke(null);
        }
    }

    /**
     * @internal
     * @param PeerPlacementTopic $topic Publisher initialized with no original
     * @param Closure(string): ?PeerNodeSession $source Current exact session of a named leader
     */
    public function bindPlacementViewTopic(PeerPlacementTopic $topic, Closure $source): void
    {
        $this->placementViewTopic = $topic;
        $this->placementViewSource = $source;
    }

    /**
     * @internal
     * @param PeerNodeSession $held Exact publisher of the observation or withdrawal
     * @param ?PlacementViewPicture $picture Fresh body, or null when the exact copy lost freshness
     * @param int $version Last accepted version on that session
     * @throws EnvException When a fresh empty picture's authority cannot be read
     */
    public function observePlacementView(PeerNodeSession $held, ?PlacementViewPicture $picture, int $version): void
    {
        if ($held === $this->acceptedViewSource && $version >= $this->acceptedViewVersion && $picture?->view === null
            && ($picture === null || ($version > $this->acceptedViewVersion
                && $this->isConfirmedPlacementView($this->acceptedPlacementSnapshot)))) {
            $this->withdrawPlacementMirror();
        }
        $this->markPlacementReady();
    }

    /**
     * Reads only the current leader's exact copy. The session itself retains early pictures, so
     * a second candidate cannot replace the copy that later gains authority.
     * @throws EnvException When the current leader and term cannot be read
     * @throws PeerTransportException When applying the current view fails
     */
    private function confirmPlacementTopicView(): void
    {
        if ($this->isLeader || $this->placementViewSource === null) {
            return;
        }
        $leadership = Hilos::$cluster?->leadership();
        $leader = $leadership?->leaderId();
        $source = $leader === null ? null : ($this->placementViewSource)($leader);
        $topic = $source?->placementTopic(PeerTopicName::PlacementView);
        $picture = $topic?->freshPicture();
        if ($this->acceptedViewSource !== null && ($this->acceptedViewSource !== $source
            || !$this->isConfirmedPlacementView($this->acceptedPlacementSnapshot))) {
            $this->withdrawPlacementMirror();
            if ($this->isLeader || $this->acceptedViewSource !== null || Hilos::$cluster?->leadership() !== $leadership
                || $leadership?->leaderId() !== $leader || $topic?->freshPicture() !== $picture) {
                return;
            }
        }
        if (!$leadership instanceof LeadershipTerm || !$picture instanceof PlacementViewPicture) {
            return;
        }
        $view = $picture->view;
        $version = $topic->copyVersion();
        if ($view === null) {
            if ($source === $this->acceptedViewSource && $version > $this->acceptedViewVersion) {
                $this->withdrawPlacementMirror();
            }
            return;
        }
        $snapshot = $view->placementSnapshot;
        if (($source === $this->acceptedViewSource && $version <= $this->acceptedViewVersion)
            || $view->leaderNodeId !== $source->nodeId || !$this->isConfirmedPlacementView($snapshot)) {
            return;
        }
        $previous = $this->confirmedViewHistory;
        if (!$this->snapshotAdvances($snapshot, $previous?->placementSnapshot) && $view != $previous) {
            return;
        }
        if ($snapshot != $this->retainedSnapshot && !$this->snapshotAdvances($snapshot, $this->retainedSnapshot)) {
            return;
        }
        if ($previous?->placementSnapshot->term !== $snapshot->term || $previous->leaderNodeId !== $view->leaderNodeId) {
            $this->captureHostedRecovery();
            if ($this->isLeader || ($this->placementViewSource)($leader) !== $source
                || $topic->freshPicture() !== $picture || !$this->isConfirmedPlacementView($snapshot)
                || $this->confirmedViewHistory !== $previous) {
                return;
            }
        }
        $sameView = $view == $previous;
        $alreadyUsable = $this->acceptedViewSource !== null && $sameView;
        $this->acceptedViewSource = $source;
        $this->acceptedViewVersion = $version;
        $this->acceptedPageMirrorViewFloor = $topic->freshSinceVersion();
        $this->confirmedViewHistory = $view;
        if (!$alreadyUsable) {
            $this->acceptPlacementView($view, restored: $sameView);
        }
    }

    /** @return bool Whether the accepted follower view still belongs to the exact usable publishing session */
    private function hasCurrentPageMirrorView(): bool
    {
        $source = $this->acceptedViewSource;
        $topic = $source?->placementTopic(PeerTopicName::PlacementView);
        return $topic !== null && ($this->placementViewSource)($source->nodeId) === $source && $topic->freshPicture() !== null
            && $topic->freshSinceVersion() === $this->acceptedPageMirrorViewFloor;
    }

    /** Withdraws both live projections while keeping the confirmed history and its revision. */
    private function withdrawPlacementMirror(): void
    {
        $this->acceptedViewSource = null;
        $this->acceptedViewVersion = null;
        $this->acceptedPageMirrorViewFloor = null;
        $this->acceptedPlacementSnapshot = null;
        $this->acceptedPlacementRecords = [];
        $this->placementView = [];
        $this->placementHints = [];
        ++$this->pageMirrorAuthorityEpoch;
        $this->holdWake?->__invoke(null);
    }

    /**
     * Follower side: applies a leader's verdict on a placement this node asked for.
     *
     * An applicable Started reply supplies a routing hint until the next publication.
     * If a view overtook the request, its published address serves the waiting frames.
     * Other placement states go to the master through {@see PlacementVerdictSink}.
     *
     * @param PlacementAsk $ask Demand that installed this outcome handler
     * @param PeerRequestOutcome $outcome Decision of the transport or remote leader
     * @param ?PlacementVerdictBasis $recoveryBasis Proof retained by the IPC recovery request
     * @throws EnvException When the followed placement authority cannot be read
     */
    private function onPlacementOutcome(PlacementAsk $ask, PeerRequestOutcome $outcome, ?PlacementVerdictBasis $recoveryBasis): void
    {
        $asks = $this->placementAsks;
        if ($this->isLeader || !$asks?->isCurrent($ask)) {
            return;
        }
        $agentId = $ask->agentId;
        [$leader, $term] = $this->onDemandAuthority();
        if ([$leader, $term] !== [$ask->leaderNodeId, $ask->authorityTerm]) {
            $this->forgetOnDemandAsk($agentId);
            if ($leader === null || $term === null) {
                $this->pausePlacementAsk($asks, $agentId);
            } else {
                $this->retryWake?->__invoke($agentId, true);
            }
            return;
        }
        $frame = $outcome->reply;
        if ($outcome->outcome !== DeliveryOutcome::Done || !$frame instanceof PeerPlacementVerdictDTO
            || $frame->authorityTerm !== $ask->authorityTerm || !$this->acceptsLeaderCommand($ask->leaderNodeId, $ask->authorityTerm)
            || $this->agentId($frame->agentType, $frame->agentIndex) !== $agentId
            || ($frame->state === PlacementState::Started ? $frame->nodeId === null : $frame->reason === null)) {
            $this->signalRecoveryAsks->set($agentId, null);
            $this->pausePlacementAsk($asks, $agentId);
            return;
        }
        $scope = $this->signalRecoveryAsks->get($agentId);
        if ($frame->state === PlacementState::Started && !$ask->allowsStartHint($frame->nodeId)) {
            $this->forgetOnDemandAsk($agentId);
            $host = $this->placementView[$agentId] ?? null;
            $refreshHolds = $host === null
                || ($scope !== null && $host !== $this->selfNodeId && !$this->awaitsAnnouncedSignalStart($agentId, $scope->order));
            // A FIFO that joined an ordinary request must check the published host against its own last order.
            if ($refreshHolds || $recoveryBasis === null) {
                $this->retryWake?->__invoke($agentId, $refreshHolds);
            }
            return;
        }
        $asks->forget($agentId);
        if ($frame->state !== PlacementState::Unplaced) {
            $this->signalRecoveryAsks->set($agentId, null);
        }
        if ($frame->state === PlacementState::Started) {
            $nodeId = $frame->nodeId;
            $this->forgetPlacementVerdicts($agentId);
            $this->placementHints[$agentId] = [$ask, $nodeId];
            $answers = ($this->localPlacementAnswers[$agentId] ?? null)?->get();
            if ($answers !== null) {
                $answers->latest = $ask;
            }
            if ($scope?->waitsForStart && $scope->generation === $this->authorityGeneration
                && $scope->request === $ask && $nodeId !== $this->selfNodeId) {
                $this->signalStartHints[$agentId] = [$ask, $nodeId, $scope->order];
            }
            $this->holdWake?->__invoke($agentId);

            return;
        }

        $current = $this->placementVerdictGuard($ask);
        $slot = null;
        if ($frame->state === PlacementState::Unplaced && $scope?->request === $ask && $recoveryBasis !== null) {
            $slot = [$current, $recoveryBasis];
            if ($recoveryBasis->isCurrent()) {
                $this->acceptedSignalOrders->accept($agentId, PlacementVerdictOrders::key($ask, $scope->order), $scope->order);
            } else {
                // A later view cannot admit a cutoff the original decision never acquired.
                $this->signalRecoveryAsks->set($agentId, null);
            }
        }
        $previousSlot = $this->signalRecoveryVerdictSlot;
        $this->signalRecoveryVerdictSlot = $slot;
        try {
            Hilos::$cluster?->placementVerdictSink()?->onAgentNotPlaced(
                $frame->agentType,
                $frame->agentIndex,
                "{$frame->state->value}: {$frame->reason}",
                $this->placementRecoveryForVerdict($agentId),
                $current,
            );
        } finally {
            $this->signalRecoveryVerdictSlot = $previousSlot;
        }
        if ($recoveryBasis === null) {
            // A FIFO that joined this ordinary ask may still need a decision on its own local order.
            $this->retryWake?->__invoke($agentId);
        }
    }

    /**
     * A negative probe of an admitted receipt can change its answer when these facts change.
     * Each request gains its own membership at admission and can only lose it afterwards.
     *
     * @param string $agentId Address whose refusal guards a parked delivery is reading
     * @return array Fixed-size basis shared by the guards at this address
     */
    public function placementRefusalBasis(string $agentId): array
    {
        $host = $this->hostingNode($agentId);
        $order = $this->localPlacementId($agentId);
        try {
            $leadership = Hilos::$cluster?->leadership();
            $leader = $leadership instanceof ConsensusInspection ? $leadership->leaderId() : $this->placingLeaderId;
            $term = $this->commandAuthorityTerm($leadership);
        } catch (EnvException) {
            $leader = null;
            $term = null;
        }
        return [
            $this->authorityGeneration, $this->isCurrentPass($this->authorityGeneration),
            $leader, $term, $leader !== null && $term !== null && $this->acceptsLeaderCommand($leader, $term),
            $this->ownsLocalPlacementAuthority(), $this->isLeader ? $this->registry->get($agentId) : null,
            $order !== null && $this->isLocalPlacementCurrent($agentId, $order), $host,
            $host === null ? null : $this->confirmedWorkerOrder($agentId, $host)?->toArray(),
        ];
    }

    /**
     * @param PlacementAsk $ask Exact request whose accepted refusal is being delivered
     * @param ?int $binding Binding that accepted an exact local result outside the issuing pass
     * @param ?PlacementSelection $diagnosis Exact attempt that issued this local refusal
     * @return Closure(): bool Admission proof for the effect and its child announcements
     */
    private function placementVerdictGuard(PlacementAsk $ask, ?int $binding = null, ?PlacementSelection $diagnosis = null): Closure
    {
        $agentId = $ask->agentId;
        $key = PlacementVerdictOrders::address($agentId) . pack('J', spl_object_id($ask));
        $local = $this->isLeader;
        $generation = $this->authorityGeneration;
        $record = $this->registry->get($agentId);
        $refusal = $this->lastPlacementRefusals[$agentId] ?? null;
        $owner = $this->verdictOwner;
        $basis = new PlacementVerdictBasis(
            static function () use ($owner, $ask, $key, $local, $record, $refusal, $generation, $binding, $diagnosis): bool {
                $placement = $owner->get();
                $agentId = $ask->agentId;
                if ($placement?->placementVerdictEffects->get($key) !== $ask
                    || $placement->authorityGeneration !== $generation
                    || ($binding === null ? !$placement->isCurrentPass($generation) : $placement->bindingGeneration !== $binding)
                    || $placement->hostingNode($agentId) !== null) {
                    return false;
                }
                if (!$local) {
                    return $placement->acceptsLeaderCommand($ask->leaderNodeId, $ask->authorityTerm);
                }
                return $placement->ownsLocalPlacementAuthority() && ($diagnosis === null
                    ? $placement->registry->get($agentId) === $record && ($placement->lastPlacementRefusals[$agentId] ?? null) === $refusal
                    : $placement->ownsPlacementDiagnosis($diagnosis));
            },
            static fn () => $owner->get()?->placementVerdictEffects->set($key, null),
        );
        $this->placementVerdictEffects->set($key, $ask);

        return $basis->isCurrent(...);
    }

    /** @param string $agentId Address whose accepted ordinary verdicts have lost their authority */
    private function forgetPlacementVerdicts(string $agentId): void
    {
        $prefix = PlacementVerdictOrders::address($agentId);
        $this->placementVerdictEffects->retire($this->peerCleanup, $prefix, $prefix . "\xff");
    }

    /** Detaches the ending authority's proof trees while their receipts may still be held. */
    private function retirePlacementProofs(): void
    {
        $this->signalRecoveryAsks->retire($this->peerCleanup);
        $this->acceptedSignalOrders->forget();
        $this->placementVerdictEffects->retire($this->peerCleanup);
    }

    /** @return bool Whether the local registry still has its issuing authority */
    private function ownsLocalPlacementAuthority(): bool
    {
        if (!$this->isLeader) {
            return false;
        }
        try {
            $leadership = Hilos::$cluster?->leadership();
            return !$leadership instanceof ConsensusInspection
                || ($leadership->leaderId() === $this->selfNodeId && $leadership->term() === $this->leaderTerm);
        } catch (EnvException $failure) {
            Logger::warning('Cannot confirm local placement authority: ' . $failure->getMessage());
            return false;
        }
    }

    /**
     * @param string $agentId Addressed agent
     * @return ?PlacementRecovery Live obligation governed by the complete registry or view
     */
    private function placementRecoveryForVerdict(string $agentId): ?PlacementRecovery
    {
        $this->updatePlacementRecovery($agentId, $this->confirmedPlacementRecord($agentId));

        return $this->placementRecovery($agentId);
    }

    /**
     * Takes ownership of placement for the new term. The retained complete view, exact
     * hosted copies and local worker facts form the basis of addressed admission.
     * A winning node also clears its own self-fence from the preceding authority.
     *
     * @param float $now Local monotonic observation in seconds
     * @param int $term Consensus term, defaulting to zero for older isolated fixtures
     * @throws EventLoopException When a native placement deadline cannot be armed
     * @throws InvalidFormatException When an inherited cancellation cannot address completion
     * @throws RtActionsStateCollectionNullException When a restart reply cannot read the cluster registry
     * @throws RtCollectionNotReadableException When a restart reply cannot read the runtime roster
     * @throws PeerTransportException When a placement verdict cannot enter the peer session
     * @throws RandomException When admitting a peer stop request or closing its writer encounters an entropy refusal
     */
    public function onBecameLeader(float $now, int $term = 0): void
    {
        $this->drains?->retire();
        $this->rememberHostedAuthority();
        $this->viewDirtyThrough = null;
        $this->hostedPlacement?->clearStopRemovals();
        $this->hostedPlacement = $this->hostedAgentsTopic === null ? null : new HostedPlacementBasis($this->peerCleanup);
        $this->buildingHostedPlacement = $this->hostedPlacement !== null;
        if ($this->hostedPlacement !== null && $this->previousHostedTerm === $term - 1) {
            $this->hostedPlacement->localAdmissions = $this->previousLocalAdmissions;
        }
        $this->previousLocalAdmissions = [];
        $this->previousHostedTerm = null;
        if ($this->isLeader && $this->leaderTerm !== $term) {
            $this->refusePlacementAskers();
        }
        ++$this->authorityGeneration;
        $this->clearLeaderTimers();
        $this->failoverDeadlines = [];
        $this->peerStops = [];
        $this->retireStopOrders();
        $this->cleanupStops = [];
        $this->receivedStops = [];
        $this->placementAttempts = [];
        $this->pendingPeerPlacements = [];
        $this->restoredPeerPlacements = [];
        $this->markPlacementReady();
        $this->isLeader = true;
        ++$this->pageMirrorAuthorityEpoch;
        $this->leaderTerm = $term;
        $this->drains?->reconcile($term);
        $this->placingAuthorityTerm = $term;
        $this->placingAuthorityNodeId = $this->selfNodeId;
        $this->snapshotRevisionOffset = 0;
        if ($this->placementViewTopic !== null) {
            $this->acceptedViewSource = null;
            $this->acceptedViewVersion = null;
            $this->acceptedPlacementSnapshot = null;
            $this->acceptedPlacementRecords = [];
        }
        if ($this->selfFenceDeadline !== null) {
            Logger::info('Self-fence called off: this node leads now');
            $this->selfFenceDeadline = null;
            $this->cancelTimer(PlacementDuty::SelfFence, $this->selfNodeId);
            $this->selfFenceCause = null;
        }
        $this->placingLeaderId = null;
        $this->isolatedHostedFacts = [];
        $this->refuseLocalPlaceReplies();
        $this->registry->clear();
        $this->retryAt = [];
        $this->retryTriggers = [];
        $this->afterStopTargets = [];
        $this->capacityReleaseRevision = $this->registry->capacityReleaseRevision();
        // Only the winning complete copy restores waiting diagnoses at settlement.
        $this->lastPlacementRefusals = [];
        // The copy this node held as a follower is somebody else's answer to the question it
        // now owns. Its retained snapshot survives while the original rebuilds.
        $this->placementView = [];
        $this->placementHints = [];
        $this->placementAsks = null;
        $this->retirePlacementProofs();
        $this->signalStartHints = [];
        $this->publishedViewRevision = null;

        if ($this->hostedPlacement !== null) {
            $generation = $this->authorityGeneration;
            $binding = $this->bindingGeneration;
            $this->beginHostedPlacement($this->hostedPlacement, $now);
            if ($this->isCurrentPass($generation, $binding)) {
                $this->captureHostedRecovery();
            }
            if ($this->isCurrentPass($generation, $binding) && $this->publishedOriginal?->placementSnapshot->term !== $term) {
                $this->withdrawPlacementOriginal();
            }
            $this->holdWake?->__invoke(null);
            return;
        }
        foreach ($this->hosted as $record) {
            $this->registry->put($record);
        }

        $this->holdWake?->__invoke(null);
    }

    /**
     * Leader side: drops the placement view on losing leadership.
     *
     * The node keeps hosting the agents it was placed with — they are data-plane and run
     * on regardless of who leads — but it no longer owns the cluster-wide view, which the
     * next leader rebuilds from the mesh. Pending failover timers, stop obligations, placement-ask
     * waiters, the last refusals and the rebuild with what it held drop with the view. The next
     * leader derives its own duties from its rebuilt placements. When each node went away is kept: it is
     * what this node needs should it win the next term. Planned moves drop too, and their callers hear
     * so once nothing of the term is left.
     *
     * The coordinator publishes the loss in membership after placement has released its duties.
     * Nodes that took work from this leader fence it when they receive its claim (HIL-1287).
     * The last complete original is retained before clearing; an unfinished rebuild does not
     * replace the previously retained complete copy.
     *
     * @throws PeerTransportException When the leader's snapshot metadata is invalid
     * @throws EventLoopPollException When native polling fails while the caller of a planned move reacts
     */
    public function onLostLeadership(): void
    {
        $this->drains?->retire();
        if ($this->isLeader) {
            $this->retainedSnapshot = $this->placementSnapshot() ?? $this->retainedSnapshot;
            ++$this->authorityGeneration;
            $this->retirePlacementProofs();
        }
        $this->rememberHostedAuthority();
        $this->isLeader = false;
        $this->viewDirtyThrough = null;
        $this->hostedPlacement?->clearStopRemovals();
        $this->hostedPlacement = null;
        $this->buildingHostedPlacement = false;
        $this->placementAttempts = [];
        $this->pendingPeerPlacements = [];
        $this->restoredPeerPlacements = [];
        $this->clearLeaderTimers();
        $this->registry->clear();
        $moves = $this->restartsElsewhere;
        $this->restartsElsewhere = [];
        $this->drainRestartSearches = [];
        $this->restartsInPlace = [];
        $this->forwardedRestarts = [];
        $this->failoverDeadlines = [];
        $this->peerStops = [];
        $this->retireStopOrders();
        $this->cleanupStops = [];
        $this->refusePlacementAskers();
        $this->lastPlacementRefusals = [];
        $this->retryAt = [];
        $this->retryTriggers = [];
        // Pending targets belong to the ending authority.
        $this->afterStopTargets = [];
        // Publishing stops; the complete copy stays available to inspect and hosted reports.
        $this->publishedViewRevision = null;
        $generation = $this->authorityGeneration;
        $this->captureHostedRecovery();
        if ($this->isCurrentPass($generation) && !$this->isLeader) {
            $this->withdrawPlacementOriginal();
        }
        foreach ($moves as $agentId => $move) {
            if ($move['intent']->ended !== null) {
                $this->interruptPlannedMove((string)$agentId, $move['intent']->ended, self::LEADERSHIP_LOST_REASON);
            }
        }
    }

    /**
     * Reacts to a node going offline: schedules failover and, if isolated, arms self-fence.
     *
     * Leader side — for every placed agent the offline node hosted, arms a failover deadline
     * one grace period out, absorbing a brief flap before {@see tick()} re-places it. Node
     * side — if this node does not lead and the offline node is its current placing leader,
     * arms the self-fence deadline so those agents stop before another leader could start copies
     * elsewhere.
     * Both are idempotent: a deadline already armed is left as it stands.
     *
     * Every node remembers when a peer went away, so a later leader waits out the former host's
     * failover grace before replacing its agents. A leader waiting on this node's departure
     * starts that wait from now (HIL-1217).
     *
     * @param string $nodeId Node id the transport just marked offline
     * @param float $now Local monotonic observation in seconds
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    public function noteNodeOffline(string $nodeId, float $now): void
    {
        $this->rollbackRejoinWatermarks[$nodeId] = $this->placementSequence;
        $newDeparture = !isset($this->offlineDepartures[$nodeId]);
        $departure = $this->offlineDepartures[$nodeId] ??= new PlacementDeparture($now);
        if ($newDeparture && $this->hostedPlacement !== null) {
            $this->hostedPlacement->loseNode($nodeId);
            $this->markPlacementReady();
        }
        if ($newDeparture && $nodeId === $this->placingLeaderId) {
            // A replacement preserving the peer turn does not call this hook. A true
            // departure leaves the old stop debt local and the next link asks anew.
            ++$this->authorityGeneration;
            $this->retirePlacementProofs();
            $this->placementHints = [];
            $this->signalStartHints = [];
            $this->refuseLocalPlaceReplies();
        }
        foreach ($this->restartsElsewhere as $agentId => $restart) {
            if (($this->offlineDepartures[$nodeId] ?? null) !== $departure) {
                return;
            }
            if (($this->restartsElsewhere[$agentId] ?? null) !== $restart || $restart['direct']
                || (!$restart['placing'] && $restart['host'] !== $nodeId) || ($restart['placing'] && $restart['target'] !== $nodeId)) {
                continue;
            }
            $record = $this->registry->get($agentId);
            if ($this->isRestartAssignment($record)) {
                $this->restartsElsewhere[$agentId]['rejoin'] = new RestartPlacementRejoin();
                if (isset($this->pendingPeerPlacements[$agentId])) {
                    $this->pendingPeerPlacements[$agentId]->hostDeparted = true;
                }
                continue;
            }
            if ($this->awaitsRestartStop($agentId, $record)) {
                continue;
            }
            $ended = $restart['intent']->ended;
            if ($restart['returning'] !== null) {
                // The agent has no source to go back to, so the ordinary retry places it.
                $address = AgentId::fromId($agentId);
                $this->failMoveReturn($address->type, $address->index, "its source node '{$nodeId}' is offline", guarded: true);
                continue;
            }
            if ($ended !== null && $restart['placing'] && !$record?->state->hostsAgent()) {
                // Nobody has accepted the agent yet, so the move only loses a node to choose from.
                continue;
            }
            unset($this->restartsElsewhere[$agentId]);
            $this->forgetPeerStop($agentId);
            if ($ended !== null) {
                $this->interruptPlannedMove($agentId, $ended, "node {$nodeId} went silent during the restart");
            } elseif ($record !== null) {
                $this->replyToRestartFailure(
                    $record->agentType, $record->agentIndex, "node {$nodeId} went silent during the restart", $restart['intent']->reply,
                );
            }
        }
        if (($this->offlineDepartures[$nodeId] ?? null) !== $departure) {
            return;
        }
        if ($this->isLeader) {
            foreach ($this->registry->all() as $record) {
                if (($this->offlineDepartures[$nodeId] ?? null) !== $departure) {
                    return;
                }
                if ($record->nodeId === $nodeId) {
                    if ($newDeparture && $record->state->hostsAgent()) {
                        $this->hostedPlacement?->inherit($record->agentId(), $record);
                    }
                    $this->armFailover($record->agentId(), $nodeId);
                }
            }
        }

        if ($newDeparture && isset($this->hostedPlacement?->possibleHosts[$nodeId])
            && ($this->offlineDepartures[$nodeId] ?? null) === $departure) {
            $this->armTimer(PlacementDuty::HostedDeparture, $nodeId, $departure->since + $this->failoverGraceSec);
        }
        if (!$this->isLeader
            && $nodeId === $this->placingLeaderId
            && $this->hostsPlacedWork()
            && $this->selfFenceDeadline === null) {
            $this->selfFenceDeadline = $now + $this->slaveWorkGraceSec;
            $this->armTimer(PlacementDuty::SelfFence, $this->selfNodeId, $this->selfFenceDeadline);
            $this->selfFenceCause = "isolated from placing leader '{$nodeId}'";
            Logger::info("Self-fence armed: placing leader '{$nodeId}' went offline, {$this->placedCount()}"
                . ' placed agent(s) stop in ' . sprintf('%.1f', $this->slaveWorkGraceSec) . 's unless it returns');
        }
    }

    /**
     * Reacts to this node losing its quorum: arms the self-fence over the placed work it hosts.
     *
     * In a minority nobody leads, so nobody can take this node's placements over, whatever it
     * answered to - the leader that placed its work, or nobody when it led itself. A former
     * leader's placed work used to be left running here, and the majority started copies of it
     * (HIL-1217). So the leader it answered to is forgotten - its return says nothing about a
     * quorum - and the fence is called off only by a leader that takes the placements over
     * ({@see answerTo()}) or by this node leading again ({@see onBecameLeader()}); otherwise the
     * work stops after `CLUSTER_SLAVE_WORK_GRACE_MS`, which the majority's fresh leader outwaits
     * before it starts any of it again.
     *
     * A node hosting nothing arms nothing, and a deadline already armed is not moved.
     *
     * @param float $now Local monotonic observation in seconds
     * @throws PeerTransportException When the departing leader's snapshot metadata is invalid
     * @throws EventLoopException When a native placement deadline cannot be armed
     */
    public function noteQuorumLost(float $now): void
    {
        if ($this->isLeader) {
            $retiredGeneration = $this->authorityGeneration + 1;
            $this->onLostLeadership();
            if ($this->authorityGeneration !== $retiredGeneration) {
                return;
            }
        }
        $this->placingLeaderId = null;
        $this->isolatedHostedFacts = [];
        $this->signalStartHints = [];
        $this->refuseLocalPlaceReplies();
        if (!$this->hostsPlacedWork()) {
            return;
        }

        $this->selfFenceCause = 'quorum lost';
        if ($this->selfFenceDeadline !== null) {
            return;
        }

        $this->selfFenceDeadline = $now + $this->slaveWorkGraceSec;
        $this->armTimer(PlacementDuty::SelfFence, $this->selfNodeId, $this->selfFenceDeadline);
        Logger::info("Self-fence armed: quorum lost, {$this->placedCount()} placed agent(s) stop in "
            . sprintf('%.1f', $this->slaveWorkGraceSec) . 's unless a leader takes them over');
    }

    /**
     * Tells whether this node hosts placed work, seated or still waiting for a worker.
     *
     * @return bool True when anything placed here would have to stop on a self-fence
     */
    private function hostsPlacedWork(): bool
    {
        return $this->hosted !== [];
    }

    /**
     * Counts the placed agents this node hosts, seated or still waiting for a worker.
     *
     * @return int Placed agents a self-fence would stop
     */
    private function placedCount(): int
    {
        return count($this->hosted);
    }

    /**
     * Reacts to a node coming online: cancels a stale failover/self-fence and wakes waiting work.
     *
     * A slave with membership waits for the placing master's fresh claim in its original term.
     * On a leader, a flapped node back before its grace keeps its
     * agents, so its pending failover is canceled; and since a capable node may now be
     * available, Unplaced records become eligible for the bounded retry in tick. This callback
     * places nothing, and Failed records keep their five-second interval. Waiting placement
     * requests can use the returning host as soon as its current reservation is confirmed.
     *
     * @param string $nodeId Node id the transport just marked online
     * @param float $now Local monotonic observation in seconds
     * @throws EventLoopException When a native placement deadline cannot be armed
     */
    public function noteNodeOnline(string $nodeId, float $now): void
    {
        $departure = $this->offlineDepartures[$nodeId] ?? null;
        unset($this->offlineDepartures[$nodeId]);
        $basis = $this->hostedPlacement;
        $newHost = $departure !== null || ($basis !== null && $nodeId !== $this->selfNodeId && !isset($basis->possibleHosts[$nodeId]));
        if ($basis !== null && $nodeId !== $this->selfNodeId) {
            $basis->rememberHost((string)$nodeId);
            if ($departure !== null) {
                $this->cancelTimer(PlacementDuty::HostedDeparture, $nodeId);
            }
            if (!$basis->rosterKnown) {
                $basis->acceptRoster($this->selfNodeId, $this->mesh->onlineNodeIds());
            }
            $basis->wakeNode($nodeId);
            $this->markPlacementReady();
        }
        $this->callOffLossOf($nodeId, $departure);
        $this->holdWake?->__invoke(null);
        if ($departure !== null && $this->hostedPlacement === null) {
            $this->answerReturningPlacementAskers($nodeId);
        }
        if ($this->isLeader && !isset($this->offlineDepartures[$nodeId])) {
            $this->wakeUnplaced($now, self::RETRY_NODE_ONLINE);
            $this->drains?->destinationOnline($nodeId, $this->mesh->nodeCapabilities($nodeId), $newHost);
        }
    }

    /**
     * Reacts to a node whose confirmed placement mode has just become open: wakes waiting work on a leader.
     *
     * Until now the gate turned every agent away from this node, so any Unplaced record may fit it. This
     * callback places nothing and touches no running agent, and Failed records keep their five-second
     * interval. A node that does not lead ignores it.
     *
     * @param string $nodeId Node that takes new placed work again
     * @param float $now Local monotonic observation in seconds
     */
    public function notePlacementOpen(string $nodeId, float $now): void
    {
        if ($this->isLeader) {
            $this->wakeUnplaced($now, self::RETRY_PLACEMENT_OPEN);
            $this->drains?->destinationOnline($nodeId, $this->mesh->nodeCapabilities($nodeId), true);
        }
    }

    /**
     * A fresh claim can end isolation from the master that still holds this slave's work.
     *
     * @param string $nodeId Master whose current session reports it leads
     * @param int $term Term in that master's claim
     */
    public function onPlacingLeaderReturn(string $nodeId, int $term): void
    {
        if ($this->selfFenceDeadline !== null && $nodeId === $this->placingLeaderId && $term === $this->placingAuthorityTerm
            && $this->placementTime() < $this->selfFenceDeadline) {
            $this->disarmIsolation($nodeId);
            // The same leader and term can restore confirmation without a new view or membership change.
            if (($this->hosted[HilosAgentType::HILOS_ANALYTICS_VISITS] ?? null)?->workerStarted) {
                $this->holdWake?->__invoke(HilosAgentType::HILOS_ANALYTICS_VISITS);
            }
        }
    }

    /** @param string $nodeId Placing master whose timely return ended isolation */
    private function disarmIsolation(string $nodeId): void
    {
        Logger::info("Self-fence disarmed: placing leader '{$nodeId}' is back before the grace elapsed");
        $this->selfFenceDeadline = null;
        $this->cancelTimer(PlacementDuty::SelfFence, $this->selfNodeId);
        $this->selfFenceCause = null;
        foreach ($this->isolatedHostedFacts as $agentId => $fact) {
            if (($this->isolatedHostedFacts[$agentId] ?? null) === $fact) {
                unset($this->isolatedHostedFacts[$agentId]);
                $this->commitHostedFact($fact, canWaitForAuthority: true);
            }
        }
    }

    /**
     * @param string $nodeId Returning host whose loss armed isolation or failover
     * @param ?PlacementDeparture $departure Exact period that ended
     */
    private function callOffLossOf(string $nodeId, ?PlacementDeparture $departure): void
    {
        if ($this->selfFenceDeadline !== null && $nodeId === $this->placingLeaderId && !$this->usesMembershipLeadership()) {
            $this->disarmIsolation($nodeId);
        }
        if (!$this->isLeader) {
            return;
        }

        $calledOff = 0;
        foreach ($this->failoverDeadlines as $agentId => $duty) {
            if ($duty->nodeId === $nodeId && $duty->departure === $departure) {
                unset($this->failoverDeadlines[$agentId]);
                $this->cancelTimer(PlacementDuty::Failover, $agentId);
                $calledOff++;
            }
        }

        if ($calledOff > 0) {
            Logger::info("Failover of {$calledOff} agent(s) on '{$nodeId}' called off: the node is back before the grace elapsed");
        }
    }

    /**
     * Revisit pending asks on the returning node when there is no hosted reconciliation.
     *
     * @param string $nodeId Host whose departure marker was cleared
     */
    private function answerReturningPlacementAskers(string $nodeId): void
    {
        $generation = $this->authorityGeneration;
        foreach (array_keys($this->placementVerdictWaiters) as $agentId) {
            if (!$this->isCurrentPass($generation) || !$this->ownsLocalPlacementAuthority() || isset($this->offlineDepartures[$nodeId])) {
                return;
            }
            $record = $this->registry->get($agentId);
            if ($record?->nodeId !== $nodeId || $record->state !== PlacementState::Started
                || (($this->restartsElsewhere[$agentId]['direct'] ?? false) && !$this->restartsElsewhere[$agentId]['placing'])) {
                continue;
            }
            try {
                $this->answerPlacementAskers(
                    $agentId, PeerPlacementVerdictDTO::placed($record->agentType, $record->agentIndex, $nodeId), livePlacement: $record,
                );
            } catch (PeerTransportException $failure) {
                Logger::warning("Could not answer placement requests for '{$agentId}' after '{$nodeId}' returned: {$failure->getMessage()}");
            }
        }
    }

    /**
     * Calls off the failover of one agent, now that the leader has sent it a placement of its own
     * (HIL-447).
     *
     * The placement is the leader's answer to the loss that armed the deadline, so the deadline
     * speaks about it no more, whichever node the agent went to. Back on the very node it was lost
     * from, any deadline that outlived its return would fire at the fresh record, take the running
     * agent for lost and, with no other node to take it, mark it unplaced, after which the leader
     * counts that node's room short of what it holds. On another
     * node it would stand in the way of the deadline that node's own loss arms, and then drop
     * itself as stale. Nothing armed, nothing done.
     *
     * @param string $agentId Agent id just placed
     * @param string $nodeId Node id the placement was sent to
     * @param ?PlacementTimer $expected Exact wait observed before the external placement port
     */
    private function callOffFailoverOf(string $agentId, string $nodeId, ?PlacementTimer $expected): void
    {
        if ($expected === null || ($this->timers[PlacementDuty::Failover->value][$agentId] ?? null) !== $expected) {
            return;
        }
        $lostNodeId = ($this->failoverDeadlines[$agentId] ?? null)?->nodeId;
        if ($lostNodeId === null) {
            return;
        }

        unset($this->failoverDeadlines[$agentId]);
        $this->cancelTimer(PlacementDuty::Failover, $agentId);
        Logger::info("Failover of '{$agentId}' armed by the loss of '{$lostNodeId}' called off: placed afresh on '{$nodeId}'");
    }

    /**
     * Makes this node answer to the leader that owns the picture of its agents.
     *
     * A leader owns that picture by placing work here or rebuilding it from this node. Taking
     * over from another leader ends the isolation the old leader's loss armed, because this node
     * is no longer cut off from the leader responsible for its placements (HIL-440); taking over
     * from nobody ends the fence a lost quorum armed, because a leader holds the work again
     * (HIL-1217).
     *
     * @param string $leaderNodeId Id of the leader that owns this node's placement picture
     * @param int $term Current authority term, independent of an adopted order's issuance
     */
    private function answerTo(string $leaderNodeId, int $term): void
    {
        if ($leaderNodeId === $this->placingLeaderId && $term === $this->placingAuthorityTerm) {
            return;
        }

        if ($this->selfFenceDeadline !== null) {
            Logger::info("Self-fence called off: leader '{$leaderNodeId}' took over this node's placements"
                . ($this->placingLeaderId === null ? '' : " from '{$this->placingLeaderId}'"));
            $this->selfFenceDeadline = null;
            $this->cancelTimer(PlacementDuty::SelfFence, $this->selfNodeId);
            $this->selfFenceCause = null;
        }

        ++$this->authorityGeneration;
        $this->retirePlacementProofs();
        $this->signalStartHints = [];
        $this->isolatedHostedFacts = [];
        $this->placingLeaderId = $leaderNodeId;
        $this->placingAuthorityTerm = $term;
        $this->receivedStops = array_filter(
            $this->receivedStops,
            static fn(ReceivedPlacementStop $stop): bool => $stop->order->authorityTerm === $term,
        );
        $this->placingAuthorityNodeId = $leaderNodeId;
        $this->refuseLocalPlaceReplies();
        $this->markPlacementReady();
        $this->holdWake?->__invoke(null);
    }

    /**
     * Applies hosted evidence, advances failover and self-fence timers, and retries
     * at most one waiting record on the leader. Every deadline inside the pass uses the supplied
     * time, including failures raised by synchronous callbacks.
     *
     * @param float $now Local monotonic observation in seconds
     * @throws EnvException When cluster mode cannot be read while confirming an early view
     * @throws PeerTransportException When the leader's snapshot metadata is invalid
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws Throwable When the standalone placement cannot finish a cleanup step
     */
    public function tick(float $now): void
    {
        if ($this->ownsPeerCleanup && $this->eventLoop === null) {
            $this->peerCleanup->advance();
        }
        $previousNow = $this->tickNow;
        $this->tickNow = $now;
        try {
            $this->advancePlacement($now);
        } finally {
            $this->tickNow = $previousNow;
        }
    }

    private function markPlacementReady(): void
    {
        $this->placementReady = true;
        $this->placementWork?->markReady();
    }

    /**
     * @param int $authority Authority captured before a synchronous port call
     * @param ?int $binding Binding captured by a bounded pass, including manual ticks
     * @return bool Whether the old guarded pass still owns this authority and native binding
     */
    private function isCurrentPass(int $authority, ?int $binding = null): bool
    {
        return $authority === $this->authorityGeneration
            && ($binding === null || $binding === $this->bindingGeneration)
            && (!$this->dispatching || ($this->eventLoop !== null && $this->dispatchBinding === $this->bindingGeneration));
    }

    /** @return bool Whether placement duties or addressed observations are ready */
    private function hasRunnableTimers(): bool
    {
        return $this->retryRegistrations !== []
            || $this->drainRegistrations !== []
            || ($this->readyTimers[PlacementDuty::Drain->value] ?? []) !== []
            || (!$this->buildingHostedPlacement && $this->hostedPlacement?->recoveryWork === null
                && ($this->drains?->hasReadyWork() || $this->drainRestartSearches !== [] || $this->drainStopReplays !== []
                    || ($this->hostedPlacement?->drainAdmissions ?? []) !== [] || ($this->hostedPlacement?->drainReadyCleanups ?? []) !== []))
            || ($this->readyTimers[PlacementDuty::SelfFence->value] ?? []) !== []
            || ($this->readyTimers[PlacementDuty::HostedDeparture->value] ?? []) !== []
            || (!$this->buildingHostedPlacement && (($this->hostedPlacement?->ordinaryReadyCount() ?? 0) > 0
                || $this->hostedPlacement?->recoveryWork !== null || $this->hostedPlacement?->hasPictureWork()))
            || ($this->hostedStops === [] && $this->hostedSnapshotWaits !== [])
            || ($this->readyTimers[PlacementDuty::Failover->value] ?? []) !== []
            || ($this->readyTimers[PlacementDuty::Retry->value] ?? []) !== [];
    }

    /**
     * @param PlacementDuty $duty Exact owner phase
     * @param string $key Agent or node address
     * @param ?float $at Original due, null to retire the request
     * @param bool $reportRetryFailure Whether the active attempt must also receive its registration error
     * @return ?PlacementTimer The requested wait, absent when retiring it
     * @throws EventLoopException When the native deadline cannot be armed
     */
    private function armTimer(PlacementDuty $duty, string $key, ?float $at, bool $reportRetryFailure = false): ?PlacementTimer
    {
        $timer = $this->timers[$duty->value][$key] ?? null;
        if ($at === null || $timer?->at !== $at) {
            $this->cancelTimer($duty, $key);
            if ($at === null) {
                return null;
            }
            $timer = new PlacementTimer($at);
            $this->timers[$duty->value][$key] = $timer;
            if ($duty === PlacementDuty::Retry && ($record = $this->registry->get($key)) !== null) {
                unset($this->retiredRetries[$record]);
            }
        }
        $failure = $this->registerTimer($duty, $key, $timer);
        if ($reportRetryFailure && $failure !== null) {
            throw $failure;
        }
        return $timer;
    }

    /**
     * @param PlacementDuty $duty Exact owner phase
     * @param string $key Agent or node address
     * @param PlacementTimer $timer Original absolute deadline
     * @return ?PlacementRetryRegistrationException Failure for the caller that owns the attempt's verdict
     * @throws EventLoopException When a different duty cannot register or the poll fails
     */
    private function registerTimer(PlacementDuty $duty, string $key, PlacementTimer $timer): ?PlacementRetryRegistrationException
    {
        $selection = null;
        if ($duty === PlacementDuty::Retry) {
            $pending = $this->retryRegistrations[$key] ?? null;
            if ($pending !== null && $pending[0] === $timer && $this->ownsRetryRegistration($pending[1], $timer)) {
                return null;
            }
            unset($this->retryRegistrations[$key]);
            $selection = $this->placementSelection($key, $this->bindingGeneration);
            $selection->checksRetry = true;
            $selection->retry = $timer;
        }
        try {
            $this->bindTimer($duty, $key, $timer, $selection);
        } catch (EventLoopException $failure) {
            if ($duty === PlacementDuty::Drain && !$failure instanceof EventLoopPollException
                && !$failure instanceof PlacementRetryRegistrationException
                && ($this->timers[$duty->value][$key] ?? null) === $timer && $timer->handle === null) {
                $this->drainRegistrations[$key] = $timer;
                $this->markPlacementReady();
                return null;
            }
            if ($selection === null || $failure instanceof EventLoopPollException || $failure instanceof PlacementRetryRegistrationException) {
                throw $failure;
            }
            $error = new PlacementRetryRegistrationException($selection, $timer, $failure);
            if ($this->ownsRetryRegistration($selection, $timer) && !$this->restoreRetryTimer($selection, $timer)
                && $this->ownsRetryRegistration($selection, $timer)) {
                $this->retryRegistrations[$key] = [$timer, $selection];
                $this->markPlacementReady();
            }
            return $error;
        }
        return null;
    }

    /**
     * @param PlacementSelection $selection Exact waiting record and refusal that requested a native retry
     * @param ?PlacementTimer $timer Exact logical request, absent when there was no wait to register
     * @return bool Whether this registration still serves the same waiting placement
     */
    private function ownsRetryRegistration(PlacementSelection $selection, ?PlacementTimer $timer): bool
    {
        return $timer !== null && $this->isLeader && $this->ownsPlacementSelection($selection)
            && ($this->timers[PlacementDuty::Retry->value][$selection->agentId] ?? null) === $timer
            && $selection->record !== null && $this->isWaiting($selection->record);
    }

    /**
     * @param PlacementSelection $selection Waiting placement whose Retry has no native registration
     * @param PlacementTimer $timer Exact remaining duty
     * @return bool Whether a native handle or an addressed ready slot took the duty
     * @throws EventLoopException When native polling or another placement's retry fails
     */
    private function restoreRetryTimer(PlacementSelection $selection, PlacementTimer $timer): bool
    {
        $key = $selection->agentId;
        if ($timer->at <= $this->placementTime()) {
            $this->readyTimers[PlacementDuty::Retry->value][$key] = $timer;
            $this->markPlacementReady();
            return true;
        }
        try {
            $this->bindTimer(PlacementDuty::Retry, $key, $timer, $selection);
            return true;
        } catch (EventLoopException $registration) {
            if ($registration instanceof EventLoopPollException || $registration instanceof PlacementRetryRegistrationException) {
                throw $registration;
            }
            Logger::warning("Placement retry timer for {$key} failed: {$registration->getMessage()}");
            return false;
        }
    }

    /**
     * @throws EventLoopException When native polling or another placement's retry fails
     * @throws PeerTransportException When the retired registration's diagnosis cannot be sent
     */
    private function finishRetryRegistration(): void
    {
        // Consume the original registry notification before retiring its last source.
        $key = array_key_first($this->retryRegistrations);
        if ($key === null || isset($this->dirtyAgents[$key])) {
            return;
        }
        [$timer, $selection] = $this->retryRegistrations[$key];
        unset($this->retryRegistrations[$key]);
        $agentId = $selection->agentId;
        if (!$this->ownsRetryRegistration($selection, $timer)) {
            return;
        }
        $restored = $this->restoreRetryTimer($selection, $timer);
        if ($this->ownsRetryRegistration($selection, $timer)) {
            if ($restored) {
                if (isset($this->pendingPlacementDiagnoses[$agentId])) {
                    $this->queuePlacementDiagnosis($agentId);
                }
                return;
            }
            if ($timer->handle === null && !isset($this->readyTimers[PlacementDuty::Retry->value][$agentId])) {
                $this->cancelTimer(PlacementDuty::Retry, $agentId);
                unset($this->retryAt[$agentId], $this->retryTriggers[$agentId]);
                $selection->retry = null;
                $selection->retiredRetry = $timer;
                $this->retiredRetries[$selection->record] = $timer;
                unset($this->pendingPlacementDiagnoses[$agentId]);
                $this->answerPlacementDiagnosis($selection->record, selection: $selection);
            }
        }
    }

    /**
     * @param PlacementDuty $duty Exact owner phase
     * @param string $key Agent or node address
     * @param PlacementTimer $timer Exact logical request incarnation
     * @param ?PlacementSelection $retry Waiting placement at the Retry registration port
     * @throws EventLoopException When the original deadline cannot be armed
     */
    private function bindTimer(PlacementDuty $duty, string $key, PlacementTimer $timer, ?PlacementSelection $retry): void
    {
        if ($this->eventLoop === null || $timer->handle !== null
            || ($this->readyTimers[$duty->value][$key] ?? null) === $timer) {
            return;
        }
        $owner = WeakReference::create($this);
        $request = WeakReference::create($timer);
        $generation = $this->bindingGeneration;
        $authority = $this->authorityGeneration;
        $handle = $this->eventLoop->createTimer(static function () use ($owner, $request, $generation, $authority, $duty, $key): void {
            $placement = $owner->get();
            $timer = $request->get();
            if ($placement !== null && $timer !== null && $placement->bindingGeneration === $generation
                && (($duty !== PlacementDuty::Retry && $duty !== PlacementDuty::Drain) || $placement->authorityGeneration === $authority)
                && ($placement->timers[$duty->value][$key] ?? null) === $timer) {
                $placement->readyTimers[$duty->value][$key] = $timer;
                $placement->markPlacementReady();
            }
        });
        try {
            $handle->armAt($timer->at);
        } catch (Throwable $failure) {
            $handle->close();
            throw $failure;
        }
        if ($generation !== $this->bindingGeneration || ($this->timers[$duty->value][$key] ?? null) !== $timer
            || ($retry !== null && !$this->ownsRetryRegistration($retry, $timer)) || $timer->handle !== null) {
            $handle->close();
            return;
        }
        $timer->handle = $handle;
    }

    /**
     * @param string $agentId Address whose attempt reached the retry deadline
     * @param PlacementRetryRegistrationException $failure Exact registration interrupted during this attempt
     * @param ?PlacementVerdictSink $immediateVerdict Local recipient for a synchronous ask
     * @param ?Closure(Throwable, bool, ?PlacementSelection=): void $onAttemptFailure Disposition after Retry or verdict took ownership
     * @throws Throwable When the error belongs to another attempt, the native poll fails, or the live caller propagates it
     */
    private function answerRetryRegistrationFailure(string $agentId, PlacementRetryRegistrationException $failure,
        ?PlacementVerdictSink $immediateVerdict = null, ?Closure $onAttemptFailure = null): void
    {
        if ($failure->selection->agentId !== $agentId) {
            throw $failure;
        }
        $diagnosis = $failure->selection;
        if ($this->ownsSelectionFacts($diagnosis) && $this->ownsDiagnosisRetry($diagnosis) && $this->ownsLocalPlacementAuthority()) {
            $diagnosis->binding = $this->bindingGeneration;
        }
        if (!$this->ownsRetryRegistration($diagnosis, $failure->timer)) {
            $onAttemptFailure?->__invoke($failure->getPrevious(), true);
            return;
        }
        $waiters = $this->placementVerdictWaiters[$agentId] ?? [];
        if ($onAttemptFailure !== null && count($waiters) === 1 && isset($waiters[0])
            && !$this->awaitsPeerPlacement?->__invoke($agentId) && $this->ownsRetryRegistration($failure->selection, $failure->timer)) {
            $onAttemptFailure($failure->getPrevious(), false);
            $onAttemptFailure = null;
        }
        if ($this->ownsRetryRegistration($diagnosis, $failure->timer)) {
            $this->answerPlacementDiagnosis($diagnosis->record, $immediateVerdict, $diagnosis);
        }
        $onAttemptFailure?->__invoke($failure->getPrevious(), true, $diagnosis);
    }

    /**
     * @param PlacementDuty $duty Exact owner phase
     * @param string $key Retiring request address
     */
    private function cancelTimer(PlacementDuty $duty, string $key): void
    {
        if ($duty === PlacementDuty::Retry) {
            unset($this->retryRegistrations[$key]);
        } elseif ($duty === PlacementDuty::Drain) {
            unset($this->drainRegistrations[$key]);
        }
        ($this->timers[$duty->value][$key] ?? null)?->handle?->close();
        unset($this->timers[$duty->value][$key], $this->readyTimers[$duty->value][$key]);
    }

    private function clearLeaderTimers(): void
    {
        foreach ([PlacementDuty::Failover, PlacementDuty::Retry, PlacementDuty::HostedDeparture, PlacementDuty::Drain] as $duty) {
            $this->clearTimers($duty);
        }
        $this->capacityWakeAt = null;
        $this->capacityFollowupAt = null;
        $this->capacityCohort = [];
    }

    /** @param PlacementDuty $duty Retiring term-local native cohort */
    private function clearTimers(PlacementDuty $duty): void
    {
        if ($duty === PlacementDuty::Retry) {
            $this->retryRegistrations = [];
        } elseif ($duty === PlacementDuty::Drain) {
            $this->drainRegistrations = [];
        }
        foreach ($this->timers[$duty->value] ?? [] as $timer) {
            $timer->handle?->close();
        }
        unset($this->timers[$duty->value], $this->readyTimers[$duty->value]);
    }

    /**
     * @param PlacementDuty $duty Exact owner phase
     * @param int $limit Maximum addresses consumed, including stale keys
     * @return list<string> One finite prefix of fired addresses, consumed before external effects
     */
    private function consumeReadyTimers(PlacementDuty $duty, int $limit = self::SCHEDULING_PORTION_SIZE): array
    {
        $keys = [];
        $remaining = $limit;
        while ($remaining-- > 0 && ($key = array_key_first($this->readyTimers[$duty->value] ?? [])) !== null) {
            unset($this->readyTimers[$duty->value][$key]);
            $keys[] = (string)$key;
        }

        return $keys;
    }

    /**
     * Update Stop eligibility with the registry fact. Scheduling waits until the mutation caller
     * has retired its previous obligations.
     *
     * @param ?string $agentId Changed address, null for a clear or capacity basis fact
     */
    private function noteRegistryChanged(?string $agentId): void
    {
        if ($agentId !== null) {
            $record = $this->registry->get($agentId);
            $basis = $this->hostedPlacement;
            if ($basis !== null && $record?->placementId !== null) {
                $order = $basis->orders[$agentId] ?? null;
                if ($order === null || $order->precedes($record->placementId)) {
                    $basis->orders[$agentId] = $record->placementId;
                }
            }
            if (isset($basis?->inherited[$agentId]) && $basis->inherited[$agentId] !== $record) {
                $basis->inherit($agentId, null);
            }
            $pending = $this->pendingPeerPlacements[$agentId] ?? null;
            if (isset($basis?->historicalRecords[$agentId]) && $basis->historicalRecords[$agentId] !== $record
                && !($pending !== null && !$pending->admitted && $pending->order === $record)) {
                unset($basis->historicalRecords[$agentId]);
            }
            $basis?->wake($agentId);
            if (isset($this->pendingPeerPlacements[$agentId]) && $this->pendingPeerPlacements[$agentId]->order !== $record) {
                unset($this->pendingPeerPlacements[$agentId]);
            }
            $restored = $this->restoredPeerPlacements[$agentId][0] ?? null;
            if ($restored !== null && (!$record?->state->hostsAgent() || $restored->nodeId !== $record->nodeId
                || !$restored->placementId->equals($record->placementId))) {
                unset($this->restoredPeerPlacements[$agentId]);
            }
            $this->dirtyAgents[$agentId] ??= ++$this->dirtySequence;
            $stop = $this->peerStops[$agentId] ?? null;
            if ($stop !== null) {
                if ($this->hostedStopRejoin) {
                    if (!$stop->matches($record) || $this->isWaiting($record)) {
                        $this->forgetPeerStop($agentId);
                    } elseif (($this->hostedStopDuties[$stop->nodeId][$agentId] ?? null) !== $stop) {
                        $stop->indexedSequence = ++$this->peerStopSendSequence;
                        $this->hostedStopDuties[$stop->nodeId][$agentId] = $stop;
                    }

                }
            }
        } elseif ($this->registry->count() === 0) {
            $this->pendingPeerPlacements = [];
            $this->restoredPeerPlacements = [];
            $this->retireStopOrders();
            $this->resetAgents += $this->indexedAgents;
        }
        $this->markPlacementReady();
    }

    /**
     * @param float $now Guarded discovery time for waiting retries
     * @throws EventLoopException When an addressed native deadline cannot be armed
     */
    private function reconcileRegistry(float $now): void
    {
        $generation = $this->authorityGeneration;
        $binding = $this->bindingGeneration;
        $remaining = self::SCHEDULING_PORTION_SIZE;
        while ($remaining-- > 0 && $this->isCurrentPass($generation, $binding)) {
            $key = array_key_first($this->resetAgents) ?? array_key_first($this->dirtyAgents);
            if ($key === null) {
                break;
            }
            unset($this->resetAgents[$key], $this->dirtyAgents[$key]);
            $agentId = (string)$key;
            $record = $this->registry->get($agentId);
            if ($this->isPublishingFailoverRefusal($record)) {
                continue;
            }
            if ($record === null) {
                unset($this->indexedAgents[$key], $this->unplacedAgents[$key]);
            } else {
                $this->indexedAgents[$key] = true;
                if ($record->state === PlacementState::Unplaced) {
                    $this->unplacedAgents[$key] = true;
                } else {
                    unset($this->unplacedAgents[$key]);
                }
            }
            $stop = $this->peerStops[$agentId] ?? null;
            if ($stop !== null && !$stop->matches($record)) {
                $this->forgetPeerStop($agentId);
            }
            $pending = $this->pendingPlacementDiagnoses[$agentId] ?? null;
            if ($this->isLeader && $record !== null && $this->isWaiting($record)) {
                if (!$pending instanceof PlacementSelection || !$this->ownsSelectionFacts($pending)
                    || !$this->ownsDiagnosisRetry($pending)) {
                    $this->reconcileWaitingRetry($record, $now);
                }
            } elseif ($this->isLeader && $record?->state === PlacementState::Started && $record->nodeId !== null) {
                $this->placementStarted($agentId, $record->nodeId);
            } elseif ($this->isLeader && $record?->state === PlacementState::Placing) {
                // The timer sleeps; Started still owes the original attempt its resumed fact.
                $this->cancelTimer(PlacementDuty::Retry, $agentId);
            } else {
                unset($this->retryAt[$agentId], $this->retryTriggers[$agentId]);
                $this->cancelTimer(PlacementDuty::Retry, $agentId);
            }
            if (!$this->isCurrentPass($generation, $binding)) {
                if (isset($this->pendingPlacementDiagnoses[$agentId])) {
                    $this->queuePlacementDiagnosis($agentId);
                }
                break;
            }
            $failover = $this->failoverDeadlines[$agentId] ?? null;
            if ($failover !== null && !$this->matchesFailover($agentId, $failover, $this->registry->get($agentId))) {
                unset($this->failoverDeadlines[$agentId]);
                $this->cancelTimer(PlacementDuty::Failover, $agentId);
            }
            if (isset($this->pendingPlacementDiagnoses[$agentId]) && ($current = $this->currentPlacementDiagnosis($agentId)) !== null) {
                $pending = $this->pendingPlacementDiagnoses[$agentId];
                unset($this->pendingPlacementDiagnoses[$agentId]);
                $diagnosis = $this->placementSelection($agentId);
                if ($pending instanceof PlacementSelection && $this->ownsSelectionFacts($pending) && $this->ownsDiagnosisRetry($pending)) {
                    $diagnosis->checksRetry = true;
                    $diagnosis->retiredRetry = $pending->retiredRetry;
                }
                $this->answerPlacementDiagnosis($current, selection: $diagnosis);
            }
        }
    }

    /**
     * @param string $agentId Address whose waiters may need another owner's result
     * @return ?PlacementRecord Accepted negative result current waiters can receive
     */
    private function currentPlacementDiagnosis(string $agentId): ?PlacementRecord
    {
        if (!$this->ownsLocalPlacementAuthority() || !isset($this->placementVerdictWaiters[$agentId])
            || isset($this->retryRegistrations[$agentId])) {
            return null;
        }
        $record = $this->registry->get($agentId);
        if ($this->isPublishingFailoverRefusal($record)) {
            return null;
        }
        if ($record?->state === PlacementState::Refused) {
            return $record;
        }
        return $record !== null && $this->isWaiting($record) && $record->reason !== null ? $record : null;
    }

    /**
     * Reuse the registry's addressed work when a diagnosis changes with an equal record,
     * or the delivering pass lost its binding.
     *
     * @param string $agentId Address whose live remainder the current owner will visit
     * @param ?PlacementSelection $basis Interrupted diagnosis, including the absence of Retry after its final failure
     */
    private function queuePlacementDiagnosis(string $agentId, ?PlacementSelection $basis = null): void
    {
        if (isset($this->placementVerdictWaiters[$agentId])) {
            if ($basis?->retiredRetry !== null && $this->ownsSelectionFacts($basis) && $this->ownsDiagnosisRetry($basis)) {
                $this->pendingPlacementDiagnoses[$agentId] = $basis;
            } else {
                $this->pendingPlacementDiagnoses[$agentId] ??= true;
            }
            $this->dirtyAgents[$agentId] ??= ++$this->dirtySequence;
            $this->markPlacementReady();
        }
    }

    /**
     * @param string $agentId Agent whose host was lost
     * @param string $nodeId Lost host
     * @throws EventLoopException When the isolation deadline cannot be armed
     */
    private function armFailover(string $agentId, string $nodeId): void
    {
        $departure = $this->offlineDepartures[$nodeId] ?? null;
        $record = $this->registry->get($agentId);
        if (!$this->isLeader || $departure === null || $record?->nodeId !== $nodeId) {
            return;
        }
        $armed = $this->failoverDeadlines[$agentId] ?? null;
        if ($armed !== null) {
            if ($this->matchesFailover($agentId, $armed, $record)) {
                return;
            }
            unset($this->failoverDeadlines[$agentId]);
            $this->cancelTimer(PlacementDuty::Failover, $agentId);
        }
        $cancellation = $record->state === PlacementState::Stopped ? $record : null;
        $stop = $cancellation === null ? null : ($this->peerStops[$agentId] ?? null);
        if (!$record->state->hostsAgent() && !$stop?->matches($cancellation)) {
            return;
        }
        $deadline = $departure->since + $this->failoverGraceSec;
        $this->failoverDeadlines[$agentId] = new PlacementFailover($nodeId, $departure, $deadline, $cancellation, $stop);
        $this->armTimer(PlacementDuty::Failover, $agentId, $deadline);
    }

    /**
     * @param string $agentId Agent whose failover is due
     * @param PlacementFailover $armed Original loss and optional cancellation
     * @param ?PlacementRecord $record Current placement
     * @return bool Whether the same isolation wait still owns this placement
     */
    private function matchesFailover(string $agentId, PlacementFailover $armed, ?PlacementRecord $record): bool
    {
        if ($record?->nodeId !== $armed->nodeId || ($this->offlineDepartures[$armed->nodeId] ?? null) !== $armed->departure) {
            return false;
        }
        return $armed->cancellation === null
            ? $record->state->hostsAgent()
            : $record === $armed->cancellation && ($this->peerStops[$agentId] ?? null) === $armed->stop;
    }

    /**
     * A queued wake of an opened node keeps its trigger when a later fact joins it: under the other triggers an
     * agent reconciled with its returned host may be passed over ({@see self::isRejoinReleaseAlreadyUsed()}).
     *
     * @param float $now Actual source fact time
     * @param string $trigger Capacity, online or placement mode fact
     */
    private function queueCapacityWake(float $now, string $trigger): void
    {
        if ($this->capacityWakeAt === null && $this->capacityCohort === []) {
            $this->capacityWakeAt = $now;
            $this->capacityWakeTrigger = $trigger;
            $this->capacityPrepareThrough = $this->dirtySequence;
        } else {
            if ($this->capacityFollowupAt === null || $this->capacityFollowupTrigger !== self::RETRY_PLACEMENT_OPEN) {
                $this->capacityFollowupTrigger = $trigger;
            }
            $this->capacityFollowupAt = $now;
            $this->capacityFollowupThrough = $this->dirtySequence;
        }
        $this->markPlacementReady();
    }

    /**
     * @param float $now Current guarded placement time
     * @param int $generation Authority of the running placement pass
     * @throws EventLoopException When a waiting record's native retry cannot be armed
     */
    private function advanceCapacityCohort(float $now, int $generation): void
    {
        $released = $this->registry->capacityReleaseRevision();
        if ($released !== $this->capacityReleaseRevision) {
            $this->capacityReleaseRevision = $released;
            $this->queueCapacityWake($now, self::RETRY_CAPACITY_RELEASED);
        }
        $firstDirty = array_key_first($this->dirtyAgents);
        if ($this->capacityCohort === [] && $this->capacityWakeAt !== null
            && ($firstDirty === null || $this->dirtyAgents[$firstDirty] > $this->capacityPrepareThrough)) {
            $this->capacityCohort = $this->unplacedAgents;
            $this->capacityCohortAt = $this->capacityWakeAt;
            $this->capacityCohortTrigger = $this->capacityWakeTrigger;
            $this->capacityWakeAt = null;
        }
        $remaining = self::SCHEDULING_PORTION_SIZE;
        while ($remaining-- > 0 && $this->isCurrentPass($generation) && ($key = array_key_first($this->capacityCohort)) !== null) {
            unset($this->capacityCohort[$key]);
            $record = $this->registry->get((string)$key);
            if (!$this->isLeader || $record?->state !== PlacementState::Unplaced || $this->isPublishingFailoverRefusal($record)
                || $this->isRejoinReleaseAlreadyUsed($record, $this->capacityCohortTrigger, $this->capacityPrepareThrough)) {
                continue;
            }
            $this->retryAt[$key] = min($this->retryAt[$key] ?? $now + self::PLACEMENT_RETRY_INTERVAL_SEC, $this->capacityCohortAt);
            $this->retryTriggers[$key] = $this->capacityCohortTrigger;
            if (!$this->hostedPlacement?->isWaiting((string)$key)) {
                $this->armTimer(PlacementDuty::Retry, (string)$key, $this->retryAt[$key]);
            }
        }
        if ($this->isCurrentPass($generation) && $this->capacityCohort === []
            && $this->capacityWakeAt === null && $this->capacityFollowupAt !== null) {
            $this->capacityWakeAt = $this->capacityFollowupAt;
            $this->capacityWakeTrigger = $this->capacityFollowupTrigger;
            $this->capacityPrepareThrough = $this->capacityFollowupThrough;
            $this->capacityFollowupAt = null;
        }
    }

    /**
     * @param float $now Supplied time shared by timers and the bounded retry pass
     * @param bool $native Whether only addressed ready work may advance
     * @throws EnvException When cluster mode cannot be read while confirming an early view
     * @throws PeerTransportException When the leader's snapshot metadata is invalid
     * @throws EventLoopException When the replacement cannot arm a deadline
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws RtCollectionNotReadableException When the restart reply cannot read the runtime roster
     * @throws InvalidFormatException When an addressed stop cannot report completion
     * @throws RandomException When a drain request cannot obtain entropy
     */
    private function advancePlacement(float $now, bool $native = false): void
    {
        $this->drains?->reconcile($this->isLeader ? $this->leaderTerm : null);
        $generation = $this->authorityGeneration;
        $binding = $this->bindingGeneration;
        if ($native) {
            $this->finishRetryRegistration();
        }
        if (!$this->isCurrentPass($generation, $binding)) {
            return;
        }
        $this->confirmPlacementTopicView();
        if (!$this->isCurrentPass($generation, $binding)) {
            return;
        }
        $this->advanceHostedSnapshotWaits();
        if (!$this->isCurrentPass($generation, $binding)) {
            return;
        }
        // Import first: no failover, request or automatic retry can outrun inherited cancellation.
        $this->advanceHostedPlacement($now, $native);
        if (!$this->isCurrentPass($generation, $binding)) {
            return;
        }
        $due = $native
            ? array_slice($this->readyTimers[PlacementDuty::Failover->value] ?? [], 0, self::SCHEDULING_PORTION_SIZE, true)
            : $this->failoverDeadlines;
        foreach ($due as $key => $expected) {
            if (!$this->isCurrentPass($generation, $binding) || !$this->isLeader) {
                break;
            }
            $agentId = (string)$key;
            $armed = $this->failoverDeadlines[$agentId] ?? null;
            if ($this->hostedPlacement !== null && $this->hostedRecoveryHolds($this->hostedPlacement, $agentId)) {
                continue;
            }
            if (($native && (($this->readyTimers[PlacementDuty::Failover->value][$agentId] ?? null) !== $expected
                    || ($this->timers[PlacementDuty::Failover->value][$agentId] ?? null) !== $expected))
                || (!$native && $armed !== $expected)) {
                continue;
            }
            if ($armed !== null && $now >= $armed->deadline) {
                unset($this->failoverDeadlines[$agentId]);
                $this->cancelTimer(PlacementDuty::Failover, $agentId);
                if ($this->matchesFailover($agentId, $armed, $this->registry->get($agentId))) {
                    if ($armed->cancellation !== null) {
                        $this->confirmCanceledStop($agentId, $armed->nodeId, $armed);
                    } else {
                        $this->failOver($agentId, $armed);
                    }
                }
            }
        }

        if (!$this->isCurrentPass($generation, $binding)) {
            return;
        }
        $this->reconcileRegistry($now);
        if (!$this->isCurrentPass($generation, $binding)) {
            return;
        }
        if ($native) {
            $this->advanceCapacityCohort($now, $generation);
        }
        if (!$this->isCurrentPass($generation, $binding)) {
            return;
        }
        $this->retryWaiting($now, $native);
        if (!$this->isCurrentPass($generation, $binding)) {
            return;
        }

        if ($this->selfFenceDeadline !== null && $now >= $this->selfFenceDeadline) {
            $cause = $this->selfFenceCause;
            $this->selfFenceDeadline = null;
            $this->selfFenceCause = null;
            $this->cancelTimer(PlacementDuty::SelfFence, $this->selfNodeId);
            $this->selfFence($cause);
        }
        if (!$this->isCurrentPass($generation, $binding)) {
            return;
        }

        $this->publishPlacementView();
        if ($this->drainSource === null || !$this->isCurrentPass($generation, $binding)) {
            return;
        }
        $budget = $this->drainSource->advance(self::SCHEDULING_PORTION_SIZE);
        if ($budget > 0 && $this->isLeader && !$this->buildingHostedPlacement && $this->hostedPlacement?->recoveryWork === null
            && $this->isCurrentPass($generation, $binding)) {
            $this->advanceDrains($budget, $now, $native, $generation, $binding);
        }
    }

    /**
     * Manual deadlines are in arm order, each the same interval from a monotonic observation.
     * Native callbacks only mark the exact wait ready. Leave room for the execution queue.
     *
     * @param int $budget Steps left after local collection
     * @param float $now Current placement time
     * @param bool $native Whether the loop owns the deadlines
     * @param int $generation Original placement authority
     * @param int $binding Original event loop binding
     * @throws EventLoopException When a retained registration or placement fails
     * @throws RandomException When a drain request cannot obtain entropy
     */
    private function advanceDrains(int $budget, float $now, bool $native, int $generation, int $binding): void
    {
        $duty = PlacementDuty::Drain;
        if ($native && ($key = array_key_first($this->drainRegistrations)) !== null) {
            $timer = $this->drainRegistrations[$key];
            if ($timer->at <= $now) {
                $this->readyTimers[$duty->value][$key] = $timer;
            } else {
                $this->bindTimer($duty, (string)$key, $timer, null);
            }
            if (!$this->isCurrentPass($generation, $binding)) {
                return;
            }
            unset($this->drainRegistrations[$key]);
            --$budget;
        }
        while ($budget > intdiv(self::SCHEDULING_PORTION_SIZE, 2)) {
            $key = array_key_first($native ? ($this->readyTimers[$duty->value] ?? []) : ($this->timers[$duty->value] ?? []));
            if ($key === null || $this->timers[$duty->value][$key]->at > $now) {
                break;
            }
            $this->cancelTimer($duty, (string)$key);
            $this->drains->retry((string)$key);
            $work = $this->waitingDrainStopReplays[$key] ?? null;
            if ($work !== null) {
                unset($this->waitingDrainStopReplays[$key]);
                $order = $work->stop->order;
                $this->drainStopReplays[$this->agentId($order->agentType, $order->agentIndex)] = $work;
            }
            --$budget;
        }
        $bound = fn (): bool => $this->isCurrentPass($generation, $binding);
        $basis = $this->hostedPlacement;
        $hostedBudget = $basis === null || ($basis->drainAdmissions === [] && $basis->drainReadyCleanups === []) ? 0
            : ($this->drains->hasReadyWork() || $this->drainRestartSearches !== [] || $this->drainStopReplays !== []
                ? intdiv($budget, 2) : $budget);
        if ($hostedBudget > 0) {
            $cleanupBudget = $basis->drainReadyCleanups === [] ? 0
                : ($basis->drainAdmissions === [] ? $hostedBudget : intdiv($hostedBudget + 1, 2));
            $spent = $cleanupBudget - $this->advanceDrainReadyCleanups($basis, $cleanupBudget, $generation, $binding, $bound);
            $left = $this->advanceDrainHostedAdmissions($basis, $hostedBudget - $spent, $bound);
            $budget -= $hostedBudget - $left;
        }
        if (!$bound()) {
            return;
        }
        $restartBudget = $this->drainRestartSearches === [] && $this->drainStopReplays === [] ? 0
            : ($this->drains->hasReadyWork() ? intdiv($budget, 2) : $budget);
        if ($budget > $restartBudget) {
            $this->drains->advance($this->leaderTerm, $budget - $restartBudget, $bound);
        }
        if ($restartBudget > 0 && $bound()) {
            $replayBudget = $this->drainStopReplays === [] ? 0
                : ($this->drainRestartSearches === [] ? $restartBudget : intdiv($restartBudget + 1, 2));
            if ($replayBudget > 0) {
                $this->advanceDrainStopReplays($replayBudget, $bound);
            }
            if ($restartBudget > $replayBudget && $bound()) {
                $this->advanceDrainRestarts($restartBudget - $replayBudget, $bound);
            }
        }
    }

    /**
     * @param PlacementRecord $record Confirmed waiting decision inherited by the current leader
     * @param float $now Time the new authority took this decision over
     * @throws EventLoopException When Retry cannot register its deadline
     */
    private function recoverWaitingPlacement(PlacementRecord $record, float $now): void
    {
        $agentId = $record->agentId();
        $this->lastPlacementRefusals[$agentId] = new PlacementRefusalSnapshot(
            $record->agentType,
            $record->agentIndex,
            $record->reason ?? 'the last placement attempt did not succeed',
            $record->refusals,
        );
        $this->retryAt[$agentId] = $record->state === PlacementState::Failed ? $now + self::PLACEMENT_RETRY_INTERVAL_SEC : $now;
        $this->retryTriggers[$agentId] = self::RETRY_NEW_LEADER;
        $this->armTimer(PlacementDuty::Retry, $agentId, $this->retryAt[$agentId]);
    }

    /**
     * @param PlacementRecord $donor Imported cancellation intent
     * @param ?PlacementRecord $live Assignment this tombstone actually cancels
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When the executor cannot arm the stop deadline
     */
    private function inheritCancellation(PlacementRecord $donor, ?PlacementRecord $live): void
    {
        $agentId = $donor->agentId();
        $host = $live?->state->hostsAgent() ? $live->nodeId : null;
        $hosted = $host === $this->selfNodeId ? ($this->hosted[$agentId] ?? null) : null;
        $matchesHosted = $hosted === null || ($hosted->placementId === null
            ? $live->placementId === null : $hosted->placementId->equals($live->placementId));
        $stop = $this->peerStops[$agentId] ?? null;
        $cancellation = $this->placementSelection($agentId);
        $cancellation->record = new PlacementRecord(
            $donor->agentType, $donor->agentIndex, $host, PlacementState::Stopped,
            placementId: $live?->placementId ?? $donor->placementId,
        );
        $failure = null;
        try {
            $this->registry->put($cancellation->record);
        } catch (Throwable $raised) {
            $failure = $raised;
        }
        try {
            if ($matchesHosted && $this->isLeader && $this->ownsCancellation($cancellation) && ($this->peerStops[$agentId] ?? null) === $stop
                && ($host !== $this->selfNodeId || ($this->hosted[$agentId] ?? null) === $hosted)) {
                unset($this->lastPlacementRefusals[$agentId], $this->retryAt[$agentId], $this->retryTriggers[$agentId]);
                if ($host === $this->selfNodeId) {
                    $this->revokeOnNode(
                        $donor->agentType, $donor->agentIndex, $host, $this->localCancellationCompleted($agentId, $cancellation),
                        cancellation: $cancellation, expectedHosted: $hosted,
                    );
                } elseif ($host !== null) {
                    $this->revokePeerPlacement($donor->agentType, $donor->agentIndex, $host);
                }
            }
        } catch (Throwable $raised) {
            $failure ??= $raised;
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** @internal Activates the hosted-topic handshake before the first peer opens a session. */
    public function enableHostedStopRejoin(): void
    {
        $this->hostedStopRejoin = true;
    }

    /**
     * Records takeover once cluster leadership independently recognizes the issuer.
     *
     * @internal
     * @param string $nodeId Recognized leader
     * @param int $term Recognized leadership term
     */
    public function recognizeHostedPlacementLeader(string $nodeId, int $term): void
    {
        if ($this->acceptsLeaderCommand($nodeId, $term)) {
            $this->answerTo($nodeId, $term);
        }
    }

    /**
     * Captures the old issuance boundary before membership or any join callback can submit work.
     *
     * @internal
     * @param PeerNodeSession $held Newly selected peer generation
     */
    public function openHostedStopSession(PeerNodeSession $held): void
    {
        $previous = $this->hostedStopSessions[$held->nodeId] ?? null;
        if ($previous?->session->get() === $held || $held->session->endReason() !== null) {
            return;
        }
        $this->hostedStopSessions[$held->nodeId] = new HostedStopRejoin(
            $held, $previous?->session, $this->selfNodeId, $this->leaderTerm,
            $this->authorityGeneration, $this->placementSequence, $this->peerStopSendSequence,
        );
    }

    /**
     * Offers each still-current old duty once on the new session, after membership and the refusal publication.
     *
     * @internal
     * @param PeerNodeSession $held Session whose full handshake finished
     * @param ?Closure(PeerStopAgentDTO, Closure(PeerRequestOutcome, ?Closure=): void, Closure(): void, Closure(): bool): void $sendRefusedStop
     *     Exact request route behind its refusal publication
     */
    public function replayHostedStops(PeerNodeSession $held, ?Closure $sendRefusedStop = null): void
    {
        $cutoff = $this->hostedStopSessions[$held->nodeId] ?? null;
        if ($cutoff?->session->get() !== $held || $cutoff->replayed
            || !$this->isCurrentPass($cutoff->generation) || !$this->ownsLocalPlacementAuthority()) {
            return;
        }
        $cutoff->replayed = true;
        $this->visitHostedStops($held, function (string $agentId, PlacementStop $stop) use ($held, $cutoff, $sendRefusedStop): void {
            if ($this->isCurrentPass($cutoff->generation) && $stop->indexedSequence <= $cutoff->stopSequence
                && $stop->positionedSession !== $cutoff->session && $this->ownsHostedStop($agentId, $stop, $held)) {
                $this->requestStop($agentId, $stop, $stop->dependsOnRefusal ? $sendRefusedStop : null);
            }
        });
    }

    /**
     * Retains the node's addressed walk across native turns. Each visitor still checks the live duty.
     *
     * @param PeerNodeSession $held Exact recipient whose Stop duties are selected
     * @param Closure(string, PlacementStop): void $visit One Stop to check
     */
    private function visitHostedStops(PeerNodeSession $held, Closure $visit): void
    {
        $stops = $this->hostedStopDuties[$held->nodeId] ?? [];
        if ($this->eventLoop === null) {
            foreach ($stops as $agentId => $stop) {
                $visit((string)$agentId, $stop);
            }
            return;
        }

        $walk = (static function () use ($stops): Generator {
            yield from $stops;
        })();
        $this->peerCleanup->schedule(static function () use ($walk, $held, $visit): bool {
            if ($held->session->endReason() !== null || !$walk->valid()) {
                return false;
            }
            $agentId = (string)$walk->key();
            $stop = $walk->current();
            $walk->next();
            $visit($agentId, $stop);
            return $walk->valid();
        });
    }

    /**
     * @param string $agentId Address whose exact duty may continue
     * @param PlacementStop $stop Indexed duty
     * @param PeerNodeSession $held Exact owning session
     * @return bool Whether this leader still owns the duty and the live destination
     */
    private function ownsHostedStop(string $agentId, PlacementStop $stop, PeerNodeSession $held): bool
    {
        return $held->nodeId === $stop->nodeId && !$held->announcedLeave && $held->session->endReason() === null
            && !isset($this->offlineDepartures[$held->nodeId])
            && ($this->hostedStopSessions[$held->nodeId] ?? null)?->session->get() === $held
            && $this->ownsLocalPlacementAuthority() && $stop->order->authorityTerm === $this->leaderTerm
            && ($this->hostedStopDuties[$held->nodeId][$agentId] ?? null) === $stop
            && ($this->peerStops[$agentId] ?? null) === $stop && $stop->matches($this->registry->get($agentId));
    }

    /**
     * @param PeerNodeSession $held Session authoring the hosted fact
     * @param string $agentId Address named by the fact
     * @param ?PlacementId $order Instance named by the fact
     * @return ?PlacementStop Exact duty that the fact may prove or contradict
     */
    private function hostedStopForOrder(PeerNodeSession $held, string $agentId, ?PlacementId $order): ?PlacementStop
    {
        $stop = $this->hostedStopDuties[$held->nodeId][$agentId] ?? null;
        return $stop !== null && $order?->equals($stop->order->placementId) && $this->ownsHostedStop($agentId, $stop, $held) ? $stop : null;
    }

    /**
     * @param HostedSnapshotApplication $work Exact source and full picture behind the host's older local stops
     * @param HostedAgentsPicture $picture Latest continuous picture still covering this address
     * @param string $agentId Address whose exact Stop may have completed
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws EventLoopException When a placement or restart deadline cannot be armed
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    private function observeHostedSnapshotStop(HostedSnapshotApplication $work, HostedAgentsPicture $picture, string $agentId): void
    {
        $held = $work->source;
        $cutoff = $this->hostedStopSessions[$held->nodeId] ?? null;
        $stop = $this->hostedStopDuties[$held->nodeId][$agentId] ?? null;
        if ($cutoff?->session->get() !== $held || $cutoff->previousSession === null || $held->announcedLeaves !== 0
            || $stop === null || ($work->returnedStops[$agentId] ?? null) === $stop || !$this->isCurrentPass($cutoff->generation)
            || $cutoff->term !== $this->leaderTerm || !$cutoff->covers($stop)) {
            return;
        }

        // The author's snapshot barrier covers the old worker even if its address now shows a replacement.
        $id = $stop->order->placementId;
        if (!$id->equals($work->picture->entriesByOrderKey()[$agentId]->placementId ?? null)
            && !$id->equals($picture->entriesByOrderKey()[$agentId]->placementId ?? null)) {
            $this->completeHostedStop($agentId, $stop, $held);
        }
    }

    /**
     * Takes the exact debt before any continuation can reenter placement.
     *
     * @param string $agentId Address whose Stop was confirmed
     * @param PlacementStop $stop Exact duty named by the result or causal fact
     * @param PeerNodeSession $held Current session that supplied the confirmation
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws EventLoopException When a placement or restart deadline cannot be armed
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    private function completeHostedStop(string $agentId, PlacementStop $stop, PeerNodeSession $held): void
    {
        if ($this->ownsHostedStop($agentId, $stop, $held)) {
            $this->settleHostedStop($agentId, $stop);
        }
    }

    /**
     * @param string $agentId Address whose exact placement debt was confirmed
     * @param PlacementStop $stop Current duty validated against the outcome or the source picture
     * @throws EventLoopException When the next placement cannot arm a deadline
     */
    private function settleHostedStop(string $agentId, PlacementStop $stop): void
    {
        $record = $this->registry->get($agentId);
        $order = $stop->order;
        $this->hostedPlacement?->settleStop($agentId, $stop->nodeId,
            new HostedAgentRemoval($order->agentType, $order->agentIndex, $order->placementId));
        $this->forgetPeerStop($agentId);
        $this->completeStoppedPlacement($stop->nodeId, $order->agentType, $order->agentIndex, $record);
    }

    /** @param bool $terminal Whether this master gives up its Stop indexes permanently */
    public function retireStopOrders(bool $terminal = false): void
    {
        $this->hostedStopDuties = [];
        $this->drainStopReplays = [];
        $this->waitingDrainStopReplays = [];
        $this->hostedPlacement?->clearStopRemovals();
        if ($terminal) {
            $this->hostedStopSessions = [];
            $this->hostedSnapshotWaits = [];
        }
    }

    /**
     * @param string $agentId Address held by this obligation
     * @param PlacementStop $stop Previously indexed duty
     */
    private function unindexStop(string $agentId, PlacementStop $stop): void
    {
        unset($this->hostedStopDuties[$stop->nodeId][$agentId]);
        unset($this->drainStopReplays[$agentId]);
        if (($this->waitingDrainStopReplays[$stop->nodeId]->stop ?? null) === $stop) {
            unset($this->waitingDrainStopReplays[$stop->nodeId]);
        }
        $this->hostedPlacement?->forgetStopRemoval($agentId, $stop);
        if (($this->hostedStopDuties[$stop->nodeId] ?? null) === []) {
            unset($this->hostedStopDuties[$stop->nodeId]);
        }
    }

    /** @param string $agentId Address whose current Stop obligation is settled */
    private function forgetPeerStop(string $agentId): void
    {
        $stop = $this->peerStops[$agentId] ?? null;
        if ($stop !== null) {
            unset($this->peerStops[$agentId]);
            $this->unindexStop($agentId, $stop);
            $this->wakeHostedPlacement($agentId);
        }
    }

    /**
     * Publishes the current leader's complete placement view.
     *
     * Registry writes cue its owner through the internal changed-key callback. Publication
     * follows the current finite mutation cohort, coalescing its changes into a complete view.
     *
     * Registry revision includes diagnoses, waiting work, tombstones and deletions even when
     * addresses stay identical. Publication waits for the captured addressed work and its registry index updates.
     *
     * @throws PeerTransportException When the leader's snapshot metadata is invalid
     */
    private function publishPlacementView(): void
    {
        if (!$this->isLeader || $this->publishingFailoverRefusals !== []
            || ($this->registry->revision() === $this->publishedViewRevision && !$this->placementViewRoutesDirty)) {
            return;
        }

        if ($this->placementViewTopic !== null) {
            if ($this->buildingHostedPlacement || $this->hostedPlacement?->recoveryWork !== null
                || !$this->ownsLocalPlacementAuthority()) {
                return;
            }
            if ($this->publishedOriginal === null && $this->registry->count() === 0 && $this->hostedPlacement !== null
                && !$this->canPublishEmptyPlacement($this->hostedPlacement)) {
                // A later first view must capture its own snapshot and queue boundaries.
                $this->viewDirtyThrough = null;
                $this->hostedPlacement->resetViewWait();
                return;
            }
            if ($this->hostedPlacement?->viewAwaitsSnapshots()) {
                return;
            }
            // Addressed decisions can write the registry. Capture their dirty prefix once they have run.
            $this->viewDirtyThrough ??= $this->dirtySequence;
            $firstDirty = array_key_first($this->dirtyAgents);
            if ($this->resetAgents !== [] || ($firstDirty !== null && $this->dirtyAgents[$firstDirty] <= $this->viewDirtyThrough)) {
                return;
            }
            $agents = $this->placementViewAgents();
            $this->viewDirtyThrough = null;
            $this->hostedPlacement?->resetViewWait();
            $this->placementViewRoutesDirty = false;
            if ($this->registry->revision() === $this->publishedViewRevision) {
                if ($this->publishedOriginal?->agents == $agents) {
                    return;
                }
                ++$this->snapshotRevisionOffset;
            }
            $snapshot = new PlacementSnapshot(
                $this->selfNodeId, $this->leaderTerm, $this->registry->revision() + $this->snapshotRevisionOffset, $this->registry->all(),
            );
            $this->retainedSnapshot = $snapshot;
            $this->publishedOriginal = new PlacementView($this->selfNodeId, $agents, $snapshot);
            $this->publishedViewRevision = $this->registry->revision();
            $original = $this->publishedOriginal;
            $this->publishPlacementPicture(new PlacementViewPicture($original));
            $this->clearAcknowledgedHostedFailures($original);
        }
    }

    /**
     * @param HostedPlacementBasis $basis Election's roster and current exact copies
     * @return bool Whether every possible former host has supplied a fact or passed its departure grace
     */
    private function canPublishEmptyPlacement(HostedPlacementBasis $basis): bool
    {
        if (!$basis->rosterKnown) {
            return false;
        }
        foreach ($basis->possibleHosts as $nodeId => $possible) {
            if ($basis->picture((string)$nodeId) === null
                && (!isset($this->offlineDepartures[$nodeId]) || isset($this->timers[PlacementDuty::HostedDeparture->value][$nodeId]))) {
                return false;
            }
        }
        return true;
    }

    private function withdrawPlacementOriginal(): void
    {
        if ($this->publishedOriginal !== null) {
            $this->publishedOriginal = null;
            $this->publishPlacementPicture(new PlacementViewPicture(null));
        }
    }

    /** @param PlacementViewPicture $picture New complete author picture */
    private function publishPlacementPicture(PlacementViewPicture $picture): void
    {
        try {
            $this->placementViewTopic?->publish(new PlacementViewChange($picture));
        } catch (Throwable $failure) {
            Logger::error("Local placement-view publication failed: {$failure->getMessage()}");
        }
    }

    /**
     * Groups the placements worth forwarding to by the node hosting them.
     *
     * An agent no node hosts — failed to start, stopped, degraded for want of a node, or
     * refused an RT claim — is left out under the same rule {@see hostingNode()} applies on
     * this node: it has no node to forward to. Because both sides read this one rule, a copy
     * answers exactly what the original would.
     *
     * @return array<string|int, list<PeerPlacedAgentEntry>> Hosted agent entries, by node id
     */
    private function placementViewAgents(): array
    {
        $agents = [];
        foreach ($this->registry->all() as $record) {
            if (!$record->state->hostsAgent() || $record->nodeId === null || !$this->hasLiveHostedPlacement($record)) {
                continue;
            }

            $agents[$record->nodeId][] = new PeerPlacedAgentEntry($record->agentType, $record->agentIndex);
        }

        return $agents;
    }

    /**
     * Answers which node hosts an agent: from what this node placed itself, else from what the
     * leader told it.
     *
     * The registry comes first because on the leader it IS the truth — the copy is derived from
     * it — and asked first it also keeps a node that never took a term answering exactly as it
     * did before this frame existed. The published copy answers everywhere else, which is the
     * whole point: a non-leader used to answer null for every agent in the cluster and deliver
     * the signal into its own empty floor.
     *
     * The two cannot disagree in a way that matters, because the copy is built from these very
     * records under the rule applied here — an agent no node hosts is left out of both,
     * including Failed, which used to read as an address (HIL-1041).
     *
     * @param string $agentId Agent id to look up
     * @param bool $includeHint Whether a placement reply may supply the address ahead of the published picture
     * @return ?string Hosting node id, or null when nothing places it
     */
    private function hostingNode(string $agentId, bool $includeHint = true): ?string
    {
        $record = $this->registry->get($agentId);
        if ($record !== null) {
            return $record->state->hostsAgent() && !$this->buildingHostedPlacement && $this->hasLiveHostedPlacement($record)
                ? $record->nodeId : null;
        }

        $hint = $this->placementHints[$agentId] ?? null;
        if ($includeHint && $hint !== null) {
            [$ask, $nodeId] = $hint;
            if ($this->acceptsLeaderCommand($ask->leaderNodeId, $ask->authorityTerm)) {
                return $nodeId;
            }
        }
        $snapshot = $this->acceptedPlacementSnapshot;
        try {
            return $snapshot !== null && $this->isConfirmedPlacementView($snapshot)
                ? ($this->placementView[$agentId] ?? null) : null;
        } catch (EnvException $failure) {
            Logger::warning('Cannot confirm placement address authority: ' . $failure->getMessage());
            return null;
        }
    }

    /**
     * Turns a hosting node id — or the absence of one — into the location its holder means.
     *
     * The one place the self-node comparison lives, so that "the node hosting it is this node"
     * and "no node hosts it" cannot be conflated again: both arrive here as a node id or null,
     * and leave as two different cases.
     *
     * @param ?string $nodeId Node id hosting the agent, or null when none is known
     * @return AgentLocation Here for this node, on that node for another, unknown for null
     */
    private function locationOfNode(?string $nodeId): AgentLocation
    {
        if ($nodeId === null) {
            return AgentLocation::unknown();
        }

        return $nodeId === $this->selfNodeId ? AgentLocation::here() : AgentLocation::onNode($nodeId);
    }

    /**
     * Re-places one orphaned agent onto another capable+online node, degrading it when none.
     *
     * Skips an agent that was stopped, moved, or already degraded in the meantime. Otherwise
     * it asks the policy for the best-fit node in the online set (excluding the lost node) and
     * re-runs the ordinary placement primitive onto the pick; when no node is a fit, or the
     * re-placement fails, the agent is degraded to {@see PlacementState::Unplaced}, with why
     * (HIL-447): every node's refusal when none fit, the gate's when the pick refused, the text
     * alone for any other error. Any error is caught so a bad failover never tears down the
     * daemon loop.
     *
     * "Moved" is judged against the node the deadline was armed for, not against the registry
     * alone: within one grace period the agent may have been re-placed onto a neighbour — by
     * the project that supervises the fleet, or by a report the returning node sent — and a
     * deadline that outlived that move speaks about a node the agent no longer sits on (one the
     * leader sent over the mesh has called the deadline off already, HIL-447). Firing
     * it would start a second copy on the node it names, which the guard from HIL-696 refuses
     * for good, leaving the agent unable to run anywhere for the rest of the term.
     *
     * An operator's restart whose host never confirmed the stop goes on to its target from here. A
     * planned move does not: without that confirmation it is over, and the agent is re-placed as if
     * nobody had been moving it.
     *
     * @param string $agentId Agent id whose failover grace has elapsed
     * @param PlacementFailover $grace Exact isolation duty this pass accepted
     * @throws EventLoopException When the replacement cannot arm a deadline
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws RtCollectionNotReadableException When the restart reply cannot read the runtime roster
     */
    private function failOver(string $agentId, PlacementFailover $grace): void
    {
        $lostNodeId = $grace->nodeId;
        $record = $this->registry->get($agentId);
        if ($record === null || $record->state->runsNowhere() || $record->nodeId === null) {
            return;
        }

        if ($record->nodeId !== $lostNodeId) {
            Logger::info("Failover: '{$agentId}' already moved from '{$lostNodeId}' onto '{$record->nodeId}'; stale deadline dropped");
            return;
        }

        $move = $this->restartsElsewhere[$agentId] ?? null;
        $stop = $this->peerStops[$agentId] ?? null;
        if ($move === null && $stop === null && ($this->hostedPlacement?->historicalRecords[$agentId] ?? null) === $record) {
            // Retiring an absent historical reservation does not make its pending intent a new order.
            $waiting = $record->withState(PlacementState::Unplaced);
            $this->hostedPlacement->historicalRecords[$agentId] = $waiting;
            $this->retryAt[$agentId] = $this->placementTime();
            $this->registry->put($waiting);
            return;
        }
        if (($move['direct'] ?? false) && $move['host'] === $lostNodeId && $move['order']->equals($record->placementId)) {
            unset($this->restartsElsewhere[$agentId]);
            $this->forgetPeerStop($agentId);
            $selection = $this->forgetPlacementForContinuation($agentId, true, $grace, $stop, function () use ($agentId, $move): void {
                $this->restartsElsewhere[$agentId] = $move;
            });
            $this->continueDirectMove($record, $move['target'], $selection);
            return;
        }
        $planned = $move !== null && $move['intent']->ended !== null;
        if (!$planned && $this->awaitsRestartStop($agentId, $record)) {
            $this->forgetPeerStop($agentId);
            $this->completeStoppedPlacement($lostNodeId, $record->agentType, $record->agentIndex, $record, $grace, $stop);
            return;
        }

        $selection = $this->placementSelection($agentId);
        $selection->failover = $grace;
        $replyFailure = null;
        if ($planned || $this->isRestartAssignment($record)) {
            // Capture the empty move slot before the operator's reply can open a different move.
            unset($this->restartsElsewhere[$agentId]);
            if ($stop?->order->planned) {
                // The stop belongs to the move: a host that comes back keeps the agent.
                $this->forgetPeerStop($agentId);
                $stop = null;
            }
            $this->trackPlacementContinuation($selection);
            try {
                $this->replyToInterruptedRestart(
                    $record->agentType, $record->agentIndex, "node {$lostNodeId} went silent during the restart", $move['intent'],
                );
            } catch (EventLoopPollException $raised) {
                throw $raised;
            } catch (Throwable $raised) {
                $replyFailure = $raised;
            }
        } else {
            $this->trackPlacementContinuation($selection);
        }
        try {
            if ($this->continuesPlacementSelection($selection)) {
                $this->replaceAfterFailover($record, $selection, $stop, $grace);
            }
        } catch (EventLoopPollException $raised) {
            throw $raised;
        } catch (Throwable $raised) {
            $replyFailure ??= $raised;
        }
        if ($replyFailure !== null) {
            throw $replyFailure;
        }
    }

    /**
     * @param PlacementRecord $record Exact isolated assignment
     * @param PlacementSelection $selection Continuation that may survive a period change
     * @param ?PlacementStop $stop Stop of the isolated assignment
     * @param PlacementFailover $grace Exact isolation duty this pass accepted
     * @throws EventLoopException When the replacement cannot arm a deadline
     */
    private function replaceAfterFailover(
        PlacementRecord $record, PlacementSelection $selection, ?PlacementStop $stop, PlacementFailover $grace,
    ): void {
        $agentId = $selection->agentId;
        if ($this->hostedPlacement !== null) {
            $selection->resumeHostedPlacement = fn () => $this->replaceAfterFailover($record, $selection, $stop, $grace);
            if ($this->hostedPlacementHolds($selection)) {
                return;
            }
        }
        try {
            $required = $this->executor->requiredCapabilities($record->agentType, $record->agentIndex);
            $cost = $this->placementCost($record->agentType, $record->agentIndex);
            $target = $this->pickBestNode($record->agentType, $record->agentIndex, $required, $cost, $record->nodeId);
            if (!$this->continuesPlacementSelection($selection) || $this->hostedPlacementHolds($selection)) {
                return;
            }
            if ($target !== null) {
                Logger::info("Failover: re-placing '{$agentId}' from lost node '{$record->nodeId}' onto '{$target}'");
                unset($this->restartsElsewhere[$agentId]);
                $this->forgetPeerStop($agentId);
                if ($record->placementId !== null) {
                    $this->continueDirectMove($record, $target, $this->forgetPlacementForContinuation($agentId, true, $grace, $stop));
                    return;
                }
                $this->trackPlacementContinuation($selection);
                $this->trackFailoverRelease($selection, $record, $stop);
                $this->placeOnNamedNode($record->agentType, $record->agentIndex, $target, null, null, selection: $selection);
                return;
            }
            $failure = $this->noFittingNode($record->agentType, $record->agentIndex, $required, $cost, $record->nodeId);
        } catch (PlacementRetryRegistrationException $failure) {
            $this->answerRetryRegistrationFailure($agentId, $failure);
            return;
        } catch (EventLoopException $e) {
            throw $e;
        } catch (Throwable $e) {
            Logger::warning("Failover of '{$agentId}' could not re-place: {$e->getMessage()}");
            $failure = $this->failedAttempt($record->agentType, $record->agentIndex, $e);
        }

        if ($this->continuesPlacementSelection($selection) && !$this->hostedPlacementHolds($selection)) {
            $this->trackFailoverRelease($selection, $record, $stop);
            $this->degrade($record, $failure, $selection);
        }
    }

    /**
     * @param string $agentId Address being released
     * @param bool $completedStop Whether a settled Stop already committed to releasing this address
     * @param ?PlacementFailover $grace Accepted isolation duty when release follows grace
     * @param ?PlacementStop $stop Exact Stop retired by accepting that grace
     * @param ?Closure(): void $restoreDemand Restores the target or move belonging to that release
     * @return PlacementSelection Basis expecting the empty address after the synchronous notification
     */
    private function forgetPlacementForContinuation(
        string $agentId, bool $completedStop = false, ?PlacementFailover $grace = null, ?PlacementStop $stop = null,
        ?Closure $restoreDemand = null,
    ): PlacementSelection {
        $selection = $this->placementSelection($agentId);
        if ($completedStop) {
            $selection->failover = $grace;
            $this->trackPlacementContinuation($selection);
            if ($grace !== null && $selection->record !== null) {
                $this->trackFailoverRelease($selection, $selection->record, $stop, $restoreDemand);
            }
        }
        $selection->record = null;
        $this->registry->forget($agentId);
        return $selection;
    }

    /**
     * @param PlacementSelection $selection Continuation releasing an isolated host's address
     * @param PlacementRecord $source Exact reservation or tombstone being released
     * @param ?PlacementStop $stop Stop that still belongs to the source if its grace has to be renewed
     * @param ?Closure(): void $restoreDemand Original continuation of this stop or release
     */
    private function trackFailoverRelease(
        PlacementSelection $selection, PlacementRecord $source, ?PlacementStop $stop, ?Closure $restoreDemand = null,
    ): void {
        $agentId = $selection->agentId;
        $stop = $stop?->matches($source) ? $stop : null;
        $retry = $this->timers[PlacementDuty::Retry->value][$agentId] ?? null;
        $selection->restoreFailover = function (PlacementSelection $selection, PlacementDeparture $departure) use (
            $agentId, $source, $stop, $restoreDemand, $retry,
        ): void {
            if (($this->timers[PlacementDuty::Retry->value][$agentId] ?? null) !== $retry) {
                return;
            }
            $provisional = $selection->record === $selection->issued ? $selection->issued : null;
            if ($provisional?->nodeId === $this->selfNodeId) {
                if (!$this->ownsLocalOrder($provisional, $selection)) {
                    return;
                }
                $this->forgetHosted($agentId);
            }
            $selection->transferredFailover = true;
            $deadline = $departure->since + $this->failoverGraceSec;
            $cancellation = $source->state === PlacementState::Stopped ? $source : null;
            $renewed = new PlacementFailover($source->nodeId, $departure, $deadline, $cancellation, $stop, $selection->restartFallback);
            $this->failoverDeadlines[$agentId] = $renewed;
            if ($stop !== null) {
                $this->peerStops[$agentId] = $stop;
            }
            $restoreDemand?->__invoke();
            // Publishing Unplaced retired the old admission. The renewed grace judges the order without that proof.
            $awaitsReport = $selection->record?->state === PlacementState::Unplaced && $source->state->hostsAgent();
            $restored = $awaitsReport && $source->state === PlacementState::Started ? $source->withState(PlacementState::Placing) : $source;
            if ($awaitsReport && $restored->placementId !== null) {
                $this->restoredPeerPlacements[$agentId] = [$restored, null, self::ROLLBACK_AWAITS_REPORT => true];
            }
            $failure = null;
            try {
                if ($provisional === null) {
                    $this->registry->put($restored);
                } else {
                    $this->registry->restoreUnadmittedOrder($provisional, $restored);
                }
            } catch (Throwable $raised) {
                $failure = $raised;
            }
            try {
                if ($this->authorityGeneration === $selection->authority && $this->registry->get($agentId) === $restored
                    && ($this->failoverDeadlines[$agentId] ?? null) === $renewed && $this->matchesFailover($agentId, $renewed, $restored)) {
                    $this->armTimer(PlacementDuty::Failover, $agentId, $deadline);
                }
            } catch (Throwable $raised) {
                $failure ??= $raised;
            }
            if ($failure !== null) {
                throw $failure;
            }
        };
    }

    /**
     * @param float $now Supplied guarded time; at most one actual attempt is made
     * @param bool $native Whether only addressed due work may advance
     */
    private function retryWaiting(float $now, bool $native = false): void
    {
        if (!$this->isLeader) {
            return;
        }

        $generation = $this->authorityGeneration;
        $binding = $this->bindingGeneration;
        if (!$native) {
            foreach ($this->registry->all() as $record) {
                if (!$this->isCurrentPass($generation, $binding)) {
                    return;
                }
                if ($this->isWaiting($record) && !$this->isPublishingFailoverRefusal($record)) {
                    $this->reconcileWaitingRetry($record, $now);
                }
            }
            $released = $this->registry->capacityReleaseRevision();
            if ($released !== $this->capacityReleaseRevision) {
                $this->capacityReleaseRevision = $released;
                $this->wakeUnplaced($now, self::RETRY_CAPACITY_RELEASED);
            }
        }

        $remaining = $native ? self::SCHEDULING_PORTION_SIZE : count($this->retryAt);
        $keys = $native ? [] : array_keys($this->retryAt);
        while ($remaining-- > 0 && $this->isCurrentPass($generation, $binding)) {
            $key = $native ? ($this->consumeReadyTimers(PlacementDuty::Retry, 1)[0] ?? null) : array_shift($keys);
            if ($key === null) {
                return;
            }
            $agentId = (string)$key;
            $deadline = $this->retryAt[$agentId] ?? null;
            $record = $this->registry->get($agentId);
            if ($this->isPublishingFailoverRefusal($record)) {
                continue;
            }
            if ($record === null || $record->state === PlacementState::Refused || $record->state === PlacementState::Stopped) {
                unset($this->retryAt[$agentId], $this->retryTriggers[$agentId]);
                $this->cancelTimer(PlacementDuty::Retry, $agentId);
                continue;
            }
            if ($record->state === PlacementState::Started && $record->nodeId !== null) {
                $this->placementStarted($agentId, $record->nodeId);
                continue;
            }
            if (!$this->isWaiting($record)) {
                $this->cancelTimer(PlacementDuty::Retry, $agentId);
                continue;
            }
            if ($this->returnsPlannedMove($agentId) || isset($this->drainRestartSearches[$agentId])) {
                // The accepted move owns the next order and renews ordinary retry if it cannot place.
                continue;
            }
            if ($deadline === null || $now < $deadline) {
                continue;
            }

            $selection = $this->placementSelection($agentId);
            if ($this->hostedPlacement !== null) {
                if ($this->hostedPlacement->isWaiting($agentId)) {
                    continue;
                }
                $selection->resumeHostedPlacement = function () use ($agentId, $record): void {
                    if ($this->registry->get($agentId) === $record && isset($this->retryAt[$agentId])) {
                        $this->armTimer(PlacementDuty::Retry, $agentId, $this->retryAt[$agentId]);
                    }
                };
                if ($this->hostedPlacementHolds($selection)) {
                    $this->cancelTimer(PlacementDuty::Retry, $agentId);
                    continue;
                }
            }
            try {
                $timer = $this->beginRetry($record, $now, $this->retryTriggers[$agentId] ?? self::RETRY_PERIODIC);
            } catch (PlacementRetryRegistrationException $failure) {
                if ($failure->selection->agentId !== $agentId || $this->ownsPlacementSelection($selection)) {
                    $this->answerRetryRegistrationFailure($agentId, $failure);
                }
                return;
            }
            if (!$this->ownsRetryRegistration($selection, $timer)) {
                return;
            }
            try {
                try {
                    $this->placeOnBestFitNode($record->agentType, $record->agentIndex,
                        onAttemptFailure: static fn (Throwable $e) => Logger::warning("Placement retry for {$agentId} failed: {$e->getMessage()}"),
                        selection: $selection);
                } catch (NoSuitableWorkerException | AgentNotLinkedToWorkerException $e) {
                    Logger::warning("Placement retry of '{$agentId}' failed: {$e->getMessage()}");
                }
                $this->answerSelectionDiagnosis($selection);
            } catch (PlacementRetryRegistrationException $failure) {
                if ($failure->selection->agentId !== $agentId || $this->ownsPlacementSelection($selection)) {
                    $this->answerRetryRegistrationFailure($agentId, $failure);
                }
            } catch (EventLoopException $e) {
                throw $e;
            } catch (Throwable $e) {
                Logger::warning("Placement retry of '{$agentId}' failed: {$e->getMessage()}");
            }
            return;
        }
    }

    /**
     * Events advance only Unplaced records; Failed always keeps its full retry interval.
     *
     * @param float $now Time of the event
     * @param string $trigger Event that freed a possible host
     */
    private function wakeUnplaced(float $now, string $trigger): void
    {
        if ($this->eventLoop !== null) {
            $this->queueCapacityWake($now, $trigger);
            return;
        }
        foreach ($this->registry->all() as $record) {
            if ($record->state !== PlacementState::Unplaced || $this->isPublishingFailoverRefusal($record)
                || $this->isRejoinReleaseAlreadyUsed($record, $trigger)) {
                continue;
            }
            $agentId = $record->agentId();
            if (!$this->hostedPlacement?->isWaiting($agentId)) {
                $this->scheduleWaiting($record, $now);
            }
            $this->retryAt[$agentId] = min($this->retryAt[$agentId] ?? $now, $now);
            $this->retryTriggers[$agentId] = $trigger;
            if (!$this->hostedPlacement?->isWaiting($agentId)) {
                $this->armTimer(PlacementDuty::Retry, $agentId, $this->retryAt[$agentId]);
            }
        }
    }

    /**
     * @param PlacementRecord $record Waiting record offered a capacity retry
     * @param string $trigger Reason this capacity walk is running
     * @param ?int $through Registry wake boundary captured before a native capacity walk
     * @return bool Whether this retry would merely repeat reconciliation of the record's former host
     */
    private function isRejoinReleaseAlreadyUsed(PlacementRecord $record, string $trigger, ?int $through = null): bool
    {
        $used = $this->rejoinReleaseRevisions[$record] ?? null;
        return $used !== null && ($trigger === self::RETRY_CAPACITY_RELEASED
            ? $used[0] === $this->registry->capacityReleaseRevision()
            : $trigger === self::RETRY_NODE_ONLINE && $through !== null && $through <= $used[1]);
    }

    /**
     * @param ?PlacementRecord $record Registry entry observed by a placement consumer
     * @return bool Whether failover still has to decide who owns this waiting entry
     */
    private function isPublishingFailoverRefusal(?PlacementRecord $record): bool
    {
        return $record !== null && isset($this->publishingFailoverRefusals[spl_object_id($record)]);
    }

    /**
     * @param PlacementRecord $record Tracked record
     * @return bool Whether the record belongs to the retry queue
     */
    private function isWaiting(PlacementRecord $record): bool
    {
        return $record->state === PlacementState::Failed || $record->state === PlacementState::Unplaced;
    }

    /**
     * @param PlacementRecord $record Waiting record; an existing deadline is preserved
     * @param float $now Time of this observation or failed attempt
     * @param bool $renew Whether a completed attempt is owed its full periodic interval
     * @param bool $reportRetryFailure Whether the caller handles the original registration error
     * @return ?PlacementTimer The logical Retry requested for this waiting record
     */
    private function scheduleWaiting(
        PlacementRecord $record, float $now, bool $renew = false, bool $reportRetryFailure = true,
    ): ?PlacementTimer
    {
        $agentId = $record->agentId();
        if (!isset($this->retryAt[$agentId])) {
            Logger::info("Placement waiting: '{$agentId}' state={$record->state->value}: {$record->reason}");
            $renew = true;
        }
        if ($renew) {
            $this->retryAt[$agentId] = $now + self::PLACEMENT_RETRY_INTERVAL_SEC;
            $this->retryTriggers[$agentId] = self::RETRY_PERIODIC;
        }
        return $this->armTimer(PlacementDuty::Retry, $agentId, $this->retryAt[$agentId], $reportRetryFailure);
    }

    /**
     * @param PlacementRecord $record Waiting record discovered by the leader's registry or retry pass
     * @param float $now Time of this discovery
     */
    private function reconcileWaitingRetry(PlacementRecord $record, float $now): void
    {
        if ($this->hostedPlacement?->isWaiting($record->agentId())) {
            return;
        }
        try {
            $this->scheduleWaiting($record, $now);
        } catch (PlacementRetryRegistrationException $failure) {
            $this->answerRetryRegistrationFailure($record->agentId(), $failure);
        }
    }

    /**
     * Moves the attempted record behind all its peers, including when this attempt throws.
     *
     * @param PlacementRecord $record Waiting agent being attempted
     * @param float $now Actual attempt time
     * @param string $trigger Reason the attempt became eligible
     * @return ?PlacementTimer The registration requested before reentering the loop port
     */
    private function beginRetry(PlacementRecord $record, float $now, string $trigger): ?PlacementTimer
    {
        $agentId = $record->agentId();
        unset($this->retryAt[$agentId]);
        $this->cancelTimer(PlacementDuty::Retry, $agentId);
        $this->retryAt[$agentId] = $now + self::PLACEMENT_RETRY_INTERVAL_SEC;
        $this->retryTriggers[$agentId] = self::RETRY_PERIODIC;
        $timer = $this->armTimer(PlacementDuty::Retry, $agentId, $this->retryAt[$agentId], reportRetryFailure: true);
        Logger::info("Placement retry: '{$agentId}' trigger={$trigger}");
        return $timer;
    }

    /**
     * @param string $agentId Agent now running
     * @param string $nodeId Confirmed host
     */
    private function placementStarted(string $agentId, string $nodeId): void
    {
        if (isset($this->retryAt[$agentId])) {
            Logger::info("Placement resumed: '{$agentId}' on '{$nodeId}'");
        }
        unset($this->retryAt[$agentId], $this->retryTriggers[$agentId]);
        $this->cancelTimer(PlacementDuty::Retry, $agentId);
    }

    /** @return float Tick's supplied time, or the time of an external placement event */
    private function placementTime(): float
    {
        return $this->tickNow ?? hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
    }

    /**
     * Marks an agent degraded, with why it could not be placed, and notifies the observer.
     *
     * The record names the node it was lost from, as before, and carries the failed attempt's
     * reason and refusals, which are also kept as the agent's last refusal (HIL-447).
     *
     * @param PlacementRecord $record Record of the agent that could not be placed
     * @param PlacementRefusalSnapshot $failure Why the attempt to place it again failed
     * @param PlacementSelection $selection Exact grace and current binding that accepted the failure
     */
    private function degrade(PlacementRecord $record, PlacementRefusalSnapshot $failure, PlacementSelection $selection): void
    {
        $this->writeWaiting(
            $record->nodeId, PlacementState::Unplaced, $failure, $record->placementId, reportRetryFailure: false,
            selection: $selection, onAccepted: fn (PlacementRecord $unplaced) => $this->publishDegradation($unplaced, $selection),
        );
    }

    /**
     * @param PlacementRecord $unplaced Final waiting entry accepted by the registry
     * @param PlacementSelection $selection Owner of the refusal and the Retry
     * @throws Throwable The first error raised by the exact degradation's ports
     */
    private function publishDegradation(PlacementRecord $unplaced, PlacementSelection $selection): void
    {
        if (!$this->continuesPlacementSelection($selection) || !$this->ownsPlacementDiagnosis($selection)) {
            return;
        }
        $selection->restoreFailover = null;
        Logger::warning("Failover: no capable+online node for '{$unplaced->agentId()}'; marked unplaced: {$unplaced->reason}");
        $failure = null;
        try {
            $this->observer->onPlacementDegraded($unplaced->agentType, $unplaced->agentIndex);
        } catch (EventLoopPollException $raised) {
            throw $raised;
        } catch (Throwable $raised) {
            $failure = $raised;
        }
        try {
            if ($this->continuesPlacementSelection($selection) && $this->ownsPlacementDiagnosis($selection)) {
                $this->answerPlacementDiagnosis($unplaced, selection: $selection);
            }
        } catch (EventLoopPollException $raised) {
            throw $raised;
        } catch (Throwable $raised) {
            $failure ??= $raised;
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Picks the best-fit online node other than the excluded one, or null when none is a fit.
     *
     * Builds a candidate per online node — what it declares, what its live placements hold, how
     * many they are — and hands the gate and the ranking to the {@see PlacementPolicy}, so
     * failover and the automatic entry choose identically. Occupancy comes from this leader's own
     * placement view, which is the only cluster-wide record of who runs what.
     *
     * A question, not an attempt: a null answer writes nothing (HIL-447). The caller that acts on
     * it asks {@see noFittingNode()} why, on the same nodes.
     *
     * @param string $agentType Agent type being placed, whose own record holds nothing against it
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param list<string> $required Capability tags the agent needs
     * @param ResourceProfile $cost Resource cost of the agent
     * @param string $excludeNodeId Node id to skip: the lost host or the source of a planned move, or '' to exclude none
     * @param array<string, true> $excluded Nodes tried before a drain retry
     * @return ?string Chosen node id, or null when no online node is a fit
     * @throws AgentDaemonCreationFailedException When a live placement's daemon cannot be built to read its cost
     * @throws HilosException Whatever the project's agent-daemon factory raises
     * @throws LogicException When the agent, or one already placed, declares a negative cost or the reserved slot
     */
    private function pickBestNode(
        string $agentType,
        ?string $agentIndex,
        array $required,
        ResourceProfile $cost,
        string $excludeNodeId,
        array $excluded = [],
    ): ?string {
        return $this->policy->selectNode(
            $required,
            $cost,
            $this->placementCandidates($this->agentId($agentType, $agentIndex), $this->onlineNodeIdsExcept($excludeNodeId, $excluded)),
        );
    }

    /**
     * Returns the online nodes a placement may choose from: every one but the excluded node.
     *
     * @param string $excludeNodeId Node id to skip: the lost host or the source of a planned move, or '' to exclude none
     * @param array<string, true> $excluded Nodes tried before a drain retry
     * @return list<string> Online node ids
     */
    private function onlineNodeIdsExcept(string $excludeNodeId, array $excluded = []): array
    {
        return array_values(array_filter(
            $this->mesh->onlineNodeIds(),
            static fn(string $nodeId): bool => $nodeId !== $excludeNodeId && !isset($excluded[$nodeId]),
        ));
    }

    /**
     * Reads the current placement checks for online candidates after the caller's exclusions (HIL-447).
     * If every remaining candidate fails, collects the first failed check for each candidate.
     *
     * @param string $agentType Agent type being placed
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param list<string> $required Capability tags the agent needs
     * @param ResourceProfile $cost Resource cost of the agent
     * @param string $excludeNodeId Node id to skip: the lost host or the source of a planned move, or '' to exclude none
     * @param array<string, true> $excluded Nodes tried before a drain retry
     * @return list<PlacementRefusal> Refusals by node id, one `no_online_nodes` refusal when no candidate remains,
     *     or an empty list when at least one remaining candidate passes the checks
     * @throws AgentDaemonCreationFailedException When a live placement's daemon cannot be built to read its cost
     * @throws HilosException Whatever the project's agent-daemon factory raises
     * @throws LogicException When an agent already placed declares a negative cost or the reserved slot
     */
    private function collectPlacementRefusals(
        string $agentType,
        ?string $agentIndex,
        array $required,
        ResourceProfile $cost,
        string $excludeNodeId,
        array $excluded = [],
    ): array {
        $online = $this->onlineNodeIdsExcept($excludeNodeId, $excluded);
        if ($online === []) {
            return [PlacementRefusal::noOnlineNodes()];
        }

        $refusals = [];
        foreach ($this->placementCandidates($this->agentId($agentType, $agentIndex), $online) as $nodeId => $candidate) {
            $refusal = $candidate->refusal($required, $cost);
            if ($refusal === null) {
                return [];
            }

            $refusals[(string)$nodeId] = $refusal;
        }
        ksort($refusals, SORT_STRING);

        return array_values($refusals);
    }

    /**
     * Says why an attempt found no node for an agent: the refusals of every online node, and the
     * text a person reads beside them (HIL-447).
     *
     * The text names which of the three it was — nothing online, no node that fits, or a policy
     * that declined the nodes that do — so the three are not mistaken for one another.
     *
     * @param string $agentType Agent type being placed
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param list<string> $required Capability tags the agent needs
     * @param ResourceProfile $cost Resource cost of the agent
     * @param string $excludeNodeId Node id to skip: the lost host or the source of a planned move, or '' to exclude none
     * @param array<string, true> $excluded Nodes tried before a drain retry
     * @return PlacementRefusalSnapshot Why no node took the agent
     * @throws AgentDaemonCreationFailedException When a live placement's daemon cannot be built to read its cost
     * @throws HilosException Whatever the project's agent-daemon factory raises
     * @throws LogicException When an agent already placed declares a negative cost or the reserved slot
     */
    private function noFittingNode(
        string $agentType,
        ?string $agentIndex,
        array $required,
        ResourceProfile $cost,
        string $excludeNodeId,
        array $excluded = [],
    ): PlacementRefusalSnapshot {
        return $this->placementFitRefusal($agentType, $agentIndex,
            $this->collectPlacementRefusals($agentType, $agentIndex, $required, $cost, $excludeNodeId, $excluded));
    }

    /**
     * @param string $agentType Address being placed
     * @param ?string $agentIndex Indexed instance, if any
     * @param list<PlacementRefusal> $refusals Already ordered reasons each candidate was ineligible
     * @return PlacementRefusalSnapshot Ordinary diagnosis from either selection path
     */
    private function placementFitRefusal(string $agentType, ?string $agentIndex, array $refusals): PlacementRefusalSnapshot
    {
        if ($refusals === []) {
            $reason = 'the placement policy declined every node that fits the agent';
        } elseif ($refusals[0]->reasonCode === PlacementRefusalCode::NoOnlineNodes) {
            $reason = 'no online node to place the agent on';
        } else {
            $reason = 'no capable and online node fits the agent';
        }

        return new PlacementRefusalSnapshot($agentType, $agentIndex, $reason, $refusals);
    }

    /**
     * Says why one placement attempt failed with an exception: its text, and the gate's refusal
     * when the gate raised it — never a code read out of the text (HIL-447).
     *
     * @param string $agentType Agent type being placed
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param Throwable $failure What the attempt failed with
     * @return PlacementRefusalSnapshot Why the attempt failed
     */
    private function failedAttempt(string $agentType, ?string $agentIndex, Throwable $failure): PlacementRefusalSnapshot
    {
        return new PlacementRefusalSnapshot(
            $agentType,
            $agentIndex,
            $failure->getMessage(),
            $failure instanceof PlacementCapabilityException ? [$failure->refusal] : [],
        );
    }

    /**
     * Keeps a failed attempt as its agent's last refusal, replacing the one before (HIL-447).
     *
     * @param PlacementRefusalSnapshot $failure Why the attempt failed
     */
    private function rememberRefusal(PlacementRefusalSnapshot $failure): void
    {
        $this->lastPlacementRefusals[$failure->agentId()] = $failure;
    }

    /**
     * Records a placement that failed on a node: a {@see PlacementState::Failed} record that says
     * why, kept as the agent's last refusal too (HIL-447).
     *
     * @param ?string $nodeId Node the placement failed on, or null before a target was chosen
     * @param PlacementRefusalSnapshot $failure Why it failed
     * @param ?PlacementId $placementId Managed order whose failure was consumed
     * @param bool $reportRetryFailure Whether a synchronous placement port must receive the registration error
     * @param ?Throwable $attemptFailure Synchronous failure that produced this diagnosis
     * @param ?PlacementSelection $selection Call recording its own diagnostic result
     * @return PlacementRecord Failed record for the owner of the placement decision
     * @throws PlacementRetryRegistrationException When the retry cannot be armed and the caller requested its registration error
     * @throws EventLoopPollException When the native poll fails during retry registration
     */
    private function recordFailure(
        ?string $nodeId,
        PlacementRefusalSnapshot $failure,
        ?PlacementId $placementId = null,
        bool $reportRetryFailure = false,
        ?Throwable $attemptFailure = null,
        ?PlacementSelection $selection = null,
    ): PlacementRecord {
        try {
            return $this->writeWaiting($nodeId, PlacementState::Failed, $failure, $placementId, $reportRetryFailure, $selection);
        } catch (PlacementRetryRegistrationException $registration) {
            if ($attemptFailure !== null && $registration->selection->refusal === $failure) {
                $registration->attemptFailure = $attemptFailure;
            }
            throw $registration;
        }
    }

    /**
     * Upserts the one waiting record and renews its diagnosis and deadline after an attempt.
     *
     * @param ?string $nodeId Last attempted host, or null when none was chosen
     * @param PlacementState $state Failed or Unplaced outcome
     * @param PlacementRefusalSnapshot $failure Actual attempt's diagnosis
     * @param ?PlacementId $placementId Last managed order, when it is no longer in the registry
     * @param bool $reportRetryFailure Whether the calling placement port handles registration errors
     * @param ?PlacementSelection $selection Call recording its own diagnostic result
     * @param ?Closure(PlacementRecord): void $onAccepted Ports owed to a final degradation after its record takes effect
     * @return PlacementRecord Exact waiting record offered to the registry
     */
    private function writeWaiting(
        ?string $nodeId,
        PlacementState $state,
        PlacementRefusalSnapshot $failure,
        ?PlacementId $placementId = null,
        bool $reportRetryFailure = true,
        ?PlacementSelection $selection = null,
        ?Closure $onAccepted = null,
    ): PlacementRecord {
        $selection ??= $this->placementSelection($failure->agentId());
        // A source hold may still know this order even when no node fits the retry.
        $previous = $selection->record;
        $placementId ??= $previous?->placementId;
        $record = new PlacementRecord(
            $failure->agentType,
            $failure->agentIndex,
            $nodeId,
            $state,
            $failure->reason,
            $failure->refusals,
            $placementId,
        );
        if (!$this->continuesPlacementSelection($selection)) {
            return $record;
        }
        if ($previous?->sameAs($record)) {
            $record = $previous;
        }
        if ($onAccepted !== null) {
            $selection->checksRetry = true;
            $selection->retry = $this->timers[PlacementDuty::Retry->value][$selection->agentId] ?? null;
            $selection->retiredRetry = $this->retiredRetries[$record] ?? null;
        }
        $key = $record !== $previous && $onAccepted !== null ? spl_object_id($record) : null;
        if ($key !== null) {
            $this->publishingFailoverRefusals[$key] = true;
        }
        $failureDuringPublication = null;
        $continues = false;
        try {
            if ($record !== $previous) {
                $selection->record = $record;
                try {
                    $this->registry->put($record);
                } catch (EventLoopPollException $raised) {
                    throw $raised;
                } catch (Throwable $raised) {
                    if ($key === null) {
                        throw $raised;
                    }
                    $failureDuringPublication = $raised;
                }
            }
            $continues = $this->continuesPlacementSelection($selection)
                && ($onAccepted === null || $this->ownsDiagnosisRetry($selection));
        } catch (EventLoopPollException $raised) {
            throw $raised;
        } catch (Throwable $raised) {
            $failureDuringPublication ??= $raised;
        } finally {
            if ($key !== null) {
                unset($this->publishingFailoverRefusals[$key]);
                // A nested reconcile may have passed this address while its record was provisional.
                if ($this->ownsSelectionFacts($selection)) {
                    $this->dirtyAgents[$selection->agentId] ??= ++$this->dirtySequence;
                    $this->markPlacementReady();
                }
            }
        }
        try {
            if ($continues) {
                $this->rememberRefusal($failure);
                $selection->noteRefusal($failure);
                $selection->checksRetry = true;
                $selection->retry = $this->scheduleWaiting(
                    $record, $this->placementTime(), renew: true, reportRetryFailure: $reportRetryFailure,
                );
                $onAccepted?->__invoke($record);
            } elseif (($failureDuringPublication === null || $key !== null) && $this->ownsSelectionFacts($selection)
                && $this->ownsLocalPlacementAuthority()) {
                $this->queuePlacementDiagnosis($selection->agentId);
            }
        } catch (EventLoopPollException $raised) {
            throw $raised;
        } catch (Throwable $raised) {
            $failureDuringPublication ??= $raised;
        }
        if ($failureDuringPublication !== null) {
            throw $failureDuringPublication;
        }
        return $record;
    }

    /**
     * Builds the placement candidate of each named node from this leader's registry.
     *
     * Only a live placement holds capacity: a Placing or Started record counts its cost, slot
     * included, and one head against its node, while an unplaced agent runs nowhere and a stopped
     * or failed one has already released whatever it held. The record of the agent being placed
     * is left out, so its old reservation never stands in the way of its own re-placement.
     *
     * @param string $placedAgentId Id of the agent being placed
     * @param list<string> $nodeIds Node ids to build candidates for
     * @param bool $returns Whether the agent goes back to its source, so the nodes count as open whatever their mode
     * @return array<string, PlacementCandidate> Candidates keyed by node id
     * @throws AgentDaemonCreationFailedException When a live placement's daemon cannot be built to read its cost
     * @throws HilosException Whatever the project's agent-daemon factory raises
     * @throws LogicException When the agent, or one already placed, declares a negative cost or the reserved slot
     */
    private function placementCandidates(string $placedAgentId, array $nodeIds, bool $returns = false): array
    {
        $walk = $this->walkPlacementCandidates($placedAgentId, $nodeIds, $returns);
        foreach ($walk as $step) {
            // Ordinary placement consumes the same calculation in one call.
        }
        return $walk->getReturn();
    }

    /**
     * Yield before each registry visit, including entries without a reservation on these nodes.
     * The next steps build each candidate in caller order, charging each held cost once.
     *
     * @param ?string $placedAgentId Address whose own reservation is excluded, if any
     * @param list<string> $nodeIds Nodes being considered, in ordinary placement order
     * @param bool $returns Whether the exact source may receive its returning work despite the block
     * @return Generator<int, null, void, array<string, PlacementCandidate>> Candidates keyed by node id
     * @throws HilosException When a held agent's placement profile cannot be built
     * @throws LogicException When a declared cost is invalid
     */
    private function walkPlacementCandidates(?string $placedAgentId, array $nodeIds, bool $returns = false): Generator
    {
        if ($nodeIds === []) {
            return [];
        }
        $live = yield from $this->walkPlacementReservations($placedAgentId, array_fill_keys($nodeIds, true));
        $candidates = [];
        foreach ($nodeIds as $nodeId) {
            yield;
            $candidates[$nodeId] = yield from $this->walkPlacementCandidate(
                $nodeId, $this->mesh->nodeCapabilities($nodeId) ?? [], $live[$nodeId] ?? [], $returns,
            );
        }

        return $candidates;
    }

    /**
     * Groups live reservations by host, allocating a bucket only when a record belongs there.
     *
     * @param ?string $placedAgentId Address whose own reservation is excluded, if any
     * @param ?array<string, true> $nodes Host restriction, or null to group every live reservation
     * @param bool $drain Whether a suspended drain owns the temporary buckets
     * @return Generator<int, null, void, array<string, list<PlacementRecord>>> Reservations keyed by host
     */
    private function walkPlacementReservations(?string $placedAgentId, ?array $nodes = null, bool $drain = false): Generator
    {
        $live = [];
        try {
            yield;
            foreach ($this->registry->walk() as $record) {
                $nodeId = $record?->nodeId;
                if ($nodeId !== null && ($nodes === null || isset($nodes[$nodeId]))
                    && $record->state->hostsAgent() && $record->agentId() !== $placedAgentId) {
                    $live[$nodeId][] = $record;
                }
                yield;
            }
            $result = $live;
            $live = [];
            return $result;
        } finally {
            if ($drain) {
                $this->retireDrainReservations($live);
            }
        }
    }

    /** @param array<string, list<PlacementRecord>> $buckets Unused reservations of a completed or abandoned drain walk */
    private function retireDrainReservations(array &$buckets): void
    {
        if ($buckets === []) {
            return;
        }
        $retired = $buckets;
        $buckets = [];
        $this->peerCleanup->discard(static function () use (&$retired): bool {
            $nodeId = array_key_last($retired);
            array_pop($retired[$nodeId]);
            if ($retired[$nodeId] === []) {
                unset($retired[$nodeId]);
            }
            return $retired !== [];
        });
    }

    /**
     * @param string $nodeId Candidate host
     * @param list<string> $tags Current advertised tags and capacities
     * @param list<PlacementRecord> $live Live reservations on that host
     * @param bool $returns Whether the exact source may receive its returning work despite the block
     * @return Generator<int, null, void, PlacementCandidate> Candidate after charging each held profile
     * @throws HilosException When a held agent's placement profile cannot be built
     * @throws LogicException When a declared cost is invalid
     */
    private function walkPlacementCandidate(string $nodeId, array $tags, array $live, bool $returns = false): Generator
    {
        $capacities = NodeCapacities::fromTags($tags);
        $held = [];
        foreach ($live as $record) {
            yield;
            $this->addPlacementCost($held, $record);
        }
        return new PlacementCandidate(
            $nodeId, $capacities, $held, count($live), $this->isLeader && $nodeId === $this->selfNodeId,
            $returns ? NodePlacementReading::Open : $this->mesh->nodePlacementReading($nodeId),
        );
    }

    /**
     * Builds this node's own placement candidate from what it runs itself: the gate a place frame
     * passes on the node before anything starts (HIL-447).
     *
     * A node that does not lead has no picture of the cluster — its registry holds what a leader
     * once published to it, not a complete account — so it is not read. What the node holds is
     * what it hosts plus the starts it accepted while they wait for a worker, each agent once;
     * a waiting start holds its cost until it is seated or let go, exactly as a Placing record does
     * on the leader. The agent being placed is left out, as the leader leaves out its record. Its
     * tags are the ones this node advertises now, and its placement mode the one it is in now.
     *
     * @param string $placedAgentId Id of the agent being placed
     * @param bool $returns Whether the agent goes back to this node, so it counts as open whatever its mode
     * @return PlacementCandidate This node as a candidate for the agent
     * @throws AgentDaemonCreationFailedException When a held agent's daemon cannot be built to read its cost
     * @throws HilosException Whatever the project's agent-daemon factory raises
     * @throws LogicException When an agent this node holds declares a negative cost or the reserved slot
     */
    private function localCandidate(string $placedAgentId, bool $returns): PlacementCandidate
    {
        $held = $this->hosted;
        unset($held[$placedAgentId]);

        return new PlacementCandidate(
            $this->selfNodeId,
            NodeCapacities::fromTags($this->mesh->nodeCapabilities($this->selfNodeId) ?? []),
            $this->heldBy(array_values($held)),
            count($held),
            $this->isLeader,
            $returns ? NodePlacementReading::Open : $this->mesh->nodePlacementReading($this->selfNodeId),
        );
    }

    /**
     * Sums what a node's live placements hold of each resource, each at the cost placement
     * charges it.
     *
     * @param list<PlacementRecord> $records Live placements on one node
     * @return array<string, float> Held capacity keyed by resource name
     * @throws AgentDaemonCreationFailedException When a live placement's daemon cannot be built to read its cost
     * @throws HilosException Whatever the project's agent-daemon factory raises
     * @throws LogicException When an agent declares a negative cost or the reserved slot
     */
    private function heldBy(array $records): array
    {
        $held = [];
        foreach ($records as $record) {
            $this->addPlacementCost($held, $record);
        }

        return $held;
    }

    /**
     * @param array<string, float> $held Used capacity by resource on one node
     * @param PlacementRecord $record One live reservation
     * @throws HilosException When the agent's placement profile cannot be built
     * @throws LogicException When a declared cost is invalid
     */
    private function addPlacementCost(array &$held, PlacementRecord $record): void
    {
        foreach ($this->placementCost($record->agentType, $record->agentIndex)->costs as $key => $amount) {
            $held[$key] = ($held[$key] ?? 0.0) + $amount;
        }
    }

    /**
     * Returns an agent's cost as placement charges it: what the agent declares plus its one
     * mandatory slot ({@see ResourceProfile::forPlacement()}, HIL-447). Every read of a cost in
     * this coordinator goes through here, so no path can place, rank or count an agent at its
     * bare project cost.
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @return ResourceProfile Effective placement cost
     * @throws AgentDaemonCreationFailedException When the agent daemon cannot be built to read its cost
     * @throws HilosException Whatever the project's agent-daemon factory raises
     * @throws LogicException When the agent declares a negative cost or the reserved slot
     */
    private function placementCost(string $agentType, ?string $agentIndex): ResourceProfile
    {
        return $this->executor->placementProfile($agentType, $agentIndex)->forPlacement();
    }

    /**
     * Node side: stops every agent this node hosts when isolated from the leader it answers to,
     * left without a quorum, or told by the leader it answers to that it leads no more (HIL-1287).
     *
     * Prevents a double-run: an isolated node stops its (possibly truth-source) agents before
     * the leader's failover could start copies elsewhere, and a node in a minority before the
     * majority's leader could (HIL-1217). Reconnect is left to the existing peer dial retry; on
     * rejoin the node re-adopts nothing on its own.
     *
     * Each revoked instance withdraws its hosted fact once its local writes settled and the peers
     * answered them. A full snapshot waits for the same.
     *
     * @param ?string $cause Consumed fence reason, independent of reentrant authority
     */
    private function selfFence(?string $cause): void
    {
        if (!$this->hostsPlacedWork()) {
            return;
        }

        Logger::warning("Self-fence: {$cause}, stopping {$this->placedCount()} placed agent(s)");
        $hosted = $this->hosted;
        $this->hosted = [];
        $this->localDrainWorking = new PlacementAddressIndex($this->peerCleanup);
        $this->isolatedHostedFacts = [];
        $this->placingLeaderId = null;
        ++$this->authorityGeneration;
        // Pre-register the whole cohort before any synchronous completion or callback.
        $stops = [];
        foreach (array_keys($hosted) as $agentId) {
            $stops[$agentId] = $this->trackLocalStop((string)$agentId);
        }

        $this->refuseLocalPlaceReplies();
        $this->retirePlacementProofs();
        foreach ($hosted as $agentId => $record) {
            try {
                if (isset($this->hosted[$agentId])) {
                    $stops[$agentId](false);
                } else {
                    // The executor owns completion even if a sink raises while issuing the stop.
                    $this->executor->revokePlacement($record->agentType, $record->agentIndex, $stops[$agentId]);
                }
            } catch (InvalidFormatException | EventLoopException $failure) {
                Logger::warning("Self-fence revoke for '{$agentId}' raised: {$failure->getMessage()}");
            }
        }
    }

    /**
     * @internal Initial immutable author picture for registration after placement has been created.
     * @return HostedAgentsPicture Local facts, including any worker still settling a stop
     */
    public function hostedAgentsPicture(): HostedAgentsPicture
    {
        return new HostedAgentsPicture(
            array_values(array_map(static fn (HostedAgentFact $fact): PeerPlacedAgentEntry => $fact->entry, $this->hostedFacts)),
            $this->capturedHostedRecovery,
            array_values($this->hostedFailures),
        );
    }

    /** @internal Freezes recovery in an addressless hosted change before a new snapshot or authority. */
    public function captureHostedRecovery(): void
    {
        $snapshot = $this->retainedSnapshot;
        if ($this->hostedAgentsTopic === null || $snapshot === null || !$this->snapshotAdvances($snapshot, $this->capturedHostedRecovery)) {
            return;
        }
        // The publisher reserves the picture and version before any recipient can reenter.
        $this->capturedHostedRecovery = $snapshot;
        try {
            $this->hostedAgentsTopic->publish(new HostedAgentsChange($snapshot));
        } catch (Throwable $failure) {
            Logger::error("Hosted recovery publication failed: {$failure->getMessage()}");
        }
    }

    /**
     * @internal
     * @param PeerPlacementTopic $topic Registered publisher seeded with the current author picture
     * @param Closure(): iterable<?PeerNodeSession> $sources Exact peer session roster
     * @param ?Closure(PeerNodeSession): ?Closure $refusalRoute Dependent Stop route after refusal publication
     * @param ?Closure(string, string): ?NodeIdentity $identity Live handshake identity for a host and address without contrary evidence
     * @param ?Closure(string): ?PeerNodeSession $pageMirrorSource Exact current topic source for a node
     */
    public function bindHostedAgentsTopic(
        PeerPlacementTopic $topic, Closure $sources, ?Closure $refusalRoute = null, ?Closure $identity = null,
        ?Closure $pageMirrorSource = null,
    ): void {
        $this->pageMirrorSource = $pageMirrorSource;
        $this->hostedAgentsTopic = $topic;
        $this->hostedPlacementSources = $sources;
        $this->hostedRefusalRoute = $refusalRoute;
        $this->hostedPlacementIdentity = $identity;
    }

    /**
     * @internal
     * @param string $nodeId Node whose live transport identity or eligibility as a picture source changed
     */
    public function noteHostedHolderChange(string $nodeId): void
    {
        $this->hostedPlacement?->noteHolderChange($nodeId);
    }

    /**
     * @param PeerNodeSession $held Exact source of the incoming hosted snapshot
     * @return bool Whether this authority has a removal that the snapshot must be able to contradict
     */
    public function needsHostedStopCover(PeerNodeSession $held): bool
    {
        return $this->hostedPlacement?->coveringStopRemovals($held)?->isEmpty() === false;
    }

    /**
     * @internal Peer transport calls after accepting a version under the exact sending session.
     * @param PeerNodeSession $held Current source, or the exact source whose picture was withdrawn
     * @param ?HostedAgentsPicture $picture Fresh copy, including an explicit empty list
     * @param ?HostedAgentsChange $change Accepted delta, absent for snapshots and withdrawals
     * @param ?HostedAgentsPicture $previous Continuous picture before an accepted delta
     * @param bool $restored Whether this exact session returned with an already accepted copy
     * @throws EnvException When the known term cannot be read to retain a donor
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws EventLoopException When a placement or restart deadline cannot be armed
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     * @throws RandomException When admitting a peer stop request or closing its writer encounters an entropy refusal
     */
    public function observeHostedAgents(
        PeerNodeSession $held, ?HostedAgentsPicture $picture, ?HostedAgentsChange $change, ?HostedAgentsPicture $previous = null,
        bool $restored = false,
    ): void {
        if ($this->pageMirrorWake !== null && $picture !== null && $this->currentPageMirrorPicture($held) === $picture) {
            $address = $change?->agentKey();
            if ($change === null || ($address !== null && ($change->value instanceof PeerPlacedAgentEntry
                || ($previous?->entriesByOrderKey()[$address] ?? null) !== ($picture->entriesByOrderKey()[$address] ?? null)))) {
                ($this->pageMirrorWake)($address, $held);
            }
        }
        $basis = $this->hostedPlacement;
        $value = $change?->value;
        $donor = $held->announcedLeave ? null : $picture?->recoverySnapshot;
        if ($donor !== null && ($change === null || $value instanceof PlacementSnapshot)) {
            $leadership = $this->isLeader ? null : Hilos::$cluster?->leadership();
            $term = $this->isLeader ? $this->leaderTerm : ($leadership instanceof LeadershipTerm ? $leadership->term() : null);
            $leader = $this->isLeader ? $this->selfNodeId : $leadership?->leaderId();
            if ($term !== null && ($donor->term < $term || ($donor->term === $term && $donor->leaderNodeId === $leader))) {
                $this->retainHostedDonor($donor);
                if ($basis !== null) {
                    $this->offerHostedRecovery($basis, $donor);
                }
            }
        }
        if ($basis === null) {
            return;
        }
        $topic = $held->placementTopic(PeerTopicName::HostedAgents);
        $seen = $basis->accepted($held);
        if ($picture === null) {
            // Closing a session unbinds its topic before reporting the withdrawal.
            $repairing = $topic !== null && !$held->announcedLeave && $held->session->endReason() === null
                && !isset($this->offlineDepartures[$held->nodeId]);
            $basis->withdraw($held, $repairing);
            if ($seen !== null && $this->placementViewTopic !== null) {
                $this->placementViewRoutesDirty = true;
            }
            $this->markPlacementReady();
            return;
        }

        $version = $topic?->copyVersion();
        $generation = $this->authorityGeneration;
        $binding = $this->bindingGeneration;
        $leaveCount = $held->announcedLeaves;
        if ($change === null) {
            if ($restored && $seen === $picture && !($basis->snapshotWork[$held->nodeId]->duringLeave ?? false)) {
                return;
            }
            $this->stageHostedSnapshot($basis, $held, $picture, $previous, $restored);
            if (!$basis->rosterKnown && !$held->announcedLeave) {
                $basis->acceptRoster($this->selfNodeId, $this->mesh->onlineNodeIds());
            }
            $this->markPlacementReady();
            if ($this->eventLoop === null) {
                $this->advanceHostedSnapshots($basis, $generation, $binding, applyRestarts: true);
            }
            return;
        }

        $address = $change->agentKey();
        if ($address !== null) {
            $basis->noteAddressEvidence($address, $held->nodeId);
        }
        $upsert = $value instanceof PeerPlacedAgentEntry;
        $previousEntry = $address === null ? null : ($previous?->entriesByOrderKey()[$address] ?? null);
        $entry = $address === null ? null : ($picture->entriesByOrderKey()[$address] ?? null);
        // A delta that only changes a failure does not replace the address's hosting evidence.
        $hostedAddress = $upsert || $entry !== $previousEntry ? $address : null;
        $removal = $value instanceof HostedAgentRemoval && $previousEntry !== null && $value->matches($previousEntry)
            && $entry === null ? $value : null;
        $liveSource = !$held->announcedLeave && !isset($this->offlineDepartures[$held->nodeId]);
        $work = $basis->snapshotWork[$held->nodeId] ?? null;
        $deferRemoval = $liveSource && $removal !== null && $work?->source === $held && !isset($work->checked[$address]);
        $removedStop = $this->hostedStopRejoin && $removal !== null && $previous === $seen
            ? $this->hostedStopForOrder($held, $address, $removal->placementId) : null;
        if ($this->ownsLocalPlacementAuthority()) {
            // Terminal facts on the departing numbered prefix can still settle an exact order.
            if ($value instanceof HostedAgentFailure) {
                if ($liveSource && $previousEntry?->workerStarted && $value->key->placementId->equals($previousEntry->placementId)) {
                    $this->observeHostedRollbackWorker($address, $held->nodeId, $value->key->placementId, true);
                }
                $this->applyHostedFailure($held->nodeId, $value, $liveSource);
            } elseif ($value instanceof PeerPlacedAgentEntry && $liveSource && $value->placementId !== null) {
                $this->observeHostedRollbackWorker($address, $held->nodeId, $value->placementId, $value->workerStarted);
            }
            if ($removal !== null && !$deferRemoval) {
                $this->observeIdleHostedRemoval($held->nodeId, $removal);
            }
        }
        if ($this->hostedPlacement !== $basis || !$this->isCurrentPass($generation, $binding)
            || $held->announcedLeaves !== $leaveCount || $held->placementTopic(PeerTopicName::HostedAgents) !== $topic
            || $topic?->copyVersion() !== $version || $topic?->freshPicture() !== $picture) {
            return;
        }
        if ($held->announcedLeave) {
            if ($seen !== null && ($basis->snapshotWork[$held->nodeId]->duringLeave ?? false)) {
                $basis->observeChange($held, $picture, $hostedAddress, false);
            }
            return;
        }
        if ($seen === null) {
            $this->stageHostedSnapshot($basis, $held, $picture, null, true);
            $this->markPlacementReady();
            return;
        }
        if ($deferRemoval) {
            $work->removals[$address] = $removal;
            if ($removedStop !== null) {
                $work->stopRemovals->record($address, $removedStop);
            }
        } elseif ($work !== null && $entry !== null) {
            unset($work->removals[$address]);
            if ($upsert && !isset($work->checked[$address])
                && ($returnedStop = $this->hostedStopForOrder($held, $address, $entry->placementId)) !== null) {
                $work->stopRemovals->forget($address, $returnedStop);
                $work->returnedStops[$address] = $returnedStop;
            }
        }
        $basis->observeChange($held, $picture, $hostedAddress, $upsert && isset($this->cleanupStops[$address][$held->nodeId]));
        if ($hostedAddress !== null) {
            $this->drains?->changed($hostedAddress, $liveSource && $upsert && $entry?->workerStarted ? $entry->placementId : null);
        }
        if ($basis->ready !== [] || $basis->hasPictureWork()) {
            $this->markPlacementReady();
        }
        if ($removedStop !== null && !$deferRemoval) {
            $this->completeHostedStop($address, $removedStop, $held);
        }
        if ($upsert && $this->isCurrentPass($generation, $binding)
            && $basis->picture($held->nodeId, $address) === $picture) {
            $this->applyHostedRestart($basis, $held, $address);
        }
    }

    /**
     * @param HostedPlacementBasis $basis Authority observing this picture
     * @param PeerNodeSession $held Exact source supplying the picture
     * @param HostedAgentsPicture $picture Accepted replacement
     * @param ?HostedAgentsPicture $previous Preceding picture supplying possible exact removals
     * @param bool $restored Whether the copy was already accepted or came from a delta
     */
    private function stageHostedSnapshot(
        HostedPlacementBasis $basis, PeerNodeSession $held, HostedAgentsPicture $picture, ?HostedAgentsPicture $previous, bool $restored,
    ): void {
        $nodeId = $held->nodeId;
        $indexed = $basis->indexedAddresses($nodeId);
        $inherited = $basis->inheritedAddresses($nodeId);
        $stops = $this->hostedStopDuties[$nodeId] ?? [];
        $entries = $picture->entriesByOrderKey();
        $failures = $picture->failuresByAddress();
        $addresses = (static function () use ($previous, $entries, $failures, $indexed, $inherited, $stops, $restored): Generator {
            $positive = (static function () use ($entries): Generator {
                yield from $entries;
            })();
            $failed = (static function () use ($failures): Generator {
                yield from $failures;
            })();
            while ($positive->valid() || $failed->valid()) {
                if ($positive->valid()) {
                    yield (string)$positive->key() => true;
                    $positive->next();
                }
                if ($failed->valid()) {
                    yield (string)$failed->key() => false;
                    $failed->next();
                }
            }
            $removed = $previous?->entriesByOrderKey() ?? [];
            foreach ([$failures, $removed, $indexed, $inherited, $restored ? [] : $stops] as $set) {
                foreach ($set as $key => $record) {
                    yield (string)$key => true;
                }
            }
        })();
        $work = new HostedSnapshotApplication($held, $picture, $previous, $restored, $addresses);
        $pending = $basis->snapshotWork[$nodeId] ?? null;
        if ($previous !== null && $pending?->source === $held && !$pending->duringLeave && $pending->leaveCount === $work->leaveCount) {
            $work->removals = $pending->removals;
            $work->carryAddresses($pending);
        }
        $basis->stageSnapshot($work);
    }

    /**
     * @param HostedPlacementBasis $basis Term that selected these pictures
     * @param int $generation Authority of this pass
     * @param int $binding Native loop generation of this pass
     * @param bool $applyRestarts Whether standalone delivery must settle an already proven restart now
     * @throws EventLoopException When a stop or placement deadline cannot be armed
     * @throws InvalidFormatException When an awaited restart cannot report its result
     * @throws RtActionsStateCollectionNullException When a restart reply cannot read the cluster registry
     * @throws RtCollectionNotReadableException When a restart reply cannot read the runtime roster
     * @throws PeerTransportException When a placement verdict cannot enter the peer session
     */
    private function advanceHostedSnapshots(HostedPlacementBasis $basis, int $generation, int $binding, bool $applyRestarts = false): void
    {
        if ($basis->applyingSnapshots) {
            return;
        }
        $basis->applyingSnapshots = true;
        try {
            $repairChecks = $basis->advanceRepairChecks(intdiv(self::HOSTED_STOP_CHECKS_PER_PORTION, 2));
            $remaining = self::SCHEDULING_PORTION_SIZE - $repairChecks;
            $checks = self::HOSTED_STOP_CHECKS_PER_PORTION - $repairChecks;
            while ($remaining-- > 0 && ($nodeId = array_key_first($basis->snapshotWork)) !== null) {
                $work = $basis->snapshotWork[$nodeId];
                $held = $work->source;
                $topic = $held->placementTopic(PeerTopicName::HostedAgents);
                $picture = $topic?->freshPicture();
                if (!$picture instanceof HostedAgentsPicture || $basis->accepted($held) !== $picture || $held->session->endReason() !== null) {
                    $basis->withdraw($held);
                    continue;
                }
                if ($this->hostedPlacement !== $basis || !$this->isCurrentPass($generation, $binding)) {
                    return;
                }
                if (!$this->ownsLocalPlacementAuthority()) {
                    $basis->withdraw($held);
                    continue;
                }
                $pendingChecks = $work->stopRemovals->hasPendingChecks();
                if ($pendingChecks && $checks > 0) {
                    --$checks;
                    $contradicted = $work->stopRemovals->checkNext();
                    if ($contradicted !== null) {
                        $work->resumeHeldAddress($contradicted);
                    }
                    continue;
                }

                $walk = $work->nextWalk();
                $agentId = $walk?->key() ?? array_key_first($work->changed);
                if ($agentId === null && !$pendingChecks) {
                    $agentId = array_key_first($work->heldAddresses) ?? array_key_first($work->removals) ?? $work->stopRemovals->nextAddress();
                }
                if ($agentId === null) {
                    if ($pendingChecks) {
                        break;
                    }
                    if ($work->duringLeave) {
                        $basis->withdraw($held);
                        continue;
                    }
                    unset($basis->snapshotWork[$nodeId]);
                    $this->drains?->pictureReceived($held->nodeId);
                    $basis->wakeNode($held->nodeId);
                    $this->placementViewRoutesDirty = $this->placementViewTopic !== null;
                    continue;
                }

                $agentId = (string)$agentId;
                $version = $topic->copyVersion();
                $leaveCount = $held->announcedLeaves;
                $current = fn (): bool => $this->hostedPlacement === $basis && $this->isCurrentPass($generation, $binding)
                    && $this->ownsLocalPlacementAuthority() && ($basis->snapshotWork[$nodeId] ?? null) === $work
                    && $held->session->endReason() === null && $held->announcedLeaves === $leaveCount
                    && $held->placementTopic(PeerTopicName::HostedAgents) === $topic
                    && $topic->copyVersion() === $version && $topic->freshPicture() === $picture;
                $liveSource = !$work->duringLeave && !$held->announcedLeave && $work->leaveCount === $leaveCount
                    && !isset($this->offlineDepartures[$nodeId]);
                $entry = $picture->entriesByOrderKey()[$agentId] ?? null;
                if (!isset($work->checked[$agentId]) && $work->failures === null) {
                    if ($liveSource && $entry?->placementId !== null) {
                        $this->observeHostedRollbackWorker($agentId, $held->nodeId, $entry->placementId, $entry->workerStarted);
                    }
                    $failures = $picture->failuresByAddress()[$agentId] ?? [];
                    $work->failures = (static function () use ($failures): Generator {
                        yield from $failures;
                    })();
                }
                if ($work->failures?->valid()) {
                    $failure = $work->failures->current();
                    if (($picture->failuresByAddress()[$agentId][$failure->key->orderKey()] ?? null) === $failure) {
                        $this->applyHostedFailure($held->nodeId, $failure, $liveSource && !$work->restored);
                    }
                    if (!$current()) {
                        return;
                    }
                    $work->failures->next();
                    continue;
                }
                $work->failures = null;
                if ($walk !== null && !$walk->current()) {
                    $work->advanceWalk($walk);
                    continue;
                }
                if ($work->stopRemovals->awaitsCover($agentId)) {
                    // A covered Stop holds this address's absence, but other addresses can be reconciled now.
                    $work->heldAddresses[$agentId] = ($work->changed[$agentId] ?? false) || ($work->heldAddresses[$agentId] ?? false);
                    unset($work->changed[$agentId]);
                    if ($walk !== null) {
                        $work->advanceWalk($walk);
                    }
                    continue;
                }
                if (!isset($work->checked[$agentId]) && !$work->duringLeave && !$held->announcedLeave) {
                    $changed = ($work->changed[$agentId] ?? false) || ($work->heldAddresses[$agentId] ?? false);
                    $hasSnapshotEvidence = $liveSource && !$work->restored && !$changed;
                    $removal = $liveSource && $entry === null ? ($work->removals[$agentId] ?? null) : null;
                    if ($removal !== null) {
                        $this->observeIdleHostedRemoval($held->nodeId, $removal);
                    } elseif ($hasSnapshotEvidence) {
                        $this->observeHostedSnapshotAbsence($basis, $work, $picture, $agentId);
                    }
                    if (!$current()) {
                        return;
                    }
                    $basis->finishAddress($work, $agentId, $entry);
                    $this->drains?->changed($agentId, $hasSnapshotEvidence && $entry?->workerStarted ? $entry->placementId : null);
                    unset($work->removals[$agentId]);
                    $removedStop = $work->stopRemovals->take($agentId, $entry);
                    if ($liveSource) {
                        if ($removedStop !== null && $this->ownsHostedStop($agentId, $removedStop, $held)) {
                            $this->settleHostedStop($agentId, $removedStop);
                        } elseif (!$work->restored) {
                            $this->observeHostedSnapshotStop($work, $picture, $agentId);
                        }
                    }
                    unset($work->returnedStops[$agentId]);
                    if ($applyRestarts && !$this->buildingHostedPlacement && $current()) {
                        $this->applyHostedRestart($basis, $held, $agentId);
                    }
                }
                if (!$current()) {
                    return;
                }
                unset($work->changed[$agentId], $work->removals[$agentId], $work->heldAddresses[$agentId]);
                if ($walk !== null) {
                    $work->advanceWalk($walk);
                }
            }
            if ($basis->snapshotWork !== []) {
                $nodeId = array_key_first($basis->snapshotWork);
                $work = $basis->snapshotWork[$nodeId];
                unset($basis->snapshotWork[$nodeId]);
                $basis->snapshotWork[$nodeId] = $work;
            }
        } finally {
            $basis->applyingSnapshots = false;
        }
    }

    /**
     * @param HostedPlacementBasis $basis Current placement term
     * @param PeerNodeSession $held Exact source supplying the proven restart
     * @param string $agentId Address whose operator deadline may be released
     * @throws EventLoopException When a stop or placement deadline cannot be armed
     * @throws InvalidFormatException When an awaited restart cannot report its result
     * @throws RtActionsStateCollectionNullException When a restart reply cannot read the cluster registry
     * @throws RtCollectionNotReadableException When a restart reply cannot read the runtime roster
     * @throws PeerTransportException When a placement verdict cannot enter the peer session
     */
    private function applyHostedRestart(HostedPlacementBasis $basis, PeerNodeSession $held, string $agentId): void
    {
        $record = $this->registry->get($agentId);
        if ($record?->nodeId === $held->nodeId && $this->isRestartAssignment($record) && !$this->hostedRecoveryHolds($basis, $agentId)) {
            if (!$this->defersDrainReadyCleanup($basis, $agentId)) {
                $this->applyHostedAddress($basis, $agentId);
            }
        }
    }

    /**
     * @param HostedPlacementBasis $basis Previously applied addressed evidence
     * @param HostedSnapshotApplication $work Exact source and preceding full picture
     * @param HostedAgentsPicture $picture Latest continuous picture still covering this address
     * @param string $agentId Address whose old hosted instance may have disappeared
     * @throws EventLoopException When a stop or placement deadline cannot be armed
     * @throws InvalidFormatException When an awaited restart cannot report its result
     * @throws RtActionsStateCollectionNullException When a restart reply cannot read the cluster registry
     * @throws RtCollectionNotReadableException When a restart reply cannot read the runtime roster
     */
    private function observeHostedSnapshotAbsence(
        HostedPlacementBasis $basis, HostedSnapshotApplication $work, HostedAgentsPicture $picture, string $agentId,
    ): void {
        if (isset($work->picture->entriesByOrderKey()[$agentId]) || isset($picture->entriesByOrderKey()[$agentId])) {
            return;
        }
        $indexed = $basis->indexedEntry($work->source, $agentId);
        $entry = $work->previous?->entriesByOrderKey()[$agentId] ?? $indexed;
        if ($indexed !== null && $indexed !== $entry) {
            $record = $this->registry->get($agentId);
            if ($record?->nodeId === $work->source->nodeId
                && ($indexed->placementId?->equals($record->placementId) ?? $record->placementId === null)) {
                $entry = $indexed;
            }
        }
        if ($entry === null) {
            return;
        }
        if ($entry->placementId !== null) {
            $key = new HostedAgentFailureKey($entry->agentType, $entry->agentIndex, $entry->placementId);
            if (isset($work->picture->failuresByAddress()[$agentId][$key->orderKey()])
                || isset($picture->failuresByAddress()[$agentId][$key->orderKey()])) {
                return;
            }
        }
        $this->observeIdleHostedRemoval($work->source->nodeId, new HostedAgentRemoval($entry->agentType, $entry->agentIndex, $entry->placementId));
    }

    /**
     * @param string $nodeId Host of the exact failed order
     * @param HostedAgentFailure $failure Terminal fact from its numbered hosted copy
     * @param bool $liveSource Whether that copy can still supply independent positive worker proof
     * @throws EventLoopException When the diagnosis cannot arm or cancel placement work
     * @throws InvalidFormatException When a tracked delivery cannot be addressed
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws RtCollectionNotReadableException When the restart reply cannot read the runtime roster
     */
    private function applyHostedFailure(string $nodeId, HostedAgentFailure $failure, bool $liveSource): void
    {
        $key = $failure->key;
        if ($failure->authorityTerm !== $this->leaderTerm || !$this->ownsLocalPlacementAuthority()) {
            return;
        }
        if ($failure->workerStarted && $liveSource) {
            $this->observeHostedRollbackWorker($key->agentKey(), $nodeId, $key->placementId, true);
        }
        $this->applyAgentStatus($nodeId, PeerAgentStatusDTO::failed(
            $key->agentType, $key->agentIndex, $failure->reason, placementId: $key->placementId, authorityTerm: $failure->authorityTerm,
        ));
    }

    /**
     * Folds an exact worker observation into the older reservation an outstanding Place may restore.
     *
     * @param string $agentId Address whose newer attempt can still roll back
     * @param string $nodeId Host supplying proof for the previous reservation
     * @param PlacementId $order Exact previously admitted order
     * @param bool $workerStarted Latest proof of the worker for that order
     */
    private function observeHostedRollbackWorker(string $agentId, string $nodeId, PlacementId $order, bool $workerStarted): void
    {
        $submission = $this->pendingPeerPlacements[$agentId] ?? null;
        $previous = $submission?->previous;
        if ($previous?->nodeId === $nodeId && $previous->state->hostsAgent() && $order->equals($previous->placementId)
            && $this->ownsPendingPeerPlacement($submission)) {
            if ($workerStarted || $previous->workerStarted) {
                $submission->previousConfirmedIndependently = true;
                if ($previous->state === PlacementState::Placing || $previous->workerStarted !== $workerStarted) {
                    $submission->previous = new PlacementRecord($previous->agentType, $previous->agentIndex, $nodeId, PlacementState::Started,
                        placementId: $order, workerStarted: $workerStarted);
                }
            }
            return;
        }
        $restored = $this->restoredPeerPlacements[$agentId] ?? null;
        $record = $this->registry->get($agentId);
        if ($restored !== null && !isset($restored[self::ROLLBACK_AWAITS_REPORT]) && $record?->nodeId === $nodeId
            && $record->state->hostsAgent() && $order->equals($record->placementId) && ($workerStarted || $record->workerStarted)) {
            $this->restoredPeerPlacements[$agentId][1] = null;
        }
    }

    /**
     * @param string $nodeId Host withdrawing its local execution
     * @param HostedAgentRemoval $removal Versioned removal of that specific execution
     * @throws EventLoopException When a stop or placement deadline cannot be armed
     * @throws InvalidFormatException When an awaited restart cannot report its result
     * @throws RtActionsStateCollectionNullException When a restart reply cannot read the cluster registry
     * @throws RtCollectionNotReadableException When a restart reply cannot read the runtime roster
     */
    private function observeIdleHostedRemoval(string $nodeId, HostedAgentRemoval $removal): void
    {
        $agentId = $this->agentId($removal->agentType, $removal->agentIndex);
        $this->drains?->cleanupStopped($agentId, $nodeId, $removal->placementId);
        $record = $this->registry->get($agentId);
        if (isset($this->peerStops[$agentId]) || ($record?->placementId === null && $removal->placementId !== null)) {
            return;
        }
        $this->applyAgentStatus($nodeId, PeerAgentStatusDTO::stopped(
            $removal->agentType, $removal->agentIndex, $removal->placementId,
            $removal->placementId === null ? null : $this->leaderTerm,
        ));
    }

    /** Retains only the addresses whose former peer hosts this authority already excluded. */
    private function rememberHostedAuthority(): void
    {
        if ($this->hostedPlacement !== null && !$this->buildingHostedPlacement) {
            $this->previousLocalAdmissions = $this->hostedPlacement->localAdmissions;
            $this->previousHostedTerm = $this->leaderTerm;
        }
    }

    /**
     * @param HostedPlacementBasis $basis New term's exclusive admission basis
     * @param float $now Election time used for existing departure and Retry deadlines
     * @throws EventLoopException When a placement deadline cannot be registered
     * @throws InvalidFormatException When an inherited cancellation cannot address completion
     * @throws RtActionsStateCollectionNullException When a restart reply cannot read the cluster registry
     * @throws RtCollectionNotReadableException When a restart reply cannot read the runtime roster
     * @throws PeerTransportException When a placement verdict cannot enter the peer session
     */
    private function beginHostedPlacement(HostedPlacementBasis $basis, float $now): void
    {
        $snapshot = $this->retainedSnapshot;
        if ($snapshot !== null && ($snapshot->term > $this->leaderTerm
            || ($snapshot->term === $this->leaderTerm && $snapshot->leaderNodeId !== $this->selfNodeId))) {
            $snapshot = null;
        }
        $basis->acceptRoster($this->selfNodeId, $this->mesh->onlineNodeIds());
        foreach (($this->hostedPlacementSources)() as $held) {
            if ($held === null || $held->announcedLeave || $held->session->endReason() !== null) {
                continue;
            }
            $basis->rememberHost($held->nodeId);
            $picture = $held->placementTopic(PeerTopicName::HostedAgents)?->freshPicture();
            if ($picture instanceof HostedAgentsPicture) {
                $this->stageHostedSnapshot($basis, $held, $picture, null, true);
                $donor = $picture->recoverySnapshot;
                if ($donor !== null && ($donor->term < $this->leaderTerm
                    || ($donor->term === $this->leaderTerm && $donor->leaderNodeId === $this->selfNodeId))
                    && $this->snapshotAdvances($donor, $snapshot)) {
                    $snapshot = $donor;
                }
            }
        }
        foreach ($this->offlineDepartures as $nodeId => $departure) {
            $deadline = $departure->since + $this->failoverGraceSec;
            if ($nodeId !== $this->selfNodeId && $deadline > $now) {
                $basis->rememberHost((string)$nodeId);
                $this->armTimer(PlacementDuty::HostedDeparture, (string)$nodeId, $deadline);
            }
        }

        if ($snapshot !== null) {
            $this->retainHostedDonor($snapshot);
            $this->offerHostedRecovery($basis, $snapshot);
        }
        $basis->orders += $basis->localAdmissions;
        $generation = $this->authorityGeneration;
        $binding = $this->bindingGeneration;
        $this->advanceHostedRecovery($basis, $now);
        $this->advanceHostedSnapshots($basis, $generation, $binding);
        foreach ($this->hostedFacts as $agentId => $fact) {
            $basis->queueReadyAddress((string)$agentId);
        }
        foreach (array_slice($basis->ready, 0, self::SCHEDULING_PORTION_SIZE, true) as $agentId => $ready) {
            if ($this->hostedPlacement !== $basis) {
                return;
            }
            // Install the election's positive facts before any new Place can use this basis.
            if (!$this->hostedRecoveryHolds($basis, (string)$agentId)) {
                $this->applyHostedAddress($basis, (string)$agentId);
            }
        }
        if ($this->hostedPlacement !== $basis) {
            return;
        }
        $this->buildingHostedPlacement = false;
        $this->pageMirrorWake?->__invoke(null, null);
        $this->markPlacementReady();
    }

    /** @param PlacementSnapshot $snapshot Complete foundation confirmed and retained by a peer */
    private function retainHostedDonor(PlacementSnapshot $snapshot): void
    {
        if ($this->snapshotAdvances($snapshot, $this->retainedSnapshot)) {
            $this->retainedSnapshot = $snapshot;
        }
    }

    /**
     * @param HostedPlacementBasis $basis Current term's historical import
     * @param PlacementSnapshot $snapshot Latest complete version offered by a usable source
     */
    private function offerHostedRecovery(HostedPlacementBasis $basis, PlacementSnapshot $snapshot): void
    {
        $original = $this->publishedOriginal?->placementSnapshot;
        if (!$this->snapshotAdvances($snapshot, $basis->recovery)
            || ($original !== null && $snapshot->term === $original->term && !$this->snapshotAdvances($snapshot, $original))
            || ($snapshot->term === $this->leaderTerm && $snapshot->leaderNodeId !== $this->selfNodeId)) {
            return;
        }
        $basis->recovery = $snapshot;
        $basis->recoveryChecked = [];
        $basis->recoveryWork = (static function () use ($basis, $snapshot): Generator {
            foreach ($snapshot->records as $record) {
                yield $record->agentId();
            }
            foreach ($basis->historicalRecords as $agentId => $record) {
                if ($snapshot->record($agentId) === null) {
                    yield $agentId;
                }
            }
        })();
        if ($snapshot->term === $this->leaderTerm) {
            $this->observePlacementId($snapshot->lastIssuedOrder());
            $this->snapshotRevisionOffset = max($this->snapshotRevisionOffset, $snapshot->revision + 1 - $this->registry->revision());
            $this->publishedViewRevision = null;
        }
        $this->markPlacementReady();
    }

    /**
     * @param HostedPlacementBasis $basis Exact term receiving this recovery
     * @param float $now Guarded placement time
     * @throws EventLoopException When an inherited Retry or Stop cannot be scheduled
     * @throws InvalidFormatException When an inherited cancellation cannot address completion
     */
    private function advanceHostedRecovery(HostedPlacementBasis $basis, float $now): void
    {
        $work = $basis->recoveryWork;
        if ($work === null) {
            return;
        }
        $snapshot = $basis->recovery;
        $generation = $this->authorityGeneration;
        $binding = $this->bindingGeneration;
        for ($remaining = self::SCHEDULING_PORTION_SIZE; $remaining > 0 && $work->valid(); --$remaining) {
            $agentId = $work->current();
            $pending = $this->pendingPeerPlacements[$agentId] ?? null;
            if ($pending !== null && !$pending->admitted && $this->hostedPlacementHolds($pending->selection)) {
                $this->withdrawUnadmittedHostedPlace($pending, $pending->selection);
            }
            if ($this->hostedPlacement !== $basis || $basis->recovery !== $snapshot || !$this->isCurrentPass($generation, $binding)) {
                return;
            }
            $this->inheritHostedPlacementRecord($basis, $agentId, $snapshot->record($agentId), $snapshot->term, $now);
            if ($this->hostedPlacement !== $basis || $basis->recovery !== $snapshot || !$this->isCurrentPass($generation, $binding)) {
                return;
            }
            $basis->recoveryChecked[$agentId] = true;
            $basis->queueReadyAddress($agentId);
            $work->next();
        }
        if (!$work->valid()) {
            $basis->recoveryWork = null;
            $basis->recoveryChecked = [];
        }
    }

    /**
     * Seeds one address from confirmed history. The held assignment supplies isolation duties
     * until a live author supplies proof, and a terminal or later decision retains precedence.
     *
     * @param HostedPlacementBasis $basis Exact term whose historical entries can still be changed
     * @param string $agentId Address affected by the new complete foundation
     * @param ?PlacementRecord $record Historical decision, absent when the donor's full copy removes it
     * @param int $term Authority term of the confirmed historical decision
     * @param float $now Time used for a newly inherited Retry
     * @throws EventLoopException When a placement deadline cannot be registered
     * @throws InvalidFormatException When an inherited cancellation cannot address completion
     */
    private function inheritHostedPlacementRecord(HostedPlacementBasis $basis, string $agentId, ?PlacementRecord $record, int $term, float $now): void
    {
        $existing = $this->registry->get($agentId);
        $historical = $basis->historicalRecords[$agentId] ?? null;
        $order = $record?->placementId;
        $this->observePlacementId($order);
        if (isset($this->placementAttempts[$agentId]) || isset($this->pendingPeerPlacements[$agentId])
            || isset($this->peerStops[$agentId]) || $this->hasPendingLocalStop($agentId) || isset($this->hostedStops[$agentId])) {
            return;
        }
        if ($record?->state === PlacementState::Stopped && $order !== null && $existing?->state->hostsAgent()
            && ($record->nodeId === null || $record->nodeId === $existing->nodeId)
            && ($basis->inherited[$agentId] ?? null) === $existing && $order->equals($existing->placementId)
            && $this->hasExactHostedFact($basis, $existing)) {
            $this->inheritCancellation($record, $existing);
            return;
        }
        if ($historical?->state->hostsAgent() && $this->hasExactHostedFact($basis, $historical)) {
            unset($basis->historicalRecords[$agentId]);
            return;
        }
        $known = $basis->orders[$agentId] ?? null;
        if ($existing !== $historical || ($known !== null && !$known->equals($historical?->placementId))
            || $this->hasNewerHostedOrder($basis, $agentId, $order, $term)) {
            return;
        }

        if ($record === null || ($record->state === PlacementState::Refused && $term < $this->leaderTerm)) {
            if ($historical !== null) {
                $this->clearHistoricalPlacement($agentId);
                $this->registry->forget($agentId);
            }
            return;
        }
        if ($record->state->hostsAgent() && $historical?->state === PlacementState::Unplaced
            && $order !== null && $order->equals($historical->placementId)) {
            return;
        }
        if ($record->state->hostsAgent()) {
            $record = $record->withState(PlacementState::Placing);
        }
        if ($historical?->sameAs($record)) {
            return;
        }
        if ($historical !== null) {
            $this->clearHistoricalPlacement($agentId);
        }
        if ($record->state->hostsAgent()) {
            $basis->inherit($agentId, $record);
        }
        $basis->historicalRecords[$agentId] = $record;
        $this->registry->put($record);
        if ($record->state->hostsAgent()) {
            $this->armFailover($agentId, $record->nodeId);
        } elseif ($this->isWaiting($record)) {
            $this->recoverWaitingPlacement($record, $now);
        } elseif ($record->state === PlacementState::Stopped && $record->nodeId === $this->selfNodeId
            && $order !== null && $order->equals($this->hostedFacts[$agentId]->record->placementId ?? null)) {
            $this->revokeOnNode(
                $record->agentType, $record->agentIndex, $record->nodeId, $this->localCancellationCompleted($agentId),
            );
        } elseif ($record->state === PlacementState::Stopped && $record->nodeId !== null
            && $order !== null && $order->equals($basis->entry($agentId, $record->nodeId)?->placementId)) {
            $this->revokePeerPlacement($record->agentType, $record->agentIndex, $record->nodeId);
        }
    }

    /**
     * @param string $agentId Address whose historical row is being replaced or removed
     */
    private function clearHistoricalPlacement(string $agentId): void
    {
        unset($this->retryAt[$agentId], $this->retryTriggers[$agentId], $this->lastPlacementRefusals[$agentId], $this->failoverDeadlines[$agentId]);
        $this->cancelTimer(PlacementDuty::Retry, $agentId);
        $this->cancelTimer(PlacementDuty::Failover, $agentId);
    }

    /**
     * @param HostedPlacementBasis $basis Exact hosted copies in this term
     * @param PlacementRecord $record Reservation whose order might still be held
     * @return bool Whether a usable local or peer fact names that exact reservation, including before worker proof
     */
    private function hasExactHostedFact(HostedPlacementBasis $basis, PlacementRecord $record): bool
    {
        $host = $record->nodeId;
        if ($host === null || isset($this->offlineDepartures[$host])) {
            return false;
        }
        $agentId = $record->agentId();
        $fact = $host === $this->selfNodeId ? ($this->hostedFacts[$agentId]->record ?? null) : $basis->entry($agentId, $host);
        return $fact !== null && ($fact->placementId?->equals($record->placementId) ?? $record->placementId === null);
    }

    /**
     * @param HostedPlacementBasis $basis Exact copies available for this authority
     * @param string $agentId Address under historical import
     * @param ?PlacementId $order Order retained in the historical record
     * @param int $term Term of the confirmed history carrying that record
     * @return bool Whether a usable live fact already supersedes that decision
     */
    private function hasNewerHostedOrder(HostedPlacementBasis $basis, string $agentId, ?PlacementId $order, int $term): bool
    {
        $own = isset($this->hostedStops[$agentId]) ? null : ($this->hostedFacts[$agentId]->record->placementId ?? null);
        if ($own !== null && $own->term <= $this->leaderTerm && ($order?->precedes($own) ?? $term <= $own->term)) {
            return true;
        }
        foreach ($basis->sources($agentId) as $nodeId => $reported) {
            $live = isset($this->offlineDepartures[$nodeId]) ? null : $basis->entry($agentId, (string)$nodeId)?->placementId;
            if ($live !== null && $live->term <= $this->leaderTerm && ($order?->precedes($live) ?? $term <= $live->term)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param HostedPlacementBasis $basis Current term
     * @param string $agentId Address whose usable evidence or history changed
     * @param bool $cleanupsChecked Whether the guarded drain portion has already reconciled the address's cleanups
     * @throws EventLoopException When an addressed stop or replacement deadline cannot be registered
     * @throws InvalidFormatException When an inherited cancellation cannot address completion
     * @throws RtActionsStateCollectionNullException When a restart reply cannot read the cluster registry
     * @throws RtCollectionNotReadableException When a restart reply cannot read the runtime roster
     * @throws PeerTransportException When a placement verdict cannot enter the peer session
     */
    private function applyHostedAddress(HostedPlacementBasis $basis, string $agentId, bool $cleanupsChecked = false): void
    {
        if ($this->hostedPlacement !== $basis || !$this->ownsLocalPlacementAuthority()) {
            return;
        }
        if (!$cleanupsChecked) {
            foreach ($this->cleanupStops[$agentId] ?? [] as $nodeId => $stop) {
                $this->reconcileCleanup($basis, $agentId, (string)$nodeId, $stop);
            }
        }
        $own = $this->hostedFacts[$agentId] ?? null;
        if ($own !== null && !$this->hasPendingLocalStop($agentId) && !isset($this->hostedStops[$agentId])) {
            $this->applyHostedEntry($basis, $agentId, $this->selfNodeId, $own->entry);
        }
        foreach ($basis->sources($agentId) as $nodeId => $reported) {
            if ($this->hostedPlacement !== $basis) {
                return;
            }
            if (!isset($this->offlineDepartures[$nodeId]) && ($entry = $basis->entry($agentId, (string)$nodeId)) !== null) {
                $this->applyHostedEntry($basis, $agentId, (string)$nodeId, $entry);
            }
        }
        $this->pageMirrorWake?->__invoke($agentId, null);
        $record = $this->registry->get($agentId);
        if ($this->hostedPlacement !== $basis || $record?->nodeId === null || isset($this->peerStops[$agentId])) {
            return;
        }
        $active = $record->state->hostsAgent() && ($basis->inherited[$agentId] ?? null) === $record;
        $historical = ($basis->historicalRecords[$agentId] ?? null) === $record;
        $canceled = $record->state === PlacementState::Stopped && $record->placementId === null && $historical;
        if (!$active && !$canceled) {
            return;
        }
        $host = $record->nodeId;
        $source = $basis->source($host, $agentId);
        if ($active && $historical && $source !== null && !isset($this->offlineDepartures[$host]) && $record->placementId !== null) {
            // The failure may have arrived before the donor supplied its exact reservation.
            $key = new HostedAgentFailureKey($record->agentType, $record->agentIndex, $record->placementId);
            $fact = $basis->picture($host, $agentId)?->failuresByAddress()[$agentId][$key->orderKey()] ?? null;
            if ($fact !== null) {
                $this->applyHostedFailure($host, $fact, true);
                if ($this->hostedPlacement !== $basis || $basis->source($host, $agentId) !== $source
                    || $this->registry->get($agentId) !== $record || isset($this->peerStops[$agentId])) {
                    return;
                }
            }
        }
        $remaining = $basis->entry($agentId, $host);
        $missingAfterRejoin = $source !== null && $this->isCoveredByHostedRejoin($source, $record)
            && ($remaining === null || ($record->placementId !== null && ($remaining->placementId === null
                || $remaining->placementId->precedes($record->placementId))));
        $absent = $host === $this->selfNodeId
            ? !isset($this->hostedFacts[$agentId]) && !isset($this->hostedStops[$agentId]) && !$this->hasPendingLocalStop($agentId)
            : !isset($this->offlineDepartures[$host]) && ($missingAfterRejoin || $historical
                && (($source !== null && $remaining === null) || ($basis->rosterKnown && !isset($basis->possibleHosts[$host]))));
        if ($absent && $active && !$historical && $source !== null) {
            $pending = $this->pendingPeerPlacements[$agentId] ?? null;
            if ($remaining !== null && $pending?->previous?->placementId?->equals($remaining->placementId)) {
                return;
            }
            $failure = null;
            $retired = null;
            $release = $this->registry->capacityReleaseRevision() + 1;
            $through = $this->dirtySequence;
            if ($this->isRestartAssignment($record)) {
                $retired = $this->loseRestartAssignment($record, $remaining, reconciling: true, replyFailure: $failure);
            } elseif ($remaining !== null) {
                $retired = $this->holdForReportedStop($record, $remaining->placementId);
            }
            if ($retired !== null) {
                $selection = $this->placementSelection($agentId);
                if ($selection->record !== $retired || $basis->source($host, $agentId) !== $source || $this->hostedPlacement !== $basis) {
                    if ($failure !== null) {
                        throw $failure;
                    }
                    return;
                }
                if ($retired->state === PlacementState::Stopped) {
                    $this->revokePeerPlacement($retired->agentType, $retired->agentIndex, $host);
                    if ($failure !== null) {
                        throw $failure;
                    }
                    return;
                }
                if ($this->returnsPlannedMove($agentId)) {
                    // The planned move replaces its lost copy by the one order back to its source.
                    if ($failure !== null) {
                        throw $failure;
                    }
                    return;
                }
            } else {
                $selection = $this->forgetPlacementForContinuation($agentId);
                if (isset($basis->named[$agentId])) {
                    return;
                }
            }
            $binding = $selection->binding;
            $selection->continuation = fn (): bool => $this->hostedPlacement === $basis && $basis->source($host, $agentId) === $source
                && $this->bindingGeneration === $binding;
            try {
                $this->replaceMissingPlacement($record, $selection);
            } catch (EventLoopPollException $raised) {
                throw $raised;
            } catch (Throwable $raised) {
                $failure ??= $raised;
            } finally {
                $waiting = $this->registry->get($agentId);
                if ($this->hostedPlacement === $basis && $waiting?->state === PlacementState::Unplaced) {
                    $this->rejoinReleaseRevisions[$waiting] = [$release, $through];
                }
            }
            if ($failure !== null) {
                throw $failure;
            }
        } elseif ($absent && !isset($this->restartsElsewhere[$agentId])) {
            $retired = $canceled
                ? new PlacementRecord($record->agentType, $record->agentIndex, null, PlacementState::Stopped, placementId: $record->placementId)
                : $record->withState(PlacementState::Unplaced);
            if (($basis->historicalRecords[$agentId] ?? null) === $record) {
                $basis->historicalRecords[$agentId] = $retired;
            }
            $this->registry->put($retired);
        }
    }

    /**
     * @param HostedPlacementBasis $basis Current term of the observing leader
     * @param string $agentId Address in the source picture
     * @param string $nodeId Author of the live fact
     * @param PeerPlacedAgentEntry $entry Exact local reservation and worker proof
     * @throws EventLoopException When adoption completes a restart or schedules a stop
     * @throws InvalidFormatException When an inherited cancellation cannot address completion
     * @throws RtActionsStateCollectionNullException When a restart reply cannot read the cluster registry
     * @throws RtCollectionNotReadableException When a restart reply cannot read the runtime roster
     * @throws PeerTransportException When a placement verdict cannot enter the peer session
     */
    private function applyHostedEntry(HostedPlacementBasis $basis, string $agentId, string $nodeId, PeerPlacedAgentEntry $entry): void
    {
        $order = $entry->placementId;
        if (($order !== null && $order->term > $this->leaderTerm) || !$this->ownsLocalPlacementAuthority()) {
            return;
        }
        $this->observePlacementId($order);
        $current = $this->registry->get($agentId);
        $known = $basis->orders[$agentId] ?? null;
        $localAdmission = $basis->localAdmissions[$agentId] ?? null;
        $matches = $current?->nodeId === $nodeId && ($order?->equals($current->placementId) ?? $current->placementId === null);
        if ($matches && $current->state->hostsAgent()) {
            $this->forgetCleanupStop($agentId, $nodeId);
        }
        $inherited = $current !== null && ($basis->inherited[$agentId] ?? null) === $current;
        $mayAdvance = $nodeId === $this->selfNodeId && $localAdmission?->equals($order)
            || ($inherited && ($order !== null ? $known?->precedes($order)
                : $current->placementId === null && !$this->hasExactHostedFact($basis, $current)));
        if ($current?->state === PlacementState::Refused && $current->nodeId === $nodeId && $nodeId !== $this->selfNodeId
            && ($matches || ($current->placementId === null && $order !== null
                && AgentRegistry::placement(Hilos::appClass()::AGENTS[$entry->agentType] ?? null) === AgentPlacement::POLICY))) {
            if (!$matches) {
                $current = new PlacementRecord($entry->agentType, $entry->agentIndex, $nodeId, PlacementState::Refused, placementId: $order);
                $this->registry->put($current);
            }
            $source = $basis->source($nodeId, $agentId);
            if ($source !== null && $this->hostedPlacement === $basis && $this->ownsLocalPlacementAuthority()
                && $this->registry->get($agentId) === $current && !isset($this->peerStops[$agentId])) {
                $this->revokePeerPlacement($entry->agentType, $entry->agentIndex, $nodeId,
                    sendRefusedStop: $this->hostedRefusalRoute?->__invoke($source), dependsOnRefusal: true);
            }
            return;
        }
        if ($current?->state === PlacementState::Stopped && $matches && ($basis->historicalRecords[$agentId] ?? null) === $current) {
            if (!isset($this->peerStops[$agentId]) && !$this->hasPendingLocalStop($agentId)) {
                $complete = $nodeId === $this->selfNodeId ? $this->localCancellationCompleted($agentId) : null;
                $this->revokeOnNode($current->agentType, $current->agentIndex, $nodeId, $complete);
            }
            return;
        }
        if ($current?->state === PlacementState::Stopped || $current?->state === PlacementState::Refused
            || ($current?->placementId !== null && ($current->state === PlacementState::Failed
                || ($current->state === PlacementState::Unplaced && $current->reason !== null)))) {
            $unmanagedRefusal = $current->state === PlacementState::Refused && $current->placementId === null && $order === null;
            if (($basis->historicalRecords[$agentId] ?? null) === $current && !$matches && !$unmanagedRefusal
                && !($current->nodeId === null && $current->state === PlacementState::Stopped && $current->placementId?->equals($order))) {
                return;
            }
            if (!$matches || !isset($this->peerStops[$agentId])) {
                if ($nodeId !== $this->selfNodeId) {
                    $this->stopStrayHostedEntry($nodeId, $entry);
                } elseif ($this->hosted[$agentId] ?? null) {
                    $this->revokeLocalPlacement($entry->agentType, $entry->agentIndex, $order);
                }
            }
            return;
        }
        if (isset($this->peerStops[$agentId])) {
            return;
        }
        if (!$matches && !$mayAdvance && ($known !== null || $current?->state->hostsAgent())) {
            if ($nodeId !== $this->selfNodeId && $current?->state->hostsAgent() && $current->nodeId !== $nodeId) {
                $this->stopStrayHostedEntry($nodeId, $entry);
            }
            return;
        }
        if (!$matches && $current !== null && !$inherited && $current->placementId !== null) {
            return;
        }

        $source = $basis->source($nodeId, $agentId);
        $rejoined = $matches && $source !== null && $this->isCoveredByHostedRejoin($source, $current);
        $restartRejoin = $rejoined && $this->isRestartAssignment($current) ? $this->restartsElsewhere[$agentId]['rejoin'] : null;
        $workerStarted = $entry->workerStarted || $restartRejoin?->workerStarted === true;
        $state = $workerStarted ? PlacementState::Started : ($entry->state ?? PlacementState::Placing);
        $record = new PlacementRecord(
            $entry->agentType, $entry->agentIndex, $nodeId, $state, placementId: $order, workerStarted: $workerStarted,
        );
        if ($rejoined) {
            unset($this->restoredPeerPlacements[$agentId][self::ROLLBACK_AWAITS_REPORT]);
            if ($restartRejoin !== null) {
                unset($this->pendingPeerPlacements[$agentId]);
                $this->restartsElsewhere[$agentId]['rejoin'] = null;
            }
        }
        if ($current?->sameAs($record)) {
            unset($basis->historicalRecords[$agentId]);
            if ($restartRejoin !== null && $workerStarted) {
                $this->finishRestartAssignment($current);
            }
            // A queued Started status can replace the inherited record before the same session returns.
            if (($rejoined || ($basis->inherited[$agentId] ?? null) === $current
                    || ($source !== null && !$this->canConfirmRollbackPlacement($current))) && $state === PlacementState::Started
                && $this->registry->get($agentId) === $current && $this->hostedPlacement === $basis && $basis->source($nodeId, $agentId) === $source
                && $this->hasLiveHostedPlacement($current)) {
                $this->answerPlacementAskers(
                    $agentId, PeerPlacementVerdictDTO::placed($entry->agentType, $entry->agentIndex, $nodeId), livePlacement: $current,
                );
            }
            return;
        }
        if ($nodeId !== $this->selfNodeId) {
            unset($basis->localAdmissions[$agentId]);
        }
        if ($inherited || !$matches || !isset($this->placementAttempts[$agentId]) || $nodeId !== $this->selfNodeId) {
            $basis->inherit($agentId, $record);
        }
        $this->registry->put($record);
        if ($state === PlacementState::Started && $this->hostedPlacement === $basis && $this->registry->get($agentId) === $record
            && ($nodeId === $this->selfNodeId || $basis->source($nodeId, $agentId) === $source && $this->hasExactHostedFact($basis, $record))) {
            $this->placementStarted($agentId, $nodeId);
            unset($this->lastPlacementRefusals[$agentId]);
            if ($record->workerStarted && $this->isRestartAssignment($record)) {
                $this->finishRestartAssignment($record);
            }
            if ($this->hostedPlacement === $basis && $this->registry->get($agentId) === $record && $this->hasLiveHostedPlacement($record)) {
                $this->answerPlacementAskers(
                    $agentId, PeerPlacementVerdictDTO::placed($record->agentType, $record->agentIndex, $nodeId), livePlacement: $record,
                );
            }
        }
    }

    /**
     * @param string $nodeId Different host whose copy is still present
     * @param PeerPlacedAgentEntry $entry Stray reservation to stop
     */
    private function stopStrayHostedEntry(string $nodeId, PeerPlacedAgentEntry $entry): void
    {
        $source = $this->hostedPlacement?->source($nodeId, $this->agentId($entry->agentType, $entry->agentIndex));
        if ($source !== null) {
            $this->sendStop($nodeId, $entry->agentType, $entry->agentIndex, $entry->placementId, $source);
        }
    }

    /**
     * @param PlacementRecord $record Assignment the report accounted for and the leader has retired
     * @param PlacementSelection $selection Expected basis left by the retirement
     * @throws EventLoopException When placement of the replacement cannot arm a deadline
     */
    private function replaceMissingPlacement(PlacementRecord $record, PlacementSelection $selection): void
    {
        if (!$this->isLeader || !$this->ownsPlacementSelection($selection)) {
            return;
        }
        $failure = null;
        try {
            $this->placeOnBestFitNode($record->agentType, $record->agentIndex, selection: $selection);
        } catch (PlacementRetryRegistrationException $registration) {
            if ($registration->selection->agentId !== $selection->agentId) {
                throw $registration;
            }
            if (!$this->ownsPlacementSelection($selection)
                || !$this->ownsRetryRegistration($registration->selection, $registration->timer)) {
                return;
            }
            if ($registration->attemptFailure instanceof EventLoopException) {
                throw $registration->attemptFailure;
            }
        } catch (EventLoopException $e) {
            throw $e;
        } catch (Throwable $e) {
            Logger::warning("Hosted reconciliation of '{$selection->agentId}' could not re-place: {$e->getMessage()}");
            $failure = $this->failedAttempt($record->agentType, $record->agentIndex, $e);
        }

        if (!$this->ownsPlacementSelection($selection)) {
            return;
        }
        $result = $selection->record;
        if ($selection->issued !== null) {
            if ($result !== null && $this->isWaiting($result)) {
                $this->answerPlacementDiagnosis($result);
            }
            return;
        }

        $failure = $selection->diagnosis ?? $failure;
        if ($failure !== null && ($result === null || $this->isWaiting($result))) {
            $this->degrade($record, $failure, $selection);
        }
    }

    /**
     * @param PeerNodeSession $source Source of a fresh complete hosted picture
     * @param PlacementRecord $record Reservation the picture may reconcile
     * @return bool Whether the order already existed on the departed session when this generation opened
     */
    private function isCoveredByHostedRejoin(PeerNodeSession $source, PlacementRecord $record): bool
    {
        $cutoff = $this->hostedStopSessions[$source->nodeId] ?? null;
        $order = $record->placementId;
        return $cutoff !== null && $cutoff->session->get() === $source && $cutoff->previousSession !== null
            && $source->announcedLeaves === 0 && $this->isCurrentPass($cutoff->generation) && $this->leaderTerm === $cutoff->term
            && ($order === null || $order->leaderNodeId !== $this->selfNodeId || $order->term !== $cutoff->term
                || $order->sequence <= $cutoff->placementSequence);
    }

    /**
     * @param PlacementRecord $record Reservation whose provenance matters to routing
     * @param bool $requireFact Whether a placement verdict needs an exact hosted fact after departure
     * @return bool Whether a registry reader can use it as an address or worker proof
     */
    private function hasLiveHostedPlacement(PlacementRecord $record, bool $requireFact = false): bool
    {
        $agentId = $record->agentId();
        $basis = $this->hostedPlacement;
        $host = $record->nodeId;
        if ($basis !== null && $host === $this->selfNodeId
            && ($this->hasPendingLocalStop($agentId) || isset($this->hostedStops[$agentId]))) {
            return false;
        }
        if ($basis === null || (!$requireFact && ($basis->inherited[$agentId] ?? null) !== $record)) {
            return true;
        }
        if ($host === $this->selfNodeId) {
            $own = $this->hostedFacts[$agentId]->record ?? null;
            return $own !== null && ($own->placementId?->equals($record->placementId) ?? $record->placementId === null)
                && $own->state === $record->state && $own->workerStarted === $record->workerStarted;
        }
        $entry = isset($this->offlineDepartures[$host]) ? null : $basis->entry($agentId, $host);
        return $entry !== null && ($entry->placementId?->equals($record->placementId) ?? $record->placementId === null)
            && ($entry->workerStarted ? PlacementState::Started : ($entry->state ?? PlacementState::Placing)) === $record->state
            && $entry->workerStarted === $record->workerStarted;
    }

    /**
     * @param ?class-string<AbstractAgent> $workerClass Worker class of the registry entry, when it names one
     * @return bool Whether the class claims any write to a DB or RT collection, whatever its width
     */
    private function writesCollections(?string $workerClass): bool
    {
        return $workerClass !== null && (OwnershipDeclaration::dbCollectionsOf($workerClass) !== []
            || OwnershipDeclaration::dbRowCollectionsOf($workerClass) !== []
            || OwnershipDeclaration::dbSetCollectionsOf($workerClass) !== []
            || OwnershipDeclaration::rtCollectionsOf($workerClass) !== []
            || OwnershipDeclaration::rtRowCollectionsOf($workerClass) !== []
            || OwnershipDeclaration::rtSetCollectionsOf($workerClass) !== []);
    }

    /**
     * Without a hosted basis {@see self::hasLiveHostedPlacement()} trusts the record alone, which is
     * no confirmation from the host. Neither is a picture the host has already corrected: its later
     * fact may be waiting on the session behind other frames.
     *
     * @param string $agentId Address a planned move would release
     * @param ?bool $awaitsCleanup Result of the built-in drain's cleanup check, absent for the ordinary path
     * @return bool Whether this leader's record is a running copy its host confirms, with nothing unfinished around it
     */
    private function hasConfirmedState(string $agentId, ?bool $awaitsCleanup = null): bool
    {
        $basis = $this->hostedPlacement;
        if ($basis === null || !$this->ownsLocalPlacementAuthority()) {
            return false;
        }
        $record = $this->registry->get($agentId);

        return $record?->state === PlacementState::Started && $record->workerStarted
            && $this->hasLiveHostedPlacement($record, requireFact: true)
            && $basis->source($record->nodeId, $agentId)?->holdsHostedFact($agentId) !== true
            && !$this->hasUnfinishedOperation($basis, $agentId, $awaitsCleanup);
    }

    /**
     * Reads only marks that end with their operation. A rollback memory, a demand kept for a stop
     * already over, the last received Stop or a replay still held weakly can outlive it and would
     * keep the address closed for good; while their operation runs, the record itself is not a
     * confirmed running copy.
     *
     * @param HostedPlacementBasis $basis Current term's hosted evidence
     * @param string $agentId Address being judged
     * @param ?bool $awaitsCleanup Result of the built-in drain's cleanup check, absent for the ordinary path
     * @return bool Whether a move, restart, stop, failover or unapplied evidence still concerns it
     */
    private function hasUnfinishedOperation(HostedPlacementBasis $basis, string $agentId, ?bool $awaitsCleanup = null): bool
    {
        return isset($this->restartsElsewhere[$agentId]) || isset($this->restartsInPlace[$agentId])
            || isset($this->forwardedRestarts[$agentId]) || isset($this->peerStops[$agentId]) || isset($this->failoverDeadlines[$agentId])
            || $this->hasPendingLocalStop($agentId) || isset($this->hostedStops[$agentId])
            || $this->hostedRecoveryHolds($basis, $agentId) || $basis->isWaiting($agentId) || isset($basis->ready[$agentId])
            || ($awaitsCleanup ?? $this->awaitsStrayCopy($basis, $agentId));
    }

    /**
     * A cleanup Stop is forgotten only when its address is visited again, and nothing visits it when
     * the host left with the stray copy and came back without one. So the host's evidence answers here.
     *
     * @param HostedPlacementBasis $basis Current term's hosted evidence
     * @param string $agentId Address with a copy running in its own place
     * @return bool Whether a host told to stop another copy may still run it
     */
    private function awaitsStrayCopy(HostedPlacementBasis $basis, string $agentId): bool
    {
        foreach ($this->cleanupStops[$agentId] ?? [] as $nodeId => $stop) {
            if ($this->strayCopyHolds($basis, $agentId, (string)$nodeId, $stop)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param HostedPlacementBasis $basis Current holder evidence
     * @param string $agentId Address held while cleaning up another copy
     * @param string $nodeId Host to which this exact cleanup was sent
     * @param HostedCleanupStop $stop Exact cleanup duty
     * @return bool Whether the host can still be running the order named in the cleanup
     */
    private function strayCopyHolds(HostedPlacementBasis $basis, string $agentId, string $nodeId, HostedCleanupStop $stop): bool
    {
        if (isset($this->offlineDepartures[$nodeId])) {
            // Past the departure grace the isolated host has fenced its placed work.
            return isset($this->timers[PlacementDuty::HostedDeparture->value][$nodeId]);
        }
        $entry = $basis->entry($agentId, $nodeId);
        return $basis->picture($nodeId, $agentId) === null || ($entry !== null && $stop->matches($entry->placementId));
    }

    /**
     * @param PlacementSelection $selection Demand, authority and exact registry basis
     * @param ?list<string> $fixedRequirements Immutable metadata already read for this admission check
     * @return bool Whether an address is held, or this selection lost its right to issue
     * @throws EventLoopException When rechecking the operation restores a departure deadline
     */
    private function hostedPlacementHolds(PlacementSelection $selection, ?array $fixedRequirements = null): bool
    {
        $agentId = $selection->agentId;
        if ($this->returnsPlannedMove($agentId) && $this->restartsElsewhere[$agentId]['intent'] !== $selection->restart) {
            // A planned move that failed puts the agent back itself: nothing else is placed at its address meanwhile.
            return true;
        }
        if ($this->hostedAgentsTopic === null) {
            return false;
        }
        $basis = $this->hostedPlacement;
        if ($basis === null || !$this->ownsLocalPlacementAuthority() || !$this->continuesPlacementSelection($selection)
            || ($selection->hostedDemand !== null && !($selection->hostedDemand)())) {
            return true;
        }

        $agentId = $selection->agentId;
        $localAdmission = isset($basis->localAdmissions[$agentId]);
        $nodes = [];
        $held = $this->buildingHostedPlacement || $this->hostedRecoveryHolds($basis, $agentId)
            || (!$basis->rosterKnown && !$localAdmission)
            || $this->hasPendingLocalStop($agentId) || isset($this->hostedStops[$agentId]);
        $own = $this->hostedFacts[$agentId]->record ?? null;
        if ($own !== null && $selection->issued !== $own && $selection->record !== $own
            && !($selection->record?->nodeId === $this->selfNodeId && $this->hasLiveHostedPlacement($selection->record))) {
            $held = true;
        }
        if ($this->usesDrainHostedProof($selection)) {
            $proof = $this->drainHostedProof($basis, $selection);
            $old = $proof->inherited;
            $held = $held || isset($basis->drainReadyCleanups[$agentId]) || ($this->peerStops[$agentId] ?? null)?->matches($selection->record)
                || ($old !== null && $selection->record === $old && !$this->hasLiveHostedPlacement($old)
                    && !isset($this->offlineDepartures[$old->nodeId]) && isset($basis->ready[$agentId]));
            if (!$held && $proof->isClear()) {
                return false;
            }
            $this->holdDrainHostedAdmission($basis, $selection, $proof, $held);
            return true;
        }
        $addressSources = $basis->sources($agentId);
        $possibleHosts = $localAdmission
            ? $addressSources + $basis->pendingSources($agentId)
            : $basis->possibleHosts + $addressSources;
        $old = $basis->inherited[$agentId] ?? null;
        if ($old?->nodeId !== null && $old->nodeId !== $this->selfNodeId) {
            $possibleHosts[$old->nodeId] = true;
        }
        // A newly received absence first retires the imported reservation in the addressed pass.
        // Expired isolation owns its continuation separately in Failover.
        if ($old !== null && $selection->record === $old && !$this->hasLiveHostedPlacement($old)
            && !isset($this->offlineDepartures[$old->nodeId]) && isset($basis->ready[$agentId])) {
            $held = true;
        }
        foreach ($possibleHosts as $nodeId => $possible) {
            $blocked = $this->hostedHolderBlocks($basis, $selection, (string)$nodeId, $localAdmission, $fixedRequirements);
            if ($blocked === null) {
                // The daemon factory is a project port. Read the authority and evidence again after it returns.
                return $this->hostedPlacementHolds($selection, $this->fixedHostedRequirements($agentId));
            }
            if ($blocked) {
                $nodes[$nodeId] = true;
            }
        }
        if (isset($this->peerStops[$agentId]) && $this->peerStops[$agentId]->matches($selection->record)) {
            $held = true;
        }
        if (!$held && $nodes === []) {
            return false;
        }
        $move = $this->plannedMoveWithoutOrder($agentId);
        if ($move !== null && $move !== $selection->restart && $basis->isWaiting($agentId)) {
            // The one wait of this address is the move's: it starts the agent, and that copy answers whoever asked.
            return true;
        }
        if ($selection->resumeHostedPlacement !== null) {
            $basis->wait($agentId, $nodes, $selection->resumeHostedPlacement);
            if ($this->buildingHostedPlacement) {
                $basis->queueReadyAddress($agentId);
            }
        }
        return true;
    }

    /**
     * @param PlacementSelection $selection Demand at the placement admission boundary
     * @return bool Whether the exact drain continuation uses the built-in policy
     */
    private function usesDrainHostedProof(PlacementSelection $selection): bool
    {
        return $selection->restart?->drain !== null && $this->policy instanceof BestFitPlacementPolicy;
    }

    /**
     * @param HostedPlacementBasis $basis Owner of the current hosted picture
     * @param PlacementSelection $selection Exact continuation against that picture
     * @return DrainHostedProof The pending evidence with changes to the selection marked for recheck
     */
    private function drainHostedProof(HostedPlacementBasis $basis, PlacementSelection $selection): DrainHostedProof
    {
        $id = $selection->agentId;
        $local = isset($basis->localAdmissions[$id]);
        $proof = $selection->drainHostedProof;
        if ($proof === null || $proof->localAdmission !== $local) {
            $proof = $selection->drainHostedProof = $basis->beginDrainProof($id, $local);
        }
        $record = $selection->record === $selection->issued ? $selection->previousHostedRecord : $selection->record;
        $previous = $selection->previousHostedRecord;
        $old = $basis->inherited[$id] ?? null;
        $historical = $basis->historicalRecords[$id] ?? null;
        foreach ([[$proof->record, $record], [$proof->previous, $previous], [$proof->inherited, $old], [$proof->historical, $historical]]
            as [$before, $after]) {
            if ($before !== $after) {
                foreach ([$before?->nodeId, $after?->nodeId] as $node) {
                    if ($node !== null && $node !== $this->selfNodeId) {
                        $proof->dirty[$node] = true;
                    }
                }
            }
        }
        $target = $selection->drainHostedTarget;
        if ($proof->target !== $target) {
            foreach ([$proof->target, $target] as $node) {
                if ($node !== null && $node !== $this->selfNodeId) {
                    $proof->dirty[$node] = true;
                }
            }
        }
        $proof->record = $record;
        $proof->previous = $previous;
        $proof->inherited = $old;
        $proof->historical = $historical;
        $proof->target = $target;
        return $proof;
    }

    /**
     * @param HostedPlacementBasis $basis Owner of this drain's evidence
     * @param PlacementSelection $selection Exact continuation waiting at the gate
     * @param DrainHostedProof $proof Current holder check
     * @param bool $held Whether a local or addressed operation still holds the address
     */
    private function holdDrainHostedAdmission(
        HostedPlacementBasis $basis, PlacementSelection $selection, DrainHostedProof $proof, bool $held,
    ): void {
        $id = $selection->agentId;
        if ($selection->resumeHostedPlacement === null) {
            return;
        }
        $node = $proof->blocked;
        if ($node === null && !$held) {
            $this->queueDrainHostedAdmission($basis, $selection);
        } else {
            $basis->parkDrainProof($proof);
            $basis->wait($id, $node === null ? [] : [$node => true], function () use ($basis, $selection): void {
                $this->queueDrainHostedAdmission($basis, $selection);
            }, $selection);
        }
    }

    /**
     * @param HostedPlacementBasis $basis Owner of the hosted wait and ready queue
     * @param PlacementSelection $selection Continuation to run in the next drain portion
     */
    private function queueDrainHostedAdmission(HostedPlacementBasis $basis, PlacementSelection $selection): void
    {
        $id = $selection->agentId;
        if ($this->hostedPlacement !== $basis || !$this->restartStillNeedsAssignment($selection)) {
            return;
        }
        $basis->drainAdmissions[$id] = $selection;
        $basis->wait($id, [], function () use ($basis, $selection): void {
            $this->queueDrainHostedAdmission($basis, $selection);
        }, $selection);
        $this->wakeDrain();
    }

    /**
     * @param HostedPlacementBasis $basis Current hosted evidence
     * @param int $budget Steps left in the drain portion
     * @param Closure(): bool $bound Whether the drain may continue in this pass
     * @return int Steps left for the other drain duties
     * @throws EventLoopException When the resumed placement cannot register its deadline
     */
    private function advanceDrainHostedAdmissions(HostedPlacementBasis $basis, int $budget, Closure $bound): int
    {
        foreach (array_slice($basis->drainAdmissions, 0, $budget, true) as $id => $selection) {
            if ($budget <= 0 || !$bound() || $this->hostedPlacement !== $basis) {
                break;
            }
            if (($basis->drainAdmissions[$id] ?? null) !== $selection) {
                continue;
            }
            unset($basis->drainAdmissions[$id]);
            --$budget;
            if (isset($basis->drainReadyCleanups[$id])) {
                $basis->drainAdmissions[$id] = $selection;
                continue;
            }
            if ($this->plannedMoveWithoutOrder((string)$id) !== $selection->restart || !$this->continuesPlacementSelection($selection)) {
                // Let the move's own resume entry settle a superseded selection.
                $this->resumeDrainHostedAdmission($basis, $selection);
                $selection->drainHostedProof = null;
                continue;
            }
            $proof = $this->drainHostedProof($basis, $selection);
            $basis->resumeDrainProof($proof);
            if ($proof->blocked !== null) {
                $proof->dirty[$proof->blocked] = true;
                $proof->blocked = null;
            }
            $this->advanceDrainHostedProof($basis, $selection, $proof, $budget, $bound);
            if (!$bound() || $this->hostedPlacement !== $basis || ($proof->blocked === null && !$proof->isClear())) {
                $this->queueDrainHostedAdmission($basis, $selection);
                continue;
            }
            $this->resumeDrainHostedAdmission($basis, $selection);
        }
        return $budget;
    }

    /**
     * @param HostedPlacementBasis $basis Current hosted wait owner
     * @param PlacementSelection $selection Exact placement duty about to re-enter its original placement path
     * @throws EventLoopException When resuming the selected placement cannot register its deadline
     */
    private function resumeDrainHostedAdmission(HostedPlacementBasis $basis, PlacementSelection $selection): void
    {
        if (isset($basis->drainAdmissions[$selection->agentId])) {
            return;
        }
        $basis->takeDemand($selection->agentId, $selection);
        try {
            $selection->resumeHostedPlacement?->__invoke();
        } catch (PlacementRetryRegistrationException $failure) {
            $this->answerRetryRegistrationFailure($selection->agentId, $failure);
        } catch (EventLoopException $failure) {
            $this->queueDrainHostedAdmission($basis, $selection);
            throw $failure;
        } catch (Throwable $failure) {
            Logger::warning("Held placement of '{$selection->agentId}' failed: {$failure->getMessage()}");
        }
    }

    /**
     * @param HostedPlacementBasis $basis Current holder inventory and change journal
     * @param PlacementSelection $selection Exact demand its facts answer
     * @param DrainHostedProof $proof Current cursor and work owed ahead of it
     * @param int $budget Steps left in the drain portion
     * @param Closure(): bool $bound Whether this pass still owns its binding
     */
    private function advanceDrainHostedProof(
        HostedPlacementBasis $basis, PlacementSelection $selection, DrainHostedProof $proof, int &$budget, Closure $bound,
    ): void {
        while ($budget > 0 && $bound() && $this->hostedPlacement === $basis) {
            --$budget;
            $node = $proof->nextHost();
            if ($node !== null && $this->drainHolderBlocks($basis, $proof, $selection, (string)$node)) {
                $proof->blocked = $node;
                return;
            }
            if ($proof->isClear()) {
                return;
            }
        }
    }

    /**
     * @param HostedPlacementBasis $basis Owner of the current hosted evidence
     * @param DrainHostedProof $proof Admission context against which a holder is checked
     * @param PlacementSelection $selection Exact selection including any accepted departure
     * @param string $nodeId One possible holder from the live inventory or its changes
     * @return bool Whether this node can still hold a former copy of the address
     */
    private function drainHolderBlocks(
        HostedPlacementBasis $basis, DrainHostedProof $proof, PlacementSelection $selection, string $nodeId,
    ): bool {
        $id = $selection->agentId;
        $source = $basis->hasSource($id, $nodeId);
        $old = $proof->inherited;
        if ($nodeId === $this->selfNodeId || (!$source && $old?->nodeId !== $nodeId
            && ($proof->localAdmission ? !$basis->hasPendingSource($id, $nodeId) : !isset($basis->possibleHosts[$nodeId])))) {
            return false;
        }
        $blocked = $this->hostedHolderBlocks($basis, $selection, $nodeId, $proof->localAdmission, $proof->requirements, $proof);
        if ($blocked === null) {
            $proof->requirements = $this->fixedHostedRequirements($id);
            // The project port can publish new evidence or replace the selection on the same stack.
            $proof->dirty[$nodeId] = true;
        }
        return $blocked === true;
    }

    /**
     * @param HostedPlacementBasis $basis Owner of the current hosted evidence
     * @param PlacementSelection $selection Demand that must exclude this holder
     * @param string $nodeId One possible holder of the address
     * @param bool $localAdmission Whether the address already excluded silent peers
     * @param ?list<string> $requirements Fixed requirements already read from the project port
     * @param ?DrainHostedProof $proof Bounded admission, including the target before its provisional order exists
     * @return ?bool Whether the node blocks admission, absent while fixed requirements still need to be read
     */
    private function hostedHolderBlocks(
        HostedPlacementBasis $basis, PlacementSelection $selection, string $nodeId, bool $localAdmission,
        ?array $requirements, ?DrainHostedProof $proof = null,
    ): ?bool {
        $id = $selection->agentId;
        $old = $basis->inherited[$id] ?? null;
        $departure = $this->offlineDepartures[$nodeId] ?? null;
        if ($departure !== null) {
            return !($selection->failover?->nodeId === $nodeId && $selection->failover->departure === $departure)
                && (isset($this->timers[PlacementDuty::HostedDeparture->value][$nodeId])
                    || ($old?->nodeId === $nodeId && isset($this->failoverDeadlines[$id]) && $selection->failover === null));
        }
        $record = $selection->record;
        $previous = $selection->previousHostedRecord;
        if ($record === $selection->issued && ($proof !== null || $previous?->nodeId === $record?->nodeId)) {
            $record = $previous;
        }
        if ($basis->picture($nodeId, $id) !== null) {
            $entry = $basis->entry($id, $nodeId);
            return $entry !== null && !($record?->nodeId === $nodeId
                && ($entry->placementId?->equals($record->placementId) ?? $record->placementId === null)
                && $this->hasLiveHostedPlacement($record));
        }
        if ($localAdmission || $basis->hasSource($id, $nodeId) || $old?->nodeId === $nodeId || $record?->nodeId === $nodeId
            || $previous?->nodeId === $nodeId || ($basis->historicalRecords[$id]->nodeId ?? null) === $nodeId || $proof?->target === $nodeId
            || $basis->hasPendingAddressEvidence($nodeId, $id) || $this->hostedPlacementIdentity === null
            || !$this->executor instanceof PlacementCapabilityRequirements) {
            return true;
        }
        if ($requirements === null) {
            return null;
        }
        $identity = $requirements === [] ? null : ($this->hostedPlacementIdentity)($nodeId, $id);
        if ($identity !== null && array_diff($requirements, $identity->capabilities) !== []) {
            return false;
        }
        return true;
    }

    /**
     * @param string $agentId Address whose silent holders may be excluded by fixed capability requirements
     * @return list<string> Immutable requirements from the project's agent declaration
     */
    private function fixedHostedRequirements(string $agentId): array
    {
        $address = AgentId::fromId($agentId);
        return $this->executor instanceof PlacementCapabilityRequirements && $this->agentId($address->type, $address->index) === $agentId
            ? $this->executor->fixedRequiredCapabilities($address->type, $address->index) : [];
    }

    /**
     * @param float $now Guarded placement time
     * @param bool $native Whether only addresses with due native timers may advance
     * @throws EventLoopException When a resumed placement cannot register its deadline
     * @throws InvalidFormatException When an inherited cancellation cannot address completion
     * @throws RtActionsStateCollectionNullException When a restart reply cannot read the cluster registry
     * @throws RtCollectionNotReadableException When a restart reply cannot read the runtime roster
     * @throws PeerTransportException When a placement verdict cannot enter the peer session
     */
    private function advanceHostedPlacement(float $now, bool $native): void
    {
        $basis = $this->hostedPlacement;
        if ($basis === null || $this->buildingHostedPlacement) {
            return;
        }
        $generation = $this->authorityGeneration;
        $binding = $this->bindingGeneration;
        $this->advanceHostedRecovery($basis, $now);
        if ($this->hostedPlacement !== $basis || !$this->isCurrentPass($generation, $binding)) {
            return;
        }
        $this->advanceHostedSnapshots($basis, $generation, $binding);
        if ($this->hostedPlacement !== $basis || !$this->isCurrentPass($generation, $binding)) {
            return;
        }
        $nodes = $native ? $this->consumeReadyTimers(PlacementDuty::HostedDeparture)
            : array_keys($this->timers[PlacementDuty::HostedDeparture->value] ?? []);
        foreach ($nodes as $nodeId) {
            if ($this->hostedPlacement !== $basis) {
                return;
            }
            $timer = $this->timers[PlacementDuty::HostedDeparture->value][$nodeId] ?? null;
            if ($timer !== null && $now >= $timer->at) {
                $this->cancelTimer(PlacementDuty::HostedDeparture, (string)$nodeId);
                $basis->wakeNode((string)$nodeId);
            }
        }
        $basis->advanceWakes(self::SCHEDULING_PORTION_SIZE);
        $readyCount = min($basis->ordinaryReadyCount(), self::SCHEDULING_PORTION_SIZE);
        for ($i = 0; $i < $readyCount; ++$i) {
            if ($this->hostedPlacement !== $basis || !$this->isCurrentPass($generation, $binding)) {
                return;
            }
            $agentId = $basis->takeOrdinaryReady();
            if ($agentId === null) {
                break;
            }
            if (!$this->defersDrainReadyCleanup($basis, $agentId)) {
                $this->deliverHostedReadyAddress($basis, $agentId, $generation, $binding);
            }
        }
    }

    /**
     * @param HostedPlacementBasis $basis Current term collecting addressed wakes
     * @param string $agentId Address with new facts to apply
     * @return bool Whether the exact drain still needs a portion of cleanup reconciliation before applying the facts
     */
    private function defersDrainReadyCleanup(HostedPlacementBasis $basis, string $agentId): bool
    {
        $owner = $this->drainCleanupOwner($agentId);
        if ($owner === null) {
            return false;
        }
        $proof = $basis->beginDrainCleanup($agentId, ready: true);
        if ($proof === null) {
            return false;
        }
        $basis->deferReadyAddress($agentId, $owner, $proof);
        $this->wakeDrain();
        return true;
    }

    /**
     * @param string $agentId Address whose ready fact may still owe a cleanup check
     * @return PlacementRestartIntent|NodeDrainEntry|null Exact current drain owner of that address
     */
    private function drainCleanupOwner(string $agentId): PlacementRestartIntent|NodeDrainEntry|null
    {
        if (!isset($this->cleanupStops[$agentId]) || !$this->policy instanceof BestFitPlacementPolicy) {
            return null;
        }
        $intent = $this->restartsElsewhere[$agentId]['intent'] ?? null;
        if ($intent?->drain !== null) {
            return $intent;
        }
        $record = $this->registry->get($agentId);
        return $record?->state->hostsAgent() ? $this->drains?->cleanupEntry($record) : null;
    }

    /**
     * @param HostedPlacementBasis $basis Current term's addressed cleanup work
     * @param int $budget Steps left for applying drain wakes
     * @param int $generation Current placement authority
     * @param int $binding Current event-loop binding
     * @param Closure(): bool $bound Whether the guarded pass still owns its binding
     * @return int Steps left in the reserved drain portion
     * @throws EventLoopException When the addressed wake cannot be delivered against the current event loop
     */
    private function advanceDrainReadyCleanups(HostedPlacementBasis $basis, int $budget, int $generation, int $binding, Closure $bound): int
    {
        foreach (array_slice($basis->drainReadyCleanups, 0, $budget, true) as $agentId => $work) {
            if ($budget <= 0 || !$bound()) {
                break;
            }
            if (($basis->drainReadyCleanups[$agentId] ?? null) !== $work) {
                continue;
            }
            unset($basis->drainReadyCleanups[$agentId]);
            --$budget;
            [$owner, $proof] = $work;
            if ($this->drainCleanupOwner((string)$agentId) !== $owner) {
                $basis->returnReadyAddress((string)$agentId);
                continue;
            }
            while ($budget > 0 && !$proof->isClear() && isset($this->cleanupStops[$agentId])) {
                --$budget;
                $nodeId = $proof->nextHost();
                $stop = $nodeId === null ? null : ($this->cleanupStops[$agentId][$nodeId] ?? null);
                if ($stop !== null) {
                    $this->reconcileCleanup($basis, (string)$agentId, $nodeId, $stop);
                }
            }
            if ($proof->isClear() || !isset($this->cleanupStops[$agentId])) {
                $this->deliverHostedReadyAddress($basis, (string)$agentId, $generation, $binding, cleanupsChecked: true);
            } else {
                $basis->drainReadyCleanups[$agentId] = $work;
            }
        }
        return $budget;
    }

    /**
     * @param HostedPlacementBasis $basis Owner of the addressed wake
     * @param string $agentId Address receiving current facts or a resumed demand
     * @param int $generation Current placement authority
     * @param int $binding Current event-loop binding
     * @param bool $cleanupsChecked Whether prior cleanup records already received their bounded turn
     * @throws EventLoopException When a resumed placement cannot register its deadline
     */
    private function deliverHostedReadyAddress(
        HostedPlacementBasis $basis, string $agentId, int $generation, int $binding, bool $cleanupsChecked = false,
    ): void {
        $basis->takeReadyAddress($agentId);
        if ($this->hostedRecoveryHolds($basis, $agentId)) {
            return;
        }
        $this->placementViewRoutesDirty = $this->placementViewTopic !== null;
        $this->applyHostedAddress($basis, $agentId, $cleanupsChecked);
        $this->drains?->changed($agentId);
        if ($this->hostedPlacement !== $basis || !$this->isCurrentPass($generation, $binding) || $this->hostedRecoveryHolds($basis, $agentId)) {
            return;
        }
        try {
            $basis->takeDemand($agentId)?->__invoke();
        } catch (PlacementRetryRegistrationException $failure) {
            $this->answerRetryRegistrationFailure($agentId, $failure);
        } catch (EventLoopException $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            Logger::warning("Held placement of '{$agentId}' failed: {$failure->getMessage()}");
        }
    }

    /**
     * @param HostedPlacementBasis $basis Owner of the cleanup's latest usable picture
     * @param string $agentId Address whose copy the cleanup names
     * @param string $nodeId Former holder of the copy
     * @param HostedCleanupStop $stop Exact cleanup being reconciled
     */
    private function reconcileCleanup(HostedPlacementBasis $basis, string $agentId, string $nodeId, HostedCleanupStop $stop): void
    {
        if ($basis->picture($nodeId, $agentId) !== null) {
            $entry = $basis->entry($agentId, $nodeId);
            if ($entry === null || !$stop->matches($entry->placementId)) {
                $this->forgetCleanupStop($agentId, $nodeId);
            }
        }
    }

    /**
     * @param HostedPlacementBasis $basis Current term
     * @param string $agentId Address whose admission must follow its available historical decision
     * @return bool Whether that decision still has to be applied
     */
    private function hostedRecoveryHolds(HostedPlacementBasis $basis, string $agentId): bool
    {
        return $basis->recoveryWork !== null && !isset($basis->recoveryChecked[$agentId])
            && ($basis->recovery?->record($agentId) !== null || isset($basis->historicalRecords[$agentId]));
    }

    /**
     * @param PendingPeerPlacement $submission Order waiting to enter its numbered peer session
     * @param PlacementSelection $selection Original demand and exact placement basis
     * @param ?DrainPlacementFit $fit Fit found before reserving this address
     * @param int $admissionRevision Target reservation revision including the pending order itself
     * @return bool Whether that order can still take its place in the session
     * @throws EventLoopException When this turn must restore a renewed failover deadline
     */
    private function admitHostedPlace(
        PendingPeerPlacement $submission, PlacementSelection $selection, ?DrainPlacementFit $fit, int $admissionRevision,
    ): bool {
        if (!$this->isPendingPeerOrder($submission) || $selection->restart?->drain?->mayContinue() === false) {
            return false;
        }
        if (($fit !== null && !$this->drainFitAllowsAdmission($fit, $admissionRevision)) || $this->hostedPlacementHolds($selection)) {
            $this->withdrawUnadmittedHostedPlace($submission, $selection);
            return false;
        }
        if (!$this->isPendingPeerOrder($submission)) {
            return false;
        }
        $submission->admitted = true;
        if ($fit !== null) {
            $selection->resumeHostedPlacement = null;
        }
        $selection->drainHostedProof = null;
        $selection->restoreFailover = null;
        $selection->failover = null;
        unset($this->hostedPlacement->localAdmissions[$selection->agentId], $this->hostedPlacement->historicalRecords[$selection->agentId]);
        $this->retireNamedHostedDemand($selection);
        return true;
    }

    /**
     * The order of a planned move leaves the move without one, and whatever took the order back may have left no
     * wait or somebody else's. So the move takes the one wait of the address, stays in the registry as waiting
     * for a node, and looks at the address again on the next pass.
     *
     * @param PendingPeerPlacement $submission Provisional reservation that never entered the session
     * @param PlacementSelection $selection Selection to rebind to the previous reservation
     */
    private function withdrawUnadmittedHostedPlace(PendingPeerPlacement $submission, PlacementSelection $selection): void
    {
        if ($this->isPendingPeerOrder($submission)) {
            $basis = $this->hostedPlacement;
            $recovering = $basis !== null && $this->hostedRecoveryHolds($basis, $selection->agentId);
            unset($this->pendingPeerPlacements[$selection->agentId]);
            if ($recovering && ($this->placementAttempts[$selection->agentId] ?? null) === $submission->attempt) {
                unset($this->placementAttempts[$selection->agentId]);
                $selection->attempt = null;
            }
            $this->restoreHostedAdmission($selection, $submission->order, $selection->previousHostedRecord);
            $record = $selection->previousHostedRecord;
            if ($record?->state->hostsAgent() && ($basis?->historicalRecords[$selection->agentId] ?? null) === $record) {
                $basis->inherit($selection->agentId, $record);
            }
            $intent = $selection->restart;
            $intent?->drain?->withdrawn($submission->order);
            if ($basis !== null && $intent?->ended !== null && $this->plannedMoveWithoutOrder($selection->agentId) === $intent) {
                $order = $submission->order;
                $this->recordHeldMove($order->agentType, $order->agentIndex, $selection);
                $resume = $intent->drain !== null ? $selection->resumeHostedPlacement : null;
                if ($resume !== null && $this->usesDrainHostedProof($selection)) {
                    $basis->takeDemand($selection->agentId);
                    $this->queueDrainHostedAdmission($basis, $selection);
                } else {
                    $basis->wait($selection->agentId, [],
                        $resume ?? fn () => $this->continuePlannedMove($order->agentType, $order->agentIndex, $intent));
                    $basis->queueReadyAddress($selection->agentId);
                }
            }
        }
    }

    /** @param PlacementSelection $selection Named intent whose turn is finished, unless it is waiting for new evidence */
    private function retireNamedHostedDemand(PlacementSelection $selection): void
    {
        $agentId = $selection->agentId;
        $basis = $this->hostedPlacement;
        if (($basis?->named[$agentId] ?? null) === $selection && !$basis->isWaiting($agentId)) {
            unset($basis->named[$agentId]);
        }
    }

    /**
     * @param PlacementSelection $selection Selection that installed an order but could not submit it
     * @param PlacementRecord $order Exact unissued order
     * @param ?PlacementRecord $previous Reservation before attempting to issue
     */
    private function restoreHostedAdmission(PlacementSelection $selection, PlacementRecord $order, ?PlacementRecord $previous): void
    {
        $agentId = $selection->agentId;
        $basis = $this->hostedPlacement;
        if (($basis?->orders[$agentId] ?? null) === $order->placementId) {
            unset($basis->orders[$agentId]);
            if ($selection->previousHostedOrder !== null) {
                $basis->orders[$agentId] = $selection->previousHostedOrder;
            }
        }
        $selection->record = $previous;
        $selection->issued = null;
        $this->registry->restoreUnadmittedOrder($order, $previous);
    }

    /**
     * @param PlacementRecord $record Local reservation or worker proof
     * @param ?Closure(Closure): void $afterWrites Schedules a worker's proof after its writes have been handed on
     * @param ?AgentDaemonInterface $execution Exact roster execution confirmed by the worker
     * @param ?string $keptPageMirrorGeneration Original generation when KEEP continued on its IPC
     */
    private function publishHostedRecord(
        PlacementRecord $record,
        ?Closure $afterWrites = null,
        ?AgentDaemonInterface $execution = null,
        ?string $keptPageMirrorGeneration = null,
    ): void {
        unset($this->isolatedHostedFacts[$record->agentId()]);
        $this->drainSource?->observe($record);
        $generation = $execution !== null && $record->workerStarted && $record->placementId !== null
            ? $keptPageMirrorGeneration ?? RandomHelper::hex(self::PAGE_MIRROR_GENERATION_BYTES) : null;
        $fact = new HostedAgentFact($record, $generation);
        if ($execution !== null && $generation !== null) {
            // KEEP may need the execution's proof before its deferred publication or after Placing supersedes it.
            $this->executionMirrorProofs[$execution] = $fact->entry;
        }
        if ($afterWrites !== null) {
            $leader = $this->placingLeaderId;
            $term = $this->placingAuthorityTerm;
            $afterWrites(fn () => $this->commitHostedFact($fact,
                canWaitForAuthority: $leader !== null && $leader === $this->placingLeaderId && $term === $this->placingAuthorityTerm));
            return;
        }
        $this->commitHostedFact($fact);
    }

    /**
     * @param HostedAgentFact $fact Exact record and entry held together through the write barrier
     * @param bool $canWaitForAuthority Whether this follower still answers to the original placing authority
     */
    private function commitHostedFact(HostedAgentFact $fact, bool $canWaitForAuthority = false): void
    {
        $record = $fact->record;
        $agentId = $record->agentId();
        if (($this->hosted[$agentId] ?? null) !== $record || ($this->hostedFacts[$agentId] ?? null) === $fact) {
            return;
        }
        if ($fact->entry->pageMirrorGeneration !== null && $record->placementId !== null
            && !$this->isLocalPlacementCurrent($agentId, $record->placementId)) {
            if ($canWaitForAuthority && $this->selfFenceDeadline !== null
                && $this->ownsLocalPlacementOrder($agentId, $record->placementId, allowIsolation: true)) {
                $this->isolatedHostedFacts[$agentId] = $fact;
            }
            return;
        }
        $this->hostedFacts[$agentId] = $fact;
        $this->localDrainPublished->put($agentId);
        $this->drainSource?->observe($record);
        $this->publishHostedChange($fact->entry);
        if (($this->hostedFacts[$agentId] ?? null) === $fact) {
            $this->pageMirrorWake?->__invoke($agentId, null);
            $this->wakeHostedPlacement($agentId, $record->workerStarted ? $record->placementId : null);
        }
    }

    /**
     * @param string $agentId Slot the executor no longer uses
     * @param ?Closure(Closure): void $afterWrites Schedules settlement of an interrupted worker's last writes
     * @param ?HostedAgentFailure $failure Diagnosis to publish atomically with removing the failed order
     * @param ?Closure(): void $afterSettled Exact outcome to deliver after a deferred hosting fact
     */
    private function forgetHosted(
        string $agentId, ?Closure $afterWrites = null, ?HostedAgentFailure $failure = null, ?Closure $afterSettled = null,
    ): void {
        unset($this->hosted[$agentId], $this->isolatedHostedFacts[$agentId]);
        $this->localDrainWorking->forget($agentId);
        $this->drainSource?->released($agentId);
        if ($afterWrites !== null) {
            $finished = $this->holdHostedRemoval($agentId, ++$this->stopSequence, $failure, $afterSettled);
            $afterWrites(static fn () => $finished());
            return;
        }
        if ($failure !== null) {
            $this->publishHostedFailure($failure);
        } else {
            $this->withdrawHostedFact($agentId);
        }
    }

    /**
     * @param string $agentId Address whose removal waits for a local execution
     * @param int $stop Exact local execution
     * @param ?HostedAgentFailure $failure Diagnosis from that execution, when it failed
     * @param ?Closure(): void $afterSettled Exact outcome that follows the terminal fact
     * @return Closure(bool=): void Releases the published address only after completed local work; a stop tracked by
     *     {@see self::trackLocalStop()} calls it behind the peers' RT answers, {@see self::forgetHosted()} behind local writes alone
     */
    private function holdHostedRemoval(
        string $agentId, int $stop, ?HostedAgentFailure $failure = null, ?Closure $afterSettled = null,
    ): Closure {
        $this->hostedStops[$agentId][$stop] = true;
        return function (bool $completed = true) use ($agentId, $stop, $failure, $afterSettled): void {
            if (!isset($this->hostedStops[$agentId][$stop])) {
                return;
            }
            if ($completed && $failure !== null) {
                $this->publishHostedFailure($failure);
            }
            unset($this->hostedStops[$agentId][$stop]);
            if ($this->hostedStops[$agentId] === []) {
                unset($this->hostedStops[$agentId]);
                try {
                    if ($completed) {
                        $this->withdrawHostedFact($agentId);
                    }
                } finally {
                    $this->releaseHostedSnapshotWaits();
                }
            }
            if ($completed) {
                $afterSettled?->__invoke();
            }
        };
    }

    /**
     * @internal
     * @param string $agentId Address named by a frame awaiting admission
     * @return bool Whether current local placement or removal can affect its next hosted fact
     */
    public function hasHostedSnapshotWork(string $agentId): bool
    {
        return isset($this->hosted[$agentId]) || isset($this->hostedStops[$agentId]);
    }

    /**
     * Parks the author's full picture while a local execution still holds a hosted removal: a stopped copy
     * until its worker is gone, its streamed writes are handed on and the peers answered them; an interrupted
     * start until its local writes alone.
     *
     * @internal
     * @param PeerNodeSession $held Exact recipient, replacing any still held callback for the same node
     * @param Closure(): void $send Sends the snapshot once no local execution holds one
     */
    public function afterHostedStopWrites(PeerNodeSession $held, Closure $send): void
    {
        if ($this->hostedStops === []) {
            $send();
            return;
        }
        $this->hostedSnapshotWaits[$held->nodeId] = [$held, $send];
    }

    /**
     * @internal
     * @param PeerNodeSession $held Ended recipient whose snapshot will never be sent
     */
    public function closeHostedSnapshotWait(PeerNodeSession $held): void
    {
        if (($this->hostedSnapshotWaits[$held->nodeId][0] ?? null) === $held) {
            unset($this->hostedSnapshotWaits[$held->nodeId]);
        }
    }

    /** Wakes the publisher only when the last local stop has cleared its barrier. */
    private function releaseHostedSnapshotWaits(): void
    {
        if ($this->hostedStops !== [] || $this->hostedSnapshotWaits === []) {
            return;
        }
        if ($this->eventLoop === null) {
            $this->advanceHostedSnapshotWaits();
        }
        if ($this->hostedStops === [] && $this->hostedSnapshotWaits !== []) {
            $this->markPlacementReady();
        }
    }

    /** Releases one eligible recipient; its topic owns the complete publication and RT/address ordering. */
    private function advanceHostedSnapshotWaits(): void
    {
        $nodeId = array_key_first($this->hostedSnapshotWaits);
        if ($this->hostedStops !== [] || $nodeId === null) {
            return;
        }
        [$held, $send] = $this->hostedSnapshotWaits[$nodeId];
        unset($this->hostedSnapshotWaits[$nodeId]);
        if ($held->session->endReason() !== null) {
            return;
        }
        try {
            $send();
        } catch (Throwable $failure) {
            Logger::warning("Could not start hosted snapshot for '{$nodeId}': {$failure->getMessage()}");
        }
    }

    /** @param string $agentId Address whose actual local stop may have just settled */
    private function withdrawHostedFact(string $agentId): void
    {
        $fact = $this->hostedFacts[$agentId]->record ?? null;
        if ($fact === null || isset($this->hostedStops[$agentId])) {
            return;
        }
        $working = $this->hosted[$agentId] ?? null;
        if ($working !== null && ($fact->placementId?->equals($working->placementId) ?? $working->placementId === null)) {
            return;
        }
        unset($this->hostedFacts[$agentId]);
        $this->localDrainPublished->forget($agentId);
        $this->pageMirrorWake?->__invoke($agentId, null);
        $this->wakeHostedPlacement($agentId);
        $this->publishHostedChange(new HostedAgentRemoval($fact->agentType, $fact->agentIndex, $fact->placementId));
    }

    /**
     * @param string $agentId Address changed by a local transition
     * @param ?PlacementId $worker Order confirmed behind the local write barrier
     */
    private function wakeHostedPlacement(string $agentId, ?PlacementId $worker = null): void
    {
        $this->drains?->changed($agentId, $worker);
        $this->hostedPlacement?->wake($agentId);
        if (isset($this->hostedPlacement?->ready[$agentId])) {
            $this->markPlacementReady();
        }
    }

    /** @param HostedAgentFailure $failure Local terminal fact after the worker's final writes */
    private function publishHostedFailure(HostedAgentFailure $failure): void
    {
        $key = $failure->key;
        $agentId = $key->agentKey();
        if ($key->placementId->equals($this->hostedFacts[$agentId]->record->placementId ?? null)) {
            unset($this->hostedFacts[$agentId]);
            $this->localDrainPublished->forget($agentId);
            $this->pageMirrorWake?->__invoke($agentId, null);
        }
        $this->hostedFailures[$key->orderKey()] = $failure;
        $this->wakeHostedPlacement($agentId);
        $this->publishHostedChange($failure);
        $view = $this->isLeader ? $this->publishedOriginal : $this->confirmedViewHistory;
        if ($view !== null) {
            $this->clearAcknowledgedHostedFailures($view);
        }
    }

    /** @param PlacementView $view Published original or freshly accepted current leader's mirror */
    private function clearAcknowledgedHostedFailures(PlacementView $view): void
    {
        if ($this->hostedFailures === []) {
            return;
        }
        try {
            if ($this->isLeader) {
                $picture = $this->placementViewTopic?->snapshot()->picture;
                if (!$picture instanceof PlacementViewPicture || $picture->view !== $view) {
                    return;
                }
            } elseif (!$this->isConfirmedPlacementView($view->placementSnapshot)) {
                return;
            }
        } catch (PeerTransportException | EnvException $failure) {
            Logger::warning("Could not verify hosted failure acknowledgment: {$failure->getMessage()}");
            return;
        }
        foreach ($this->hostedFailures as $orderKey => $failure) {
            if ($this->isLeader ? $this->publishedOriginal !== $view || !$this->ownsLocalPlacementAuthority()
                : $this->confirmedViewHistory !== $view || $this->acceptedPlacementSnapshot !== $view->placementSnapshot) {
                return;
            }
            $record = $view->placementSnapshot->record($failure->key->agentKey());
            if ($record?->placementId === null) {
                continue;
            }
            $diagnosed = $record->state === PlacementState::Failed && $record->nodeId === $this->selfNodeId
                && $record->placementId->equals($failure->key->placementId) && $record->reason === $failure->reason;
            $replaced = $record->state === PlacementState::Started && $record->workerStarted
                && $failure->key->placementId->precedes($record->placementId);
            if ($diagnosed || $replaced) {
                unset($this->hostedFailures[$orderKey]);
                $this->publishHostedChange($failure->key);
            }
        }
    }

    /** @param PeerPlacedAgentEntry|HostedAgentRemoval|HostedAgentFailure|HostedAgentFailureKey $entry Current local hosting fact */
    private function publishHostedChange(PeerPlacedAgentEntry|HostedAgentRemoval|HostedAgentFailure|HostedAgentFailureKey $entry): void
    {
        try {
            $change = new HostedAgentsChange($entry);
            $this->hostedAgentsTopic?->publish($change, [$change->agentKey()]);
        } catch (Throwable $failure) {
            Logger::error("Local hosted-agent publication failed: {$failure->getMessage()}");
        }
    }

    /**
     * Rejects a placement the target node cannot satisfy: a placement mode that is blocked or not
     * confirmed, a missing required capability tag, no declared capacity at all, or too little free
     * capacity for the agent's cost.
     *
     * The hard gate both the named-node and best-fit paths pass through, so a placement never
     * launches an agent on an unfit node. The room check is {@see PlacementCandidate} against the
     * same occupancy the policy saw, so a placement by name cannot overfill a node past the
     * accounting. An offline node is refused here too: nothing confirms its mode. An order that
     * clears the gate and cannot be delivered still ends Failed. The return of a planned move is not
     * asked about the mode: its source closed to new work, and this agent is not new there (HIL-2779).
     *
     * The caller records a refusal only if the selection still owns its basis (HIL-447).
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param string $nodeId Target node id
     * @param bool $returns Whether the order puts the agent of a failed planned move back on its source
     * @throws PlacementCapabilityException When the node is not confirmed open, a tag or capacity is missing, or the cost does not fit
     * @throws LogicException When the agent, or one already placed, declares a negative cost or the reserved slot
     * @throws AgentDaemonCreationFailedException When an agent daemon cannot be built to read its requirements or cost
     * @throws HilosException Whatever the project's agent-daemon factory raises
     */
    private function requirePlacementFit(string $agentType, ?string $agentIndex, string $nodeId, bool $returns): void
    {
        $candidates = $this->placementCandidates($this->agentId($agentType, $agentIndex), [$nodeId], $returns);
        $this->requireCandidateFit($candidates[$nodeId], $agentType, $agentIndex);
    }

    /**
     * Rejects a place frame this node cannot satisfy, before anything starts here (HIL-447): the
     * node end of the gate the leader passed before it sent the frame, judged by the placement mode
     * this node is in and by what it advertises and runs itself ({@see localCandidate()}).
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param bool $returns Whether the order gives back a copy this node stopped for a planned move, whatever its mode
     * @throws PlacementCapabilityException When this node is not confirmed open, a tag or capacity is missing, or the cost does not fit
     * @throws LogicException When the agent, or one this node holds, declares a negative cost or the reserved slot
     * @throws AgentDaemonCreationFailedException When an agent daemon cannot be built to read its requirements or cost
     * @throws HilosException Whatever the project's agent-daemon factory raises
     */
    private function requireLocalFit(string $agentType, ?string $agentIndex, bool $returns): void
    {
        $this->requireCandidateFit($this->localCandidate($this->agentId($agentType, $agentIndex), $returns), $agentType, $agentIndex);
    }

    /**
     * The hard gate itself, one body for the leader and the node (HIL-448, HIL-447), checked in
     * order by {@see PlacementCandidate::refusal()}: the node confirmed open to new placed work
     * (HIL-2778), every required capability tag advertised, some capacity declared at all, then free
     * room for the agent's cost as placement charges it — its mandatory slot included, so a node that
     * declares capacity but no `slots` is short of one.
     * The exception carries the refusal's structure, rebuilt by its factory from the same data.
     *
     * @param PlacementCandidate $candidate Node judged, with what its live placements already hold
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @throws PlacementCapabilityException When the node is not confirmed open, a tag or capacity is missing, or the cost does not fit
     * @throws LogicException When the agent declares a negative cost or the reserved slot, or the candidate refuses for want of online nodes
     * @throws AgentDaemonCreationFailedException When the agent daemon cannot be built to read its requirements or cost
     * @throws HilosException Whatever the project's agent-daemon factory raises
     */
    private function requireCandidateFit(PlacementCandidate $candidate, string $agentType, ?string $agentIndex): void
    {
        $refusal = $candidate->refusal(
            $this->executor->requiredCapabilities($agentType, $agentIndex),
            $this->placementCost($agentType, $agentIndex),
        );
        if ($refusal === null) {
            return;
        }

        $agentId = $this->agentId($agentType, $agentIndex);
        throw match ($refusal->reasonCode) {
            PlacementRefusalCode::PlacementBlocked => PlacementCapabilityException::placementBlocked($candidate->nodeId, $agentId),
            PlacementRefusalCode::PlacementModeUnknown => PlacementCapabilityException::placementModeUnknown($candidate->nodeId, $agentId),
            PlacementRefusalCode::MissingCapabilities => PlacementCapabilityException::unmetCapabilities(
                $candidate->nodeId,
                $agentId,
                $refusal->missingCapabilities,
            ),
            PlacementRefusalCode::NoDeclaredCapacity => PlacementCapabilityException::noDeclaredCapacity($candidate->nodeId, $agentId),
            PlacementRefusalCode::InsufficientCapacity => PlacementCapabilityException::insufficientCapacity(
                $candidate->nodeId,
                $agentId,
                $refusal->shortfalls,
            ),
            PlacementRefusalCode::NoOnlineNodes => new LogicException("Node '{$candidate->nodeId}' refused '{$agentId}' as if no node were online"),
        };
    }

    /**
     * Leader side: places an agent that was addressed, unless the view already places it.
     *
     * The one body behind both on-demand entries — this node's own {@see requirePlacement()} and
     * another node's {@see onPlacementRequest()} — because the guard belongs to neither of them
     * separately. The asking node's ignorance is not the leader's: a published view lags by a
     * tick, so an agent that has been placed for a while is still Unknown to a node that has not
     * been handed the new picture, and placing it again would start a SECOND copy of it — the one
     * outcome placement exists to prevent. What counts as already placed is read exactly as
     * {@see pickBestNode()} reads occupancy: a failed or stopped record has released whatever it
     * held, so it is not a placement.
     *
     * A placement diagnosis goes to the waiting askers. An incoming request also owns
     * the synchronous send of its order. A transport exception reaches that request's
     * handler unless a reentrant reply already prepared its verdict.
     * Deferred demand follows the registry when a placing record settles or a fresh
     * addressed hosted evidence allows the selected request to proceed.
     * While a planned move without an order out decides the address, demand places nothing and leaves
     * the wait to the move: whoever asked hears of the copy it starts, or why it starts none.
     *
     * A not-placed verdict carries the refusals behind it (HIL-447): the gate's own when the node
     * tried refused, every online node's — the last refusal the attempt kept — when none fit, none
     * for any other failure. What this node's own sink is told stays the text.
     *
     * @param string $agentType Agent type to place
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param ?PlacementVerdictSink $immediateVerdict Self answer for this call only; deferred verdicts use the registered sink
     * @param ?AgentStartSink $immediateStartSink Synchronous reports for this call only; deferred reports use the registered sink
     * @param ?Closure(Throwable, bool, ?PlacementSelection=): void $onAttemptFailure Live caller's failure handling; deferred demand keeps its retry
     * @param ?PeerRequestReply $incoming Peer request whose handler can already have prepared a verdict
     * @param ?PlacementSelection $selection Exact continuation handed off after a completed Stop
     * @throws EventLoopException When the placement deadline or native poll fails
     * @throws Throwable When the live caller propagates an attempt failure or an incoming request's send fails before its verdict
     */
    private function placeOnDemand(
        string $agentType,
        ?string $agentIndex,
        ?PlacementVerdictSink $immediateVerdict = null,
        ?AgentStartSink $immediateStartSink = null,
        ?Closure $onAttemptFailure = null,
        ?PeerRequestReply $incoming = null,
        ?PlacementSelection $selection = null,
    ): void
    {
        $agentId = $this->agentId($agentType, $agentIndex);
        if ($incoming !== null) {
            $onAttemptFailure = function (Throwable $failure, bool $consumed, ?PlacementSelection $diagnosis = null) use ($agentId, $incoming): void {
                if (!$incoming->hasPlacementVerdictOnReturn() && !$incoming->preparedReply() instanceof PeerPlacementVerdictDTO
                    && !($diagnosis !== null && $incoming->hasPreparedRefusal(DeliveryRefusalReason::NotLeader))
                    && !(($diagnosis?->answeredLocally || $diagnosis?->continuedDuringRecovery)
                        && $this->ownsTransferredPlacementAsker($agentId, $incoming))) {
                    throw $failure;
                }
            };
        }
        if (!$this->isLeader || !isset($this->placementVerdictWaiters[$agentId])) {
            return;
        }
        $selection ??= $this->placementSelection($agentId);
        $record = $selection->record;
        if ($this->isPublishingFailoverRefusal($record)) {
            return;
        }
        if ($this->hostedPlacement !== null) {
            $waiters = $this->placementVerdictWaiters[$agentId];
            $selection->hostedDemand = function () use ($agentId, $waiters): bool {
                foreach ($waiters as $key => $waiter) {
                    if (($this->placementVerdictWaiters[$agentId][$key] ?? null) === $waiter) {
                        return true;
                    }
                }
                return false;
            };
            $selection->resumeHostedPlacement = fn () => $this->placeOnDemand($agentType, $agentIndex,
                selection: $selection->continuation === null ? null : $selection);
            if ((!$record?->state->hostsAgent() || !$this->hasLiveHostedPlacement($record))
                && $record?->state !== PlacementState::Refused
                && (isset($this->hostedPlacement->named[$agentId]) || $this->plannedMoveWithoutOrder($agentId) !== null
                    || $this->hostedPlacementHolds($selection))) {
                return;
            }
        }
        if ($record?->state === PlacementState::Stopped) {
            if ($record->nodeId !== null) {
                return;
            }
            $selection->record = null;
            $this->registry->forget($agentId);
            if (!$this->continuesPlacementSelection($selection)) {
                return;
            }
            $record = null;
        }
        if (($this->restartsElsewhere[$agentId]['direct'] ?? false) && !$this->restartsElsewhere[$agentId]['placing']) {
            return;
        }
        if ($record !== null && $record->state === PlacementState::Started && $record->nodeId !== null) {
            $this->answerPlacementAskers(
                $agentId,
                PeerPlacementVerdictDTO::placed($agentType, $agentIndex, $record->nodeId),
                $immediateVerdict,
                livePlacement: $record,
                binding: $selection->binding,
            );

            return;
        }
        if ($record !== null && $record->state === PlacementState::Refused) {
            $this->answerPlacementDiagnosis($record, $immediateVerdict, $selection);

            return;
        }
        if ($record !== null && $record->state === PlacementState::Placing && $record->nodeId !== null) {
            return;
        }
        if ($record !== null && $this->isWaiting($record)) {
            $now = $this->placementTime();
            try {
                $scheduled = $this->scheduleWaiting($record, $now);
                if (!$this->continuesPlacementSelection($selection)) {
                    return;
                }
                $due = $now >= $this->retryAt[$agentId];
                if ($due) {
                    $timer = $this->beginRetry($record, $now, self::RETRY_REQUEST);
                    if (!$this->ownsRetryRegistration($selection, $timer)) {
                        return;
                    }
                }
            } catch (PlacementRetryRegistrationException $failure) {
                $diagnosis = $failure->selection;
                if ($diagnosis->agentId !== $agentId || $this->ownsPlacementSelection($selection)) {
                    $this->answerRetryRegistrationFailure($agentId, $failure, $immediateVerdict, $onAttemptFailure);
                } elseif ($incoming !== null) {
                    if ($diagnosis->authority === $selection->authority && $diagnosis->attempt === $selection->attempt
                        && $diagnosis->record === $record && $diagnosis->refusal === $selection->refusal) {
                        if ($incoming->hasPreparedRefusal(DeliveryRefusalReason::NotLeader)) {
                            return;
                        }
                        $this->answerRetryRegistrationFailure($agentId, $failure, $immediateVerdict, $onAttemptFailure);
                    } else {
                        $onAttemptFailure($failure->getPrevious(), false);
                    }
                }
                return;
            }
            if (!$this->ownsPlacementSelection($selection)) {
                return;
            }
            if (!$due) {
                $selection->checksRetry = true;
                $selection->retry = $scheduled;
                $this->answerPlacementDiagnosis($record, $immediateVerdict, $selection);
                return;
            }
        }

        $attemptFailure = null;
        $sendFailure = null;
        $consumed = false;
        $attemptDiagnosis = null;
        $failure = null;
        try {
            $this->placeOnBestFitNode($agentType, $agentIndex, $immediateStartSink,
                static function (Throwable $error, bool $handedOff, ?PlacementSelection $diagnosis = null) use (
                    &$attemptFailure, &$consumed, &$attemptDiagnosis,
                ): void {
                    $attemptDiagnosis = $diagnosis ?? ($attemptFailure === $error ? $attemptDiagnosis : null);
                    $attemptFailure = $error;
                    $consumed = $handedOff;
                }, $sendFailure, $selection, $immediateVerdict);
        } catch (PlacementRetryRegistrationException $registration) {
            if ($incoming !== null && $sendFailure !== null && $registration->selection->agentId === $agentId
                && $registration->attemptFailure === $sendFailure) {
                $consumed = !$this->ownsPlacementSelection($selection)
                    || !$this->ownsRetryRegistration($registration->selection, $registration->timer);
                $onAttemptFailure($sendFailure, $consumed);
            } elseif ($registration->selection->agentId !== $agentId || $this->ownsPlacementSelection($selection)) {
                $this->answerRetryRegistrationFailure($agentId, $registration, $immediateVerdict, $onAttemptFailure);
            }
            return;
        } catch (EventLoopException $e) {
            if ($incoming !== null && $e === $attemptFailure && $consumed && !$e instanceof EventLoopPollException) {
                $onAttemptFailure($e, true, $attemptDiagnosis);
                return;
            }
            throw $e;
        } catch (Throwable $e) {
            if ($incoming !== null && $e === $sendFailure) {
                $onAttemptFailure($e, false);
                return;
            }
            Logger::warning("On-demand placement of '{$agentId}' failed: {$e->getMessage()}");
            $failure = $this->failedAttempt($agentType, $agentIndex, $e);
        }

        if ($attemptFailure !== null) {
            if ($onAttemptFailure !== null) {
                $onAttemptFailure($attemptFailure, $consumed, $attemptDiagnosis);
                return;
            }
            Logger::warning("Held placement for {$agentId} failed: {$attemptFailure->getMessage()}");
        }

        if ($this->ownsPlacementSelection($selection)) {
            $waiting = $selection->record;
            if ($selection->diagnosis !== null && $waiting !== null && $this->isWaiting($waiting)) {
                $this->answerPlacementDiagnosis($waiting, $immediateVerdict, $selection);
                return;
            }
            if ($failure !== null && $selection->issued === null) {
                $this->answerPlacementAskers(
                    $agentId,
                    PeerPlacementVerdictDTO::notPlaced($agentType, $agentIndex, $waiting?->state ?? PlacementState::Failed,
                        $failure->reason, $failure->refusals),
                    $immediateVerdict,
                    diagnosis: $selection,
                );
                return;
            }
        }
        $placed = $this->selectedHostedRecord($selection);
        if ($placed?->state === PlacementState::Started) {
            $this->answerPlacementAskers(
                $agentId,
                PeerPlacementVerdictDTO::placed($agentType, $agentIndex, $placed->nodeId),
                $immediateVerdict,
                $placed,
            );
        }
    }

    /**
     * @param string $agentId Address of the initial placement request
     * @param PeerRequestReply $reply Its exact deferred session handle
     * @return bool Whether the current placement work still owns the handle
     */
    private function ownsTransferredPlacementAsker(string $agentId, PeerRequestReply $reply): bool
    {
        $waiter = $this->placementVerdictWaiters[$agentId][spl_object_id($reply)] ?? null;
        if (!$this->ownsLocalPlacementAuthority() || $waiter !== [$this->leaderTerm, $reply] || !$reply->isDeferredInSession()) {
            return false;
        }

        $record = $this->registry->get($agentId);
        if ($this->hostedPlacement?->isWaiting($agentId)) {
            return true;
        }
        if ($record?->state === PlacementState::Refused) {
            return isset($this->pendingPlacementDiagnoses[$agentId]);
        }
        if ($record === null) {
            return false;
        }
        return $record->state->hostsAgent() && $record->nodeId !== null
            || $record->state === PlacementState::Stopped && $record->nodeId !== null
            || $this->isWaiting($record) && (isset($this->pendingPlacementDiagnoses[$agentId])
                || isset($this->timers[PlacementDuty::Retry->value][$agentId]));
    }

    /**
     * @param PlacementSelection $selection Current owner of an order's diagnosis
     * @param ?PlacementVerdictSink $immediateVerdict Local recipient while the issuing ask is still on the stack
     * @throws PeerTransportException When the verdict cannot be sent
     */
    private function answerSelectionDiagnosis(PlacementSelection $selection, ?PlacementVerdictSink $immediateVerdict = null): void
    {
        $record = $selection->record;
        if ($selection->diagnosis === null || $record === null || !$this->isWaiting($record) || !$this->ownsSelectionFacts($selection)) {
            return;
        }
        if ($this->ownsPlacementSelection($selection)) {
            $this->answerPlacementDiagnosis($record, $immediateVerdict, $selection);
        } elseif ($this->ownsLocalPlacementAuthority()) {
            $this->queuePlacementDiagnosis($selection->agentId, $selection);
        }
    }

    /**
     * Tells whoever asked for the agent that it is not placed. While a planned move without an order out
     * decides the address, nobody is told: the agent is about to go to another node or back to its source.
     *
     * @param PlacementRecord $record Final negative decision for this attempt
     * @param ?PlacementVerdictSink $immediateVerdict Local recipient for a synchronous ask
     * @param ?PlacementSelection $selection Existing owner settling the order on its exact binding
     * @throws PeerTransportException When the verdict cannot be sent
     */
    private function answerPlacementDiagnosis(
        PlacementRecord $record,
        ?PlacementVerdictSink $immediateVerdict = null,
        ?PlacementSelection $selection = null,
    ): void {
        $agentId = $record->agentId();
        if (!isset($this->placementVerdictWaiters[$agentId]) || $this->registry->get($agentId) !== $record
            || $this->plannedMoveWithoutOrder($agentId) !== null) {
            return;
        }
        $selection ??= $this->placementSelection($agentId);
        if (!$selection->checksRetry && $this->isWaiting($record)) {
            $selection->checksRetry = true;
            $selection->retry = $this->timers[PlacementDuty::Retry->value][$agentId] ?? null;
            $selection->retiredRetry = $this->retiredRetries[$record] ?? null;
        }
        $reason = $record->state === PlacementState::Refused
            ? 'the agent was refused an RT claim another node already holds'
            : ($record->reason ?? 'the last placement attempt did not succeed');
        if (trim($reason) === '') {
            $reason = self::PLACEMENT_FAILURE_WITHOUT_REASON;
        }
        try {
            $this->answerPlacementAskers($agentId, PeerPlacementVerdictDTO::notPlaced(
                $record->agentType, $record->agentIndex, $record->state, $reason, $record->refusals,
            ), $immediateVerdict, binding: $selection->binding, diagnosis: $selection);
        } catch (Throwable $failure) {
            if ($selection->authority === $this->authorityGeneration && $this->ownsLocalPlacementAuthority()) {
                $this->queuePlacementDiagnosis($agentId, $selection);
            }
            throw $failure;
        }
    }

    /**
     * Keeps cancellation after the named host confirms, then releases only newer demand.
     * An acknowledgement from another host cannot settle this stop or touch a fresh placement.
     *
     * @param string $agentId Canceled agent id
     * @param string $nodeId Host confirming the stop
     * @param ?PlacementFailover $grace Accepted isolation duty when the host could not answer
     */
    private function confirmCanceledStop(string $agentId, string $nodeId, ?PlacementFailover $grace = null): void
    {
        $record = $this->registry->get($agentId);
        if ($record?->state !== PlacementState::Stopped || $record->nodeId !== $nodeId) {
            return;
        }
        if ($this->returnsPlannedMove($agentId)) {
            // Once the host is released the registry drops its stop too. The grace has settled that stop, so it goes first:
            // the return would take its absence for a newer decision at the address and give up the one order back.
            $this->forgetPeerStop($agentId);
        }
        $selection = $this->placementSelection($agentId);
        $selection->failover = $grace;
        $this->trackPlacementContinuation($selection);
        $demand = $this->afterStopTargets[$agentId] ?? null;
        if ($grace !== null) {
            $this->trackFailoverRelease($selection, $record, $grace->stop, function () use ($agentId, $demand): void {
                if ($demand !== null) {
                    $this->afterStopTargets[$agentId] = $demand;
                }
            });
        }
        $target = $demand?->nodeId;
        $selection->record = new PlacementRecord(
            $record->agentType, $record->agentIndex, null, PlacementState::Stopped, placementId: $record->placementId,
        );
        $this->registry->put($selection->record);
        if (!$this->continuesPlacementSelection($selection)) {
            return;
        }
        $this->forgetPeerStop($agentId);
        unset($this->failoverDeadlines[$agentId]);
        $this->cancelTimer(PlacementDuty::Failover, $agentId);
        if ($demand === null) {
            $this->placeOnDemand($record->agentType, $record->agentIndex, selection: $selection);
            return;
        }
        unset($this->afterStopTargets[$agentId]);
        $this->trackPlacementContinuation($selection);
        $selection->record = null;
        $this->registry->forget($agentId);
        if (!$this->continuesPlacementSelection($selection)) {
            return;
        }
        try {
            if ($this->returnsPlannedMove($agentId)) {
                // The copy that outlived the failed start of a planned move is gone: the agent may go back to its source.
                $this->orderMoveReturn($record->agentType, $record->agentIndex, $selection);
            } elseif ($target === null) {
                $this->placeOnBestFitNode($record->agentType, $record->agentIndex, selection: $selection);
            } else {
                $this->placeOnNamedNode($record->agentType, $record->agentIndex, $target, null, null, selection: $selection);
            }
        } catch (PlacementRetryRegistrationException $failure) {
            if ($failure->selection->agentId !== $agentId || $this->continuesPlacementSelection($selection)) {
                $this->answerRetryRegistrationFailure($agentId, $failure);
            }
            return;
        } catch (EventLoopException $e) {
            throw $e;
        } catch (Throwable $e) {
            Logger::warning("Placement after cancellation of '{$agentId}' failed: {$e->getMessage()}");
        }
        if (isset($this->placementVerdictWaiters[$agentId])
            && ($this->continuesPlacementSelection($selection) || $this->selectedHostedRecord($selection) !== null)) {
            $this->placeOnDemand($record->agentType, $record->agentIndex, selection: $selection);
        }
    }

    /** Release the previous authority's outstanding requests before it leaves its term or shuts down. */
    public function refusePlacementAskers(): void
    {
        $waiters = $this->placementVerdictWaiters;
        $this->placementVerdictWaiters = [];
        $this->rollbackPlacementWaiters = [];
        $this->pendingPlacementDiagnoses = [];
        foreach ($waiters as $group) {
            foreach ($group as $waiter) {
                if (!$waiter instanceof PlacementAsk) {
                    $waiter[1]->refuse(DeliveryRefusalReason::NotLeader);
                }
            }
        }
    }

    /**
     * Remembers a node that is owed a verdict for this agent's placement ask.
     *
     * @param string $agentId Agent id the ask is for
     * @param ?PeerRequestReply $reply Remote request, absent for the leader's shared local sink
     */
    private function rememberPlacementAsker(string $agentId, ?PeerRequestReply $reply = null): void
    {
        if ($reply === null) {
            $this->placementVerdictWaiters[$agentId][0] ??= new PlacementAsk($agentId, $this->selfNodeId, $this->leaderTerm);
        } else {
            $this->placementVerdictWaiters[$agentId][spl_object_id($reply)] = [$this->leaderTerm, $reply];
        }
    }

    /**
     * @param string $agentId Address whose old intent has been canceled
     * @return PlacementCancellation Detached group still visible to each peer session's withdrawal
     */
    private function detachCanceledPlacementAskers(string $agentId): PlacementCancellation
    {
        $group = new PlacementCancellation($this->placementVerdictWaiters[$agentId] ?? []);
        unset($this->placementVerdictWaiters[$agentId], $this->rollbackPlacementWaiters[$agentId], $this->pendingPlacementDiagnoses[$agentId]);
        foreach ($group->waiters as $key => $waiter) {
            if (!$waiter instanceof PlacementAsk) {
                $this->cancelingPlacementWaiters[$key] = $group;
            }
        }
        return $group;
    }

    /**
     * @param PlacementSelection $selection Basis captured before the tombstone or any reply port
     * @param PlacementCancellation $group Original waiters whose canceled intent is already settled
     * @param PeerPlacementVerdictDTO $verdict Committed cancellation
     * @throws PeerTransportException When the request outcome cannot carry the verdict
     */
    private function answerCanceledPlacementAskers(
        PlacementSelection $selection, PlacementCancellation $group, PeerPlacementVerdictDTO $verdict,
    ): void {
        $agentId = $selection->agentId;
        $failure = null;
        foreach ($group->waiters as $key => $waiter) {
            if (($group->waiters[$key] ?? null) !== $waiter) {
                continue;
            }
            unset($group->waiters[$key], $this->cancelingPlacementWaiters[$key]);
            $current = $selection->authority === $this->authorityGeneration && $this->ownsLocalPlacementAuthority();
            try {
                if (!$waiter instanceof PlacementAsk) {
                    [$term, $reply] = $waiter;
                    if ($current && $term === $this->leaderTerm) {
                        $reply->done($verdict->withAuthorityTerm($term));
                    } else {
                        $reply->refuse(DeliveryRefusalReason::NotLeader);
                    }
                } elseif ($current && $waiter->authorityTerm === $this->leaderTerm) {
                    $basis = clone $selection;
                    $basis->binding = $this->bindingGeneration;
                    $guard = $this->placementVerdictGuard($waiter, $basis->binding, $basis);
                    if ($guard()) {
                        $recovery = $this->placementRecoveryForVerdict($agentId);
                        if ($guard()) {
                            Hilos::$cluster?->placementVerdictSink()?->onAgentNotPlaced(
                                $verdict->agentType, $verdict->agentIndex,
                                $verdict->state->value . ': ' . self::PLACEMENT_CANCELED_REASON, $recovery, $guard,
                            );
                        }
                    }
                }
            } catch (Throwable $error) {
                $failure ??= $error;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param string $agentId Address whose demand may have ended
     * @param int $key Reply handle of the departing requester
     */
    private function forgetPlacementAsker(string $agentId, int $key): void
    {
        $cancellation = $this->cancelingPlacementWaiters[$key] ?? null;
        if ($cancellation !== null) {
            unset($cancellation->waiters[$key], $this->cancelingPlacementWaiters[$key]);
            return;
        }
        unset($this->placementVerdictWaiters[$agentId][$key], $this->rollbackPlacementWaiters[$agentId][$key]);
        if (($this->rollbackPlacementWaiters[$agentId] ?? []) === []) {
            unset($this->rollbackPlacementWaiters[$agentId]);
        }
        if (($this->placementVerdictWaiters[$agentId] ?? []) === []) {
            unset($this->placementVerdictWaiters[$agentId], $this->pendingPlacementDiagnoses[$agentId]);
        }
    }

    /**
     * @param string $agentId Address being offered
     * @param ?PlacementRecord $record Started reservation behind the verdict
     * @param ?PlacementSelection $admission Exact status accepted on an outstanding order
     * @return bool Whether the verdict still has a live reservation
     */
    private function canOfferStartedPlacement(string $agentId, ?PlacementRecord $record, ?PlacementSelection $admission): bool
    {
        if ($record === null || isset($this->offlineDepartures[$record->nodeId])) {
            return false;
        }
        $exact = $this->registry->get($agentId) === $record;
        if ($this->hostedPlacement === null) {
            return $exact || $admission !== null;
        }

        return $exact && $this->ownsLocalPlacementAuthority() && !($this->peerStops[$agentId] ?? null)?->matches($record)
            && $this->hasLiveHostedPlacement($record, requireFact: !$this->canConfirmRollbackPlacement($record));
    }

    /**
     * @param string $agentId Address being offered
     * @param int $key Exact placement waiter
     * @param PlacementRecord $record Started reservation behind the verdict
     * @param bool $current Whether the pass still owns the verdict
     * @return bool Whether any rollback obligation has the live proof it needs
     */
    private function canOfferStartedPlacementToAsker(string $agentId, int $key, PlacementRecord $record, bool $current): bool
    {
        return !isset($this->rollbackPlacementWaiters[$agentId][$key])
            || ($current && $this->ownsLocalPlacementAuthority() && $this->registry->get($agentId) === $record
                && ($this->canConfirmRollbackPlacement($record) || ($this->hostedPlacement?->inherited[$agentId] ?? null) === $record)
                && !($this->peerStops[$agentId] ?? null)?->matches($record)
                && !(($this->restartsElsewhere[$agentId]['direct'] ?? false) && !$this->restartsElsewhere[$agentId]['placing']));
    }

    /**
     * Sends the verdict to the waiting callers. Rollback callers still need the exact live reservation.
     *
     * A remote waiter gets the frame. This node itself is told through
     * {@see PlacementVerdictSink} on a not-placed verdict; a placed one is already in the
     * registry this leader reads.
     *
     * @param string $agentId Agent id the verdict is for
     * @param PeerPlacementVerdictDTO $verdict Verdict to send
     * @param ?PlacementVerdictSink $immediateVerdict Self answer for this call only; deferred verdicts use the registered sink
     * @param ?PlacementRecord $livePlacement Reservation that supports a positive verdict
     * @param ?int $binding Current binding settling an exact order from a retired pass
     * @param ?PlacementSelection $diagnosis Exact negative fact still owed to each live waiter
     * @param ?PlacementSelection $admission Exact positive fact after a status was accepted
     * @throws PeerTransportException When the request outcome cannot carry the verdict
     */
    private function answerPlacementAskers(
        string $agentId,
        PeerPlacementVerdictDTO $verdict,
        ?PlacementVerdictSink $immediateVerdict = null,
        ?PlacementRecord $livePlacement = null,
        ?int $binding = null,
        ?PlacementSelection $diagnosis = null,
        ?PlacementSelection $admission = null,
    ): void {
        $waiters = $this->placementVerdictWaiters[$agentId] ?? [];
        if ($waiters === []) {
            return;
        }

        $placed = $verdict->state === PlacementState::Started;
        $reason = $verdict->reason;
        $suffix = $reason !== null && $reason !== '' ? " - {$reason}" : '';
        Logger::info("Answering the placement ask of '{$agentId}': {$verdict->state->value}{$suffix}");

        $generation = $diagnosis?->authority ?? $this->authorityGeneration;
        $isCurrent = fn (): bool => $admission !== null
            ? $livePlacement !== null && $this->ownsStartedPlacement($admission, $livePlacement)
            : ($binding === null ? $this->isCurrentPass($generation)
                : $this->authorityGeneration === $generation && $this->bindingGeneration === $binding);
        $basis = $diagnosis === null ? null : clone $diagnosis;
        if ($basis !== null) {
            $basis->continuation = null;
            $basis->restart = null;
            $basis->restoreFailover = null;
        }
        foreach ($waiters as $key => $waiter) {
            if (($this->placementVerdictWaiters[$agentId][$key] ?? null) !== $waiter) {
                continue;
            }
            $current = $isCurrent();
            if ($admission !== null && !$current && $admission->authority === $this->authorityGeneration && $this->ownsLocalPlacementAuthority()) {
                return;
            }
            // A send can mark the host offline before the next waiter receives its verdict.
            if ($placed && ($livePlacement === null || !$this->canOfferStartedPlacement($agentId, $livePlacement, $admission))) {
                return;
            }
            if ($placed && !$this->canOfferStartedPlacementToAsker($agentId, $key, $livePlacement, $current)) {
                continue;
            }
            $hasAuthority = $diagnosis === null ? $current && ($placed ? $this->ownsLocalPlacementAuthority() : $this->isLeader)
                : $this->authorityGeneration === $generation && $this->ownsLocalPlacementAuthority();
            if ($hasAuthority && $basis !== null && (!$current || !$this->ownsPlacementDiagnosis($basis))) {
                $this->queuePlacementDiagnosis($agentId, $basis);
                break;
            }
            $recovery = null;
            if ($hasAuthority && $basis !== null && $waiter instanceof PlacementAsk) {
                $recovery = $this->placementRecoveryForVerdict($agentId);
                $diagnosis->continuedDuringRecovery = !$this->ownsSelectionFacts($basis)
                    || ($basis->checksRetry && !$this->ownsDiagnosisRetry($basis));
                // A recovery wake can settle this ask before the sink is called.
                if (($this->placementVerdictWaiters[$agentId][$key] ?? null) !== $waiter) {
                    continue;
                }
                $hasAuthority = $this->authorityGeneration === $generation && $this->ownsLocalPlacementAuthority();
                if ($hasAuthority && !$this->ownsPlacementDiagnosis($basis)) {
                    $this->queuePlacementDiagnosis($agentId, $basis);
                    break;
                }
            }
            if ($placed && $hasAuthority && !$waiter instanceof PlacementAsk && $waiter[0] === $this->leaderTerm) {
                [$term, $reply] = $waiter;
                // The original session keeps the queued offer across an event-loop rebind.
                $reply->offerPlacementVerdict(
                    $verdict->withAuthorityTerm($term),
                    $livePlacement,
                    fn (): bool => ($this->placementVerdictWaiters[$agentId][$key] ?? null) === $waiter
                        && $term === $this->leaderTerm && $this->authorityGeneration === $generation && $this->ownsLocalPlacementAuthority()
                        && ($admission === null || $this->ownsStartedPlacement($admission, $livePlacement))
                        && $this->canOfferStartedPlacement($agentId, $livePlacement, $admission)
                        && $this->canOfferStartedPlacementToAsker($agentId, $key, $livePlacement, true),
                    fn () => $this->forgetPlacementAsker($agentId, $key),
                );
                continue;
            }
            // The port can synchronously settle or withdraw any of the other handles.
            $this->forgetPlacementAsker($agentId, $key);
            if (!$hasAuthority) {
                if (!$waiter instanceof PlacementAsk) {
                    $waiter[1]->refuse(DeliveryRefusalReason::NotLeader);
                }
                continue;
            }
            if ($waiter instanceof PlacementAsk) {
                if ($placed) {
                    $this->holdWake?->__invoke($agentId);
                } elseif ($reason !== null) {
                    $sink = $immediateVerdict ?? Hilos::$cluster?->placementVerdictSink();
                    if ($sink !== null) {
                        $sink->onAgentNotPlaced(
                            $verdict->agentType,
                            $verdict->agentIndex,
                            "{$verdict->state->value}: {$reason}",
                            $diagnosis === null ? $this->placementRecoveryForVerdict($agentId) : $recovery,
                            $this->placementVerdictGuard($waiter, $binding, $basis),
                        );
                        if ($diagnosis !== null) {
                            $diagnosis->answeredLocally = true;
                        }
                    }
                }

                continue;
            }

            [$term, $reply] = $waiter;
            if ($term === $this->leaderTerm) {
                $reply->done($verdict->withAuthorityTerm($term));
            } else {
                $reply->refuse(DeliveryRefusalReason::NotLeader);
            }
        }
    }

    /**
     * Runs a placement on this node synchronously, tracking the outcome in the view.
     *
     * A start that fails is recorded Failed with its text and no refusals, since the gate has
     * already passed (HIL-447); one that starts, or is accepted to wait for its worker, drops the
     * agent's last refusal.
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param ?AgentStartSink $immediateStartSink Synchronous reports for this call only; deferred reports use the registered sink
     * @param ?Closure(Throwable, bool, ?PlacementSelection=): void $onAttemptFailure Disposition for a failed local placement attempt
     * @param PlacementSelection $selection Selection that issues and tracks the exact local order
     * @param ?PlacementVerdictSink $immediateVerdict Local recipient while the issuing ask is still on the stack
     * @param ?DrainPlacementFit $fit Paid fit of the local drain assignment
     * @throws AgentDaemonCreationFailedException When the agent daemon cannot be built
     * @throws NoSuitableWorkerException When no worker is available to host it
     * @throws AgentNotLinkedToWorkerException When the agent did not link to a worker
     * @throws HilosException Whatever the project's agent-daemon factory raises
     * @throws InvalidFormatException When an abandoned start has an invalid stop completion address
     */
    private function placeLocally(
        string $agentType,
        ?string $agentIndex,
        ?AgentStartSink $immediateStartSink,
        ?Closure $onAttemptFailure,
        PlacementSelection $selection,
        ?PlacementVerdictSink $immediateVerdict,
        ?DrainPlacementFit $fit = null,
    ): void {
        $agentId = $this->agentId($agentType, $agentIndex);
        $previous = $this->registry->get($agentId);
        if ($this->usesDrainHostedProof($selection)) {
            $selection->previousHostedRecord = $previous;
        }
        $selection->previousHostedOrder = $this->hostedPlacement?->orders[$agentId] ?? null;
        $placementId = $this->issuePlacementId();
        $record = new PlacementRecord($agentType, $agentIndex, $this->selfNodeId, PlacementState::Placing, placementId: $placementId);
        $generation = $this->authorityGeneration;
        $attempt = ++$this->placementAttemptSequence;
        $this->placementAttempts[$agentId] = $attempt;
        $selection->attempt = $attempt;
        if (isset($this->hosted[$agentId])) {
            $this->revokeLocalPlacement($agentType, $agentIndex, $this->localPlacementId($agentId), immediateStartSink: $immediateStartSink);
        }
        if (!$this->continuesPlacementSelection($selection) || $this->hostedPlacementHolds($selection)) {
            return;
        }
        $this->trackRestartAssignment($record, $selection);
        if ($selection->continuation !== null) {
            $this->trackPlacementContinuation($selection);
        }
        $this->hosted[$agentId] = $record;
        $this->localDrainWorking->put($agentId);
        $usingHostedTopics = $this->hostedPlacement !== null;
        if (!$usingHostedTopics) {
            $this->publishHostedRecord($record);
        }
        $selection->noteOrder($record, $attempt);
        $revision = $previous?->nodeId === $this->selfNodeId && $previous->state->hostsAgent()
            ? $this->registry->reservationRevision($this->selfNodeId) : $this->registry->reservationRevision() + 1;
        $this->registry->put($record);
        if (!$this->ownsLocalOrder($record, $selection)) {
            return;
        }
        if ($usingHostedTopics) {
            $this->publishHostedRecord($record);
            if (!$this->ownsLocalOrder($record, $selection)) {
                return;
            }
        }
        if (($fit !== null && !$this->drainFitAllowsAdmission($fit, $revision)) || $this->hostedPlacementHolds($selection)) {
            if ($this->ownsLocalOrder($record, $selection)) {
                $this->forgetHosted($agentId);
                $this->restoreHostedAdmission($selection, $record, $previous);
                $selection->restart?->drain?->withdrawn($record);
                if ($this->hostedPlacement !== null && $this->usesDrainHostedProof($selection)) {
                    $this->queueDrainHostedAdmission($this->hostedPlacement, $selection);
                }
            }
            return;
        }
        $selection->drainHostedProof = null;
        $previous = $previous?->nodeId === $this->selfNodeId ? null : $previous;
        $currentOrder = $selection->continuation === null
            ? $this->ownsSelectionAttempt($selection) : $this->continuesPlacementSelection($selection);
        if (!$currentOrder) {
            if ($this->ownsLocalOrder($record, $selection)) {
                if ($selection->continuation !== null) {
                    $this->forgetHosted($agentId);
                    $this->registry->restoreUnadmittedOrder($record, $previous);
                } else {
                    $this->recordUndeliveredOrder($record, $previous, $this->unsubmittedOrderFailure($record), $selection,
                        $immediateVerdict, $onAttemptFailure);
                }
            }
            return;
        }
        $selection->restoreFailover = null;
        $selection->failover = null;
        $this->trackedPlacementRecovery($agentId)?->noteLocalOrder($placementId);
        if ($this->hostedPlacement !== null) {
            $this->hostedPlacement->localAdmissions[$agentId] = $placementId;
        }
        try {
            if ($agentId === HilosAgentType::HILOS_ANALYTICS_VISITS) {
                $start = Hilos::$cluster?->localStart();
                $this->visitPlace = $start === null ? null : new VisitPlace($placementId, $generation, $this->selfNodeId, $start, null);
            }
            $workerId = $this->executor->executePlacement($agentType, $agentIndex, immediateStartSink: $immediateStartSink);
        } catch (Throwable $e) {
            if ($this->ownsLocalOrder($record, $selection)) {
                $this->recordUndeliveredOrder($record, $previous, $e, $selection, $immediateVerdict, $onAttemptFailure);
            }
            $consumed = !$this->ownsPlacementSelection($selection);
            $this->finishPlacementAttemptFailure($e, $consumed, $onAttemptFailure);
            return;
        }

        if ($generation !== $this->authorityGeneration || ($this->placementAttempts[$agentId] ?? null) !== $attempt) {
            $this->revokeAbandonedStart($record, $immediateStartSink);
            return;
        }

        if ($this->selectedHostedRecord($selection) !== null) {
            $this->clearSelectionRefusal($selection);
        }
        if ($workerId !== null && ($this->hosted[$agentId] ?? null) === $record) {
            $this->publishLocalStart($record, $workerId, workerStarted: false, issuing: $selection);
            if (!$this->isLeader && $this->placingLeaderId === null && $this->registry->get($agentId) === $record) {
                $this->registry->put($this->hosted[$agentId]);
            }
        }
    }

    /**
     * @param PlacementRecord $order Exact local order issued by the selection
     * @param PlacementSelection $selection Issuing call's authority and attempt
     * @return bool Whether the registry and local executor slot still name this order
     */
    private function ownsLocalOrder(PlacementRecord $order, PlacementSelection $selection): bool
    {
        $agentId = $selection->agentId;
        return $this->authorityGeneration === $selection->authority && ($this->placementAttempts[$agentId] ?? null) === $selection->attempt
            && ($this->hosted[$agentId] ?? null) === $order && $this->registry->get($agentId) === $order;
    }

    /**
     * A successful old executor return cannot leave untracked work after losing its authority.
     * A newer accepted incarnation remains the current executor's responsibility.
     *
     * @param PlacementRecord $order Assignment accepted by the old executor call
     * @param ?AgentStartSink $immediateStartSink Synchronous reports for this call only; deferred reports use the registered sink
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When the existing executor cannot arm its stop deadline
     */
    private function revokeAbandonedStart(PlacementRecord $order, ?AgentStartSink $immediateStartSink = null): void
    {
        $hosted = $this->hosted[$order->agentId()] ?? null;
        if ($hosted === null || $order->placementId?->equals($hosted->placementId)) {
            $this->revokeLocalPlacement($order->agentType, $order->agentIndex, $order->placementId, immediateStartSink: $immediateStartSink);
        }
    }

    /**
     * Builds the agent id ("type" or "type:index") a placement keys on.
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @return string Agent id
     */
    private function agentId(string $agentType, ?string $agentIndex): string
    {
        return $agentIndex !== null ? $agentType . AgentConstants::ID_SEPARATOR . $agentIndex : $agentType;
    }
}
