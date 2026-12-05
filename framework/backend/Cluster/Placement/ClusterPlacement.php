<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\EventLoop\Exception\EventLoopPollException;
use Closure;
use Hilos\Core\Agent\Daemon\AgentStartSink;
use WeakReference;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\ReadyWork;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Cluster\Consensus\ConsensusInspection;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Exception\PlacementCapabilityException;
use Hilos\Cluster\Exception\PlacementRetryRegistrationException;
use Hilos\Cluster\PlacementVerdictSink;
use Hilos\Cluster\WorkerPlacement;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerPlacementQueryDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementReportDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementVerdictDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementViewDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\PeerCleanup;
use Hilos\Cluster\Peer\PeerPlacementPrefix;
use Hilos\Cluster\Peer\Topic\MembershipLeadership;
use Hilos\Cluster\Leadership;
use Hilos\Cluster\LeadershipTerm;
use Hilos\Constants\AgentConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Agent\AgentRegistry;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Core\Agent\Exception\AgentDaemonCreationFailedException;
use Hilos\Core\Agent\Exception\AgentNotLinkedToWorkerException;
use Hilos\Core\Agent\Exception\NoSuitableWorkerException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Utils\Helpers\RandomHelper;
use Hilos\Utils\Logger;
use LogicException;
use Throwable;

/**
 * The mechanism to launch and track an agent-of-type-X on a named node over the peer
 * channel — the leader placement side and the node execution side in one flat unit.
 *
 * Every clustered node builds one (the peer transport does so at start, wiring the
 * transport as its {@see PlacementMesh} and the worker server as its
 * {@see PlacementExecutor}). Two sides share it:
 *
 * - Leader side: {@see placeAgentOnNode()} / {@see stopAgentOnNode()} are the permanent
 *   remote-placement primitive, and {@see placeAgentOnBestNode()} the automatic entry that
 *   picks the target itself. A placement routed at `self` runs the local start path; any
 *   other node id sends a {@see PeerPlaceAgentDTO} over the mesh. Every placement passes the
 *   hard gate first — the target must advertise the required capability tags, declare a
 *   capacity, and have free room for the agent's cost — before anything is sent. Outcomes are
 *   tracked in the soft-state {@see PlacementRegistry}, which a fresh leader rebuilds from
 *   node reports and one retained complete snapshot on {@see onBecameLeader()}.
 * - Node side: an inbound place/stop frame runs the local execute/revoke and replies with
 *   a {@see PeerAgentStatusDTO}; a rebuild query is answered from the node's own hosted
 *   set. This is what a data-plane slave does with the placements a leader hands it. A place
 *   frame passes the same hard gate once more before anything starts, against the tags the node
 *   advertises now and what it runs itself (HIL-447), so a leader working from a stale picture
 *   cannot overfill it.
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
 * Crash-failover (HIL-183) hangs off the same two sides. Driven by node up/down transitions
 * ({@see noteNodeOffline()} / {@see noteNodeOnline()}) and a grace-timer {@see tick()}: the
 * leader re-places a dead node's agents onto another capable node after
 * `CLUSTER_FAILOVER_GRACE_MS`, degrading an agent to {@see PlacementState::Unplaced} (and
 * notifying the {@see PlacementObserver}) when no capable node is online; a node isolated
 * from the leader it answers to — the one that placed its work or took it over with a rebuild
 * query (HIL-440) — and a master that loses its quorum while hosting placed work, whatever it
 * answered to (HIL-1217), and a node whose leader tells it that it stopped leading (HIL-1287),
 * self-fence those agents after `CLUSTER_SLAVE_WORK_GRACE_MS` (held at or below the failover
 * grace, so the old copy stops before the leader starts a new one). A fresh leader places
 * nothing until its rebuild and snapshot inheritance settle — every node has reported or been
 * away for the failover grace — so a copy still running on a node it has not heard from is
 * adopted rather than started twice (HIL-1217). On rejoin a node reports what it still hosts
 * ({@see onPeerHandshaked()}) and the leader reconciles against its view (leader = truth),
 * stopping anything already re-placed elsewhere. A node that hosts an agent the published view
 * gives to another node reports the same snapshot at once, without waiting for a relink
 * ({@see reportAgentsPlacedElsewhere()}, HIL-976). The wait for a placement to be acknowledged is
 * bounded by the same kind of timer (HIL-930): after `CLUSTER_PLACEMENT_ACK_TIMEOUT_MS` the
 * leader ASKS the node what it hosts ({@see sweepPlacementAcks()}) rather than re-placing the
 * agent blind, and a status arriving from a node the record no longer names is refused instead
 * of written ({@see onAgentStatus()}).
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
 * immutable copies, and a departing leader retains its original before clearing it. After the
 * rebuild/self-fence barrier, the freshest available complete copy restores missing intent and
 * the local retry schedule. These are memory replicas, not a quorum-committed or durable log:
 * an undelivered last edit or the loss of every copy can lose intent.
 */
final class ClusterPlacement implements WorkerPlacement
{
    /** Bytes identifying one live placement query across leader restarts. */
    private const int QUERY_ID_BYTES = 16;

    /** @var int Default leader failover grace in ms when none is configured */
    private const int DEFAULT_FAILOVER_GRACE_MS = 8000;

    /** @var int Default slave self-fence grace in ms when none is configured */
    private const int DEFAULT_SLAVE_WORK_GRACE_MS = 6000;

    /** @var int Default placement-ack timeout in ms when none is configured */
    private const int DEFAULT_PLACEMENT_ACK_TIMEOUT_MS = 16000;

    /** @var float Seconds before retrying an unanswered placement after its transport outcome or a missing leader */
    private const float PLACEMENT_ASK_INTERVAL_SEC = 5.0;

    /** Maximum retired deadline entries released by one addressed placement request. */
    private const int PLACEMENT_ASK_EXPIRATIONS_PER_CALL = 16;

    /** @var float Minimum seconds between ordinary attempts of one waiting agent */
    private const float PLACEMENT_RETRY_INTERVAL_SEC = 5.0;

    private const string RETRY_PERIODIC = 'periodic';
    private const string RETRY_NODE_ONLINE = 'node_online';
    private const string RETRY_CAPACITY_RELEASED = 'capacity_released';
    private const string RETRY_REQUEST = 'request';
    private const string RETRY_NEW_LEADER = 'new_leader';

    private const string PLACEMENT_CANCELED_REASON = 'placement canceled';

    /** Maximum addressed entries visited by each scheduling phase. */
    private const int SCHEDULING_PORTION_SIZE = 32;

    /** @var string Id of the node this coordinator runs on */
    private string $selfNodeId;

    /** @var PlacementMesh Outbound port to reach nodes and read their advertised capabilities */
    private PlacementMesh $mesh;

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

    /** @var float Placement-ack timeout in seconds */
    private float $placementAckTimeoutSec;

    /** @var PlacementRegistry Leader-side soft-state view of every placement, cluster-wide */
    private PlacementRegistry $registry;

    /** @var array<string, PlacementRecord> Agents this node currently hosts, keyed by agent id */
    private array $hosted = [];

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

    /**
     * The nodes a fresh leader's rebuild still waits for, by node id: null while it waits for the
     * node's placement report, a monotonic time while it waits out the failover grace of a node that
     * went away. An empty set permits settlement on tick; rebuildPending still holds new work
     * until the winning complete snapshot has been imported (HIL-446).
     *
     * @var array<string, ?float>
     */
    private array $rebuildAwaited = [];

    /** @var bool True while reports, isolation grace or retained intent still await settlement */
    private bool $rebuildPending = false;

    /**
     * When each node this node sees offline went away, by node id: kept on every node, not only
     * on the leader, because a node that wins a term has to know which of its neighbours left
     * less than a failover grace ago.
     *
     * @var array<string, float>
     */
    private array $offlineSince = [];

    /**
     * Addressed agents a leader held while its rebuild was not settled, by agent id: placed, and
     * the nodes that asked answered, once it settles.
     *
     * @var array<string, array{agentType: string, agentIndex: ?string}>
     */
    private array $heldOnDemand = [];

    /** @var array<string, PlacementRecord> Explicit named placements held until inheritance settles */
    private array $heldNamedPlacements = [];

    /** @var array<string, ?string> New explicit demand waiting for stop-ack; null lets policy choose */
    private array $afterStopTargets = [];

    /**
     * Deadline per agent id awaiting a placement acknowledgement, with the node it was armed
     * for and whether that node has already been asked: by the time it elapses the record may
     * name another node, and only the armed node tells the leader whether the deadline still
     * speaks about the placement it was armed for. The ask flag is what keeps the query at one
     * per record instead of one per tick.
     *
     * @var array<string, PlacementAcknowledgement>
     */
    private array $placementAckDeadlines = [];

    /** Query echoed by the nodes this rebuild still awaits. */
    private ?string $rebuildQueryId = null;

    /** @var array<string, array{string, int}> Rejoin queries and their placement sequence, by peer node */
    private array $rejoinQueries = [];

    /** @var array<string, PlacementStop> Remote stop obligations, keyed by agent */
    private array $peerStops = [];

    /** @var array<string, PlacementStopIndex> Packed orders updated with their individual placement records */
    private array $rejoinStopOrders = [];
    private int $stopOrdinal = 0;
    private bool $stopIndexRetired = false;

    /** @var array<string, array<string, PeerStopAgentDTO>> Last cleanup command for each stray address and host */
    private array $cleanupStops = [];

    /** Last sequence issued locally or discovered on a surviving order. */
    private int $placementSequence = 0;

    /** @var array<string, PlacementRecord> Remote orders still on the sending stack */
    private array $issuingOrders = [];

    /**
     * @var array<string, array{
     *     host: string, target: string, placing: bool, order: ?PlacementId, direct: bool, assignment: ?PlacementId
     * }> Pending POLICY moves, with separate orders for the old stop and the replacement
     */
    private array $restartsElsewhere = [];

    /** @var array<string, PlacementId|true> POLICY orders retained across their old stop report */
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

    /** @var ?PeerPlacementViewDTO Latest view awaiting confirmation from local leadership knowledge */
    private ?PeerPlacementViewDTO $candidateView = null;

    /**
     * Node id of the leader this node answers to: the one that placed its hosted agents or took
     * them over with a rebuild query; null on a leader, after a self-fence, after a lost quorum
     * and after its leader's release. Stop reports go to it, the self-fence is armed against it,
     * and a new leader takes over this work through a placement order or rebuild query.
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

    /** @var ?Closure(?string): void Address fact, or newly available placement basis for unresolved demand */
    private ?Closure $holdWake = null;

    /** @var ?Closure(string, bool=, bool=): void Updates hold and IPC owners with the address, due flag and direct error disposition */
    private ?Closure $retryWake = null;

    /** @var ?Closure(string): bool Confirmed signals still depending on this address's placement */
    private ?Closure $awaitsPeerPlacement = null;

    /**
     * @var array<string, array<int, array{int, PeerRequestReply}|PlacementAsk>> Remote answers by handle, with slot zero for local demand
     */
    private array $placementVerdictWaiters = [];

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

    /** @var array<int, array<string, PlacementTimer>> Fired waits, retained while rebuild blocks their duty */
    private array $readyTimers = [];

    /** @var array<string, array{PlacementTimer, int, int}> Final registration attempt on the original authority and binding */
    private array $retryRegistrations = [];

    /** @var array<string, int> Changed registry keys and original admission order */
    private array $dirtyAgents = [];

    private int $dirtySequence = 0;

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

    private int $stopSequence = 0;

    /** @var array<string, array{pending: array<int, true>, facts: list<Closure(): void>}> Local stop debts */
    private array $localStops = [];

    /** @var array<string, PeerStopAgentDTO> Most recent accepted Stop at this address in the current authority */
    private array $receivedStops = [];

    /** @var array<string, Closure(): void> Full replies waiting for the local stops they could otherwise conceal */
    private array $deferredPlacementReports = [];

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
     * @param int $placementAckTimeoutMs Placement-ack timeout in ms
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
        int $placementAckTimeoutMs = self::DEFAULT_PLACEMENT_ACK_TIMEOUT_MS,
        ?PlacementPolicy $policy = null,
        ?PlacementRestartSink $restartSink = null,
        ?PeerCleanup $peerCleanup = null,
    ) {
        $this->ownsPeerCleanup = $peerCleanup === null;
        $this->peerCleanup = $peerCleanup ?? new PeerCleanup();
        $this->verdictOwner = WeakReference::create($this);
        $this->placementVerdictEffects = new PlacementProofMap();
        $this->signalRecoveryAsks = new PlacementProofMap();
        $this->acceptedSignalOrders = new PlacementVerdictOrders($this->peerCleanup);
        $this->selfNodeId = $selfNodeId;
        $this->mesh = $mesh;
        $this->executor = $executor;
        $this->observer = $observer ?? new NullPlacementObserver();
        $this->restartSink = $restartSink ?? new NullPlacementRestartSink();
        $this->failoverGraceSec = $failoverGraceMs / TimeConstants::MS_PER_SECOND;
        $this->slaveWorkGraceSec = $slaveWorkGraceMs / TimeConstants::MS_PER_SECOND;
        $this->placementAckTimeoutSec = $placementAckTimeoutMs / TimeConstants::MS_PER_SECOND;
        $this->policy = $policy ?? new BestFitPlacementPolicy();
        $this->registry = new PlacementRegistry(function (?string $agentId): void {
            $this->noteRegistryChanged($agentId);
            if ($agentId !== null) {
                $this->updatePlacementRecovery($agentId, $this->registry->get($agentId));
            }
            $this->holdWake?->__invoke($agentId);
        });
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
            }
        }
        $this->markPlacementReady();
    }

    /** Releases native handles and queued notifications, retaining domain waits and ready facts. */
    public function detachEventLoop(): void
    {
        ++$this->bindingGeneration;
        $this->retryRegistrations = [];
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

    /** @return bool Runnable facts or due work; future waits and rebuild-blocked failures sleep */
    public function hasReadyWork(): bool
    {
        return $this->eventLoop !== null && ($this->placementReady || $this->hasRunnableTimers());
    }

    /**
     * @throws EnvException When early-view authority cannot be read
     * @throws PeerTransportException When snapshot metadata is invalid
     * @throws InvalidFormatException When a tracked completion address is invalid
     * @throws EventLoopException When a placement or restart deadline cannot be armed or canceled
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
                || $this->capacityWakeAt !== null || $this->hasRunnableTimers() || $this->hasRunnablePlacementReport()) {
                $this->markPlacementReady();
            }
        }
    }

    /**
     * Reconciles only an early candidate's independent authority, without requiring a browser
     * recovery consumer or claiming its epoch callback. The peer calls this before guarded work
     * and the master must do so before a later native wait.
     * @throws EnvException When the current cluster leadership configuration cannot be read
     */
    public function reconcileAuthority(): void
    {
        if ($this->candidateView === null) {
            return;
        }
        $leadership = Hilos::$cluster?->leadership();
        $term = $leadership instanceof LeadershipTerm ? $leadership->term() : null;
        $leaderId = $leadership?->leaderId();
        if ($this->observedLeadership?->get() !== $leadership || $this->observedTerm !== $term
            || $this->observedLeaderId !== $leaderId) {
            $this->observedLeadership = $leadership !== null ? WeakReference::create($leadership) : null;
            $this->observedTerm = $term;
            $this->observedLeaderId = $leaderId;
            $this->markPlacementReady();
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
        if ($agentId === null) {
            $this->globalPlacementFact = $fact;
        } elseif (($pause = $this->placementAsks?->pauseOf($agentId)) !== null) {
            $pause->addressedFact = $fact;
        }
        return $fact;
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
     * Reads the complete original after rebuild, or the retained copy while following or rebuilding.
     * Reading neither consumes a mirror nor makes an incomplete rebuild authoritative.
     *
     * @return ?PlacementSnapshot Complete registry, or null before any complete snapshot is known
     * @throws PeerTransportException When the leader's snapshot metadata is invalid
     */
    public function placementSnapshot(): ?PlacementSnapshot
    {
        if (!$this->isLeader || $this->rebuildPending) {
            return $this->retainedSnapshot;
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
     * Passes the target node through the hard gate (required capability tags, a declared
     * capacity, free room for the agent's cost) first and rejects before anything is sent when it
     * does not fit. A placement at this node runs the local start path synchronously; any other node id sends a place frame
     * and records the placement as pending until the node's status reply lands. To let the
     * policy choose the node instead of naming one, use {@see placeAgentOnBestNode()}.
     *
     * A refusal of the gate is kept as the agent's last refusal. New work gets an Unplaced
     * record with no host; a move the target refused leaves its live record as it was (HIL-447). An
     * accepted attempt drops the last refusal and calls off the failover the agent's loss armed;
     * one the mesh could not carry is a failure of its own.
     * During rebuild the named intent is held until import, and a confirmed hosted copy is reused.
     *
     * @param string $agentType Agent type to launch
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param string $nodeId Id of the node to place the agent on
     * @param ?AgentStartSink $immediateStartSink Synchronous reports for this call only; deferred reports use the registered sink
     * @param ?Closure(Throwable, bool): void $onAttemptFailure Receives an isolated failure and whether another owner took the attempt
     * @throws PlacementCapabilityException When the node lacks a required tag, declares no capacity or has no room for the cost
     * @throws LogicException When the agent, or one already placed, declares a negative cost or the reserved slot
     * @throws AgentDaemonCreationFailedException When a local placement's daemon cannot be built
     * @throws NoSuitableWorkerException When a local placement has no worker to host it
     * @throws AgentNotLinkedToWorkerException When a local placement did not link to a worker
     * @throws EventLoopException When the native placement registration or a synchronous port fails
     * @throws HilosException Whatever the project's agent-daemon factory raises
     */
    public function placeAgentOnNode(string $agentType, ?string $agentIndex, string $nodeId, ?AgentStartSink $immediateStartSink = null,
        ?Closure $onAttemptFailure = null): void
    {
        $this->placeOnNamedNode($agentType, $agentIndex, $nodeId, $immediateStartSink, $onAttemptFailure);
    }

    /**
     * @param string $agentType Agent type to place
     * @param ?string $agentIndex Instance, absent for a singleton
     * @param string $nodeId Selected node
     * @param ?AgentStartSink $immediateStartSink Synchronous local start recipient
     * @param ?Closure(Throwable, bool): void $onAttemptFailure Caller's disposition of an isolated failure
     * @param ?Throwable $sendFailure Receives the exact exception raised by this order's transport
     * @throws HilosException When the agent, placement gate, transport or native registration fails
     * @throws LogicException When a resource declaration is invalid
     */
    private function placeOnNamedNode(string $agentType, ?string $agentIndex, string $nodeId, ?AgentStartSink $immediateStartSink,
        ?Closure $onAttemptFailure, ?Throwable &$sendFailure = null): void
    {
        $agentId = $this->agentId($agentType, $agentIndex);
        if ($this->rebuildPending) {
            $this->heldNamedPlacements[$agentId] = new PlacementRecord($agentType, $agentIndex, $nodeId, PlacementState::Placing);
            return;
        }
        $previous = $this->registry->get($agentId);
        if ($this->isRestartAssignment($previous) || $this->isRestartAssignment($this->issuingOrders[$agentId] ?? null)) {
            return;
        }
        if ($previous?->state === PlacementState::Stopped) {
            if ($previous->nodeId !== null) {
                $this->afterStopTargets[$agentId] = $nodeId;
                return;
            }
            $this->registry->forget($agentId);
            $previous = null;
        }
        $selectionGeneration = $this->authorityGeneration;
        $selectionAttempt = $this->placementAttempts[$agentId] ?? null;
        try {
            $this->requirePlacementFit($agentType, $agentIndex, $nodeId);
        } catch (PlacementCapabilityException $e) {
            throw $e;
        } catch (Throwable $e) {
            $consumed = !$this->isCurrentPass($selectionGeneration) || ($this->placementAttempts[$agentId] ?? null) !== $selectionAttempt
                || $this->registry->get($agentId) !== $previous;
            if (!$consumed) {
                $failure = $this->failedAttempt($agentType, $agentIndex, $e);
                if ($previous !== null && $previous->state->hostsAgent()) {
                    $this->rememberRefusal($failure);
                } else {
                    $this->recordFailure(null, $failure, reportRetryFailure: true, attemptFailure: $e);
                }
            }
            $this->finishPlacementAttemptFailure($e, $consumed, $onAttemptFailure);
            return;
        }

        if ($selectionGeneration !== $this->authorityGeneration || ($this->placementAttempts[$agentId] ?? null) !== $selectionAttempt
            || $this->registry->get($agentId) !== $previous) {
            return;
        }
        if ($this->isLeader && $previous?->placementId !== null && $previous->state->hostsAgent() && $previous->nodeId !== null) {
            $move = $this->restartsElsewhere[$agentId] ?? null;
            if ($move !== null && !$move['placing']) {
                if ($move['direct']) {
                    $this->restartsElsewhere[$agentId]['target'] = $nodeId;
                }
                return;
            }
            if ($previous->nodeId !== $nodeId || isset($this->failoverDeadlines[$agentId])) {
                $this->restartElsewhere($agentType, $agentIndex, $previous->nodeId, $nodeId, direct: true);
                return;
            }
        }
        unset($this->placementAckDeadlines[$agentId]);
        $this->cancelTimer(PlacementDuty::Acknowledgement, $agentId);
        $failover = $this->timers[PlacementDuty::Failover->value][$agentId] ?? null;
        if ($nodeId === $this->selfNodeId) {
            $this->placeLocally($agentType, $agentIndex, $immediateStartSink, $onAttemptFailure);
            if ($this->registry->get($agentId)?->nodeId === $nodeId) {
                $this->callOffFailoverOf($agentId, $nodeId, $failover);
            }
            return;
        }

        $attempt = ++$this->placementAttemptSequence;
        $this->placementAttempts[$agentId] = $attempt;
        $generation = $this->authorityGeneration;
        $placementId = $this->issuePlacementId();
        $order = new PlacementRecord($agentType, $agentIndex, $nodeId, PlacementState::Placing, placementId: $placementId);
        // A synchronous reply can name the order before the transport confirms delivery.
        $this->issuingOrders[$agentId] = $order;
        $this->trackRestartAssignment($order);
        try {
            $delivered = $this->mesh->sendToNode($nodeId, new PeerPlaceAgentDTO($agentType, $agentIndex, $placementId));
        } catch (Throwable $e) {
            $sendFailure = $e;
            if ($e instanceof EventLoopPollException || ($e instanceof EventLoopException && $onAttemptFailure === null)) {
                throw $e;
            }
            $consumed = !$this->isCurrentPass($generation) || ($this->placementAttempts[$agentId] ?? null) !== $attempt
                || $this->registry->get($agentId) !== $previous;
            if (!$consumed) {
                $this->recordUndeliveredOrder($order, $previous, $e);
            }
            $this->finishPlacementAttemptFailure($e, $consumed, $onAttemptFailure);
            return;
        } finally {
            if (($this->issuingOrders[$agentId] ?? null) === $order) {
                unset($this->issuingOrders[$agentId]);
            }
        }
        if ($generation !== $this->authorityGeneration || ($this->placementAttempts[$agentId] ?? null) !== $attempt) {
            return;
        }
        if ($delivered) {
            if ($this->registry->get($agentId) === $previous) {
                $this->registry->put($order);
            }
            $current = $this->registry->get($agentId);
            if ($current !== null && $current->nodeId === $nodeId && $current->state->hostsAgent()) {
                unset($this->lastPlacementRefusals[$agentId]);
                $this->callOffFailoverOf($agentId, $nodeId, $failover);
            }
        } elseif ($this->registry->get($agentId) === $previous) {
            $failure = new PlacementRefusalSnapshot($agentType, $agentIndex, "peer send refused for node '{$nodeId}'", []);
            $this->recordUndeliveredOrder($order, $previous, $failure);
        }
        $this->noteRegistryChanged($agentId);
        Logger::info("Placing agent '{$agentId}' on node '{$nodeId}'" . ($delivered ? '' : ' failed: peer send refused'));
    }

    /**
     * @param Throwable $failure Error at this attempt's selection, order or executor
     * @param bool $consumed Whether another owner already took the attempt
     * @param ?Closure(Throwable, bool): void $onAttemptFailure Disposition for a recoverable on-demand attempt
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
     * @throws EventLoopException When the pending retry cannot register or native polling fails
     */
    private function recordUndeliveredOrder(PlacementRecord $order, ?PlacementRecord $previous, Throwable|PlacementRefusalSnapshot $cause): void
    {
        $failure = $cause instanceof Throwable ? $this->failedAttempt($order->agentType, $order->agentIndex, $cause) : $cause;
        if ($previous !== null && $previous->state->hostsAgent()) {
            $this->registry->put($previous);
            $this->rememberRefusal($failure);
            return;
        }
        $this->recordFailure($order->nodeId, $failure, reportRetryFailure: true, attemptFailure: $cause instanceof Throwable ? $cause : null);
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
     * A fresh leader whose rebuild is not settled yet places nothing, and
     * answers null as if no node were a fit (HIL-1217): such an agent may still run on a node that
     * has not reported, and the policy pass, the fleet supervisor or a project's pool asks again
     * on its next tick. Explicit demand for a canceled agent waits for its old host's stop-ack;
     * a confirmed tombstone is removed by this new intent. Automatic callers declare only absent
     * records, so their periodic passes do not undo cancellation.
     *
     * @param string $agentType Agent type to launch
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param ?AgentStartSink $immediateStartSink Synchronous reports for this call only; deferred reports use the registered sink
     * @return ?string Chosen node id, or null when no node fits, rebuild holds it or stop-ack is pending
     * @throws PlacementCapabilityException When the chosen node no longer clears the hard gate
     * @throws LogicException When the agent, or one already placed, declares a negative cost or the reserved slot
     * @throws AgentDaemonCreationFailedException When a local placement's daemon cannot be built
     * @throws NoSuitableWorkerException When a local placement has no worker to host it
     * @throws AgentNotLinkedToWorkerException When a local placement did not link to a worker
     * @throws EventLoopException When the native placement registration or a synchronous port fails
     * @throws HilosException Whatever the project's agent-daemon factory raises
     */
    public function placeAgentOnBestNode(string $agentType, ?string $agentIndex, ?AgentStartSink $immediateStartSink = null): ?string
    {
        if ($this->rebuildHolds()) {
            return null;
        }
        $agentId = $this->agentId($agentType, $agentIndex);
        $record = $this->registry->get($agentId);
        if ($record?->state === PlacementState::Stopped) {
            if ($record->nodeId !== null) {
                $this->afterStopTargets[$agentId] = null;
                return null;
            }
            $this->registry->forget($agentId);
        }
        if ($this->registry->get($this->agentId($agentType, $agentIndex))?->state === PlacementState::Refused) {
            return null;
        }

        return $this->placeOnBestFitNode($agentType, $agentIndex, immediateStartSink: $immediateStartSink);
    }

    /**
     * Places an agent on the best-fit node, past the rebuild a fresh leader may still wait for.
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
     * @param ?Closure(Throwable, bool): void $onAttemptFailure Receives an isolated failure and whether another owner took the attempt
     * @param ?Throwable $sendFailure Receives the exception of a synchronous remote send during this selection
     * @return ?string Chosen node id the agent was placed on, or null when no node is a fit
     * @throws PlacementCapabilityException When the chosen node no longer clears the hard gate
     * @throws LogicException When the agent, or one already placed, declares a negative cost or the reserved slot
     * @throws AgentDaemonCreationFailedException When a local placement's daemon cannot be built
     * @throws NoSuitableWorkerException When a local placement has no worker to host it
     * @throws AgentNotLinkedToWorkerException When a local placement did not link to a worker
     * @throws EventLoopException When the native placement registration or a synchronous port fails
     * @throws HilosException Whatever the project's agent-daemon factory raises
     */
    private function placeOnBestFitNode(string $agentType, ?string $agentIndex, ?AgentStartSink $immediateStartSink = null,
        ?Closure $onAttemptFailure = null, ?Throwable &$sendFailure = null): ?string
    {
        $agentId = $this->agentId($agentType, $agentIndex);
        $previous = $this->registry->get($agentId);
        $generation = $this->authorityGeneration;
        $attempt = $this->placementAttempts[$agentId] ?? null;
        try {
            $required = $this->executor->requiredCapabilities($agentType, $agentIndex);
            $cost = $this->placementCost($agentType, $agentIndex);
            $target = $this->pickBestNode($agentType, $agentIndex, $required, $cost, '');
            if ($generation !== $this->authorityGeneration || ($this->placementAttempts[$agentId] ?? null) !== $attempt
                || $this->registry->get($agentId) !== $previous) {
                return null;
            }
            $failure = $target === null ? $this->noFittingNode($agentType, $agentIndex, $required, $cost, '') : null;
        } catch (Throwable $e) {
            if ($e instanceof EventLoopPollException || ($e instanceof EventLoopException && $onAttemptFailure === null)) {
                throw $e;
            }
            $consumed = !$this->isCurrentPass($generation) || ($this->placementAttempts[$agentId] ?? null) !== $attempt
                || $this->registry->get($agentId) !== $previous;
            if (!$consumed && !($previous?->state->hostsAgent() ?? false)) {
                $this->recordFailure(null, $this->failedAttempt($agentType, $agentIndex, $e), reportRetryFailure: true, attemptFailure: $e);
            }
            $this->finishPlacementAttemptFailure($e, $consumed, $onAttemptFailure);
            return null;
        }
        if ($failure !== null) {
            if ($generation !== $this->authorityGeneration || ($this->placementAttempts[$agentId] ?? null) !== $attempt
                || $this->registry->get($agentId) !== $previous) {
                return null;
            }
            if ($previous !== null && $previous->state->hostsAgent()) {
                $this->rememberRefusal($failure);
            } else {
                $this->writeWaiting($previous?->nodeId, PlacementState::Unplaced, $failure);
            }
            return null;
        }
        $this->placeOnNamedNode($agentType, $agentIndex, $target, $immediateStartSink, $onAttemptFailure, $sendFailure);

        return $target;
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
     * @param ?Closure(Throwable, bool): void $onAttemptFailure Receives the isolated failure and handoff flag; direct callers propagate the error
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

        $ask = $asks->open($agentId, $leaderId, $term);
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
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    public function stopAgentOnNode(string $agentType, ?string $agentIndex, ?string $nodeId): void
    {
        $agentId = $this->agentId($agentType, $agentIndex);
        $existing = $this->registry->get($agentId);
        // Repeating a cancellation cannot acknowledge a stop that is still in flight.
        if ($existing?->state === PlacementState::Stopped && $existing->nodeId !== null) {
            $nodeId = $existing->nodeId;
        }
        if ($existing?->state !== PlacementState::Refused) {
            $this->placementAttempts[$agentId] = ++$this->placementAttemptSequence;
            $this->registry->put(new PlacementRecord(
                $agentType, $agentIndex, $nodeId, PlacementState::Stopped, placementId: $existing?->placementId,
            ));
        }
        $restarting = (isset($this->restartsElsewhere[$agentId]) && !$this->restartsElsewhere[$agentId]['direct'])
            || isset($this->restartsInPlace[$agentId]);
        unset($this->lastPlacementRefusals[$agentId]);
        unset($this->retryAt[$agentId], $this->retryTriggers[$agentId]);
        $this->cancelTimer(PlacementDuty::Retry, $agentId);
        $this->acceptedSignalOrders->forget($agentId);
        $this->forgetOnDemandAsk($agentId);
        unset($this->heldOnDemand[$agentId], $this->afterStopTargets[$agentId]);
        unset($this->heldNamedPlacements[$agentId]);
        unset($this->placementAckDeadlines[$agentId], $this->failoverDeadlines[$agentId]);
        $this->cancelTimer(PlacementDuty::Acknowledgement, $agentId);
        $this->cancelTimer(PlacementDuty::Failover, $agentId);
        unset($this->restartsElsewhere[$agentId], $this->restartsInPlace[$agentId]);
        Logger::info("Placement canceled: '{$agentId}'");
        $this->answerPlacementAskers(
            $agentId,
            PeerPlacementVerdictDTO::notPlaced($agentType, $agentIndex, PlacementState::Failed, self::PLACEMENT_CANCELED_REASON),
        );
        if ($restarting) {
            $this->restartSink->onRestartNotPlaced($agentType, $agentIndex, self::PLACEMENT_CANCELED_REASON);
        }
        if ($nodeId === null) {
            return;
        }
        if ($nodeId !== $this->selfNodeId) {
            $this->revokeOnNode($agentType, $agentIndex, $nodeId);
            $this->armFailover($agentId, $nodeId);
            return;
        }
        $this->revokeOnNode($agentType, $agentIndex, $nodeId, $this->localCancellationCompleted($agentId));
    }

    /**
     * Revokes a POLICY agent but retains its old record until the host confirms the stop.
     * This node, as the host, confirms once the stopped instance is gone and the peers answered
     * its RT writes (HIL-2108), the moment a peer host answers {@see onStopAgent()} in.
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index
     * @param string $hostNodeId Current host
     * @param string $targetNodeId Policy's selected target
     * @param bool $direct Whether placement demand initiated the move without a restart caller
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
    ): void {
        $agentId = $this->agentId($agentType, $agentIndex);
        $order = $this->registry->get($agentId);
        $this->restartsElsewhere[$agentId] = [
            'host' => $hostNodeId, 'target' => $targetNodeId, 'placing' => false,
            'order' => $order?->placementId, 'direct' => $direct, 'assignment' => null,
        ];
        if ($direct && isset($this->offlineSince[$hostNodeId])) {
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
            $sent = $this->revokeOnNode($agentType, $agentIndex, $hostNodeId, $stopped);
        } catch (Throwable $failure) {
            if (!$direct) {
                unset($this->restartsElsewhere[$agentId]);
                $this->forgetPeerStop($agentId);
            }
            throw $failure;
        }
        if (!$sent && !$direct) {
            unset($this->restartsElsewhere[$agentId]);
            $this->forgetPeerStop($agentId);
            $this->restartSink->onRestartNotPlaced($agentType, $agentIndex, "node {$hostNodeId} is silent");
        }
    }

    /**
     * Rechecks the named destination after the old host's stop. A failed delivery or lost
     * fit leaves the ordinary waiting record for the placement retry to choose a new host.
     *
     * @param PlacementRecord $order Managed assignment whose host just stopped
     * @param string $target Destination proposed while the old host still ran
     * @throws EventLoopException When native polling or a replacement deadline other than Retry fails
     */
    private function continueDirectMove(PlacementRecord $order, string $target): void
    {
        $generation = $this->authorityGeneration;
        try {
            $this->placeAgentOnNode($order->agentType, $order->agentIndex, $target);
        } catch (PlacementRetryRegistrationException $failure) {
            $this->answerRetryRegistrationFailure($order->agentId(), $failure);
            return;
        } catch (EventLoopException $e) {
            throw $e;
        } catch (Throwable $e) {
            if ($this->isLeader && $this->isCurrentPass($generation) && $this->registry->get($order->agentId()) === null) {
                $this->recordFailure($target, $this->failedAttempt($order->agentType, $order->agentIndex, $e), $order->placementId);
            }
        }
        $current = $this->registry->get($order->agentId());
        if ($this->isCurrentPass($generation) && $current !== null && $this->isWaiting($current)) {
            $this->answerPlacementDiagnosis($current);
        }
    }

    /**
     * Retains a POLICY agent's placement while its local old worker reports stopped.
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index
     */
    public function beginInPlaceRestart(string $agentType, ?string $agentIndex): void
    {
        $agentId = $this->agentId($agentType, $agentIndex);
        $placementId = $this->localPlacementId($agentId);
        $this->restartsInPlace[$agentId] = $placementId ?? true;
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
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws EventLoopException When a native placement deadline cannot be armed
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    public function endInPlaceRestart(string $agentType, ?string $agentIndex, bool $running, string $reason): void
    {
        $agentId = $this->agentId($agentType, $agentIndex);
        $order = $this->restartsInPlace[$agentId] ?? null;
        unset($this->restartsInPlace[$agentId]);
        if ($running || $order === null) {
            return;
        }
        if ($order instanceof PlacementId) {
            $this->noteAgentStartFailed($agentType, $agentIndex, $reason, placementId: $order);
        } elseif ($this->localPlacementId($agentId) === null) {
            unset($this->hosted[$agentId]);
            if ($this->isLeader) {
                $failed = $this->recordFailure($this->selfNodeId, new PlacementRefusalSnapshot($agentType, $agentIndex, $reason, []));
                $this->answerPlacementDiagnosis($failed);
            } elseif ($this->placingLeaderId !== null) {
                $this->mesh->sendToNode($this->placingLeaderId, PeerAgentStatusDTO::failed($agentType, $agentIndex, $reason));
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
     * Terminal only for as long as this term lasts, deliberately: the mark is soft state like the
     * rest of the view, and a fresh leader re-derives the whole conflict from the reports. The
     * price is one start-stop per election, paid instead of a persisted block that a person would
     * have to lift by hand.
     *
     * @param string $agentType Agent type whose claim lost
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param string $nodeId Node the agent runs on
     * @param ?AgentStartSink $immediateStartSink Synchronous reports for this call only; deferred reports use the registered sink
     * @param ?Closure(PeerStopAgentDTO, Closure(): void): void $sendRefusedStop Route tied to admission of the refusal picture
     * @param ?Closure(): void $localStopAdmitted Marks handoff to the local executor with its completion registered
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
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
        $this->registry->put($refused);
        unset($this->retryAt[$agentId], $this->retryTriggers[$agentId]);
        $entry = Hilos::appClass()::AGENTS[$agentType] ?? null;
        try {
            if ($nodeId === $this->selfNodeId || AgentRegistry::placement($entry) !== AgentPlacement::POLICY
                || ($record?->nodeId === $nodeId && $record->placementId !== null)) {
                if ($nodeId === $this->selfNodeId) {
                    $this->revokeOnNode(
                        $agentType, $agentIndex, $nodeId, immediateStartSink: $immediateStartSink, localStopAdmitted: $localStopAdmitted,
                    );
                } else {
                    $this->revokePeerPlacement($agentType, $agentIndex, $nodeId, $sendRefusedStop);
                }
            }
        } finally {
            if ($this->isCurrentPass($generation)) {
                $this->answerPlacementDiagnosis($refused);
            }
        }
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
     *     for it; a peer host answers for its own stop, so the stop frame carries no such wait
     * @param ?AgentStartSink $immediateStartSink Synchronous reports for this call only; deferred reports use the registered sink
     * @param ?Closure(): void $localStopAdmitted Marks handoff to the local executor
     * @return bool Whether the local stop ran or a peer link carried it
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When the executor cannot arm the stop deadline
     */
    private function revokeOnNode(
        string $agentType,
        ?string $agentIndex,
        string $nodeId,
        ?Closure $stopped = null,
        ?AgentStartSink $immediateStartSink = null,
        ?Closure $localStopAdmitted = null,
    ): bool
    {
        if ($nodeId === $this->selfNodeId) {
            $agentId = $this->agentId($agentType, $agentIndex);
            $order = $this->hosted[$agentId] ?? null;
            $this->revokeLocalPlacement(
                $agentType, $agentIndex, $order?->placementId, $stopped, $immediateStartSink,
                cancelRecovery: true, admitted: $localStopAdmitted,
            );

            return true;
        }

        return $this->revokePeerPlacement($agentType, $agentIndex, $nodeId);
    }

    /**
     * @param string $agentType Agent type to stop
     * @param ?string $agentIndex Agent index
     * @param string $nodeId Remote host to stop
     * @param ?Closure(PeerStopAgentDTO, Closure(): void): void $sendRefusedStop Route tied to the refusal picture, when used
     * @return bool Whether the current peer link carried the Stop
     */
    private function revokePeerPlacement(string $agentType, ?string $agentIndex, string $nodeId, ?Closure $sendRefusedStop = null): bool
    {
        $agentId = $this->agentId($agentType, $agentIndex);
        $record = $this->registry->get($agentId);
        $id = $record?->nodeId === $nodeId ? $record->placementId : null;
        if ($record?->nodeId !== $nodeId || $record->state === PlacementState::Failed || $record->state === PlacementState::Unplaced) {
            return $this->sendStop($nodeId, $agentType, $agentIndex, $id);
        }
        $stop = $this->peerStops[$agentId] ?? null;
        if ($stop === null || !$stop->matches($record)) {
            $ordinal = $stop?->ordinal ?? ++$this->stopOrdinal;
            if ($stop !== null && $stop->nodeId !== $nodeId) {
                $this->indexStop($stop, null);
            }
            $stop = new PlacementStop($nodeId, $this->newStop($agentType, $agentIndex, $id), $ordinal);
            $this->peerStops[$agentId] = $stop;
            $this->noteRegistryChanged($agentId);
        }

        // Register the order before the port, which may answer synchronously.
        if ($sendRefusedStop !== null) {
            $sendRefusedStop($stop->order, static function () use ($stop): void {
                $stop->sent = true;
            });
            return $stop->sent;
        }
        $sent = $this->mesh->sendToNode($nodeId, $stop->order);
        $stop->sent = $stop->sent || $sent;

        return $sent;
    }

    /**
     * @param string $nodeId Host reporting the stray copy
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index
     * @param ?PlacementId $id Identity reported by that host
     * @return bool Whether the peer link carried the command
     */
    private function sendStop(string $nodeId, string $agentType, ?string $agentIndex, ?PlacementId $id): bool
    {
        $agentId = $this->agentId($agentType, $agentIndex);
        $stop = $this->cleanupStops[$agentId][$nodeId] ?? null;
        if ($stop === null || ($id === null ? $stop->placementId !== null : !$id->equals($stop->placementId))) {
            $stop = $this->newStop($agentType, $agentIndex, $id);
            $this->cleanupStops[$agentId][$nodeId] = $stop;
        }

        return $this->mesh->sendToNode($nodeId, $stop);
    }

    /**
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index
     * @param ?PlacementId $id Assignment named by the stop
     * @return PeerStopAgentDTO Fresh command in this authority
     */
    private function newStop(string $agentType, ?string $agentIndex, ?PlacementId $id): PeerStopAgentDTO
    {
        return new PeerStopAgentDTO($agentType, $agentIndex, $this->leaderTerm, RandomHelper::hex(self::QUERY_ID_BYTES), $id);
    }

    /**
     * @param string $agentType Agent being revoked
     * @param ?string $agentIndex Agent index
     * @param ?PlacementId $placementId Exact local order, if managed
     * @param ?Closure(): void $stopped Fact to publish after the instance and its writes settle
     * @param ?AgentStartSink $immediateStartSink Sink for synchronous reports
     * @param bool $cancelRecovery Whether the revocation is terminal for this order
     * @param ?Closure(): void $admitted Marks handoff to the executor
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
        ?Closure $admitted = null,
    ): void {
        $agentId = $this->agentId($agentType, $agentIndex);
        if ($admitted !== null && $cancelRecovery) {
            // A wake can fail before the executor has accepted the stop. Leave no completion debt in that case.
            $this->cancelPlacementRecovery($agentId);
            $cancelRecovery = false;
        }
        $finished = $this->afterStopAnswered($this->trackLocalStop($agentId, $stopped));
        if ($placementId !== null) {
            $this->discardLocalStart($agentId, $placementId);
        } elseif ($this->localPlacementId($agentId) === null) {
            unset($this->hosted[$agentId]);
        }
        if ($cancelRecovery) {
            $this->cancelPlacementRecovery($agentId);
        }
        $admitted?->__invoke();
        $this->executor->revokePlacement($agentType, $agentIndex, $finished, $immediateStartSink);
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
     * Takes the local execution debt before dropping hosted or calling a synchronous sink.
     * The worker port binds its completion to the connection that actually owes the stop.
     *
     * @param string $agentId Agent whose worker or writes are still outstanding
     * @param ?Closure(): void $fact Exact stop outcome, when the caller owes one
     * @return Closure(): void One-shot settlement behind both barriers
     */
    private function trackLocalStop(string $agentId, ?Closure $fact = null): Closure
    {
        $stop = ++$this->stopSequence;
        $this->localStops[$agentId] ??= ['pending' => [], 'facts' => []];
        $this->localStops[$agentId]['pending'][$stop] = true;
        if ($fact !== null) {
            $this->localStops[$agentId]['facts'][] = $fact;
        }

        return function () use ($agentId, $stop): void {
            if (!isset($this->localStops[$agentId]['pending'][$stop])) {
                return;
            }
            unset($this->localStops[$agentId]['pending'][$stop]);
            if ($this->localStops[$agentId]['pending'] !== []) {
                return;
            }
            $facts = $this->localStops[$agentId]['facts'];
            $this->localStops[$agentId]['facts'] = [];
            $failure = null;
            try {
                // Keep the bucket until each direct outcome has had its turn in the peer queue.
                foreach ($facts as $fact) {
                    try {
                        $fact();
                    } catch (Throwable $raised) {
                        $failure ??= $raised;
                    }
                }
            } finally {
                if (($this->localStops[$agentId]['pending'] ?? null) === []) {
                    unset($this->localStops[$agentId]);
                    $this->holdWake?->__invoke($agentId);
                }
                if ($this->localStops === []) {
                    $this->markPlacementReady();
                }
            }
            if ($failure !== null) {
                throw $failure;
            }
        };
    }

    /**
     * @param string $agentId Canceled order whose local stop is being requested
     * @return Closure(): void Completion scoped to this cancellation and authority
     */
    private function localCancellationCompleted(string $agentId): Closure
    {
        $generation = $this->authorityGeneration;
        $attempt = $this->placementAttempts[$agentId] ?? null;
        $record = $this->registry->get($agentId);

        return function () use ($agentId, $generation, $attempt, $record): void {
            if ($this->isCurrentPass($generation) && ($this->placementAttempts[$agentId] ?? null) === $attempt
                && $this->registry->get($agentId) === $record) {
                $this->confirmCanceledStop($agentId, $this->selfNodeId);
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
        $finished = $this->afterStopAnswered($this->trackLocalStop($agentId));
        $this->discardLocalStart($agentId, $placementId);
        $stopOnLink($finished);
    }

    /**
     * Wraps a stop's fact so it leaves only behind the stopped instance and the peers' RT answers
     * (HIL-2108): the closure handed to the executor as `$stopped` waits, once called, for every
     * live node session to answer what this node handed it before. With nothing to wait for
     * the fact leaves on the same stack.
     *
     * @param Closure(): void $fact Sends or records the stop's fact, checking what may have changed meanwhile
     * @return Closure(): void The executor's `$stopped` for that stop
     */
    private function afterStopAnswered(Closure $fact): Closure
    {
        return function () use ($fact): void {
            $this->mesh->afterRtWritesAnswered($fact);
        };
    }

    /**
     * Node side: takes note that an agent this node hosts has stopped on its own (HIL-628).
     *
     * The mirror of a leader-driven stop, arriving from the other end: {@see stopAgentOnNode()}
     * is the leader asking, this is the agent having already gone — an instance agent stopping
     * itself after its declared silence. The node drops it from what it hosts and tells the
     * leader with the same stopped status a revoke would send, which the leader folds into its
     * view through {@see onAgentStatus()}.
     *
     * Nothing is revoked here, because there is nothing left to revoke: the worker ran the whole
     * stop path before this fact travelled. An agent this node does not host is not news to
     * anybody, which is what filters out the node stops that reach here for a replica, a
     * leader-hosted singleton, or anything else placement never put here.
     *
     * The report is addressed to the leader this node answers to — the one that placed this
     * node's work or took it over with a rebuild query ({@see onPlacementQuery()}) — exactly as
     * {@see onStopAgent()} answers the leader that asked, and not to whoever leads at this
     * instant, which would make this class read a global to say something about its own state.
     * A term change moves the addressee with it: a fresh leader queries every node on winning,
     * so the report reaches the leader that holds the record (HIL-440). What is left is a query
     * from a deposed leader overtaking the new one's on another link; the next query of the new
     * leader corrects it.
     *
     * The hosted set lets go at once; the fact itself - the report, or the leader forgetting its
     * own record - waits until every live node session answered the RT operations this node
     * handed it before (HIL-2108), so a start elsewhere cannot overtake the agent's last writes.
     * The order and authority are captured before the worker's writes are handed on.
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
        $settled = $this->afterStopAnswered($this->trackLocalStop($agentId, function () use (
            $agentId, $order, $generation, $attempt, $record, $leader, $term,
        ): void {
            if (!$this->isCurrentPass($generation) || ($this->placementAttempts[$agentId] ?? null) !== $attempt
                || isset($this->hosted[$agentId])) {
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
                $this->mesh->sendToNode($leader, PeerAgentStatusDTO::stopped(
                    $order->agentType, $order->agentIndex, $order->placementId, $order->placementId === null ? null : $term,
                ));
            }
        }));
        unset($this->hosted[$agentId]);
        $this->cancelPlacementRecovery($agentId);
        if ($afterWrites === null) {
            $settled();
        } else {
            $afterWrites($settled);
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
            return $snapshot !== null && !isset($this->offlineSince[$order->leaderNodeId])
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
     * @return ?PlacementRecord Record from the current leader's complete registry
     */
    private function confirmedPlacementRecord(string $agentId): ?PlacementRecord
    {
        if ($this->isLeader) {
            return $this->rebuildPending || !$this->ownsLocalPlacementAuthority() ? null : $this->registry->get($agentId);
        }
        $snapshot = $this->acceptedPlacementSnapshot;
        if ($snapshot === null) {
            return null;
        }
        try {
            return $this->isConfirmedPlacementView($snapshot) ? ($this->acceptedPlacementRecords[$agentId] ?? null) : null;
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
        if (!$placementId->equals($this->localPlacementId($agentId))) {
            return false;
        }
        if ($this->isLeader) {
            $record = $this->registry->get($agentId);
            return $record?->nodeId === $this->selfNodeId && $record->state->hostsAgent() && $placementId->equals($record->placementId);
        }

        if ($this->placingLeaderId === null || $this->placingAuthorityTerm === null || $this->selfFenceDeadline !== null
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
     */
    public function discardLocalStart(string $agentId, PlacementId $placementId): void
    {
        if ($placementId->equals($this->localPlacementId($agentId))) {
            $this->trackedPlacementRecovery($agentId)?->noteLocalOrder($placementId);
            unset($this->hosted[$agentId]);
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

        $this->hosted[$agentId] = $record->withState(PlacementState::Placing);
        if ($this->isLeader && $this->isLocalPlacementCurrent($agentId, $placementId)) {
            // The address still belongs to this node; only the worker fact has changed.
            $current = $this->registry->get($agentId);
            $this->registry->put(new PlacementRecord(
                $record->agentType, $record->agentIndex, $this->selfNodeId, $current->state, placementId: $placementId,
            ));
        } elseif ($publishAddress && $record->workerStarted && $this->placingLeaderId !== null
            && $this->isLocalPlacementCurrent($agentId, $placementId)) {
            $workerId = $this->executor->placedWorkerId($record->agentType, $record->agentIndex);
            if ($workerId !== null) {
                $this->mesh->sendToNode($this->placingLeaderId, PeerAgentStatusDTO::started(
                    $record->agentType, $record->agentIndex, $workerId, $placementId, $this->placingAuthorityTerm,
                ));
            }
        }
    }

    /**
     * Publishes the accepted worker completion for the order that actually requested its start.
     *
     * @param string $agentType Agent type that started
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param ?AgentStartSink $immediateStartSink Synchronous reports for this call only
     * @param ?PlacementId $placementId Order attached to the exact worker request
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    public function noteAgentStarted(
        string $agentType,
        ?string $agentIndex,
        ?AgentStartSink $immediateStartSink = null,
        ?PlacementId $placementId = null,
    ): void {
        $agentId = $this->agentId($agentType, $agentIndex);
        if ($placementId === null) {
            if ($this->isLeader && $this->registry->get($agentId)?->state === PlacementState::Stopped) {
                $this->revokeOnNode($agentType, $agentIndex, $this->selfNodeId, immediateStartSink: $immediateStartSink);
            }
            return;
        }
        if (!$this->isLocalPlacementCurrent($agentId, $placementId) || $this->hosted[$agentId]->workerStarted) {
            return;
        }
        $workerId = $this->executor->placedWorkerId($agentType, $agentIndex);
        if ($workerId !== null && $this->isLocalPlacementCurrent($agentId, $placementId)) {
            $this->publishLocalStart($this->hosted[$agentId], $workerId, workerStarted: true);
            $this->updatePlacementRecovery($agentId, $this->hosted[$agentId] ?? null);
            $this->holdWake?->__invoke($agentId);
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
    ): void {
        $agentId = $this->agentId($agentType, $agentIndex);
        if ($placementId === null || !$placementId->equals($this->localPlacementId($agentId))) {
            return;
        }

        $mayReport = $this->isLocalPlacementCurrent($agentId, $placementId);
        $this->trackedPlacementRecovery($agentId)?->noteLocalOrder($placementId);
        unset($this->hosted[$agentId]);
        if (!$mayReport) {
            return;
        }
        Logger::warning("Placement of '{$agentId}' failed: {$reason}");
        $this->publishLocalStatus(PeerAgentStatusDTO::failed(
            $agentType,
            $agentIndex,
            $reason,
            placementId: $placementId,
            authorityTerm: $this->isLeader ? $this->leaderTerm : $this->placingAuthorityTerm,
        ), $immediateVerdict);
    }

    /**
     * Launches the accepted order, reporting a worker address as soon as one is available.
     *
     * @param string $fromNodeId Id of the leader node that requested the placement
     * @param PeerPlaceAgentDTO $frame Received place-agent frame
     * @throws InvalidFormatException When waiting placement work cannot be addressed
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws EventLoopException When the existing executor cannot arm a stop or restart deadline
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    public function onPlaceAgent(string $fromNodeId, PeerPlaceAgentDTO $frame): void
    {
        $placementId = $frame->placementId;
        if ($placementId->leaderNodeId !== $fromNodeId || !$this->acceptsAuthority($fromNodeId, $placementId->term)) {
            return;
        }
        $agentType = $frame->agentType;
        $agentIndex = $frame->agentIndex;
        $agentId = $this->agentId($agentType, $agentIndex);
        $oldOrder = $this->hosted[$agentId] ?? null;
        $oldId = $oldOrder?->placementId;
        if ($oldId !== null && $oldId->leaderNodeId === $placementId->leaderNodeId
            && $oldId->term === $placementId->term && $oldId->sequence >= $placementId->sequence) {
            return;
        }
        $this->answerTo($fromNodeId, $placementId->term);
        $this->acceptedSignalOrders->forget($agentId);
        $this->forgetPlacementVerdicts($agentId);
        $this->retireSignalStartWait($agentId);
        if (($scope = $this->signalRecoveryAsks->get($agentId)) !== null) {
            $scope->superseded = true;
        }
        $attempt = ++$this->placementAttemptSequence;
        $this->placementAttempts[$agentId] = $attempt;
        $generation = $this->authorityGeneration;

        $order = new PlacementRecord($agentType, $agentIndex, $this->selfNodeId, PlacementState::Placing, placementId: $placementId);
        try {
            $this->requireLocalFit($agentType, $agentIndex);
            if ($oldOrder !== null) {
                $this->revokeLocalPlacement($agentType, $agentIndex, $oldId);
            }
            if ($generation !== $this->authorityGeneration || ($this->placementAttempts[$agentId] ?? null) !== $attempt) {
                return;
            }
            $this->hosted[$agentId] = $order;
            $this->trackedPlacementRecovery($agentId)?->noteLocalOrder($placementId);
            $workerId = $this->executor->executePlacement($agentType, $agentIndex);
        } catch (Throwable $e) {
            if ($generation !== $this->authorityGeneration || ($this->placementAttempts[$agentId] ?? null) !== $attempt) {
                return;
            }
            Logger::warning("Placement of '{$agentId}' failed: {$e->getMessage()}");
            $failure = PeerAgentStatusDTO::failed(
                $agentType, $agentIndex, $e->getMessage(), $e instanceof PlacementCapabilityException ? [$e->refusal] : [],
                $placementId, $placementId->term,
            );
            if ($oldOrder !== null && ($this->hosted[$agentId] ?? null) === $oldOrder) {
                // The new order superseded a running copy. Keep its reservation through the old writer's stop.
                $finished = $this->afterStopAnswered($this->trackLocalStop($agentId,
                    function () use ($agentId, $order, $fromNodeId, $failure): void {
                        if (($this->hosted[$agentId] ?? null) !== $order) {
                            return;
                        }
                        unset($this->hosted[$agentId]);
                        if ($this->placingLeaderId === $fromNodeId && $this->placingAuthorityTerm === $failure->authorityTerm) {
                            $this->mesh->sendToNode($fromNodeId, $failure);
                        }
                    },
                ));
                $this->hosted[$agentId] = $order;
                $this->trackedPlacementRecovery($agentId)?->noteLocalOrder($placementId);
                $this->executor->revokePlacement($agentType, $agentIndex, $finished);
                return;
            }
            if (($this->hosted[$agentId] ?? null) === $order) {
                unset($this->hosted[$agentId]);
            }
            $this->mesh->sendToNode($fromNodeId, $failure);
            return;
        }

        if ($generation !== $this->authorityGeneration || ($this->placementAttempts[$agentId] ?? null) !== $attempt) {
            $this->revokeAbandonedStart($order);
            return;
        }

        if ($workerId !== null && ($this->hosted[$agentId] ?? null) === $order) {
            $this->publishLocalStart($order, $workerId, workerStarted: false);
        }
    }

    /**
     * @param PlacementRecord $order Local placement being answered
     * @param int $workerId Worker that accepted it
     * @param bool $workerStarted Whether this is the actual worker confirmation
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws EventLoopException When a live restart caller deadline cannot be canceled
     */
    private function publishLocalStart(PlacementRecord $order, int $workerId, bool $workerStarted): void
    {
        $agentId = $order->agentId();
        $this->hosted[$agentId] = new PlacementRecord(
            $order->agentType, $order->agentIndex, $this->selfNodeId, PlacementState::Started,
            placementId: $order->placementId, workerStarted: $workerStarted,
        );
        if ($order->placementId !== null && $this->isLocalPlacementCurrent($agentId, $order->placementId)) {
            $this->publishLocalStatus(PeerAgentStatusDTO::started(
                $order->agentType, $order->agentIndex, $workerId, $order->placementId,
                $this->isLeader ? $this->leaderTerm : $this->placingAuthorityTerm, $workerStarted,
            ));
        }
    }

    /**
     * @param PeerAgentStatusDTO $frame Status of this node's order
     * @param ?PlacementVerdictSink $immediateVerdict Negative answer for this call only
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    private function publishLocalStatus(PeerAgentStatusDTO $frame, ?PlacementVerdictSink $immediateVerdict = null): void
    {
        if ($this->isLeader) {
            $this->onAgentStatus($this->selfNodeId, $frame, $immediateVerdict);
        } elseif ($this->placingLeaderId !== null) {
            $this->mesh->sendToNode($this->placingLeaderId, $frame);
        }
    }

    /**
     * Node side: stops a leader-requested agent locally and confirms with a stopped status.
     *
     * The confirmation leaves once the stopped instance is gone and every live node session
     * answered the RT operations this node handed it before (HIL-2108), so the leader cannot start
     * the agent elsewhere ahead of its last writes. A stop whose attempt or authority changed
     * during that wait owes no answer any more.
     *
     * @param string $fromNodeId Id of the leader node that requested the stop
     * @param PeerStopAgentDTO $frame Received stop-agent frame
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    public function onStopAgent(string $fromNodeId, PeerStopAgentDTO $frame): void
    {
        if (!$this->acceptsLeaderCommand($fromNodeId, $frame->authorityTerm)) {
            return;
        }
        $agentId = $this->agentId($frame->agentType, $frame->agentIndex);
        $localOrder = $this->localPlacementId($agentId);
        $entry = Hilos::appClass()::AGENTS[$frame->agentType] ?? null;
        if (($localOrder !== null && !$localOrder->equals($frame->placementId))
            || ($frame->placementId === null && AgentRegistry::placement($entry) === AgentPlacement::POLICY)
            || ($frame->placementId !== null && AgentRegistry::scope($entry) === AgentScope::NODE)) {
            return;
        }
        $previousStop = $this->receivedStops[$agentId] ?? null;
        if ($previousStop?->authorityTerm === $frame->authorityTerm && $previousStop->stopId === $frame->stopId) {
            return;
        }
        $this->receivedStops[$agentId] = $frame;
        if ($localOrder !== null || $frame->placementId === null) {
            $this->placementAttempts[$agentId] = ++$this->placementAttemptSequence;
        }
        $attempt = $this->placementAttempts[$agentId] ?? null;
        // A Stop in a new leader's rebuild prefix can arrive before its Query takes over.
        $placingGeneration = $this->isPlacingAuthority($fromNodeId, $frame->authorityTerm) && $this->usesMembershipLeadership()
            ? $this->authorityGeneration : null;
        $answer = function () use ($fromNodeId, $frame, $agentId, $attempt, $placingGeneration): void {
            if (($this->placementAttempts[$agentId] ?? null) !== $attempt) {
                return;
            }
            $canAnswer = $placingGeneration === null
                ? $this->acceptsLeaderCommand($fromNodeId, $frame->authorityTerm)
                : $this->isCurrentPass($placingGeneration) && $this->retainsPlacingAuthority($fromNodeId, $frame->authorityTerm, stopReport: true);
            if ($canAnswer) {
                $this->mesh->sendToNode($fromNodeId, $frame->stoppedStatus());
            }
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

        $this->revokeLocalPlacement($frame->agentType, $frame->agentIndex, $localOrder, $answer, cancelRecovery: !$remoteReplacement);
    }

    /**
     * Leader side: folds a node's placement status into the placement view.
     *
     * A stopped status from an online host forgets the placement. An explicit cancellation keeps
     * its Stopped tombstone and clears only the acknowledged host; newer demand is released then.
     * Late starts of canceled work repeat the stop, and late failures cannot restore its intent.
     * Late stops cannot cancel Failed/Unplaced waiting intent. Followers ignore leader-side outcomes.
     *
     * Stops after a host's departure preserve its live placement until failover or a returning
     * host's report reconciles it. Graceful shutdown reports the workers' stops after node_leaving;
     * those stops end the hosted instances, not the work that must survive the node's restart.
     *
     * A failed status is recorded with its error and the node's refusals, kept as the agent's last
     * refusal, and handed on unchanged to the nodes waiting for a verdict (HIL-447); a started one
     * drops the last refusal, and so does a stopped one with the record.
     *
     * A status from a node the record no longer names moves nothing: the record was re-placed
     * while this frame was in flight, so writing it by sender would point the agent back at the
     * node it left while the new copy runs unnamed. A late `started` earns the same stop
     * {@see onPlacementReport()} sends a second copy; a late `stopped` or `failed` is dropped in
     * silence. A stop sent back at a stopped status would loop legacy peers. A failed status
     * already says that its start left no running instance.
     *
     * @param string $fromNodeId Id of the node that reported the status
     * @param PeerAgentStatusDTO $frame Received agent-status frame
     * @param ?PlacementVerdictSink $immediateVerdict Negative answer for this call only
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    public function onAgentStatus(string $fromNodeId, PeerAgentStatusDTO $frame, ?PlacementVerdictSink $immediateVerdict = null): void
    {
        if (!$this->isLeader) {
            return;
        }

        $agentId = $this->agentId($frame->agentType, $frame->agentIndex);
        $existing = $this->registry->get($agentId);
        $issuing = $this->issuingOrders[$agentId] ?? null;
        if ($issuing?->nodeId === $fromNodeId
            && ($frame->state === PlacementState::Started || $frame->state === PlacementState::Failed
                || ($frame->state === PlacementState::Stopped && $this->isRestartAssignment($issuing)))
            && !$issuing->placementId->equals($existing?->placementId)
            && $existing?->state !== PlacementState::Stopped && $existing?->state !== PlacementState::Refused) {
            $existing = $issuing;
        }
        if (!$this->acceptsPlacementStatus($fromNodeId, $frame, $existing)) {
            return;
        }
        if ($frame->state === PlacementState::Stopped) {
            $this->forgetPeerStop($agentId);
            if ($frame->stopId === null && $this->isRestartAssignment($existing)) {
                $this->loseRestartAssignment($existing);
            } else {
                $this->completeStoppedPlacement($fromNodeId, $frame->agentType, $frame->agentIndex, $existing);
            }
            return;
        }
        $restart = $this->restartsElsewhere[$agentId] ?? null;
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
                    $this->restartSink->onRestartNotPlaced(
                        $frame->agentType,
                        $frame->agentIndex,
                        'placement refused by the truth-source guard',
                    );
                }
            }
            return;
        }
        if ($frame->state === PlacementState::Failed && ($restart['direct'] ?? false) && !$restart['placing']) {
            return;
        }

        // As in onPlacementReport(), only a current host can make another node's status stale.
        if ($existing !== null && $existing->nodeId !== null
            && $existing->state->hostsAgent() && $existing->nodeId !== $fromNodeId) {
            if ($frame->state === PlacementState::Started) {
                $this->sendStop($fromNodeId, $frame->agentType, $frame->agentIndex, $frame->placementId);
                Logger::info("Telling node '{$fromNodeId}' to stop '{$agentId}': the leader places it on '{$existing->nodeId}'");
            }

            return;
        }

        $authority = $this->authorityGeneration;
        $failed = null;
        if ($frame->state === PlacementState::Failed) {
            $reason = $frame->error;
            if ($reason === null || $reason === '') {
                $reason = 'the node reported a failed placement';
            }
            $failure = new PlacementRefusalSnapshot($frame->agentType, $frame->agentIndex, $reason, $frame->refusals);
            $failed = $this->recordFailure($fromNodeId, $failure, $frame->placementId);
            if ($authority !== $this->authorityGeneration || $this->registry->get($agentId) !== $failed) {
                return;
            }
        } else {
            $this->registry->put(new PlacementRecord(
                $frame->agentType,
                $frame->agentIndex,
                $fromNodeId,
                $frame->state,
                placementId: $frame->placementId,
                workerStarted: $frame->workerStarted,
            ));
            if ($frame->state === PlacementState::Started) {
                $this->placementStarted($agentId, $fromNodeId);
                unset($this->lastPlacementRefusals[$agentId]);
            }
        }

        if ($restart !== null && !$restart['direct'] && !$restart['placing'] && $failed !== null && $fromNodeId === $restart['host']
            && ($this->restartsElsewhere[$agentId] ?? null) === $restart) {
            unset($this->restartsElsewhere[$agentId]);
            $this->restartSink->onRestartNotPlaced($frame->agentType, $frame->agentIndex, $failed->reason);
        }
        $current = $this->registry->get($agentId);
        if ($this->isRestartAssignment($existing) && $current?->nodeId === $fromNodeId
            && $existing->placementId->equals($current->placementId)
            && ($failed !== null || $current->workerStarted)) {
            $this->finishRestartAssignment($existing, $failed?->reason);
        }

        $current = $this->registry->get($agentId);
        if (!$this->rebuildPending && $frame->state === PlacementState::Started && $current?->nodeId === $fromNodeId
            && $current->state === PlacementState::Started && $frame->answersOrder($current->placementId)
            && !(($restart['direct'] ?? false) && !$restart['placing'])) {
            $this->answerPlacementAskers(
                $agentId, PeerPlacementVerdictDTO::placed($frame->agentType, $frame->agentIndex, $fromNodeId), $immediateVerdict,
            );
        }
        if ($failed !== null && $authority === $this->authorityGeneration) {
            $this->answerPlacementDiagnosis($failed, $immediateVerdict);
        }
    }

    /**
     * Applies a stop whose worker and peer writes are settled.
     *
     * @param string $fromNodeId Host that finished
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index
     * @param ?PlacementRecord $existing Exact record, when known
     * @throws EventLoopException When placement of the replacement cannot arm a deadline
     */
    private function completeStoppedPlacement(string $fromNodeId, string $agentType, ?string $agentIndex, ?PlacementRecord $existing): void
    {
        $agentId = $this->agentId($agentType, $agentIndex);
        if ($existing?->state === PlacementState::Stopped) {
            $this->confirmCanceledStop($agentId, $fromNodeId);
            return;
        }
        $restart = $this->restartsElsewhere[$agentId] ?? null;
        if ($existing?->state === PlacementState::Refused) {
            unset($this->restartsElsewhere[$agentId]);
            if ($restart !== null && !$restart['direct']) {
                $this->restartSink->onRestartNotPlaced($agentType, $agentIndex, 'placement refused by the truth-source guard');
            }
            return;
        }
        if ($restart !== null && !$restart['placing']
            && $fromNodeId === $restart['host'] && ($restart['order'] === null
                || ($existing?->nodeId === $fromNodeId && $restart['order']->equals($existing->placementId)))) {
            $this->registry->forget($agentId);
            if ($restart['direct']) {
                unset($this->restartsElsewhere[$agentId]);
                $this->continueDirectMove($existing, $restart['target']);
                return;
            }
            $this->restartsElsewhere[$agentId]['placing'] = true;
            try {
                $this->placeAgentOnNode($agentType, $agentIndex, $restart['target']);
            } catch (Throwable) {
                // A local refusal before accepting the order leaves the move eligible for fallback.
            }
            if (!$this->restartStillNeedsAssignment($agentId, $restart['order'])) {
                return;
            }
            try {
                $this->placeOnBestFitNode($agentType, $agentIndex);
            } catch (Throwable) {
                // The ordinary placement path retains the diagnosis.
            }
            if ($this->restartStillNeedsAssignment($agentId, $restart['order'])) {
                unset($this->restartsElsewhere[$agentId]);
                $diagnosis = $this->registry->get($agentId);
                $generation = $this->authorityGeneration;
                try {
                    $this->restartSink->onRestartNotPlaced($agentType, $agentIndex, 'no capable node is available');
                } finally {
                    if ($this->isCurrentPass($generation) && $diagnosis !== null && $this->isWaiting($diagnosis)) {
                        $this->answerPlacementDiagnosis($diagnosis);
                    }
                }
            }
            return;
        }
        if ($existing !== null && $this->isWaiting($existing)) {
            return;
        }
        if ($existing !== null && $existing->state->hostsAgent() && isset($this->offlineSince[$fromNodeId])) {
            Logger::info("Placement retained: '{$agentId}' stopped on departed node '{$fromNodeId}'; awaiting host reconciliation");
            return;
        }
        $this->registry->forget($agentId);
        unset($this->lastPlacementRefusals[$agentId]);
        unset($this->retryAt[$agentId], $this->retryTriggers[$agentId]);
        if (isset($this->placementVerdictWaiters[$agentId])) {
            $this->placeOnDemand($agentType, $agentIndex);
        }
    }

    /**
     * Pins the order before entering a port that can reply on the same stack.
     *
     * @param PlacementRecord $order Replacement about to be offered to its host
     */
    private function trackRestartAssignment(PlacementRecord $order): void
    {
        $agentId = $order->agentId();
        if ($this->restartsElsewhere[$agentId]['placing'] ?? false) {
            $this->restartsElsewhere[$agentId]['target'] = $order->nodeId;
            $this->restartsElsewhere[$agentId]['assignment'] = $order->placementId;
        }
    }

    /**
     * @param string $agentId Agent whose old host stopped
     * @param ?PlacementId $oldOrder Order under which the former host stopped
     * @return bool Whether that move still awaits its first accepted assignment
     */
    private function restartStillNeedsAssignment(string $agentId, ?PlacementId $oldOrder): bool
    {
        $move = $this->restartsElsewhere[$agentId] ?? null;
        return ($move['placing'] ?? false)
            && ($move['order'] === $oldOrder || $oldOrder?->equals($move['order']))
            && !$this->isRestartAssignment($this->registry->get($agentId));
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
     * @throws EventLoopException When a live restart caller deadline cannot be canceled
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws RtCollectionNotReadableException When the restart reply cannot read the runtime roster
     */
    private function finishRestartAssignment(PlacementRecord $order, ?string $failure = null): void
    {
        $agentId = $order->agentId();
        unset($this->restartsElsewhere[$agentId]);
        if ($order->placementId->equals(($this->issuingOrders[$agentId] ?? null)?->placementId)) {
            unset($this->issuingOrders[$agentId]);
        }
        if ($failure === null) {
            $this->restartSink->onRestartPlaced($order->agentType, $order->agentIndex, $order->nodeId);
        } else {
            $this->restartSink->onRestartNotPlaced($order->agentType, $order->agentIndex, $failure);
        }
    }

    /**
     * Retires the replacement before the reply. A different hosted order first owes its stop.
     *
     * @param PlacementRecord $order Exact replacement that no longer has a worker
     * @param ?PeerPlacedAgentEntry $remaining Different hosted order still requiring a stop
     * @param bool $reconciling Whether the caller is about to try another placement
     * @return PlacementRecord Failed or stop-pending record installed before answering the operator
     * @throws EventLoopException When a placement or caller deadline cannot be updated
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws RtCollectionNotReadableException When the restart reply cannot read the runtime roster
     */
    private function loseRestartAssignment(
        PlacementRecord $order,
        ?PeerPlacedAgentEntry $remaining = null,
        bool $reconciling = false,
    ): PlacementRecord {
        $generation = $this->authorityGeneration;
        $agentId = $order->agentId();
        $reason = 'its worker was lost';
        unset($this->placementAckDeadlines[$agentId]);
        $this->cancelTimer(PlacementDuty::Acknowledgement, $agentId);
        if ($remaining === null) {
            $retired = $this->recordFailure(
                $order->nodeId,
                new PlacementRefusalSnapshot($order->agentType, $order->agentIndex, $reason, []),
                $order->placementId,
            );
        } else {
            // New demand must wait for the old writer's exact stop, even inside the reply port.
            $retired = new PlacementRecord(
                $order->agentType, $order->agentIndex, $order->nodeId, PlacementState::Stopped,
                placementId: $remaining->placementId,
            );
            $this->registry->put($retired);
            $this->afterStopTargets[$agentId] = null;
        }
        if (!$this->isCurrentPass($generation) || $this->registry->get($agentId) !== $retired || !$this->isRestartAssignment($order)) {
            return $retired;
        }
        try {
            $this->finishRestartAssignment($order, $reason);
        } finally {
            if (!$reconciling && $this->isCurrentPass($generation)) {
                $this->answerPlacementDiagnosis($retired);
            }
        }
        return $retired;
    }

    /**
     * @param PlacementRecord $record Current replacement on the responding peer
     * @param ?string $queryId Echoed query, if any
     * @param ?int $rejoinSequence Issuance watermark for a matched handshake query
     * @return bool Whether the query covers this assignment
     */
    private function reportJudgesRestartAssignment(PlacementRecord $record, ?string $queryId, ?int $rejoinSequence): bool
    {
        if ($record->placementId->term !== $this->leaderTerm || $record->placementId->leaderNodeId !== $this->selfNodeId) {
            return false;
        }
        $armed = $this->placementAckDeadlines[$record->agentId()] ?? null;
        return ($queryId !== null && $queryId === $armed?->queryId && $armed->stop === null && $armed->matches($record))
            || ($rejoinSequence !== null && $record->placementId->sequence <= $rejoinSequence);
    }

    /**
     * @param string $nodeId Node reporting a start or refusal
     * @param PeerAgentStatusDTO $frame Reported event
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
     * Node side: answers a leader's rebuild query with this node's hosted-agent set.
     *
     * A node that does not lead answers to the asker from this point: the query is when a fresh
     * leader takes this node's agents into its registry after winning, or when a current leader
     * rebuilds a placement whose acknowledgement timed out. A leader answers the query without
     * answering to its asker, because it owns its own placement view.
     *
     * @param string $fromNodeId Id of the leader node that asked
     * @param PeerPlacementQueryDTO $frame Term and correlation id of the query
     * @throws PeerTransportException When the leader's snapshot metadata is invalid
     */
    public function onPlacementQuery(string $fromNodeId, PeerPlacementQueryDTO $frame): void
    {
        if (!$this->isLeader) {
            if (!$this->acceptsAuthority($fromNodeId, $frame->authorityTerm)) {
                return;
            }
            $this->answerTo($fromNodeId, $frame->authorityTerm);
        }

        $generation = $this->authorityGeneration;
        $acceptedWithMembership = !$this->isLeader && $this->usesMembershipLeadership();
        $answer = function () use ($fromNodeId, $frame, $generation, $acceptedWithMembership): void {
            if (!$this->isCurrentPass($generation)) {
                return;
            }
            if (!$this->isLeader) {
                $canAnswer = $acceptedWithMembership
                    ? $this->canReportToPlacingLeader($fromNodeId, $frame->authorityTerm)
                    : $this->isPlacingAuthority($fromNodeId, $frame->authorityTerm)
                        && $this->acceptsAuthority($fromNodeId, $frame->authorityTerm);
                if (!$canAnswer) {
                    return;
                }
            }
            $this->mesh->sendToNode(
                $fromNodeId, new PeerPlacementReportDTO($this->hostedEntries(), $this->placementSnapshot(), $frame->queryId),
            );
        };
        if ($this->localStops !== [] || $this->deferredPlacementReports !== []) {
            $this->deferredPlacementReports[$frame->queryId] = $answer;
        } else {
            $answer();
        }
    }

    /** @return bool A deferred full reply can advance once every local stop has settled */
    private function hasRunnablePlacementReport(): bool
    {
        return $this->localStops === [] && $this->deferredPlacementReports !== [];
    }

    /** Packs at most one full report per ready turn. An unsuccessful reply consumes only its own query. */
    private function sendDeferredPlacementReport(): void
    {
        if (!$this->hasRunnablePlacementReport()) {
            return;
        }
        $queryId = array_key_first($this->deferredPlacementReports);
        $reply = $this->deferredPlacementReports[$queryId];
        unset($this->deferredPlacementReports[$queryId]);
        try {
            $reply();
        } catch (Throwable $failure) {
            Logger::warning("Placement report for query '{$queryId}' failed: {$failure->getMessage()}");
        }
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
    private function isPlacingAuthority(string $nodeId, int $term): bool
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
        return $this->isPlacingAuthority($nodeId, $term) && $this->selfFenceDeadline === null && !isset($this->offlineSince[$nodeId]);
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
        if ($this->isLeader || isset($this->offlineSince[$nodeId])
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
     * @param int $term Authority term on the incoming order or query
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
     * Node side: a release from the leader this node answers to.
     *
     * That leader leads no more, so it is forgotten - its return says nothing, as after a lost
     * quorum - and placed work is fenced unless a leader takes it over ({@see answerTo()}) or this
     * node leads ({@see onBecameLeader()}); from any other node it changes nothing. The frame is
     * lost only with its session, and the end of the leader's session arms the isolation fence
     * anyway (HIL-1287).
     *
     * A node hosting nothing only forgets the leader, and a deadline already armed is not moved,
     * nor is what armed it.
     *
     * @param string $fromNodeId Id of the node that stopped leading
     * @param float $now Local monotonic observation in seconds
     * @throws EventLoopException When a native placement deadline cannot be armed
     */
    public function onPlacementRelease(string $fromNodeId, float $now): void
    {
        if ($fromNodeId !== $this->placingLeaderId) {
            return;
        }

        $this->releasedAuthorityTerm = $this->placingAuthorityTerm;
        $this->placingLeaderId = null;
        $this->signalStartHints = [];
        ++$this->authorityGeneration;
        $this->retirePlacementProofs();
        $this->deferredPlacementReports = [];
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
     * Leader side: folds a node's hosted-agent report into the placement view, reconciling
     * against the leader-owned truth.
     *
     * Four sources land here: the answers to a fresh leader's rebuild broadcast
     * ({@see onBecameLeader()}), a node's rejoin report ({@see onPeerHandshaked()}), a node's
     * answer to the ack-timeout query ({@see sweepPlacementAcks()}, HIL-930), and a node's report
     * on a view that gives one of its agents elsewhere ({@see reportAgentsPlacedElsewhere()},
     * HIL-976). The frame is a COMPLETE snapshot of
     * what the reporting node hosts, so it is read in both directions. For each agent it NAMES
     * the leader is the arbiter — if it already tracks that agent on a different node (it was
     * re-placed there while this node was gone, or another node hosts it), the reporting node is
     * told to stop its stale copy so a moved agent is never resurrected; otherwise the report is
     * accepted, which both rebuilds the view and lets a returning node re-adopt an agent that
     * failover had left {@see PlacementState::Unplaced}. What the frame does NOT name is then
     * settled by {@see reconcileMissingAgents()}, in that order: an accepted report can move an
     * agent ONTO this node, and the pass that follows must not take away what the pass before it
     * just granted. Ignored on a non-leader, whose placement view is inert.
     *
     * An echoed query accounts for a node in the current rebuild, rejoin or acknowledgement wait.
     * A standalone report can donate a complete snapshot or identify a copy on the wrong node.
     * The donor competes by term and revision independently of its hosted set.
     *
     * @param string $fromNodeId Id of the node that reported
     * @param PeerPlacementReportDTO $frame Received placement report
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws RtCollectionNotReadableException When the restart reply cannot read the runtime roster
     */
    public function onPlacementReport(string $fromNodeId, PeerPlacementReportDTO $frame): void
    {
        if (!$this->isLeader) {
            return;
        }

        $queryId = $frame->queryId;
        $rebuild = $queryId !== null && $queryId === $this->rebuildQueryId && array_key_exists($fromNodeId, $this->rebuildAwaited);
        $rejoinWait = $this->rejoinQueries[$fromNodeId] ?? null;
        $rejoin = $queryId !== null && $queryId === ($rejoinWait[0] ?? null);
        $rejoinSequence = $rejoin ? $rejoinWait[1] : null;
        $ack = $queryId !== null && $this->matchesAcknowledgement($fromNodeId, $queryId);
        if ($queryId !== null && !$rebuild && !$rejoin && !$ack) {
            return;
        }
        $generation = $this->authorityGeneration;
        if ($rebuild || $rejoin) {
            unset($this->rebuildAwaited[$fromNodeId]);
            if ($rejoin) {
                unset($this->rejoinQueries[$fromNodeId]);
            }
            $this->cancelTimer(PlacementDuty::Rebuild, $fromNodeId);
            $this->markPlacementReady();
        }

        if ($this->rebuildPending && $frame->placementSnapshot !== null) {
            $snapshot = $frame->placementSnapshot;
            if ($snapshot->term > $this->leaderTerm) {
                Logger::warning("Ignoring placement donor from future term {$snapshot->term} while leading term {$this->leaderTerm}");
            } elseif ($this->snapshotAdvances($snapshot, $this->retainedSnapshot)) {
                $this->retainedSnapshot = $snapshot;
            }
        }

        if ($this->rebuildPending && !$rebuild && !$rejoin) {
            return;
        }
        $reported = [];
        foreach ($frame->agents as $entry) {
            if (!$this->isLeader || $generation !== $this->authorityGeneration) {
                return;
            }
            $agentId = $this->agentId($entry->agentType, $entry->agentIndex);
            $reported[$agentId][] = $entry;
            $existing = $this->registry->get($agentId);
            $issuing = $this->issuingOrders[$agentId] ?? null;
            if ($this->isRestartAssignment($issuing)
                && $existing?->state !== PlacementState::Stopped && $existing?->state !== PlacementState::Refused) {
                $existing = $issuing;
            }
            if ($entry->placementId !== null && $entry->placementId->term > $this->leaderTerm) {
                continue;
            }
            if ($queryId !== null) {
                $this->observePlacementId($entry->placementId);
            }
            $stop = $this->peerStops[$agentId] ?? null;
            if ($stop?->matches($existing) && $fromNodeId === $stop->nodeId
                && ($stop->order->placementId === null ? $entry->placementId === null : $stop->order->placementId->equals($entry->placementId))) {
                $this->revokeOnNode($entry->agentType, $entry->agentIndex, $fromNodeId);
                continue;
            }
            if ($existing?->state === PlacementState::Stopped) {
                $this->sendStop($fromNodeId, $entry->agentType, $entry->agentIndex, $entry->placementId);
                continue;
            }
            if ($existing?->state === PlacementState::Refused) {
                // Still running where its RT claim was refused (HIL-696), so the stop is repeated
                // rather than the refusal forgotten: accepting the report would re-adopt the agent
                // the leader took down, and the split would be back with it.
                $this->sendStop($fromNodeId, $entry->agentType, $entry->agentIndex, $entry->placementId);
                Logger::info("Reconcile: telling node '{$fromNodeId}' to stop '{$agentId}', refused an RT claim");
                continue;
            }
            if ($existing !== null && $existing->nodeId !== null
                && $existing->state->hostsAgent() && $existing->nodeId !== $fromNodeId) {
                $this->sendStop($fromNodeId, $entry->agentType, $entry->agentIndex, $entry->placementId);
                Logger::info("Reconcile: telling node '{$fromNodeId}' to stop '{$agentId}' already placed on '{$existing->nodeId}'");
                continue;
            }

            // A diagnosed waiting record retains a consumed id for issuance, just as Failed
            // does. An undiagnosed Unplaced donor may still reconcile its live order.
            if ($existing?->placementId !== null
                && ($existing->state === PlacementState::Failed
                    || ($existing->state === PlacementState::Unplaced && $existing->reason !== null)
                    || !$existing->placementId->equals($entry->placementId))) {
                continue;
            }
            if (($existing?->placementId !== null || $entry->placementId !== null) && $queryId === null) {
                continue;
            }
            if ($entry->placementId !== null && $existing === null && !$rebuild && !$rejoin) {
                continue;
            }
            $restartAssignment = $this->isRestartAssignment($existing);
            if ($restartAssignment && !$this->reportJudgesRestartAssignment($existing, $queryId, $rejoinSequence)) {
                continue;
            }
            $state = $entry->state ?? ($entry->placementId === null ? PlacementState::Started : PlacementState::Placing);
            $record = new PlacementRecord(
                $entry->agentType, $entry->agentIndex, $fromNodeId, $state, placementId: $entry->placementId,
                workerStarted: $entry->workerStarted,
            );
            $this->registry->put($record);
            if ($state === PlacementState::Started) {
                $this->placementStarted($agentId, $fromNodeId);
                unset($this->lastPlacementRefusals[$agentId]);
                if ($restartAssignment && $record->workerStarted) {
                    $this->finishRestartAssignment($record);
                }
                if (!$this->rebuildPending && $this->registry->get($agentId) === $record
                    && (!isset($this->restartsElsewhere[$agentId]) || $this->restartsElsewhere[$agentId]['placing'])) {
                    $this->answerPlacementAskers($agentId, PeerPlacementVerdictDTO::placed($entry->agentType, $entry->agentIndex, $fromNodeId));
                }
            }
        }

        if ($this->isLeader && $generation === $this->authorityGeneration) {
            $this->reconcileMissingAgents($fromNodeId, $reported, $queryId, $rejoinSequence);
        }
        if ($ack) {
            foreach ($this->peerStops as $stop) {
                if ($stop->nodeId === $fromNodeId && $stop->queryId === $queryId) {
                    $stop->queryId = null;
                }
            }
            foreach ($this->placementAckDeadlines as $armed) {
                if ($armed->nodeId === $fromNodeId && $armed->queryId === $queryId) {
                    $armed->queryId = null;
                }
            }
        }
    }

    /**
     * @param string $nodeId Reporting peer
     * @param string $queryId Echoed query id
     * @return bool Whether a current acknowledgement wait issued this query
     */
    private function matchesAcknowledgement(string $nodeId, string $queryId): bool
    {
        foreach ($this->peerStops as $stop) {
            if ($stop->nodeId === $nodeId && $stop->queryId === $queryId) {
                return true;
            }
        }
        foreach ($this->placementAckDeadlines as $armed) {
            if ($armed->nodeId === $nodeId && $armed->queryId === $queryId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Node side: takes the leader's picture of where every agent runs (HIL-668).
     *
     * Replaces the held copy whole rather than merging: the frame is the leader's complete
     * answer, so a merge would keep an agent this leader no longer places. Ignored on the
     * leader, whose own view is the original this one is a copy of — the same rule
     * {@see onPlacementReport()} applies in the other direction.
     *
     * The sender, outer leader and snapshot leader must agree. Masters confirm leader and term
     * against consensus and slaves confirm them against membership. An early frame stays
     * a candidate until placement rechecks its authority. Confirmed copies
     * advance monotonically by term and, within one leader/term, revision. Conflicting leaders
     * at one term are logged and cannot overwrite the accepted copy.
     *
     * A taken view is then checked against what this node hosts (HIL-976): a view that gives one
     * of its agents to ANOTHER node makes it report its complete hosted set to the leader
     * ({@see reportAgentsPlacedElsewhere()}). It reports rather than stops, because the view may
     * be older than the registry, and the one who holds the fresh registry is the one to judge.
     * An agent the address map does not name at all is no cause: waiting and canceled work
     * belongs only to the full snapshot, not the address map.
     *
     * @param string $fromNodeId Id of the node the view arrived from
     * @param PeerPlacementViewDTO $frame Received placement-view frame
     * @throws EnvException When cluster mode cannot be read while confirming the source
     * @throws PeerTransportException When a retained report's snapshot metadata is invalid
     */
    public function onPlacementView(string $fromNodeId, PeerPlacementViewDTO $frame): void
    {
        if ($this->isLeader) {
            return;
        }

        if ($frame->leaderNodeId !== $fromNodeId || $frame->placementSnapshot->leaderNodeId !== $fromNodeId) {
            Logger::warning(
                "Dropping placement view of leader '{$frame->leaderNodeId}' relayed by node '{$fromNodeId}'",
            );
            return;
        }

        if (!$this->snapshotAdvances($frame->placementSnapshot, $this->retainedSnapshot)) {
            return;
        }

        if ($this->isConfirmedPlacementView($frame->placementSnapshot)) {
            $this->acceptPlacementView($frame);
            return;
        }
        if (!$this->snapshotAdvances($frame->placementSnapshot, $this->candidateView?->placementSnapshot)) {
            return;
        }
        $this->candidateView = $frame;
        $this->markPlacementReady();
        $this->confirmCandidateView();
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
     * An early frame is kept whole until its leader/term is known. No follower writes the original.
     *
     * @throws EnvException When cluster mode cannot be read
     * @throws PeerTransportException When a retained report's snapshot metadata is invalid
     */
    private function confirmCandidateView(): void
    {
        $frame = $this->candidateView;
        if ($frame === null || $this->isLeader) {
            return;
        }

        $leadership = Hilos::$cluster?->leadership();
        if ($leadership instanceof LeadershipTerm) {
            if ($frame->placementSnapshot->term < $leadership->term()
                || ($frame->placementSnapshot->term === $leadership->term()
                    && $leadership->leaderId() !== null && $leadership->leaderId() !== $frame->leaderNodeId)) {
                $this->candidateView = null;
                return;
            }
        }
        if (!$this->isConfirmedPlacementView($frame->placementSnapshot)) {
            return;
        }

        if ($this->snapshotAdvances($frame->placementSnapshot, $this->retainedSnapshot)) {
            $this->acceptPlacementView($frame);
        } else {
            $this->candidateView = null;
        }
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
     * @param PeerPlacementViewDTO $frame Source-confirmed version newer than the retained copy
     * @throws PeerTransportException When a retained report's snapshot metadata is invalid
     */
    private function acceptPlacementView(PeerPlacementViewDTO $frame): void
    {
        $newLeader = $this->retainedSnapshot?->leaderNodeId !== $frame->placementSnapshot->leaderNodeId
            || $this->retainedSnapshot?->term !== $frame->placementSnapshot->term;
        $candidate = $this->candidateView?->placementSnapshot;
        if ($candidate !== null && ($candidate->term < $frame->placementSnapshot->term
            || ($candidate->term === $frame->placementSnapshot->term
                && ($candidate->leaderNodeId !== $frame->leaderNodeId || $candidate->revision <= $frame->placementSnapshot->revision)))) {
            $this->candidateView = null;
        }
        $this->retainedSnapshot = $frame->placementSnapshot;
        $previousRecords = $this->acceptedPlacementRecords;
        $this->acceptedPlacementSnapshot = $frame->placementSnapshot;
        $this->acceptedPlacementRecords = [];
        foreach ($frame->placementSnapshot->records as $record) {
            $this->acceptedPlacementRecords[$record->agentId()] = $record;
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
                $this->holdWake?->__invoke(null);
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
                $this->holdWake?->__invoke($agentId);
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
        $this->reportAgentsPlacedElsewhere($frame->leaderNodeId);
    }

    /**
     * Follower side: applies a leader's verdict on a placement this node asked for.
     *
     * Ignored on the leader: it already applied the outcome to the registry. A started
     * verdict writes the node into this node's copy of the view so a parked frame can
     * leave before the next published view arrives. Any other state is a not-placed
     * verdict and goes to the master through {@see PlacementVerdictSink}.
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
        $asks->forget($agentId);
        $scope = $this->signalRecoveryAsks->get($agentId);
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
     * @return Closure(): bool Admission proof for the effect and its child announcements
     */
    private function placementVerdictGuard(PlacementAsk $ask): Closure
    {
        $agentId = $ask->agentId;
        $key = PlacementVerdictOrders::address($agentId) . pack('J', spl_object_id($ask));
        $local = $this->isLeader;
        $generation = $this->authorityGeneration;
        $record = $this->registry->get($agentId);
        $owner = $this->verdictOwner;
        $basis = new PlacementVerdictBasis(
            static function () use ($owner, $ask, $key, $local, $record, $generation): bool {
                $placement = $owner->get();
                $agentId = $ask->agentId;
                if ($placement?->placementVerdictEffects->get($key) !== $ask
                    || !$placement->isCurrentPass($generation) || $placement->hostingNode($agentId) !== null) {
                    return false;
                }
                return $local ? $placement->ownsLocalPlacementAuthority() && $placement->registry->get($agentId) === $record
                    : $placement->acceptsLeaderCommand($ask->leaderNodeId, $ask->authorityTerm);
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
     * Node side: reports what this node hosts when the leader's view gives one of its agents to
     * another node (HIL-976).
     *
     * The leader's registry moved an agent this node still runs, and nobody told this node to
     * stop it: two live copies write the same collection, and since HIL-913 the RT owner guard
     * reads the shared agent id as a move rather than a conflict. The node does not judge — the
     * view may be older than the registry it was drawn from — it hands the leader the same
     * report it sends on a new link, and {@see onPlacementReport()} stops whichever copy the
     * registry does not name.
     *
     * The snapshot is COMPLETE, never just the disputed agents: the leader reads a report in
     * both directions, and {@see reconcileMissingAgents()} would re-place every started agent
     * of this node the frame left out. Repeats are not remembered: the view is published only on
     * change and the stop removes the agent from the hosted set, so the disagreement lives for
     * one exchange; the one repeat — a relinking node, whose handshake report and view both
     * speak — costs the leader a second stop, which is a no-op on a stopped agent.
     *
     * @param string $leaderNodeId Id of the leader whose view was just taken
     * @throws PeerTransportException When the leader's snapshot metadata is invalid
     */
    private function reportAgentsPlacedElsewhere(string $leaderNodeId): void
    {
        $placedElsewhere = false;
        foreach (array_keys($this->hosted) as $agentId) {
            $viewNodeId = $this->placementView[$agentId] ?? null;
            if ($viewNodeId === null || $viewNodeId === $this->selfNodeId) {
                continue;
            }

            Logger::info(
                "Placement view of leader '{$leaderNodeId}' puts '{$agentId}' on node '{$viewNodeId}' while this node hosts it;"
                . ' reporting what this node hosts',
            );
            $placedElsewhere = true;
        }

        if ($placedElsewhere) {
            $this->mesh->sendToNode($leaderNodeId, new PeerPlacementReportDTO($this->hostedEntries(), $this->placementSnapshot()));
        }
    }

    /**
     * Leader side: rebuilds the placement view on winning a term.
     *
     * A fresh leader seeds a new original with its own hosted agents and queries the mesh.
     * Its retained copy competes with report snapshots; only the freshest complete donor is
     * imported after all live reports and the existing offline/self-fence grace.
     *
     * A winning node answers to nobody. Any self-fence armed against its former leader, or by a
     * quorum it has since regained, is canceled before this method records the hosted agents as
     * started in the new registry.
     *
     * Until the rebuild is settled the leader places nothing (HIL-1217, HIL-446): it
     * waits for the report of every node online to it, and out the failover grace of every node
     * that went away less than that grace ago - a leader cut off from the majority stops its work
     * only that long after it lost its quorum, so a copy placed sooner would run beside the one it
     * still runs. A known record and the final report cannot bypass snapshot import.
     *
     * Waiting diagnoses and the local retry schedule are rebuilt from the winning copy.
     *
     * @param float $now Local monotonic observation in seconds
     * @param int $term Consensus term, defaulting to zero for older isolated fixtures
     * @throws EventLoopException When a native placement deadline cannot be armed
     */
    public function onBecameLeader(float $now, int $term = 0): void
    {
        if ($this->isLeader && $this->leaderTerm !== $term) {
            $this->refusePlacementAskers();
        }
        ++$this->authorityGeneration;
        $this->deferredPlacementReports = [];
        $this->clearLeaderTimers();
        $this->failoverDeadlines = [];
        $this->placementAckDeadlines = [];
        $this->peerStops = [];
        $this->retireStopOrders();
        $this->cleanupStops = [];
        $this->receivedStops = [];
        $this->placementAttempts = [];
        $this->issuingOrders = [];
        $this->markPlacementReady();
        $this->isLeader = true;
        $this->leaderTerm = $term;
        $this->placingAuthorityTerm = $term;
        $this->placingAuthorityNodeId = $this->selfNodeId;
        $this->snapshotRevisionOffset = 0;
        $this->candidateView = null;
        if ($this->selfFenceDeadline !== null) {
            Logger::info('Self-fence called off: this node leads now');
            $this->selfFenceDeadline = null;
            $this->cancelTimer(PlacementDuty::SelfFence, $this->selfNodeId);
            $this->selfFenceCause = null;
        }
        $this->placingLeaderId = null;
        $this->registry->clear();
        $this->retryAt = [];
        $this->retryTriggers = [];
        $this->afterStopTargets = [];
        $this->heldNamedPlacements = [];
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
        foreach ($this->hosted as $record) {
            $this->registry->put($record);
        }

        $this->awaitRebuild($now);
        $this->rejoinQueries = [];
        $query = $this->newPlacementQuery();
        $this->rebuildQueryId = $query->queryId;
        $this->mesh->broadcastToNodes($query);
        $this->holdWake?->__invoke(null);
    }

    /**
     * Lists what a fresh leader's rebuild waits for: the report of every node online to it, and
     * the failover grace of every node that went away less than that grace ago.
     *
     * @param float $now Local monotonic observation in seconds
     */
    private function awaitRebuild(float $now): void
    {
        $this->rebuildAwaited = [];
        foreach ($this->mesh->onlineNodeIds() as $nodeId) {
            if ($nodeId !== $this->selfNodeId) {
                $this->rebuildAwaited[$nodeId] = null;
            }
        }

        foreach ($this->offlineSince as $nodeId => $since) {
            if ($nodeId !== $this->selfNodeId
                && !array_key_exists($nodeId, $this->rebuildAwaited)
                && $now < $since + $this->failoverGraceSec) {
                $this->rebuildAwaited[$nodeId] = $since + $this->failoverGraceSec;
            }
        }

        foreach ($this->rebuildAwaited as $nodeId => $deadline) {
            $this->armTimer(PlacementDuty::Rebuild, (string)$nodeId, $deadline);
        }
        $this->rebuildPending = $this->rebuildAwaited !== [] || $this->retainedSnapshot !== null;
        if ($this->rebuildAwaited !== []) {
            Logger::info('Placement rebuild: ' . count($this->rebuildAwaited) . ' node(s) to account for their agents'
                . ' before new work is placed: ' . implode(', ', array_keys($this->rebuildAwaited)));
        }
    }

    /**
     * Leader side: drops the placement view on losing leadership.
     *
     * The node keeps hosting the agents it was placed with — they are data-plane and run
     * on regardless of who leads — but it no longer owns the cluster-wide view, which the
     * next leader rebuilds from the mesh. Any pending failover timers, placement-ack waits,
     * placement-ask waiters, the last refusals and the rebuild with what it held drop with the
     * view; the next leader
     * re-derives them from its own rebuilt placements. When each node went away is kept: it is
     * what this node needs should it win the next term.
     *
     * The coordinator publishes the loss in membership after placement has released its duties.
     * Nodes that took work from this leader fence it when they receive its claim (HIL-1287).
     * The last complete original is retained before clearing; an unfinished rebuild does not
     * replace the previously retained complete copy.
     *
     * @throws PeerTransportException When the leader's snapshot metadata is invalid
     */
    public function onLostLeadership(): void
    {
        if ($this->isLeader) {
            $this->retainedSnapshot = $this->placementSnapshot();
            ++$this->authorityGeneration;
            $this->retirePlacementProofs();
        }
        $this->isLeader = false;
        $this->placementAttempts = [];
        $this->issuingOrders = [];
        $this->clearLeaderTimers();
        $this->registry->clear();
        $this->restartsElsewhere = [];
        $this->restartsInPlace = [];
        $this->failoverDeadlines = [];
        $this->placementAckDeadlines = [];
        $this->peerStops = [];
        $this->retireStopOrders();
        $this->cleanupStops = [];
        $this->refusePlacementAskers();
        $this->lastPlacementRefusals = [];
        $this->retryAt = [];
        $this->retryTriggers = [];
        // The rebuild was this term's; the next leader lists its own.
        $this->rebuildAwaited = [];
        $this->rebuildQueryId = null;
        $this->rejoinQueries = [];
        $this->rebuildPending = false;
        $this->heldOnDemand = [];
        $this->afterStopTargets = [];
        $this->heldNamedPlacements = [];
        // Publishing stops; the complete copy stays available to inspect and hosted reports.
        $this->publishedViewRevision = null;
    }

    /**
     * Reacts to a node going offline: schedules failover and, if isolated, arms self-fence.
     *
     * Leader side — for every placed agent the offline node hosted, arms a failover deadline
     * one grace period out, absorbing a brief flap before {@see tick()} re-places it. Node
     * side — if this node does not lead and the offline node is the leader it answers to (the
     * one that placed its work or took it over with a rebuild query), arms the self-fence
     * deadline so those agents stop before the leader could start copies elsewhere.
     * Both are idempotent: a deadline already armed is left as it stands.
     *
     * Every node remembers when the node went away, so that winning a term later it knows whose
     * failover grace its rebuild has to wait out; a leader whose rebuild waits for this node's
     * report waits out that grace instead, from now (HIL-1217).
     *
     * @param string $nodeId Node id the transport just marked offline
     * @param float $now Local monotonic observation in seconds
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    public function noteNodeOffline(string $nodeId, float $now): void
    {
        unset($this->rejoinQueries[$nodeId]);
        if (!isset($this->offlineSince[$nodeId]) && $nodeId === $this->placingLeaderId) {
            // A replacement preserving the peer turn does not call this hook. A true
            // departure leaves the old stop debt local and the next link asks anew.
            ++$this->authorityGeneration;
            $this->retirePlacementProofs();
            $this->deferredPlacementReports = [];
            $this->placementHints = [];
            $this->signalStartHints = [];
        }
        $this->offlineSince[$nodeId] ??= $now;
        foreach ($this->restartsElsewhere as $agentId => $restart) {
            if ($restart['direct'] || (!$restart['placing'] && $restart['host'] !== $nodeId)
                || ($restart['placing'] && $restart['target'] !== $nodeId)) {
                continue;
            }
            unset($this->restartsElsewhere[$agentId]);
            $this->forgetPeerStop($agentId);
            $record = $this->registry->get($agentId);
            if ($record !== null) {
                $this->restartSink->onRestartNotPlaced(
                    $record->agentType,
                    $record->agentIndex,
                    "node {$nodeId} went silent during the restart",
                );
            }
        }
        if (!isset($this->offlineSince[$nodeId])) {
            return;
        }
        if ($this->isLeader && array_key_exists($nodeId, $this->rebuildAwaited) && $this->rebuildAwaited[$nodeId] === null) {
            $this->rebuildAwaited[$nodeId] = $this->offlineSince[$nodeId] + $this->failoverGraceSec;
            $this->armTimer(PlacementDuty::Rebuild, $nodeId, $this->rebuildAwaited[$nodeId]);
        }

        if ($this->isLeader) {
            foreach ($this->registry->all() as $record) {
                if ($record->nodeId === $nodeId) {
                    $this->armFailover($record->agentId(), $nodeId);
                }
            }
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
        $this->signalStartHints = [];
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
     * places nothing, and Failed records keep their five-second interval.
     * A node a fresh leader's rebuild waited out the grace of is waited for by its report again,
     * which it sends on the link that brought it back (HIL-1217).
     *
     * @param string $nodeId Node id the transport just marked online
     * @param float $now Local monotonic observation in seconds
     * @throws EventLoopException When a native placement deadline cannot be armed
     */
    public function noteNodeOnline(string $nodeId, float $now): void
    {
        unset($this->offlineSince[$nodeId]);
        $this->holdWake?->__invoke(null);
        if (array_key_exists($nodeId, $this->rebuildAwaited)) {
            $this->rebuildAwaited[$nodeId] = null;
            $this->cancelTimer(PlacementDuty::Rebuild, $nodeId);
        }

        $this->callOffLossOf($nodeId);
        if ($this->isLeader) {
            $this->wakeUnplaced($now, self::RETRY_NODE_ONLINE);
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
        }
    }

    /** @param string $nodeId Placing master whose timely return ended isolation */
    private function disarmIsolation(string $nodeId): void
    {
        Logger::info("Self-fence disarmed: placing leader '{$nodeId}' is back before the grace elapsed");
        $this->selfFenceDeadline = null;
        $this->cancelTimer(PlacementDuty::SelfFence, $this->selfNodeId);
        $this->selfFenceCause = null;
    }

    /** @param string $nodeId Returning host whose loss armed isolation or failover */
    private function callOffLossOf(string $nodeId): void
    {
        if ($this->selfFenceDeadline !== null && $nodeId === $this->placingLeaderId && !$this->usesMembershipLeadership()) {
            $this->disarmIsolation($nodeId);
        }
        if (!$this->isLeader) {
            return;
        }

        $calledOff = 0;
        foreach ($this->registry->all() as $record) {
            if ($record->nodeId === $nodeId && isset($this->failoverDeadlines[$record->agentId()])) {
                unset($this->failoverDeadlines[$record->agentId()]);
                $this->cancelTimer(PlacementDuty::Failover, $record->agentId());
                $calledOff++;
            }
        }

        if ($calledOff > 0) {
            Logger::info("Failover of {$calledOff} agent(s) on '{$nodeId}' called off: the node is back before the grace elapsed");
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
        $this->deferredPlacementReports = [];
        $this->signalStartHints = [];
        $this->placingLeaderId = $leaderNodeId;
        $this->placingAuthorityTerm = $term;
        $this->receivedStops = array_filter($this->receivedStops, static fn(PeerStopAgentDTO $stop): bool => $stop->authorityTerm === $term);
        $this->placingAuthorityNodeId = $leaderNodeId;
        $this->markPlacementReady();
        $this->holdWake?->__invoke(null);
    }

    /**
     * Advances failover, acknowledgement and self-fence timers, settles the rebuild, and retries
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
     * @return bool Whether the old guarded pass still owns this authority and native binding
     */
    private function isCurrentPass(int $authority): bool
    {
        return $authority === $this->authorityGeneration
            && (!$this->dispatching || ($this->eventLoop !== null && $this->dispatchBinding === $this->bindingGeneration));
    }

    /** @return bool Due duties that the current rebuild barrier permits */
    private function hasRunnableTimers(): bool
    {
        return (!$this->rebuildPending && $this->retryRegistrations !== [])
            || ($this->readyTimers[PlacementDuty::Rebuild->value] ?? []) !== []
            || ($this->readyTimers[PlacementDuty::Acknowledgement->value] ?? []) !== []
            || ($this->readyTimers[PlacementDuty::SelfFence->value] ?? []) !== []
            || (!$this->rebuildPending && (($this->readyTimers[PlacementDuty::Failover->value] ?? []) !== []
                || ($this->readyTimers[PlacementDuty::Retry->value] ?? []) !== []));
    }

    /**
     * @param PlacementDuty $duty Exact owner phase
     * @param string $key Agent or node address
     * @param ?float $at Original due, null to retire the request
     * @param bool $reportRetryFailure Whether the active attempt must also receive its registration error
     * @throws EventLoopException When the native deadline cannot be armed
     */
    private function armTimer(PlacementDuty $duty, string $key, ?float $at, bool $reportRetryFailure = false): void
    {
        $timer = $this->timers[$duty->value][$key] ?? null;
        if ($at === null || $timer?->at !== $at) {
            $this->cancelTimer($duty, $key);
            if ($at === null) {
                return;
            }
            $timer = new PlacementTimer($at);
            $this->timers[$duty->value][$key] = $timer;
        }
        $failure = $this->registerTimer($duty, $key, $timer);
        if ($reportRetryFailure && $failure !== null) {
            throw $failure;
        }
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
        $authority = $this->authorityGeneration;
        $binding = $this->bindingGeneration;
        if ($duty === PlacementDuty::Retry && ($this->retryRegistrations[$key] ?? null) === [$timer, $authority, $binding]) {
            return null;
        }
        try {
            $this->bindTimer($duty, $key, $timer);
        } catch (EventLoopException $failure) {
            if ($duty !== PlacementDuty::Retry || $failure instanceof EventLoopPollException) {
                throw $failure;
            }
            $error = new PlacementRetryRegistrationException($key, $timer, $failure, $authority, $binding);
            if ($this->ownsRetryRegistration($key, $timer, $authority, $binding)
                && !$this->restoreRetryTimer($key, $timer)
                && $this->ownsRetryRegistration($key, $timer, $authority, $binding)) {
                $this->retryRegistrations[$key] = [$timer, $authority, $binding];
                $this->markPlacementReady();
            }
            return $error;
        }
        return null;
    }

    /**
     * @param string $key Address that requested a native retry
     * @param PlacementTimer $timer Exact logical request
     * @param int $authority Placement authority at registration
     * @param int $binding Event-loop generation at registration
     * @return bool Whether this registration still serves the same waiting placement
     */
    private function ownsRetryRegistration(string $key, PlacementTimer $timer, int $authority, int $binding): bool
    {
        $record = $this->registry->get($key);
        return $this->isLeader && $authority === $this->authorityGeneration && $binding === $this->bindingGeneration
            && ($this->timers[PlacementDuty::Retry->value][$key] ?? null) === $timer && $record !== null && $this->isWaiting($record);
    }

    /**
     * @param string $key Agent whose Retry has no native registration
     * @param PlacementTimer $timer Exact remaining duty
     * @return bool Whether a native handle or an addressed ready slot took the duty
     * @throws EventLoopPollException When the native poll fails
     */
    private function restoreRetryTimer(string $key, PlacementTimer $timer): bool
    {
        if (!$this->rebuildPending && $timer->at <= $this->placementTime()) {
            $this->readyTimers[PlacementDuty::Retry->value][$key] = $timer;
            $this->markPlacementReady();
            return true;
        }
        try {
            $this->bindTimer(PlacementDuty::Retry, $key, $timer);
            return true;
        } catch (EventLoopPollException $poll) {
            throw $poll;
        } catch (EventLoopException $registration) {
            Logger::warning("Placement retry timer for {$key} failed: {$registration->getMessage()}");
            return false;
        }
    }

    /** Retires the exact obligation after its final attempt, before publishing any remaining diagnosis. */
    private function finishRetryRegistration(): void
    {
        // Consume the original registry notification before retiring its last source.
        $key = array_key_first($this->retryRegistrations);
        if ($key === null || $this->rebuildPending || isset($this->dirtyAgents[$key])) {
            return;
        }
        [$timer, $authority, $binding] = $this->retryRegistrations[$key];
        unset($this->retryRegistrations[$key]);
        $agentId = (string)$key;
        if ($this->ownsRetryRegistration($agentId, $timer, $authority, $binding)
            && !$this->restoreRetryTimer($agentId, $timer)
            && $this->ownsRetryRegistration($agentId, $timer, $authority, $binding)) {
            $record = $this->registry->get($agentId);
            if ($timer->handle === null && !isset($this->readyTimers[PlacementDuty::Retry->value][$agentId])) {
                $this->cancelTimer(PlacementDuty::Retry, $agentId);
                unset($this->retryAt[$agentId], $this->retryTriggers[$agentId]);
                $this->answerPlacementDiagnosis($record);
            }
        }
    }

    /**
     * @param PlacementDuty $duty Exact owner phase
     * @param string $key Agent or node address
     * @param PlacementTimer $timer Exact logical request incarnation
     * @throws EventLoopException When the original deadline cannot be armed
     */
    private function bindTimer(PlacementDuty $duty, string $key, PlacementTimer $timer): void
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
                && ($duty !== PlacementDuty::Retry || $placement->authorityGeneration === $authority)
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
            || ($duty === PlacementDuty::Retry && $authority !== $this->authorityGeneration) || $timer->handle !== null) {
            $handle->close();
            return;
        }
        $timer->handle = $handle;
    }

    /**
     * @param string $agentId Address whose attempt reached the retry deadline
     * @param PlacementRetryRegistrationException $failure Exact registration interrupted during this attempt
     * @param ?PlacementVerdictSink $immediateVerdict Local recipient for a synchronous ask
     * @param ?Closure(Throwable, bool): void $onAttemptFailure Live caller's disposition after the retry or verdict took ownership
     * @throws Throwable When the error belongs to another attempt, the native poll fails, or the live caller propagates it
     */
    private function answerRetryRegistrationFailure(string $agentId, PlacementRetryRegistrationException $failure,
        ?PlacementVerdictSink $immediateVerdict = null, ?Closure $onAttemptFailure = null): void
    {
        if ($failure->agentId !== $agentId) {
            throw $failure;
        }
        $record = $this->registry->get($agentId);
        if (!$this->ownsRetryRegistration($agentId, $failure->timer, $failure->authority, $failure->binding)) {
            $onAttemptFailure?->__invoke($failure->getPrevious(), true);
            return;
        }
        $waiters = $this->placementVerdictWaiters[$agentId] ?? [];
        if ($onAttemptFailure !== null && count($waiters) === 1 && isset($waiters[0])
            && !$this->awaitsPeerPlacement?->__invoke($agentId)) {
            $onAttemptFailure($failure->getPrevious(), false);
            $onAttemptFailure = null;
        }
        $this->answerPlacementDiagnosis($record, $immediateVerdict);
        $onAttemptFailure?->__invoke($failure->getPrevious(), true);
    }

    /**
     * @param PlacementDuty $duty Exact owner phase
     * @param string $key Retiring request address
     */
    private function cancelTimer(PlacementDuty $duty, string $key): void
    {
        if ($duty === PlacementDuty::Retry) {
            unset($this->retryRegistrations[$key]);
        }
        ($this->timers[$duty->value][$key] ?? null)?->handle?->close();
        unset($this->timers[$duty->value][$key], $this->readyTimers[$duty->value][$key]);
    }

    private function clearLeaderTimers(): void
    {
        foreach ([PlacementDuty::Rebuild, PlacementDuty::Failover, PlacementDuty::Retry, PlacementDuty::Acknowledgement] as $duty) {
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
            $this->dirtyAgents[$agentId] ??= ++$this->dirtySequence;
            $stop = $this->peerStops[$agentId] ?? null;
            if ($stop !== null) {
                $record = $this->registry->get($agentId);
                $this->indexStop($stop, $stop->matches($record) && $record->state !== PlacementState::Refused ? $stop->packedOrder : null);
            }
        } elseif ($this->registry->count() === 0) {
            $this->retireStopOrders();
            $this->resetAgents += $this->indexedAgents;
        }
        $this->markPlacementReady();
    }

    /**
     * @param float $now Guarded discovery time, shared by ACK and retry derivation
     * @throws EventLoopException When an addressed native deadline cannot be armed
     */
    private function reconcileRegistry(float $now): void
    {
        $remaining = self::SCHEDULING_PORTION_SIZE;
        while ($remaining-- > 0) {
            $key = array_key_first($this->resetAgents) ?? array_key_first($this->dirtyAgents);
            if ($key === null) {
                break;
            }
            unset($this->resetAgents[$key], $this->dirtyAgents[$key]);
            $agentId = (string)$key;
            $record = $this->registry->get($agentId);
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
            $this->reconcileAcknowledgement($agentId, $record, $now);
            if ($this->isLeader && $record !== null && $this->isWaiting($record)) {
                $this->reconcileWaitingRetry($record, $now);
            } elseif ($this->isLeader && $record?->state === PlacementState::Started && $record->nodeId !== null) {
                $this->placementStarted($agentId, $record->nodeId);
            } elseif ($this->isLeader && $record?->state === PlacementState::Placing) {
                // The timer sleeps; Started still owes the original attempt its resumed fact.
                $this->cancelTimer(PlacementDuty::Retry, $agentId);
            } else {
                unset($this->retryAt[$agentId], $this->retryTriggers[$agentId]);
                $this->cancelTimer(PlacementDuty::Retry, $agentId);
            }
            $failover = $this->failoverDeadlines[$agentId] ?? null;
            if ($failover !== null && !$this->matchesFailover($agentId, $failover, $record)) {
                unset($this->failoverDeadlines[$agentId]);
                $this->cancelTimer(PlacementDuty::Failover, $agentId);
            }
        }
    }

    /**
     * @param string $agentId Agent whose host was lost
     * @param string $nodeId Lost host
     * @throws EventLoopException When the isolation deadline cannot be armed
     */
    private function armFailover(string $agentId, string $nodeId): void
    {
        $since = $this->offlineSince[$nodeId] ?? null;
        $record = $this->registry->get($agentId);
        if (!$this->isLeader || $since === null || $record?->nodeId !== $nodeId || isset($this->failoverDeadlines[$agentId])) {
            return;
        }
        $cancellation = $record->state === PlacementState::Stopped ? $record : null;
        $stop = $cancellation === null ? null : ($this->peerStops[$agentId] ?? null);
        if (!$record->state->hostsAgent() && !$stop?->matches($cancellation)) {
            return;
        }
        $deadline = $since + $this->failoverGraceSec;
        $this->failoverDeadlines[$agentId] = new PlacementFailover($nodeId, $deadline, $cancellation, $stop);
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
        if ($record?->nodeId !== $armed->nodeId || !isset($this->offlineSince[$armed->nodeId])) {
            return false;
        }
        return $armed->cancellation === null
            ? $record->state->hostsAgent()
            : $record === $armed->cancellation && ($this->peerStops[$agentId] ?? null) === $armed->stop;
    }

    /**
     * @param string $agentId Changed address
     * @param ?PlacementRecord $record Current registry incarnation
     * @param float $now First guarded observation of a new ACK wait
     * @throws EventLoopException When a new native acknowledgement deadline cannot be armed
     */
    private function reconcileAcknowledgement(string $agentId, ?PlacementRecord $record, float $now): void
    {
        $stop = $this->peerStops[$agentId] ?? null;
        if (!$stop?->matches($record)) {
            $this->forgetPeerStop($agentId);
            $stop = null;
        }
        if (!$this->isLeader || $record === null || $record->nodeId === null || $record->state === PlacementState::Refused
            || ($stop === null && $record->state !== PlacementState::Placing)) {
            unset($this->placementAckDeadlines[$agentId]);
            $this->cancelTimer(PlacementDuty::Acknowledgement, $agentId);
            return;
        }
        $armed = $this->placementAckDeadlines[$agentId] ?? null;
        if ($armed === null || $armed->stop !== $stop || !$armed->matches($record)) {
            $this->cancelTimer(PlacementDuty::Acknowledgement, $agentId);
            $armed = new PlacementAcknowledgement(
                $record->nodeId, $stop === null ? $record->state : PlacementState::Stopped,
                $now + $this->placementAckTimeoutSec, $record->placementId, $stop,
            );
            $this->placementAckDeadlines[$agentId] = $armed;
        }
        $this->armTimer(PlacementDuty::Acknowledgement, $agentId, $armed->asked ? null : $armed->deadline);
    }

    /**
     * @param float $now Actual source fact time
     * @param string $trigger Capacity or online fact
     */
    private function queueCapacityWake(float $now, string $trigger): void
    {
        if ($this->capacityWakeAt === null && $this->capacityCohort === []) {
            $this->capacityWakeAt = $now;
            $this->capacityWakeTrigger = $trigger;
            $this->capacityPrepareThrough = $this->dirtySequence;
        } else {
            $this->capacityFollowupAt = $now;
            $this->capacityFollowupTrigger = $trigger;
            $this->capacityFollowupThrough = $this->dirtySequence;
        }
        $this->markPlacementReady();
    }

    /**
     * @param float $now Current guarded placement time
     * @throws EventLoopException When a waiting record's native retry cannot be armed
     */
    private function advanceCapacityCohort(float $now): void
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
        while ($remaining-- > 0 && ($key = array_key_first($this->capacityCohort)) !== null) {
            unset($this->capacityCohort[$key]);
            $record = $this->registry->get((string)$key);
            if (!$this->isLeader || $record?->state !== PlacementState::Unplaced) {
                continue;
            }
            $this->retryAt[$key] = min($this->retryAt[$key] ?? $now + self::PLACEMENT_RETRY_INTERVAL_SEC, $this->capacityCohortAt);
            $this->retryTriggers[$key] = $this->capacityCohortTrigger;
            $this->armTimer(PlacementDuty::Retry, (string)$key, $this->retryAt[$key]);
        }
        if ($this->capacityCohort === [] && $this->capacityWakeAt === null && $this->capacityFollowupAt !== null) {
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
     */
    private function advancePlacement(float $now, bool $native = false): void
    {
        $generation = $this->authorityGeneration;
        if ($native && !$this->rebuildPending) {
            $this->finishRetryRegistration();
        }
        $this->confirmCandidateView();
        if (!$this->isCurrentPass($generation)) {
            return;
        }
        // Import first: no failover, request or automatic retry can outrun inherited cancellation.
        $this->settleRebuild($now, $native);
        if (!$this->isCurrentPass($generation)) {
            return;
        }
        if (!$this->rebuildPending) {
            $keys = $native ? $this->consumeReadyTimers(PlacementDuty::Failover) : array_keys($this->failoverDeadlines);
            foreach ($keys as $key) {
                $agentId = (string)$key;
                $armed = $this->failoverDeadlines[$agentId] ?? null;
                if (!$this->isCurrentPass($generation) || !$this->isLeader || $this->rebuildPending) {
                    break;
                }
                if ($armed !== null && $now >= $armed->deadline) {
                    unset($this->failoverDeadlines[$agentId]);
                    $this->cancelTimer(PlacementDuty::Failover, $agentId);
                    if ($this->matchesFailover($agentId, $armed, $this->registry->get($agentId))) {
                        if ($armed->cancellation !== null) {
                            $this->confirmCanceledStop($agentId, $armed->nodeId);
                        } else {
                            $this->failOver($agentId, $armed->nodeId);
                        }
                    }
                }
            }
        }

        if (!$this->isCurrentPass($generation)) {
            return;
        }
        if ($native) {
            $this->reconcileRegistry($now);
            $this->advanceCapacityCohort($now);
        }
        $this->retryWaiting($now, $native);
        if (!$this->isCurrentPass($generation)) {
            return;
        }

        // Discover ACK waits after failover, against the host the current record names.
        $this->sweepPlacementAcks($now, $native);
        if (!$this->isCurrentPass($generation)) {
            return;
        }

        if ($this->selfFenceDeadline !== null && $now >= $this->selfFenceDeadline) {
            $cause = $this->selfFenceCause;
            $this->selfFenceDeadline = null;
            $this->selfFenceCause = null;
            $this->cancelTimer(PlacementDuty::SelfFence, $this->selfNodeId);
            $this->selfFence($cause);
        }
        if (!$this->isCurrentPass($generation)) {
            return;
        }

        $this->sendDeferredPlacementReport();
        if ($this->isCurrentPass($generation) && (!$native || ($this->dirtyAgents === [] && $this->resetAgents === []))) {
            $this->publishPlacementView();
        }
    }

    /**
     * Strikes the failover graces a fresh leader's rebuild has waited out, and once nothing is
     * left to wait for, says so and places the addressed agents it held meanwhile (HIL-1217).
     *
     * The held agents go through {@see placeOnDemand()}, so the nodes that asked for them are
     * answered from there, exactly as they would have been had the rebuild not held them.
     *
     * @param float $now Local monotonic observation in seconds
     * @param bool $native Whether only addressed due work may advance
     */
    private function settleRebuild(float $now, bool $native = false): void
    {
        $keys = $native ? $this->consumeReadyTimers(PlacementDuty::Rebuild) : array_keys($this->rebuildAwaited);
        foreach ($keys as $key) {
            $nodeId = (string)$key;
            $deadline = $this->rebuildAwaited[$nodeId] ?? null;
            if ($deadline !== null && $now >= $deadline) {
                unset($this->rebuildAwaited[$nodeId]);
                $this->cancelTimer(PlacementDuty::Rebuild, $nodeId);
            }
        }

        if (!$this->rebuildPending || $this->rebuildAwaited !== [] || $this->localStops !== []) {
            return;
        }

        $generation = $this->authorityGeneration;
        $this->inheritPlacementSnapshot($now);
        if (!$this->isLeader || !$this->isCurrentPass($generation)) {
            return;
        }
        $this->rebuildPending = false;
        $this->rebuildQueryId = null;
        $this->holdWake?->__invoke(null);
        if (!$this->isLeader || !$this->isCurrentPass($generation)) {
            return;
        }
        Logger::info('Placement rebuild settled: every node accounted for its agents');
        $named = $this->heldNamedPlacements;
        $held = $this->heldOnDemand;
        $this->heldNamedPlacements = [];
        $this->heldOnDemand = [];
        foreach ($named as $record) {
            if (!$this->isLeader || !$this->isCurrentPass($generation)) {
                return;
            }
            $existing = $this->registry->get($record->agentId());
            if ($existing?->state->hostsAgent() || $existing?->state === PlacementState::Refused) {
                continue;
            }
            try {
                $this->placeAgentOnNode($record->agentType, $record->agentIndex, $record->nodeId,
                    onAttemptFailure: static fn (Throwable $e) => Logger::warning(
                        "Held placement for {$record->agentId()} failed: {$e->getMessage()}",
                    ));
            } catch (PlacementRetryRegistrationException $failure) {
                $this->answerRetryRegistrationFailure($record->agentId(), $failure);
            } catch (EventLoopException $e) {
                throw $e;
            } catch (Throwable $e) {
                Logger::warning("Held placement of '{$record->agentId()}' failed: {$e->getMessage()}");
            }
        }
        foreach ($held as ['agentType' => $agentType, 'agentIndex' => $agentIndex]) {
            if (!$this->isLeader || !$this->isCurrentPass($generation)) {
                return;
            }
            $this->placeOnDemand($agentType, $agentIndex);
        }
    }

    /**
     * Imports intent from one complete donor only after real hosts and their isolation grace
     * have been accounted for. Snapshot addresses never prove that an instance is alive.
     *
     * @param float $now Settlement time, shared by the rebuilt retry schedule
     */
    private function inheritPlacementSnapshot(float $now): void
    {
        $generation = $this->authorityGeneration;
        $snapshot = $this->retainedSnapshot;
        if ($snapshot !== null) {
            foreach ($snapshot->records as $record) {
                $this->observePlacementId($record->placementId);
                if (!$this->isLeader || !$this->isCurrentPass($generation)) {
                    return;
                }
                $agentId = $record->agentId();
                $live = $this->registry->get($agentId);
                // A cancellation or truth-source verdict made in this rebuild remains final.
                if ($live?->state === PlacementState::Stopped || $live?->state === PlacementState::Refused) {
                    continue;
                }
                if (($record->state === PlacementState::Stopped || $record->state === PlacementState::Refused)
                    && $live?->placementId !== null && !$live->placementId->equals($record->placementId)) {
                    continue;
                }
                if ($record->state === PlacementState::Stopped) {
                    $host = $live !== null && $live->state->hostsAgent() ? $live->nodeId : null;
                    $this->registry->put(new PlacementRecord(
                        $record->agentType, $record->agentIndex, $host, PlacementState::Stopped,
                        placementId: $live?->placementId ?? $record->placementId,
                    ));
                    unset($this->lastPlacementRefusals[$agentId], $this->retryAt[$agentId], $this->retryTriggers[$agentId]);
                    if ($host !== null) {
                        $this->revokeOnNode($record->agentType, $record->agentIndex, $host,
                            $host === $this->selfNodeId ? $this->localCancellationCompleted($agentId) : null,
                        );
                        if (!$this->isLeader || !$this->isCurrentPass($generation)) {
                            return;
                        }
                    }
                    continue;
                }
                if ($record->state === PlacementState::Refused) {
                    // A same-term restart retains the verdict; only a new term re-evaluates it.
                    if ($snapshot->term === $this->leaderTerm) {
                        $this->registry->put($record);
                        unset($this->lastPlacementRefusals[$agentId]);
                        if ($live !== null && $live->state->hostsAgent() && $live->nodeId !== null) {
                            $this->revokeOnNode($record->agentType, $record->agentIndex, $live->nodeId);
                        }
                    }
                    continue;
                }
                if ($live !== null) {
                    continue;
                }
                $this->registry->put($record->state->hostsAgent() ? $record->withState(PlacementState::Unplaced) : $record);
            }
        }

        if (!$this->isLeader || !$this->isCurrentPass($generation)) {
            return;
        }
        $waiting = 0;
        $this->clearTimers(PlacementDuty::Retry);
        $this->retryAt = [];
        $this->retryTriggers = [];
        foreach ($this->registry->all() as $record) {
            if (!$this->isWaiting($record)) {
                continue;
            }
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
            $waiting++;
        }
        $this->capacityReleaseRevision = $this->registry->capacityReleaseRevision();
        if ($snapshot !== null && $snapshot->leaderNodeId === $this->selfNodeId && $snapshot->term === $this->leaderTerm) {
            $this->snapshotRevisionOffset = max(0, $snapshot->revision + 1 - $this->registry->revision());
        }
        Logger::info("Placement queue recovered: {$waiting} waiting agent(s)");
    }

    /**
     * Tells whether a fresh leader's unsettled rebuild holds back the placement of an agent.
     *
     * Even a known record or the final report must wait for the complete snapshot import.
     *
     * @return bool True when the agent has to wait for the rebuild to settle
     */
    private function rebuildHolds(): bool
    {
        return $this->rebuildPending;
    }

    /**
     * Gives Placing records and unacknowledged explicit stops a deadline, then queries the host.
     * A queried report omitting canceled work confirms the stop and releases only newer demand.
     *
     * A placement frame that never came back leaves the record waiting for a status that has no
     * other way out: the node may have been recreated before it answered, and a rejoin inside
     * `CLUSTER_FAILOVER_GRACE_MS` clears the failover deadline without ever judging the
     * `Placing`. So the wait gets `CLUSTER_PLACEMENT_ACK_TIMEOUT_MS`, and what the timeout
     * fires is a {@see PeerPlacementQueryDTO} — a question, not an action. The answer travels
     * the path that already exists ({@see onPlacementReport()} and
     * {@see reconcileMissingAgents()}): the node names the agent and the record becomes
     * `Started`; it does not and the record is forgotten and re-placed. Re-placing on the
     * timeout itself was rejected — {@see onAgentStatus()} writes the record by SENDER, so a
     * late `started` from the old node would point the record back at it while the new copy
     * runs unnamed, and two copies is what placement exists to prevent.
     *
     * Arming is derived from changed registry keys in the guarded phase, after failover. Only
     * one query goes out per record — a node that answers nothing has a dead link, and that is
     * `CLUSTER_LINK_TIMEOUT_MS` and failover's case, not this one.
     *
     * @param float $now Local monotonic observation in seconds
     * @param bool $native Whether only addressed due work may advance
     */
    private function sweepPlacementAcks(float $now, bool $native = false): void
    {
        if (!$this->isLeader) {
            return;
        }
        $generation = $this->authorityGeneration;
        $keys = $native ? $this->consumeReadyTimers(PlacementDuty::Acknowledgement) : array_map(
            static fn(PlacementRecord $record): string => $record->agentId(),
            $this->registry->all(),
        );
        $live = [];
        foreach ($keys as $agentId) {
            if (!$this->isLeader || !$this->isCurrentPass($generation)) {
                break;
            }
            $record = $this->registry->get($agentId);
            $armed = $this->placementAckDeadlines[$agentId] ?? null;
            $this->reconcileAcknowledgement($agentId, $record, $now);
            $live[$agentId] = true;
            if ($armed === null || ($this->placementAckDeadlines[$agentId] ?? null) !== $armed
                || $armed->asked || $now < $armed->deadline) {
                continue;
            }

            $armed->asked = true;
            $this->cancelTimer(PlacementDuty::Acknowledgement, $agentId);
            if ($armed->stop !== null) {
                $delivered = $this->sendStopQuery($armed->nodeId, [$armed->stop]);
            } else {
                // Register before entering the port, which may answer synchronously.
                $query = $this->newPlacementQuery();
                $armed->queryId = $query->queryId;
                $delivered = $this->mesh->sendToNode($armed->nodeId, $query);
            }
            $ack = $armed->state === PlacementState::Stopped ? 'Stop' : 'Placement';
            Logger::info("{$ack} ack of '{$agentId}' timed out on node '{$armed->nodeId}'; asking what it hosts"
                . ($delivered ? '' : ' failed: peer send refused'));
        }
        if (!$native && $this->isCurrentPass($generation)) {
            foreach ($this->placementAckDeadlines as $agentId => $armed) {
                if (!isset($live[$agentId])) {
                    unset($this->placementAckDeadlines[$agentId]);
                    $this->cancelTimer(PlacementDuty::Acknowledgement, (string)$agentId);
                }
            }
        }
    }

    /**
     * Trades pictures with a freshly-linked peer: what this node hosts, and — if it leads —
     * where everything runs.
     *
     * Node side is the reconcile-on-rejoin safety net: after a partition a node may still host
     * agents the leader re-placed elsewhere, so on every new link it sends what it hosts and
     * lets the leader ({@see onPlacementReport()}) stop the stale copies. What it sends is a
     * COMPLETE snapshot of its hosted set, which is why the frame goes out even when that set is
     * EMPTY (HIL-719): a node whose container was recreated inside the failover grace hosts
     * nothing, and the silence it used to answer with is exactly what left the leader calling a
     * dead fleet started. Handing over the whole of what one side holds on this hook is what the
     * connection index, the RT claims and the RT snapshots already do. A non-leader peer that
     * receives the report simply ignores it.
     *
     * Leader side hands the newcomer the whole placement view (HIL-668), because that is the one
     * thing the per-tick publish cannot do for it: the publish speaks only on CHANGE, so a node
     * that linked into a quiet cluster would learn nothing until something moved.
     *
     * The leader also asks for the hosted set, taking over the node through the ordinary query
     * handler even when it hosts nothing. Membership supplies the leader id independently.
     *
     * What the peer's departure armed here - the self-fence, the failover - is called off by
     * {@see noteNodeOnline()}, not here. A cut link is no departure, so the handshake that resumes
     * the session of a node still online is no return: the registry does not change and nothing was
     * armed to call off. A node the registry holds offline - its session ended, or it announced its
     * leave - returns through the registry, because nothing but this node's own handshake puts a node
     * back online (HIL-1059).
     *
     * @param string $nodeId Node id of the peer that just handshaked
     * @throws PeerTransportException When the leader's snapshot metadata is invalid
     */
    public function onPeerHandshaked(string $nodeId): void
    {
        $generation = $this->authorityGeneration;
        if ($this->isLeader) {
            $query = $this->newPlacementQuery();
            $this->rejoinQueries[$nodeId] = [$query->queryId, $this->placementSequence];
            // A rejoin reconciles hosted work. When it can also settle a Stop, the
            // query travels in the same outbound turn as its own repeated Stop.
            foreach ($this->placementAckDeadlines as $agentId => $armed) {
                $record = $this->registry->get((string)$agentId);
                if ($armed->stop === null && $armed->asked && $armed->nodeId === $nodeId && $record !== null && $armed->matches($record)) {
                    $armed->queryId = $query->queryId;
                }
            }
            $stops = [];
            $prefix = null;
            $index = $this->rejoinStopOrders[$nodeId] ?? null;
            $indexed = $index?->isCurrent() === true;
            foreach ($this->peerStops as $agentId => $stop) {
                $record = $this->registry->get((string)$agentId);
                if ($stop->nodeId === $nodeId && $stop->matches($record) && $record->state !== PlacementState::Refused) {
                    $stops[] = $stop;
                    if (!$indexed) {
                        // This mandatory correlation walk sees exactly the changes made before a synchronous mesh callback.
                        $prefix ??= $this->newStopPrefix();
                        $prefix->append($stop->packedOrder, PeerStopAgentDTO::MESSAGE_TYPE);
                    }
                }
            }
            if ($stops === []) {
                $this->mesh->sendToNode($nodeId, $query);
            } else {
                if ($prefix === null) {
                    $prefix = $this->newStopPrefix();
                    $index->appendTo($prefix);
                }
                $this->sendStopQuery($nodeId, $stops, $query, $prefix);
            }
            foreach ($this->peerStops as $agentId => $stop) {
                if (!$this->isLeader || !$this->isCurrentPass($generation)) {
                    return;
                }
                $record = $this->registry->get((string)$agentId);
                if ($stop->nodeId === $nodeId && !$stop->sent && $record?->state === PlacementState::Refused && $stop->matches($record)) {
                    $this->revokePeerPlacement($stop->order->agentType, $stop->order->agentIndex, $nodeId);
                }
            }
            foreach ($this->restartsElsewhere as $agentId => $move) {
                if (!$this->isLeader || !$this->isCurrentPass($generation)) {
                    return;
                }
                if (!$move['direct'] || $move['host'] !== $nodeId || ($this->peerStops[$agentId]->sent ?? false)) {
                    continue;
                }
                $record = $this->registry->get($agentId);
                if ($record?->nodeId === $nodeId && $move['order']->equals($record->placementId)) {
                    $this->revokePeerPlacement($record->agentType, $record->agentIndex, $nodeId);
                }
            }
            if ($this->isLeader && $generation === $this->authorityGeneration && !$this->rebuildPending) {
                $snapshot = $this->placementSnapshot();
                if ($snapshot !== null) {
                    $this->mesh->sendToNode($nodeId, new PeerPlacementViewDTO($this->selfNodeId, $this->placementViewAgents(), $snapshot));
                }
            }
        }

        $this->mesh->sendToNode($nodeId, new PeerPlacementReportDTO($this->hostedEntries(), $this->placementSnapshot()));
        $this->holdWake?->__invoke(null);
    }

    /** @param bool $terminal Whether this master gives up its Stop indexes permanently */
    public function retireStopOrders(bool $terminal = false): void
    {
        $this->stopIndexRetired = $this->stopIndexRetired || $terminal;
        if ($this->rejoinStopOrders === []) {
            return;
        }
        $indexes = $this->rejoinStopOrders;
        $this->rejoinStopOrders = [];
        $this->peerCleanup->discard(static function () use (&$indexes): bool {
            array_pop($indexes);
            return $indexes !== [];
        });
    }

    /**
     * @param PlacementStop $stop Original obligation and position
     * @param ?string $order Packed order if eligible for the next rejoin
     */
    private function indexStop(PlacementStop $stop, ?string $order): void
    {
        if ($this->stopIndexRetired) {
            return;
        }
        $node = $stop->nodeId;
        $index = $this->rejoinStopOrders[$node] ?? null;
        if ($index === null) {
            if ($order === null) {
                return;
            }
            $this->rejoinStopOrders[$stop->nodeId] = $index = new PlacementStopIndex($this->peerCleanup);
        }
        if ($index->update($stop->ordinal, $order)) {
            $this->peerCleanup->schedule(function () use ($node, $index): bool {
                if (($this->rejoinStopOrders[$node] ?? null) !== $index) {
                    return false;
                }
                $index->advance();
                if (!$index->isCurrent()) {
                    return true;
                }
                if ($index->isEmpty()) {
                    unset($this->rejoinStopOrders[$node]);
                }
                return false;
            });
        }
    }

    /** @param string $agentId Address whose current Stop obligation is settled */
    private function forgetPeerStop(string $agentId): void
    {
        $stop = $this->peerStops[$agentId] ?? null;
        if ($stop !== null) {
            $this->indexStop($stop, null);
            unset($this->peerStops[$agentId]);
        }
    }

    /** @return PeerPlacementPrefix Numbered turn starting with this leader's authority announcement */
    private function newStopPrefix(): PeerPlacementPrefix
    {
        $prefix = new PeerPlacementPrefix($this->peerCleanup);
        $query = $this->newPlacementQuery();
        $prefix->append($query->toJson(), $query->getType());
        return $prefix;
    }

    /**
     * @param string $nodeId Host that owes the stops
     * @param list<PlacementStop> $stops Exact obligations the following report may settle
     * @param ?PeerPlacementQueryDTO $rejoin Existing rejoin correlation, if any
     * @param ?PeerPlacementPrefix $prefix Complete prefix captured at rejoin, or null for a single retry
     * @return bool Whether the entire sequence entered the host's transport
     */
    private function sendStopQuery(string $nodeId, array $stops, ?PeerPlacementQueryDTO $rejoin = null, ?PeerPlacementPrefix $prefix = null): bool
    {
        if ($prefix === null) {
            $prefix = $this->newStopPrefix();
            $prefix->append($stops[0]->packedOrder, PeerStopAgentDTO::MESSAGE_TYPE);
        }
        $query = new PeerPlacementQueryDTO(
            $rejoin?->queryId ?? RandomHelper::hex(self::QUERY_ID_BYTES), $this->leaderTerm, $prefix,
        );
        foreach ($stops as $stop) {
            $stop->queryId = $query->queryId;
        }
        $sent = $this->mesh->sendToNode($nodeId, $query);
        foreach ($stops as $stop) {
            $stop->sent = $stop->sent || $sent;
            if (!$sent && $stop->queryId === $query->queryId) {
                $stop->queryId = null;
            }
        }
        return $sent;
    }

    /**
     * Correlation needs a collision-resistant id across process restarts. The link already names the trusted peer.
     *
     * @return PeerPlacementQueryDTO Fresh query within the current authority term
     */
    private function newPlacementQuery(): PeerPlacementQueryDTO
    {
        return new PeerPlacementQueryDTO(RandomHelper::hex(self::QUERY_ID_BYTES), $this->leaderTerm);
    }

    /**
     * Leader side: broadcasts the placement view whenever it has changed (HIL-668).
     *
     * Registry writes cue its owner through the internal changed-key callback. Publication
     * follows the current finite mutation cohort, coalescing its changes into a complete view.
     *
     * Registry revision includes diagnoses, waiting work, tombstones and deletions even when
     * addresses stay identical. Silent on an unchanged revision, a follower, or an unfinished
     * rebuild, so a new empty original cannot overwrite retained complete copies prematurely.
     *
     * @throws PeerTransportException When the leader's snapshot metadata is invalid
     */
    private function publishPlacementView(): void
    {
        if (!$this->isLeader || $this->rebuildPending || $this->registry->revision() === $this->publishedViewRevision) {
            return;
        }

        $this->retainedSnapshot = $this->placementSnapshot();
        $this->publishedViewRevision = $this->registry->revision();
        $this->mesh->broadcastToNodes(new PeerPlacementViewDTO($this->selfNodeId, $this->placementViewAgents(), $this->retainedSnapshot));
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
            if (!$record->state->hostsAgent() || $record->nodeId === null) {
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
            return $record->state->hostsAgent() ? $record->nodeId : null;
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
     * @param string $agentId Agent id whose failover grace has elapsed
     * @param string $lostNodeId Node id whose loss armed the deadline
     */
    private function failOver(string $agentId, string $lostNodeId): void
    {
        $record = $this->registry->get($agentId);
        if ($record === null || $record->state->runsNowhere() || $record->nodeId === null) {
            return;
        }

        if ($record->nodeId !== $lostNodeId) {
            Logger::info("Failover: '{$agentId}' already moved from '{$lostNodeId}' onto '{$record->nodeId}'; stale deadline dropped");
            return;
        }

        $move = $this->restartsElsewhere[$agentId] ?? null;
        if (($move['direct'] ?? false) && $move['host'] === $lostNodeId && $move['order']->equals($record->placementId)) {
            unset($this->restartsElsewhere[$agentId]);
            $this->forgetPeerStop($agentId);
            $this->registry->forget($agentId);
            $this->continueDirectMove($record, $move['target']);
            return;
        }

        $generation = $this->authorityGeneration;
        try {
            $required = $this->executor->requiredCapabilities($record->agentType, $record->agentIndex);
            $cost = $this->placementCost($record->agentType, $record->agentIndex);
            $target = $this->pickBestNode($record->agentType, $record->agentIndex, $required, $cost, $record->nodeId);
            if (!$this->isLeader || !$this->isCurrentPass($generation) || $this->registry->get($agentId) !== $record) {
                return;
            }
            if ($target !== null) {
                Logger::info("Failover: re-placing '{$agentId}' from lost node '{$record->nodeId}' onto '{$target}'");
                unset($this->restartsElsewhere[$agentId]);
                $this->forgetPeerStop($agentId);
                if ($record->placementId !== null) {
                    $this->registry->forget($agentId);
                    $this->continueDirectMove($record, $target);
                    return;
                }
                $this->placeAgentOnNode($record->agentType, $record->agentIndex, $target);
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

        if ($this->isLeader && $this->isCurrentPass($generation) && $this->registry->get($agentId) === $record) {
            $this->degrade($record, $failure);
        }
    }

    /**
     * Re-places every agent the leader still tracks on a node whose report did not name it
     * (HIL-719).
     *
     * The other half of {@see failOver()}: both answer "the agent is not where it is written
     * down", one because the node went silent, this one because the node itself said so. A
     * placement report is a complete snapshot, so an agent this leader calls
     * {@see PlacementState::Started} on the reporting node and the snapshot leaves out is not
     * running anywhere — the container came back as a fresh process, faster than the grace that
     * would have noticed it gone. This is the case that used to end in a fleet running nowhere
     * while the leader answered started for the rest of the term.
     *
     * A Started record of the reporting node is judged, and so is a Placing one the leader
     * ALREADY ASKED about ({@see sweepPlacementAcks()}, HIL-930) — that snapshot is the answer
     * to the question, and an answer that does not name the agent says the place frame is not
     * in flight, it is lost. An unasked {@see PlacementState::Placing} is spared exactly as
     * before, because its frame may still be travelling and dropping the record would make the
     * copy that lands a second source of truth; {@see PlacementState::Refused} is
     * spared because the leader took that agent down on purpose (HIL-696);
     * Failed and Unplaced belong to the shared bounded retry in {@see retryWaiting()}.
     * A canceled Stopped record is only acknowledged, never re-created without newer demand.
     *
     * The record is forgotten BEFORE the re-placement, because {@see pickBestNode()} counts
     * occupancy from the registry: a record left standing would credit the emptied node with a
     * load it does not carry and push its own agent onto a neighbour. Each agent is guarded on
     * its own, since the frame is dispatched on the master loop, where an escaping exception
     * ends run(). An agent nothing takes is degraded with why, exactly as {@see failOver()}
     * degrades one (HIL-447).
     *
     * @param string $fromNodeId Id of the node that reported
     * @param array<string, list<PeerPlacedAgentEntry>> $reported Hosted entries by agent id
     * @param ?string $queryId Correlation of this report, absent for a spontaneous update
     * @param ?int $rejoinSequence Last issued placement sequence at the handshake query, when answered
     * @throws EventLoopException When placement of the replacement cannot arm a deadline
     */
    private function reconcileMissingAgents(string $fromNodeId, array $reported, ?string $queryId, ?int $rejoinSequence): void
    {
        $generation = $this->authorityGeneration;
        foreach (array_merge(array_values($this->issuingOrders), $this->registry->all()) as $record) {
            $agentId = $record->agentId();
            if (!$this->isLeader || !$this->isCurrentPass($generation)) {
                return;
            }
            $current = $this->registry->get($agentId);
            $restart = $this->isRestartAssignment($record);
            if ($current !== $record && (!$restart || ($this->issuingOrders[$agentId] ?? null) !== $record
                || $current?->state === PlacementState::Stopped || $current?->state === PlacementState::Refused)) {
                continue;
            }
            if ($record->nodeId !== $fromNodeId || !$this->isJudgedByReport($record, $queryId, $rejoinSequence)) {
                continue;
            }
            $entries = $reported[$agentId] ?? [];
            if (!$restart && $entries !== []) {
                continue;
            }
            foreach ($entries as $entry) {
                if ($record->placementId->equals($entry->placementId)) {
                    continue 2;
                }
            }

            if (($this->peerStops[$agentId] ?? null)?->matches($record)) {
                $this->forgetPeerStop($agentId);
                $this->completeStoppedPlacement($fromNodeId, $record->agentType, $record->agentIndex, $record);
                continue;
            }
            if ($this->rebuildPending) {
                $this->registry->put($record->withState(PlacementState::Unplaced));
                continue;
            }

            Logger::warning("Reconcile: node '{$fromNodeId}' no longer hosts '{$agentId}'; re-placing");
            if ($restart) {
                $retired = $this->loseRestartAssignment($record, $entries[0] ?? null, reconciling: true);
                if (!$this->isCurrentPass($generation) || $this->registry->get($agentId) !== $retired) {
                    continue;
                }
                if ($retired->state === PlacementState::Stopped) {
                    $this->revokeOnNode($record->agentType, $record->agentIndex, $fromNodeId);
                    if ($this->isCurrentPass($generation) && $this->registry->get($agentId) === $retired) {
                        $this->armFailover($agentId, $fromNodeId);
                    }
                    continue;
                }
            } else {
                $this->registry->forget($agentId);
            }

            try {
                if ($this->placeOnBestFitNode($record->agentType, $record->agentIndex) !== null) {
                    continue;
                }
                // The refusal of every node, which the attempt has just kept as this agent's last.
                $failure = $this->lastPlacementRefusals[$agentId];
            } catch (PlacementRetryRegistrationException $registration) {
                if ($registration->agentId !== $agentId) {
                    throw $registration;
                }
                if (!$this->ownsRetryRegistration($agentId, $registration->timer, $registration->authority, $registration->binding)) {
                    continue;
                }
                if ($registration->attemptFailure instanceof EventLoopException) {
                    throw $registration->attemptFailure;
                }
                $waiting = $this->registry->get($agentId);
                if ($waiting->state === PlacementState::Failed && $registration->attemptFailure === null) {
                    $this->answerPlacementDiagnosis($waiting);
                    continue;
                }
                $failure = $this->lastPlacementRefusals[$agentId];
            } catch (EventLoopException $e) {
                throw $e;
            } catch (Throwable $e) {
                Logger::warning("Reconcile of '{$agentId}' could not re-place: {$e->getMessage()}");
                $failure = $this->failedAttempt($record->agentType, $record->agentIndex, $e);
            }

            if (!$this->isLeader || !$this->isCurrentPass($generation)) {
                return;
            }
            $current = $this->registry->get($agentId);
            if ($current !== null && !$this->isWaiting($current)) {
                continue;
            }
            $this->degrade($record, $failure);
        }
    }

    /**
     * A report can judge an explicit stop only through a query attached to that command.
     * A handshake query can also judge started work issued before it entered the turn.
     *
     * @param PlacementRecord $record Record owned by the reporting host
     * @param ?string $queryId Correlation of the judging report
     * @param ?int $rejoinSequence Last issued placement sequence at the handshake query, when answered
     * @return bool Whether the report can settle this record
     */
    private function isJudgedByReport(PlacementRecord $record, ?string $queryId, ?int $rejoinSequence): bool
    {
        $agentId = $record->agentId();
        $stop = $this->peerStops[$agentId] ?? null;
        $armed = $this->placementAckDeadlines[$agentId] ?? null;
        $answersArmed = $queryId !== null && $queryId === $armed?->queryId && $armed->matches($record);
        if ($stop?->matches($record) && $record->state !== PlacementState::Refused) {
            return $queryId !== null && $queryId === $stop->queryId;
        }
        if (isset($this->restartsElsewhere[$agentId]) && !$this->restartsElsewhere[$agentId]['placing']) {
            return false;
        }
        if ($this->isRestartAssignment($record)) {
            return $this->reportJudgesRestartAssignment($record, $queryId, $rejoinSequence);
        }
        if ($record->state === PlacementState::Started) {
            $id = $record->placementId;
            return $id === null || ($rejoinSequence !== null && ($id->leaderNodeId !== $this->selfNodeId
                || $id->term !== $this->leaderTerm || $id->sequence <= $rejoinSequence));
        }

        return $record->state === PlacementState::Placing && $answersArmed && $armed->stop === null;
    }

    /**
     * @param float $now Supplied guarded time; at most one actual attempt is made
     * @param bool $native Whether only addressed due work may advance
     */
    private function retryWaiting(float $now, bool $native = false): void
    {
        if (!$this->isLeader || $this->rebuildPending) {
            return;
        }

        if (!$native) {
            foreach ($this->registry->all() as $record) {
                if ($this->isWaiting($record)) {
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
        while ($remaining-- > 0) {
            $key = $native ? ($this->consumeReadyTimers(PlacementDuty::Retry, 1)[0] ?? null) : array_shift($keys);
            if ($key === null) {
                return;
            }
            $agentId = (string)$key;
            $deadline = $this->retryAt[$agentId] ?? null;
            $record = $this->registry->get($agentId);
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
            if ($deadline === null || $now < $deadline) {
                continue;
            }

            try {
                $this->beginRetry($record, $now, $this->retryTriggers[$agentId] ?? self::RETRY_PERIODIC);
            } catch (PlacementRetryRegistrationException $failure) {
                $this->answerRetryRegistrationFailure($agentId, $failure);
                return;
            }
            try {
                $this->placeOnBestFitNode($record->agentType, $record->agentIndex,
                    onAttemptFailure: static fn (Throwable $e) => Logger::warning("Placement retry for {$agentId} failed: {$e->getMessage()}"));
            } catch (PlacementRetryRegistrationException $failure) {
                $this->answerRetryRegistrationFailure($agentId, $failure);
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
            if ($record->state !== PlacementState::Unplaced) {
                continue;
            }
            $agentId = $record->agentId();
            $this->scheduleWaiting($record, $now);
            $this->retryAt[$agentId] = min($this->retryAt[$agentId], $now);
            $this->retryTriggers[$agentId] = $trigger;
            $this->armTimer(PlacementDuty::Retry, $agentId, $this->retryAt[$agentId]);
        }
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
     */
    private function scheduleWaiting(PlacementRecord $record, float $now, bool $renew = false, bool $reportRetryFailure = true): void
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
        $this->armTimer(PlacementDuty::Retry, $agentId, $this->retryAt[$agentId], $reportRetryFailure);
    }

    /**
     * @param PlacementRecord $record Waiting record discovered by the leader's registry or retry pass
     * @param float $now Time of this discovery
     */
    private function reconcileWaitingRetry(PlacementRecord $record, float $now): void
    {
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
     */
    private function beginRetry(PlacementRecord $record, float $now, string $trigger): void
    {
        $agentId = $record->agentId();
        unset($this->retryAt[$agentId]);
        $this->cancelTimer(PlacementDuty::Retry, $agentId);
        $this->retryAt[$agentId] = $now + self::PLACEMENT_RETRY_INTERVAL_SEC;
        $this->retryTriggers[$agentId] = self::RETRY_PERIODIC;
        $this->armTimer(PlacementDuty::Retry, $agentId, $this->retryAt[$agentId], reportRetryFailure: true);
        Logger::info("Placement retry: '{$agentId}' trigger={$trigger}");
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
     * Leaves an agent a retry could not place {@see PlacementState::Unplaced}, with why as of now.
     *
     * Not a degrade: the agent was unplaced already and the observer has been told so.
     *
     * @param PlacementRecord $record Unplaced record of the agent
     * @param PlacementRefusalSnapshot $failure Why the retry placed it nowhere
     * @return PlacementRecord Unplaced record for the degradation observer
     */
    private function keepUnplaced(PlacementRecord $record, PlacementRefusalSnapshot $failure): PlacementRecord
    {
        return $this->writeWaiting($record->nodeId, PlacementState::Unplaced, $failure, $record->placementId, reportRetryFailure: false);
    }

    /**
     * Marks an agent degraded, with why it could not be placed, and notifies the observer.
     *
     * The record names the node it was lost from, as before, and carries the failed attempt's
     * reason and refusals, which are also kept as the agent's last refusal (HIL-447).
     *
     * @param PlacementRecord $record Record of the agent that could not be placed
     * @param PlacementRefusalSnapshot $failure Why the attempt to place it again failed
     */
    private function degrade(PlacementRecord $record, PlacementRefusalSnapshot $failure): void
    {
        $generation = $this->authorityGeneration;
        $unplaced = $this->keepUnplaced($record, $failure);
        if (!$this->isCurrentPass($generation) || $this->registry->get($record->agentId()) !== $unplaced) {
            return;
        }
        Logger::warning("Failover: no capable+online node for '{$record->agentId()}'; marked unplaced: {$failure->reason}");
        try {
            $this->observer->onPlacementDegraded($record->agentType, $record->agentIndex);
        } finally {
            if ($this->isCurrentPass($generation)) {
                $this->answerPlacementDiagnosis($unplaced);
            }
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
     * @param string $excludeNodeId Node id to skip (the lost host, or '' to exclude none)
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
    ): ?string {
        return $this->policy->selectNode(
            $required,
            $cost,
            $this->placementCandidates($this->agentId($agentType, $agentIndex), $this->onlineNodeIdsExcept($excludeNodeId)),
        );
    }

    /**
     * Returns the online nodes a placement may choose from: every one but the excluded node.
     *
     * @param string $excludeNodeId Node id to skip (the lost host, or '' to exclude none)
     * @return list<string> Online node ids
     */
    private function onlineNodeIdsExcept(string $excludeNodeId): array
    {
        return array_values(array_filter(
            $this->mesh->onlineNodeIds(),
            static fn(string $nodeId): bool => $nodeId !== $excludeNodeId,
        ));
    }

    /**
     * Collects why no online node takes an agent: each node's first failed gate, on the same nodes
     * and at the same cost {@see pickBestNode()} judged (HIL-447).
     *
     * One refusal per node, by node id, from the one gate the policy applies
     * ({@see PlacementCandidate::refusal()}). With no online node to judge the answer is the
     * refusal that names none. When some node DOES clear the gate, the policy turned it down by a
     * rule of its own, and the answer is empty rather than a capacity refusal invented for it.
     *
     * @param string $agentType Agent type being placed
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param list<string> $required Capability tags the agent needs
     * @param ResourceProfile $cost Resource cost of the agent
     * @param string $excludeNodeId Node id to skip (the lost host, or '' to exclude none)
     * @return list<PlacementRefusal> Refusals ordered by node id; empty when the policy declined a node that fits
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
    ): array {
        $online = $this->onlineNodeIdsExcept($excludeNodeId);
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
     * @param string $excludeNodeId Node id to skip (the lost host, or '' to exclude none)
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
    ): PlacementRefusalSnapshot {
        $refusals = $this->collectPlacementRefusals($agentType, $agentIndex, $required, $cost, $excludeNodeId);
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
     * @return PlacementRecord Failed record for the owner of the placement decision
     * @throws PlacementRetryRegistrationException When the retry cannot be armed and the caller requested its registration error
     * @throws EventLoopPollException When the native poll fails during retry registration
     */
    private function recordFailure(?string $nodeId, PlacementRefusalSnapshot $failure, ?PlacementId $placementId = null,
        bool $reportRetryFailure = false, ?Throwable $attemptFailure = null): PlacementRecord
    {
        try {
            return $this->writeWaiting($nodeId, PlacementState::Failed, $failure, $placementId, $reportRetryFailure);
        } catch (PlacementRetryRegistrationException $registration) {
            if ($attemptFailure !== null && $registration->agentId === $failure->agentId()
                && ($this->lastPlacementRefusals[$registration->agentId] ?? null) === $failure) {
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
     * @return PlacementRecord Exact waiting record offered to the registry
     */
    private function writeWaiting(
        ?string $nodeId,
        PlacementState $state,
        PlacementRefusalSnapshot $failure,
        ?PlacementId $placementId = null,
        bool $reportRetryFailure = true,
    ): PlacementRecord
    {
        // A source hold may still know this order even when no node fits the retry.
        $previous = $this->registry->get($failure->agentId());
        $placementId ??= $previous?->placementId;
        $authority = $this->authorityGeneration;
        $record = new PlacementRecord(
            $failure->agentType,
            $failure->agentIndex,
            $nodeId,
            $state,
            $failure->reason,
            $failure->refusals,
            $placementId,
        );
        if ($previous?->sameAs($record)) {
            $record = $previous;
        } else {
            $this->registry->put($record);
        }
        if ($authority === $this->authorityGeneration && $this->registry->get($failure->agentId()) === $record) {
            $this->rememberRefusal($failure);
            $this->scheduleWaiting($record, $this->placementTime(), renew: true, reportRetryFailure: $reportRetryFailure);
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
     * @return array<string, PlacementCandidate> Candidates keyed by node id
     * @throws AgentDaemonCreationFailedException When a live placement's daemon cannot be built to read its cost
     * @throws HilosException Whatever the project's agent-daemon factory raises
     * @throws LogicException When the agent, or one already placed, declares a negative cost or the reserved slot
     */
    private function placementCandidates(string $placedAgentId, array $nodeIds): array
    {
        $live = array_fill_keys($nodeIds, []);
        foreach ($this->registry->all() as $record) {
            if (!$record->state->hostsAgent()
                || $record->nodeId === null
                || !isset($live[$record->nodeId])
                || $record->agentId() === $placedAgentId) {
                continue;
            }

            $live[$record->nodeId][] = $record;
        }

        $candidates = [];
        foreach ($nodeIds as $nodeId) {
            $candidates[$nodeId] = new PlacementCandidate(
                $nodeId,
                NodeCapacities::fromTags($this->mesh->nodeCapabilities($nodeId) ?? []),
                $this->heldBy($live[$nodeId]),
                count($live[$nodeId]),
                $this->isLeader && $nodeId === $this->selfNodeId,
            );
        }

        return $candidates;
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
     * tags are the ones this node advertises now.
     *
     * @param string $placedAgentId Id of the agent being placed
     * @return PlacementCandidate This node as a candidate for the agent
     * @throws AgentDaemonCreationFailedException When a held agent's daemon cannot be built to read its cost
     * @throws HilosException Whatever the project's agent-daemon factory raises
     * @throws LogicException When an agent this node holds declares a negative cost or the reserved slot
     */
    private function localCandidate(string $placedAgentId): PlacementCandidate
    {
        $held = $this->hosted;
        unset($held[$placedAgentId]);

        return new PlacementCandidate(
            $this->selfNodeId,
            NodeCapacities::fromTags($this->mesh->nodeCapabilities($this->selfNodeId) ?? []),
            $this->heldBy(array_values($held)),
            count($held),
            $this->isLeader,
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
            foreach ($this->placementCost($record->agentType, $record->agentIndex)->costs as $key => $amount) {
                $held[$key] = ($held[$key] ?? 0.0) + $amount;
            }
        }

        return $held;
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
     * The emptied set is then reported to every node still linked, the same complete snapshot a
     * new link carries. Nobody hears it from a node still cut off; it matters to a node whose
     * links came back while the grace ran - a quorum fence is no longer called off by the return
     * of the leader it answered to, and that leader may have adopted the work from this node's
     * report on the new link. Without the snapshot it would keep calling the stopped agents
     * started; with it, it places them again ({@see reconcileMissingAgents()}).
     * The empty hosted set still carries this node's retained complete registry separately.
     * It leaves once every revoked instance and its peer RT writes are settled (HIL-2108), and
     * only if no newer authority decision or placed work came meanwhile.
     *
     * @param ?string $cause Consumed fence reason, independent of reentrant authority
     * @throws PeerTransportException When the leader's snapshot metadata is invalid
     */
    private function selfFence(?string $cause): void
    {
        if (!$this->hostsPlacedWork()) {
            return;
        }

        Logger::warning("Self-fence: {$cause}, stopping {$this->placedCount()} placed agent(s)");
        $hosted = $this->hosted;
        $this->hosted = [];
        $this->placingLeaderId = null;
        $generation = ++$this->authorityGeneration;
        $this->retirePlacementProofs();
        // Pre-register the whole cohort before any synchronous completion or callback.
        $pending = count($hosted) + 1;
        $settled = function () use (&$pending, $generation): void {
            if (--$pending === 0 && $this->isCurrentPass($generation) && !$this->hostsPlacedWork() && $this->localStops === []) {
                $this->mesh->broadcastToNodes(new PeerPlacementReportDTO([], $this->placementSnapshot()));
            }
        };
        $stops = [];
        foreach ($hosted as $agentId => $record) {
            $finished = $this->trackLocalStop((string)$agentId);
            $stops[$agentId] = static function () use ($finished, $settled): void {
                try {
                    $finished();
                } finally {
                    $settled();
                }
            };
        }

        try {
            foreach ($hosted as $agentId => $record) {
                try {
                    if (isset($this->hosted[$agentId])) {
                        $stops[$agentId]();
                    } else {
                        // The executor owns completion even if a sink raises while issuing the stop.
                        $this->executor->revokePlacement($record->agentType, $record->agentIndex, $this->afterStopAnswered($stops[$agentId]));
                    }
                } catch (InvalidFormatException | EventLoopException $failure) {
                    Logger::warning("Self-fence revoke for '{$agentId}' raised: {$failure->getMessage()}");
                }
            }
        } finally {
            $settled();
        }
    }

    /**
     * Builds the wire entries for the agents this node currently hosts.
     *
     * @return list<PeerPlacedAgentEntry> Hosted-agent entries
     */
    private function hostedEntries(): array
    {
        return array_map(
            static fn(PlacementRecord $record): PeerPlacedAgentEntry => new PeerPlacedAgentEntry(
                $record->agentType,
                $record->agentIndex,
                $record->placementId,
                $record->workerStarted ? PlacementState::Started : PlacementState::Placing,
                $record->workerStarted,
            ),
            array_values($this->hosted),
        );
    }

    /**
     * Rejects a placement the target node cannot satisfy: a missing required capability tag, no
     * declared capacity at all, or too little free capacity for the agent's cost.
     *
     * The hard gate both the named-node and best-fit paths pass through, so a placement never
     * launches an agent on an unfit node. The room check is {@see PlacementCandidate} against the
     * same occupancy the policy saw, so a placement by name cannot overfill a node past the
     * accounting. The node need not be online: an undeliverable placement still ends Failed.
     *
     * A refusal is kept as the agent's last refusal before it is thrown (HIL-447), and nothing
     * else: the agent's record, placing, started or refused, is not the attempt's to change.
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param string $nodeId Target node id
     * @throws PlacementCapabilityException When a required tag is missing, no capacity is declared, or the cost does not fit
     * @throws LogicException When the agent, or one already placed, declares a negative cost or the reserved slot
     * @throws AgentDaemonCreationFailedException When an agent daemon cannot be built to read its requirements or cost
     * @throws HilosException Whatever the project's agent-daemon factory raises
     */
    private function requirePlacementFit(string $agentType, ?string $agentIndex, string $nodeId): void
    {
        $candidates = $this->placementCandidates($this->agentId($agentType, $agentIndex), [$nodeId]);
        try {
            $this->requireCandidateFit($candidates[$nodeId], $agentType, $agentIndex);
        } catch (PlacementCapabilityException $e) {
            $failure = $this->failedAttempt($agentType, $agentIndex, $e);
            $record = $this->registry->get($failure->agentId());
            if ($record !== null && $record->state->hostsAgent()) {
                $this->rememberRefusal($failure);
            } else {
                $this->writeWaiting($record?->nodeId, PlacementState::Unplaced, $failure);
            }
            throw $e;
        }
    }

    /**
     * Rejects a place frame this node cannot satisfy, before anything starts here (HIL-447): the
     * node end of the gate the leader passed before it sent the frame, judged by what this node
     * advertises and runs itself ({@see localCandidate()}).
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @throws PlacementCapabilityException When a required tag is missing, no capacity is declared, or the cost does not fit
     * @throws LogicException When the agent, or one this node holds, declares a negative cost or the reserved slot
     * @throws AgentDaemonCreationFailedException When an agent daemon cannot be built to read its requirements or cost
     * @throws HilosException Whatever the project's agent-daemon factory raises
     */
    private function requireLocalFit(string $agentType, ?string $agentIndex): void
    {
        $this->requireCandidateFit($this->localCandidate($this->agentId($agentType, $agentIndex)), $agentType, $agentIndex);
    }

    /**
     * The hard gate itself, one body for the leader and the node (HIL-448, HIL-447), checked in
     * order by {@see PlacementCandidate::refusal()}: every required capability tag advertised, some
     * capacity declared at all, then free room for the agent's cost as placement charges it — its
     * mandatory slot included, so a node that declares capacity but no `slots` is short of one.
     * The exception carries the refusal's structure, rebuilt by its factory from the same data.
     *
     * @param PlacementCandidate $candidate Node judged, with what its live placements already hold
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @throws PlacementCapabilityException When a required tag is missing, no capacity is declared, or the cost does not fit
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
     * handler unless a reentrant placement report already prepared its verdict.
     * Deferred demand follows the registry when a placing record settles or a fresh
     * leader completes its rebuild ({@see settleRebuild()}).
     *
     * A not-placed verdict carries the refusals behind it (HIL-447): the gate's own when the node
     * tried refused, every online node's — the last refusal the attempt kept — when none fit, none
     * for any other failure. What this node's own sink is told stays the text.
     *
     * @param string $agentType Agent type to place
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param ?PlacementVerdictSink $immediateVerdict Self answer for this call only; deferred verdicts use the registered sink
     * @param ?AgentStartSink $immediateStartSink Synchronous reports for this call only; deferred reports use the registered sink
     * @param ?Closure(Throwable, bool): void $onAttemptFailure Live caller's failure handling; deferred demand keeps its retry
     * @param ?PeerRequestReply $incoming Peer request whose handler can already have prepared a verdict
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
    ): void
    {
        if ($incoming !== null) {
            $onAttemptFailure = static function (Throwable $failure) use ($incoming): void {
                if (!$incoming->preparedReply() instanceof PeerPlacementVerdictDTO) {
                    throw $failure;
                }
            };
        }
        $agentId = $this->agentId($agentType, $agentIndex);
        if (!$this->isLeader || !isset($this->placementVerdictWaiters[$agentId])) {
            return;
        }
        if ($this->rebuildHolds()) {
            $this->heldOnDemand[$agentId] = ['agentType' => $agentType, 'agentIndex' => $agentIndex];
            return;
        }
        $record = $this->registry->get($agentId);
        if ($record?->state === PlacementState::Stopped) {
            if ($record->nodeId !== null) {
                return;
            }
            $this->registry->forget($agentId);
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
            );

            return;
        }
        if ($record !== null && $record->state === PlacementState::Refused) {
            $this->answerPlacementDiagnosis($record, $immediateVerdict);

            return;
        }
        if ($record !== null && $record->state === PlacementState::Placing && $record->nodeId !== null) {
            return;
        }
        if ($record !== null && $this->isWaiting($record)) {
            $now = $this->placementTime();
            try {
                $this->scheduleWaiting($record, $now);
                $due = $now >= $this->retryAt[$agentId] && $this->rebuildAwaited === [];
                if ($due) {
                    $this->beginRetry($record, $now, self::RETRY_REQUEST);
                }
            } catch (PlacementRetryRegistrationException $failure) {
                $this->answerRetryRegistrationFailure($agentId, $failure, $immediateVerdict, $onAttemptFailure);
                return;
            }
            if (!$due) {
                $this->answerPlacementDiagnosis($record, $immediateVerdict);
                return;
            }
        }

        $attemptFailure = null;
        $sendFailure = null;
        $consumed = false;
        try {
            $target = $this->placeOnBestFitNode($agentType, $agentIndex, $immediateStartSink,
                static function (Throwable $failure, bool $handedOff) use (&$attemptFailure, &$consumed): void {
                    $attemptFailure = $failure;
                    $consumed = $handedOff;
                }, $sendFailure);
        } catch (PlacementRetryRegistrationException $failure) {
            if ($incoming !== null && $sendFailure !== null && $failure->agentId === $agentId && $failure->attemptFailure === $sendFailure) {
                $consumed = !$this->ownsRetryRegistration($agentId, $failure->timer, $failure->authority, $failure->binding);
                $onAttemptFailure($failure->attemptFailure, $consumed);
            } else {
                $this->answerRetryRegistrationFailure($agentId, $failure, $immediateVerdict, $onAttemptFailure);
            }
            return;
        } catch (EventLoopException $e) {
            throw $e;
        } catch (Throwable $e) {
            if ($incoming !== null && $e === $sendFailure) {
                $onAttemptFailure($e, false);
                return;
            }
            Logger::warning("On-demand placement of '{$agentId}' failed: {$e->getMessage()}");
            $failure = $this->lastPlacementRefusals[$agentId] ?? $this->failedAttempt($agentType, $agentIndex, $e);
            $this->answerPlacementAskers(
                $agentId,
                PeerPlacementVerdictDTO::notPlaced(
                    $agentType,
                    $agentIndex,
                    $this->registry->get($agentId)?->state ?? PlacementState::Failed,
                    $failure->reason,
                    $failure->refusals,
                ),
                $immediateVerdict,
            );

            return;
        }

        if ($attemptFailure !== null) {
            if ($onAttemptFailure === null) {
                Logger::warning("Held placement for {$agentId} failed: {$attemptFailure->getMessage()}");
            } else {
                $onAttemptFailure($attemptFailure, $consumed);
            }
            return;
        }

        if ($target === null) {
            // The rebuild is settled (checked above), so a null target is a placement no node took,
            // and the attempt has kept why as this agent's last refusal.
            $waiting = $this->registry->get($agentId);
            $failure = $this->lastPlacementRefusals[$agentId] ?? new PlacementRefusalSnapshot(
                $agentType,
                $agentIndex,
                $waiting?->reason ?? 'the last placement attempt did not succeed',
                $waiting?->refusals ?? [],
            );
            $this->answerPlacementAskers(
                $agentId,
                PeerPlacementVerdictDTO::notPlaced(
                    $agentType,
                    $agentIndex,
                    $waiting?->state ?? PlacementState::Unplaced,
                    $failure->reason,
                    $failure->refusals,
                ),
                $immediateVerdict,
            );

            return;
        }

        $placed = $this->registry->get($agentId);
        if ($placed !== null && $this->isWaiting($placed)) {
            $this->answerPlacementAskers(
                $agentId,
                PeerPlacementVerdictDTO::notPlaced(
                    $agentType,
                    $agentIndex,
                    $placed->state,
                    $placed->reason ?? 'the last placement attempt did not succeed',
                    $placed->refusals,
                ),
                $immediateVerdict,
            );
            return;
        }
        if ($placed?->state === PlacementState::Started && $placed->nodeId !== null) {
            $this->answerPlacementAskers(
                $agentId,
                PeerPlacementVerdictDTO::placed($agentType, $agentIndex, $placed->nodeId),
                $immediateVerdict,
            );
        }
    }

    /**
     * @param PlacementRecord $record Final negative decision for this attempt
     * @param ?PlacementVerdictSink $immediateVerdict Local recipient for a synchronous ask
     */
    private function answerPlacementDiagnosis(PlacementRecord $record, ?PlacementVerdictSink $immediateVerdict = null): void
    {
        $agentId = $record->agentId();
        if (!isset($this->placementVerdictWaiters[$agentId]) || $this->registry->get($agentId) !== $record) {
            return;
        }
        $reason = $record->state === PlacementState::Refused
            ? 'the agent was refused an RT claim another node already holds'
            : ($record->reason ?? 'the last placement attempt did not succeed');
        $this->answerPlacementAskers($agentId, PeerPlacementVerdictDTO::notPlaced(
            $record->agentType, $record->agentIndex, $record->state, $reason, $record->refusals,
        ), $immediateVerdict);
    }

    /**
     * Keeps cancellation after the named host confirms, then releases only newer demand.
     * An acknowledgement from another host cannot settle this stop or touch a fresh placement.
     *
     * @param string $agentId Canceled agent id
     * @param string $nodeId Host confirming the stop
     */
    private function confirmCanceledStop(string $agentId, string $nodeId): void
    {
        $record = $this->registry->get($agentId);
        if ($record?->state !== PlacementState::Stopped || $record->nodeId !== $nodeId) {
            return;
        }
        $this->registry->put(new PlacementRecord(
            $record->agentType, $record->agentIndex, null, PlacementState::Stopped, placementId: $record->placementId,
        ));
        unset($this->placementAckDeadlines[$agentId]);
        $this->forgetPeerStop($agentId);
        $this->cancelTimer(PlacementDuty::Acknowledgement, $agentId);
        unset($this->failoverDeadlines[$agentId]);
        $this->cancelTimer(PlacementDuty::Failover, $agentId);
        if (!array_key_exists($agentId, $this->afterStopTargets)) {
            $this->placeOnDemand($record->agentType, $record->agentIndex);
            return;
        }
        $target = $this->afterStopTargets[$agentId];
        unset($this->afterStopTargets[$agentId]);
        try {
            if ($target === null) {
                $this->placeAgentOnBestNode($record->agentType, $record->agentIndex);
            } else {
                $this->placeAgentOnNode($record->agentType, $record->agentIndex, $target);
            }
        } catch (PlacementRetryRegistrationException $failure) {
            $this->answerRetryRegistrationFailure($agentId, $failure);
            return;
        } catch (EventLoopException $e) {
            throw $e;
        } catch (Throwable $e) {
            Logger::warning("Placement after cancellation of '{$agentId}' failed: {$e->getMessage()}");
        }
        if (isset($this->placementVerdictWaiters[$agentId])) {
            $this->placeOnDemand($record->agentType, $record->agentIndex);
        }
    }

    /** Release the previous authority's outstanding requests before it leaves its term or shuts down. */
    public function refusePlacementAskers(): void
    {
        $waiters = $this->placementVerdictWaiters;
        $this->placementVerdictWaiters = [];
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
     * @param string $agentId Address whose demand may have ended
     * @param int $key Reply handle of the departing requester
     */
    private function forgetPlacementAsker(string $agentId, int $key): void
    {
        unset($this->placementVerdictWaiters[$agentId][$key]);
        if (($this->placementVerdictWaiters[$agentId] ?? []) === []) {
            unset($this->placementVerdictWaiters[$agentId], $this->heldOnDemand[$agentId]);
        }
    }

    /**
     * Sends the verdict to every node that asked for this agent's placement, then forgets them.
     *
     * A remote waiter gets the frame. This node itself is told through
     * {@see PlacementVerdictSink} on a not-placed verdict; a placed one is already in the
     * registry this leader reads.
     *
     * @param string $agentId Agent id the verdict is for
     * @param PeerPlacementVerdictDTO $verdict Verdict to send
     * @param ?PlacementVerdictSink $immediateVerdict Self answer for this call only; deferred verdicts use the registered sink
     */
    private function answerPlacementAskers(string $agentId, PeerPlacementVerdictDTO $verdict, ?PlacementVerdictSink $immediateVerdict = null): void
    {
        $waiters = $this->placementVerdictWaiters[$agentId] ?? [];
        unset($this->placementVerdictWaiters[$agentId]);
        if ($waiters === []) {
            return;
        }

        $reason = $verdict->reason;
        $suffix = $reason !== null && $reason !== '' ? " - {$reason}" : '';
        Logger::info("Answering the placement ask of '{$agentId}': {$verdict->state->value}{$suffix}");

        $generation = $this->authorityGeneration;
        foreach ($waiters as $waiter) {
            if (!$this->isLeader || !$this->isCurrentPass($generation)) {
                if (!$waiter instanceof PlacementAsk) {
                    $waiter[1]->refuse(DeliveryRefusalReason::NotLeader);
                }
                continue;
            }
            if ($waiter instanceof PlacementAsk) {
                if ($verdict->state === PlacementState::Started) {
                    $this->holdWake?->__invoke($agentId);
                } elseif ($reason !== null) {
                    ($immediateVerdict ?? Hilos::$cluster?->placementVerdictSink())?->onAgentNotPlaced(
                        $verdict->agentType,
                        $verdict->agentIndex,
                        "{$verdict->state->value}: {$reason}",
                        $this->placementRecoveryForVerdict($agentId),
                        $this->placementVerdictGuard($waiter),
                    );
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
     * @param ?Closure(Throwable, bool): void $onAttemptFailure Disposition for a failed local placement attempt
     * @throws AgentDaemonCreationFailedException When the agent daemon cannot be built
     * @throws NoSuitableWorkerException When no worker is available to host it
     * @throws AgentNotLinkedToWorkerException When the agent did not link to a worker
     * @throws HilosException Whatever the project's agent-daemon factory raises
     * @throws InvalidFormatException When an abandoned start has an invalid stop completion address
     */
    private function placeLocally(string $agentType, ?string $agentIndex, ?AgentStartSink $immediateStartSink = null,
        ?Closure $onAttemptFailure = null): void
    {
        $agentId = $this->agentId($agentType, $agentIndex);
        $previous = $this->registry->get($agentId);
        $placementId = $this->issuePlacementId();
        $record = new PlacementRecord($agentType, $agentIndex, $this->selfNodeId, PlacementState::Placing, placementId: $placementId);
        $generation = $this->authorityGeneration;
        $attempt = ++$this->placementAttemptSequence;
        $this->placementAttempts[$agentId] = $attempt;
        if (isset($this->hosted[$agentId])) {
            $this->revokeLocalPlacement($agentType, $agentIndex, $this->localPlacementId($agentId), immediateStartSink: $immediateStartSink);
        }
        if ($generation !== $this->authorityGeneration || ($this->placementAttempts[$agentId] ?? null) !== $attempt) {
            return;
        }
        $this->trackRestartAssignment($record);
        $this->hosted[$agentId] = $record;
        $this->trackedPlacementRecovery($agentId)?->noteLocalOrder($placementId);
        $this->registry->put($record);
        try {
            $workerId = $this->executor->executePlacement($agentType, $agentIndex, immediateStartSink: $immediateStartSink);
        } catch (Throwable $e) {
            $consumed = !$this->isCurrentPass($generation) || ($this->placementAttempts[$agentId] ?? null) !== $attempt
                || ($this->hosted[$agentId] ?? null) !== $record || $this->registry->get($agentId) !== $record;
            if (!$consumed) {
                unset($this->hosted[$agentId]);
                $this->recordUndeliveredOrder($record, $previous?->nodeId === $this->selfNodeId ? null : $previous, $e);
            }
            $this->finishPlacementAttemptFailure($e, $consumed, $onAttemptFailure);
            return;
        }

        if ($generation !== $this->authorityGeneration || ($this->placementAttempts[$agentId] ?? null) !== $attempt) {
            $this->revokeAbandonedStart($record, $immediateStartSink);
            return;
        }

        unset($this->lastPlacementRefusals[$agentId]);
        if ($workerId !== null && ($this->hosted[$agentId] ?? null) === $record) {
            $this->publishLocalStart($record, $workerId, workerStarted: false);
            if (!$this->isLeader && $this->placingLeaderId === null && $this->registry->get($agentId) === $record) {
                $this->registry->put($this->hosted[$agentId]);
            }
        }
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
