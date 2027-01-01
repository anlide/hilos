<?php

declare(strict_types=1);

namespace Hilos\Cluster;

use Closure;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;
use Hilos\Cluster\Admission\NodeAdmissionControl;
use Hilos\Cluster\Clock\ClusterClock;
use Hilos\Cluster\Connections\ClusterClientLocation;
use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Cluster\Consensus\ConsensusInspection;
use Hilos\Cluster\Consensus\VoterSetControl;
use Hilos\Cluster\Exception\ClusterConfigurationException;
use Hilos\Cluster\Exception\ClusterDisabledException;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\ConnectionPolicy;
use Hilos\Cluster\Peer\FullMeshConnectionPolicy;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Placement\BestFitPlacementPolicy;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\HostedAgentSnapshot;
use Hilos\Cluster\Placement\NodeDrainControl;
use Hilos\Cluster\Placement\NodePlacementModeControl;
use Hilos\Cluster\Placement\NodePlacementModeState;
use Hilos\Cluster\Placement\NullPlacementObserver;
use Hilos\Cluster\Placement\NullPlacementRestartSink;
use Hilos\Cluster\Placement\PlacementExecutor;
use Hilos\Cluster\Placement\PlacementMoveSnapshot;
use Hilos\Cluster\Placement\PlacementObserver;
use Hilos\Cluster\Placement\PlacementRefusal;
use Hilos\Cluster\Placement\PlacementRefusalSnapshot;
use Hilos\Cluster\Placement\PlacementRestartSink;
use Hilos\Cluster\Placement\PlacementPolicy;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Cluster\Probe\ProbeHostedGate;
use Hilos\Cluster\Probe\ProbeMcpGate;
use Hilos\Cluster\Probe\ProbePageGate;
use Hilos\Cluster\Probe\ProbeSignalGate;
use Hilos\Constants\EnvConstants;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\Module\PeerModule;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\Exception\EnvException;
use Hilos\Environment\Exception\EnvInvalidValueException;
use Hilos\Environment\NodeMemoryCeilings;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\ProtectedMode\ClusterProtectedMode;
use Hilos\ProtectedMode\ProtectedModeAgentFreezer;
use Hilos\ProtectedMode\ProtectedModeClientNotifier;
use Hilos\ProtectedMode\ProtectedModeEntryGate;
use Hilos\ProtectedMode\ProtectedModeLeadership;
use Hilos\ProtectedMode\ProtectedModeInitiatorRelay;
use Hilos\ProtectedMode\ProtectedModeSettingsSink;
use Hilos\ProtectedMode\ProtectedModeSwitch;
use Hilos\ProtectedMode\StandaloneProtectedMode;
use Hilos\Runtime\State\Item\HilosClusterNode;
use Random\RandomException;

/**
 * Facade context for cluster mode and the local node identity.
 *
 * This is the single seam through which the rest of the framework asks "are we
 * clustered, and who am I". It is always present on the facade; when cluster
 * mode is off it reports disabled and has a stable local id without starting the
 * cluster mesh. Later cluster slices (the live node registry, the peer channel,
 * the coordinator) hang off this same context rather than adding further facade
 * globals.
 *
 * Configuration is read lazily from Hilos::$env, not captured at construction:
 * the daemon overlays a test env after the facade is bootstrapped, so eager
 * reads would miss it.
 */
final class ClusterContext
{
    private ?Closure $protectedModeWake = null;

    /** @var ?NodeIdentity Resolved local node identity, memoized on first access. */
    private ?NodeIdentity $identity = null;

    /** @var ?ClusterRegistry Master-owned live membership registry, built on first access. */
    private ?ClusterRegistry $registry = null;

    /** @var ?LocalNodeAnnouncer Peer-mesh announcer for local node changes, registered by the transport at start. */
    private ?LocalNodeAnnouncer $localAnnouncer = null;

    /** @var ?NodePlacementModeState Placement mode this node was left with, null when its mode was never changed. */
    private ?NodePlacementModeState $localPlacementMode = null;

    /** @var ?BrowserEntrance Port that withdraws and restores this node's browser entrance, null while none is registered. */
    private ?BrowserEntrance $browserEntrance = null;

    /** @var ?BrowserEntranceState State named for this node's browser entrance, null while none was named. */
    private ?BrowserEntranceState $localBrowserEntrance = null;

    /** @var ?string Start of this node's master, registered by the transport at start; null before it. */
    private ?string $localStart = null;

    /** @var ?Leadership Local node's leadership seam, built on first access from the current mode. */
    private ?Leadership $leadership = null;

    /** @var ?MembershipObserver Observer notified of membership transitions, registered by the daemon at start. */
    private ?MembershipObserver $membershipObserver = null;

    /** @var ?LeadershipObserver Observer notified of leadership/quorum transitions, registered by the daemon at start. */
    private ?LeadershipObserver $leadershipObserver = null;

    /** @var ?PlacementObserver Observer notified of placement-degradation events, registered by the daemon at start. */
    private ?PlacementObserver $placementObserver = null;

    /** @var ?PlacementRestartSink Master waiting for POLICY restart outcomes */
    private ?PlacementRestartSink $placementRestartSink = null;

    /** @var ?PlacementExecutor Local worker executor for placed agents, registered by the daemon at start. */
    private ?PlacementExecutor $placementExecutor = null;

    /** @var ?PlacementPolicy Project's node-selection policy for agent placement, registered by the daemon at boot. */
    private ?PlacementPolicy $placementPolicy = null;

    /** @var ?ConnectionPolicy Project's dial policy for the peer mesh, registered by the daemon at boot. */
    private ?ConnectionPolicy $connectionPolicy = null;

    /** @var bool True once the placement policy has been handed to the transport, which closes registration. */
    private bool $placementPolicyTaken = false;

    /** @var bool True once the connection policy has been handed to the transport, which closes registration. */
    private bool $connectionPolicyTaken = false;

    /** @var ?ClusterPlacement Agent-placement coordinator, registered by the peer transport at start. */
    private ?ClusterPlacement $placement = null;

    /** @var ?NodePlacementModeControl Command of the leader that changes the placement mode of a node, once registered */
    private ?NodePlacementModeControl $placementModeControl = null;

    private ?NodeDrainControl $nodeDrainControl = null;

    /** @var ?ClusterLeaderCommands Entry to the current leader, registered by the peer transport at start */
    private ?ClusterLeaderCommands $leaderCommands = null;

    /** @var ?NodeAdmissionControl Command of the leader that admits a prepared node, once registered */
    private ?NodeAdmissionControl $nodeAdmissionControl = null;

    /** @var ?VoterSetControl Command of the leader that changes the voter set by one vote, once a master registered it */
    private ?VoterSetControl $voterSetControl = null;

    /** @var ?ProtectedModeSwitch Protected-mode request seam, registered at start by whichever topology this node runs. */
    private ?ProtectedModeSwitch $protectedMode = null;

    /** @var ?ProtectedModeLeadership Leader-side hooks of the freeze, registered by the peer transport at start; null off-cluster. */
    private ?ProtectedModeLeadership $protectedModeLeadership = null;

    /** @var ?ClusterClock Clock exchanges registered by the peer transport; null off-cluster */
    private ?ClusterClock $clock = null;

    /** @var ?ProtectedModeInitiatorRelay Observer of direct switch calls without an originating IPC request. */
    private ?ProtectedModeInitiatorRelay $protectedModeInitiatorRelay = null;

    /** @var ?ProtectedModeAgentFreezer Local port that stops this node's agents during the freeze, registered by the daemon at start. */
    private ?ProtectedModeAgentFreezer $protectedModeAgentFreezer = null;

    /** @var ?ProtectedModeEntryGate Door an initiator's freeze request knocks on, null when none is registered */
    private ?ProtectedModeEntryGate $protectedModeEntryGate = null;

    /** @var ?ProtectedModeSettingsSink Receiver of worker-reported protected-mode settings */
    private ?ProtectedModeSettingsSink $protectedModeSettingsSink = null;

    /**
     * @var ?ProtectedModeClientNotifier Local port that tells this node's browser connections about
     *     the freeze, registered by the daemon at start.
     */
    private ?ProtectedModeClientNotifier $protectedModeClientNotifier = null;

    /** @var ?WorkerPlacement Read-only placement lookup the signal router consults, registered by the peer transport at start. */
    private ?WorkerPlacement $workerPlacement = null;

    /** @var ?AgentSignalSink Local delivery port for cross-node signals, registered by the daemon at start. */
    private ?AgentSignalSink $agentSignalSink = null;

    /** @var ?PlacementVerdictSink Local port for a not-placed verdict, registered by the daemon at start. */
    private ?PlacementVerdictSink $placementVerdictSink = null;

    /** @var ?RtSyncSink Local apply port for cross-node RT replicas, registered by the daemon at start. */
    private ?RtSyncSink $rtSyncSink = null;

    /** @var ?RtClaimSink Local port for the cluster-wide arbitration of RT ownership, registered by the daemon at start. */
    private ?RtClaimSink $rtClaimSink = null;

    /** Port the inspect command reads this node's RT replication state through */
    private ?RtReplicaInspector $rtReplicaInspector = null;

    /** Local command port for the peer sessions held by this node's master */
    private ?PeerSessionInspector $peerSessionInspector = null;

    /** Local command port installed on a cluster stand that runs both signal probes */
    private ?ProbeSignalGate $probeSignalGate = null;

    /** Local command port for the stand's hosted reader probe */
    private ?ProbeHostedGate $probeHostedGate = null;

    /** Local command port for the stand's Site MCP reply probe */
    private ?ProbeMcpGate $probeMcpGate = null;

    /** Local command port for the browser master's page probe */
    private ?ProbePageGate $probePageGate = null;

    /** @var ?DbSyncSink Local apply port for cross-node DB replicas, registered by the daemon at start. */
    private ?DbSyncSink $dbSyncSink = null;

    /** @var int DB replicas from other nodes this one has accepted, for the acceptance inspector */
    private int $dbReplicas = 0;

    /** @var array<string, int> Process-local acceptance counts, separated from unrelated DB facts */
    private array $dbReplicasByCollection = [];

    /** @var ?string Collection the last accepted DB replica named, or null when none has arrived */
    private ?string $lastDbReplicaCollection = null;

    /** @var ?ClusterClientLocation Cluster-wide index of which node each browser connection is attached to, registered by the daemon at start. */
    private ?ClusterClientLocation $clientConnections = null;

    /** @var ?ClientLocation Read-only connection lookup the signal router consults, registered by the daemon at start. */
    private ?ClientLocation $clientLocation = null;

    /** @var ?ClientSignalSink Local delivery port for cross-node client signals, registered by the daemon at start. */
    private ?ClientSignalSink $clientSignalSink = null;

    /**
     * @return bool True when cluster mode is enabled
     * @throws EnvException When the cluster-enabled flag value is invalid
     */
    public function isEnabled(): bool
    {
        return Hilos::$env[EnvConstants::CLUSTER_ENABLED]->bool();
    }

    /**
     * @return NodeIdentity Local node identity
     * @throws ClusterDisabledException When cluster mode is disabled
     * @throws ClusterConfigurationException When enabled but node config is missing or invalid
     * @throws EnvException When a cluster env value cannot be read
     */
    public function identity(): NodeIdentity
    {
        if (!$this->isEnabled()) {
            throw new ClusterDisabledException('Node identity is unavailable while cluster mode is disabled');
        }

        return $this->identity ??= NodeIdentity::fromEnv();
    }

    /**
     * Returns this node's effective id in both cluster and standalone mode.
     *
     * @return string This node's non-empty id
     * @throws EnvException When the cluster-enabled flag value is invalid or a cluster env value cannot be read
     * @throws ClusterConfigurationException When enabled but node config is missing or invalid
     * @throws ClusterDisabledException When the cluster reports itself on and then refuses its identity
     */
    public function localNodeId(): string
    {
        if ($this->isEnabled()) {
            return $this->identity()->nodeId;
        }

        $configured = trim(Hilos::$env[EnvConstants::CLUSTER_NODE_ID]->string());

        return $configured !== '' ? $configured : HilosClusterNode::STANDALONE_NODE_ID;
    }

    /**
     * @return string This node's readable name in cluster or standalone mode
     * @throws EnvException When the cluster mode or node configuration cannot be read
     * @throws ClusterConfigurationException When the node configuration is invalid
     * @throws ClusterDisabledException When the cluster reports itself on and then refuses its identity
     */
    public function localNodeName(): string
    {
        return $this->isEnabled() ? $this->identity()->name : NodeName::fromEnv();
    }

    /**
     * Returns the master-owned live membership registry, seeded with the local node.
     *
     * The registry is the single source of truth for cluster membership and lives
     * on the daemon master; it is built lazily and self-seeds the local node on
     * first access. The peer transport records and removes peers through it.
     *
     * @return ClusterRegistry Live membership registry
     * @throws ClusterDisabledException When cluster mode is disabled
     * @throws ClusterConfigurationException When enabled but node config is missing or invalid
     * @throws EnvException When a cluster env value cannot be read
     */
    public function registry(): ClusterRegistry
    {
        $this->assertRegistryEnabled();

        if ($this->registry === null) {
            $this->registry = new ClusterRegistry();
            $this->registry->seedLocal($this->identity(), $this->localPlacementMode(), microtime(true), $this->localStart);
            $this->registry->noteBrowserEntrance($this->identity()->nodeId, $this->localBrowserEntrance);
        }

        return $this->registry;
    }

    /**
     * Registers the peer-mesh announcer used to gossip local node changes.
     *
     * The peer transport calls this once at start so a later {@see reload()} or
     * {@see noteBrowserEntrance()} can announce the local node without the context
     * depending on the transport.
     *
     * @param LocalNodeAnnouncer $announcer Peer-mesh announcer for the local node
     */
    public function registerLocalAnnouncer(LocalNodeAnnouncer $announcer): void
    {
        $this->localAnnouncer = $announcer;
    }

    /**
     * Records the placement mode the local node is in.
     *
     * The peer module calls this at composition with what the node was left with on disk, and the peer
     * server with every order it has written there. A local record already in the registry takes the
     * mode at once, and the membership observer hears of it.
     *
     * @param NodePlacementModeState $state Mode and revision of the local node
     */
    public function registerLocalPlacementMode(NodePlacementModeState $state): void
    {
        $this->localPlacementMode = $state;
        if ($this->localStart !== null) {
            $this->nodeDrainControl?->confirmLocalContext($this->localStart, $state);
        }
        if ($this->registry === null || $this->identity === null
            || !$this->registry->seedLocal($this->identity, $state, microtime(true), $this->localStart)) {
            return;
        }

        $record = $this->registry->node($this->identity->nodeId);
        if ($record !== null) {
            $this->notifyNodeRecordChanged($record);
        }
    }

    /**
     * Returns the placement mode of the local node.
     *
     * The peer server opens its membership picture with it, compares the revision of an order with it and
     * announces it after one, and the registry seeds the local record.
     *
     * @return NodePlacementModeState Registered state, or open at revision 0 when none is registered
     */
    public function localPlacementMode(): NodePlacementModeState
    {
        return $this->localPlacementMode ?? NodePlacementModeState::initial();
    }

    /**
     * Registers the port that withdraws and restores this node's browser entrance.
     *
     * Registering says nothing about the state of the entrance: {@see noteBrowserEntrance()} does.
     *
     * @param BrowserEntrance $entrance Entrance of the local master
     */
    public function registerBrowserEntrance(BrowserEntrance $entrance): void
    {
        $this->browserEntrance = $entrance;
    }

    /** @return ?BrowserEntrance Entrance of the local master, or null on a node that registered none */
    public function browserEntrance(): ?BrowserEntrance
    {
        return $this->browserEntrance;
    }

    /**
     * Records the state of this node's browser entrance and tells the peers.
     *
     * The state may be named before the peer server exists: the registry and the first membership picture
     * take the one named by then. A repeated state changes nothing and is not announced again. The drain
     * control of this node hears of a change in the registry before the peers do.
     *
     * @param BrowserEntranceState $state State the entrance is in
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    public function noteBrowserEntrance(BrowserEntranceState $state): void
    {
        $this->localBrowserEntrance = $state;
        if ($this->registry !== null && $this->identity !== null
            && $this->registry->noteBrowserEntrance($this->identity->nodeId, $state)) {
            $this->nodeDrainControl?->browserEntranceChanged($this->identity->nodeId);
        }
        $this->localAnnouncer?->announceBrowserEntrance();
    }

    /** @return ?BrowserEntranceState State named for this node's browser entrance, or null while none was named */
    public function localBrowserEntrance(): ?BrowserEntranceState
    {
        return $this->localBrowserEntrance;
    }

    /**
     * Records the start of this node's master: the value its handshakes name to every peer.
     *
     * The peer server calls this once at start. A local record already in the registry takes the start at
     * once, and one built later is seeded with it. No observer hears of it: the start is known before the
     * node takes any peer.
     *
     * @param string $start Start of the local master
     */
    public function registerLocalStart(string $start): void
    {
        $this->localStart = $start;
        $this->nodeDrainControl?->confirmLocalContext($start, $this->localPlacementMode());
        if ($this->registry !== null && $this->identity !== null) {
            $this->registry->seedLocal($this->identity, $this->localPlacementMode(), microtime(true), $start);
        }
    }

    /** @return ?string Launch label registered by the peer server on this master */
    public function localStart(): ?string
    {
        return $this->localStart;
    }

    /**
     * Returns the local node's leadership seam.
     *
     * Unlike {@see identity()} and {@see registry()}, this is available even when
     * cluster mode is off: a standalone daemon gets a {@see StandaloneLeadership}
     * (its own leader, trivial quorum), and a clustered node gets a
     * {@see PendingLeadership} (no leader, no quorum) until the peer transport
     * registers consensus on a master or membership leadership on a slave through
     * {@see registerLeadership()}.
     *
     * @return Leadership Local node's leadership seam
     * @throws EnvException When the cluster-enabled flag value is invalid
     */
    public function leadership(): Leadership
    {
        return $this->leadership ??= $this->isEnabled()
            ? new PendingLeadership()
            : new StandaloneLeadership();
    }

    /**
     * Convenience over {@see leadership()}: whether the local node currently holds
     * cluster leadership.
     *
     * A standalone daemon ({@see StandaloneLeadership}) is always its own leader, so
     * this reports true when cluster mode is off. Singleton duties key off this seam
     * to run on exactly one node cluster-wide.
     *
     * @return bool True when the local node is the leader (or cluster mode is off)
     * @throws EnvException When the cluster-enabled flag value is invalid
     */
    public function amLeader(): bool
    {
        return $this->leadership()->amLeader();
    }

    /**
     * Installs the local source of leadership knowledge when the peer transport starts.
     *
     * @param Leadership $leadership Leadership seam to install
     */
    public function registerLeadership(Leadership $leadership): void
    {
        if ($this->leadership !== $leadership) {
            $this->leadership = $leadership;
            $this->protectedModeWake?->__invoke();
        }
    }

    /**
     * Records the daemon's WebSocket opening for leader heartbeats.
     * Outside consensus there is no peer to notify.
     *
     * @throws EnvException When the cluster-enabled flag value is invalid
     */
    public function noteWebSocketOpen(): void
    {
        $leadership = $this->leadership();
        if ($leadership instanceof ClusterCoordinator) {
            $leadership->noteWebSocketOpen();
        }
    }

    /**
     * Resolves the local node's coarse lifecycle phase.
     *
     * Disabled mode is Standalone; otherwise the phase is derived from the
     * self-declared role and the leadership seam (see
     * {@see NodeLifecycleState::forEnabledNode()}). In this slice a clustered
     * master is always MasterNoQuorum because {@see PendingLeadership} reports no
     * quorum, so MasterLeader and MasterFollowerOrCandidate are unreachable until
     * HIL-339.
     *
     * @return NodeLifecycleState Current lifecycle phase of the local node
     * @throws ClusterConfigurationException When enabled but node config is missing or invalid
     * @throws EnvException When a cluster env value cannot be read
     * @throws ClusterDisabledException When cluster mode is disabled
     */
    public function lifecycleState(): NodeLifecycleState
    {
        if (!$this->isEnabled()) {
            return NodeLifecycleState::Standalone;
        }

        return NodeLifecycleState::forEnabledNode($this->identity()->role, $this->leadership());
    }

    /**
     * The daemon registers itself at start so peer membership observations reach
     * its project-overridable hooks. Symmetric to {@see registerLocalAnnouncer()}.
     *
     * @param MembershipObserver $observer Observer of joins, departures and other accepted record changes
     */
    public function registerMembershipObserver(MembershipObserver $observer): void
    {
        $this->membershipObserver = $observer;
    }

    /**
     * Registers the observer notified of leadership and quorum transitions.
     *
     * The daemon registers itself here at start so the four transitions the
     * consensus coordinator fires reach its project-overridable hooks. Symmetric to
     * {@see registerMembershipObserver()}; the coordinator resolves the observer via
     * {@see leadershipObserver()} when the transport builds it.
     *
     * @param LeadershipObserver $observer Observer to receive leadership transitions
     */
    public function registerLeadershipObserver(LeadershipObserver $observer): void
    {
        $this->leadershipObserver = $observer;
    }

    /**
     * Returns the registered leadership observer, or an inert no-op when none is set.
     *
     * @return LeadershipObserver Registered observer, or a {@see NullLeadershipObserver}
     */
    public function leadershipObserver(): LeadershipObserver
    {
        return $this->leadershipObserver ??= new NullLeadershipObserver();
    }

    /**
     * Registers the observer notified when failover degrades an agent to unplaced.
     *
     * The daemon registers itself here at start so the degradation event reaches its
     * project-overridable {@see DaemonManager::onPlacementDegraded()} hook. Symmetric to
     * {@see registerLeadershipObserver()}; the placement coordinator resolves the observer via
     * {@see placementObserver()} when the transport builds it.
     *
     * @param PlacementObserver $observer Observer to receive placement-degradation events
     */
    public function registerPlacementObserver(PlacementObserver $observer): void
    {
        $this->placementObserver = $observer;
    }

    /**
     * Returns the registered placement observer, or an inert no-op when none is set.
     *
     * @return PlacementObserver Registered observer, or a {@see NullPlacementObserver}
     */
    public function placementObserver(): PlacementObserver
    {
        return $this->placementObserver ??= new NullPlacementObserver();
    }

    /** @param PlacementRestartSink $sink Master waiting for POLICY restart outcomes */
    public function registerPlacementRestartSink(PlacementRestartSink $sink): void
    {
        $this->placementRestartSink = $sink;
    }

    /** @return PlacementRestartSink Registered restart outcome sink or inert default */
    public function placementRestartSink(): PlacementRestartSink
    {
        return $this->placementRestartSink ??= new NullPlacementRestartSink();
    }

    /**
     * Registers the local worker executor used to launch and stop placed agents.
     *
     * The daemon registers its worker server here at start so the peer transport can build
     * the {@see ClusterPlacement} coordinator against it. Symmetric to
     * {@see registerLocalAnnouncer()}.
     *
     * @param PlacementExecutor $executor Local worker executor for placed agents
     */
    public function registerPlacementExecutor(PlacementExecutor $executor): void
    {
        $this->placementExecutor = $executor;
    }

    /**
     * Returns the registered local worker executor, or null when none is set.
     *
     * @return ?PlacementExecutor Local worker executor, or null
     */
    public function placementExecutor(): ?PlacementExecutor
    {
        return $this->placementExecutor;
    }

    /**
     * Registers the project's node-selection policy for agent placement.
     *
     * The daemon calls this while it boots, with whatever {@see DaemonManager::createPlacementPolicy()}
     * returned, so the peer transport builds its {@see ClusterPlacement} against the project's ranking
     * instead of the default one. Symmetric to {@see registerPlacementObserver()}, with the one
     * difference the observers do not have: the transport takes this policy once and keeps it, so a
     * registration that arrives after that read is refused rather than accepted and never consulted.
     *
     * @param PlacementPolicy $policy Node-selection policy to install
     * @throws ClusterConfigurationException When the transport has already taken the placement policy
     */
    public function registerPlacementPolicy(PlacementPolicy $policy): void
    {
        if ($this->placementPolicyTaken) {
            throw ClusterConfigurationException::policyRegisteredTooLate('placement');
        }

        $this->placementPolicy = $policy;
    }

    /**
     * Returns the registered node-selection policy, or the framework default when none is set.
     *
     * Reading closes this door and only this one: the connection policy is taken at a different
     * moment of the boot, so handing out one of the two must not refuse the other.
     *
     * @return PlacementPolicy Registered policy, or a {@see BestFitPlacementPolicy}
     */
    public function placementPolicy(): PlacementPolicy
    {
        $this->placementPolicyTaken = true;

        return $this->placementPolicy ??= new BestFitPlacementPolicy();
    }

    /**
     * Registers the project's policy choosing which known peers this node dials.
     *
     * The daemon calls this while it boots, with whatever {@see DaemonManager::createConnectionPolicy()}
     * returned, so {@see PeerModule} builds the peer server against the project's topology instead of
     * the default full mesh. Refuses a late registration for the same reason as
     * {@see registerPlacementPolicy()}.
     *
     * @param ConnectionPolicy $policy Dial policy to install
     * @throws ClusterConfigurationException When the transport has already taken the connection policy
     */
    public function registerConnectionPolicy(ConnectionPolicy $policy): void
    {
        if ($this->connectionPolicyTaken) {
            throw ClusterConfigurationException::policyRegisteredTooLate('connection');
        }

        $this->connectionPolicy = $policy;
    }

    /**
     * Returns the registered dial policy, or the framework default when none is set.
     *
     * Reading closes this door and only this one; see {@see placementPolicy()}.
     *
     * @return ConnectionPolicy Registered policy, or a {@see FullMeshConnectionPolicy}
     */
    public function connectionPolicy(): ConnectionPolicy
    {
        $this->connectionPolicyTaken = true;

        return $this->connectionPolicy ??= new FullMeshConnectionPolicy();
    }

    /**
     * Installs the agent-placement coordinator built by the peer transport.
     *
     * The transport builds the {@see ClusterPlacement} for a clustered node at start and
     * registers it here so the daemon's leadership hooks can drive its leader-side rebuild.
     *
     * @param ClusterPlacement $placement Placement coordinator to install
     */
    public function registerPlacement(ClusterPlacement $placement): void
    {
        $this->placement = $placement;
    }

    /**
     * Returns the agent-placement coordinator, or null on a node without one.
     *
     * Null off-cluster (no peer transport) and on a clustered node whose worker executor
     * was never registered.
     *
     * @return ?ClusterPlacement Placement coordinator, or null
     */
    public function placement(): ?ClusterPlacement
    {
        return $this->placement;
    }

    /**
     * Installs the command that changes the placement mode of a node.
     *
     * The peer transport builds it at start on every clustered node; only on the leader does it order.
     *
     * @param NodePlacementModeControl $control Command to install
     */
    public function registerPlacementModeControl(NodePlacementModeControl $control): void
    {
        $this->placementModeControl = $control;
    }

    /**
     * Returns the command that changes the placement mode of a node, or null off-cluster.
     *
     * The peer transport asks here on every turn of the master, for the restoring of a lost mode.
     *
     * @return ?NodePlacementModeControl Command of this node, or null without a peer transport
     */
    public function placementModeControl(): ?NodePlacementModeControl
    {
        return $this->placementModeControl;
    }

    /** @param NodeDrainControl $control Internal drain entry for this process */
    public function registerNodeDrainControl(NodeDrainControl $control): void
    {
        $this->nodeDrainControl = $control;
        if ($this->localStart !== null) {
            $control->confirmLocalContext($this->localStart, $this->localPlacementMode());
        }
    }

    /** @return ?NodeDrainControl Internal drain entry, null without clustered placement */
    public function nodeDrainControl(): ?NodeDrainControl
    {
        return $this->nodeDrainControl;
    }

    /** @param ClusterLeaderCommands $commands Local entry for commands addressed to the leader */
    public function registerLeaderCommands(ClusterLeaderCommands $commands): void
    {
        $this->leaderCommands = $commands;
    }

    /** @return ?ClusterLeaderCommands Entry to the current leader, or null until the peer transport installs it */
    public function leaderCommands(): ?ClusterLeaderCommands
    {
        return $this->leaderCommands;
    }

    /**
     * Installs the command that admits a prepared node.
     *
     * The peer transport builds it at start on every clustered node; only the leader answers with an acceptance.
     *
     * @param NodeAdmissionControl $control Command to install
     */
    public function registerNodeAdmissionControl(NodeAdmissionControl $control): void
    {
        $this->nodeAdmissionControl = $control;
    }

    /**
     * Returns the command that admits a prepared node, or null off-cluster.
     *
     * @return ?NodeAdmissionControl Command of this node, or null without a peer transport
     */
    public function nodeAdmissionControl(): ?NodeAdmissionControl
    {
        return $this->nodeAdmissionControl;
    }

    /**
     * Installs the command that changes the voter set by one vote.
     *
     * The peer transport builds it at start on a master, beside the consensus of that master; only the leader makes a change.
     *
     * @param VoterSetControl $control Command to install
     */
    public function registerVoterSetControl(VoterSetControl $control): void
    {
        $this->voterSetControl = $control;
    }

    /**
     * Returns the command that changes the voter set by one vote.
     *
     * @return ?VoterSetControl Command of this master, or null on a worker node and off-cluster
     */
    public function voterSetControl(): ?VoterSetControl
    {
        return $this->voterSetControl;
    }

    /**
     * Installs the protected-mode request seam for this node's topology.
     *
     * A clustered node registers the {@see ClusterProtectedMode} its peer transport builds; a
     * single-node installation registers the {@see StandaloneProtectedMode} its daemon builds.
     * The callers above this slot ask for a freeze the same way either way.
     *
     * @param ProtectedModeSwitch $protectedMode Freeze request seam to install
     */
    public function registerProtectedMode(ProtectedModeSwitch $protectedMode): void
    {
        if ($this->protectedMode !== $protectedMode) {
            $this->protectedMode = $protectedMode;
            $this->protectedModeWake?->__invoke();
        }
    }

    /** @param Closure(): void $wake Concrete protected source fan-out */
    public function setProtectedModeWake(Closure $wake): void
    {
        $this->protectedModeWake = $wake;
    }

    /** @param Closure(): void $wake Exact departing source binding */
    public function removeProtectedModeWake(Closure $wake): void
    {
        if ($this->protectedModeWake === $wake) {
            $this->protectedModeWake = null;
        }
    }

    /**
     * Returns the protected-mode request seam, or null on a node without one.
     *
     * @return ?ProtectedModeSwitch Freeze request seam, or null
     */
    public function protectedMode(): ?ProtectedModeSwitch
    {
        return $this->protectedMode;
    }

    /**
     * Installs the leader-side hooks of the freeze, built by the peer transport.
     *
     * Separate from {@see registerProtectedMode()} because leadership exists only in a cluster:
     * the peer transport registers the same coordinator object in both slots, while a single-node
     * daemon fills only the request seam and leaves this one null.
     *
     * @param ProtectedModeLeadership $leadership Leader-side hooks to install
     */
    public function registerProtectedModeLeadership(ProtectedModeLeadership $leadership): void
    {
        $this->protectedModeLeadership = $leadership;
    }

    /**
     * Returns the leader-side hooks of the freeze, or null on a node that leads nothing.
     *
     * @return ?ProtectedModeLeadership Leader-side hooks, or null
     */
    public function protectedModeLeadership(): ?ProtectedModeLeadership
    {
        return $this->protectedModeLeadership;
    }

    /** @param ClusterClock $clock Master-local clock exchanges to install */
    public function registerClock(ClusterClock $clock): void
    {
        $this->clock = $clock;
    }

    /** @return ?ClusterClock Clock exchanges, or null without a peer transport */
    public function clock(): ?ClusterClock
    {
        return $this->clock;
    }

    /**
     * Registers a local observer for direct switch calls without a numbered request.
     *
     * @param ProtectedModeInitiatorRelay $relay Observer of direct enable results
     */
    public function registerProtectedModeInitiatorRelay(ProtectedModeInitiatorRelay $relay): void
    {
        $this->protectedModeInitiatorRelay = $relay;
    }

    /**
     * Returns the registered protected-mode initiator relay, or null when none is set.
     *
     * @return ?ProtectedModeInitiatorRelay Local initiator relay, or null
     */
    public function protectedModeInitiatorRelay(): ?ProtectedModeInitiatorRelay
    {
        return $this->protectedModeInitiatorRelay;
    }

    /**
     * Registers the local port used to stop this node's agents while protected mode holds.
     *
     * The daemon registers its worker server here at start so the protected-mode executor can
     * stop every hosted agent except the initiator.
     *
     * @param ProtectedModeAgentFreezer $freezer Local agent-freezer for the protected-mode freeze
     */
    public function registerProtectedModeAgentFreezer(ProtectedModeAgentFreezer $freezer): void
    {
        $this->protectedModeAgentFreezer = $freezer;
    }

    /**
     * Returns the registered protected-mode agent freezer, or null when none is set.
     *
     * @return ?ProtectedModeAgentFreezer Local agent freezer, or null
     */
    public function protectedModeAgentFreezer(): ?ProtectedModeAgentFreezer
    {
        return $this->protectedModeAgentFreezer;
    }

    /**
     * Registers the door an initiator's freeze request knocks on (HIL-1000).
     *
     * Registered by the daemon beside the seam above, and for a reason that pairs them: this one
     * asks that seam whether the roster it last replayed is back before it lets a new freeze take
     * it down again.
     *
     * @param ProtectedModeEntryGate $gate Local hold on freeze requests
     */
    public function registerProtectedModeEntryGate(ProtectedModeEntryGate $gate): void
    {
        $this->protectedModeEntryGate = $gate;
    }

    /**
     * Returns the registered freeze-request door, or null on a node that registered none.
     *
     * @return ?ProtectedModeEntryGate Local hold on freeze requests, or null
     */
    public function protectedModeEntryGate(): ?ProtectedModeEntryGate
    {
        return $this->protectedModeEntryGate;
    }

    /**
     * @param ProtectedModeSettingsSink $sink Master-side receiver of the setting
     */
    public function registerProtectedModeSettingsSink(ProtectedModeSettingsSink $sink): void
    {
        $this->protectedModeSettingsSink = $sink;
    }

    /**
     * @return ?ProtectedModeSettingsSink Receiver, or null when this node registered none
     */
    public function protectedModeSettingsSink(): ?ProtectedModeSettingsSink
    {
        return $this->protectedModeSettingsSink;
    }

    /**
     * Registers the local port used to tell this node's browser connections about the freeze.
     *
     * The daemon registers itself here at start, because the WebSocket server it broadcasts
     * through is its own. Symmetric to {@see registerProtectedModeAgentFreezer()}: that seam
     * stops the work, this one tells the people watching it.
     *
     * @param ProtectedModeClientNotifier $notifier Local client notifier for the protected-mode frame
     */
    public function registerProtectedModeClientNotifier(ProtectedModeClientNotifier $notifier): void
    {
        $this->protectedModeClientNotifier = $notifier;
    }

    /**
     * Returns the registered protected-mode client notifier, or null when none is set.
     *
     * @return ?ProtectedModeClientNotifier Local client notifier, or null
     */
    public function protectedModeClientNotifier(): ?ProtectedModeClientNotifier
    {
        return $this->protectedModeClientNotifier;
    }

    /**
     * Installs the read-only placement lookup the signal router consults.
     *
     * The peer transport registers the placement coordinator here as its lookup so the
     * router can ask which node hosts an agent without depending on the concrete
     * coordinator. Separate from {@see registerPlacement()}: that is the write/track side,
     * this is the narrow read seam the router binds to (and a test can supply a fake for).
     *
     * @param WorkerPlacement $workerPlacement Placement lookup to install
     */
    public function registerWorkerPlacement(WorkerPlacement $workerPlacement): void
    {
        $this->workerPlacement = $workerPlacement;
    }

    /**
     * Returns the placement lookup the signal router reads, or null when none is set.
     *
     * Null off-cluster and on a clustered node before the transport registers one, so the
     * router's cross-node post-pass is inert and every signal stays local (opt-in).
     *
     * @return ?WorkerPlacement Placement lookup, or null
     */
    public function workerPlacement(): ?WorkerPlacement
    {
        return $this->workerPlacement;
    }

    /**
     * Registers the local delivery port for signals forwarded from other nodes.
     *
     * The daemon registers its worker server here at start so the peer transport can hand a
     * received cross-node signal straight to the target agent. Symmetric to
     * {@see registerPlacementExecutor()}.
     *
     * @param AgentSignalSink $sink Local delivery port for cross-node signals
     */
    public function registerAgentSignalSink(AgentSignalSink $sink): void
    {
        $this->agentSignalSink = $sink;
    }

    /**
     * Returns the local delivery port for cross-node signals, or null when none is set.
     *
     * @return ?AgentSignalSink Delivery port, or null
     */
    public function agentSignalSink(): ?AgentSignalSink
    {
        return $this->agentSignalSink;
    }

    /**
     * Registers the local port that answers frames held for an agent the leader could not place.
     *
     * The daemon registers itself here at start so a verdict for this node's own ask reaches
     * the master without a peer hop. Symmetric to {@see registerAgentSignalSink()}.
     *
     * @param PlacementVerdictSink $sink Local port for a not-placed verdict
     */
    public function registerPlacementVerdictSink(PlacementVerdictSink $sink): void
    {
        $this->placementVerdictSink = $sink;
    }

    /**
     * Returns the local port for a not-placed verdict, or null when none is set.
     *
     * @return ?PlacementVerdictSink Verdict port, or null
     */
    public function placementVerdictSink(): ?PlacementVerdictSink
    {
        return $this->placementVerdictSink;
    }

    /**
     * Registers the local apply port for RT replicas broadcast from other nodes.
     *
     * The daemon registers itself here at start: unlike a forwarded signal, which belongs to
     * an agent and travels on to a worker, an RT replica is applied by the master to the copy
     * it holds. Symmetric to {@see registerAgentSignalSink()}.
     *
     * @param RtSyncSink $sink Local apply port for cross-node RT replicas
     */
    public function registerRtSyncSink(RtSyncSink $sink): void
    {
        $this->rtSyncSink = $sink;
    }

    /**
     * Returns the local apply port for cross-node RT replicas, or null when none is set.
     *
     * @return ?RtSyncSink Apply port, or null
     */
    public function rtSyncSink(): ?RtSyncSink
    {
        return $this->rtSyncSink;
    }

    /**
     * Registers the local port the RT ownership claims of the whole mesh are arbitrated through.
     *
     * The daemon registers itself here at start, beside {@see registerRtSyncSink()} and apart
     * from it: that seam carries what a node WROTE, this one carries the right it holds to write
     * it, and the two are judged by different rules — a replica is refused by its receiver, while
     * a claim is judged by the leader against what every other node claims (HIL-696).
     *
     * @param RtClaimSink $sink Local port for RT ownership claims and the leader's verdicts
     */
    public function registerRtClaimSink(RtClaimSink $sink): void
    {
        $this->rtClaimSink = $sink;
    }

    /**
     * Returns the local port for RT ownership claims, or null when none is set.
     *
     * @return ?RtClaimSink Claim port, or null
     */
    public function rtClaimSink(): ?RtClaimSink
    {
        return $this->rtClaimSink;
    }

    /**
     * Registers the port the inspect command reads this node's RT replication state through.
     *
     * The daemon registers itself here at start, beside {@see registerRtSyncSink()} and apart
     * from it: what a peer frame crosses and what a command asks about are two questions, and
     * the transport has no business in the second.
     *
     * @param RtReplicaInspector $inspector Port answering for this node's RT replicas
     */
    public function registerRtReplicaInspector(RtReplicaInspector $inspector): void
    {
        $this->rtReplicaInspector = $inspector;
    }

    /**
     * Returns the port answering for this node's RT replicas, or null when none is set.
     *
     * @return ?RtReplicaInspector Inspection port, or null
     */
    public function rtReplicaInspector(): ?RtReplicaInspector
    {
        return $this->rtReplicaInspector;
    }

    /**
     * @param PeerSessionInspector $inspector Command port registered by the peer server at start
     */
    public function registerPeerSessionInspector(PeerSessionInspector $inspector): void
    {
        $this->peerSessionInspector = $inspector;
    }

    /** @return ?PeerSessionInspector This node's peer-session command port, or null before registration */
    public function peerSessionInspector(): ?PeerSessionInspector
    {
        return $this->peerSessionInspector;
    }

    /** @param ProbeSignalGate $gate The peer server's local test command port */
    public function registerProbeSignalGate(ProbeSignalGate $gate): void
    {
        $this->probeSignalGate = $gate;
    }

    /** @return ?ProbeSignalGate Local test command port when the peer server provides it */
    public function probeSignalGate(): ?ProbeSignalGate
    {
        return $this->probeSignalGate;
    }

    /** @param ProbeHostedGate $gate The peer server's local hosted reader probe */
    public function registerProbeHostedGate(ProbeHostedGate $gate): void
    {
        $this->probeHostedGate = $gate;
    }

    /** @return ?ProbeHostedGate Local hosted gate when enabled on this cluster stand */
    public function probeHostedGate(): ?ProbeHostedGate
    {
        return $this->probeHostedGate;
    }

    /** @param ProbeMcpGate $gate The peer server's local Site MCP reply probe */
    public function registerProbeMcpGate(ProbeMcpGate $gate): void
    {
        $this->probeMcpGate = $gate;
    }

    /** @return ?ProbeMcpGate Local Site MCP gate when enabled on this cluster stand */
    public function probeMcpGate(): ?ProbeMcpGate
    {
        return $this->probeMcpGate;
    }

    /** @param ProbePageGate $gate The peer server's local page probe */
    public function registerProbePageGate(ProbePageGate $gate): void
    {
        $this->probePageGate = $gate;
    }

    /** @return ?ProbePageGate Local page gate when enabled on this cluster master */
    public function probePageGate(): ?ProbePageGate
    {
        return $this->probePageGate;
    }

    /**
     * Registers the local apply port for DB replicas broadcast from other nodes.
     *
     * The daemon registers itself here at start, on the same terms as
     * {@see registerRtSyncSink()}: the master applies the fact to the rows it holds and fans it
     * out to its own workers. It is a separate seam from the RT one rather than a second method
     * on it because the two answer to different rules - an RT collection has one owner and a
     * replica from a second one is refused, while a database row has already been written and
     * refusing the news of it would only leave this node disagreeing with the disk.
     *
     * @param DbSyncSink $sink Local apply port for cross-node DB replicas
     */
    public function registerDbSyncSink(DbSyncSink $sink): void
    {
        $this->dbSyncSink = $sink;
    }

    /**
     * Returns the local apply port for cross-node DB replicas, or null when none is set.
     *
     * @return ?DbSyncSink Apply port, or null
     */
    public function dbSyncSink(): ?DbSyncSink
    {
        return $this->dbSyncSink;
    }

    /**
     * Records that a DB replica from another node was accepted here.
     *
     * Counts belong to this master's inspector alone and reset with it. The collection split
     * lets a probe distinguish its own row facts from lawful receipt or other background facts;
     * it changes neither acceptance nor delivery of any frame.
     *
     * @param ?string $collectionKey Collection the accepted replica named, or null when it named none
     */
    public function noteDbReplica(?string $collectionKey): void
    {
        $this->dbReplicas++;
        if ($collectionKey !== null) {
            $this->dbReplicasByCollection[$collectionKey] = ($this->dbReplicasByCollection[$collectionKey] ?? 0) + 1;
        }
        $this->lastDbReplicaCollection = $collectionKey;
    }

    /**
     * Installs the cluster connection index.
     *
     * The write/track side, separate from {@see registerClientLocation()} the way
     * {@see registerPlacement()} is separate from {@see registerWorkerPlacement()}: this is what
     * the peer transport applies announcements to, that is the narrow seam the router reads. One
     * object normally fills both, and the daemon registers it in both — it is the daemon's
     * because the sockets are, and because the diff keeping the local half true is a line of its
     * loop.
     *
     * @param ClusterClientLocation $connections Connection index to install
     */
    public function registerClientConnections(ClusterClientLocation $connections): void
    {
        $this->clientConnections = $connections;
    }

    /**
     * Installs the read-only connection lookup the signal router consults.
     *
     * Separate from {@see registerClientConnections()} so the router binds to the narrow
     * contract and a test can supply a fake for it, exactly as {@see registerWorkerPlacement()}
     * does for placement.
     *
     * @param ClientLocation $clientLocation Connection lookup to install
     */
    public function registerClientLocation(ClientLocation $clientLocation): void
    {
        $this->clientLocation = $clientLocation;
    }

    /**
     * Returns the connection index the peer transport applies announcements to, or null when
     * none is set.
     *
     * @return ?ClusterClientLocation Connection index, or null
     */
    public function clientConnections(): ?ClusterClientLocation
    {
        return $this->clientConnections;
    }

    /**
     * Returns the connection lookup the signal router reads, or null when none is set.
     *
     * Null off-cluster, so the router's cross-node post-pass is inert and every signal to a
     * browser stays local — the same opt-in shape {@see workerPlacement()} has.
     *
     * @return ?ClientLocation Connection lookup, or null
     */
    public function clientLocation(): ?ClientLocation
    {
        return $this->clientLocation;
    }

    /**
     * Registers the local port through which this node's own browser connections are reached.
     *
     * The daemon registers itself here at start, because the WebSocket server the sockets live
     * on is its own. The client-side twin of {@see registerAgentSignalSink()}, which ends at an
     * agent instead.
     *
     * @param ClientSignalSink $sink Local delivery port for cross-node client signals
     */
    public function registerClientSignalSink(ClientSignalSink $sink): void
    {
        $this->clientSignalSink = $sink;
        if ($this->peerSessionInspector instanceof PeerServer) {
            $this->peerSessionInspector->resumeConnectionsOrders();
        }
    }

    /**
     * Returns the local delivery port for cross-node client signals, or null when none is set.
     *
     * @return ?ClientSignalSink Delivery port, or null
     */
    public function clientSignalSink(): ?ClientSignalSink
    {
        return $this->clientSignalSink;
    }

    /**
     * Forwards a node-joined transition to the registered observer, if any.
     *
     * @param ClusterNode $node Node that joined (or came back online)
     * @throws EventLoopException When the observer cannot arm a placement retry deadline
     */
    public function notifyNodeJoined(ClusterNode $node): void
    {
        $this->membershipObserver?->onNodeJoined($node);
    }

    /**
     * Forwards a node-left transition to the registered observer, if any.
     *
     * @param ClusterNode $node Node that left (went offline)
     * @throws InvalidFormatException When a pending page recovery address is malformed
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    public function notifyNodeLeft(ClusterNode $node): void
    {
        $this->membershipObserver?->onNodeLeft($node);
    }

    /**
     * Forwards an accepted record that is neither a join nor a departure to the registered observer, if any.
     *
     * It is a record of an offline node, or of any node whose placement mode or its confirmation changed.
     *
     * @param ClusterNode $node Current record from the local registry
     */
    public function notifyNodeRecordChanged(ClusterNode $node): void
    {
        $this->membershipObserver?->onNodeRecordChanged($node);
    }

    /**
     * Re-reads cluster configuration and reports whether the local node record changed.
     *
     * @return bool Whether the local node record changed meaningfully
     * @throws ClusterDisabledException When cluster mode is disabled
     * @throws ClusterConfigurationException When the node config is missing, invalid or changes the startup role
     * @throws EnvException When a cluster env value cannot be read
     * @throws EnvInvalidValueException When a memory ceiling violates a bound or startup ratio
     * @throws HilosException When the reloaded membership fails its quorum duties
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    public function reload(): bool
    {
        return $this->reloadWithResult()->changed;
    }

    /**
     * Re-reads cluster configuration and refreshes the local node in the registry.
     *
     * Checks the configured role against the startup role before accepting edits.
     * The peer mesh and membership observer receive meaningful changes to the node record.
     * Memory ceiling differences are measured against the process's startup values.
     *
     * @internal
     * @return ClusterReloadResult Membership change and keys whose effective values require a restart
     * @throws ClusterDisabledException When cluster mode is disabled
     * @throws ClusterConfigurationException When the node config is missing, invalid or changes the startup role
     * @throws EnvException When a cluster env value cannot be read
     * @throws EnvInvalidValueException When a memory ceiling violates a bound or startup ratio
     * @throws HilosException When the reloaded membership fails its quorum duties
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    public function reloadWithResult(): ClusterReloadResult
    {
        if (!$this->isEnabled()) {
            throw new ClusterDisabledException('The cluster registry cannot be reloaded while cluster mode is disabled');
        }

        $startupCeilings = Hilos::$env->nodeMemoryCeilings();
        [$identity, $restartRequiredKeys] = Hilos::$env->reloadChecking(
            function (EnvAccessor $env, NodeMemoryCeilings $ceilings) use ($startupCeilings): array {
                $identity = NodeIdentity::fromEnv($env);
                if ($this->identity !== null && $identity->role !== $this->identity->role) {
                    throw new ClusterConfigurationException('CLUSTER_NODE_ROLE takes effect at startup; restart the node to change its role');
                }
                $this->assertRegistryEnabled($env);

                return [$identity, $startupCeilings === null ? [] : $ceilings->changedKeysComparedTo($startupCeilings)];
            },
        );

        $this->identity = $identity;
        $changed = $this->registry()->merge($identity, true, microtime(true), $this->localStart);
        if ($changed) {
            $this->localAnnouncer?->announceLocalNode();
            $this->notifyNodeJoined(ClusterNode::fromIdentity($identity, true, microtime(true)));
        }

        return new ClusterReloadResult($changed, $restartRequiredKeys);
    }

    /**
     * Builds the cluster node snapshot answered by the `cluster:nodes` command.
     *
     * Reads the live membership registry (local node plus any connected peers)
     * when enabled, and reports an empty set when cluster mode is off.
     *
     * @return array{enabled: bool, nodes: list<array<string, mixed>>} Node snapshot payload
     * @throws ClusterConfigurationException When enabled but node config is missing or invalid
     * @throws EnvException When a cluster env value cannot be read
     * @throws ClusterDisabledException When cluster mode is disabled
     */
    public function snapshot(): array
    {
        if (!$this->isEnabled()) {
            return [
                ClusterCommandConstants::FIELD_ENABLED => false,
                ClusterCommandConstants::FIELD_NODES => [],
            ];
        }

        $nodes = [];
        foreach ($this->registry()->snapshot() as $node) {
            $nodes[] = [
                ClusterCommandConstants::FIELD_NODE_ID => $node->nodeId,
                ClusterCommandConstants::FIELD_NODE_NAME => $node->name,
                ClusterCommandConstants::FIELD_NODE_ROLE => $node->role->value,
                ClusterCommandConstants::FIELD_NODE_CAPABILITIES => $node->capabilities,
                ClusterCommandConstants::FIELD_NODE_ONLINE => $node->online,
            ];
        }

        return [
            ClusterCommandConstants::FIELD_ENABLED => true,
            ClusterCommandConstants::FIELD_NODES => $nodes,
        ];
    }

    /**
     * Builds the rich, machine-readable cluster snapshot answered by the
     * `test:cluster:inspect` command (HIL-325).
     *
     * Reports this daemon's own view — membership, the local node's consensus
     * verdicts (leader / term / role / quorum) and lifecycle phase, and the
     * leader-tracked agent placements — so a multi-node test harness can assert on
     * each node deterministically. A node whose leadership seam is not a consensus
     * coordinator (a slave, or a master before the transport builds one) reports null
     * term and role; placements are empty on any non-leader, since that view is
     * leader-owned soft-state. Reports only `enabled: false` when cluster mode is off.
     *
     * A master reports its last saved voter record even during initial assembly or
     * conflict. A worker reports the record of its current direct leader while that
     * source is fresh. The threshold belongs to the reported record, and the vote
     * and quorum fields report the local node's participation.
     *
     * It also reports the browser side of the mesh (HIL-668): how many connections this node's
     * index holds for each node, and how many cross-node deliveries it has accepted for its own
     * browsers. Those two are what a scenario asserts on, because the delivery itself ends at a
     * socket — and a scenario opens no browser, so there is no socket to watch.
     *
     * The database collections this node reads travel out the same way (HIL-750), and for the
     * same want of anything else to watch: what a DB frame is matched against before it takes a
     * hop is this very list, so a scenario asking whether an unread collection stayed home has
     * to be able to see who claimed to read what.
     *
     * Each node row says in `browserEntrance` what state this node knows that node's browser entrance to be
     * in (HIL-2781). Null stands for a node without an entrance and for one whose word is missing here.
     *
     * The node's admin view mode comes from its RT row, which pages read, so a scenario can
     * check that cluster nodes agree about the mode they actually serve (HIL-1274).
     *
     * Why placed work does not run travels out as well (HIL-447): each placement row carries the
     * reason and the gate's refusals of a failed or unplaced record, and `placementRefusals` lists
     * the leader's last failed attempt per agent. Working rows include waiting work with a
     * nullable host, excluding cancellation tombstones. The separate complete placementSnapshot
     * exposes the leader's original after rebuild, or the node's retained immutable copy while
     * following, rebuilding or without a leader. Null means no complete copy is known. Inspection
     * consumes no state, and the retained copy is not a recovered leader registry.
     *
     * One order can be followed across nodes (HIL-2785): `placements` is the leader's account of it,
     * `hostedAgents` what this node itself holds, `moves` the leader's unfinished moves, and while the leader
     * keeps the order its placement id is the same in the first two. A null `hostedAgents` or `moves`, or a null
     * mode and revision in a node's `placementMode`, means that this node does not know: it has no placement, it
     * does not lead, or the node states no mode now and has stated no changed one to this process. An empty
     * list and revision 0 are answers: there is no such work, and the mode was never changed. `placements` and
     * `placementRefusals` keep answering an empty list on a non-leader.
     *
     * A node drain is told from its two sides. `drain` is this node's own record of being drained, whoever leads:
     * null without a drain control, `none` when this process has begun no drain under its current mode revision, so
     * also after a restart, `unknown` until the node has confirmed its own start and mode. The counts and lists
     * of its addresses are null while nothing is collected yet. Its `browserEntrance` and `browsers` are this
     * node's own word (HIL-2781): both are null without an entrance and while the status is `unknown`.
     * `drainPasses` is what the leader is doing about the drains of other nodes and its own: null on a node that
     * leads no drains, for want of leadership or quorum. It lists the passes the leader holds now, and while
     * `scanning` is true some nodes are still to be checked. A pass goes when its drain completes, but can also
     * go when the leader loses the source or its confirmed block, so a missing pass never proves completion: only
     * `drain` of the source does. In a `noDestination` row the refusals are judged now: an empty list means that
     * some node clears the gate, null that they could not be judged.
     *
     * @return array<string, mixed> Inspection snapshot payload
     * @throws PeerTransportException When the leader snapshot metadata is invalid
     * @throws ClusterConfigurationException When enabled but node config is missing or invalid
     * @throws EnvException When a cluster env value cannot be read
     * @throws ClusterDisabledException When cluster mode is disabled
     */
    public function inspect(): array
    {
        if (!$this->isEnabled()) {
            return [ClusterCommandConstants::FIELD_ENABLED => false];
        }

        $leadership = $this->leadership();
        $consensus = $leadership instanceof ConsensusInspection ? $leadership : null;
        $coordinator = $leadership instanceof ClusterCoordinator ? $leadership : null;
        $voterRecord = match (true) {
            $coordinator !== null => $coordinator->voterRecord(),
            $this->peerSessionInspector instanceof PeerServer => $this->peerSessionInspector->leaderVoterRecord(),
            default => null,
        };
        $replicas = $this->rtReplicaInspector?->inspectRtReplicas() ?? [];
        $peerSessions = $this->peerSessionInspector?->inspectPeerSessions() ?? [];
        $hostedAgents = $this->placement()?->hostedAgents();
        $moves = $this->placement()?->pendingMoves();
        $drains = $this->nodeDrainControl();

        $nodes = [];
        foreach ($this->registry()->snapshot() as $node) {
            $nodes[] = [
                ClusterCommandConstants::FIELD_NODE_ID => $node->nodeId,
                ClusterCommandConstants::FIELD_NODE_NAME => $node->name,
                ClusterCommandConstants::FIELD_NODE_ROLE => $node->role->value,
                ClusterCommandConstants::FIELD_NODE_CAPABILITIES => $node->capabilities,
                ClusterCommandConstants::FIELD_NODE_ONLINE => $node->online,
                ClusterCommandConstants::FIELD_NODE_LAST_SEEN => $node->lastSeen,
                ClusterCommandConstants::FIELD_NODE_START => $node->start,
                ClusterCommandConstants::FIELD_NODE_PLACEMENT_MODE => $this->inspectPlacementMode($node),
                ClusterCommandConstants::FIELD_NODE_BROWSER_ENTRANCE => $node->browserEntrance?->value,
            ];
        }

        return [
            ClusterCommandConstants::FIELD_ENABLED => true,
            ClusterCommandConstants::FIELD_LOCAL_NODE_ID => $this->identity()->nodeId,
            ClusterCommandConstants::FIELD_LIFECYCLE_STATE => $this->lifecycleState()->name,
            ClusterCommandConstants::FIELD_LEADER_ID => $leadership->leaderId(),
            ClusterCommandConstants::FIELD_TERM => $consensus?->term(),
            ClusterCommandConstants::FIELD_CONSENSUS_ROLE => $consensus?->consensusRole()->value,
            ClusterCommandConstants::FIELD_HAS_QUORUM => $leadership->hasQuorum(),
            ClusterCommandConstants::FIELD_VOTER_SET => $voterRecord?->toArray(),
            ClusterCommandConstants::FIELD_QUORUM_SIZE => $voterRecord?->quorumSize(),
            ClusterCommandConstants::FIELD_HAS_VOTE => $coordinator?->hasVote() ?? false,
            ClusterCommandConstants::FIELD_VOTING_STATE => $coordinator?->votingState(),
            ClusterCommandConstants::FIELD_NODES => $nodes,
            ClusterCommandConstants::FIELD_PLACEMENTS => $this->inspectPlacements(),
            ClusterCommandConstants::FIELD_PLACEMENT_SNAPSHOT => $this->placement()?->placementSnapshot()?->toArray(),
            ClusterCommandConstants::FIELD_PLACEMENT_REFUSALS_SNAPSHOT => array_map(
                static fn(PlacementRefusalSnapshot $snapshot): array => $snapshot->toArray(),
                $this->placement()?->placementRefusals() ?? [],
            ),
            ClusterCommandConstants::FIELD_HOSTED_AGENTS => $hostedAgents === null ? null : array_map(
                static fn(HostedAgentSnapshot $snapshot): array => $snapshot->toArray(),
                $hostedAgents,
            ),
            ClusterCommandConstants::FIELD_MOVES => $moves === null ? null : array_map(
                static fn(PlacementMoveSnapshot $snapshot): array => $snapshot->toArray(),
                $moves,
            ),
            ClusterCommandConstants::FIELD_DRAIN => $drains?->localReport()->toArray(),
            ClusterCommandConstants::FIELD_DRAIN_PASSES => $drains?->passes()?->toArray(),
            ClusterCommandConstants::FIELD_CLIENT_INDEX => $this->clientConnections?->countsByNode() ?? [],
            ClusterCommandConstants::FIELD_CLIENT_DELIVERIES => $this->clientConnections?->deliveries() ?? 0,
            ClusterCommandConstants::FIELD_CLIENT_TEST_DELIVERIES => $this->clientConnections?->testDeliveries() ?? 0,
            ClusterCommandConstants::FIELD_LAST_CLIENT_ACCEPT_KEY => $this->clientConnections?->lastAcceptKey(),
            ClusterCommandConstants::FIELD_RT_COLLECTIONS => $replicas[ClusterCommandConstants::FIELD_RT_COLLECTIONS]
                ?? [],
            ClusterCommandConstants::FIELD_RT_APPLIED => $replicas[ClusterCommandConstants::FIELD_RT_APPLIED] ?? 0,
            ClusterCommandConstants::FIELD_RT_REFUSED => $replicas[ClusterCommandConstants::FIELD_RT_REFUSED] ?? 0,
            ClusterCommandConstants::FIELD_RT_CLAIM_CONFLICTS =>
                $replicas[ClusterCommandConstants::FIELD_RT_CLAIM_CONFLICTS] ?? 0,
            ClusterCommandConstants::FIELD_RT_CLAIM_REFUSALS =>
                $replicas[ClusterCommandConstants::FIELD_RT_CLAIM_REFUSALS] ?? 0,
            ClusterCommandConstants::FIELD_DB_COLLECTIONS_READ =>
                $replicas[ClusterCommandConstants::FIELD_DB_COLLECTIONS_READ] ?? [],
            ClusterCommandConstants::FIELD_DB_REPLICAS => $this->dbReplicas,
            ClusterCommandConstants::FIELD_DB_REPLICAS_BY_COLLECTION => $this->dbReplicasByCollection,
            ClusterCommandConstants::FIELD_LAST_DB_REPLICA_COLLECTION => $this->lastDbReplicaCollection,
            ClusterCommandConstants::FIELD_ADMIN_VIEW_MODE => Hilos::$rt?->hilosAdminViewModeRuntime?->enabled === true,
            ClusterCommandConstants::FIELD_PEER_SESSIONS => $peerSessions[ClusterCommandConstants::FIELD_PEER_SESSIONS] ?? [],
            ClusterCommandConstants::FIELD_ENDED_PEER_SESSIONS => $peerSessions[ClusterCommandConstants::FIELD_ENDED_PEER_SESSIONS] ?? [],
        ];
    }

    /**
     * Checks whether the environment being read permits a cluster registry.
     *
     * @param ?EnvAccessor $env Candidate configuration, or null to check the live configuration
     * @throws ClusterDisabledException When cluster mode is disabled
     * @throws EnvException When the cluster-enabled flag is invalid
     */
    private function assertRegistryEnabled(?EnvAccessor $env = null): void
    {
        if (!($env ?? Hilos::$env)[EnvConstants::CLUSTER_ENABLED]->bool()) {
            throw new ClusterDisabledException('The cluster registry is unavailable while cluster mode is disabled');
        }
    }

    /**
     * Builds the placement rows from the leader-side placement view, if present.
     *
     * Empty when this node has no placement coordinator (off-cluster) or is not the
     * leader, since the placement view is leader-owned soft-state. A row carries the record's
     * diagnosis (HIL-447): null and an empty list unless the placement failed or is unplaced.
     * Explicit cancellation tombstones stay in the registry but are not work to inspect here.
     *
     * @return list<array<string, mixed>> Placement rows
     */
    private function inspectPlacements(): array
    {
        $placement = $this->placement();
        if ($placement === null) {
            return [];
        }

        $rows = [];
        foreach ($placement->registry()->all() as $record) {
            if ($record->state === PlacementState::Stopped) {
                continue;
            }
            $rows[] = [
                ClusterCommandConstants::FIELD_PLACEMENT_AGENT_TYPE => $record->agentType,
                ClusterCommandConstants::FIELD_PLACEMENT_AGENT_INDEX => $record->agentIndex,
                ClusterCommandConstants::FIELD_PLACEMENT_AGENT_ID => $record->agentId(),
                ClusterCommandConstants::FIELD_NODE_ID => $record->nodeId,
                ClusterCommandConstants::FIELD_PLACEMENT_STATE => $record->state->value,
                ClusterCommandConstants::FIELD_PLACEMENT_REASON => $record->reason,
                ClusterCommandConstants::FIELD_PLACEMENT_REFUSALS => array_map(
                    static fn(PlacementRefusal $refusal): array => $refusal->toArray(),
                    $record->refusals,
                ),
                ClusterCommandConstants::FIELD_PLACEMENT_ID => $record->placementId?->toArray(),
                ClusterCommandConstants::FIELD_PLACEMENT_WORKER_STARTED => $record->workerStarted,
            ];
        }

        return $rows;
    }

    /**
     * Builds the placement-mode object of a node row.
     *
     * A changed mode and its revision outlive the session that stated them; only `confirmed` speaks of the
     * current session. At revision 0 both are known only while the node states them, and null otherwise: the
     * record then says open by default, which is not the node's word.
     *
     * @param ClusterNode $node Node record from the registry
     * @return array{mode: ?string, revision: ?int, confirmed: bool} Placement mode as this node knows it
     */
    private function inspectPlacementMode(ClusterNode $node): array
    {
        $known = $node->placementRevision !== 0 || $node->placementStatedRevision !== null;

        return [
            ClusterCommandConstants::FIELD_MODE => $known ? $node->placementMode->value : null,
            ClusterCommandConstants::FIELD_REVISION => $known ? $node->placementRevision : null,
            ClusterCommandConstants::FIELD_CONFIRMED => $node->placementConfirmed(),
        ];
    }
}
