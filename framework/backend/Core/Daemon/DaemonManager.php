<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Hilos\Cluster\Placement\PlacementRecovery;
use Hilos\Core\Agent\Exception\AgentNotLinkedToWorkerException;
use Hilos\Core\Agent\Exception\AgentNotFoundException;
use Hilos\Core\Agent\Exception\AgentDaemonCreationFailedException;
use Hilos\Core\Agent\Exception\NoSuitableWorkerException;
use Hilos\Core\Agent\Exception\WorkerClientNotFoundException;
use Closure;
use Generator;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\API\Router\Exception\GroupSubscriptionNotFoundException;
use Hilos\API\Router\Exception\PageSubscriptionMismatchException;
use Hilos\API\Router\Exception\PageSubscriptionNotFoundException;
use Hilos\API\Router\HttpRouter;
use Hilos\AdminViewMode\AdminViewModeStartup;
use Hilos\Auth\Session\SessionCookieName;
use Hilos\Backup\BackupSchedule;
use Hilos\Backup\Exception\BackupScheduleException;
use Hilos\Cluster\AgentSignalMesh;
use Hilos\Cluster\AgentSignalSink;
use Hilos\Cluster\PlacementVerdictSink;
use Hilos\Cluster\ClientMesh;
use Hilos\Cluster\ClientSignalSink;
use Hilos\Cluster\ClusterCommandConstants;
use Hilos\Cluster\Clock\ClusterClock;
use Hilos\Cluster\ClusterNode;
use Hilos\Cluster\ClusterRegistry;
use Hilos\Cluster\NodeName;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Consensus\ConsensusInspection;
use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\ReadyWork;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\EventLoop\Exception\EventLoopPollException;
use Hilos\Cluster\Connections\ClusterAcceptKey;
use Hilos\Cluster\Connections\ClusterClientLocation;
use Hilos\Cluster\Exception\ClusterConfigurationException;
use Hilos\Cluster\Exception\ClusterDisabledException;
use Hilos\Cluster\Exception\ClusterException;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Placement\PlacementRegistry;
use Hilos\Cluster\Leadership;
use Hilos\Cluster\LeadershipObserver;
use Hilos\Cluster\MembershipObserver;
use Hilos\Cluster\NodeLifecycleState;
use Hilos\Cluster\Peer\PeerPageAdmission;
use Hilos\Cluster\Peer\ConnectionPolicy;
use Hilos\Cluster\Peer\DTO\PeerDbSyncDTO;
use Hilos\Cluster\Peer\DTO\PeerDbReHydrateDTO;
use Hilos\Cluster\Peer\DTO\PeerAgentRestartDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\FullMeshConnectionPolicy;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Peer\DTO\PeerSourceInterestAnsweredDTO;
use Hilos\Cluster\Peer\PeerSendAdmission;
use Hilos\Cluster\Peer\Topic\SourceInterestPicture;
use Hilos\Cluster\Peer\Session\PeerFrameReply;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerUploadActionReply;
use Hilos\Cluster\Placement\BestFitPlacementPolicy;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\PlacementExecutor;
use Hilos\Cluster\Placement\PlacementObserver;
use Hilos\Cluster\Placement\PlacementRestartSink;
use Hilos\Cluster\Placement\PlacementPolicy;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Cluster\Probe\ProbeFleetSupervisor;
use Hilos\Cluster\DbSyncMesh;
use Hilos\Cluster\DbSyncSink;
use Hilos\Cluster\Peer\DTO\PeerRtClaimEntry;
use Hilos\Cluster\Peer\DTO\RtClaimRefusal;
use Hilos\Cluster\Peer\RtClaimRefusalList;
use Hilos\Cluster\RtClaimMesh;
use Hilos\Cluster\RtClaimSink;
use Hilos\Cluster\RtReplicaInspector;
use Hilos\Cluster\RtSyncMesh;
use Hilos\Cluster\RtSyncSink;
use Hilos\Cluster\SourceInterestMesh;
use Hilos\Constants\ApiEndpoint;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\AgentId;
use Hilos\Core\Agent\DTO\AgentsGoneSignalData;
use Hilos\Core\Agent\AgentRegistry;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Agent\Daemon\AgentStartSink;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\CLI\DTO\DaemonStatusDTO;
use Hilos\Core\CLI\Exception\TestOnlyCommandOnProductionException;
use Hilos\Core\Daemon\DaemonMeasurements;
use Hilos\Core\Daemon\Cron\CronRule;
use Hilos\Core\Daemon\Cron\CronScheduleTestOperation;
use Hilos\Core\Daemon\Cron\Exception\CronException;
use Hilos\Core\Daemon\Cron\CronRuleOrigin;
use Hilos\Core\Daemon\Cron\Exception\CronRuleNameException;
use Hilos\Core\Daemon\Master\DaemonStatus;
use Hilos\Core\Daemon\Master\MasterFailureUnit;
use Hilos\Core\Daemon\Module\DaemonModule;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\Exception\NativeEventUnavailableException;
use Hilos\Core\Group\DTO\GroupLeaveAllSignalData;
use Hilos\Core\Group\DTO\GroupSubscriptionErrorSignalData;
use Hilos\Core\Group\GroupErrorCode;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\InvalidStateException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Exception\MissingRequiredParameterException;
use Hilos\Core\Exception\ProcessException;
use Hilos\Core\Http\RootInfoHandler;
use Hilos\Core\Http\StatusHandler;
use Hilos\Core\Page\Config\PageAgentIndexSource;
use Hilos\Core\Page\DTO\PageAccessReassessConnectionsSignalData;
use Hilos\Core\Page\DTO\PageAccessReassessSessionSignalData;
use Hilos\Core\Page\DTO\PageAccessReassessUserSignalData;
use Hilos\Core\Page\DTO\PageActionErrorSignalData;
use Hilos\Core\Page\DTO\PageResubscribeSignalData;
use Hilos\Core\Page\DTO\PageSubscriptionErrorSignalData;
use Hilos\Core\Page\PageAccessReassessment;
use Hilos\Core\Page\PageErrorCode;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\Destination\AgentAddressedDestination;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\Destination\AllClientsDestination;
use Hilos\Core\Router\Destination\SessionClientsDestination;
use Hilos\Core\Router\Destination\CommandReplyDestination;
use Hilos\Core\Router\Destination\Destination;
use Hilos\Core\Router\Destination\RemoteAgentDestination;
use Hilos\Core\Router\Destination\UnknownAgentDestination;
use Hilos\Core\Router\Destination\WebSocketDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\PageAgentAddress;
use Hilos\Core\Router\PageSubscription;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\LocalAgentSignalSend;
use Hilos\Core\Router\SignalDelivery;
use Hilos\Core\Router\UnconfirmedSignalData;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\Interest\SourceReaderMap;
use Hilos\Files\Upload\UploadMemoryMaster;
use Hilos\Socket\WebSocket\Delivery\DeliveryCleanup;
use Hilos\Socket\WebSocket\Delivery\DeliverySettingsMirror;
use Hilos\Socket\WebSocket\Delivery\DeliveryFrame;
use Hilos\Files\Upload\UploadMemoryTestDoor;
use Hilos\Files\Upload\UploadMemoryTestDelivery;
use Hilos\Files\Upload\DTO\UploadMemoryTestRequest;
use Hilos\Cluster\Probe\ClusterProbe;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Utils\Helpers\RandomHelper;
use Hilos\Socket\WebSocket\DTO\DeliveryCompleteSignalData;
use Hilos\Socket\WebSocket\DTO\HandshakeResponseSignalData;
use Hilos\Files\Upload\DTO\UploadCreditRequestSignalData;
use Hilos\Files\Upload\DTO\UploadStateSignalData;
use Hilos\Runtime\State\Item\HilosUpload as StateHilosUpload;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketEnvelopeAware;
use Hilos\Core\Sync\DTO\DbReHydrateSignalData;
use Hilos\Core\Sync\DTO\DbSyncClearedSignalData;
use Hilos\Core\Sync\DTO\DbSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\DbSyncDeletedSignalData;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncDeletedSignalData;
use Hilos\Core\Sync\DTO\RtSyncSignalDataInterface;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Core\Sync\DTO\SyncSignalDataInterface;
use Hilos\Database\ChangeLog\CustomTriggerWriteColumnSource;
use Hilos\Database\DbSyncApplicator;
use Hilos\Database\DbSyncAdmission;
use Hilos\Database\DTO\ReHydrateVerdict;
use Hilos\Database\ReHydrateRound;
use Hilos\DaemonSection\DaemonCronPicture;
use Hilos\DaemonSection\DaemonCronRuleReport;
use Hilos\DaemonSection\DaemonHttpPicture;
use Hilos\DaemonSection\DaemonHttpRoutePicture;
use Hilos\DaemonSection\DaemonClockPicture;
use Hilos\DaemonSection\DaemonClockReading;
use Hilos\DaemonSection\DaemonConsensusPicture;
use Hilos\DaemonSection\DaemonNodeStanding;
use Hilos\DaemonSection\DTO\DaemonAgentRestartRequestSignalData;
use Hilos\DaemonSection\DTO\DaemonMasterCronSignalData;
use Hilos\DaemonSection\DTO\DaemonMasterHttpSignalData;
use Hilos\DaemonSection\DTO\DaemonMasterMeasurementsSignalData;
use Hilos\DaemonSection\DTO\DaemonMasterProcessRosterSignalData;
use Hilos\DaemonSection\DTO\DaemonMasterReportNowSignalData;
use Hilos\DaemonSection\DTO\DaemonMasterStandingSignalData;
use Hilos\ProtectedMode\ProtectedModeWorkerDispatch;
use Hilos\ProtectedMode\DaemonProtectedModeExecutor;
use Hilos\ProtectedMode\DTO\ProtectedModeStateSignalData;
use Hilos\ProtectedMode\Exception\ProtectedModeFreezeUnreadableException;
use Hilos\ProtectedMode\ProtectedModeAgentFreezer;
use Hilos\ProtectedMode\ProtectedModeClientNotifier;
use Hilos\ProtectedMode\ProtectedModeEntryGate;
use Hilos\ProtectedMode\ProtectedModeCommandConstants;
use Hilos\ProtectedMode\ProtectedModeFreezeStore;
use Hilos\ProtectedMode\ProtectedModeInitiatorRelay;
use Hilos\ProtectedMode\ProtectedModeWatchdog;
use Hilos\ProtectedMode\ProtectedModeSourceBinding;
use Hilos\ProtectedMode\ProtectedModeSyncScheduler;
use Hilos\ProtectedMode\DTO\ProtectedModeWatchdogSnapshot;
use Hilos\ProtectedMode\StandaloneProtectedMode;
use Hilos\Runtime\Exception\Actions\RtActionsCollectionNameNullException;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\TruthSource\RtTruthSourceWriteNotAllowedException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Runtime\RtSnapshot;
use Hilos\Runtime\RtSnapshotBasis;
use Hilos\Runtime\RtSnapshotRead;
use Hilos\Runtime\Snapshot\RtSnapshotImport;
use Hilos\Runtime\Snapshot\RtSnapshotScope;
use Hilos\Runtime\Snapshot\RtSnapshotStatus;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\Snapshot\RtWorkLane;
use Hilos\Runtime\Snapshot\RtWorkScheduler;
use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Runtime\Stream\RtSyncStreamOperation;
use Hilos\Runtime\Stream\RtSyncStreamSettle;
use Hilos\Runtime\Stream\RtSyncStreamSnapshot;
use Hilos\Runtime\Stream\RtWorkerThawCapture;
use Hilos\Runtime\RtMembershipVersion;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Runtime\RtStaleness;
use Hilos\Runtime\RtSyncApplicator;
use Hilos\Runtime\State\Item\AdminViewModeRuntime as StateAdminViewModeRuntime;
use Hilos\Runtime\State\Item\HilosClusterNode as StateHilosClusterNode;
use Hilos\Runtime\State\Item\HilosSessionRotation as StateHilosSessionRotation;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\State\Item\RtState;
use Hilos\Runtime\State\Item\TableLagRuntime as StateTableLagRuntime;
use Hilos\Runtime\State\Item\TableRefusalRuntime as StateTableRefusalRuntime;
use Hilos\TruthSource\RtClusterClaimRegistry;
use Hilos\TruthSource\RtNodeSourceMap;
use Hilos\TruthSource\RtReplicaOriginMap;
use Hilos\TruthSource\RtReplicaConfirmation;
use Hilos\TruthSource\RtSourcePlan;
use Hilos\TruthSource\RtSourceReports;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Environment\Exception\EnvException;
use Hilos\Environment\NonProductionGate;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Socket\Client\ClientInterface;
use Hilos\Socket\Client\Interface\WebSocketClientInterface;
use Hilos\Socket\Client\Interface\WorkerClientInterface;
use Hilos\Socket\Client\WebSocketClient;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusal;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Command\CommandReplyOrigins;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use Hilos\Socket\Server\CommandServer;
use Hilos\Socket\Server\HttpServer;
use Hilos\Socket\Server\LocalSignalWait;
use Hilos\Socket\Server\ServerInterface;
use Hilos\Socket\Server\AbstractServer;
use Hilos\Socket\Server\AbstractTlsServer;
use Hilos\Socket\Server\WebSocketServer;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\SocketException;
use Hilos\Socket\Exception\SocketTlsHandshakeException;
use Hilos\Socket\WebSocket\DTO\WebSocketCloseSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketFrameBinarySignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketAcceptKeySignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupUnsubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupUpdateSubscriptionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUnsubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUpdateSubscriptionSignalDTO;
use Hilos\Socket\WebSocket\Liveness\WebSocketLivenessMoment;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\Worker\DTO\CronSignalDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\DaemonWorkerSignalDTO;
use Hilos\Socket\Worker\DTO\DbReHydrateCompleteDTO;
use Hilos\Socket\Worker\DTO\WorkerDbReHydrateMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbReReadMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncClearedMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncCreatedMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncDeletedMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncUpdatedMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerGroupLeaveAllDTO;
use Hilos\Socket\Worker\DTO\WorkerPageAccessReassessConnectionsMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerPageAccessReassessMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerRtStalenessMessageDTO;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Status\DTO\StatusFilesChangedSignalData;
use Hilos\Utils\ClientReadFailureLog;
use Hilos\Utils\Logger;
use Random\RandomException;
use JsonException;
use LogicException as NativeLogicException;
use SplQueue;
use Throwable;
use WeakMap;
use WeakReference;
use Hilos\Socket\Worker\DTO\WorkerTestOrmForgottenDTO;
use Hilos\Socket\Worker\DTO\WorkerTestCronFiredDTO;
use Hilos\Socket\Worker\DTO\WorkerTestAccountOperationProbedDTO;
use Hilos\Socket\Worker\DTO\WorkerTestCronScheduleDTO;
use Hilos\Socket\Worker\DTO\WorkerTestCronScheduleResultDTO;

/**
 * Abstract base for daemon processes. run() owns the main loop: it drains ready
 * socket events through the libevent event loop, ticks registered servers,
 * dispatches due cron rules, and flushes accumulated signals once per
 * non-blocking iteration.
 *
 * Child classes supply the signal router and agent manager daemon through
 * createSignalRouter() and createAgentManagerDaemon(); the per-iteration work is
 * dispatched by node lifecycle phase (see {@see dispatchRoleTick()}), with an
 * optional no-op hook per phase that child classes may override.
 *
 * The manager is also the cluster membership, leadership, and placement observer: it
 * registers itself on the cluster context at start and exposes {@see onNodeJoined()} /
 * {@see onNodeLeft()} hooks so a project can react to nodes joining and leaving the
 * mesh, plus {@see onBecameLeader()} / {@see onLostLeadership()} /
 * {@see onQuorumGained()} / {@see onQuorumLost()} for the consensus transitions, the
 * broad {@see onClusterWorkStop()} directive on quorum loss or a planned graceful-leave,
 * and {@see onPlacementDegraded()} when failover cannot re-place an orphaned agent. The
 * node up/down defaults also drive placement failover, so an override must call the parent.
 */
abstract class DaemonManager extends BaseManager implements
    SignalDispatchHost,
    UploadMemoryTestDoor,
    MembershipObserver,
    LeadershipObserver,
    RtClaimSink,
    PlacementObserver,
    PlacementRestartSink,
    ConnectionDropper,
    ClientSocketDetacher,
    LiveConnectionRoster,
    ContainedFailureSink,
    AbandonedCommandSink,
    AgentRestartDoor,
    TestOrmForgetDoor,
    DaemonNodeReportTestDoor,
    CronFireTestDoor,
    AccountOperationProbeTestDoor,
    ConnectionLivenessTestDoor,
    PageAgentRestartDoor,
    AgentSignalSink,
    PlacementVerdictSink,
    AgentLossSink,
    AgentStartSink,
    MasterSignalSender,
    DaemonStatusSource,
    ProtectedModeSnapshotSource,
    ProtectedModeAdmissionRecorder,
    ProtectedModeClientNotifier,
    RtSyncSink,
    RtReplicaInspector,
    DbSyncSink,
    ClientSignalSink
{
    /** Explicit opt-in to a project's atomic updateSubscriptions() override during retained dispatch. */
    protected const bool USE_SUBSCRIPTION_CALLBACK = false;

    /** @var string Error code a browser is answered with when the node serving its page cannot be reached */
    /** Master signal ownership is native; workers retain their separate receiver. */
    protected const array SIGNAL_FUNCTIONS = ['pcntl_sigprocmask'];

    private const array MASTER_PROCESS_SIGNALS = [SIGTERM, SIGINT, SIGHUP];

    private const string SUBSCRIPTION_NODE_UNREACHABLE_CODE = 'node_unreachable';
    private const string SUBSCRIPTION_NODE_UNREACHABLE_REASON = 'the node serving it is unreachable';

    /** @var string Error code a browser is answered with when the agent serving its page could not be started here */
    private const string SUBSCRIPTION_AGENT_UNAVAILABLE_CODE = 'agent_unavailable';

    /** @var string Message a browser is answered with when no registered class serves the group it named */
    private const string SUBSCRIPTION_GROUP_UNSERVED_MESSAGE = 'This channel is not available.';

    /** @var string Refusal an operator is answered with when no agent owns the command they named: command */
    private const string COMMAND_UNOWNED_MESSAGE = 'No agent in this installation answers %s';

    /** @var string Refusal an operator is answered with when nothing placed the agent owning the command: command */
    private const string COMMAND_UNPLACED_MESSAGE = 'No node of this cluster runs the agent that answers %s';

    /** Browser text for an action whose delivery was refused before handoff. */
    private const string ACTION_UNDELIVERED_REASON = 'Сейчас это действие недоступно, попробуйте позже';

    /** @var string Refusal an operator is answered with when the peer transport refuses the command */
    private const string COMMAND_NODE_UNREACHABLE_MESSAGE = 'The node running the agent for %s is unreachable';

    /** Journal reason shared by unreachable command and HTTP requests. */
    private const string AGENT_UNREACHABLE_REASON = 'the agent that answers it could not be reached';

    /** @var string Refusal an operator is answered with when the agent owning the command could not be started: command */
    private const string COMMAND_START_REFUSED_MESSAGE = 'The agent that answers %s could not be started on this node';

    /** @var string Refusal an operator is answered with when the worker hosting the agent died mid-start: command */
    private const string COMMAND_WORKER_LOST_MESSAGE = 'The worker running the agent that answers %s went down';

    /** @var string Refusal an operator is answered with when the freeze holds the addressed agent stopped */
    private const string COMMAND_FROZEN_OUT_MESSAGE = 'Protected mode holds this node; the agent that answers %s is not started';

    /** @var string Refusal an operator is answered with when the addressed agent has no space for another waiting request */
    private const string COMMAND_HOLD_FULL_MESSAGE = 'Too many requests are already waiting for the agent that answers %s';

    /** @var string How the master facade's log line names "every worker of this node" as an addressee */
    private const string MASTER_SIGNAL_WORKERS_LABEL = 'workers';

    /**
     * @var string Why a signal to an agent was refused when no node is known to host it.
     *
     * One reason covers every way the address can be missing - a follower with no placement view
     * yet, a cluster mid-election with no leader to name, an agent nothing has placed. They are
     * one outcome to the sender and a second reason code would only invite treating them apart,
     * which nothing here can do (HIL-670).
     */
    private const string AGENT_NO_KNOWN_NODE_REASON = 'no known node';

    /** @var string Address of the loop iteration on the card of a failure contained there */
    private const string LOOP_FAILURE_ADDRESS = 'daemon loop';

    /** @var string Address of the project's cluster-singleton hook on the card of a start failure contained around it */
    private const string SINGLETON_HOST_ADDRESS = 'cluster singletons';

    /** @var string Journal line for a failure the project's hook raised: class, file, line, message */
    private const string HOOK_FAILURE_FORMAT = 'Failure in the contained-failure hook: %s in %s:%d - %s';

    /** @var float Seconds between stuck-readiness log lines while the WebSocket server waits for startup agents */
    private const float READINESS_LOG_INTERVAL = 60.0;

    private const int READINESS_AGENTS_PER_PORTION = 64;

    /**
     * @var float Seconds the re-hydrate barrier waits when its configured timeout cannot be read
     *
     * Not the catalog default under another name: that one is the value an operator may tune, this
     * one is what a node falls back on when the tuning itself is unreadable, and the two would move
     * for different reasons.
     */
    private const float DB_REHYDRATE_TIMEOUT_FALLBACK_SECONDS = 30.0;

    /** @var string What a restored freeze whose row names no operation is called in the startup line */
    private const string UNNAMED_FROZEN_OPERATION = '(unnamed)';

    /** @var float Seconds between attempts at a policy placement that has not taken */
    private const float POLICY_PLACEMENT_RETRY_SEC = 5.0;

    private const float PROCESS_ROSTER_COALESCE_SECONDS = 0.5;
    private const float PROCESS_ROSTER_REANNOUNCE_SECONDS = 60.0;
    private const int PROCESS_ROSTER_ROWS_PER_PASS = 100;

    /** Maximum sockets examined by the leader-page recovery walk in one master pass. */
    private const int LEADER_PAGE_RECOVERY_SOCKETS_PER_PASS = 64;

    /** Bound the amount of freshness metadata added to an original cut in one step. */
    private const int RT_FREEZE_ROWS_PER_BATCH = 32;
    /** Maximum typical notice bytes before starting a separate batch. */
    private const int RT_FREEZE_BYTES_PER_BATCH = 4096;
    /** JSON escaping can require six bytes for a single source byte. */
    private const int RT_FREEZE_MAX_ESCAPED_BYTES_PER_ID_BYTE = 6;
    /** Steps a staged snapshot generation takes for each unit of work it asks of its link stream's share */
    private const int RT_SNAPSHOT_STEPS_PER_WORK = 8;
    /** Logical bytes a staged snapshot generation asks of its link stream's share for each unit of work */
    private const int RT_SNAPSHOT_BYTES_PER_WORK = 4096;

    /** Maximum dispatch time before returning to the iteration's I/O and due owners. */
    private const int SIGNAL_DISPATCH_BUDGET_NS = 2 * TimeConstants::NS_PER_MILLISECOND;
    /** Delay before reconsidering a refused worker freeze visit. */
    private const float RT_REPLICA_FREEZE_RETRY_SECONDS = 0.1;

    private const float CRON_FRAME_REANNOUNCE_SECONDS = 60.0;
    private const float STANDING_SAMPLE_SECONDS = 1.0;
    private const float STANDING_REANNOUNCE_SECONDS = 60.0;
    private const float HTTP_FRAME_SAMPLE_SECONDS = 1.0;
    private const float HTTP_FRAME_REANNOUNCE_SECONDS = 60.0;
    private const float MEASUREMENT_SAMPLE_SECONDS = 5.0;
    private const float MEASUREMENT_REANNOUNCE_SECONDS = 60.0;

    /** Random bytes distinguishing one upload ledger master boot from every other. */
    private const int UPLOAD_MASTER_ID_BYTES = 16;

    /** Random entropy carried in one opaque schedule pause id. */
    private const int CRON_PAUSE_NONCE_BYTES = 16;

    /** JSON tuple: agent id, rule name, nonce hex. */
    private const int CRON_PAUSE_SELECTOR_FIELDS = 3;

    /** @var list<ServerInterface> registered servers */
    protected array $servers = [];

    /** @var ?HttpRouter HTTP router instance */
    protected ?HttpRouter $httpRouter = null;

    /** @var EventLoop Event loop for epoll */
    protected EventLoop $eventLoop;

    /** @var AgentManagerDaemon Agent manager daemon instance */
    protected AgentManagerDaemon $agentManagerDaemon;

    /** Sole owner of retained signal work and scheduling. */
    private ?SignalDispatcher $signalDispatcher = null;

    /** @var ?Closure(ReHydrateVerdict): void Continuation owned only by the current local catch-up round */
    private ?Closure $reHydrateContinuation = null;

    /** Exact local round that owns the continuation, including across loop rebinds. */
    private ?int $reHydrateContinuationRound = null;

    private ?ReadyWork $reHydrateWork = null;
    private ?EventLoopTimer $reHydrateTimer = null;
    private ?AgentManagerDaemon $reHydrateOwner = null;

    /** @var ?Closure(): void Exact owner binding, removed without stealing a replacement */
    private ?Closure $reHydrateWake = null;

    private int $reHydrateBindingGeneration = 0;
    private int $reHydrateTimerRound = 0;
    private bool $reHydrateRoundReady = false;

    /** @var ?float Shutdown start time (null if not shutting down) */
    private ?float $shutdownStartTime = null;

    /** One monotonic ceiling paired with shutdownStartTime, unchanged by later wall-clock jumps. */
    private ?float $shutdownDeadline = null;
    private ?EventLoopTimer $shutdownTimer = null;

    /** Enabled only by run(); direct guarded-iteration consumers remain nonblocking. */
    private bool $nativeWaitEnabled = false;

    /** A broken native base cannot drive a graceful drain; prepare once, then retire. */
    private bool $nativeBaseFailed = false;

    /** @var array<int, true> Coalesced native control facts, consumed at the lifecycle phase */
    private array $pendingProcessSignals = [];

    private bool $processSignalsAttached = false;

    /** Whether this departure has let its browsers close (HIL-1207). */
    private bool $browsersReleased = false;

    /** Process-local terminal phase, entered only after graceful completion or its ceiling. */
    private bool $nativeOwnersRetired = false;

    /**
     * @var DaemonDeparture Why this node is leaving, as run() reports it to the entrypoint
     *
     * The reason is assigned by a failure, never by a request to leave: only the forced
     * paths write here, and an ordinary stop is the default this field is born with. Both
     * consequences are wanted. A failure that happens after SIGTERM still marks the
     * departure forced, because the node is unhealthy either way; and a request to leave
     * that arrives after a failure does not erase the diagnosis, because it writes nothing
     * at all. No "the first cause wins" guard is needed or written - it is a property of
     * the construction rather than a check. The expiry of shutdownTimeout writes nothing
     * either: missing the deadline is a slow close, not a failure.
     */
    protected DaemonDeparture $departure = DaemonDeparture::Stopped;

    /** @var float Shutdown timeout in seconds */
    protected float $shutdownTimeout = 20.0;

    /** @var array<string, CronRule> cron rules by name */
    private array $cronRules = [];

    /** @var int Last cron check minute timestamp (minute-level, from floor(time() / 60)) */
    private int $lastCronCheckMinute = -1;

    /** @var bool Flag indicating if initial workers are ready */
    private bool $workersReady = false;

    private ?EventLoopTimer $cronMinuteTimer = null;

    /** @var ?float Original monotonic deadline, retained across loop rebinds */
    private ?float $cronMinuteDeadline = null;

    private bool $cronSchedulingEnabled = false;

    private bool $cronMinuteDue = false;

    private ?EventLoopTimer $roleTickTimer = null;

    /** @var ?WeakReference<EventLoop> Current native binding, absent before startup or after detach */
    private ?WeakReference $roleTickLoop = null;

    /** @var ?WeakReference<ClusterContext> Exact facade incarnation, without retaining its graph */
    private ?WeakReference $roleTickCluster = null;

    /** @var ?WeakReference<Leadership> Exact leadership source, even when the logical phase stays unchanged */
    private ?WeakReference $roleTickLeadership = null;

    private ?NodeLifecycleState $roleTickState = null;
    private ?float $roleTickDeadline = null;
    private int $roleTickGeneration = 0;
    private bool $roleTickDue = false;
    private bool $roleTickSourceChanged = false;
    private bool $roleTickDetached = false;

    private ?MasterHeartbeat $masterHeartbeat = null;
    private ?EventLoopTimer $masterHeartbeatTimer = null;
    private bool $masterHeartbeatDue = false;

    private ?EventLoopTimer $analyticsFlushTimer = null;

    /** @var ?WeakReference<AnalyticsCollector> Exact facade incarnation without retaining a replaced collector */
    private ?WeakReference $analyticsSource = null;

    /** @var ?Closure(): void Exact collector observer removed on rebind */
    private ?Closure $analyticsWake = null;

    private int $analyticsGeneration = 0;

    private bool $analyticsFlushDue = false;

    private bool $dispatchingAnalyticsFlush = false;

    private ?EventLoopTimer $clientReadSummaryTimer = null;

    /** @var ?Closure(): void Exact process-local limiter observer */
    private ?Closure $clientReadSummaryWake = null;

    private int $clientReadSummaryGeneration = 0;

    private bool $clientReadSummaryDue = false;

    private bool $dispatchingClientReadSummary = false;

    private AgentDeclarationDuty $policyDeclarations;

    /** @var ?class-string<Hilos> Catalog identity; stable passes never walk AGENTS */
    private ?string $policyDeclarationApp = null;

    /**
     * @var bool True once this node's cluster-singleton agents have been started for
     *     the current leadership term. Set by the leader-gated ensure-once
     *     ({@see ensureSingletonsStarted()}); cleared on leadership loss by
     *     {@see stopClusterSingletons()} so a later promotion re-runs the start,
     *     and on a worker lost with agents by {@see rearmSingletonStart()}.
     */
    private bool $singletonsStarted = false;

    /** @var bool Process-local guarded bootstrap lifetime; no native handle or shared RT state */
    private bool $singletonStartAttached = false;

    /** @var bool True once the WebSocket server has been started */
    private bool $webSocketStarted = false;

    /** @var ?float Monotonic seconds when workers became ready; role changes do not reset it */
    private ?float $readinessWaitSince = null;

    private ?ReadyWork $readinessWork = null;

    private ?EventLoopTimer $readinessTimer = null;

    private ?ClusterCoordinator $readinessCoordinator = null;

    /** @var ?list<string> Current bounded startup-agent walk, null while waiting for a fact */
    private ?array $readinessAgents = null;

    private int $readinessAgentOffset = 0;

    /** @var list<string> Unstarted agents collected by the current portioned walk */
    private array $readinessPending = [];

    /** Sole process-private upload ledger; test-only activation also works without the product feature. */
    private ?UploadMemoryMaster $uploadMemory = null;

    /** Process-private delivery settings, shared by this master's transport servers. */
    private ?DeliverySettingsMirror $deliverySettings = null;

    /** @var ?float Monotonic seconds of the last stuck-readiness log line */
    private ?float $lastReadinessLogAt = null;

    /** @var ?string What this node owned when it last offered its RT state; null before the first pass */
    private ?string $rtOwnershipSignature = null;
    /** A readiness transition still needs reconciliation even if the offer signature returns to its old value. */
    private bool $rtCopyOwnershipPending = false;

    private ?int $rtOwnershipReportRevision = null;

    private ?int $rtOwnershipMembershipRevision = null;

    /** @var ?WeakReference<RtNodeSourceMap> Exact report owner without retaining a departed map */
    private ?WeakReference $rtOwnershipSourceMap = null;

    /** @var ?WeakReference<RtClaimMesh> Publisher for the last queued local claims */
    private ?WeakReference $rtClaimsMesh = null;

    /** @var ?WeakReference<RtNodeSourceMap> Exact report ledger for the last queued local claims */
    private ?WeakReference $rtClaimsSourceMap = null;

    private ?int $rtClaimsReportRevision = null;

    /** @var ?WeakReference<RtContext> Exact runtime basis; null represents an actually absent context */
    private ?WeakReference $rtOwnershipRuntime = null;

    private bool $rtOwnershipAttached = false;

    private bool $rtOwnershipDue = false;

    private bool $rtOwnershipBasisKnown = false;

    private int $rtOwnershipGeneration = 0;

    private ?ReadyWork $rtOwnershipWork = null;

    /** @var ?Closure(?string, ?string): void Exact process-private membership binding */
    private ?Closure $rtOwnershipWake = null;

    /** @var ?WeakReference<AgentManagerDaemon> Current claim-report receiver */
    private ?WeakReference $rtOwnershipBoundAgents = null;

    /** @var ?WeakReference<RtNodeSourceMap> Current claim ledger, without retaining a departed source */
    private ?WeakReference $rtOwnershipBoundMap = null;

    /** @var ?WeakReference<RtContext> Current runtime incarnation */
    private ?WeakReference $rtOwnershipBoundRuntime = null;

    /** @var ?WeakReference<PeerServer> Current transport owner; handshake remains its own handover cue */
    private ?WeakReference $rtOwnershipBoundMesh = null;

    private ?int $rtOwnershipObservedReportRevision = null;

    private ?int $rtOwnershipMountRevision = null;

    /** @var ?list<string> Original complete announcement's RT names; null means no query debt, unlike an empty list */
    private ?array $readerInterestQueryCollections = null;

    private bool $readerInterestAttached = false;

    /** @var ?WeakReference<AgentManagerDaemon> Exact receiver whose announcement owes the following query */
    private ?WeakReference $readerInterestQueryOwner = null;

    /** @var ?WeakReference<SourceReaderMap> Original reader source, qualified by identity rather than report revision */
    private ?WeakReference $readerInterestQueryMap = null;

    private bool $connectionChangesAttached = false;

    private bool $connectionChangesDue = false;

    private bool $connectionChangesBasisKnown = false;

    /** @var ?WeakReference<ClusterContext> Exact facade at the last local diff attempt */
    private ?WeakReference $connectionChangesCluster = null;

    /** @var ?WeakReference<ClusterClientLocation> Sole announced local basis, never copied here */
    private ?WeakReference $connectionChangesIndex = null;

    /** @var ?WeakReference<WebSocketServer> Exact observed roster owner, without retaining departed transports */
    private ?WeakReference $connectionChangesServer = null;

    /** @var ?WeakReference<PeerServer> Transport of the last attempt; replacement does not reset the index */
    private ?WeakReference $connectionChangesMesh = null;

    private ?int $connectionChangesSocketRevision = null;

    private ?int $connectionChangesAttachmentRevision = null;

    /** @var int Remote RT frames this node has applied to the copy it holds */
    private int $rtFramesApplied = 0;

    /** @var int Remote RT frames this node refused because it writes what they carried */
    private int $rtFramesRefused = 0;

    /**
     * @var ?int Membership version this master has already mirrored into runtime state; null before
     *      the first publication, and left null for the life of a node started without clustering,
     *      which has no registry to count versions of (HIL-337)
     */
    private ?int $publishedClusterVersion = null;

    /** Last available consensus fact observed by this source master. */
    private ?int $leaderPageRecoveryRevision = null;

    /** Last selected page address when the epoch walk captured its viewer cohort. */
    private int $leaderPageRecoverySourceWatermark = 0;

    /** @var ?Closure(string, string, int): Generator<int, ?PendingPageRecoveryAddress> Addresses at the leader epoch fact */
    private ?Closure $leaderPageRecoveryAddresses = null;


    private ?ClusterCoordinator $leaderPageRecoveryOwner = null;

    private ?Closure $leaderPageRecoveryWake = null;

    private ?ReadyWork $leaderPageRecoveryWork = null;

    private int $leaderPageRecoveryGeneration = 0;

    /** A changed fact or an unfinished valid cohort, never mere cluster availability. */
    private bool $leaderPageRecoveryReady = false;

    /** @var ?WeakReference<ClusterCoordinator> Consensus incarnation of the retained epoch */
    private ?WeakReference $leaderPageRecoveryBasisOwner = null;

    /** @var ?WeakReference<SignalRouter> Subscription owner of the retained epoch */
    private ?WeakReference $leaderPageRecoveryBasisRouter = null;

    /**
     * Private cursor over this master's sockets and immutable subscription records at an epoch.
     * No other process reads it; a restart discards this work along with these sockets.
     *
     * @var ?Generator<WebSocketClientInterface, ?PageSubscription>
     */
    private ?Generator $leaderPageRecovery = null;

    /** @var int RT ownership clashes this node has named as leader (HIL-696) */
    private int $rtClaimConflicts = 0;

    /** @var int Claims of this node's own agents the leader has refused (HIL-696) */
    private int $rtClaimRefusals = 0;

    /**
     * @var RtClusterClaimRegistry Who in the mesh claims the right to write which RT state.
     *
     * Kept empty off the leader's chair. A fresh leader rebuilds it each term, folding its
     * own claims locally ahead of the peer replies.
     */
    private RtClusterClaimRegistry $rtClaimRegistry;
    private ?int $rtClaimElectionPendingTerm = null;

    /** @var array<string, RtClaimRefusalList> Last normalized decisions per remote recipient in this authority */
    private array $preparedRemoteRtClaimRefusals = [];

    /** @var ?WeakMap<RtClaimRefusal, bool> Exact remote handoffs, false while the placement call is on the stack */
    private ?WeakMap $remoteRtClaimRefusalHandoffs = null;

    /** @var CommandReplyOrigins Node holding each console connection answered on this node */
    private readonly CommandReplyOrigins $commandReplyOrigins;

    /** Open restarts of agents hosted by this master. */
    private readonly AgentRestarts $agentRestarts;

    /** Connection-bound test-only ORM waits owned by this master. */
    private readonly TestOrmForgetRequests $testOrmForgetRequests;

    /** Held test-only asks for this node's Daemon report, each waiting for a fresh process roster. */
    private readonly DaemonNodeReportTestRequests $daemonNodeReportTestRequests;

    /** Held test-only asks to fire an agent's cron rule now, each waiting for the worker running the agent. */
    private readonly CronFireTestRequests $cronFireTestRequests;

    /** Connection-bound local test probe waits. */
    private readonly AccountOperationProbeTestRequests $accountOperationProbeTestRequests;

    /** Browser waiters, separate from the restart records and console connections. */
    private readonly PageAgentRestarts $pageAgentRestarts;

    /** @var ?float Seconds to wait for required agents before opening the WebSocket degraded; null = wait forever */
    protected ?float $readinessTimeout = null;

    /**
     * @var ProtectedModeWatchdog Watcher over a freeze that stops moving (HIL-482).
     *
     * Built with the manager rather than when a freeze begins, because one of the things it has to
     * notice - the initiator agent stopping - is an event it can only catch by being there when it
     * happens. It costs nothing while no node is frozen: a tick over an inactive row returns at its
     * first branch.
     */
    private ProtectedModeWatchdog $protectedModeWatchdog;

    private ProtectedModeSourceBinding $protectedModeSourceBinding;

    /**
     * @var ProtectedModeEntryGate Door a freeze request knocks on, held while the roster settles (HIL-1000).
     *
     * Built with the manager because the thing it waits on - a start this node asked for and has
     * not heard back about - is a fact of the roster rather than of any one freeze, and a gate
     * rebuilt per request would start each of them believing the node is idle.
     */
    private ProtectedModeEntryGate $protectedModeEntryGate;

    /**
     * @var ProbeFleetSupervisor Leader's keeper of the cluster probe fleet (HIL-1211).
     *
     * Built with the manager because the leadership hooks arm and disarm it, and those fire
     * before any tick could have made one. It costs nothing where the fleet is not listed.
     */
    private ProbeFleetSupervisor $probeFleetSupervisor;

    /**
     * @var DaemonStatus This daemon's measurements, sampled on the monotonic interval clock.
     *
     * Built with the manager rather than in {@see boot()}: its construction is what starts the
     * uptime clock, and the moment an operator calls the daemon's birth is the moment the master
     * came up, not the moment its servers finished binding.
     */
    private DaemonStatus $daemonStatus;

    /** Bounded builder of one whole process roster, created before the main loop. */
    private DaemonProcessRosterBuilder $processRosterBuilder;

    private int $processRosterWorkerRevision = -1;
    private int $processRosterAgentRevision = -1;
    private int $processRosterRestartRevision = -1;
    private int $processRosterPlacementRevision = -1;
    /** @var ?WeakReference<WorkerServer> Exact local source, without retaining a retired server */
    private ?WeakReference $processRosterWorkerSource = null;
    /** @var ?WeakReference<AgentManagerDaemon> Exact agent incarnation */
    private ?WeakReference $processRosterAgentSource = null;
    /** @var ?WeakReference<AgentRestarts> Exact restart owner */
    private ?WeakReference $processRosterRestartSource = null;
    /** @var ?WeakReference<PlacementRegistry> Exact leader placement incarnation */
    private ?WeakReference $processRosterPlacementSource = null;
    /** @var ?WeakReference<ClusterContext> Exact leadership context */
    private ?WeakReference $processRosterClusterSource = null;
    /** @var ?WeakReference<RtContext> Exact protected-mode context */
    private ?WeakReference $processRosterRuntimeSource = null;
    private ?int $processRosterMountRevision = null;
    private ?int $processRosterProtectedRevision = null;
    private ?string $processRosterProtectedPhase = null;
    private ?string $processRosterSourceProblem = null;
    private bool $processRosterBasisKnown = false;
    private bool $processRosterEligible = false;
    private bool $processRosterDue = false;
    private bool $processRosterDetached = false;
    private int $processRosterGeneration = 0;
    private ?EventLoopTimer $processRosterTimer = null;
    private ?ReadyWork $processRosterWork = null;
    private bool $processRosterWasLeader = false;
    private bool $processRosterBuilding = false;
    private bool $processRosterForce = false;
    /** Last observed basis change, in monotonic seconds; unrelated I/O never restamps it. */
    private float $processRosterChangedAt = 0.0;
    /** Monotonic cadence basis of the last complete send, distinct from its epoch ordering token. */
    private float $processRosterLastSentAt = 0.0;
    /** Original monotonic failure-retry deadline, bypassed by an explicit force or actual Started. */
    private float $processRosterRetryAt = 0.0;
    private ?string $processRosterBuildProblem = null;
    /** @var array<string, string> Last refusal by master frame signal */
    private array $masterFrameDeliveryProblems = [];

    private bool $reportFramesAttached = false;
    private bool $reportFramesDetached = false;
    private bool $reportFramesBasisKnown = false;
    private bool $reportFramesEligible = false;
    private bool $reportFramesNodeStarted = false;
    private ?WeakReference $reportFramesRuntime = null;
    private ?WeakReference $reportFramesAgents = null;
    private ?WeakReference $reportFramesCluster = null;
    private ?WeakReference $reportFramesLeadership = null;
    private ?WeakReference $reportFramesClock = null;
    private ?WeakReference $reportFramesWebSocket = null;
    private ?WeakReference $reportFramesCommands = null;
    private ?WeakReference $reportFramesHttpServer = null;
    private ?WeakReference $reportFramesRouter = null;
    private ?WeakReference $reportFramesTraffic = null;
    private ?WeakReference $reportFramesRoutes = null;
    private ?int $reportFramesMountRevision = null;
    private ?int $reportFramesProtectedRevision = null;
    private ?string $reportFramesProtectedPhase = null;
    private ?string $reportFramesSourceProblem = null;
    private ?bool $reportFramesLeader = null;

    private ?EventLoopTimer $cronFrameTimer = null;
    private ?ReadyWork $cronFrameWork = null;
    private int $cronFrameGeneration = 0;
    private bool $cronFrameDue = false;
    private bool $cronFrameDirty = true;
    private bool $cronFrameForce = false;
    /** Monotonic seconds of the last attempt, including a contained refusal. */
    private float $cronFrameLastSentAt = 0.0;
    private ?bool $cronFrameWasLeader = null;

    private ?EventLoopTimer $standingTimer = null;
    private ?ReadyWork $standingWork = null;
    private int $standingGeneration = 0;
    private bool $standingDue = false;
    private ?DaemonNodeStanding $standingLastSent = null;
    /** Monotonic seconds of the actual sample, including an unchanged picture. */
    private float $standingSampledAt = 0.0;
    private float $standingLastSentAt = 0.0;
    private float $standingRetryAt = 0.0;
    private bool $standingForce = false;

    /** Epoch seconds of the actual whole-roster send, consumed after the other available forced frames. */
    private ?float $nodeReportRosterCompletedAt = null;

    private bool $ormForgetDeadlineDue = false;
    private bool $nodeReportDeadlineDue = false;
    private bool $cronFireDeadlineDue = false;
    private bool $accountOperationProbeDeadlineDue = false;
    private bool $agentRestartDeadlineDue = false;
    private bool $pageAgentRestartDeadlineDue = false;

    private ?EventLoopTimer $httpFrameTimer = null;
    private ?ReadyWork $httpFrameWork = null;
    private int $httpFrameGeneration = 0;
    private bool $httpFrameDue = false;
    private ?DaemonHttpPicture $httpFrameLastSent = null;
    /** Monotonic sampling and attempt bases; the traffic hour remains epoch. */
    private float $httpFrameSampledAt = 0.0;
    private float $httpFrameLastSentAt = 0.0;
    private bool $httpFrameForce = false;
    private int $httpFrameRevision = -1;
    private int $httpFrameHour = -1;

    private ?DaemonMeasurements $measurementsLastSent = null;
    private float $measurementsSampledAt = 0.0;
    private float $measurementsLastSentAt = 0.0;
    private float $measurementsRetryAt = 0.0;
    private bool $measurementsForce = false;
    private bool $measurementsAttached = false;
    private bool $measurementsDetached = false;
    private bool $measurementBasisKnown = false;
    private bool $measurementComparisonPending = true;
    /** @var ?WeakReference<DaemonStatus> Sampler incarnation without retaining a retired graph */
    private ?WeakReference $measurementStatusSource = null;
    /** @var ?WeakReference<WorkerServer> Exact process-local PID source */
    private ?WeakReference $measurementWorkerSource = null;
    private ?EventLoopTimer $measurementSampleTimer = null;
    private ?ReadyWork $measurementSampleWork = null;
    private int $measurementSampleGeneration = 0;
    private bool $measurementSampleDue = false;
    private ?EventLoopTimer $measurementReportTimer = null;
    private ?ReadyWork $measurementReportWork = null;
    private int $measurementReportGeneration = 0;
    private bool $measurementReportDue = false;

    /**
     * RT pass of the master: each portion of a signal dispatch opens one, and the RT work its steps
     * do - a snapshot read out of a source's cut - spends that pass's share. Process-local copy
     * machinery, not application state (docs/agents/runtime/rt-context.md).
     */
    private readonly RtWorkScheduler $rtWork;
    /** @var ?WeakMap<RtSyncStreamChannel, int> Wakes of each link stream whose pump is queued on this master's FIFO */
    private ?WeakMap $rtSyncStreamWakes = null;
    /** @var array<string, array<string, RtReplicaHandoverThaw>> Published rows whose confirming IPC position is still owed */
    private array $rtReplicaHandoverThaws = [];

    /** @var array<int, RtReplicaDeparture> Original losses still registering interest in published writes */
    private array $rtReplicaHandoverRegistrations = [];

    /** @var array<int, RtReplicaDeparture> Original losses whose worker roster is still being prepared */
    private array $rtReplicaPreparing = [];

    private ?SignalHoldIndex $rtReplicaPreparationPositions = null;

    /** Local sequence of exact worker freeze preparations on this master. */
    private int $rtReplicaFreezeSequence = 0;
    /** @var ?WeakMap<PeerNodeSession, RtReplicaDeparture> Original worker freeze and page cohort by exact peer session */
    private ?WeakMap $rtReplicaDepartures = null;
    /** @var ?SplQueue<RtReplicaDeparture> Departures with original visits left to retry */
    private ?SplQueue $rtReplicaFreezeRetries = null;
    private ?EventLoopTimer $rtReplicaFreezeTimer = null;
    private ?ReadyWork $rtReplicaFreezeWake = null;
    private bool $rtReplicaFreezeRetryQueued = false;
    private bool $rtReplicaFreezeRetryRequested = false;
    /** @var ?WeakMap<WorkerClient, RtSyncStreamChannel> Exact worker links with refused visits */
    private ?WeakMap $rtReplicaFreezeWorkers = null;
    /** @var ?WeakMap<RtSyncStreamChannel, int> Refused visits per stream */
    private ?WeakMap $rtReplicaFreezeChannels = null;
    /**
     * @var array<string, array<string, int>> Snapshots linked nodes' streams stage here now, counted by RT collection
     *     and the node that cut them ({@see self::stageRemoteRtSnapshot()}); process-local copy machinery of the
     *     streams, each count ending with its staging
     */
    private array $rtSnapshotsStaging = [];
    /**
     * @var array<string, RtSnapshotImport> Drops of this node's copy of RT collections, by collection, staged and
     *     published on this master's FIFO ({@see self::dropRtCopy()}); process-local copy machinery, each ending
     *     with its publication, or with the collection read here again
     */
    private array $rtCopyDrops = [];
    /** @var array<string, array{Closure(string): bool, ?Closure(): bool, Closure(): bool}> Sweep and claim guards for each staged copy drop */
    private array $rtCopyDropSweeps = [];

    /**
     * Initializes daemon manager.
     *
     * Initializes signal router via Hilos::initSignalRouter() and creates
     * agent manager daemon. Child classes must implement createSignalRouter()
     * and createAgentManagerDaemon().
     *
     * @throws InvalidFormatException When the initial daemon measurement violates its value contract
     * @throws InvalidArgumentException When the RT pass allowance is invalid
     */
    public function __construct()
    {
        $router = $this->createSignalRouter();
        Hilos::initSignalRouter($router);
        $this->agentManagerDaemon = $this->createAgentManagerDaemon();
        $this->agentManagerDaemon->bindSignalDispatcher($this->signalDispatcher(), $router);
        // Here and not in boot(): this constructor call starts the uptime clock the operator
        // reads, and the daemon is born when the master process is, not when it finishes binding.
        $metrics = new ProcessMetricsReader();
        $this->daemonStatus = new DaemonStatus($metrics, new NodeLimitsReader(), getmypid());
        $this->processRosterBuilder = new DaemonProcessRosterBuilder($metrics);
        $this->protectedModeWatchdog = new ProtectedModeWatchdog();
        $this->protectedModeSourceBinding = new ProtectedModeSourceBinding();
        $this->protectedModeEntryGate = new ProtectedModeEntryGate();
        $this->probeFleetSupervisor = new ProbeFleetSupervisor();
        $this->policyDeclarations = new AgentDeclarationDuty(self::POLICY_PLACEMENT_RETRY_SEC);
        $this->rtClaimRegistry = new RtClusterClaimRegistry();
        $this->rtWork = new RtWorkScheduler();
        $this->commandReplyOrigins = new CommandReplyOrigins();
        $this->agentRestarts = new AgentRestarts(
            $this->agentManagerDaemon,
            fn (): ?WorkerServer => $this->findWorkerServer(),
            $this->commandReplyOrigins,
            fn (): ?PeerServer => $this->findPeerServer(),
        );
        $this->testOrmForgetRequests = new TestOrmForgetRequests(
            fn (): ?WorkerServer => $this->findWorkerServer(),
            function (CommandReplyDTO $reply): void {
                $this->findCommandServer()?->deliver($reply->correlationId, $reply);
            },
        );
        $this->daemonNodeReportTestRequests = new DaemonNodeReportTestRequests(
            $this->agentManagerDaemon,
            $this,
            $this->forceDaemonNodeFrames(...),
            function (CommandReplyDTO $reply): void {
                $this->findCommandServer()?->deliver($reply->correlationId, $reply);
            },
        );
        $this->cronFireTestRequests = new CronFireTestRequests(
            $this->agentManagerDaemon,
            fn (): ?WorkerServer => $this->findWorkerServer(),
            function (CommandReplyDTO $reply): void {
                $this->findCommandServer()?->deliver($reply->correlationId, $reply);
            },
        );
        $this->accountOperationProbeTestRequests = new AccountOperationProbeTestRequests(
            $this->agentManagerDaemon,
            fn (): ?WorkerServer => $this->findWorkerServer(),
            function (CommandReplyDTO $reply): void {
                $this->findCommandServer()?->deliver($reply->correlationId, $reply);
            },
        );
        $this->pageAgentRestarts = new PageAgentRestarts($this, $this, $this->onCommandAbandoned(...));
        // The freeze watchdog has to hear an agent stop as it happens: the agent-start gate lets an
        // initiator's type start again under the freeze it left behind, so a later look at the
        // roster would find a fresh instance and read a dead operation as a live one (HIL-482).
        $this->agentManagerDaemon->registerAgentStopSink($this->protectedModeWatchdog);
        // Frames addressed to an agent that is coming up wait in the master for its start report,
        // and are let go the moment it arrives rather than at the next look at the roster (HIL-629).
        $this->agentManagerDaemon->registerAgentStartSink($this);
        // The manager empties the roster of a dead worker itself; this is only the door out to the
        // project, so the master takes the report rather than a watcher of its own.
        $this->agentManagerDaemon->registerAgentLossSink($this);
    }

    /**
     * Create signal router instance.
     *
     * Must be implemented in child classes to create specific signal router.
     * The created instance is registered globally via Hilos::$sr.
     *
     * @return SignalRouter Signal router instance
     */
    abstract protected function createSignalRouter(): SignalRouter;

    /**
     * Create agent manager daemon instance.
     *
     * Must be implemented in child classes to create specific agent manager daemon.
     *
     * @return AgentManagerDaemon Agent manager daemon instance
     */
    abstract protected function createAgentManagerDaemon(): AgentManagerDaemon;

    /** @return SignalDispatcher Project-selected owner of this master's signal work */
    protected function createSignalDispatcher(): SignalDispatcher
    {
        return new SignalDispatcher($this);
    }

    /** @return SignalDispatcher Lazily composed owner, safe before the other master collaborators exist */
    private function signalDispatcher(): SignalDispatcher
    {
        return $this->signalDispatcher ??= $this->createSignalDispatcher();
    }

    /** @return ?DeliveryCleanup Cleanup scheduler only while native dispatch is attached */
    public function signalDeliveryCleanup(): ?DeliveryCleanup
    {
        return $this->signalDispatcher?->signalDeliveryCleanup();
    }

    /** @return bool Whether the current lifecycle still accepts source delivery */
    public function acceptsSignalWork(): bool
    {
        return !$this->shouldExit;
    }

    /**
     * @param string $agentId Address whose start report is being checked
     * @return bool Whether the master has received the agent's start report
     */
    public function isSignalAgentStarted(string $agentId): bool
    {
        return $this->agentManagerDaemon->isAgentStarted($agentId);
    }

    /**
     * @param ParkedAgentSignal $parked Addressed delivery selected by placement discovery
     * @return bool Whether its original authority still permits an ordinary delivery to the agent
     */
    public function canPlaceHeldSignal(ParkedAgentSignal $parked): bool
    {
        $signal = $parked->signal;
        return $parked->groupOperation?->isCurrent() !== false && Hilos::$sr->isSignalApplicable($signal)
            && (!$signal->signalSource instanceof PageReassessmentSource || $signal->signalSource->context->isCurrent())
            && !$this->isAbandonedPageDelivery(null, $signal, $parked->localOnly)
            && ($parked->localOnly || $this->pageHandoffReleaseSubscription($signal) === null);
    }

    /** @param ?string $agentId Changed worker address, absent for a resume completion */
    public function noteSignalWorkerFact(?string $agentId): void
    {
        $this->policyDeclarations->noteChanged($agentId);
        $this->probeFleetSupervisor->noteChanged($agentId);
    }

    /**
     * @param ?string $agentId Changed placement address, absent for a new authority basis
     * @param ?int $fact Order already captured by the placement notification
     * @throws EnvException When an inline retry of a refused page handoff reads invalid placement configuration
     */
    public function noteSignalPlacementFact(?string $agentId, ?int $fact = null): void
    {
        $this->noteSignalWorkerFact($agentId);
        $this->findWorkerServer()?->wakePlacementWaits($agentId, $fact);
        if ($agentId === null) {
            $this->noteSlaveSyncAuthorityChanged();
        } else {
            $this->recoverRefusedPageHandoffs($this->pendingPageIndex()->handoffCandidates($agentId));
        }
    }

    /**
     * Release upload accounting after the guarded portion, including on failure.
     *
     * @throws HilosException When upload admission accounting or its delivery fails
     */
    public function afterSignalDispatch(): void
    {
        $this->uploadMemory?->afterDispatch();
    }

    /**
     * @param SignalDispatch $dispatch Original one-agent release
     * @return Generator<int, void, void, SignalDispatchPhase> Lookup and original page guard
     */
    public function prepareReleasedSignalDispatch(SignalDispatch $dispatch): Generator
    {
        yield from $this->resolveSignalClient($dispatch, $this->findWebSocketServer());
        return $this->isAbandonedPageDelivery($dispatch, $dispatch->getSignal(), $dispatch->release->localOnly)
            ? SignalDispatchPhase::Terminal : SignalDispatchPhase::Destinations;
    }

    /**
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param ?BrowserDeliveryTarget $target Captured socket incarnation
     * @param DeliveryFrame $frame Shared encoded frame
     * @param ?WebSocketDestination $destination Original subscription guard
     * @return Generator<int, void> Bounded physical send
     */
    public function deliverSignalTarget(
        SignalDispatch $dispatch, ?BrowserDeliveryTarget $target, DeliveryFrame $frame, ?WebSocketDestination $destination,
    ): Generator
    {
        return $this->walkTargetClientFrame($dispatch, $target, $frame, $destination);
    }

    /**
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param WorkerServer $workers Worker transport
     * @param ?AgentSignalMesh $mesh Peer transport
     * @param AgentAddressedDestination $destination Placed agent address
     * @param SignalDTO $signal Original envelope
     * @return AgentDeliveryOutcome Existing delivery verdict
     * @throws Throwable When the delivery hook or group authority cleanup fails
     */
    public function deliverSignalAgent(
        SignalDispatch $dispatch, WorkerServer $workers, ?AgentSignalMesh $mesh,
        AgentAddressedDestination $destination, SignalDTO $signal,
    ): AgentDeliveryOutcome
    {
        if (Hilos::$sr?->isSignalApplicable($signal) === false) {
            return AgentDeliveryOutcome::Delivered;
        }
        return $this->deliverToAgentDestination($dispatch, $workers, $mesh, $destination, $signal);
    }

    /**
     * @param SignalDispatch $dispatch Original forwarded lifetime
     * @param WorkerServer $workers Worker transport
     * @param AgentDestination $destination Local agent address
     * @param SignalDTO $signal Original envelope
     * @return AgentDeliveryOutcome Local-only delivery verdict
     * @throws InvalidArgumentException When a local refusal cannot be named
     */
    public function deliverLocalSignalAgent(
        SignalDispatch $dispatch, WorkerServer $workers, AgentDestination $destination, SignalDTO $signal,
    ): AgentDeliveryOutcome
    {
        if (Hilos::$sr?->isSignalApplicable($signal) === false) {
            return AgentDeliveryOutcome::Delivered;
        }
        return $this->sendSignalToAgentDestination($dispatch, $workers, $destination, $signal, true);
    }

    /**
     * @param ?SignalDispatch $dispatch Original attempted lifetime, absent at a root admission
     * @param SignalDTO $signal Original envelope
     * @param AgentDeliveryOutcome $outcome Verdict to answer
     * @param ?string $agentId Address whose delivery failed, absent before route resolution
     * @param bool $localOnly Whether the envelope arrived already addressed from a peer
     * @throws InvalidArgumentException When a refusal cannot be named
     * @throws InvalidFormatException When a subscription refusal reads invalid recovery configuration
     */
    public function answerSignalAgentOutcome(
        ?SignalDispatch $dispatch, SignalDTO $signal, AgentDeliveryOutcome $outcome, ?string $agentId, bool $localOnly,
    ): void
    {
        if ($outcome === AgentDeliveryOutcome::RemoteUnreachable || $outcome === AgentDeliveryOutcome::ShutdownSkipped
            || $outcome === AgentDeliveryOutcome::AdmissionFailed) {
            if ($dispatch?->peerReply !== null) {
                $dispatch->peerReply->notDelivered();
                return;
            }
            $this->answerSender(DeliveryOutcome::NotDelivered, null, $agentId, $signal->signalName->getName(),
                $this->localSignalSender($signal, $localOnly), $signal->localSend, $signal,
                actionNotDelivered: !$localOnly || $outcome !== AgentDeliveryOutcome::RemoteUnreachable
                    || $signal->signalSource instanceof PeerActionRequestSource);
        }
        if ($outcome === AgentDeliveryOutcome::RemoteUnreachable) {
            $this->answerRemotePageRefusal($signal, $dispatch?->remotePageRefusalSourceId);
            $this->refuseUndeliveredCommand($signal, self::COMMAND_NODE_UNREACHABLE_MESSAGE);
        } elseif ($outcome === AgentDeliveryOutcome::StartRefused) {
            $this->refuseSignalSender(
                $signal, $agentId, $localOnly, new DeliveryRefusal(DeliveryRefusalReason::StartRefused), self::COMMAND_START_REFUSED_MESSAGE,
                $dispatch?->peerReply,
            );
        } elseif ($outcome === AgentDeliveryOutcome::HoldFull) {
            $this->refuseSignalSender($signal, $agentId, $localOnly, new DeliveryRefusal(DeliveryRefusalReason::HoldFull),
                peerReply: $dispatch?->peerReply);
        }
    }

    /**
     * @param ?SignalDispatch $origin Original asking lifetime; null is a root
     * @param string $agentType Addressed type
     * @param ?string $agentIndex Addressed instance
     * @throws EnvException When cluster configuration is invalid
     * @throws EventLoopException When the placement retry deadline cannot be armed
     */
    public function requireSignalPlacement(?SignalDispatch $origin, string $agentType, ?string $agentIndex): void
    {
        if ($origin?->getSignal()?->signalType->getType() === SignalTypeConstants::AGENT_SIGNAL
            && $this->findWorkerServer()?->signalPlacementAskWaits($this->agentManagerDaemon->buildAgentId($agentType, $agentIndex))) {
            return;
        }
        $this->requireOnDemandPlacement($agentType, $agentIndex, $this->signalLifecycleSink($origin));
    }

    /**
     * @param SignalDispatch $dispatch Original receipt and resolved page context
     * @return bool Whether the master's receipt and page guards still permit this lifetime
     */
    public function mayContinueSignalDispatch(SignalDispatch $dispatch): bool
    {
        if ($dispatch->rtConfirmation !== null && !$dispatch->rtConfirmation->isCurrent(
            $this->agentManagerDaemon->rtReplicaOriginMap(), $this->agentManagerDaemon->rtNodeSourceMap(),
        )) {
            return false;
        }
        $signal = $dispatch->getSignal();
        if ($signal?->signalSource instanceof PageReassessmentSource && !$signal->signalSource->context->isCurrent()) {
            return false;
        }
        $source = $signal?->signalSource;
        if (($source instanceof PendingPageRefusalSource || $source instanceof PendingPageRecoverySource) && !$source->isCurrent()) {
            return false;
        }
        return !$dispatch->clientResolved || $signal === null
            || (!$this->isAbandonedPageDelivery($dispatch, $signal, $dispatch->release?->localOnly ?? false)
                && !$this->isStalePageRecovery($dispatch, $signal));
    }

    /**
     * The node-selection policy this project places its agents by, or null to keep the default.
     *
     * A project overrides this to rank capable nodes its own way; null means "I have none",
     * and the framework keeps its {@see BestFitPlacementPolicy}. Asked once, in {@see boot()},
     * before any server or module is built.
     *
     * @return ?PlacementPolicy Project's node-selection policy, or null to keep the framework default
     */
    protected function createPlacementPolicy(): ?PlacementPolicy
    {
        return null;
    }

    /**
     * The dial policy this project's peer mesh follows, or null to keep the default.
     *
     * A project overrides this to hold direct links to only some of the known peers; null means
     * "I have none", and the framework keeps its {@see FullMeshConnectionPolicy}. Asked in
     * {@see boot()} together with {@see createPlacementPolicy()}.
     *
     * @return ?ConnectionPolicy Project's dial policy, or null to keep the framework default
     */
    protected function createConnectionPolicy(): ?ConnectionPolicy
    {
        return null;
    }

    /**
     * Get agent manager daemon instance.
     *
     * @return AgentManagerDaemon Agent manager daemon instance
     */
    public function getAgentManagerDaemon(): AgentManagerDaemon
    {
        return $this->agentManagerDaemon;
    }

    /**
     * Composes the daemon from its declarative hooks before the main loop runs.
     *
     * Called once by {@see DaemonApplication} after the facade is initialized: it
     * registers the servers from {@see createServers()}, builds the HTTP router with a
     * default GET / hint ({@see RootInfoHandler}), the addresses registered agents declare to
     * answer ({@see AbstractAgent::AGENT_HTTP_ROUTES}) plus the routes from {@see httpRoutes()}
     * (a demo route on / overrides the hint, and one on an agent's address overrides the agent),
     * and registers each active module from
     * {@see modules()}. The
     * order is fixed — core servers, then router, then opt-in modules — so a module can
     * rely on the core servers already being present. Finally it registers the
     * daemon-mechanism backup cron rules ({@see registerBackupCronRules()}). A hook or module
     * failure propagates to the entrypoint, which logs it and exits (the daemon refuses to start).
     * Last of all it decides the admin view mode of this node ({@see applyAdminViewMode()}) - the
     * one step here that never refuses the start.
     *
     * @param DaemonContext $context Resolved path context passed to every hook
     * @throws RandomException When upload activation cannot mint its master ledger incarnation
     * @throws BackupScheduleException When the project backup schedule is malformed
     * @throws ClusterConfigurationException When a cluster policy is registered after the transport took it
     * @throws EnvException When a backup env value or the daemon log path cannot be read
     * @throws HilosException When a daemon module fails its activation check or its registration
     * @throws ProtectedModeFreezeUnreadableException When a freeze was left on disk and cannot be read
     * @throws RtActionsCollectionNameNullException When the freeze row has no collection name to sync under
     * @throws RtTruthSourceWriteNotAllowedException When this master may not write the freeze row it restores
     */
    public function boot(DaemonContext $context): void
    {
        // The policies come first, before any server or module: the connection one is already
        // needed where PeerModule builds the peer server, and one moment for both doors beats two.
        $placementPolicy = $this->createPlacementPolicy();
        if ($placementPolicy !== null) {
            Hilos::$cluster?->registerPlacementPolicy($placementPolicy);
        }

        $connectionPolicy = $this->createConnectionPolicy();
        if ($connectionPolicy !== null) {
            Hilos::$cluster?->registerConnectionPolicy($connectionPolicy);
        }

        foreach ($this->createServers($context) as $server) {
            $this->registerServer($server);
        }

        $router = new HttpRouter();
        $router->addRoute(HttpConstants::METHOD_GET, HttpConstants::PATH_ROOT, new RootInfoHandler());
        // Unconditional, like the root hint that advertises it: the hint promises /status on every
        // daemon, so a project that forgot to declare the route used to break that promise. Ahead
        // of the project's own routes, so a daemon that wants its own /status still overrides this.
        $router->addRoute(HttpConstants::METHOD_GET, ApiEndpoint::STATUS->value, new StatusHandler($this));
        // The addresses agents answer, from what the registered agents declare: after /status and
        // ahead of the project's own routes, so a project route on the same address replaces the
        // agent's the way it replaces /status (docs/agents/architecture/agent-http-routes.md).
        foreach (Hilos::appClass()::getHttpAgentRoutes() as $method => $paths) {
            foreach ($paths as $path => $agentType) {
                $router->addAgentRoute($method, $path, $agentType);
            }
        }
        foreach ($this->httpRoutes($context) as [$method, $path, $handler]) {
            $router->addRoute($method, $path, $handler);
        }
        $this->registerHttpRouter($router);

        foreach ($this->modules($context) as $module) {
            if ($module->isActive()) {
                $module->register($this, $context);
            }
        }

        // TLS certificate and trust files belong to boot, before run(). Listener startup
        // is retried inside the master loop and must only use this prepared material.
        foreach ($this->servers as $server) {
            if ($server instanceof AbstractTlsServer) {
                $server->prepareTlsContexts();
            }
        }

        $this->registerBackupCronRules();
        $this->registerClusterClockCheckRule();
        $this->registerProtectedModeTruthSource();
        $this->registerTableLagTruthSource();
        $this->registerTableRefusalTruthSource();
        $this->registerAdminViewModeTruthSource();
        $this->registerSessionRotationTruthSource();
        $this->registerClusterNodesTruthSource();
        $this->restoreProtectedModeFreeze();
        $this->applyAdminViewMode();
    }

    /**
     * The core servers this daemon binds (http-status, worker, websocket, command, ...).
     *
     * Built from env and the resolved {@see DaemonContext}. A manager stashes any server it
     * needs later (e.g. the peer server a module registers against) into a typed field while
     * building. Default is empty; a daemon overrides to declare its server set.
     *
     * @param DaemonContext $context Resolved path context
     * @return iterable<ServerInterface> Servers to register, in bind order
     * @throws HilosException Whatever the daemon's read of env raises while building its servers
     */
    protected function createServers(DaemonContext $context): iterable
    {
        return [];
    }

    /**
     * The HTTP routes this daemon serves, as [method, path, handler] triples.
     *
     * Handlers stay callable, so an invokable handler object is allowed. Default is empty;
     * a daemon overrides to declare its routes.
     *
     * @param DaemonContext $context Resolved path context
     * @return iterable<array{0: string, 1: string, 2: callable}> Route triples [method, path, handler]
     */
    protected function httpRoutes(DaemonContext $context): iterable
    {
        return [];
    }

    /**
     * The opt-in subsystem modules this daemon enables.
     *
     * Each module registers its own server(s) and reads its own env when active, so adding
     * a subsystem is a new entry here rather than an edit to the composition. Default is
     * empty; a daemon overrides to list its modules.
     *
     * @param DaemonContext $context Resolved path context
     * @return iterable<DaemonModule> Modules to consider, checked via isActive() before register()
     * @throws HilosException Whatever the daemon's read of env raises while listing its modules
     */
    protected function modules(DaemonContext $context): iterable
    {
        return [];
    }

    /**
     * Run daemon - main method.
     *
     * Starts the daemon main loop with error handling, signal processing
     * and native readiness waiting. Runs until shutdown signal is received
     * and all servers are ready to shutdown (or timeout expires).
     *
     * What an iteration of the loop throws does not leave here: it is logged and turned
     * into a requested stop, so the node departs by the SIGTERM path rather than by an
     * uncaught throw. Startup can refuse before there is a node to announce a departure;
     * final cleanup releases independent owners before exposing its first disposal failure.
     * A departure that began with a failure says so on its way out, and the entrypoint
     * turns that into the process code.
     *
     * @return DaemonDeparture Why the node left, for the entrypoint to report as an exit code
     * @throws NativeEventUnavailableException When the required Hilos ext-event build is unavailable
     * @throws EventLoopException When an original native duty or command wait cannot bind at startup
     * @throws MissingRequiredParameterException When required process functions are unavailable
     * @throws EnvException When the cluster-enabled flag value is invalid
     * @throws Throwable When a final retained owner fails disposal after independent cleanup
     */
    public function run(): DaemonDeparture
    {
        // Initialize event loop
        $this->eventLoop = new EventLoop();
        $failure = null;
        try {
            $this->attachReadinessEventLoop();
            $this->attachSignalDispatchEventLoop();
            $this->attachCommandRequestEventLoop();
            $this->attachClientReadSummaryEventLoop();
            $this->attachCronEventLoop();
            $this->attachAnalyticsEventLoop();
            $this->attachReHydrateEventLoop();
            $this->attachLeaderPageRecoveryEventLoop();
            $this->attachRoleTickEventLoop();
            $this->attachProcessRosterEventLoop();
            $this->attachReportFramesEventLoop();
            $this->attachMeasurementsEventLoop();
            $this->attachRtOwnershipEventLoop();
            $this->attachReaderInterestEventLoop();
            $this->attachConnectionChangesEventLoop();
            $this->attachSingletonStart();
            $this->attachDeclarationEventLoop();
            $this->protectedModeEntryGate->attachEventLoop($this->eventLoop);
            $this->attachProtectedModeWatchdog();

            // Check the availability of required functions
            $this->checkRequiredFunctions(self::PROCESS_FUNCTIONS);

            // Setup error handling and signal handlers
            $this->setupErrorHandling();
            $this->setupSignalHandlers();

            // Receive membership transitions (onNodeJoined/onNodeLeft) from the peer transport
            Hilos::$cluster?->registerMembershipObserver($this);

            // Receive leadership/quorum transitions from the consensus coordinator
            Hilos::$cluster?->registerLeadershipObserver($this);

            // Receive placement-degradation events from the placement failover coordinator
            Hilos::$cluster?->registerPlacementObserver($this);
            Hilos::$cluster?->registerPlacementRestartSink($this);

            // Arbitrate RT ownership: this node's claims go out through here, and as leader it is
            // this node that judges everybody's (HIL-696).
            Hilos::$cluster?->registerRtClaimSink($this);

            // Expose the worker server as the placement executor so the peer transport can
            // launch and stop placed agents on this node (registered before the loop so it is
            // present when the peer server builds its placement coordinator at start).
            $workerServer = $this->findWorkerServer();
            if ($workerServer instanceof PlacementExecutor) {
                Hilos::$cluster?->registerPlacementExecutor($workerServer);
            }
            // The master itself is the delivery sink for signals forwarded from other nodes. It used
            // to be the worker server, which meant a received frame went straight into a worker,
            // past the hold the master keeps for an agent whose start is under way here (HIL-1040).
            Hilos::$cluster?->registerAgentSignalSink($this);
            // The master itself answers frames held for an agent the leader could not place, so a
            // verdict for this node's own ask reaches it without a peer hop (HIL-1041).
            Hilos::$cluster?->registerPlacementVerdictSink($this);
            // Expose the worker server as the relay the protected-mode executor uses to hand the
            // leader's ready or refusal to the worker hosting the initiator agent on this node.
            if ($workerServer instanceof ProtectedModeInitiatorRelay) {
            }
            // Expose the worker server as the port the protected-mode executor uses to stop this
            // node's agents (leaving the initiator running) while the freeze holds.
            if ($workerServer instanceof ProtectedModeAgentFreezer) {
                Hilos::$cluster?->registerProtectedModeAgentFreezer($workerServer);
            }
            // Expose the agent manager as the place a node's answer to a re-hydrate announcement is
            // credited: the barrier is one, but its answers arrive on two transports (HIL-436).
            $this->findPeerServer()?->registerReHydrateBarrier($this->agentManagerDaemon);
            // Expose this daemon as the port the protected-mode executor tells the browser
            // connections through: the WebSocket server it broadcasts over is ours, not the
            // worker server's.
            Hilos::$cluster?->registerProtectedModeClientNotifier($this);
            // And the door a freeze request knocks on, for the same reason: the roster it asks about is
            // this node's, whichever switch ends up entering the freeze behind it (HIL-1000).
            Hilos::$cluster?->registerProtectedModeEntryGate($this->protectedModeEntryGate);
            // The watchdog receives the current setting from workers; the master does not read the database.
            Hilos::$cluster?->registerProtectedModeSettingsSink($this->protectedModeWatchdog);
            // Expose this daemon as the port an RT replica from another node is applied through: the
            // copy a receiving node holds lives in the master, and the workers are fed from here.
            Hilos::$cluster?->registerRtSyncSink($this);
            // And as the port the inspect command reads that copy back through - the same state, the
            // other direction, and no link involved (HIL-589).
            Hilos::$cluster?->registerRtReplicaInspector($this);
            // And the same for a DB replica (HIL-670). Two ports rather than one because the two
            // facts answer to different rules on arrival, not because they arrive differently.
            Hilos::$cluster?->registerDbSyncSink($this);
            // Build this node's half of the cluster connection index and expose the daemon as the
            // port its own browser connections are reached through (HIL-668). Both are the daemon's
            // because the sockets are: the diff that keeps the index true reads the WebSocket server
            // registered here, and the delivery it enables ends at that same server. Only on a
            // clustered node - off-cluster there is nowhere for a connection to be but here, so
            // leaving both slots empty is what keeps the router's post-pass inert.
            if (Hilos::$cluster !== null && Hilos::$cluster->isEnabled()) {
                $clientConnections = new ClusterClientLocation(Hilos::$cluster->localNodeId());
                Hilos::$cluster->registerClientConnections($clientConnections);
                // The index doubles as the router's read-only connection lookup, so a signal to a
                // browser can ask which node holds it.
                Hilos::$cluster->registerClientLocation($clientConnections);
                Hilos::$cluster->registerClientSignalSink($this);
            }
            // Off-cluster there is no peer transport to build a freeze coordinator, and this is the one
            // start-up path both topologies run, so the single-node freeze is built here. The clustered
            // one is built by PeerServer::onStart(); the two are mutually exclusive by construction.
            if (Hilos::$cluster !== null && !Hilos::$cluster->isEnabled()) {
                $protectedMode = new StandaloneProtectedMode(new DaemonProtectedModeExecutor());
                // The row of a freeze this node went down under is already back, put there by
                // restoreProtectedModeFreeze() in boot(); without the adoption the initiator it records
                // could neither open it nor drive it, and only a hand on the freeze file would (HIL-1510).
                $protectedMode->adoptStandingFreeze();
                Hilos::$cluster->registerProtectedMode($protectedMode);
            }

            Logger::info("Daemon started with epoll");
            $sessionCookieName = SessionCookieName::resolve();
            $cookieSource = SessionCookieName::isOverridden() ? 'override' : 'derived';
            Logger::info("Session cookie '{$sessionCookieName}' ({$cookieSource})");

            $this->masterHeartbeat = MasterHeartbeat::fromArguments($_SERVER['argv'] ?? []);
            $this->attachMasterHeartbeat();
            $this->nativeWaitEnabled = true;
            while ($this->shouldContinueRunning()) {
                $this->runGuardedIteration(microtime(true));
            }
        } catch (Throwable $failure) {
            // Preserve the error which ended the loop, including a fatal entropy failure.
        }
        $this->nativeWaitEnabled = false;
        try {
            $this->retireNativeOwners();
        } catch (Throwable $retirementFailure) {
            $failure ??= $retirementFailure;
        }
        if ($failure !== null) {
            throw $failure;
        }
        Logger::info("Daemon " . $this->departure->value);

        return $this->departure;
    }

    /**
     * Each operation retains its original guarded position. Retirement is its existing
     * owner detach, not a retry registry; a refused generation cannot starve healthy drain.
     *
     * @param Closure(): void $operation One current owner phase
     * @param Closure(): void $retire That owner's exact detach
     * @throws Throwable The original phase failure, after retirement is attempted
     */
    private function runMasterDuty(Closure $operation, Closure $retire): void
    {
        try {
            $operation();
        } catch (Throwable $failure) {
            try {
                $retire();
            } catch (Throwable) {
                // The original failure still belongs to the enclosing iteration guard.
            }
            throw $failure;
        }
    }

    /** Reconciles original owners before wait and after synchronous guarded effects. */
    private function reconcileMasterWaitSources(): void
    {
        $this->runMasterDuty($this->reconcileCronSchedule(...), $this->detachCronEventLoop(...));
        $this->runMasterDuty($this->reconcileAnalyticsSource(...), $this->detachAnalyticsEventLoop(...));
        $this->runMasterDuty($this->reconcileRoleTickSource(...), $this->detachRoleTickEventLoop(...));
        $this->runMasterDuty($this->reconcileProcessRosterSources(...), $this->detachProcessRosterEventLoop(...));
        $this->runMasterDuty($this->reconcileMeasurementSources(...), $this->detachMeasurementsEventLoop(...));
        $this->runMasterDuty($this->reconcileReportFrameSources(...), $this->detachReportFramesEventLoop(...));
        $this->runMasterDuty($this->reconcileRtOwnershipSources(...), $this->detachRtOwnershipEventLoop(...));
        $this->runMasterDuty($this->reconcileReaderInterestSources(...), $this->detachReaderInterestEventLoop(...));
        $this->runMasterDuty($this->reconcileConnectionChangesSources(...), $this->detachConnectionChangesEventLoop(...));
        $this->runMasterDuty($this->reconcileDeclarationSources(...), $this->detachDeclarationEventLoop(...));
        $this->reconcileProtectedModeSource();
        $this->findPeerServer()?->reconcilePlacementEventLoop();
    }

    /** @return bool Current facts and finite portions; pending replies and future deadlines sleep */
    private function hasRunnableMasterWork(): bool
    {
        $peer = $this->findPeerServer();
        return $this->eventLoop->hasReadyWork() || $this->pendingProcessSignals !== []
            || ($this->shouldExit && $this->shutdownStartTime === null)
            || $this->hasRunnableSignalDispatch() || $this->hasRunnableRoleTick()
            || $this->hasRunnableProcessRoster() || $this->hasRunnableReportFrames() || $this->hasRunnableMeasurements()
            || $this->hasRunnableRtOwnership() || $this->hasRunnableReaderInterest() || $this->hasRunnableConnectionChanges()
            || $this->hasRunnableSingletonStart() || $this->hasRunnableDeclarations()
            || $this->cronMinuteDue || $this->analyticsFlushDue || $this->clientReadSummaryDue || $this->masterHeartbeatDue
            || $this->agentRestartDeadlineDue || $this->pageAgentRestartDeadlineDue || $this->ormForgetDeadlineDue
            || $this->nodeReportDeadlineDue || $this->cronFireDeadlineDue || $this->accountOperationProbeDeadlineDue
            || $this->reHydrateRoundReady || $this->leaderPageRecoveryReady
            || $this->protectedModeWatchdog->hasReadyWork()
            || ($peer?->hasConsensusReadyWork() ?? false) || ($peer?->hasPlacementReadyWork() ?? false)
            || ($peer?->hasProtectedModeSyncReadyWork() ?? false);
    }

    /** One original ceiling; no wake moves it and a due callback performs no lifecycle work. */
    private function armShutdownDeadline(): void
    {
        if (!isset($this->eventLoop) || $this->nativeBaseFailed) {
            return;
        }
        try {
            $this->shutdownTimer ??= $this->eventLoop->createTimer(static function (): void {
                // The next loop condition reads the original monotonic ceiling.
            });
            $this->shutdownTimer->armAt($this->shutdownDeadline);
        } catch (Throwable $failure) {
            $this->nativeBaseFailed = true;
            throw $failure;
        }
    }

    /** Applies coalesced control facts at the existing end-of-iteration lifecycle position. */
    private function dispatchMasterProcessSignals(): void
    {
        $signals = $this->pendingProcessSignals;
        $this->pendingProcessSignals = [];
        foreach ($signals as $signal => $_) {
            if ($signal === SIGHUP) {
                $this->handleRestart();
            } else {
                $this->handleShutdown();
            }
        }
    }

    /** Removes only this master's controls; WorkerServer retains SIGCHLD through its drain. */
    private function detachMasterProcessSignals(): void
    {
        if (!$this->processSignalsAttached) {
            return;
        }
        $this->processSignalsAttached = false;
        foreach (self::MASTER_PROCESS_SIGNALS as $signal) {
            $this->eventLoop->unregisterSignal($signal);
        }
        $this->pendingProcessSignals = [];
    }

    /**
     * One terminal path for completed drain and ceiling. Every independent owner gets its
     * attempt; a failed detach never licenses closing its descriptor under a native watch.
     * Close callbacks still own their bookkeeping, discarded only after all clients leave.
     *
     * @throws Throwable First retirement failure, after the remaining safe cleanup attempts
     */
    private function retireNativeOwners(): void
    {
        if ($this->nativeOwnersRetired) {
            return;
        }
        $this->nativeOwnersRetired = true;
        $failure = $this->signalDispatcher?->retainedState()?->shutdownHoldFailure;
        foreach ([
            $this->detachMasterProcessSignals(...),
            $this->detachMasterHeartbeat(...),
            function (): void {
                $this->shutdownTimer?->close();
                $this->shutdownTimer = null;
            },
            $this->detachReadinessEventLoop(...),
            $this->detachSignalDispatchEventLoop(...),
            $this->detachReHydrateEventLoop(...),
            $this->detachLeaderPageRecoveryEventLoop(...),
            $this->detachCommandRequestEventLoop(...),
            $this->detachClientReadSummaryEventLoop(...),
            $this->detachCronEventLoop(...),
            $this->detachAnalyticsEventLoop(...),
            $this->detachRoleTickEventLoop(...),
            $this->detachRtOwnershipEventLoop(...),
            $this->detachReaderInterestEventLoop(...),
            $this->detachConnectionChangesEventLoop(...),
            $this->detachSingletonStart(...),
            $this->detachDeclarationEventLoop(...),
            $this->detachMeasurementsEventLoop(...),
            $this->detachReportFramesEventLoop(...),
            $this->detachProcessRosterEventLoop(...),
            $this->protectedModeEntryGate->detachEventLoop(...),
            $this->protectedModeWatchdog->detachEventLoop(...),
            fn() => $this->protectedModeSourceBinding->removeWatchdog($this->protectedModeWatchdog),
        ] as $retire) {
            try {
                $retire();
            } catch (Throwable $retirementFailure) {
                $failure ??= $retirementFailure;
            }
        }
        foreach ($this->servers as $server) {
            if ($server instanceof WorkerServer) {
                $server->beginDeliveryRetirement();
            }
            if ($server instanceof WorkerServer || $server instanceof PeerServer) {
                try {
                    $server->detachEventLoop();
                } catch (Throwable $retirementFailure) {
                    $failure ??= $retirementFailure;
                }
            }
            try {
                $socket = $server->getSocket();
                if ($socket !== null) {
                    $this->eventLoop->unregister($socket);
                }
                if ($server instanceof AbstractServer) {
                    $server->closeListener();
                } else {
                    $server->stop();
                }
            } catch (Throwable $retirementFailure) {
                $failure ??= $retirementFailure;
            }
        }
        // Workers and other transport owners leave before the remaining browsers, also at the ceiling.
        foreach ([false, true] as $browsers) {
            foreach ($this->servers as $server) {
                if (!$server instanceof AbstractServer || ($server instanceof WebSocketServer) !== $browsers) {
                    continue;
                }
                try {
                    $clients = $server->getClients();
                } catch (Throwable $retirementFailure) {
                    $failure ??= $retirementFailure;
                    continue;
                }
                foreach ($clients as $client) {
                    try {
                        $server->dropClient($client);
                        continue;
                    } catch (Throwable $retirementFailure) {
                        $failure ??= $retirementFailure;
                    }
                    if ($client instanceof WorkerClient) {
                        try {
                            $client->retireAgentSendsAfterFailedDrop();
                        } catch (Throwable) {
                            // The drop failure remains primary while the other clients retire.
                        }
                    }
                }
            }
        }
        unset($clients, $client);
        foreach ($this->servers as $server) {
            if ($server instanceof PeerServer) {
                try {
                    $server->finishPeerCleanup();
                } catch (Throwable $retirementFailure) {
                    $failure ??= $retirementFailure;
                }
            }
        }
        $finalizers = [$this->discardSignalDispatch(...)];
        foreach ($this->servers as $server) {
            if ($server instanceof WorkerServer) {
                $finalizers[] = $server->finishAgentRecoveries(...);
            }
        }
        foreach ([
            ...$finalizers,
            $this->eventLoop->cleanup(...),
            fn () => $this->uploadMemory?->settlePeerTransfers(),
        ] as $retire) {
            try {
                $retire();
            } catch (Throwable $retirementFailure) {
                $failure ??= $retirementFailure;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Runs one iteration of the main loop, and contains whatever it fails with.
     *
     * Its own method rather than a block inside {@see run()} because the iteration is
     * the unit of work the guard below is about, and a unit of work is something a test
     * can drive: the loop around it opens the event base, which asks the platform for
     * libevent and is a poor thing to require of a test about the order of two lines.
     *
     * @param float $loopStartTime Compatibility observation; owners read their clocks after native wait
     */
    private function runGuardedIteration(float $loopStartTime): void
    {
        if ($this->nativeOwnersRetired) {
            return;
        }
        try {
            // If shutdown requested but not started yet, initiate shutdown
            if ($this->shouldExit && $this->shutdownStartTime === null) {
                $this->shutdownStartTime = microtime(true);
                $this->shutdownDeadline = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND
                    + $this->shutdownTimeout;
                $this->initiateShutdown();
                $this->armShutdownDeadline();
            }
            if ($this->nativeBaseFailed) {
                return;
            }

            $this->reconcileMasterWaitSources();

            // Process epoll events for all servers
            $this->processEventLoop();

            // Tick all servers (process clients)
            $this->tickServers();

            // Dispatch the per-iteration hook for the current node lifecycle phase
            $this->runMasterDuty($this->dispatchRoleTick(...), $this->detachRoleTickEventLoop(...));

            // Singleton duties run on the leader, or the sole node outside the cluster.
            // A follower starts no cluster-singleton agents and runs no cron. Each master's
            // WebSocket follows the role-specific readiness rule below.
            if ($this->amLeader()) {
                $this->dispatchSingletonStart();

                // Declare only missing policy addresses cued by their actual dependencies.
                $this->ensurePolicyAgentsPlaced();

                // And the cluster probe fleet, the one indexed pool the framework itself declares:
                // the pass above leaves indexed pools to whoever knows their members, and this
                // pool's size is the framework's. Empty where the fleet is not listed (HIL-1211).
                $this->probeFleetSupervisor->tick();
            }
            $this->runMasterDuty($this->dispatchCronMinute(...), $this->detachCronEventLoop(...));

            // Facts and the original deadline cue the judge; the native callback only wakes it.
            $this->reconcileProtectedModeSource();
            $this->protectedModeWatchdog->dispatchReady();

            // Consensus facts and unfinished cohorts cue one bounded guarded recovery portion.
            $this->runMasterDuty($this->dispatchLeaderPageRecovery(...), $this->detachLeaderPageRecoveryEventLoop(...));

            // One roster portion when its basis, continuation or original deadline needs work.
            // The stable path reads only source identities and scalar revisions.
            $this->runMasterDuty($this->dispatchProcessRoster(...), $this->detachProcessRosterEventLoop(...));
            $this->runMasterDuty($this->dispatchCommandRequestDeadlines(...), $this->detachCommandRequestEventLoop(...));
            $this->runMasterDuty($this->dispatchCronFrame(...), $this->detachReportFramesEventLoop(...));
            $this->runMasterDuty($this->dispatchStanding(...), $this->detachReportFramesEventLoop(...));
            $this->runMasterDuty($this->dispatchHttpFrame(...), $this->detachReportFramesEventLoop(...));
            $this->runMasterDuty($this->dispatchMeasurements(...), $this->detachMeasurementsEventLoop(...));
            $this->dispatchCompletedNodeReport();

            // Tell the other nodes which browser connections this node has gained and lost
            // (HIL-668). Ahead of the dispatch on purpose: a signal resolved below is addressed
            // through the peers' copy of this index, so the closer that copy is to this tick,
            // the fewer answers go to a node that no longer holds the socket.
            $this->runMasterDuty($this->dispatchConnectionChanges(...), $this->detachConnectionChangesEventLoop(...));

            // And offer what this node has just started owning to nodes already linked to it
            // (HIL-589).
            $this->runMasterDuty($this->dispatchRtOwnership(...), $this->detachRtOwnershipEventLoop(...));

            // And tell them what this node has started or stopped READING, so their frames about
            // a collection reach only the nodes holding a copy of it (HIL-717). After the offer
            // above rather than before it: an owner appearing here hands its rows over on this
            // same pass, and doing it in the other order would send them to a node whose interest
            // the mesh had not learned yet.
            $this->runMasterDuty($this->dispatchReaderInterest(...), $this->detachReaderInterestEventLoop(...));

            // And ask them for what this node reads and holds nothing of (HIL-823). After the
            // announcement rather than before it, and for the same reason it follows the offer:
            // a holder answers only a node it knows reads the collection, so a query that
            // overtook the interest frame would be answered by nobody.
            $this->dispatchMissingRtCollections();

            // Spend a bounded work budget on accumulated signals, after all announcements.
            $this->dispatchSignalsWithinBudget();

            // After dispatch on purpose: the last worker's deliveries are in browser buffers now.
            $this->releaseBrowsersOnceWorkersLeft();

            // Round facts and the original native deadline cue this guarded verdict phase.
            $this->runMasterDuty($this->dispatchReHydrateRound(...), $this->detachReHydrateEventLoop(...));

            // Send the gathered analytics batch on schedule.
            $this->reconcileMasterWaitSources();
            $this->runMasterDuty($this->dispatchAnalyticsFlush(...), $this->detachAnalyticsEventLoop(...));

            // Close the windows the client-read limiter has been counting in, so a
            // stream of refusals that stopped still reports how much it held back.
            $this->runMasterDuty($this->dispatchClientReadSummary(...), $this->detachClientReadSummaryEventLoop(...));

            // Control callbacks record facts; lifecycle hooks run only here, under the guard.
            $this->dispatchMasterProcessSignals();
            $this->reconcileMasterWaitSources();
            $this->runMasterDuty($this->completeMasterHeartbeatPass(...), $this->detachMasterHeartbeat(...));
        } catch (Throwable $failure) {
            // A failure that got this far is the node's own: one iteration of the loop
            // did not finish, and nothing below this frame is left to make sense of it.
            // The node leaves the way SIGTERM makes it leave - the departure announced
            // to the cluster, every server given its prepareShutdown(), the exit held to
            // shutdownTimeout by shouldContinueRunning() - instead of exiting from under
            // the exception with the workers unaware and the mesh still counting this
            // node in. A node that fell is a failover the cluster has to notice by
            // timeout; a node that left is one it is told about.
            $this->logException(sprintf(
                'Failure in the daemon loop: %s in %s:%d - %s',
                get_class($failure),
                basename($failure->getFile()),
                $failure->getLine(),
                $failure->getMessage()
            ));

            // Before the exit flag, not after: this is the project's last chance to
            // say anything outwards while the node is still serving, and the leaving
            // itself is held to shutdownTimeout, so a frame handed over here still
            // makes it into the socket.
            $this->reportContainedFailure(new ContainedFailure(
                MasterFailureUnit::LOOP_ITERATION,
                self::LOOP_FAILURE_ADDRESS,
                $failure
            ));

            $this->departure = DaemonDeparture::Failed;
            $this->shouldExit = true;
        }
    }

    /** Initial due work prevents the very first native poll from waiting for unrelated I/O. */
    private function attachMasterHeartbeat(): void
    {
        if ($this->masterHeartbeat === null) {
            return;
        }
        $this->masterHeartbeatDue = true;
        $this->masterHeartbeatTimer = $this->eventLoop->createTimer(function (): void {
            $this->masterHeartbeatDue = true;
        });
    }

    /**
     * Called only at the successful end of the existing iteration guard.
     *
     * @throws ProcessException When a completed pass cannot report its heartbeat
     * @throws EventLoopException When the next own heartbeat deadline cannot be armed
     */
    private function completeMasterHeartbeatPass(): void
    {
        if ($this->masterHeartbeat === null) {
            return;
        }
        $this->masterHeartbeat->onPassCompleted(
            hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND,
        );
        $this->masterHeartbeatDue = false;
        $this->masterHeartbeatTimer?->armAt($this->masterHeartbeat->nextMarkAt());
    }

    /** Retires the native wake before closing the writer, including startup failure. */
    private function detachMasterHeartbeat(): void
    {
        $this->masterHeartbeatTimer?->close();
        $this->masterHeartbeatTimer = null;
        $this->masterHeartbeatDue = false;
        $this->masterHeartbeat?->close();
        $this->masterHeartbeat = null;
    }

    /**
     * Binds weak manager callbacks to the existing guarded watchdog phase.
     *
     * @throws EnvException When the local source identity cannot be read
     * @throws ClusterConfigurationException When the node configuration is invalid
     * @throws ClusterDisabledException When the enabled cluster loses its identity
     */
    private function attachProtectedModeWatchdog(): void
    {
        $owner = WeakReference::create($this);
        $this->protectedModeWatchdog->attachEventLoop(
            $this->eventLoop,
            static fn (): bool => $owner->get()?->amLeader() ?? false,
            static function (ProtectedModeWatchdogSnapshot $snapshot) use ($owner): void {
                $owner->get()?->publishProtectedModeWatchdog($snapshot);
            },
        );
        $this->protectedModeSourceBinding->registerWatchdog($this->protectedModeWatchdog);
        $this->reconcileProtectedModeSource();
    }

    /**
     * Before a blocking wait, reconcile public facade/context/mount/switch replacement here.
     * The shared binding also serves WorkerServer; no second source slot is installed.
     *
     * @throws EnvException When the local source identity cannot be read
     * @throws ClusterConfigurationException When the node configuration is invalid
     * @throws ClusterDisabledException When the enabled cluster loses its identity
     */
    public function reconcileProtectedModeSource(): void
    {
        $this->protectedModeSourceBinding->reconcile();
    }

    /**
     * Publishes one current watchdog snapshot, only when any of its seven values changed.
     * Called under the current leader/standalone gate; missing runtime state stays missing.
     *
     * @param ProtectedModeWatchdogSnapshot $snapshot Current judgment and configuration
     * @throws HilosException When the runtime item action refuses publication
     */
    private function publishProtectedModeWatchdog(ProtectedModeWatchdogSnapshot $snapshot): void
    {
        if (!$this->amLeader() || Hilos::$rt?->hilosProtectedModeRuntime === null) {
            return;
        }

        if (
            Hilos::$rt->hilosProtectedModeRuntime->watchdogVerdict === $snapshot->watchdogVerdict
            && Hilos::$rt->hilosProtectedModeRuntime->watchdogPendingNodeIds === $snapshot->watchdogPendingNodeIds
            && Hilos::$rt->hilosProtectedModeRuntime->watchdogQuiesceTimeoutSeconds === $snapshot->watchdogQuiesceTimeoutSeconds
            && Hilos::$rt->hilosProtectedModeRuntime->watchdogSilenceTimeoutSeconds === $snapshot->watchdogSilenceTimeoutSeconds
            && Hilos::$rt->hilosProtectedModeRuntime->watchdogAlertIntervalSeconds === $snapshot->watchdogAlertIntervalSeconds
            && Hilos::$rt->hilosProtectedModeRuntime->watchdogAlertEmails === $snapshot->watchdogAlertEmails
            && Hilos::$rt->hilosProtectedModeRuntime->watchdogManualRestartIsNormal === $snapshot->watchdogManualRestartIsNormal
        ) {
            return;
        }

        Hilos::$rt->hilosProtectedModeRuntime->actions->updateWatchdog($snapshot);
    }

    /**
     * Tick every registered server, and stop the node when one of them reports that
     * the platform's secure random source refused (HIL-568).
     *
     * This is one of the manager's two ways into client code, and the rarer one: a
     * client is normally read from the epoll callback ({@see onClientRead()}), and
     * reaches a server tick only with bytes that arrived between the two. Both catch
     * the refusal, because a node that cannot mint secrets must not be left serving
     * by whichever path happened to read the handshake.
     */
    private function tickServers(): void
    {
        try {
            foreach ($this->servers as $server) {
                $server->onTick();
            }
        } catch (RandomException $exception) {
            $this->requestEntropyStop($exception);
        }
    }

    /**
     * Has every master frame for this node's Daemon agent go out whole at its next tick.
     *
     * One set for both callers: the node agent that just started, and the test-only ask for a
     * report now ({@see requestNodeReport()}); a frame forgotten in one of two copies would leave
     * that caller's picture without it.
     */
    private function forceDaemonNodeFrames(): void
    {
        $this->nodeReportRosterCompletedAt = null;
        $this->processRosterForce = true;
        $this->cronFrameForce = true;
        $this->standingForce = true;
        $this->httpFrameForce = true;
        $this->measurementsForce = true;
        if ($this->measurementsAttached && !$this->measurementsDetached && $this->reportFramesEligible) {
            $this->measurementReportDue = true;
            $this->measurementReportWork?->markReady();
        }
        $this->processRosterDue = true;
        if ($this->processRosterEligible && !$this->processRosterDetached) {
            $this->processRosterWork?->markReady();
        }
        if ($this->reportFramesEligible && !$this->reportFramesDetached) {
            $this->cronFrameDue = true;
            $this->standingDue = true;
            $this->cronFrameWork?->markReady();
            $this->standingWork?->markReady();
            if ($this->reportFramesHttpServer?->get() !== null && $this->reportFramesRouter?->get() !== null) {
                $this->httpFrameDue = true;
                $this->httpFrameWork?->markReady();
            }
        }
    }

    /**
     * Rebinds the native handles, retaining an unchanged source's cursor and absolute deadlines.
     *
     * @throws EventLoopException When the original roster deadline cannot bind
     */
    private function attachProcessRosterEventLoop(): void
    {
        ++$this->processRosterGeneration;
        $this->processRosterTimer?->close();
        $this->processRosterWork?->close();
        $this->processRosterDetached = false;
        $owner = WeakReference::create($this);
        $generation = $this->processRosterGeneration;
        $cue = static function () use ($owner, $generation): void {
            $manager = $owner->get();
            if ($manager !== null && !$manager->processRosterDetached && $manager->processRosterGeneration === $generation) {
                $manager->processRosterDue = true;
            }
        };
        $this->processRosterTimer = $this->eventLoop->createTimer($cue);
        $this->processRosterWork = $this->eventLoop->createReadyWork($cue);
        $this->reconcileProcessRosterSources();
    }

    /** Cancels native and queued callbacks before base cleanup and releases the partial source graph. */
    private function detachProcessRosterEventLoop(): void
    {
        ++$this->processRosterGeneration;
        $this->processRosterDetached = true;
        $this->processRosterTimer?->close();
        $this->processRosterWork?->close();
        $this->processRosterTimer = null;
        $this->processRosterWork = null;
        $this->processRosterDue = false;
        $this->processRosterEligible = false;
        $this->processRosterBuilding = false;
        $this->processRosterBasisKnown = false;
        $this->nodeReportRosterCompletedAt = null;
        $this->processRosterWorkerSource = null;
        $this->processRosterAgentSource = null;
        $this->processRosterRestartSource = null;
        $this->processRosterPlacementSource = null;
        $this->processRosterClusterSource = null;
        $this->processRosterRuntimeSource = null;
        $this->processRosterBuilder->cancel();
    }

    /**
     * O(1) source reconciliation before waiting and after guarded work, including late mutations.
     * No source snapshot, agent walk or business work runs here. Null runtime means no local row.
     * The existing protected/placement observers retain their consumers; revisions and identities
     * make a synchronous mutation after the report phase visible before the next wait.
     *
     * @param ?float $now Monotonic observation, supplied by pure cadence tests
     * @param bool $arm Whether to reconcile the timer outside the guarded build's catch
     * @throws EventLoopException When the unchanged absolute deadline cannot arm
     */
    private function reconcileProcessRosterSources(?float $now = null, bool $arm = true): void
    {
        if ($this->processRosterDetached) {
            return;
        }
        $now ??= hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
        $workers = $this->findWorkerServer();
        $runtime = Hilos::$rt;
        $cluster = Hilos::$cluster;
        $phase = $runtime?->hilosProtectedModeRuntime?->phase;
        $mountRevision = $runtime?->snapshotMountRevision();
        $protectedRevision = $this->protectedModeSourceBinding->revision();
        $protectedChanged = $this->processRosterBasisKnown && (
            ($this->processRosterRuntimeSource === null) !== ($runtime === null)
            || $this->processRosterRuntimeSource?->get() !== $runtime
            || $this->processRosterMountRevision !== $mountRevision
            || $this->processRosterProtectedRevision !== $protectedRevision
            || $this->processRosterProtectedPhase !== $phase
        );
        $this->processRosterRuntimeSource = $runtime === null ? null : WeakReference::create($runtime);
        $this->processRosterMountRevision = $mountRevision;
        $this->processRosterProtectedRevision = $protectedRevision;
        $this->processRosterProtectedPhase = $phase;
        $leader = false;
        $placement = null;
        $problem = null;
        try {
            // A refusal is only a changed fact here; the guarded build retains the strict read and its failure path.
            $leader = $cluster?->amLeader() ?? true;
            $placement = $leader ? $cluster?->placement()?->registry() : null;
        } catch (Throwable $failure) {
            $problem = get_class($failure) . ': ' . $failure->getMessage();
        }
        $workerRevision = $workers?->rosterRevision() ?? 0;
        $agentRevision = $this->agentManagerDaemon->rosterRevision();
        $restartRevision = $this->agentRestarts->revision();
        $placementRevision = $placement?->revision() ?? 0;
        if (!$this->processRosterBasisKnown
            || ($this->processRosterWorkerSource === null) !== ($workers === null)
            || $this->processRosterWorkerSource?->get() !== $workers
            || $this->processRosterAgentSource?->get() !== $this->agentManagerDaemon
            || $this->processRosterRestartSource?->get() !== $this->agentRestarts
            || ($this->processRosterClusterSource === null) !== ($cluster === null)
            || $this->processRosterClusterSource?->get() !== $cluster
            || ($this->processRosterPlacementSource === null) !== ($placement === null)
            || $this->processRosterPlacementSource?->get() !== $placement
            || $this->processRosterWorkerRevision !== $workerRevision
            || $this->processRosterAgentRevision !== $agentRevision
            || $this->processRosterRestartRevision !== $restartRevision
            || $this->processRosterPlacementRevision !== $placementRevision
            || $this->processRosterWasLeader !== $leader || $this->processRosterSourceProblem !== $problem) {
            $this->processRosterBasisKnown = true;
            $this->processRosterWorkerSource = $workers === null ? null : WeakReference::create($workers);
            $this->processRosterAgentSource = WeakReference::create($this->agentManagerDaemon);
            $this->processRosterRestartSource = WeakReference::create($this->agentRestarts);
            $this->processRosterClusterSource = $cluster === null ? null : WeakReference::create($cluster);
            $this->processRosterPlacementSource = $placement === null ? null : WeakReference::create($placement);
            $this->processRosterWorkerRevision = $workerRevision;
            $this->processRosterAgentRevision = $agentRevision;
            $this->processRosterRestartRevision = $restartRevision;
            $this->processRosterPlacementRevision = $placementRevision;
            $this->processRosterWasLeader = $leader;
            $this->processRosterSourceProblem = $problem;
            $this->processRosterChangedAt = $now;
            $this->processRosterBuilding = false;
            $this->nodeReportRosterCompletedAt = null;
            $this->processRosterBuilder->cancel();
        }
        $frozen = $phase !== null && $phase !== StateProtectedModeRuntime::PHASE_INACTIVE;
        if ($frozen || $protectedChanged) {
            $this->processRosterForce = true;
            if ($this->processRosterBuilding) {
                $this->processRosterBuilder->cancel();
            }
            $this->processRosterBuilding = false;
            $this->nodeReportRosterCompletedAt = null;
        }
        $this->processRosterEligible = !$this->shouldExit && !$frozen && $workers !== null
            && $this->agentManagerDaemon->isAgentStarted(HilosAgentType::HILOS_DAEMON_NODE);
        if ($arm) {
            $this->reconcileProcessRosterSchedule($now);
        }
    }

    /**
     * An active portion is runnable; future cadence and dormant force debt are not.
     *
     * @param float $now Monotonic observation on the same basis as the cadence fields
     * @throws EventLoopException When the retained coalesce, repair or retry deadline cannot arm
     */
    private function reconcileProcessRosterSchedule(float $now): void
    {
        if (!$this->processRosterEligible) {
            $this->processRosterTimer?->armAt(null);
            $this->processRosterWork?->cancel();
            $this->processRosterDue = false;
            return;
        }
        $deadline = match (true) {
            $this->processRosterForce => $now,
            $this->processRosterRetryAt > $now => $this->processRosterRetryAt,
            $this->processRosterBuilding, $this->processRosterLastSentAt === 0.0 => $now,
            $this->processRosterChangedAt > $this->processRosterLastSentAt
                => $this->processRosterChangedAt + self::PROCESS_ROSTER_COALESCE_SECONDS,
            default => $this->processRosterLastSentAt + self::PROCESS_ROSTER_REANNOUNCE_SECONDS,
        };
        $this->processRosterDue = $deadline <= $now;
        if ($this->processRosterDue) {
            $this->processRosterTimer?->armAt(null);
            $this->processRosterWork?->markReady();
        } else {
            $this->processRosterWork?->cancel();
            $this->processRosterTimer?->armAt($deadline);
        }
    }

    /**
     * Driver runnable accounting calls this after source reconciliation before waiting.
     *
     * @return bool Eligible due work, including a finite continuation or a synchronous late source fact
     */
    private function hasRunnableProcessRoster(): bool
    {
        return !$this->processRosterDetached && $this->processRosterEligible && $this->processRosterDue;
    }

    /** @throws EventLoopException When a roster deadline or remaining command wait cannot arm */
    private function dispatchProcessRoster(): void
    {
        $this->tickProcessRoster(hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND);
    }

    /**
     * Advances one bounded roster build, discarding it whenever an input revision changes.
     *
     * @param float $now Monotonic seconds for coalesce, repair and retry; never the epoch completion token
     * @throws EventLoopException When the roster deadline or remaining report waits cannot arm
     */
    private function tickProcessRoster(float $now): void
    {
        $this->reconcileProcessRosterSources($now);
        if (!$this->hasRunnableProcessRoster()) {
            return;
        }
        $this->processRosterWork?->cancel();
        $this->processRosterDue = false;
        $workerServer = $this->findWorkerServer();
        try {
            // Keep the strict leadership read under the existing build failure guard.
            $leader = Hilos::$cluster?->amLeader() ?? true;
            $placementRegistry = $leader ? Hilos::$cluster?->placement()?->registry() : null;
            if (!$this->processRosterBuilding) {
                $this->processRosterBuilder->start(
                    $workerServer,
                    $this->agentManagerDaemon,
                    $placementRegistry,
                    $leader,
                    $this->agentRestarts->restartingAgents(),
                );
                $this->processRosterBuilding = true;
            }
            $this->processRosterBuilder->advance(self::PROCESS_ROSTER_ROWS_PER_PASS);
            $roster = $this->processRosterBuilder->result();
            if ($roster === null) {
                return;
            }
            $this->reconcileProcessRosterSources($now, arm: false);
            if (!$this->processRosterBuilding || !$this->processRosterEligible) {
                return;
            }

            $nodeId = Hilos::$cluster?->localNodeId() ?? StateHilosClusterNode::STANDALONE_NODE_ID;
            $this->sendToAgent(
                HilosAgentType::HILOS_DAEMON_NODE,
                null,
                HilosSignalConstants::DAEMON_MASTER_PROCESS_ROSTER,
                new DaemonMasterProcessRosterSignalData($nodeId, $roster),
            );
            $this->processRosterLastSentAt = $now;
            $this->nodeReportRosterCompletedAt = microtime(true);
            $this->processRosterBuilding = false;
            $this->processRosterForce = false;
            if ($this->processRosterBuildProblem !== null) {
                Logger::info('Daemon process roster build recovered');
                $this->processRosterBuildProblem = null;
            }
        } catch (Throwable $failure) {
            $problem = get_class($failure) . ': ' . $failure->getMessage();
            if ($problem !== $this->processRosterBuildProblem) {
                Logger::error('Daemon process roster build failed: ' . $problem);
                $this->processRosterBuildProblem = $problem;
            }
            $this->daemonNodeReportTestRequests->fail("The node could not build its process roster: {$problem}");
            $this->processRosterBuilding = false;
            $this->processRosterForce = false;
            $this->processRosterRetryAt = $now + self::PROCESS_ROSTER_REANNOUNCE_SECONDS;
            $this->processRosterBuilder->cancel();
        } finally {
            // Native arming failures reach the manager guard, never the business retry catch.
            $this->reconcileProcessRosterSchedule($now);
        }
    }

    /**
     * Consume a completed roster only after all available forced frames, on their existing worker link.
     *
     * @throws EventLoopException When completing a report wait cannot rearm its next deadline
     */
    private function dispatchCompletedNodeReport(): void
    {
        if ($this->nodeReportRosterCompletedAt === null || $this->shouldExit
            || $this->processRosterForce || $this->cronFrameForce || $this->standingForce || $this->measurementsForce
            || ($this->httpFrameForce && $this->findHttpServer() !== null && $this->httpRouter !== null)) {
            return;
        }
        $completedAt = $this->nodeReportRosterCompletedAt;
        $this->nodeReportRosterCompletedAt = null;
        $this->daemonNodeReportTestRequests->dispatchDue($completedAt);
    }

    /** Cron mutations cue a guarded report without choosing a role in the observer. */
    private function markCronFrameDirty(): void
    {
        $this->cronFrameDirty = true;
        if ($this->reportFramesEligible && !$this->reportFramesDetached) {
            $this->cronFrameDue = true;
            $this->cronFrameWork?->markReady();
        }
    }

    /** @throws EventLoopException When an original report deadline cannot bind */
    private function attachReportFramesEventLoop(): void
    {
        $this->reportFramesAttached = true;
        $this->reportFramesDetached = false;
        $this->bindCronFrameEventLoop();
        $this->bindStandingEventLoop();
        $this->bindHttpFrameEventLoop();
        $this->reconcileReportFrameSources();
    }

    /** Terminal cancellation precedes base cleanup; no source graph is retained. */
    private function detachReportFramesEventLoop(): void
    {
        $this->reportFramesDetached = true;
        $this->reportFramesAttached = false;
        ++$this->cronFrameGeneration;
        ++$this->standingGeneration;
        ++$this->httpFrameGeneration;
        $this->cronFrameTimer?->close();
        $this->cronFrameWork?->close();
        $this->standingTimer?->close();
        $this->standingWork?->close();
        $this->httpFrameTimer?->close();
        $this->httpFrameWork?->close();
        $this->cronFrameTimer = null;
        $this->cronFrameWork = null;
        $this->standingTimer = null;
        $this->standingWork = null;
        $this->httpFrameTimer = null;
        $this->httpFrameWork = null;
        $this->cronFrameDue = false;
        $this->standingDue = false;
        $this->httpFrameDue = false;
        $this->reportFramesBasisKnown = false;
        $this->reportFramesEligible = false;
        $this->reportFramesRuntime = null;
        $this->reportFramesAgents = null;
        $this->reportFramesCluster = null;
        $this->reportFramesLeadership = null;
        $this->reportFramesClock = null;
        $this->reportFramesWebSocket = null;
        $this->reportFramesCommands = null;
        $this->reportFramesHttpServer = null;
        $this->reportFramesRouter = null;
        $this->reportFramesTraffic = null;
        $this->reportFramesRoutes = null;
    }

    /** @throws EventLoopException When the cronFrame handles cannot bind to the current base */
    private function bindCronFrameEventLoop(): void
    {
        ++$this->cronFrameGeneration;
        $this->cronFrameTimer?->close();
        $this->cronFrameWork?->close();
        $owner = WeakReference::create($this);
        $generation = $this->cronFrameGeneration;
        $cue = static function () use ($owner, $generation): void {
            $manager = $owner->get();
            if ($manager !== null && !$manager->reportFramesDetached && $manager->cronFrameGeneration === $generation
                && $manager->reportFrameSourcesCurrent() && $manager->reportFrameRoleSourceCurrent()) {
                $manager->cronFrameDue = true;
            }
        };
        $this->cronFrameTimer = $this->eventLoop->createTimer($cue);
        $this->cronFrameWork = $this->eventLoop->createReadyWork($cue);
    }

    /** @throws EventLoopException When the standing handles cannot bind to the current base */
    private function bindStandingEventLoop(): void
    {
        ++$this->standingGeneration;
        $this->standingTimer?->close();
        $this->standingWork?->close();
        $owner = WeakReference::create($this);
        $generation = $this->standingGeneration;
        $cue = static function () use ($owner, $generation): void {
            $manager = $owner->get();
            if ($manager !== null && !$manager->reportFramesDetached && $manager->standingGeneration === $generation
                && $manager->reportFrameSourcesCurrent() && $manager->reportFrameRoleSourceCurrent()
                && !$manager->reportFrameSourceChanged($manager->reportFramesClock, Hilos::$cluster?->clock())
                && !$manager->reportFrameSourceChanged($manager->reportFramesWebSocket, $manager->findWebSocketServer())
                && !$manager->reportFrameSourceChanged($manager->reportFramesCommands, $manager->findCommandServer())) {
                $manager->standingDue = true;
            }
        };
        $this->standingTimer = $this->eventLoop->createTimer($cue);
        $this->standingWork = $this->eventLoop->createReadyWork($cue);
    }

    /** @throws EventLoopException When the httpFrame handles cannot bind to the current base */
    private function bindHttpFrameEventLoop(): void
    {
        ++$this->httpFrameGeneration;
        $this->httpFrameTimer?->close();
        $this->httpFrameWork?->close();
        $owner = WeakReference::create($this);
        $generation = $this->httpFrameGeneration;
        $cue = static function () use ($owner, $generation): void {
            $manager = $owner->get();
            if ($manager !== null && !$manager->reportFramesDetached && $manager->httpFrameGeneration === $generation
                && $manager->reportFrameSourcesCurrent()
                && !$manager->reportFrameSourceChanged($manager->reportFramesHttpServer, $manager->findHttpServer())
                && !$manager->reportFrameSourceChanged($manager->reportFramesRouter, $manager->httpRouter)
                && !$manager->reportFrameSourceChanged($manager->reportFramesTraffic, $manager->httpRouter?->traffic())
                && !$manager->reportFrameSourceChanged($manager->reportFramesRoutes, $manager->httpRouter?->getRegistry())) {
                $manager->httpFrameDue = true;
            }
        };
        $this->httpFrameTimer = $this->eventLoop->createTimer($cue);
        $this->httpFrameWork = $this->eventLoop->createReadyWork($cue);
    }

    /**
     * Reads only current pointers, scalar gates and the existing protected-source revision.
     * Null runtime means this process holds no local row, rather than a freeze.
     * Call before waiting and after guarded work so late facts survive an empty native queue.
     *
     * @throws EventLoopException When a changed binding or retained deadline cannot arm
     */
    private function reconcileReportFrameSources(): void
    {
        if ($this->reportFramesDetached) {
            return;
        }
        $runtime = Hilos::$rt;
        $cluster = Hilos::$cluster;
        $phase = $runtime?->hilosProtectedModeRuntime?->phase;
        $mount = $runtime?->snapshotMountRevision();
        $protected = $this->protectedModeSourceBinding->revision();
        $started = $this->agentManagerDaemon->isAgentStarted(HilosAgentType::HILOS_DAEMON_NODE);
        $leadership = null;
        $clock = null;
        $leader = null;
        $problem = null;
        try {
            $leadership = $cluster?->leadership();
            $clock = $cluster?->clock();
            $leader = $cluster?->amLeader() ?? true;
        } catch (Throwable $failure) {
            // A failed read is a source fact; the business phases retain their own refusal contracts.
            $problem = get_class($failure) . ': ' . $failure->getMessage();
        }
        $webSocket = $this->findWebSocketServer();
        $commands = $this->findCommandServer();
        $server = $this->findHttpServer();
        $router = $this->httpRouter;
        $traffic = $router?->traffic();
        $routes = $router?->getRegistry();
        $protectedChanged = $this->reportFramesBasisKnown && (
            $this->reportFrameSourceChanged($this->reportFramesRuntime, $runtime)
            || $this->reportFramesMountRevision !== $mount
            || $this->reportFramesProtectedRevision !== $protected
            || $this->reportFramesProtectedPhase !== $phase
        );
        $commonChanged = $this->reportFramesBasisKnown && (
            $protectedChanged || $this->reportFrameSourceChanged($this->reportFramesAgents, $this->agentManagerDaemon)
            || $this->reportFrameSourceChanged($this->reportFramesCluster, $cluster)
        );
        $roleChanged = $this->reportFramesBasisKnown && (
            $this->reportFrameSourceChanged($this->reportFramesLeadership, $leadership)
            || $this->reportFramesSourceProblem !== $problem || $this->reportFramesLeader !== $leader
        );
        $cronChanged = $commonChanged || $roleChanged;
        $standingChanged = $commonChanged || $roleChanged || ($this->reportFramesBasisKnown && (
            $this->reportFrameSourceChanged($this->reportFramesClock, $clock)
            || $this->reportFrameSourceChanged($this->reportFramesWebSocket, $webSocket)
            || $this->reportFrameSourceChanged($this->reportFramesCommands, $commands)
        ));
        $httpChanged = $commonChanged || ($this->reportFramesBasisKnown && (
            $this->reportFrameSourceChanged($this->reportFramesHttpServer, $server)
            || $this->reportFrameSourceChanged($this->reportFramesRouter, $router)
            || $this->reportFrameSourceChanged($this->reportFramesTraffic, $traffic)
            || $this->reportFrameSourceChanged($this->reportFramesRoutes, $routes)
        ));
        if ($this->reportFramesLeader !== $leader) {
            $this->markCronFrameDirty();
        }
        $frozen = $phase !== null && $phase !== StateProtectedModeRuntime::PHASE_INACTIVE;
        $resumed = $this->reportFramesBasisKnown && !$this->reportFramesNodeStarted && $started;
        if ($frozen || $resumed || $protectedChanged) {
            $this->cronFrameForce = true;
            $this->standingForce = true;
            $this->httpFrameForce = true;
        }
        if ($cronChanged) {
            $this->cronFrameForce = true;
            if ($this->reportFramesAttached) {
                $this->bindCronFrameEventLoop();
            }
        }
        if ($standingChanged) {
            $this->standingForce = true;
            if ($this->reportFramesAttached) {
                $this->bindStandingEventLoop();
            }
        }
        if ($httpChanged) {
            $this->httpFrameForce = true;
            if ($this->reportFramesAttached) {
                $this->bindHttpFrameEventLoop();
            }
        }
        $this->reportFramesRuntime = $runtime === null ? null : WeakReference::create($runtime);
        $this->reportFramesAgents = WeakReference::create($this->agentManagerDaemon);
        $this->reportFramesCluster = $cluster === null ? null : WeakReference::create($cluster);
        $this->reportFramesLeadership = $leadership === null ? null : WeakReference::create($leadership);
        $this->reportFramesClock = $clock === null ? null : WeakReference::create($clock);
        $this->reportFramesWebSocket = $webSocket === null ? null : WeakReference::create($webSocket);
        $this->reportFramesCommands = $commands === null ? null : WeakReference::create($commands);
        $this->reportFramesHttpServer = $server === null ? null : WeakReference::create($server);
        $this->reportFramesRouter = $router === null ? null : WeakReference::create($router);
        $this->reportFramesTraffic = $traffic === null ? null : WeakReference::create($traffic);
        $this->reportFramesRoutes = $routes === null ? null : WeakReference::create($routes);
        $this->reportFramesMountRevision = $mount;
        $this->reportFramesProtectedRevision = $protected;
        $this->reportFramesProtectedPhase = $phase;
        $this->reportFramesSourceProblem = $problem;
        $this->reportFramesLeader = $leader;
        $this->reportFramesNodeStarted = $started;
        $this->reportFramesBasisKnown = true;
        $this->reportFramesEligible = !$this->shouldExit && !$frozen && $started;
        if ($frozen || $resumed || $commonChanged) {
            $this->measurementsForce = true;
            if ($this->measurementsAttached && !$this->measurementsDetached && $commonChanged) {
                $this->bindMeasurementReport();
            }
        }
        $this->reconcileReportFrameSchedules(hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND);
        $this->reconcileMeasurementSources();
    }

    /**
     * Native callbacks only validate their weak binding and cue; source changes are reconciled in the guard.
     *
     * @return bool Whether this generation still belongs to the actual common source and gate
     */
    private function reportFrameSourcesCurrent(): bool
    {
        if (!$this->reportFramesEligible || $this->shouldExit
            || !$this->agentManagerDaemon->isAgentStarted(HilosAgentType::HILOS_DAEMON_NODE)
            || $this->reportFrameSourceChanged($this->reportFramesRuntime, Hilos::$rt)
            || $this->reportFrameSourceChanged($this->reportFramesCluster, Hilos::$cluster)
            || $this->reportFrameSourceChanged($this->reportFramesAgents, $this->agentManagerDaemon)
            || $this->reportFramesMountRevision !== Hilos::$rt?->snapshotMountRevision()
            || $this->reportFramesProtectedRevision !== $this->protectedModeSourceBinding->revision()
            || $this->reportFramesProtectedPhase !== Hilos::$rt?->hilosProtectedModeRuntime?->phase) {
            return false;
        }
        return true;
    }

    /** @return bool Whether a cron or standing callback still belongs to the actual role source */
    private function reportFrameRoleSourceCurrent(): bool
    {
        try {
            return !$this->reportFrameSourceChanged($this->reportFramesLeadership, Hilos::$cluster?->leadership())
                && $this->reportFramesLeader === (Hilos::$cluster?->amLeader() ?? true);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Distinguishes an absent source from a collected former source, even when both dereference to null.
     *
     * @param ?WeakReference $previous Last source identity
     * @param ?object $current Current facade or registered source
     * @return bool Whether the exact identity changed
     */
    private function reportFrameSourceChanged(?WeakReference $previous, ?object $current): bool
    {
        return ($previous === null) !== ($current === null) || $previous?->get() !== $current;
    }

    /**
     * Each duty retains its own sample, repair and retry bases. No business scan happens here.
     *
     * @param float $now Monotonic observation
     * @throws EventLoopException When an original deadline cannot arm
     */
    private function reconcileReportFrameSchedules(float $now): void
    {
        if ($this->reportFramesDetached) {
            return;
        }
        if (!$this->reportFramesEligible) {
            $this->cronFrameDue = false;
            $this->standingDue = false;
            $this->httpFrameDue = false;
            $this->cronFrameTimer?->armAt(null);
            $this->standingTimer?->armAt(null);
            $this->httpFrameTimer?->armAt(null);
            $this->cronFrameWork?->cancel();
            $this->standingWork?->cancel();
            $this->httpFrameWork?->cancel();
            return;
        }
        $cronAt = $this->cronFrameForce || $this->cronFrameDirty
            ? $now : $this->cronFrameLastSentAt + self::CRON_FRAME_REANNOUNCE_SECONDS;
        $this->cronFrameDue = $cronAt <= $now;
        if ($this->cronFrameDue) {
            $this->cronFrameTimer?->armAt(null);
            $this->cronFrameWork?->markReady();
        } else {
            $this->cronFrameWork?->cancel();
            $this->cronFrameTimer?->armAt($cronAt);
        }
        $standingAt = $this->standingForce ? $now
            : max($this->standingSampledAt + self::STANDING_SAMPLE_SECONDS, $this->standingRetryAt);
        $this->standingDue = $standingAt <= $now;
        if ($this->standingDue) {
            $this->standingTimer?->armAt(null);
            $this->standingWork?->markReady();
        } else {
            $this->standingWork?->cancel();
            $this->standingTimer?->armAt($standingAt);
        }
        $httpAvailable = $this->reportFramesHttpServer?->get() !== null && $this->reportFramesRouter?->get() !== null;
        if (!$httpAvailable) {
            $this->httpFrameDue = false;
            $this->httpFrameTimer?->armAt(null);
            $this->httpFrameWork?->cancel();
            return;
        }
        $httpAt = $this->httpFrameForce ? $now : $this->httpFrameSampledAt + self::HTTP_FRAME_SAMPLE_SECONDS;
        if (!$this->httpFrameForce && isset($this->masterFrameDeliveryProblems[HilosSignalConstants::DAEMON_MASTER_HTTP])) {
            $httpAt = max($httpAt, $this->httpFrameLastSentAt + self::HTTP_FRAME_REANNOUNCE_SECONDS);
        }
        $this->httpFrameDue = $httpAt <= $now;
        if ($this->httpFrameDue) {
            $this->httpFrameTimer?->armAt(null);
            $this->httpFrameWork?->markReady();
        } else {
            $this->httpFrameWork?->cancel();
            $this->httpFrameTimer?->armAt($httpAt);
        }
    }

    /**
     * Called after source reconciliation in the driver's runnable accounting.
     *
     * @return bool Eligible due reports; force without a receiver or HTTP source is dormant
     */
    private function hasRunnableReportFrames(): bool
    {
        return !$this->reportFramesDetached && $this->reportFramesEligible
            && ($this->cronFrameDue || $this->standingDue || $this->httpFrameDue);
    }

    /** @throws EventLoopException When the retained report deadline cannot rearm */
    private function dispatchCronFrame(): void
    {
        $this->reconcileReportFrameSources();
        if (!$this->cronFrameDue) {
            return;
        }
        $this->cronFrameWork?->cancel();
        $this->cronFrameDue = false;
        $now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
        try {
            $this->tickCronFrame($now);
        } finally {
            // Native arming stays outside the business refusal catch.
            $this->reconcileReportFrameSchedules($now);
        }
    }

    /** @throws EventLoopException When the retained report deadline cannot rearm */
    private function dispatchStanding(): void
    {
        $this->reconcileReportFrameSources();
        if (!$this->standingDue) {
            return;
        }
        $this->standingWork?->cancel();
        $this->standingDue = false;
        $now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
        try {
            $this->tickStanding($now);
        } finally {
            // Native arming stays outside the business refusal catch.
            $this->reconcileReportFrameSchedules($now);
        }
    }

    /** @throws EventLoopException When the retained report deadline cannot rearm */
    private function dispatchHttpFrame(): void
    {
        $this->reconcileReportFrameSources();
        if (!$this->httpFrameDue) {
            return;
        }
        $this->httpFrameWork?->cancel();
        $this->httpFrameDue = false;
        $now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
        try {
            $this->tickHttpFrame($now);
        } finally {
            // Native arming stays outside the business refusal catch.
            $this->reconcileReportFrameSchedules($now);
        }
    }

    /**
     * Reports this master's small, whole cron rule set to its node agent.
     *
     * @param float $now Monotonic seconds for repair and retry
     */
    private function tickCronFrame(float $now): void
    {
        if ($this->shouldExit) {
            return;
        }
        $freeze = Hilos::$rt?->hilosProtectedModeRuntime;
        if ($freeze !== null && $freeze->phase !== StateProtectedModeRuntime::PHASE_INACTIVE) {
            $this->cronFrameForce = true;
            return;
        }
        if (!$this->agentManagerDaemon->isAgentStarted(HilosAgentType::HILOS_DAEMON_NODE)) {
            return;
        }

        $leader = $this->amLeader();
        if (!$this->cronFrameForce && !$this->cronFrameDirty && $leader === $this->cronFrameWasLeader &&
            $now - $this->cronFrameLastSentAt < self::CRON_FRAME_REANNOUNCE_SECONDS) {
            return;
        }

        try {
            $rules = $this->cronRules;
            ksort($rules, SORT_STRING);
            $rows = [];
            foreach ($rules as $rule) {
                $rows[] = new DaemonCronRuleReport(
                    $rule->name,
                    $rule->expression,
                    $rule->lastFiredAt === null ? null : $rule->lastFiredAt * TimeConstants::MS_PER_SECOND,
                );
            }
            $nodeId = Hilos::$cluster?->localNodeId() ?? StateHilosClusterNode::STANDALONE_NODE_ID;
            $this->sendToAgent(
                HilosAgentType::HILOS_DAEMON_NODE,
                null,
                HilosSignalConstants::DAEMON_MASTER_CRON,
                new DaemonMasterCronSignalData($nodeId, $leader ? null : DaemonCronPicture::IDLE_NOT_LEADER, $rows),
            );
            $this->cronFrameLastSentAt = $now;
            $this->cronFrameWasLeader = $leader;
            $this->cronFrameDirty = false;
            $this->cronFrameForce = false;
        } catch (Throwable $failure) {
            $this->reportMasterSignalDropped(
                HilosSignalConstants::DAEMON_MASTER_CRON,
                'agent ' . HilosAgentType::HILOS_DAEMON_NODE,
                get_class($failure) . ': ' . $failure->getMessage(),
            );
            $this->cronFrameLastSentAt = $now;
            $this->cronFrameWasLeader = $leader;
            $this->cronFrameDirty = false;
            $this->cronFrameForce = false;
        }
    }

    /**
     * Samples this master's browser sockets once per second and repairs its standing frame each minute.
     *
     * @param float $now Monotonic seconds for sampling, repair and retry
     */
    private function tickStanding(float $now): void
    {
        if ($this->shouldExit) {
            return;
        }
        $freeze = Hilos::$rt?->hilosProtectedModeRuntime;
        if ($freeze !== null && $freeze->phase !== StateProtectedModeRuntime::PHASE_INACTIVE) {
            $this->standingForce = true;
            return;
        }
        if (!$this->agentManagerDaemon->isAgentStarted(HilosAgentType::HILOS_DAEMON_NODE)) {
            return;
        }
        if (!$this->standingForce && $now - $this->standingSampledAt < self::STANDING_SAMPLE_SECONDS) {
            return;
        }
        if (!$this->standingForce && $now < $this->standingRetryAt) {
            return;
        }

        $this->standingSampledAt = $now;
        try {
            $standing = $this->sampleStanding();
            if (!$this->standingForce && $standing == $this->standingLastSent
                && $standing->commandPort === $this->standingLastSent?->commandPort
                && $now - $this->standingLastSentAt < self::STANDING_REANNOUNCE_SECONDS) {
                return;
            }
            $nodeId = Hilos::$cluster?->localNodeId() ?? StateHilosClusterNode::STANDALONE_NODE_ID;
            $this->sendToAgent(
                HilosAgentType::HILOS_DAEMON_NODE,
                null,
                HilosSignalConstants::DAEMON_MASTER_STANDING,
                new DaemonMasterStandingSignalData($nodeId, $standing),
            );
            $this->standingLastSent = $standing;
            $this->standingLastSentAt = $now;
            $this->standingRetryAt = 0.0;
            $this->standingForce = false;
        } catch (Throwable $failure) {
            $this->reportMasterSignalDropped(
                HilosSignalConstants::DAEMON_MASTER_STANDING,
                'agent ' . HilosAgentType::HILOS_DAEMON_NODE,
                get_class($failure) . ': ' . $failure->getMessage(),
            );
            $this->standingLastSentAt = $now;
            $this->standingRetryAt = $now + self::STANDING_REANNOUNCE_SECONDS;
            $this->standingForce = false;
        }
    }

    /**
     * Sends this master's HTTP listener and route counts on change and once a minute.
     *
     * @param float $now Monotonic seconds for sampling, repair and retry
     * @param ?int $epochNow Epoch second for traffic aging; pure cadence fixtures may supply it
     */
    private function tickHttpFrame(float $now, ?int $epochNow = null): void
    {
        if ($this->shouldExit) {
            return;
        }
        $freeze = Hilos::$rt?->hilosProtectedModeRuntime;
        if ($freeze !== null && $freeze->phase !== StateProtectedModeRuntime::PHASE_INACTIVE) {
            $this->httpFrameForce = true;
            return;
        }
        if (!$this->agentManagerDaemon->isAgentStarted(HilosAgentType::HILOS_DAEMON_NODE)) {
            return;
        }
        if (!$this->httpFrameForce && $now - $this->httpFrameSampledAt < self::HTTP_FRAME_SAMPLE_SECONDS) {
            return;
        }

        $this->httpFrameSampledAt = $now;
        $server = $this->findHttpServer();
        $router = $this->httpRouter;
        if ($server === null || $router === null) {
            return;
        }
        if (!$this->httpFrameForce && isset($this->masterFrameDeliveryProblems[HilosSignalConstants::DAEMON_MASTER_HTTP])
            && $now - $this->httpFrameLastSentAt < self::HTTP_FRAME_REANNOUNCE_SECONDS) {
            return;
        }
        $traffic = $router->traffic();
        $revision = $traffic->revision();
        $epochNow ??= time();
        $hour = intdiv($epochNow, TimeConstants::SECONDS_PER_HOUR);
        if (!$this->httpFrameForce && $revision === $this->httpFrameRevision && $hour === $this->httpFrameHour
            && $now - $this->httpFrameLastSentAt < self::HTTP_FRAME_REANNOUNCE_SECONDS) {
            return;
        }

        try {
            $http = $this->sampleHttp($server, $router, $epochNow);
            $this->httpFrameRevision = $revision;
            $this->httpFrameHour = $hour;
            if (!$this->httpFrameForce && $http == $this->httpFrameLastSent
                && $now - $this->httpFrameLastSentAt < self::HTTP_FRAME_REANNOUNCE_SECONDS) {
                return;
            }
            $nodeId = Hilos::$cluster?->localNodeId() ?? StateHilosClusterNode::STANDALONE_NODE_ID;
            $this->sendToAgent(
                HilosAgentType::HILOS_DAEMON_NODE,
                null,
                HilosSignalConstants::DAEMON_MASTER_HTTP,
                new DaemonMasterHttpSignalData($nodeId, $http),
            );
            $this->httpFrameLastSent = $http;
            $this->httpFrameLastSentAt = $now;
            $this->httpFrameForce = false;
        } catch (Throwable $failure) {
            $this->reportMasterSignalDropped(
                HilosSignalConstants::DAEMON_MASTER_HTTP,
                'agent ' . HilosAgentType::HILOS_DAEMON_NODE,
                get_class($failure) . ': ' . $failure->getMessage(),
            );
            $this->httpFrameRevision = $revision;
            $this->httpFrameHour = $hour;
            $this->httpFrameLastSentAt = $now;
            $this->httpFrameForce = false;
        }
    }

    /** @throws EventLoopException When an original measurement deadline cannot bind */
    private function attachMeasurementsEventLoop(): void
    {
        $this->measurementsAttached = true;
        $this->measurementsDetached = false;
        $this->bindMeasurementSampler();
        $this->bindMeasurementReport();
        $this->reconcileReportFrameSources();
    }

    /** Terminal cancellation releases both independent duties before the native base. */
    private function detachMeasurementsEventLoop(): void
    {
        $this->measurementsDetached = true;
        $this->measurementsAttached = false;
        ++$this->measurementSampleGeneration;
        ++$this->measurementReportGeneration;
        $this->measurementSampleTimer?->close();
        $this->measurementSampleWork?->close();
        $this->measurementReportTimer?->close();
        $this->measurementReportWork?->close();
        $this->measurementSampleTimer = null;
        $this->measurementSampleWork = null;
        $this->measurementReportTimer = null;
        $this->measurementReportWork = null;
        $this->measurementSampleDue = false;
        $this->measurementReportDue = false;
        $this->measurementStatusSource = null;
        $this->measurementWorkerSource = null;
        $this->measurementBasisKnown = false;
    }

    /** @throws EventLoopException When the sampler handles cannot bind to the current base */
    private function bindMeasurementSampler(): void
    {
        ++$this->measurementSampleGeneration;
        $this->measurementSampleTimer?->close();
        $this->measurementSampleWork?->close();
        $owner = WeakReference::create($this);
        $generation = $this->measurementSampleGeneration;
        $cue = static function () use ($owner, $generation): void {
            $manager = $owner->get();
            if ($manager !== null && $manager->measurementsAttached && !$manager->measurementsDetached
                && !$manager->shouldExit && $manager->measurementSampleGeneration === $generation
                && !$manager->reportFrameSourceChanged($manager->measurementStatusSource, $manager->daemonStatus)
                && !$manager->reportFrameSourceChanged($manager->measurementWorkerSource, $manager->findWorkerServer())) {
                $manager->measurementSampleDue = true;
            }
        };
        $this->measurementSampleTimer = $this->eventLoop->createTimer($cue);
        $this->measurementSampleWork = $this->eventLoop->createReadyWork($cue);
    }

    /** @throws EventLoopException When the delivery handles cannot bind to the current base */
    private function bindMeasurementReport(): void
    {
        ++$this->measurementReportGeneration;
        $this->measurementReportTimer?->close();
        $this->measurementReportWork?->close();
        $owner = WeakReference::create($this);
        $generation = $this->measurementReportGeneration;
        $cue = static function () use ($owner, $generation): void {
            $manager = $owner->get();
            if ($manager !== null && $manager->measurementsAttached && !$manager->measurementsDetached
                && $manager->measurementReportGeneration === $generation && $manager->reportFrameSourcesCurrent()
                && !$manager->reportFrameSourceChanged($manager->measurementStatusSource, $manager->daemonStatus)) {
                $manager->measurementReportDue = true;
            }
        };
        $this->measurementReportTimer = $this->eventLoop->createTimer($cue);
        $this->measurementReportWork = $this->eventLoop->createReadyWork($cue);
    }

    /**
     * The sampler depends only on its exact status and worker sources, never report eligibility.
     * Common protected/runtime/receiver facts are composed by reconcileReportFrameSources().
     *
     * @throws EventLoopException When a replacement's handles or original deadline cannot bind
     */
    private function reconcileMeasurementSources(): void
    {
        if (!$this->measurementsAttached || $this->measurementsDetached) {
            return;
        }
        $workers = $this->findWorkerServer();
        $statusChanged = $this->measurementBasisKnown
            && $this->reportFrameSourceChanged($this->measurementStatusSource, $this->daemonStatus);
        $workersChanged = $this->measurementBasisKnown
            && $this->reportFrameSourceChanged($this->measurementWorkerSource, $workers);
        if ($statusChanged || $workersChanged) {
            $this->measurementsSampledAt = 0.0;
            $this->bindMeasurementSampler();
        }
        if ($statusChanged) {
            $this->measurementsLastSent = null;
            $this->measurementsLastSentAt = 0.0;
            $this->measurementsRetryAt = 0.0;
            $this->measurementComparisonPending = true;
            $this->measurementsForce = true;
            $this->bindMeasurementReport();
        }
        $this->measurementStatusSource = WeakReference::create($this->daemonStatus);
        $this->measurementWorkerSource = $workers === null ? null : WeakReference::create($workers);
        $this->measurementBasisKnown = true;
        $this->reconcileMeasurementSchedules(hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND);
    }

    /**
     * Keeps the original five-second sample and independent minute repair/refusal deadlines.
     * Pending comparison and retained force under an ineligible gate are not runnable work.
     *
     * @param float $now Monotonic observation
     * @throws EventLoopException When an original native deadline cannot arm
     */
    private function reconcileMeasurementSchedules(float $now): void
    {
        if (!$this->measurementsAttached || $this->measurementsDetached) {
            return;
        }
        if ($this->shouldExit) {
            $this->measurementSampleDue = false;
            $this->measurementReportDue = false;
            $this->measurementSampleTimer?->armAt(null);
            $this->measurementReportTimer?->armAt(null);
            $this->measurementSampleWork?->cancel();
            $this->measurementReportWork?->cancel();
            return;
        }
        $sampleAt = $this->measurementsSampledAt + self::MEASUREMENT_SAMPLE_SECONDS;
        $this->measurementSampleDue = $this->measurementsSampledAt === 0.0 || $sampleAt <= $now;
        if ($this->measurementSampleDue) {
            $this->measurementSampleTimer?->armAt(null);
            $this->measurementSampleWork?->markReady();
        } else {
            $this->measurementSampleWork?->cancel();
            $this->measurementSampleTimer?->armAt($sampleAt);
        }
        if (!$this->reportFramesEligible) {
            $this->measurementReportDue = false;
            $this->measurementReportTimer?->armAt(null);
            $this->measurementReportWork?->cancel();
            return;
        }
        $reportAt = $this->measurementsForce ? $now : ($this->measurementsRetryAt > $now
            ? $this->measurementsRetryAt : ($this->measurementComparisonPending
                ? $now : $this->measurementsLastSentAt + self::MEASUREMENT_REANNOUNCE_SECONDS));
        $this->measurementReportDue = $reportAt <= $now;
        if ($this->measurementReportDue) {
            $this->measurementReportTimer?->armAt(null);
            $this->measurementReportWork?->markReady();
        } else {
            $this->measurementReportWork?->cancel();
            $this->measurementReportTimer?->armAt($reportAt);
        }
    }

    /**
     * Included after source reconciliation in the driver's runnable accounting.
     *
     * @return bool Live sampler due or eligible delivery due; future and dormant debt stay asleep
     */
    private function hasRunnableMeasurements(): bool
    {
        return $this->measurementsAttached && !$this->measurementsDetached && !$this->shouldExit
            && ($this->measurementSampleDue || ($this->reportFramesEligible && $this->measurementReportDue));
    }

    /**
     * Native callbacks only cue this guarded phase, after the other reports and before whole completion.
     *
     * @throws EventLoopException When an original measurement deadline cannot rearm
     * @throws InvalidFormatException When a live worker or kernel sample violates its value contract
     */
    private function dispatchMeasurements(): void
    {
        $this->reconcileReportFrameSources();
        if (!$this->hasRunnableMeasurements()) {
            return;
        }
        $now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
        try {
            if ($this->measurementSampleDue) {
                $this->measurementSampleDue = false;
                $this->measurementSampleWork?->cancel();
                $this->sampleMeasurements($now);
                $this->reconcileMeasurementSchedules($now);
            }
            if ($this->measurementReportDue && $this->reportFramesEligible) {
                $this->measurementReportDue = false;
                $this->measurementReportWork?->cancel();
                $this->measurementComparisonPending = false;
                $this->reportMeasurements($now);
            }
        } finally {
            // Arming failure reaches the iteration guard, outside delivery refusal handling.
            $this->reconcileMeasurementSchedules($now);
        }
    }

    /**
     * Sampling is independent of freeze and receiver availability. Only its native due phase calls this at runtime.
     *
     * @param float $now Monotonic seconds of this actual sample
     * @throws InvalidFormatException When a live worker or sample violates its value contract
     */
    private function sampleMeasurements(float $now): void
    {
        if ($this->shouldExit) {
            return;
        }
        if ($this->measurementsSampledAt === 0.0 || $now - $this->measurementsSampledAt >= self::MEASUREMENT_SAMPLE_SECONDS) {
            $this->measurementsSampledAt = $now;
            $pids = [];
            foreach ($this->findWorkerServer()?->liveWorkerPictures() ?? [] as $worker) {
                if ($worker->pid !== null) {
                    $pids[] = $worker->pid;
                }
            }
            $this->daemonStatus->sample($now, $pids);
            $this->measurementComparisonPending = true;
        }
    }

    /**
     * Compares the latest whole sample without kernel reads; refusals retain their original minute retry.
     * Null protected runtime means this process holds no local row, rather than a freeze.
     *
     * @param float $now Monotonic seconds of this report comparison
     */
    private function reportMeasurements(float $now): void
    {
        if ($this->shouldExit) {
            return;
        }
        $freeze = Hilos::$rt?->hilosProtectedModeRuntime;
        if ($freeze !== null && $freeze->phase !== StateProtectedModeRuntime::PHASE_INACTIVE) {
            $this->measurementsForce = true;
            return;
        }
        if (!$this->agentManagerDaemon->isAgentStarted(HilosAgentType::HILOS_DAEMON_NODE)) {
            return;
        }
        if (!$this->measurementsForce && $now < $this->measurementsRetryAt) {
            return;
        }
        $measurements = $this->daemonStatus->last();
        if (!$this->measurementsForce && $measurements == $this->measurementsLastSent
            && $now - $this->measurementsLastSentAt < self::MEASUREMENT_REANNOUNCE_SECONDS) {
            return;
        }

        try {
            $nodeId = Hilos::$cluster?->localNodeId() ?? StateHilosClusterNode::STANDALONE_NODE_ID;
            $this->sendToAgent(
                HilosAgentType::HILOS_DAEMON_NODE,
                null,
                HilosSignalConstants::DAEMON_MASTER_MEASUREMENTS,
                new DaemonMasterMeasurementsSignalData($nodeId, $measurements),
            );
            if (isset($this->masterFrameDeliveryProblems[HilosSignalConstants::DAEMON_MASTER_MEASUREMENTS])) {
                $this->measurementsLastSentAt = $now;
                $this->measurementsRetryAt = $now + self::MEASUREMENT_REANNOUNCE_SECONDS;
                $this->measurementsForce = false;
                return;
            }
            $this->measurementsLastSent = $measurements;
            $this->measurementsLastSentAt = $now;
            $this->measurementsRetryAt = 0.0;
            $this->measurementsForce = false;
        } catch (Throwable $failure) {
            $this->reportMasterSignalDropped(
                HilosSignalConstants::DAEMON_MASTER_MEASUREMENTS,
                'agent ' . HilosAgentType::HILOS_DAEMON_NODE,
                get_class($failure) . ': ' . $failure->getMessage(),
            );
            $this->measurementsLastSentAt = $now;
            $this->measurementsRetryAt = $now + self::MEASUREMENT_REANNOUNCE_SECONDS;
            $this->measurementsForce = false;
        }
    }

    /**
     * @param HttpServer $server Registered HTTP listener
     * @param HttpRouter $router Router whose registered templates own the counts
     * @param int $now Unix second selecting the current hour window
     * @return DaemonHttpPicture Sorted HTTP section for the node agent
     * @throws InvalidFormatException When a route or tally violates the picture contract
     */
    private function sampleHttp(HttpServer $server, HttpRouter $router, int $now): DaemonHttpPicture
    {
        $traffic = $router->traffic();
        $rows = [];
        foreach ($router->getRegistry()->getRoutes() as $method => $paths) {
            foreach ($paths as $path => $route) {
                $rows[] = new DaemonHttpRoutePicture(
                    $method,
                    $path,
                    $router->agentTypeAt($method, $path),
                    $traffic->tally($method, $path, $now),
                );
            }
        }
        usort($rows, static fn (DaemonHttpRoutePicture $a, DaemonHttpRoutePicture $b): int =>
            strcmp($a->path, $b->path) ?: strcmp($a->method, $b->method));

        return new DaemonHttpPicture(
            $server->getHost(),
            $server->getPort(),
            $traffic->countingSince(),
            $rows,
            $traffic->unroutedTally($now),
        );
    }

    /**
     * @return DaemonNodeStanding Current browser sockets, consensus, and leader clock measurements
     * @throws EnvException When cluster configuration cannot be read
     * @throws InvalidFormatException When the measured state violates the picture contract
     */
    private function sampleStanding(): DaemonNodeStanding
    {
        $connections = 0;
        $sessions = [];
        foreach ($this->findWebSocketServer()?->getClients() ?? [] as $client) {
            if (!$client instanceof WebSocketClient || $client->acceptKey === '') {
                continue;
            }
            $connections++;
            if ($client->sessionTokenHash !== null) {
                $sessions[$client->sessionTokenHash] = true;
            }
        }

        $clustered = Hilos::$cluster?->isEnabled() === true;
        $leadership = $clustered ? Hilos::$cluster->leadership() : null;
        $consensus = $leadership instanceof ConsensusInspection ? new DaemonConsensusPicture(
            $leadership->consensusRole(),
            $leadership->term(),
            $leadership->leaderId(),
            $leadership->onlineMasterCount(),
            $leadership->masterSetSize(),
            $leadership->quorumSize(),
        ) : null;

        $clockSource = $clustered && Hilos::$cluster->amLeader() ? Hilos::$cluster->clock() : null;
        $clock = null;
        if ($clockSource !== null) {
            $nodes = [];
            foreach ($clockSource->readings() as $reading) {
                $nodes[] = new DaemonClockReading($reading->nodeId, $reading->offsetMs, $reading->measuredAt);
            }
            usort($nodes, static fn (DaemonClockReading $a, DaemonClockReading $b): int => strcmp($a->nodeId, $b->nodeId));
            $clock = new DaemonClockPicture($clockSource->thresholdMs(), $nodes);
        }

        return new DaemonNodeStanding(
            count($sessions), $connections, $clustered, $consensus, $this->findCommandServer()?->getPort(), $clock,
        );
    }

    /**
     * Asks the node to stop because the platform's secure random source refused.
     *
     * A node without entropy cannot mint the secrets a handshake hands out, and from
     * the outside it is indistinguishable from a healthy one - so it leaves instead
     * of staying to serve. The stop is requested, not executed: shouldExit takes the
     * path SIGTERM already takes, so the next iteration announces the departure to the
     * cluster and lets every server close its clients ({@see initiateShutdown()}). An
     * exit() from under the exception would skip both.
     *
     * One line is logged per refusal, and no storm can follow it: the node is on its
     * way out by the time the next connection would ask.
     *
     * The departure is marked forced along with it: the owner named the entropy stop as
     * one of the paths a node takes because something failed, so it leaves with an error
     * code the same way a failed iteration does.
     *
     * @param RandomException $exception Refusal to name in the log line
     */
    private function requestEntropyStop(RandomException $exception): void
    {
        Logger::error('Secure random source refused; stopping this node: ' . $exception->getMessage());
        $this->departure = DaemonDeparture::Failed;
        $this->shouldExit = true;
    }

    /**
     * Check if daemon should continue running
     *
     * @return bool True if should continue running
     */
    private function shouldContinueRunning(): bool
    {
        // Continue if not requested to exit
        if (!$this->shouldExit) {
            return true;
        }

        // If shutdown not started yet, continue
        if ($this->shutdownStartTime === null) {
            return true;
        }

        if ($this->nativeBaseFailed) {
            return false;
        }

        // Legacy explicit fixtures may supply an epoch basis before the driver starts.
        $this->shutdownDeadline ??= hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND
            + max(0.0, $this->shutdownTimeout - (microtime(true) - $this->shutdownStartTime));
        // The last worker EOF can leave several dispatch portions of local delivery outcomes.
        $stillDraining = static fn (ServerInterface $server): bool => !$server->isReadyToShutdown()
            || ($server instanceof WorkerServer && $server->hasPendingAgentOutcomes());
        if (hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND >= $this->shutdownDeadline) {
            $notReady = array_map(
                static fn(ServerInterface $server): string => $server->getServerName(),
                array_filter($this->servers, $stillDraining),
            );
            Logger::info('Shutdown timeout expired, forcing exit; not ready: ' . implode(', ', $notReady));
            return false;
        }

        return array_any($this->servers, $stillDraining) || $this->signalDispatcher?->hasPendingShutdownHolds();
    }

    /**
     * Initiate shutdown sequence
     *
     * Called when shouldExit becomes true.
     * Closes the browser entrance first and prepares all servers for shutdown. Browsers
     * themselves close last, after the workers have left ({@see releaseBrowsersOnceWorkersLeft()}).
     *
     * Every step of the departure stands on its own: it runs once, nothing re-enters this
     * method afterwards, and a step that refuses must not take the remaining ones with it.
     */
    private function initiateShutdown(): void
    {
        $this->detachReadinessEventLoop();
        $this->detachCronEventLoop();
        // Planned graceful-leave: fire the broad work-stop directive locally so the
        // project can persist and stop its in-flight work before the node departs the
        // cluster. The peer transport announces the departure with a NodeLeaving frame
        // in its own prepareShutdown(). Gated on cluster mode so a standalone daemon is
        // unchanged. Distinct from onLostLeadership: a leaving follower loses no
        // leadership yet must still halt business work. The hook is a project's own code
        // and it is invited to persist, so it is contained: a throw from it would leave
        // every server below without its prepareShutdown, and the cluster without the
        // announcement that PeerServer sends from there.
        if ($this->clusterEnabled()) {
            try {
                $this->onClusterWorkStop();
            } catch (Throwable $failure) {
                $this->logException(sprintf(
                    'Work-stop directive failed on the way out: %s - %s',
                    get_class($failure),
                    $failure->getMessage()
                ));
            }
        }

        try {
            $this->closeBrowserEntrance();
        } catch (Throwable $failure) {
            $this->logException(sprintf(
                'Closing the browser entrance failed on the way out: %s - %s',
                get_class($failure),
                $failure->getMessage()
            ));
        }

        // Tell all servers to prepare for shutdown. Each on its own, because the point of
        // the step is that every server gets to close its clients: letting the first one
        // that refuses end the loop would take that chance from the ones behind it, and
        // the failure of a server on its way out changes nothing about the departure.
        foreach ($this->servers as $server) {
            try {
                $server->prepareShutdown();
            } catch (Throwable $failure) {
                $this->logException(sprintf(
                    'Server %s failed to prepare for shutdown: %s - %s',
                    $server->getServerName(),
                    get_class($failure),
                    $failure->getMessage()
                ));
            }
        }
        $this->signalDispatcher?->beginShutdown();
    }

    /**
     * Stop admitting browsers on a departing node.
     *
     * A tab dropped elsewhere reconnects within a second; accepting it here would read it
     * again and hold departure to the timeout. Detach the listening socket before closing it,
     * in the same order as {@see ClientSocketDetacher}.
     */
    private function closeBrowserEntrance(): void
    {
        $server = $this->findWebSocketServer();
        if ($server === null || !$server->isRunning()) {
            return;
        }

        $socket = $server->getSocket();
        if ($socket !== null) {
            $this->eventLoop->unregister($socket);
        }

        $server->stop();
    }

    /**
     * Release browsers after workers exit and their connections close.
     *
     * The release follows dispatch, so the workers' stop-hook deliveries reach local
     * browsers before their sockets close (HIL-1136 sends them; HIL-1207 delivers them).
     */
    private function releaseBrowsersOnceWorkersLeft(): void
    {
        if ($this->shutdownStartTime === null || $this->browsersReleased) {
            return;
        }

        $workerServer = $this->findWorkerServer();
        if ($workerServer !== null && !$workerServer->isReadyToShutdown()) {
            return;
        }
        if (!($this->signalDispatcher?->isBrowserPrefixComplete() ?? false)) {
            return;
        }

        $webSocketServer = $this->findWebSocketServer();
        $this->browsersReleased = true;
        if ($webSocketServer === null) {
            return;
        }

        Logger::info(sprintf(
            'Workers gone; closing %d browser connection(s) once what they were sent is written',
            count($webSocketServer->getClients())
        ));
        $webSocketServer->closeClientsOnceWritten();
    }

    /**
     * Register server
     *
     * @param ServerInterface $server Server instance
     * @throws HilosException When upload activation cannot resolve its node or bind a registered worker
     * @throws RandomException When entropy for the master ledger incarnation is unavailable
     */
    public function registerServer(ServerInterface $server): void
    {
        if ($this->nativeOwnersRetired) {
            throw new EventLoopException('A terminal master cannot register another server.');
        }
        $this->servers[] = $server;

        // Every server, whatever it is: a failure this one contains is a failure the
        // project is entitled to hear about, and handing the seam out by type would
        // leave a server outside the hierarchy silently unable to report one.
        $server->setContainedFailureSink($this);

        // Every server for the same reason: this is the only place a server's client
        // sockets reach the master's watch, so a server handed the seam by type would be
        // the one closing watched sockets without telling anyone - and a watch nobody
        // takes off holds the dead client until the master goes down.
        $server->setClientSocketDetacher($this);
        $server->setClientSocketAttacher(fn(ClientInterface $client) => $this->registerClientSocket($server, $client));

        if ($server instanceof WorkerServer) {
            $server->registerProtectedModeSourceBinding($this->protectedModeSourceBinding);
            foreach ($server->clientCandidates() as $slot => $worker) {
                if ($worker instanceof WorkerClient) {
                    $this->watchWorkerReplicaFreezePreparations($server, $slot, $worker);
                }
            }
        }
        if ($server instanceof PeerServer) {
            $server->setPeerRefusalFactory($this->preparePeerRefusal(...));
            $server->setPlacementDuty($this->agentRestarts->runPeerPlacementDuty(...));
        }
        if ($server instanceof WorkerServer || $server instanceof PeerServer) {
            $server->setRtSyncStreamWake($this->wakeRtSyncStream(...));
            $server->setRtSyncStreamHold($this->markRtSyncStreamHold(...));
        }
        if ($server instanceof WorkerServer || $server instanceof WebSocketServer) {
            $this->deliverySettings ??= new DeliverySettingsMirror();
            if ($server instanceof WorkerServer) {
                $server->setDeliverySettingsSink($this->deliverySettings);
            } else {
                $server->setDeliverySettingsMirror($this->deliverySettings);
            }
        }

        if (Hilos::hasFeature(HilosFeature::UPLOADS)
            && ($server instanceof WorkerServer || $server instanceof PeerServer || $server instanceof WebSocketServer)) {
            $this->uploadMemory ??= new UploadMemoryMaster(sprintf(
                '%s:%d:%s',
                Hilos::$cluster?->localNodeId()
                    ?? (Hilos::$env[EnvConstants::CLUSTER_NODE_ID]->string() ?: StateHilosClusterNode::STANDALONE_NODE_ID),
                getmypid(),
                RandomHelper::secureHex(self::UPLOAD_MASTER_ID_BYTES),
            ));
            $this->uploadMemory->bindOwnerRoster($this->agentManagerDaemon);
            if ($server instanceof WorkerServer || $server instanceof WebSocketServer) {
                $server->setUploadMemoryPoolSink($this->uploadMemory);
            } elseif ($server instanceof PeerServer) {
                $server->setUploadMemoryMaster($this->uploadMemory);
            }
        }

        // The command channel needs the master to force-close a WebSocket connection for the
        // test-only drop command; wire this manager in as the dropper so the handler stays
        // decoupled from the concrete manager.
        if ($server instanceof CommandServer) {
            $server->setConnectionDropper($this);
            $server->setProtectedModeSnapshotSource($this);
            // And the seam that says a caller stopped waiting: a command held for an agent that
            // is still starting waits on a fact rather than a clock (HIL-1040), and "nobody is
            // listening any more" is one of those facts that only the channel can observe.
            $server->setAbandonedCommandSink($this);
            // And the seam behind daemon:status: uptime, memory and the worker counts are the
            // master's own, so the command branch reads them here instead of asking an agent
            // that in a cluster may be answering from another node entirely.
            $server->setDaemonStatusSource($this);
            $server->setTestOrmForgetDoor($this);
            $server->setDaemonNodeReportTestDoor($this);
            $server->setCronFireTestDoor($this);
            $server->setAccountOperationProbeTestDoor($this);
            $server->setAgentRestartDoor($this);
            $server->setUploadMemoryTestDoor($this);
            // And the test-only door to the sockets' liveness: the sockets and their clocks are
            // the master's alone, so the command branch brings a moment to now through here.
            $server->setConnectionLivenessTestDoor($this);
        }

        // The HTTP server parks a request for an agent the way the command channel parks a
        // command, and a browser that leaves has to reach a frame held for a starting agent
        // through the same seam (HIL-1040).
        if ($server instanceof HttpServer) {
            $server->setAbandonedCommandSink($this);
        }

        // The same seam, for the same reason, one layer down: a handshake that trades a
        // rotation ticket has to drop the other connections of the session it just moved
        // (HIL-582), and the client that serves that handshake reaches them through here.
        if ($server instanceof WebSocketServer) {
            $server->setConnectionDropper($this);
            $server->setDeliveryCleanup($this->deliveryCleanup());
            // And the seam that lets a verifier in: the pass is decided on the 101, but the
            // freeze row it is decided against is the daemon's to write.
            $server->setProtectedModeAdmissionRecorder($this);
        }

        // The same shape once more, for the server that starts agents: an agent coming up has
        // to be told which sockets are still on the wire (HIL-664), and only the master knows.
        if ($server instanceof WorkerServer) {
            $server->setDeliveryCleanup($this->signalDispatcher()->workerDeliveryCleanup());
            $server->setAgentSignalHolds($this->agentSignalHolds());
            $server->setLiveConnectionRoster($this);
            $server->setTestOrmForgetDoor($this);
            $server->setCronFireTestDoor($this);
            $server->setAccountOperationProbeTestDoor($this);
            $server->setDaemonNodeReportTestDoor($this);
            $server->setPageAgentRestartDoor($this);
            $server->setUndeliveredActionFactory($this->prepareUndeliveredAction(...));
            $server->setAgentSignalOutcomeSink(function (
                DeliveryOutcome $outcome, ?DeliveryRefusal $refusal, string $address, string $name,
                ?string $sender, ?LocalAgentSignalSend $send, ?SignalDTO $signal,
            ): void {
                $this->answerSender($outcome, $refusal, $address, $name, $sender, $send, $signal,
                    frozen: $signal !== null && $refusal?->reason === DeliveryRefusalReason::StartRefused,
                    actionNotDelivered: $signal !== null && $outcome === DeliveryOutcome::NotDelivered);
            });
        }
    }

    /**
     * Takes a failure a guard contained and hands it to the project.
     *
     * The card arrives from wherever the failure was caught - a server's tick, the read
     * callback, the accept handler, the loop itself - and this is the one place all of
     * them meet, so a project overrides one hook and not four.
     *
     * The hook runs under a guard of its own, because it is the project's code and can
     * fail like any other; unguarded, its failure would end the very iteration this
     * machinery exists to survive. That failure is written as the hook's own and the
     * hook is not called again with it: a hook that fails while answering a failure
     * would answer its way into a loop.
     *
     * @param ContainedFailure $failure Failure, the unit it belongs to and where it happened
     */
    public function reportContainedFailure(ContainedFailure $failure): void
    {
        try {
            $this->onContainedFailure($failure);
        } catch (Throwable $hookFailure) {
            $this->logException(sprintf(
                self::HOOK_FAILURE_FORMAT,
                get_class($hookFailure),
                basename($hookFailure->getFile()),
                $hookFailure->getLine(),
                $hookFailure->getMessage()
            ));
        }
    }

    /**
     * Takes the agents a dead worker was hosting, on the way to the project ({@see AgentLossSink}).
     *
     * Guarded like {@see reportContainedFailure()} above and for the same reason: a project
     * answering a lost worker must not be able to take the master down with it, least of all
     * while the node is already a worker short.
     *
     * The sink first re-arms the leader's bootstrap start (HIL-502), then answers whoever was
     * waiting, then tells the project. The frames held for those agents are answered before the
     * project hears anything: the hold for a start under way has no deadline behind it, and this
     * death is the end of the wait (HIL-1040). Before the project also so a project hook that
     * raises cannot leave an asker waiting forever - the guard below contains the hook, not what
     * the node owes the people who asked. The agent answering somebody on their behalf is told
     * next, for the same reason (HIL-1044).
     *
     * @param int $workerIndex Index of the worker that died
     * @param bool $isMonopolistic True when that worker was monopolistic
     * @param list<string> $agentIds Ids of the agents it was hosting, in roster order
     * @throws InvalidArgumentException When a refusal answering a page or a command cannot be named
     * @throws InvalidFormatException When the tracked delivery has an invalid completion address
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    public function reportAgentsLostWithWorker(int $workerIndex, bool $isMonopolistic, array $agentIds): void
    {
        $this->wakeReadiness();
        $this->rearmSingletonStart();
        foreach ($agentIds as $agentId) {
            $this->policyDeclarations->noteChanged($agentId);
        }
        $recovery = $this->pendingPageIndex()->recoveryCandidates($agentIds);
        $stopReturnsThrough = $this->pendingPageIndex()->sourceWatermark();
        $stopRouter = Hilos::$sr;
        $stopRegistrationThrough = $stopRouter?->pageSubscriptionWatermark();
        $watermark = $this->agentSignalHolds()->captureWorkerLoss($agentIds);
        $restartLosses = array_map($this->agentRestarts->captureAgentLoss(...), $agentIds);
        $this->queueSignalEffectInDispatch(function (SignalDispatch $dispatch) use (
            $workerIndex, $isMonopolistic, $agentIds, $recovery, $watermark, $restartLosses, $stopRouter, $stopRegistrationThrough,
            $stopReturnsThrough,
        ): Generator {
            yield;
            foreach ($restartLosses as $restartLoss) {
                $restartLoss();
                yield;
            }
            yield from $this->walkPendingPageRecovery(
                $dispatch, $recovery, stopRouter: $stopRouter, stopRegistrationThrough: $stopRegistrationThrough,
                stopReturnsThrough: $stopReturnsThrough, stoppedAgents: $agentIds,
            );
            foreach ($agentIds as $agentId) {
                yield from $this->refuseHeldSignalCandidates($dispatch, $this->agentSignalHolds()->agentCandidates($agentId, $watermark),
                    " the worker running agent {$agentId} went down before its start was reported", self::COMMAND_WORKER_LOST_MESSAGE,
                    new DeliveryRefusal(DeliveryRefusalReason::StartRefused));
            }
            yield from $this->agentsGoneAnnouncement($agentIds, AgentsGoneSignalData::REASON_WORKER_DIED);
            try {
                $this->onAgentsLostWithWorker($workerIndex, $isMonopolistic, $agentIds);
            } catch (Throwable $hookFailure) {
                $this->logException(sprintf(
                    self::HOOK_FAILURE_FORMAT,
                    get_class($hookFailure),
                    basename($hookFailure->getFile()),
                    $hookFailure->getLine(),
                    $hookFailure->getMessage()
                ));
            }
        }, null, workerLifecycle: true);
    }

    /**
     * Lets go of the frames held for an agent whose start was just reported ({@see AgentStartSink}).
     *
     * Only moved, not delivered: the report arrives on a worker's link in the socket phase of the
     * loop, and the frames go out at the head of the next drain ({@see drainSignals()}),
     * ahead of anything queued behind them - which is what keeps them in the order they were sent.
     * A placement this node accepted while the agent waited for a worker is answered started from
     * the same fact.
     *
     * @param string $agentId Id of the agent that started, in the `type` or `type:index` form
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws EventLoopException When the next restart caller deadline cannot be armed or canceled
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    public function onAgentStarted(string $agentId): void
    {
        $this->onAgentStartedInDispatch(null, $agentId);
    }

    /**
     * @param ?SignalDispatch $origin Immediate causal operation; null is an independent report
     * @param string $agentId Id of the agent that started, in the `type` or `type:index` form
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws EventLoopException When the next restart caller deadline cannot be armed or canceled
     */
    private function onAgentStartedInDispatch(?SignalDispatch $origin, string $agentId): void
    {
        $this->wakeReadiness();
        $this->policyDeclarations->noteChanged($agentId);
        $this->agentRestarts->onAgentStarted($agentId);
        $this->recoverRefusedPageHandoffs($this->pendingPageIndex()->handoffCandidates($agentId), $origin);
        if ($agentId === HilosAgentType::HILOS_DAEMON_NODE) {
            $this->forceDaemonNodeFrames();
        }
        if (!$this->agentSignalHolds()->hasAgentCandidates($agentId)) {
            return;
        }
        $candidates = $this->agentSignalHolds()->agentCandidates($agentId);
        $this->queueSignalEffectInDispatch(function (SignalDispatch $dispatch) use ($candidates): Generator {
            yield;
            yield from $this->releaseAgentSignalCandidates($dispatch, $candidates);
        }, $origin, workerLifecycle: true);
    }

    /**
     * Lets go of the frames held for an agent that was stopped before its start was reported
     * ({@see AgentStartSink}).
     *
     * Tracked browser attempts are canceled and asked to subscribe again. Other held frames go
     * out at the head of the next drain ({@see drainSignals()}), through the ordinary
     * door - the agent running elsewhere is forwarded to, the agent here is started again, no
     * address asks for a placement. The freeze, a placement revoke and a lost singleton host
     * all stop through the same call. Test node-report waits are refused immediately instead.
     *
     * @param string $agentId Id of the agent that stopped, in the `type` or `type:index` form
     * @throws InvalidFormatException When the recovery page or params are malformed
     * @throws EventLoopException When the next node-report deadline cannot be armed or canceled
     */
    public function onAgentStopped(string $agentId): void
    {
        $this->onAgentStoppedInDispatch(null, $agentId);
    }

    /**
     * @param ?SignalDispatch $origin Immediate causal operation; null is an independent report
     * @param string $agentId Id of the agent that stopped, in the `type` or `type:index` form
     * @throws InvalidFormatException When the recovery page or params are malformed
     * @throws EventLoopException When the next node-report deadline cannot be armed or canceled
     */
    private function onAgentStoppedInDispatch(?SignalDispatch $origin, string $agentId): void
    {
        if ($agentId === HilosAgentType::HILOS_DAEMON_NODE) {
            $this->daemonNodeReportTestRequests->agentStopped();
        }
        $this->wakeReadiness();
        $this->policyDeclarations->noteChanged($agentId);
        $recovery = $this->pendingPageIndex()->recoveryCandidates([$agentId]);
        $stopReturnsThrough = $this->pendingPageIndex()->sourceWatermark();
        $stopRouter = Hilos::$sr;
        $stopRegistrationThrough = $stopRouter?->pageSubscriptionWatermark();
        $candidates = $this->agentSignalHolds()->agentCandidates($agentId);
        $this->queueSignalEffectInDispatch(function (SignalDispatch $dispatch) use (
            $agentId, $recovery, $candidates, $stopRouter, $stopRegistrationThrough, $stopReturnsThrough,
        ): Generator {
            yield from $this->walkPendingPageRecovery(
                $dispatch, $recovery, preservePlacementRecovery: true, stopRouter: $stopRouter,
                stopRegistrationThrough: $stopRegistrationThrough, stopReturnsThrough: $stopReturnsThrough, stoppedAgents: [$agentId],
            );
            yield from $this->releaseAgentSignalCandidates($dispatch, $candidates);
        }, $origin, workerLifecycle: true);
    }

    /**
     * @param SignalDispatch $dispatch Start or stop effect that accepted the cohort
     * @param Generator<int, int> $candidates Original identities through the report's watermark
     * @return Generator<int, void> One release per visit, including a failed physical settlement
     * @throws Throwable First release failure after the remaining identities have had their turn
     */
    private function releaseAgentSignalCandidates(SignalDispatch $dispatch, Generator $candidates): Generator
    {
        $failure = null;
        foreach ($candidates as $holdId) {
            try {
                $this->agentSignalHolds()->release($holdId, $dispatch);
            } catch (Throwable $releaseFailure) {
                $failure ??= $releaseFailure;
            }
            yield;
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Answers the frames held for an agent whose start the worker reports as not finished ({@see AgentStartSink}).
     *
     * At once rather than waiting for a later fact: the report is the answer, and nothing is
     * coming up behind it - the roster has already forgotten the agent, so the next frame starts
     * it again from scratch. The words are the ones a start refused on this node is answered with
     * (HIL-999), because that is the true thing to say: the agent belongs here and did not come
     * up. A page gets its subscription error, an operator the refusal naming the command, a push
     * this line and nothing else. A placement this node accepted while the agent waited for a
     * worker is answered failed from the same fact, with this reason.
     *
     * @param string $agentId Id of the agent whose start failed, in the `type` or `type:index` form
     * @param string $reason Why the start did not finish, as the failure said it
     * @throws InvalidArgumentException When a refusal answering a page or a command cannot be named
     * @throws InvalidFormatException When the tracked delivery has an invalid completion address
     * @throws EventLoopException When the next restart caller deadline cannot be armed or canceled
     */
    public function onAgentStartFailed(string $agentId, string $reason, ?PlacementRecovery $recovery = null): void
    {
        $this->onAgentStartFailedInDispatch(null, $agentId, $reason, $recovery);
    }

    /**
     * @param ?SignalDispatch $origin Immediate causal operation; null is an independent report
     * @param string $agentId Id of the agent whose start failed, in the `type` or `type:index` form
     * @param string $reason Why the start did not finish, as the failure said it
     * @param ?PlacementRecovery $recovery Live recovery that survives this notification
     * @throws InvalidArgumentException When a refusal answering a page or a command cannot be named
     * @throws InvalidFormatException When the tracked delivery has an invalid completion address
     * @throws EventLoopException When the next restart caller deadline cannot be armed or canceled
     */
    private function onAgentStartFailedInDispatch(
        ?SignalDispatch $origin,
        string $agentId,
        string $reason,
        ?PlacementRecovery $recovery,
    ): void {
        $this->wakeReadiness();
        $this->policyDeclarations->noteChanged($agentId);
        $this->agentRestarts->onAgentStartFailed($agentId, $reason);
        $candidates = $this->agentSignalHolds()->agentCandidates($agentId);
        $this->queueSignalEffectInDispatch(function (SignalDispatch $dispatch) use ($agentId, $reason, $candidates, $recovery): Generator {
            yield from $this->refuseHeldSignalCandidates($dispatch, $candidates,
                " the start of agent {$agentId} failed - {$reason}", self::COMMAND_START_REFUSED_MESSAGE,
                new DeliveryRefusal(DeliveryRefusalReason::StartRefused),
                preservePlacementRecovery: true, recovery: $recovery);
            yield from $this->agentsGoneAnnouncement([$agentId], AgentsGoneSignalData::REASON_START_FAILED);
        }, $origin, workerLifecycle: true);
    }

    /**
     * Answers every frame held for an agent the leader could not place ({@see PlacementVerdictSink}).
     *
     * The negative half of a placement verdict: the placement owner's local cue releases a
     * positive address through bounded discovery. A not-placed verdict has
     * nowhere to send the frame, and whoever is waiting is answered in the same words a dropped
     * frame used to get when its clock ran out - a page with its subscription error and an operator
     * with the refusal naming the command. An agent's worker gets the reason for a local push. The line
     * names the verdict's state and reason, because those are what the leader actually said
     * (HIL-1041).
     *
     * @param string $agentType Agent type that was not placed
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param string $reason Why the agent was not placed, including the record state
     * @param ?PlacementRecovery $recovery Live recovery that survives this notification
     * @param ?Closure(): bool $current Whether the admitted placement decision can still take effect
     * @throws InvalidArgumentException When a refusal answering a page or a command cannot be named
     * @throws InvalidFormatException When the tracked delivery has an invalid completion address
     */
    public function onAgentNotPlaced(
        string $agentType,
        ?string $agentIndex,
        string $reason,
        ?PlacementRecovery $recovery = null,
        ?Closure $current = null,
    ): void
    {
        $this->onAgentNotPlacedInDispatch(null, $agentType, $agentIndex, $reason, $recovery, $current);
    }

    /**
     * @param ?SignalDispatch $origin Immediate causal operation; null is an independent report
     * @param string $agentType Agent type that was not placed
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param string $reason Why the agent was not placed, including the record state
     * @param ?PlacementRecovery $recovery Live recovery that survives this notification
     * @param ?Closure(): bool $current Whether the admitted verdict still applies
     * @throws InvalidArgumentException When a refusal answering a page or a command cannot be named
     * @throws InvalidFormatException When the tracked delivery has an invalid completion address
     */
    private function onAgentNotPlacedInDispatch(
        ?SignalDispatch $origin,
        string $agentType,
        ?string $agentIndex,
        string $reason,
        ?PlacementRecovery $recovery,
        ?Closure $current,
    ): void {
        $agentId = $this->agentManagerDaemon->buildAgentId($agentType, $agentIndex);
        $signalCurrent = null;
        if ($current !== null && ($placement = Hilos::$cluster?->placement()) !== null) {
            // A peer admission can receive its answer before the first dispatch on this placement binding.
            $this->bindParkedSignalOwners();
            $signalCurrent = $placement->signalRecoveryVerdict($current);
            $basis = $current;
            $owner = WeakReference::create($placement);
            $current = static function () use ($basis, $owner, $agentId): bool {
                $placement = $owner->get();
                $order = $placement?->localPlacementId($agentId);
                return $basis() && ($order === null || !$placement->isLocalPlacementCurrent($agentId, $order));
            };
        }
        $ipcCurrent = $signalCurrent ?? $current;
        if ($ipcCurrent === null || $ipcCurrent()) {
            $this->findWorkerServer()?->refuseAgentRecovery($agentId, $ipcCurrent, $origin);
        }
        $candidates = $this->signalDispatcher()->placementRefusalCandidates($agentId, $current, $signalCurrent, $coverage);
        $this->queueSignalEffectInDispatch(function (SignalDispatch $dispatch) use (
            $agentId, $reason, $candidates, $recovery, $current, $signalCurrent, $coverage,
        ): Generator {
            yield from $this->refuseHeldSignalCandidates($dispatch, $candidates,
                " agent {$agentId} was not placed - {$reason}", self::COMMAND_UNPLACED_MESSAGE,
                new DeliveryRefusal(DeliveryRefusalReason::NoAgent),
                preservePlacementRecovery: true, recovery: $recovery, current: $current, signalCurrent: $signalCurrent, coverage: $coverage);
            yield from $this->agentsGoneAnnouncement([$agentId], AgentsGoneSignalData::REASON_NOT_PLACED, $current);
        }, $origin, workerLifecycle: true);
    }

    /**
     * @param ?SignalDispatch $origin Synchronous operation whose notifications inherit its debt, absent for independent discovery
     * @return SignalLifecycleSink Per-call ports, never registered or retained by a waiter
     */
    private function signalLifecycleSink(?SignalDispatch $origin): SignalLifecycleSink
    {
        $owner = WeakReference::create($this);
        return new SignalLifecycleSink(
            static fn(string $id) => $owner->get()?->onAgentStartedInDispatch($origin, $id),
            static fn(string $id) => $owner->get()?->onAgentStoppedInDispatch($origin, $id),
            static fn(string $id, string $reason, ?PlacementRecovery $recovery) =>
                $owner->get()?->onAgentStartFailedInDispatch($origin, $id, $reason, $recovery),
            static fn(string $type, ?string $index, string $reason, ?PlacementRecovery $recovery, ?Closure $current) =>
                $owner->get()?->onAgentNotPlacedInDispatch($origin, $type, $index, $reason, $recovery, $current),
            $origin,
        );
    }

    /**
     * Tells each singleton that declared a loss channel which agents are
     * gone and why (HIL-1044).
     *
     * The three places that call this used to end in a log line, and the agents answering somebody
     * on the lost agents' behalf - a sign-in a browser is waiting on - learned nothing and waited on
     * a clock. The frame says only who and why; what went through them is the receiver's to know.
     *
     * Two cases send nothing. Nobody declares the name: then nobody is waiting on it either. The
     * declaring agent is itself among the gone: a frame about its own death would start the very
     * agent whose start just failed, and again on every failure after - the argument HIL-1040 made
     * against redelivering to a failing start. Its own successor learns the same fact by starting.
     *
     * @param list<string> $agentIds Ids of the agents that are gone
     * @param string $reason One of the {@see AgentsGoneSignalData} REASON_* constants
     * @param ?Closure(): bool $current Whether the original placement decision still applies
     * @return Generator<int, void> Bounded exclusion and an independent announcement per declared channel
     * @throws InvalidArgumentException When the frame cannot be named
     */
    private function agentsGoneAnnouncement(array $agentIds, string $reason, ?Closure $current = null): Generator
    {
        yield;
        foreach ([HilosSignalConstants::HILOS_AGENTS_GONE, HilosSignalConstants::HILOS_OAUTH_AGENTS_GONE] as $signalName) {
            if ($current !== null && !$current()) {
                return;
            }
            $recipientType = Hilos::appClass()::getAgentSignalRoutes()[$signalName] ?? null;
            if ($recipientType === null || $agentIds === []) {
                continue;
            }
            foreach ($agentIds as $agentId) {
                if (AgentId::fromId($agentId)->type === $recipientType) {
                    continue 2;
                }
                yield;
            }

            if ($current !== null && !$current()) {
                return;
            }
            $source = new SignalSource(SignalSource::DAEMON);
            $type = new SignalType(SignalTypeConstants::AGENT_SIGNAL);
            $name = new SignalName($signalName);
            $data = new AgentSignalData(data: new AgentsGoneSignalData($agentIds, $reason));
            if ($current === null) {
                Hilos::$sr?->queueSignal($source, $type, $name, $data);
            } else {
                Hilos::$sr?->queueGuardedSignal($source, $type, $name, $data, $current);
            }
        }
    }

    /**
     * Drops what was held for a command request whose caller stopped waiting ({@see AbandonedCommandSink}).
     *
     * The fourth way a hold ends, and the only one that owes nobody a word: the page's twin is the
     * connection close above, which drops a held subscribe for the same reason (HIL-1040). Until
     * this seam existed the command could not outlive its caller, because the hold ran out first;
     * now that it waits on a fact, the caller leaving has to be one of the facts.
     *
     * @param string $correlationId Correlation id nobody is waiting on any more
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @throws EventLoopException When the next command-request deadline cannot be armed or canceled
     */
    public function onCommandAbandoned(string $correlationId, ?SignalDispatch $origin = null): void
    {
        $this->testOrmForgetRequests->abandon($correlationId);
        $this->daemonNodeReportTestRequests->abandon($correlationId);
        $this->cronFireTestRequests->abandon($correlationId);
        $this->accountOperationProbeTestRequests->abandon($correlationId);
        $this->agentRestarts->onCommandAbandoned($correlationId);
        $this->dropParkedCommandSignals($correlationId, $origin);
    }

    /** @inheritDoc */
    public function onAgentCommandAbandoned(string $correlationId, string $attemptId): void
    {
        $this->signalDispatcher()->dropParkedCommandSignals($correlationId, null, $attemptId);
    }

    /**
     * @param CommandRequestDTO $request Held test-only ORM request
     * @throws EventLoopException When the next command-request deadline cannot be armed or canceled
     */
    public function requestOrmForget(CommandRequestDTO $request): void
    {
        $this->testOrmForgetRequests->request($request);
    }

    /**
     * @param WorkerClient $worker Connection that delivered the outcome
     * @param WorkerTestOrmForgottenDTO $ack Parsed acknowledgement
     * @throws EventLoopException When the next command-request deadline cannot be armed or canceled
     */
    public function acceptOrmForgotten(WorkerClient $worker, WorkerTestOrmForgottenDTO $ack): void
    {
        $this->testOrmForgetRequests->accept($worker, $ack);
    }

    /**
     * @param WorkerClient $worker Closed worker connection
     * @throws EventLoopException When the next command-request deadline cannot be armed or canceled
     */
    public function ormForgetWorkerGone(WorkerClient $worker): void
    {
        $this->testOrmForgetRequests->workerGone($worker);
    }

    /**
     * Admits a held ask for this node's Daemon report now, stamped with its epoch arrival.
     *
     * The master frames are forced on admission, and the ask waits for a process roster sent
     * no earlier than that arrival ({@see DaemonNodeReportTestRequests}).
     *
     * @param CommandRequestDTO $request Held test-only request for a node report
     * @throws AgentNotLinkedToWorkerException When an admitted proxy cannot supply its declared worker channel
     * @throws EventLoopException When the next command-request deadline cannot be armed or canceled
     */
    public function requestNodeReport(CommandRequestDTO $request): void
    {
        $this->daemonNodeReportTestRequests->request($request, microtime(true));
    }

    /**
     * @param WorkerClient $worker Original worker channel closing before roster cleanup
     * @throws EventLoopException When the next node-report deadline cannot be armed or canceled
     */
    public function nodeReportWorkerGone(WorkerClient $worker): void
    {
        $this->daemonNodeReportTestRequests->workerGone($worker);
    }

    /**
     * Fires one cron rule once now for a held test ask, by the path its schedule would take.
     *
     * A rule of this daemon (no agent named) fires here and the console is answered at once
     * ({@see fireDaemonCronRuleForTest()}). A rule of an agent is armed by the worker running the
     * agent, which answers after the agent's tick fired it ({@see CronFireTestRequests}).
     *
     * @param CommandRequestDTO $request Held test-only request naming the rule and its owner
     * @throws EventLoopException When the next command-request deadline cannot be armed or canceled
     */
    public function requestCronFire(CommandRequestDTO $request): void
    {
        $agentId = $request->payload[CommandConstants::FIELD_AGENT_ID] ?? null;
        $ruleName = $request->payload[CommandConstants::FIELD_RULE_NAME] ?? null;
        if (!is_string($ruleName) || ($agentId !== null && !is_string($agentId))) {
            $this->findCommandServer()?->deliver(
                $request->correlationId,
                CommandReplyDTO::error($request->correlationId, CronFireTestRequests::INVALID_PAYLOAD),
            );
            return;
        }
        if ($agentId !== null) {
            $this->cronFireTestRequests->request($request, $agentId, $ruleName);
            return;
        }
        $this->findCommandServer()?->deliver(
            $request->correlationId,
            $this->fireDaemonCronRuleForTest($request->correlationId, $ruleName),
        );
    }

    /**
     * @param WorkerClient $worker Connection that delivered the outcome
     * @param WorkerTestCronFiredDTO $ack Parsed acknowledgement
     * @throws EventLoopException When the next command-request deadline cannot be armed or canceled
     */
    public function acceptCronFired(WorkerClient $worker, WorkerTestCronFiredDTO $ack): void
    {
        $this->cronFireTestRequests->accept($worker, $ack);
    }

    /**
     * Routes a test-only pause mutation to the current rule owner without starting or ticking it.
     *
     * @param CommandRequestDTO $request Held pause or cancellation request
     * @throws RandomException When secure pause entropy cannot be obtained
     * @throws InvalidFormatException When a worker request cannot represent the selector
     * @throws EventLoopException When the next command-request deadline cannot be armed or canceled
     */
    public function requestCronSchedule(CommandRequestDTO $request): void
    {
        if (!NonProductionGate::admitted()) {
            $this->findCommandServer()?->deliver($request->correlationId, CommandReplyDTO::error(
                $request->correlationId,
                TestOnlyCommandOnProductionException::message($request->command),
            ));
            return;
        }
        try {
            if ($request->command === CliCommands::CRON_TEST_PAUSE) {
                $operation = CronScheduleTestOperation::Pause;
                $agentId = $request->payload[CommandConstants::FIELD_AGENT_ID] ?? null;
                $ruleName = $request->payload[CommandConstants::FIELD_RULE_NAME] ?? null;
                if (!array_key_exists(CommandConstants::FIELD_AGENT_ID, $request->payload)
                    || ($agentId !== null && (!is_string($agentId) || $agentId === ''))
                    || !is_string($ruleName) || $ruleName === '') {
                    throw new InvalidFormatException('test:cron:pause needs agentId (string or null) and ruleName');
                }
                $pauseId = rtrim(strtr(base64_encode(json_encode(
                    [$agentId, $ruleName, RandomHelper::secureHex(self::CRON_PAUSE_NONCE_BYTES)],
                    JSON_THROW_ON_ERROR,
                )), '+/', '-_'), '=');
            } elseif ($request->command === CliCommands::CRON_TEST_CANCEL_PAUSE) {
                $operation = CronScheduleTestOperation::CancelPause;
                $pauseId = $request->payload[CommandConstants::FIELD_PAUSE_ID] ?? null;
                if (!is_string($pauseId)) {
                    throw new InvalidFormatException('test:cron:cancel-pause needs pauseId (string)');
                }
                [$agentId, $ruleName] = $this->decodeCronPauseId($pauseId);
            } else {
                throw new InvalidFormatException('Unknown cron schedule command');
            }
        } catch (InvalidFormatException|JsonException $failure) {
            $this->findCommandServer()?->deliver(
                $request->correlationId,
                CommandReplyDTO::error($request->correlationId, $failure->getMessage()),
            );
            return;
        }
        if ($agentId !== null) {
            $this->cronFireTestRequests->request(
                $request,
                $agentId,
                $ruleName,
                schedule: new WorkerTestCronScheduleDTO($request->correlationId, $agentId, $ruleName, $operation, $pauseId),
            );
            return;
        }
        $this->findCommandServer()?->deliver(
            $request->correlationId,
            $this->changeDaemonCronScheduleForTest($request->correlationId, $ruleName, $operation, $pauseId),
        );
    }

    /**
     * @param WorkerClient $worker Exact channel delivering the acknowledgement
     * @param WorkerTestCronScheduleResultDTO $ack Immediate mutation outcome
     * @throws EventLoopException When the next command-request deadline cannot be armed or canceled
     */
    public function acceptCronScheduleResult(WorkerClient $worker, WorkerTestCronScheduleResultDTO $ack): void
    {
        $this->cronFireTestRequests->accept($worker, $ack);
    }

    /**
     * @param WorkerClient $worker Closed worker connection
     * @throws EventLoopException When the next command-request deadline cannot be armed or canceled
     */
    public function cronFireWorkerGone(WorkerClient $worker): void
    {
        $this->cronFireTestRequests->workerGone($worker);
    }

    /**
     * @param CommandRequestDTO $request Held local probe request
     * @throws EventLoopException When the original probe deadline cannot be armed or canceled
     */
    public function requestAccountOperationProbe(CommandRequestDTO $request): void
    {
        $this->accountOperationProbeTestRequests->request($request);
    }

    /**
     * @param WorkerClient $worker Original worker connection
     * @param WorkerTestAccountOperationProbedDTO $ack Parsed probe outcome
     * @throws EventLoopException When the next probe deadline cannot be armed or canceled
     */
    public function acceptAccountOperationProbed(WorkerClient $worker, WorkerTestAccountOperationProbedDTO $ack): void
    {
        $this->accountOperationProbeTestRequests->accept($worker, $ack);
    }

    /**
     * @param WorkerClient $worker Original channel that closed
     * @throws EventLoopException When the next probe deadline cannot be armed or canceled
     */
    public function accountOperationProbeWorkerGone(WorkerClient $worker): void
    {
        $this->accountOperationProbeTestRequests->workerGone($worker);
    }

    /**
     * @param CommandRequestDTO $request Held operator request for an agent restart
     * @throws EventLoopException When the next restart caller deadline cannot be armed or canceled
     */
    public function requestAgentRestart(CommandRequestDTO $request): void
    {
        $this->agentRestarts->request($request);
    }

    /**
     * @param DaemonAgentRestartRequestSignalData $request Admitted page request with a server-owned return address
     * @throws EnvException When the local cluster configuration cannot be read
     * @throws ClusterConfigurationException When this master's node identity is invalid
     * @throws ClusterDisabledException When an enabled cluster refuses its identity
     * @throws EventLoopException When the next restart caller deadline cannot be armed or canceled
     */
    public function requestPageAgentRestart(DaemonAgentRestartRequestSignalData $request): void
    {
        $this->pageAgentRestarts->request($request);
    }

    /**
     * @param PeerAgentRestartDTO $frame Authenticated peer restart request
     * @param ?Closure(): bool $returnRoute Whether the original remote session still holds the reply route
     * @throws EventLoopException When the next restart caller deadline cannot be armed or canceled
     */
    public function requestPeerAgentRestart(PeerAgentRestartDTO $frame, ?Closure $returnRoute = null): void
    {
        $this->agentRestarts->fromPeer($frame, $returnRoute);
    }

    /**
     * @param string $agentId Address whose retry deadline could not be registered
     * @param Generator<int, int> $candidates Original hold IDs when the retry registration failed
     * @param Closure(int): bool $eligible Whether the individual wait still needs placement
     * @param Closure(): bool $unarmed Whether the same failed registration owns settlement
     */
    public function refuseUnarmedPlacementSignals(string $agentId, Generator $candidates, Closure $eligible, Closure $unarmed): void
    {
        $coverage = $this->signalDispatcher()->placementRefusalCheck($agentId);
        $this->queueSignalEffectInDispatch(function (SignalDispatch $dispatch) use (
            $agentId, $candidates, $eligible, $unarmed, $coverage,
        ): Generator {
            foreach ($candidates as $id) {
                if (!$unarmed()) {
                    return;
                }
                $current = fn (): bool => $eligible($id) && $this->agentSignalHolds()->get($id)?->parked?->peerReply === null;
                if ($id !== null && $current()) {
                    $refusal = $this->refuseHeldSignalCandidates($dispatch, [$id],
                        " placement retry for agent {$agentId} could not be scheduled", self::COMMAND_UNPLACED_MESSAGE,
                        new DeliveryRefusal(DeliveryRefusalReason::NoAgent), current: $current, settlingPause: $unarmed, coverage: $coverage);
                    foreach ($refusal as $_) {
                        yield;
                        if (!$unarmed()) {
                            return;
                        }
                    }
                }
                yield;
            }
        }, null, workerLifecycle: true);
    }

    /**
     * A refusal keeps the payload in the existing indexed hold until its answer is queued.
     * Across physical lookup yields only scalar identities survive, so cancellation can free
     * the original payload without waiting for this cursor to resume.
     *
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param iterable<int, ?int> $candidates Original finite held cohort
     * @param string $diagnostic Existing diagnostic suffix after the signal name
     * @param string $commandReason Existing command/HTTP refusal text
     * @param DeliveryRefusal $refusal Terminal reason for the original sender
     * @param bool $preservePlacementRecovery Whether existing replay obligations can outlast this refusal
     * @param ?PlacementRecovery $recovery Live replay obligation that outlasts this refusal
     * @param ?Closure(): bool $current Whether the admitted verdict still applies
     * @param ?Closure(): bool $signalCurrent Exact recovery verdict for held agent signals
     * @param ?Closure(): bool $settlingPause Exact failed registration already servicing this settlement
     * @param ?PlacementRefusalCheck $coverage Earlier accepted receipts to recheck after resolving a predecessor or client
     * @return Generator<int, void> Bounded visits, client lookups and once-only refusals
     * @throws InvalidArgumentException When a refusal cannot be named
     * @throws InvalidFormatException When a page completion address is malformed
     * @throws Throwable When an existing hold cannot be updated or settled
     */
    private function refuseHeldSignalCandidates(
        SignalDispatch $dispatch,
        iterable $candidates,
        string $diagnostic,
        string $commandReason,
        DeliveryRefusal $refusal,
        bool $preservePlacementRecovery = false,
        ?PlacementRecovery $recovery = null,
        ?Closure $current = null,
        ?Closure $signalCurrent = null,
        ?Closure $settlingPause = null,
        ?PlacementRefusalCheck $coverage = null,
    ): Generator {
        yield;
        foreach ($candidates as $holdId) {
            if ($holdId === null) {
                yield;
                continue;
            }
            $decision = $this->agentSignalHolds()->get($holdId)?->presence->direct;
            if ($decision !== null) {
                yield from $decision->resolve();
            }
            if ($coverage !== null && !(yield from $coverage->permits($holdId))) {
                yield;
                continue;
            }
            if ($decision !== null) {
                if ($settlingPause !== null && !$current()) {
                    return;
                }
                if ($decision->held === false) {
                    $this->agentSignalHolds()->settle($holdId, $settlingPause);
                    yield;
                    continue;
                }
            }
            $hold = $this->agentSignalHolds()->get($holdId);
            $guard = $current;
            if ($signalCurrent !== null && $hold?->getSignal()?->signalType->getType() === SignalTypeConstants::AGENT_SIGNAL) {
                $guard = $signalCurrent;
            }
            $permitted = $guard === null || $guard();
            if (!$permitted && $signalCurrent === null) {
                return;
            }
            if ($hold === null || !$permitted) {
                unset($hold);
                yield;
                continue;
            }
            if ($this->agentSignalHolds()->isCanceled($hold)) {
                $this->signalDispatcher()->settleEffectHold($dispatch, $hold, unarmed: $settlingPause);
                unset($hold);
                yield;
                continue;
            }
            if ($preservePlacementRecovery && $this->retainHeldPlacementRecovery($hold, $recovery) !== null) {
                unset($hold);
                yield;
                continue;
            }
            $acceptKey = $hold->acceptKey;
            unset($hold);
            yield from $this->resolveSignalEffectClient($dispatch, $acceptKey);
            if ($coverage !== null && !(yield from $coverage->permits($holdId))) {
                yield;
                continue;
            }
            if ($guard !== null && !$guard()) {
                if ($signalCurrent === null) {
                    return;
                }
                yield;
                continue;
            }
            $hold = $this->agentSignalHolds()->get($holdId);
            if ($hold !== null && $this->agentSignalHolds()->isCanceled($hold)) {
                $this->signalDispatcher()->settleEffectHold($dispatch, $hold, unarmed: $settlingPause);
                $signal = null;
            } else {
                $preserved = $hold !== null && $preservePlacementRecovery && $this->retainHeldPlacementRecovery($hold, $recovery) !== null;
                $signal = $preserved ? null : $hold?->getSignal();
            }
            $parked = $hold?->parked ?? $hold?->dispatch?->release;
            $localOnly = $parked?->localOnly ?? true;
            $peerReply = $parked?->peerReply;
            if ($signal !== null) {
                $addressee = $hold->agentId;
                $this->signalDispatcher()->settleEffectHold($dispatch, $hold, function () use (
                    $signal, $addressee, $localOnly, $refusal, $commandReason, $peerReply, $diagnostic,
                ): void {
                    if ($peerReply === null && SignalDelivery::of($signal) === SignalDelivery::Confirmed) {
                        Logger::warning("Signal {$signal->signalType->getType()}/{$signal->signalName->getName()} dropped:"
                            . " {$refusal->reason->value}" . $diagnostic);
                    }
                    $this->refuseSignalSender($signal, $addressee, $localOnly, $refusal, $commandReason, $peerReply);
                }, $settlingPause, settleBeforeRefusal: $signal->data instanceof WebSocketActionSignalDTO);
            }
            unset($parked, $hold, $signal, $peerReply);
            yield;
        }
    }

    /**
     * @param AgentSignalHold $hold Original candidate, including its released lifetime
     * @param ?PlacementRecovery $recovery Live obligation captured before the refusal
     * @return ?PlacementRecovery Replay this original candidate will continue to wait for
     * @throws Throwable When updating the existing hold fails
     */
    private function retainHeldPlacementRecovery(AgentSignalHold $hold, ?PlacementRecovery $recovery): ?PlacementRecovery
    {
        $parked = $hold->parked ?? $hold->dispatch?->release;
        $recovery = $parked?->recovery ?? $recovery;
        if ($recovery === null || $recovery->canceled || $parked === null || $parked->linkBoundUpload
            || Hilos::$cluster?->placement()?->isPlacementRecoveryCanceled($parked->agentId, $recovery) === true) {
            return null;
        }
        if ($parked->recovery === null) {
            $this->agentSignalHolds()->retainRecovery($hold->id, $recovery);
        }
        return $recovery;
    }

    /**
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param ?string $acceptKey Current held/recovery connection, absent for a command or push
     * @return Generator<int, void> Physical lookup cached only during this lifecycle effect
     */
    private function resolveSignalEffectClient(SignalDispatch $dispatch, ?string $acceptKey): Generator
    {
        $server = $this->findWebSocketServer();
        $dispatch->clientAcceptKey = $acceptKey;
        $dispatch->clientTarget = null;
        $dispatch->clientServer = $server;
        $dispatch->clientResolved = false;
        if ($acceptKey !== null && $server !== null) {
            $dispatch->clientTarget = yield from $this->clientLookup($dispatch, $server, $acceptKey);
            $dispatch->clientResolved = true;
        }
    }

    /**
     * Force-closes the live WebSocket connection whose acceptKey matches, if any.
     *
     * Leaves through the same door as any other departure ({@see ServerInterface::dropClient()}),
     * so the close - which runs the {@see WebSocketClient::onClose()} reconcile - is
     * preceded by the socket coming off the master's watch, and this path cannot drift
     * away from the one the connection would have taken had it died on its own.
     *
     * @param string $acceptKey Daemon-minted identifier of the connection to close
     * @return bool True when a matching live connection was found and closed, false otherwise
     * @throws SocketException When closing the matched connection's socket fails
     * @throws HilosException When the matched connection fails to announce its close
     */
    public function dropWebSocketConnection(string $acceptKey): bool
    {
        foreach ($this->servers as $server) {
            if (!$server instanceof WebSocketServer) {
                continue;
            }

            foreach ($server->getClients() as $client) {
                if (!$client instanceof WebSocketClient || $client->acceptKey !== $acceptKey) {
                    continue;
                }

                $server->dropClient($client);

                return true;
            }
        }

        return false;
    }

    /**
     * Brings one liveness moment of a browser's sockets on this master to now, for a test-only command.
     *
     * Walks the WebSocket clients the way {@see dropWebSocketConnection()} does, but does not stop
     * at the first match: one browser may hold several sockets here, one per tab, and each of them
     * takes the moment. The count is of sockets the liveness runs on, so one already marked to close
     * matches and is not counted. Only this master is asked; a socket of the same browser on another
     * node is that node's to answer for.
     *
     * @param string $sessionTokenHash Hash of the session token of the browser whose sockets take the moment
     * @param WebSocketLivenessMoment $moment Moment to bring to now
     * @return int How many live sockets of that browser on this master took the moment
     * @throws InvalidArgumentException When a socket's liveness signal cannot be named
     * @throws InvalidFormatException When a socket has no accept key to name in the signal
     * @throws RtActionsStateCollectionNullException When the connections registry has no state collection behind it
     */
    public function bringLivenessMomentToNow(string $sessionTokenHash, WebSocketLivenessMoment $moment): int
    {
        $sockets = 0;
        foreach ($this->servers as $server) {
            if (!$server instanceof WebSocketServer) {
                continue;
            }

            foreach ($server->getClients() as $client) {
                if (!$client instanceof WebSocketClient || $client->sessionTokenHash !== $sessionTokenHash) {
                    continue;
                }

                if ($client->bringLivenessMomentToNow($moment)) {
                    $sockets++;
                }
            }
        }

        return $sockets;
    }

    /**
     * Closes local siblings of a rotated session and broadcasts keys held elsewhere.
     *
     * A failed local close is logged and left out of the broadcast: the socket was found
     * here, so no other master can close it. One failure does not hold up the other keys.
     *
     * @param list<string> $acceptKeys Sibling connection keys of the rotated session
     */
    public function dropSessionConnections(array $acceptKeys): void
    {
        $remaining = [];
        foreach ($acceptKeys as $acceptKey) {
            try {
                if (!$this->dropWebSocketConnection($acceptKey)) {
                    $remaining[] = $acceptKey;
                }
            } catch (SocketException | HilosException $exception) {
                Logger::error('Session rotation could not drop a connection', ['error' => $exception->getMessage()]);
            }
        }

        $this->dropConnectionsOnPeers($this->findPeerServer(), $remaining);
    }

    /**
     * Names live accept keys across the cluster: local sockets and connections
     * the cluster index attributes to other nodes.
     *
     * Implements {@see LiveConnectionRoster}. The walk is the one
     * {@see dropWebSocketConnection()} makes, stopping at the accept key instead of closing
     * the socket, and it stays on the master loop for the same reason: it reads memory the
     * daemon already has and touches nothing outside the process.
     *
     * A client that has not handshaked yet still carries the empty accept key it was
     * constructed with, and is left out - it is not a connection anyone could have a runtime
     * row for.
     *
     * @return list<string> Accept keys known live at the moment of the call
     */
    public function liveAcceptKeys(): array
    {
        $acceptKeys = [];
        foreach ($this->servers as $server) {
            if (!$server instanceof WebSocketServer) {
                continue;
            }

            foreach ($server->getClients() as $client) {
                if ($client instanceof WebSocketClient && $client->acceptKey !== '') {
                    $acceptKeys[] = $client->acceptKey;
                }
            }
        }

        return array_keys(array_fill_keys(array_merge(
            $acceptKeys,
            Hilos::$cluster?->clientConnections()?->remoteAcceptKeys() ?? [],
        ), true));
    }

    /**
     * Sends a signal to one agent, wherever in the cluster it is running.
     *
     * Implements {@see MasterSignalSender}. It used to place the agent and forward across the
     * cluster with code of its own, which made it a second door to an agent beside the one the
     * routed walk goes through - and the second door knew nothing of the frames the master holds
     * for a start under way, so a signal sent here was written behind a start that could still
     * fail and take it along (HIL-1040). Now the placing, the forward and the hold are all
     * {@see deliverToAgentDestination()}'s, and what is left here is the reaction, which is this
     * caller's alone.
     *
     * The caller normally owes nobody an answer, so a refusal is only logged. The local
     * report-now test ask also queues its known worker-send refusal as a command reply;
     * the existing guarded signal phase completes that ask outside this send catch.
     * A held frame will go out or be answered without anyone waiting on this void call.
     *
     * Nothing is raised out of here, whatever the delivery path decides: this runs on the
     * master loop, where an escaping exception ends run() and takes the node down. A refusal
     * is written instead, as an error normally and as info while the node is leaving - during
     * shutdown workers are gone by design and the line is not news, exactly as
     * {@see dispatchSignals()} treats the same case.
     *
     * @param string $agentType Agent type to address
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param string $signalName Signal name the receiving agent dispatches on
     * @param SignalDataInterface $data Signal payload
     */
    public function sendToAgent(string $agentType, ?string $agentIndex, string $signalName, SignalDataInterface $data): void
    {
        // The type is always named here, so the id is always built - the cast records that,
        // the same way {@see dispatchSignals()} takes the id as it comes for the same reason.
        $agentId = (string)$this->agentManagerDaemon->buildAgentId($agentType, $agentIndex);
        $agentLabel = "agent {$agentId}";
        $delivery = $data instanceof UnconfirmedSignalData ? SignalDelivery::Unconfirmed : SignalDelivery::Confirmed;
        if ($signalName === '') {
            $this->reportMasterSignalDropped($signalName, $agentLabel, 'empty signal name', $delivery);

            return;
        }

        try {
            $meta = Hilos::$ac?->captureSignalMeta() ?? [];
            if ($delivery === SignalDelivery::Unconfirmed) {
                $meta[SignalDelivery::META_KEY] = $delivery->value;
            }
            $signal = new SignalDTO(
                new SignalSource(SignalSource::DAEMON),
                new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                new SignalName($signalName),
                new AgentSignalData($data),
                $meta,
            );

            // Asked for before the placing, exactly as the routed walk asks: a node with no
            // worker server delivers to nobody, here or anywhere, and the door below has no
            // meaningful answer to give without one.
            $workerServer = $this->findWorkerServer();
            if ($workerServer === null) {
                $this->reportMasterSignalDropped($signalName, $agentLabel, 'no worker server', $delivery);

                return;
            }

            $destination = Hilos::$sr->placeAgentDestination(new AgentDestination($agentType, $agentIndex));
            $dispatch = $this->directSignalDispatch($signal);
            $predecessor = false;
            if ($this->agentManagerDaemon->isAgentStarted($agentId) && !$workerServer->waitsForSignalWorker($agentId)
                && $workerServer->confirmedSignalDestination($destination, $signal) instanceof AgentDestination) {
                if ($this->agentSignalHolds()->isFull($agentId)) {
                    $this->answerSignalAgentOutcome($dispatch, $signal, AgentDeliveryOutcome::HoldFull, $agentId, false);
                    return;
                }
                $predecessor = $this->agentSignalHolds()->directPredecessor($agentId, $this->signalDispatcher()->workerDeliveryCleanup());
            }
            if ($predecessor !== false) {
                // A worker report queues the older holds for release. Join their address order
                // before assigning an IPC identity, even when a release is already executing.
                $decision = $predecessor instanceof DirectSignalDecision ? $predecessor : null;
                $outcome = $this->signalDispatcher()->parkSignalAgent(
                    $dispatch, $signal, $agentId, $workerServer, ready: true, direct: $decision,
                );
                if ($outcome === AgentDeliveryOutcome::Held && $decision !== null) {
                    if ($delivery === SignalDelivery::Unconfirmed) {
                        $workerServer->reserveUnconfirmedPosition($agentId, $signal, $decision);
                    } else {
                        $workerServer->reserveDirectSignal($agentId, $signal, $decision);
                    }
                }
            } else {
                $outcome = $this->deliverToAgentDestination($dispatch, $workerServer, $this->findPeerServer(), $destination, $signal);
            }
            switch ($outcome) {
                case AgentDeliveryOutcome::AddressUnknown:
                    $this->reportMasterSignalDropped($signalName, $agentLabel, self::AGENT_NO_KNOWN_NODE_REASON, $delivery);
                    // This signal stays dropped, but an agent that starts by being addressed is
                    // asked for here, so the address the next one asks about can exist (HIL-628).
                    // No hold is taken for it, unlike the walk's branch of the same name: a hold
                    // exists to answer somebody later, and this caller is waiting on nothing.
                    $this->requireOnDemandPlacement($agentType, $agentIndex);
                    break;
                case AgentDeliveryOutcome::RemoteUnreachable:
                    // Which node and which way it failed is on the line the door just wrote; this
                    // one is the report the facade owes its own caller.
                    $this->reportMasterSignalDropped($signalName, $agentLabel, 'the node running it could not be reached', $delivery);
                    break;
                case AgentDeliveryOutcome::StartRefused:
                    $this->reportMasterSignalDropped($signalName, $agentLabel, 'its start on this node was refused', $delivery);
                    break;
                case AgentDeliveryOutcome::ShutdownSkipped:
                    $this->reportMasterSignalDropped($signalName, $agentLabel, 'the node is on its way out', $delivery);
                    break;
                case AgentDeliveryOutcome::Held:
                case AgentDeliveryOutcome::HoldFull:
                case AgentDeliveryOutcome::Delivered:
                    if (in_array($signalName, [
                        HilosSignalConstants::DAEMON_MASTER_PROCESS_ROSTER,
                        HilosSignalConstants::DAEMON_MASTER_CRON,
                        HilosSignalConstants::DAEMON_MASTER_STANDING,
                        HilosSignalConstants::DAEMON_MASTER_HTTP,
                        HilosSignalConstants::DAEMON_MASTER_MEASUREMENTS,
                    ], true)) {
                        unset($this->masterFrameDeliveryProblems[$signalName]);
                    }
                    break;
            }
        } catch (Throwable $e) {
            $this->reportMasterSignalDropped($signalName, $agentLabel, get_class($e) . ': ' . $e->getMessage());
        }
    }

    /**
     * Delivers a frame another node forwarded here to the agent it already names.
     *
     * Implements {@see AgentSignalSink}, which the worker server used to implement by writing
     * the frame into a worker at once. That skipped the hold the master keeps for an agent whose
     * start is under way, so a frame that crossed the cluster landed behind a start that could
     * still fail and take it along - and, for an agent waiting on a monopolistic worker, raised
     * out of the peer transport instead (HIL-1040).
     *
     * The LOCAL door, not {@see deliverToAgentDestination()}: the address on an incoming frame
     * was resolved by the sender, and asking the placement about it again would open a second
     * round of forwarding, which {@see PeerServer::onSignalReceived()} rules out by construction.
     * A frame this door HOLDS is marked with the same rule, so the release cannot reopen the
     * question either - see {@see ParkedAgentSignal}.
     *
     * Held is silence - the frame goes out when the start ends. A command remembers its
     * asking node here, so its later reply can return there; other failed frames log a line.
     *
     * The frame may wait in the master's effect queue behind earlier frames from the same
     * neighbour. Reception order is arrival order.
     *
     * @param string $agentType Target agent type
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param SignalDTO $signal Signal to deliver
     * @param bool $placementRecoveryRelay Whether a previous receiver relayed the frame
     * @param bool $linkBoundUpload Whether its upload reservation belongs to the inbound link
     * @param ?PeerRequestReply $peerReply Session-bound answer carried until local delivery ends
     * @param ?PeerPageAdmission $pageAdmission Original socket admission authenticated by the transport
     * @throws InvalidArgumentException When a tracked subscription refusal cannot be named
     * @throws InvalidFormatException When the tracked delivery has an invalid completion address
     */
    public function deliverSignalToAgent(
        string $agentType,
        ?string $agentIndex,
        SignalDTO $signal,
        bool $placementRecoveryRelay = false,
        bool $linkBoundUpload = false,
        ?PeerRequestReply $peerReply = null,
        ?PeerPageAdmission $pageAdmission = null,
    ): void {
        if ($pageAdmission !== null) {
            $signal = new SignalDTO(new PeerPageRequestSource($signal->signalSource, $pageAdmission),
                $signal->signalType, $signal->signalName, $signal->data, $signal->meta);
        }
        if ($this->signalDispatcher?->isAttached() ?? false) {
            $owner = WeakReference::create($this);
            $this->queueSignalEffectInDispatch(static function (SignalDispatch $dispatch) use (
                $owner, $agentType, $agentIndex, $signal, $placementRecoveryRelay, $linkBoundUpload,
            ): Generator {
                $dispatch->placementRecoveryRelay = $placementRecoveryRelay;
                $dispatch->linkBoundUpload = $linkBoundUpload;
                $owner->get()?->deliverSignalToAgentInDispatch($dispatch, $agentType, $agentIndex, $signal);
                yield;
            }, null, peerApplyContext: "signal to agent '{$agentType}'", peerReply: $peerReply);
            return;
        }
        $dispatch = $this->directSignalDispatch($signal);
        $dispatch->placementRecoveryRelay = $placementRecoveryRelay;
        $dispatch->linkBoundUpload = $linkBoundUpload;
        $dispatch->peerReply = $peerReply;
        $this->deliverSignalToAgentInDispatch($dispatch, $agentType, $agentIndex, $signal);
    }

    /**
     * @param SignalDispatch $dispatch Original root delivery lifetime
     * @param string $agentType Target agent type
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param SignalDTO $signal Signal to deliver
     * @throws InvalidArgumentException When a tracked subscription refusal cannot be named
     * @throws InvalidFormatException When the tracked delivery has an invalid completion address
     */
    private function deliverSignalToAgentInDispatch(SignalDispatch $dispatch, string $agentType, ?string $agentIndex, SignalDTO $signal): void
    {
        $signalType = $signal->signalType->getType();
        $signalName = $signal->signalName->getName();
        $agentLabel = $agentIndex !== null ? "{$agentType} (index: {$agentIndex})" : $agentType;

        $request = $signal->data;
        if ($signal->signalSource instanceof PeerPageRequestSource
            && $signal->signalSource->admission->session->session->endReason() !== null) {
            return;
        }
        if ($signal->signalSource instanceof PeerPageRequestSource
            && $request instanceof WebSocketPageSubscribeSignalDTO && $request->deliveryId === null) {
            $this->pendingPageIndex()->recordSyntheticPageAdmission($request->acceptKey, $request->page ?? $signalName,
                $signal->signalSource->admission);
        }
        if ($dispatch->placementRecoveryRelay
            && (($signalType === SignalTypeConstants::PAGE_SUBSCRIBE && $request instanceof WebSocketPageSubscribeSignalDTO)
                || ($signalType === SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION && $request instanceof WebSocketPageUpdateSubscriptionSignalDTO))
            && $request->deliveryId !== null) {
            // The socket's leave can already have reached this node. Only its owner can tell
            // whether this relayed token still describes the page the browser wants.
            $this->dispatchSourceWork(fn (SignalDispatch $effect): Generator => $this->returnRelayedPageDelivery(
                $effect, $request->acceptKey, $request->page ?? $signalName, $request->params, $request->deliveryId,
            ), $dispatch);
            return;
        }
        if ($signalType === SignalTypeConstants::PAGE_ACCESS_REASSESS && $signal->signalSource->getSource() === SignalSource::DAEMON
            && (!$request instanceof WebSocketPageSubscribeSignalDTO || $request->deliveryId === null
                || PageHandoffIdentity::fromMeta($signal->meta) === null)) {
            return;
        }
        if ($signalType === SignalTypeConstants::PAGE_UNSUBSCRIBE && $request instanceof WebSocketPageUnsubscribeSignalDTO) {
            $deliveryId = $signal->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID] ?? null;
            if (is_string($deliveryId)) {
                $this->releaseLocalPageDelivery($agentType, $agentIndex, $signal, $request, $deliveryId);
                return;
            }
            $this->cancelPendingPageDeliveries($dispatch, $request->acceptKey, $request->page ?? $signalName);
        } elseif ($signalType === SignalTypeConstants::CONNECTION_CLOSE && $request instanceof WebSocketCloseSignalDTO) {
            $this->cancelPendingPageDeliveries($dispatch, $request->acceptKey);
        }
        // This door receives only peer-forwarded frames; locally queued requests never enter it.
        if ($request instanceof CommandRequestDTO && $request->originNodeId !== null && !isset($signal->meta[SignalDTO::COMMAND_ATTEMPT_ID])) {
            $this->commandReplyOrigins->note($request->correlationId, $request->originNodeId, microtime(true));
        }

        $workerServer = $this->findWorkerServer();
        if ($workerServer === null) {
            if ($dispatch->peerReply !== null) {
                $dispatch->peerReply->refuse(DeliveryRefusalReason::NoAgent);
                return;
            }
            SignalDelivery::of($signal)->logDrop("Peer signal dropped: {$signalType}/{$signalName}"
                . " -> agent {$agentLabel} - no worker server");
            if ($signal->signalSource instanceof PeerActionRequestSource) {
                $this->prepareUndeliveredAction($signal)?->__invoke();
            }
            if ($signal->signalSource instanceof PeerPageRequestSource) {
                $this->trackPageDelivery($dispatch, $signal, new AgentDestination($agentType, $agentIndex));
            }
            $this->answerStartRefusedSubscription($signal);
            return;
        }

        if (isset($signal->meta[PageHandoffIdentity::META_PROOF])) {
            if (!$request instanceof WebSocketPageSubscribeSignalDTO || !PageHandoffIdentity::isReply($signal, $request)) {
                return;
            }
            $agentId = $this->agentManagerDaemon->buildAgentId($agentType, $agentIndex);
            $granted = $signal->meta[PageHandoffIdentity::META_PROOF] === PageHandoffIdentity::GRANTED;
            $index = $this->pendingPageIndex();
            $pending = $index->get($request->acceptKey, $request->deliveryId);
            $permitted = null;
            if ($granted) {
                if (!$pending?->handoff || $pending->awaitsRecovery || $pending->nodeId !== null
                    || $pending->agentId !== $agentId || $pending->page !== $request->page
                    || !self::samePageParams($pending->params, $request->params)
                    || $pending->identity != PageHandoffIdentity::fromMeta($signal->meta)) {
                    return;
                }
                if (!self::isLocalPageHandoffOwner($agentType, $agentIndex)) {
                    $this->answerStartRefusedSubscription($signal);
                    return;
                }
                if (!self::isCurrentPageHandoffGrant($agentId, $signal)) {
                    return;
                }
                $ledger = WeakReference::create($index);
                $permitted = static fn (): bool => !$pending->awaitsRecovery
                    && $ledger->get()?->get($pending->acceptKey, $pending->deliveryId) === $pending;
            } elseif ($this->deliveryClient($dispatch, $request->acceptKey) === null && $pending?->handoff && $pending->agentId === $agentId) {
                $this->settlePendingPageDelivery($pending);
            }
            try {
                if ($this->agentManagerDaemon->isAgentStarted($agentId)) {
                    $workerServer->sendSignalToAgent($agentType, $agentIndex,
                        new DaemonAgentMessageDTO($agentId, $signal, writePermitted: $permitted));
                    return;
                }
            } catch (HilosException $failure) {
                Logger::warning('Page handoff could not reach its serving worker: ' . $failure::class);
            }
            if ($granted) {
                $this->answerStartRefusedSubscription($signal);
            }
            return;
        }

        $outcome = $this->sendSignalToAgentDestination(
            $dispatch,
            $workerServer,
            new AgentDestination($agentType, $agentIndex),
            $signal,
            true,
        );
        if ($outcome === AgentDeliveryOutcome::Delivered || $outcome === AgentDeliveryOutcome::Held || $outcome === AgentDeliveryOutcome::HoldFull) {
            return;
        }

        if ($dispatch->peerReply !== null || $signal->signalSource instanceof PeerActionRequestSource) {
            $this->answerSignalAgentOutcome($dispatch, $signal, $outcome, $this->agentManagerDaemon->buildAgentId($agentType, $agentIndex), true);
            return;
        }
        $this->answerStartRefusedSubscription($signal);

        // What went wrong is on the line the door itself just wrote - a start it refused, or a
        // node on its way out. This one is the forwarded frame's own record, which is what a
        // reader following a signal across nodes looks for.
        SignalDelivery::of($signal)->logDrop("Peer signal dropped: {$signalType}/{$signalName} -> agent {$agentLabel}");
    }

    /**
     * Sends a signal to every worker of this node, including monopolistic ones.
     *
     * Implements {@see MasterSignalSender}. Writes one {@see DaemonWorkerSignalDTO} to each
     * worker link and returns; the receiving side is {@see WorkerManager::onDaemonSignal()}.
     * Agents living inside those workers are not handed the signal - {@see sendToAgent()} is
     * how an agent is addressed.
     *
     * Failures are swallowed and written for the same reason as in {@see sendToAgent()}.
     *
     * @param string $signalName Signal name the receiving workers dispatch on
     * @param SignalDataInterface $data Signal payload
     */
    public function sendToWorkers(string $signalName, SignalDataInterface $data): void
    {
        if ($signalName === '') {
            $this->reportMasterSignalDropped($signalName, self::MASTER_SIGNAL_WORKERS_LABEL, 'empty signal name');

            return;
        }

        try {
            $workerServer = $this->findWorkerServer();
            if ($workerServer === null) {
                $this->reportMasterSignalDropped($signalName, self::MASTER_SIGNAL_WORKERS_LABEL, 'no worker server');

                return;
            }

            $this->writeFrameToWorkers($workerServer, new DaemonWorkerSignalDTO($signalName, $data));
        } catch (Throwable $e) {
            $this->reportMasterSignalDropped(
                $signalName,
                self::MASTER_SIGNAL_WORKERS_LABEL,
                get_class($e) . ': ' . $e->getMessage(),
            );
        }
    }

    /**
     * Reports this node's runtime status to both doors that publish it.
     *
     * Implements {@see DaemonStatusSource}. The measurement comes from the master's last sample;
     * this request path only reads it and the current counts from the registered worker server.
     *
     * A daemon with no worker server reports three zeroes rather than refusing: it has no workers,
     * which is an answer about this daemon and not a failure to answer.
     *
     * @return DaemonStatusDTO Last measurement with current uptime and worker counts
     */
    public function daemonStatusSnapshot(): DaemonStatusDTO
    {
        $workerServer = $this->findWorkerServer();

        return new DaemonStatusDTO(
            uptime: $this->daemonStatus->getUptime(),
            timestamp: time(),
            measurements: $this->daemonStatus->last(),
            workersRegular: $workerServer?->getRegularWorkersCount() ?? 0,
            workersMonopolistic: $workerServer?->getMonopolisticWorkersCount() ?? 0,
            workersMaxRegular: $workerServer?->getMaxRegularWorkers() ?? 0,
        );
    }

    /**
     * Reports this node's own view of protected mode for `protected-mode:inspect`.
     *
     * Joins the two halves of the answer that only the master holds together: the runtime row
     * ({@see StateProtectedModeRuntime}, the freeze's own account of itself) and this node's
     * agent roster ({@see WorkerServer::getProtectedModeStoppedAgents()}, what the freeze
     * actually did here). A caller checking that the mode took hold needs both - the row can say
     * active on a node whose roster the freeze never reached. This remains a local-node view,
     * not a cluster-wide quiescence verdict.
     *
     * A project with no runtime context answers an explicit false flag rather than an error or
     * an empty reply, because "protected mode is not taken" and "this project has no protected
     * mode at all" are different verdicts and an assertion cannot tell them apart otherwise.
     *
     * Every read here is in-memory by construction - the row is runtime state and the roster is
     * a private array - which is what makes the call safe on the master's accept path.
     *
     * @return array<string, mixed> Snapshot keyed by {@see ProtectedModeCommandConstants} fields
     */
    public function protectedModeSnapshot(): array
    {
        $freeze = Hilos::$rt?->hilosProtectedModeRuntime;
        $stopped = $this->findWorkerServer()?->getProtectedModeStoppedAgents() ?? [];

        if ($freeze === null) {
            return [
                ProtectedModeCommandConstants::FIELD_RT_MOUNTED => false,
                ProtectedModeCommandConstants::FIELD_PHASE => StateProtectedModeRuntime::PHASE_INACTIVE,
                ProtectedModeCommandConstants::FIELD_OPERATION => null,
                ProtectedModeCommandConstants::FIELD_INITIATOR_AGENT_TYPE => null,
                ProtectedModeCommandConstants::FIELD_INITIATOR_AGENT_INDEX => null,
                ProtectedModeCommandConstants::FIELD_INITIATOR_NODE_ID => null,
                ProtectedModeCommandConstants::FIELD_STARTED_AT => null,
                ProtectedModeCommandConstants::FIELD_ACTIVATED_AT => null,
                ProtectedModeCommandConstants::FIELD_PROGRESS_AT => null,
                ProtectedModeCommandConstants::FIELD_STOPPED_AGENTS => $stopped,
                ProtectedModeCommandConstants::FIELD_AGENT_START_GATE_CLOSED => false,
                ProtectedModeCommandConstants::FIELD_PASS_COUNT => 0,
                ProtectedModeCommandConstants::FIELD_CIRCLE_SIZE => 0,
                ProtectedModeCommandConstants::FIELD_CIRCLE_ADMITTED => 0,
            ];
        }

        return [
            ProtectedModeCommandConstants::FIELD_RT_MOUNTED => true,
            ProtectedModeCommandConstants::FIELD_PHASE => $freeze->phase,
            ProtectedModeCommandConstants::FIELD_OPERATION => $freeze->operation,
            ProtectedModeCommandConstants::FIELD_INITIATOR_AGENT_TYPE => $freeze->initiatorAgentType,
            ProtectedModeCommandConstants::FIELD_INITIATOR_AGENT_INDEX => $freeze->initiatorAgentIndex,
            ProtectedModeCommandConstants::FIELD_INITIATOR_NODE_ID => $freeze->initiatorNodeId,
            ProtectedModeCommandConstants::FIELD_STARTED_AT => $freeze->startedAt,
            ProtectedModeCommandConstants::FIELD_ACTIVATED_AT => $freeze->activatedAt,
            ProtectedModeCommandConstants::FIELD_PROGRESS_AT => $freeze->progressAt,
            ProtectedModeCommandConstants::FIELD_STOPPED_AGENTS => $stopped,
            // The same verdict the agent-start gate reaches, and deliberately derived from the
            // phase the way the gate derives it: every non-inactive phase holds the gate shut,
            // including deactivating - except the verification window, which exists to bring
            // the agents back.
            ProtectedModeCommandConstants::FIELD_AGENT_START_GATE_CLOSED
                => $freeze->phase !== StateProtectedModeRuntime::PHASE_INACTIVE
                    && $freeze->phase !== StateProtectedModeRuntime::PHASE_VERIFYING,
            // The count, never a hash: a snapshot goes to CI output, and a hash in a log is a
            // hash in a log forever. How many passes are outstanding is all an assertion needs.
            ProtectedModeCommandConstants::FIELD_PASS_COUNT => count($freeze->passHashes),
            // Both circle numbers come off the row for the same reason the pass count does, and
            // for one more: the circle table is in the database a restore replaces, so the master
            // could not ask it about the freeze it is reporting on even if it were allowed to.
            ProtectedModeCommandConstants::FIELD_CIRCLE_SIZE => $freeze->circleNamedCount,
            ProtectedModeCommandConstants::FIELD_CIRCLE_ADMITTED => count($freeze->circleSessionTokenHashes),
        ];
    }

    /**
     * Hands a code admission from the 101 master to its protected-mode switch (HIL-1305).
     * A refused route is logged because the handshake must still finish.
     *
     * @param string $passHash Hash of the presented pass
     * @param string $sessionTokenHash Hash of the admitted browser session
     */
    public function admitProtectedModeSession(string $passHash, string $sessionTokenHash): void
    {
        try {
            Hilos::$cluster?->protectedMode()?->requestAdmit($passHash, $sessionTokenHash);
        } catch (EnvException $exception) {
            Logger::error('Protected mode: failed to admit a verifier: ' . $exception->getMessage());
        }
    }

    /**
     * Tells every open browser connection on this node that protected mode turned on or off.
     *
     * Queues one addressed frame per local socket. Every master speaks only to its own tabs,
     * judged by its own row (HIL-1305); a cluster-wide broadcast would duplicate every frame.
     * The exclusions still spare the operator's socket and other tabs when the window opens.
     *
     * @param ProtectedModeStateSignalData $state State to announce, with the copy already resolved
     * @param ?string $excludeAcceptKey Accept key kept out of the broadcast, or null to tell everyone
     * @param ?string $excludeSessionTokenHash Hash of the initiator browser's session token, kept out
     *                                         with all its tabs, or null when no browser asked
     * @throws InvalidArgumentException When the protected-mode signal cannot be named
     */
    public function notifyProtectedModeState(
        ProtectedModeStateSignalData $state,
        ?string $excludeAcceptKey,
        ?string $excludeSessionTokenHash,
    ): void {
        $this->queueProtectedModeForLocalClients(
            $state,
            static fn (WebSocketClient $client): bool =>
                ($excludeAcceptKey === null || $client->acceptKey !== $excludeAcceptKey)
                && ($excludeSessionTokenHash === null || $client->sessionTokenHash === null
                    || !hash_equals($excludeSessionTokenHash, $client->sessionTokenHash)),
        );
    }

    /**
     * Tells every connection of one browser session on this node what the mode holds for it.
     *
     * Queues one addressed frame for each of this master's sockets in the session (HIL-1305).
     *
     * @param ProtectedModeStateSignalData $state State to announce, with the copy already resolved
     * @param string $sessionTokenHash Hash of the session token whose connections receive the frame
     * @throws InvalidArgumentException When the protected-mode signal cannot be named
     */
    public function notifyProtectedModeSessionState(
        ProtectedModeStateSignalData $state,
        string $sessionTokenHash,
    ): void {
        $this->queueProtectedModeForLocalClients(
            $state,
            static fn (WebSocketClient $client): bool => $client->sessionTokenHash !== null
                && hash_equals($sessionTokenHash, $client->sessionTokenHash),
            $sessionTokenHash,
        );
    }

    /**
     * Tells every connection on this node the freeze still locks out what the mode holds for it.
     *
     * Admission captures this node's freeze rule and existing keyed transport identities before
     * returning. The original locksOut() chooses each recipient across guarded portions, so later
     * phase or admission writes cannot reselect the queued notification (HIL-1082). The local
     * batch occupies its original FIFO position until every send settles; it never crosses to
     * another node. A socket still in its 101 is excluded even if it completes before its visit:
     * its own welcome tells it where it stands, as for every connection opened under the freeze.
     *
     * @param ProtectedModeStateSignalData $state State to announce, with the copy already resolved
     * @throws InvalidArgumentException When the protected-mode signal cannot be named
     */
    public function notifyProtectedModeLockedOutState(ProtectedModeStateSignalData $state): void
    {
        $freeze = Hilos::$rt?->hilosProtectedModeRuntime?->admissionPlan();
        if ($freeze === null) {
            return;
        }

        $this->queueProtectedModeForLocalClients(
            $state,
            static fn (WebSocketClient $client): bool => $freeze->locksOut($client->acceptKey, $client->sessionTokenHash),
            preparation: $freeze->build(),
        );
    }

    /**
     * Each protected-mode push stays on this master and is queued after earlier frames.
     *
     * @param ProtectedModeStateSignalData $state State to send to matching tabs
     * @param Closure(WebSocketClient): bool $include Original verdict for each keyed transport
     * @param ?string $sessionTokenHash Included session, absent for every local transport
     * @param ?Generator<int, void> $preparation Original admission rule's retained preparation
     * @throws InvalidArgumentException When the protected-mode signal cannot be named
     */
    private function queueProtectedModeForLocalClients(
        ProtectedModeStateSignalData $state,
        Closure $include,
        ?string $sessionTokenHash = null,
        ?Generator $preparation = null,
    ): void
    {
        $webSocketServer = $this->findWebSocketServer();
        if ($webSocketServer === null) {
            return;
        }

        Hilos::$sr?->queueLocalClientSignals($webSocketServer->localClientSignals(new SignalName(SignalTypeConstants::PROTECTED_MODE),
            $state, $include, $sessionTokenHash, $preparation));
    }

    /**
     * Asks every open page of one browser session on this node to be answered again.
     *
     * Queues the by-session announcement and nothing more; the dispatch pass of the same loop
     * resolves the session into accept keys and hands the workers the by-connection frame
     * ({@see PageAccessReassessment::forSession()}). Queued rather than resolved here so that the
     * phase write the executor made a moment ago reaches every worker first.
     *
     * @param string $sessionTokenHash Hash of the session token whose open pages are re-judged
     * @throws InvalidArgumentException When the announcement cannot be named
     */
    public function reassessPagesOfSession(string $sessionTokenHash): void
    {
        PageAccessReassessment::forSession($sessionTokenHash);
    }

    /**
     * Register HTTP router
     *
     * @param HttpRouter $router HTTP router instance
     */
    public function registerHttpRouter(HttpRouter $router): void
    {
        $this->httpRouter = $router;
    }

    /**
     * Start all registered servers (except WebSocket server)
     *
     * Attempts to start servers that are not running and registers them in event loop.
     * WebSocket server is started separately when workers are ready.
     *
     * @throws SocketException When a server socket cannot be created, bound or listened on
     * @throws HilosException Whatever the concrete server's start hook raises
     */
    protected function startServers(): void
    {
        if ($this->nativeOwnersRetired || $this->shouldExit) {
            return;
        }
        foreach ($this->servers as $server) {
            // Skip WebSocket server - it will be started when workers are ready
            if ($server instanceof WebSocketServer) {
                continue;
            }

            if (!$server->isRunning()) {
                if ($server->start()) {
                    Logger::info($server->getServerName() . " started");

                    // Register server socket in event loop
                    $this->registerServerSocket($server);
                } else {
                    Logger::info("Failed to start " . $server->getServerName());
                }
            }
        }
    }

    /**
     * Start WebSocket server
     *
     * Starts WebSocket server when workers are ready.
     *
     * @throws SocketException When the WebSocket socket cannot be created, bound or listened on
     */
    private function startWebSocketServer(): void
    {
        if ($this->nativeOwnersRetired) {
            return;
        }
        foreach ($this->servers as $server) {
            if ($server instanceof WebSocketServer && !$server->isRunning()) {
                if ($server->start()) {
                    Logger::info($server->getServerName() . " started");

                    // Register server socket in event loop
                    $this->registerServerSocket($server);
                } else {
                    Logger::info("Failed to start " . $server->getServerName());
                }
            }
        }
    }

    /**
     * Agent ids whose onStart must finish before the WebSocket server opens.
     *
     * Default is empty: the WebSocket server opens as soon as the workers are ready. A project
     * overrides this to gate the leader's socket on its critical startup agents. A follower
     * master waits for the leader's open-WebSocket heartbeat instead of reading this list.
     *
     * @return list<string> Agent ids to wait for; empty opens the socket as soon as workers are ready
     */
    protected function getRequiredReadinessAgents(): array
    {
        return [];
    }

    /** @throws EventLoopException When a changed duty source cannot arm its native deadline */
    private function reconcilePeriodicDutySources(): void
    {
        $this->reconcileCronSchedule();
        $this->reconcileAnalyticsSource();
    }

    /** @throws EventLoopException When the current collector's original deadline cannot bind */
    private function attachAnalyticsEventLoop(): void
    {
        $this->detachAnalyticsEventLoop();
        $owner = WeakReference::create($this);
        $this->analyticsFlushTimer = $this->eventLoop->createTimer(static function () use ($owner): void {
            $manager = $owner->get();
            if ($manager !== null) {
                $manager->analyticsFlushDue = true;
            }
        });
        $this->reconcileAnalyticsSource();
    }

    /** Detaches after the final stop wave has forced its batch, never before it. */
    private function detachAnalyticsEventLoop(): void
    {
        ++$this->analyticsGeneration;
        if ($this->analyticsWake !== null) {
            $this->analyticsSource?->get()?->removeScheduleWake($this->analyticsWake);
        }
        $this->analyticsSource = null;
        $this->analyticsWake = null;
        $this->analyticsFlushTimer?->close();
        $this->analyticsFlushTimer = null;
        $this->analyticsFlushDue = false;
    }

    /**
     * Identity-only reconciliation before polling and after facade-changing guarded work.
     *
     * @throws EventLoopException When a changed facade cannot arm its original deadline
     */
    private function reconcileAnalyticsSource(): void
    {
        if ($this->analyticsFlushTimer === null) {
            return;
        }
        if (($this->analyticsSource === null) !== (Hilos::$ac === null) || $this->analyticsSource?->get() !== Hilos::$ac) {
            ++$this->analyticsGeneration;
            if ($this->analyticsWake !== null) {
                $this->analyticsSource?->get()?->removeScheduleWake($this->analyticsWake);
            }
            $this->analyticsSource = Hilos::$ac === null ? null : WeakReference::create(Hilos::$ac);
            $this->analyticsWake = null;
            $this->analyticsFlushDue = false;
            $this->analyticsFlushTimer->armAt(null);
            if (Hilos::$ac !== null) {
                $owner = WeakReference::create($this);
                $generation = $this->analyticsGeneration;
                $this->analyticsWake = static function () use ($owner, $generation): void {
                    $manager = $owner->get();
                    if ($manager !== null && $manager->analyticsGeneration === $generation
                        && $manager->analyticsSource?->get() === Hilos::$ac) {
                        $manager->reconcileAnalyticsSchedule();
                    }
                };
                Hilos::$ac->setScheduleWake($this->analyticsWake);
            }
            $this->reconcileAnalyticsSchedule();
        }
        Hilos::$ac?->reconcileProtectedModeContext();
    }

    /** @throws EventLoopException When pending unheld work cannot arm its outbox deadline */
    private function reconcileAnalyticsSchedule(): void
    {
        if ($this->analyticsFlushTimer === null || $this->dispatchingAnalyticsFlush) {
            return;
        }
        $deadline = Hilos::$ac?->nextFlushAt();
        $this->analyticsFlushDue = false;
        $this->analyticsFlushTimer->armAt($deadline === null ? null : $deadline / TimeConstants::MS_PER_SECOND);
    }

    /** @throws EventLoopException When the remaining batch cannot arm its original deadline */
    private function dispatchAnalyticsFlush(): void
    {
        if (!$this->analyticsFlushDue) {
            return;
        }
        $this->reconcileAnalyticsSource();
        if (!$this->analyticsFlushDue) {
            return;
        }
        $this->analyticsFlushDue = false;
        $this->dispatchingAnalyticsFlush = true;
        try {
            Hilos::$ac?->tick();
        } finally {
            $this->dispatchingAnalyticsFlush = false;
            $this->reconcileAnalyticsSchedule();
        }
    }

    /** @throws EventLoopException When the current calendar deadline cannot bind */
    private function attachCronEventLoop(): void
    {
        $this->detachCronEventLoop();
        $owner = WeakReference::create($this);
        $this->cronMinuteTimer = $this->eventLoop->createTimer(static function () use ($owner): void {
            $manager = $owner->get();
            if ($manager !== null) {
                $manager->cronMinuteDue = true;
            }
        });
        $this->reconcileCronSchedule();
    }

    /** Cancels native and queued work, retaining the calendar basis for a loop rebind. */
    private function detachCronEventLoop(): void
    {
        $this->cronMinuteTimer?->close();
        $this->cronMinuteTimer = null;
        $this->cronMinuteDue = false;
        $this->cronSchedulingEnabled = false;
    }

    /** @throws EventLoopException When the original calendar deadline cannot be armed or canceled */
    private function reconcileCronSchedule(): void
    {
        if ($this->cronMinuteTimer === null) {
            return;
        }
        $enabled = !$this->shouldExit && $this->workersReady && $this->cronRules !== [] && $this->amLeader();
        if (!$enabled) {
            $this->suspendCronSchedule();
            return;
        }
        if (!$this->cronSchedulingEnabled) {
            $this->cronSchedulingEnabled = true;
            $this->cronMinuteDue = true;
        }
        if ($this->cronMinuteDeadline === null) {
            $this->armNextCronMinute();
        } else {
            $this->cronMinuteTimer->armAt($this->cronMinuteDeadline);
        }
    }

    /**
     * Leadership observers run before consensus changes its role, so cancellation follows the fact itself.
     *
     * @throws EventLoopException When the obsolete calendar deadline cannot be canceled
     */
    private function suspendCronSchedule(): void
    {
        $this->cronSchedulingEnabled = false;
        $this->cronMinuteDue = false;
        $this->cronMinuteDeadline = null;
        $this->cronMinuteTimer?->armAt(null);
    }

    /**
     * A new calendar interval converts its boundary once; unrelated I/O keeps that conversion.
     *
     * @throws EventLoopException When the next absolute minute cannot be armed
     */
    private function armNextCronMinute(): void
    {
        $epoch = microtime(true);
        $nextMinute = (floor($epoch / TimeConstants::SECONDS_PER_MINUTE) + 1) * TimeConstants::SECONDS_PER_MINUTE;
        $this->cronMinuteDeadline = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND
            + $nextMinute - $epoch;
        $this->cronMinuteTimer?->armAt($this->cronMinuteDeadline);
    }

    /**
     * @throws EventLoopException When the next calendar minute cannot be armed
     * @throws EnvException When the project time zone cannot be read
     * @throws InvalidArgumentException When a cron rule carries an empty name
     */
    private function dispatchCronMinute(): void
    {
        if (!$this->cronMinuteDue) {
            return;
        }
        $this->cronMinuteDue = false;
        try {
            if ($this->cronMinuteTimer !== null && !$this->shouldExit && $this->workersReady && $this->amLeader()) {
                $this->checkCronJobs();
            }
        } finally {
            $this->cronMinuteDeadline = null;
            $this->reconcileCronSchedule();
        }
    }

    /** @throws EventLoopException When a useful summary cannot bind to the native loop */
    private function attachClientReadSummaryEventLoop(): void
    {
        $this->detachClientReadSummaryEventLoop();
        $owner = WeakReference::create($this);
        $generation = $this->clientReadSummaryGeneration;
        $this->clientReadSummaryTimer = $this->eventLoop->createTimer(static function () use ($owner, $generation): void {
            $manager = $owner->get();
            if ($manager !== null && $manager->clientReadSummaryGeneration === $generation) {
                $manager->clientReadSummaryDue = true;
            }
        });
        $this->clientReadSummaryWake = static function () use ($owner, $generation): void {
            $manager = $owner->get();
            if ($manager !== null && $manager->clientReadSummaryGeneration === $generation) {
                $manager->reconcileClientReadSummary();
            }
        };
        ClientReadFailureLog::setSummaryWake($this->clientReadSummaryWake);
        $this->reconcileClientReadSummary();
    }

    /** Cancels this binding only, retaining windows for a later binding without an early summary. */
    private function detachClientReadSummaryEventLoop(): void
    {
        ++$this->clientReadSummaryGeneration;
        if ($this->clientReadSummaryWake !== null) {
            ClientReadFailureLog::removeSummaryWake($this->clientReadSummaryWake);
        }
        $this->clientReadSummaryWake = null;
        $this->clientReadSummaryTimer?->close();
        $this->clientReadSummaryTimer = null;
        $this->clientReadSummaryDue = false;
    }

    /** @throws EventLoopException When a changed useful summary cannot be armed */
    private function reconcileClientReadSummary(): void
    {
        if ($this->clientReadSummaryTimer === null || $this->dispatchingClientReadSummary) {
            return;
        }
        $this->clientReadSummaryDue = false;
        $this->clientReadSummaryTimer->armAt(ClientReadFailureLog::nextSummaryAt(
            hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND,
        ));
    }

    /** @throws EventLoopException When the next useful window cannot be armed after guarded logging */
    private function dispatchClientReadSummary(): void
    {
        if (!$this->clientReadSummaryDue) {
            return;
        }
        $this->clientReadSummaryDue = false;
        $this->dispatchingClientReadSummary = true;
        try {
            ClientReadFailureLog::flushClosedWindows(
                hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND,
            );
        } finally {
            $this->dispatchingClientReadSummary = false;
            $this->reconcileClientReadSummary();
        }
    }

    /** @throws EventLoopException When an original command-request deadline cannot bind */
    private function attachCommandRequestEventLoop(): void
    {
        $this->detachCommandRequestEventLoop();
        $this->testOrmForgetRequests->attachEventLoop($this->eventLoop, function (): void {
            $this->ormForgetDeadlineDue = true;
        });
        $this->daemonNodeReportTestRequests->attachEventLoop($this->eventLoop, function (): void {
            $this->nodeReportDeadlineDue = true;
        });
        $this->cronFireTestRequests->attachEventLoop($this->eventLoop, function (): void {
            $this->cronFireDeadlineDue = true;
        });
        $this->accountOperationProbeTestRequests->attachEventLoop($this->eventLoop, function (): void {
            $this->accountOperationProbeDeadlineDue = true;
        });
        $this->agentRestarts->attachEventLoop($this->eventLoop, function (): void {
            $this->agentRestartDeadlineDue = true;
        });
        $this->pageAgentRestarts->attachEventLoop($this->eventLoop, function (): void {
            $this->pageAgentRestartDeadlineDue = true;
        });
    }

    /** Releases this binding's cues and timers; live waits keep their original deadlines for rebind. */
    private function detachCommandRequestEventLoop(): void
    {
        $this->testOrmForgetRequests->detachEventLoop();
        $this->daemonNodeReportTestRequests->detachEventLoop();
        $this->cronFireTestRequests->detachEventLoop();
        $this->accountOperationProbeTestRequests->detachEventLoop();
        $this->agentRestarts->detachEventLoop();
        $this->pageAgentRestarts->detachEventLoop();
        $this->ormForgetDeadlineDue = false;
        $this->nodeReportDeadlineDue = false;
        $this->cronFireDeadlineDue = false;
        $this->accountOperationProbeDeadlineDue = false;
        $this->agentRestartDeadlineDue = false;
        $this->pageAgentRestartDeadlineDue = false;
    }

    /** @throws EventLoopException When consuming a due wait cannot arm the next live deadline */
    private function dispatchCommandRequestDeadlines(): void
    {
        if ($this->agentRestartDeadlineDue) {
            // The same cue also recovers a refused first arm against the current waiters.
            $this->agentRestartDeadlineDue = false;
            $this->agentRestarts->tick();
        }
        if ($this->ormForgetDeadlineDue) {
            $this->ormForgetDeadlineDue = false;
            $this->testOrmForgetRequests->tick();
        }
        if ($this->nodeReportDeadlineDue) {
            $this->nodeReportDeadlineDue = false;
            $this->daemonNodeReportTestRequests->tick();
        }
        if ($this->cronFireDeadlineDue) {
            $this->cronFireDeadlineDue = false;
            $this->cronFireTestRequests->tick();
        }
        if ($this->accountOperationProbeDeadlineDue) {
            $this->accountOperationProbeDeadlineDue = false;
            $this->accountOperationProbeTestRequests->tick();
        }
        if ($this->pageAgentRestartDeadlineDue) {
            $this->pageAgentRestartDeadlineDue = false;
            $this->pageAgentRestarts->tick();
        }
    }

    /** Binds private readiness work to the master's one native loop. */
    private function attachReadinessEventLoop(): void
    {
        $this->detachReadinessEventLoop();
        if ($this->webSocketStarted || $this->shouldExit || $this->shutdownStartTime !== null) {
            return;
        }
        $this->readinessWork = $this->eventLoop->createReadyWork($this->tickReadiness(...));
        $this->readinessTimer = $this->eventLoop->createTimer($this->wakeReadiness(...));
        $this->bindReadinessCoordinator();
        $this->wakeReadiness();
    }

    /** Binds the coordinator installed at peer startup, replacing an earlier local binding. */
    private function bindReadinessCoordinator(): void
    {
        $leadership = Hilos::$cluster?->leadership();
        if ($this->readinessWork !== null
            && $leadership instanceof ClusterCoordinator && $leadership !== $this->readinessCoordinator) {
            $this->readinessCoordinator?->setReadinessWake(null);
            $this->readinessCoordinator = $leadership;
            $leadership->setReadinessWake($this->wakeReadiness(...));
        }
    }

    /** Cancels queued facts and deadlines before opening, shutdown or unbinding. */
    private function detachReadinessEventLoop(): void
    {
        $this->readinessCoordinator?->setReadinessWake(null);
        $this->readinessCoordinator = null;
        $this->readinessTimer?->close();
        $this->readinessTimer = null;
        $this->readinessWork?->close();
        $this->readinessWork = null;
        $this->readinessAgents = null;
        $this->readinessPending = [];
    }

    /** A changed startup fact invalidates a partial walk, never the original wait or log window. */
    private function wakeReadiness(): void
    {
        if (!$this->workersReady || $this->webSocketStarted || $this->shouldExit || $this->shutdownStartTime !== null) {
            return;
        }

        $this->readinessAgents = null;
        $this->readinessPending = [];
        $this->readinessWork?->markReady();
    }

    /**
     * Evaluates one bounded readiness portion after a real fact or the gate's own deadline.
     * Pending agents and a follower's closed leader sleep until a fact, timeout or stuck log.
     *
     * @throws SocketException When opening the WebSocket server fails
     * @throws EventLoopException When the next readiness deadline cannot be armed
     */
    private function tickReadiness(): void
    {
        if (!$this->workersReady || $this->webSocketStarted || $this->shouldExit || $this->shutdownStartTime !== null) {
            $this->detachReadinessEventLoop();
            return;
        }

        $state = $this->resolveLifecycleState();
        if ($state === NodeLifecycleState::Slave) {
            $this->detachReadinessEventLoop();
            return;
        }

        if ($state === NodeLifecycleState::MasterFollowerOrCandidate
            || $state === NodeLifecycleState::MasterNoQuorum) {
            $this->tickFollowerWebSocketReadiness();
            return;
        }

        if ($this->readinessAgents === null) {
            $this->readinessAgents = array_values($this->getRequiredReadinessAgents());
            $this->readinessAgentOffset = 0;
            $this->readinessPending = [];
        }
        $end = min(count($this->readinessAgents), $this->readinessAgentOffset + self::READINESS_AGENTS_PER_PORTION);
        while ($this->readinessAgentOffset < $end) {
            $agentId = $this->readinessAgents[$this->readinessAgentOffset++];
            if (!$this->agentManagerDaemon->isAgentStarted($agentId)) {
                $this->readinessPending[] = $agentId;
            }
        }
        if ($this->readinessAgentOffset < count($this->readinessAgents)) {
            $this->readinessWork?->markReady();
            return;
        }
        $pending = $this->readinessPending;
        $this->readinessAgents = null;
        $this->readinessPending = [];
        if ($pending === []) {
            $this->openReadyWebSocket();
            return;
        }

        $now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
        $waited = $now - ($this->readinessWaitSince ?? $now);
        if ($this->readinessTimeout !== null && $waited >= $this->readinessTimeout) {
            Logger::error(sprintf(
                'WebSocket readiness timed out after %.0fs; opening degraded, agents still not started: %s',
                $waited,
                implode(', ', $pending),
            ));
            $this->openReadyWebSocket();
            return;
        }

        $this->logReadinessStuck($pending, $waited);
        $this->armReadinessDeadline();
    }

    /**
     * Waits for the current leader's open-WebSocket heartbeat, with the normal timeout.
     *
     * @throws SocketException When opening the WebSocket server fails
     * @throws EventLoopException When the next readiness deadline cannot be armed
     */
    private function tickFollowerWebSocketReadiness(): void
    {
        if (Hilos::$cluster?->leadership()->leaderWebSocketOpen() === true) {
            $this->openReadyWebSocket();
            return;
        }

        $now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
        $waited = $now - ($this->readinessWaitSince ?? $now);
        $leaderId = Hilos::$cluster?->leadership()->leaderId() ?? 'none';
        if ($this->readinessTimeout !== null && $waited >= $this->readinessTimeout) {
            Logger::error(sprintf(
                'WebSocket readiness timed out after %.0fs; opening degraded, the leader never said its WebSocket is open (leader: %s)',
                $waited,
                $leaderId,
            ));
            $this->openReadyWebSocket();
            return;
        }

        $lastLog = $this->lastReadinessLogAt ?? $this->readinessWaitSince ?? $now;
        if ($now - $lastLog >= self::READINESS_LOG_INTERVAL) {
            $this->lastReadinessLogAt = $now;
            Logger::error(sprintf(
                'WebSocket not opened: waited %.0fs for the leader to open its WebSocket (leader: %s)',
                $waited,
                $leaderId,
            ));
        }
        $this->armReadinessDeadline();
    }

    /**
     * Arms only the next real log/optional timeout; unrelated facts keep the same deadline.
     *
     * @throws EventLoopException When the native deadline cannot be armed
     */
    private function armReadinessDeadline(): void
    {
        if ($this->readinessWaitSince === null) {
            return;
        }
        $deadline = ($this->lastReadinessLogAt ?? $this->readinessWaitSince) + self::READINESS_LOG_INTERVAL;
        if ($this->readinessTimeout !== null) {
            $deadline = min($deadline, $this->readinessWaitSince + $this->readinessTimeout);
        }
        $this->readinessTimer?->armAt($deadline);
    }

    /**
     * Opens once and records the fact for any future leader heartbeat.
     *
     * @throws SocketException When opening the WebSocket server fails
     */
    private function openReadyWebSocket(): void
    {
        $this->startWebSocketServer();
        $this->webSocketStarted = true;
        $this->detachReadinessEventLoop();
        Hilos::$cluster?->noteWebSocketOpen();
    }

    /**
     * Logs a stuck startup at most once per READINESS_LOG_INTERVAL.
     *
     * @param list<string> $pending Required agent ids still not started
     * @param float $waited Seconds elapsed since the readiness wait began
     */
    private function logReadinessStuck(array $pending, float $waited): void
    {
        $now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
        $lastLog = $this->lastReadinessLogAt ?? $this->readinessWaitSince ?? $now;
        if ($now - $lastLog < self::READINESS_LOG_INTERVAL) {
            return;
        }

        $this->lastReadinessLogAt = $now;
        Logger::error(sprintf(
            'WebSocket not opened: waited %.0fs for startup agents to report ready: %s',
            $waited,
            implode(', ', $pending),
        ));
    }

    /**
     * Register server socket in event loop
     *
     * @param ServerInterface $server Server instance
     * @throws EnvException When the coordinator binding cannot read cluster configuration
     * @throws ClusterDisabledException When the enabled cluster loses its configuration
     * @throws ClusterConfigurationException When the node identity cannot be initialized
     * @throws EventLoopException When a server accept watch cannot be installed
     */
    protected function registerServerSocket(ServerInterface $server): void
    {
        if ($this->nativeOwnersRetired) {
            return;
        }
        if ($server instanceof WorkerServer || $server instanceof PeerServer) {
            $server->attachEventLoop($this->eventLoop);
        }
        if ($server instanceof PeerServer) {
            $this->bindReadinessCoordinator();
            $this->bindLeaderPageRecovery();
        }
        $socket = $server->getSocket();
        if ($socket === null) {
            return;
        }

        // Register server socket for accept events
        $this->eventLoop->registerRead($socket, function($socket, $flags) use ($server) {
            $this->onServerAccept($server, $socket);
        });
    }

    /**
     * Handle server accept event
     *
     * @param ServerInterface $server Server instance
     * @param resource $socket Server socket
     */
    protected function onServerAccept(ServerInterface $server, $socket): void
    {
        if ($this->nativeOwnersRetired) {
            return;
        }
        try {
            $client = $server->acceptConnection();
            if ($client === null) {
                return;
            }

            // If it's HttpClient and we have a router, set it
            if ($this->httpRouter !== null && method_exists($client, 'setRouter')) {
                $client->setRouter($this->httpRouter);
            }

            // acceptConnection() already bound this client's guarded loop portion.
        } catch (Throwable $e) {
            // Log exception in server accept handler
            $this->logException(
                sprintf("Error in server accept handler for %s: %s in %s:%d - %s",
                    $server->getServerName(),
                    get_class($e),
                    basename($e->getFile()),
                    $e->getLine(),
                    $e->getMessage()
                )
            );

            $this->reportContainedFailure(new ContainedFailure(
                MasterFailureUnit::CONNECTION_ACCEPT,
                $server->getServerName(),
                $e
            ));
            // Don't rethrow - continue processing other connections
        }
    }

    /**
     * Register client socket in event loop
     *
     * @param ServerInterface $server Server instance
     * @param ClientInterface $client Client instance
     * @throws SocketTlsHandshakeException When a live TLS session is rebound to another native base
     * @throws EventLoopException When a client protocol deadline cannot bind to the native loop
     * @throws HilosException When a late terminal client fails to announce its close
     */
    protected function registerClientSocket(ServerInterface $server, ClientInterface $client): void
    {
        if ($this->nativeOwnersRetired) {
            $server->dropClient($client);
            return;
        }
        if ($server instanceof WorkerServer && $client instanceof WorkerClient) {
            // AbstractServer attaches a new client after appending its monotonic transport slot.
            $slot = array_key_last($server->getClients());
            if ($slot !== null && $server->isCurrentClient($slot, $client)) {
                $this->watchWorkerReplicaFreezePreparations($server, $slot, $client);
            }
        }
        $socket = $client->getSocket();
        if ($socket === null) {
            return;
        }

        $client->attachEventLoop($this->eventLoop, function () use ($server, $client): void {
            $this->onClientRead($server, $client);
        });
    }

    /**
     * Handle client read event
     *
     * @param ServerInterface $server Server instance
     * @param ClientInterface $client Client instance
     */
    protected function onClientRead(ServerInterface $server, ClientInterface $client): void
    {
        if ($this->nativeOwnersRetired) {
            return;
        }
        try {
            $client->read();
            $client->onTick();

            // Write any pending data from write buffer
            $client->write();

            // Check if client should be closed
            if ($client->shouldClose()) {
                AbstractServer::dropClientAfterIo($server, $client);
            }
        } catch (RandomException $exception) {
            // Record the first refusal before cleanup, which can run another peer callback.
            $this->requestEntropyStop($exception);
            $this->discardClient($server, $client);
        } catch (Throwable $e) {
            // Log exception and close client connection on error. The line goes through
            // the shared writer rather than logException(), which would make an error of
            // every failure: the same refusal reaching the other reader of this client
            // (AbstractServer::onTick()) has always been told apart by what it is, and
            // which of the two paths a connection is read by says nothing about that.
            ClientReadFailureLog::write(
                $server->getServerName(),
                ClientReadFailureLog::READER_EVENT_LOOP,
                $e,
                hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND
            );

            // The other reader of the same connection reports the same card, so a project
            // counting connection failures does not have to know which path caught one.
            $this->reportContainedFailure(new ContainedFailure(
                MasterFailureUnit::CONNECTION,
                ClientReadFailureLog::connectionAddress($server->getServerName(), $client),
                $e
            ));

            $refusal = $this->discardClient($server, $client);
            if ($refusal !== null) {
                $this->requestEntropyStop($refusal);
            }
        }
    }

    /**
     * Takes a departing client's socket off the master's watch, ahead of its close.
     *
     * Implements {@see ClientSocketDetacher}, and after this is the only place the loop
     * is asked to forget a client socket: the exit paths reach it through the server's
     * door and none of them names the loop. A client already closed, or one that never
     * reached the watch - an outgoing peer link, say - falls out on the null check.
     *
     * @param ClientInterface $client Client whose socket is about to be closed
     */
    public function detachClientSocket(ClientInterface $client): void
    {
        $client->detachEventLoop();
        if ($client instanceof WebSocketClient) {
            $this->cancelPendingPageDeliveries($this->directSignalDispatch(null), $client->acceptKey);
        } elseif ($client instanceof WorkerClient && isset($this->rtReplicaFreezeWorkers[$client])) {
            // The ready portion runs after dropClient has removed this exact slot.
            $this->wakeUnarmedRtReplicaFreezeRetry();
        }
        $socket = $client->getSocket();
        if ($socket !== null) {
            $this->eventLoop->unregister($socket);
        }
    }

    /**
     * Drops a client the manager is done with, through the server's one exit door.
     * A caller already stopping for an earlier entropy refusal keeps that reason.
     *
     * @param ServerInterface $server Server the client belongs to
     * @param ClientInterface $client Client to discard
     * @return ?RandomException Entropy refusal during cleanup, if any
     */
    private function discardClient(ServerInterface $server, ClientInterface $client): ?RandomException
    {
        try {
            AbstractServer::dropClientAfterIo($server, $client);
        } catch (RandomException $refusal) {
            return $refusal;
        } catch (Throwable) {
            // An ordinary cleanup failure belongs to the already failed connection.
        }
        return null;
    }

    /**
     * Claims only TERM/INT/HUP on the master's base, before spawning any worker.
     * Native/deferred callbacks remember facts; lifecycle hooks run under the manager guard.
     *
     * @throws EventLoopException When a control watch or its installation mask fails
     */
    protected function setupSignalHandlers(): void
    {
        if ($this->processSignalsAttached) {
            return;
        }
        if (!pcntl_sigprocmask(SIG_BLOCK, self::MASTER_PROCESS_SIGNALS, $originalMask)) {
            throw new EventLoopException('Cannot block signals while installing the master controls.');
        }
        $this->processSignalsAttached = true;
        $owner = WeakReference::create($this);
        try {
            foreach (self::MASTER_PROCESS_SIGNALS as $signal) {
                $this->eventLoop->registerSignal($signal, static function (int $received) use ($owner): void {
                    $manager = $owner->get();
                    if ($manager !== null && $manager->processSignalsAttached) {
                        $manager->pendingProcessSignals[$received] = true;
                    }
                });
            }
        } catch (Throwable $failure) {
            $this->detachMasterProcessSignals();
            throw $failure;
        } finally {
            if (!pcntl_sigprocmask(SIG_SETMASK, $originalMask)) {
                $this->detachMasterProcessSignals();
                throw new EventLoopException('Cannot restore the signal mask after installing the master controls.');
            }
        }
    }

    /**
     * Process event loop for all registered servers
     *
     * Handles epoll events for all registered servers.
     * Automatically manages server lifecycle and client connections.
     *
     * @throws SocketException When a server socket cannot be created, bound or listened on
     * @throws HilosException Whatever the concrete server's start hook raises
     */
    protected function processEventLoop(): void
    {
        // Start servers if not running (registers them in event loop)
        $this->startServers();

        // Server startup can create owners and durable facts after the preceding reconciliation.
        $this->reconcileMasterWaitSources();
        if (!$this->shouldContinueRunning()) {
            return;
        }
        try {
            if (!$this->nativeWaitEnabled || $this->hasRunnableMasterWork()) {
                $this->eventLoop->tick();
            } else {
                $this->eventLoop->runOnce();
            }
        } catch (EventLoopPollException $failure) {
            $this->nativeBaseFailed = true;
            throw $failure;
        } catch (RandomException $exception) {
            $this->requestEntropyStop($exception);
        }
    }

    /**
     * Wakes the native poll without moving dispatch ahead of source and ownership announcements.
     * Its ready ticket carries no delivery callback; the existing guarded phase performs the drain.
     */
    private function attachSignalDispatchEventLoop(): void
    {
        $peers = $this->findPeerServer();
        $peers?->setRtClaimRefusalCleanup($this->deliveryCleanup());
        $this->signalDispatcher()->attachEventLoop($this->eventLoop, $this->findWorkerServer(),
            $this->agentManagerDaemon, $peers);
        $this->wakeRetirementRemainder();
        $this->armRtReplicaFreezeRetry();
    }

    /** Releases only dispatch native bindings, keeping its retained progress. */
    private function detachSignalDispatchEventLoop(): void
    {
        $this->detachRtReplicaFreezeRetry();
        $this->signalDispatcher?->detachEventLoop();
    }

    /** Stops the native timer and fallback while leaving source FIFO progress to its owner. */
    private function detachRtReplicaFreezeRetry(): void
    {
        $this->rtReplicaFreezeWake?->close();
        $this->rtReplicaFreezeWake = null;
        $this->rtReplicaFreezeRetryRequested = false;
        $this->rtReplicaFreezeTimer?->close();
        $this->rtReplicaFreezeTimer = null;
    }

    /** Moves the existing exclusive FIFO binding only when its actual source owner changes. */
    private function bindSourceInterestDeliverySources(): void
    {
        $peers = $this->findPeerServer();
        if ($this->signalDispatcher?->isAttached()) {
            $peers?->setRtClaimRefusalCleanup($this->deliveryCleanup());
        }
        $this->signalDispatcher?->bindSourceInterestDeliverySources($this->agentManagerDaemon, $peers);
    }

    /** Cues independent leader-page recovery when its router basis changes. */
    public function noteSignalRouterChanged(): void
    {
        if ($this->leaderPageRecoveryOwner !== null && $this->leaderPageRecoveryBasisRouter?->get() !== Hilos::$sr) {
            $this->leaderPageRecoveryReady = true;
            $this->leaderPageRecoveryWork?->markReady();
        }
    }

    /**
     * Final departure releases this master's payloads and debt; a temporary loop detach keeps them.
     *
     * @throws Throwable First disposal failure, after all independent retained owners have cleared
     */
    private function discardSignalDispatch(): void
    {
        $this->rtReplicaFreezeRetries = null;
        $this->rtReplicaPreparing = [];
        $this->rtReplicaPreparationPositions = null;
        $this->rtReplicaHandoverRegistrations = [];
        $this->rtReplicaHandoverThaws = [];
        $this->rtReplicaFreezeWorkers = null;
        $this->rtReplicaDepartures = null;
        $this->rtReplicaFreezeChannels = null;
        $failure = null;
        try {
            $this->detachRtReplicaFreezeRetry();
        } catch (Throwable $disposalFailure) {
            $failure = $disposalFailure;
        }
        try {
            $this->signalDispatcher?->discard();
        } catch (Throwable $disposalFailure) {
            $failure ??= $disposalFailure;
        }
        try {
            $this->detachReHydrateEventLoop();
        } catch (Throwable $disposalFailure) {
            $failure ??= $disposalFailure;
        }
        try {
            $this->detachLeaderPageRecoveryEventLoop();
        } catch (Throwable $disposalFailure) {
            $failure ??= $disposalFailure;
        }
        foreach (['leaderPageRecovery', 'leaderPageRecoveryAddresses', 'leaderPageRecoveryBasisOwner',
            'leaderPageRecoveryBasisRouter', 'leaderPageRecoveryRevision', 'reHydrateContinuation', 'reHydrateContinuationRound'] as $field) {
            try {
                $this->$field = null;
            } catch (Throwable $disposalFailure) {
                $failure ??= $disposalFailure;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Each portion stays in the current guarded phase and checks the monotonic budget,
     * so queued work gains throughput without starving the next I/O pass.
     *
     * Every round opens a fresh RT work share: the lanes divide a round between them, and the
     * deadline bounds the pass. A share opened once per pass ran out on one streamed operation
     * and left the rest of the pass idle, so a busy writer outran the stream (HIL-2056). The
     * round's retirement share advances what the process arena's shared queue holds - releases
     * no write door retired itself - in portions. The rounds go on for it as for runnable signals,
     * and a remainder the deadline leaves cues the next pass ({@see self::wakeRetirementRemainder()}).
     * It stays out of {@see self::hasRunnableSignalDispatch()}: {@see self::dispatchSignals()}
     * does not retire, so a caller that walks the dispatch until that predicate clears never ends.
     * The pass first - once, before its rounds - retires a bounded portion of what the queue holds
     * beyond its bounds, by count and by volume ({@see RtRowArena::retireExcess()}): agents stopping
     * and starting by the dozen release far more between two passes than the shares retire, and the
     * backlog took the master past its memory limit. The portion is bounded because the excess grows
     * with the burst; what it leaves keeps the queue pending, and so the next pass cued.
     *
     * @throws InvalidArgumentException When an internally produced signal cannot be named
     * @throws EnvException When destination configuration is invalid
     * @throws ClusterConfigurationException When a named-node destination cannot resolve its node
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    private function dispatchSignalsWithinBudget(): void
    {
        RtRowArena::process()->retireExcess();
        $deadline = hrtime(true) + self::SIGNAL_DISPATCH_BUDGET_NS;
        do {
            $this->rtWork->beginPass();
            $this->dispatchSignals();
            RtNativeRetirement::advanceProcessShare($this->rtWork->budget(RtWorkLane::Retire));
        } while (hrtime(true) < $deadline && ($this->hasRunnableSignalDispatch() || RtNativeRetirement::processHasPending()));
        $this->wakeRetirementRemainder();
    }

    /** Retired masters cannot bind a new held-source generation. */
    private function bindParkedSignalOwners(): void
    {
        if (!$this->nativeOwnersRetired) {
            $this->signalDispatcher()->bindParkedSignalOwners($this->findWorkerServer());
        }
    }

    /**
     * Dispatch accumulated signals
     *
     * Advances a bounded portion after source and ownership announcements. Native callbacks
     * only cue this same phase; direct/manual entry uses its same retained progress.
     *
     * @throws InvalidArgumentException When a signal this walk queues cannot be named - the
     *     unsubscribe of a replaced subscription, or a refusal answering a command
     * @throws EnvException When resolving a destination reads cluster configuration and it is invalid
     * @throws ClusterConfigurationException When a node-addressed agent signal reads the local node
     *     id and cluster mode is on with a missing or invalid node config
     * @throws EventLoopException When the next restart caller deadline cannot be armed or canceled
     */
    private function dispatchSignals(): void
    {
        $this->bindParkedSignalOwners();
        $this->signalDispatcher()->prepareDispatch();
        $commandServer = null;
        foreach ($this->servers as $server) {
            if ($server instanceof CommandServer) {
                $commandServer = $server;
                break;
            }
        }
        try {
            $this->signalDispatcher()->dispatch(
                $this->findWorkerServer(), $this->findWebSocketServer(), $commandServer,
                $this->findHttpServer(), $this->findPeerServer(), $this->shutdownStartTime !== null,
            );
        } finally {
            $this->wakeSignalDispatchRemainder();
        }
    }

    /**
     * Capture each exact owner/generation and the independent final-browser boundary once.
     *
     * @throws LogicException When a new prefix cannot capture its original intake
     */
    private function captureSignalDispatchPrefixes(): void
    {
        $this->signalDispatcher()->captureSignalDispatchPrefixes($this->findWorkerServer(), $this->shutdownStartTime !== null);
    }

    /**
     * @param ?WorkerServer $workers Exact worker stop owner, absent for the independent browser boundary
     * @param ?int $generation Its captured stop generation
     * @return SignalDispatchPrefix Finite metadata debt, including already active physical work
     * @throws LogicException When a prefix cannot capture its original intake
     */
    private function newSignalDispatchPrefix(?WorkerServer $workers = null, ?int $generation = null): SignalDispatchPrefix
    {
        return $this->signalDispatcher()->newSignalDispatchPrefix($workers, $generation);
    }

    /** @return bool Actual ready continuations; blocked identity/start/placement occupancy is excluded */
    private function hasRunnableSignalDispatch(): bool
    {
        return $this->signalDispatcher()->hasRunnableSignalDispatch($this->findWorkerServer());
    }

    /** Re-cues only runnable retained work; the ready callback never delivers a frame. */
    private function wakeSignalDispatchRemainder(): void
    {
        $this->signalDispatcher()->wakeRemainder($this->findWorkerServer());
    }

    /**
     * Re-cues the dispatch phase while the process arena's shared retirement has portions left.
     * Each round retires on a positive share, so a cued pass always moves the queue on.
     */
    private function wakeRetirementRemainder(): void
    {
        if (RtNativeRetirement::processHasPending()) {
            $this->signalDispatcher?->markReady();
        }
    }

    /**
     * @param Closure(SignalDispatch): Generator<int, void> $work Finite work bound to its created lifetime
     * @param ?SignalDispatch $origin Exact causal owner; null starts an independent root
     * @param ?string $peerApplyContext Original peer warning context
     * @param ?RtReplicaConfirmation $rtConfirmation Original receipt interval
     * @param bool $workerLifecycle Whether a live master queues this worker or placement fact for dispatch
     * @param ?PeerRequestReply $peerReply Original answer owned by this addressed delivery effect
     * @param bool $defer Whether admission leaves the first portion for the dispatch pass
     */
    private function queueSignalEffectInDispatch(
        Closure $work, ?SignalDispatch $origin, ?string $peerApplyContext = null, ?RtReplicaConfirmation $rtConfirmation = null,
        bool $workerLifecycle = false, ?PeerRequestReply $peerReply = null, bool $defer = false,
    ): void {
        $effect = $this->signalDispatcher()->queueSignalEffect(
            $work, $origin, $peerApplyContext, $rtConfirmation, $workerLifecycle,
        );
        $effect->peerReply = $peerReply;
        if ($peerReply !== null) {
            $cursor = WeakReference::create($effect);
            $peerReply->onSignalWithdrawal(static fn () => $cursor->get()?->cancel());
        }
        if (!$defer && ($origin === null || $origin->isDirect()) && (!$workerLifecycle || !$this->signalDispatcher()->isAttached())) {
            $this->signalDispatcher()->advanceInitialSignalEffect($effect);
        }
        $this->signalDispatcher?->markReady();
    }

    /** @return DeliveryCleanup Existing guarded effects, without a strong callback retaining this manager */
    public function deliveryCleanup(): DeliveryCleanup
    {
        return $this->signalDispatcher()->deliveryCleanup();
    }

    /**
     * @param SignalDispatch $dispatch Exact signal lifetime
     * @param ?WebSocketServer $webSocketServer Owning local browser server
     * @return Generator<int, void> One bounded lookup, cached only for this signal
     */
    public function resolveSignalClient(SignalDispatch $dispatch, ?WebSocketServer $webSocketServer): Generator
    {
        $signal = $dispatch->getSignal();
        if ($signal === null) {
            return;
        }
        $dispatch->clientAcceptKey = $signal->data instanceof WebSocketAcceptKeySignalDTO
            ? $signal->data->getAcceptKey()
            : ($signal->data instanceof WebSocketSignalData ? $signal->data->targetAcceptKey : null);
        if ($dispatch->release !== null && !$dispatch->release->localOnly
            && $signal->data instanceof WebSocketActionSignalDTO && $signal->data->pageSubscriptionProof !== null) {
            $dispatch->clientServer = $webSocketServer;
            $dispatch->clientTarget = $dispatch->release->actionClientTarget;
            $dispatch->clientResolved = true;
        } elseif ($webSocketServer !== null && $dispatch->clientAcceptKey !== null) {
            $dispatch->clientServer = $webSocketServer;
            $dispatch->clientTarget = yield from $this->clientLookup($dispatch, $webSocketServer, $dispatch->clientAcceptKey);
            $dispatch->clientResolved = true;
        }
    }

    /**
     * @param SignalDispatch $dispatch Original lifetime
     * @param bool $wasParked Whether identity admission already completed
     * @param WorkerServer $workerServer Worker transport
     * @param ?WebSocketServer $webSocketServer Browser transport
     * @param ?PeerServer $peerServer Peer transport
     * @return Generator<int, void, void, SignalDispatchPhase> Preparation or an early terminal outcome
     * @throws Throwable When subscription preparation or shared apply fails
     */
    public function prepareSignalDispatch(
        SignalDispatch $dispatch, bool $wasParked, WorkerServer $workerServer,
        ?WebSocketServer $webSocketServer, ?PeerServer $peerServer,
    ): Generator
    {
        $signal = $dispatch->getSignal();
        if ($signal === null) {
            return SignalDispatchPhase::Terminal;
        }
        if ($signal instanceof ProtectedModeWorkerDispatch) {
            $signal->send();
            return SignalDispatchPhase::Terminal;
        }
        // Sync signals: always send to workers and daemon
        $syncTypes = [
            SignalTypeConstants::DB_SYNC_CREATED,
            SignalTypeConstants::DB_SYNC_UPDATED,
            SignalTypeConstants::DB_SYNC_DELETED,
            SignalTypeConstants::DB_SYNC_CLEARED,
            SignalTypeConstants::DB_REHYDRATE,
            SignalTypeConstants::RT_SYNC_CREATED,
            SignalTypeConstants::RT_SYNC_UPDATED,
            SignalTypeConstants::RT_SYNC_DELETED,
        ];

        if ($this->isAbandonedPageDelivery($dispatch, $signal) || $this->isStalePageRecovery($dispatch, $signal)) {
            return SignalDispatchPhase::Terminal;
        }
        $signal = $this->bindPageCompletionOutcome($dispatch, $signal);
        $dispatch->replaceSignal($signal);
        $this->acceptPageDeliveryControl($dispatch, $signal);

        if ($signal->signalName->getName() === HilosSignalConstants::HILOS_UPLOAD_OWNER_CHECK_RESULT && $signal->isAgentSend()
            && $signal->signalSource->getType() === HilosAgentType::HILOS_UPLOADS && $signal->localSend !== null) {
            $finish = static function (PeerRequestOutcome $result) use ($signal): void {
                $refusal = $result->reason === null ? null : new DeliveryRefusal($result->reason, $result->until);
                $signal->localSend->finish(HilosAgentType::HILOS_UPLOADS, $signal->signalName->getName(),
                    SignalSource::DAEMON, $result->outcome, $refusal);
                $signal->localSend->endRoute();
            };
            if ($this->uploadMemory === null) {
                $finish(new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
            } else {
                $this->uploadMemory->returnOwnerResult($signal, $finish);
            }
            return SignalDispatchPhase::Terminal;
        }

        if ($signal->signalType->getType() === SignalTypeConstants::UPLOAD_CREDIT_REQUEST) {
            if ($signal->signalSource->getSource() === SignalSource::WEBSOCKET
                && $signal->data instanceof UploadCreditRequestSignalData) {
                $this->uploadMemory?->requestCredit($signal->data);
            }
            return SignalDispatchPhase::Terminal;
        }

        if (!$wasParked && $this->parkUntilIdentified($signal)) {
            return SignalDispatchPhase::Terminal;
        }

        if ($this->refusePageInstanceMove($signal)) {
            return SignalDispatchPhase::Terminal;
        }

        $dispatch->phase = SignalDispatchPhase::Preparation;
        yield;

        // Update subscriptions BEFORE routing (routing may depend on current subscriptions)
        yield from $this->subscriptionPreparation($dispatch, $signal);
        if (!$dispatch->hasWork()) {
            return SignalDispatchPhase::Terminal;
        }

        if ($signal->signalType->getType() === SignalTypeConstants::DB_REHYDRATE) {
            yield from $this->reHydrateDelivery($workerServer, $peerServer,
                self::syncSignalData($signal->data, DbReHydrateSignalData::class),
                function () use ($signal): void { $this->handleDaemonSignal($signal); });
            yield from $this->peerAnnouncementDelivery($peerServer, function () use ($peerServer, $signal, $dispatch): void {
                $this->broadcastRtSyncToPeers($peerServer, $signal, $dispatch);
                $this->broadcastDbSyncToPeers($peerServer, $signal);
            });
        } elseif (in_array($signal->signalType->getType(), $syncTypes, true)) {
            // A worker's write lifts the mark here at once, and the readers are told behind the write.
            // The router's local publication does not confirm its subject is reachable;
            // that row stays stale until the peer handshake (HIL-876).
            $thawed = [];
            if ($signal->data instanceof RtSyncSignalDataInterface
                && $signal->data->collectionKey !== StateHilosClusterNode::RT_COLLECTION
                && $signal->data->collectionKey !== StateProtectedModeRuntime::RT_ITEM) {
                $thawed = $this->liftStaleness($signal->data->collectionKey, [$signal->data->stateId]);
                $this->agentManagerDaemon->rtReplicaOriginMap()->forget($signal->data->collectionKey, $signal->data->stateId);
            }
            if ($signal->data instanceof RtSyncSignalDataInterface) {
                // The workers' streams and this master's copy take an RT write in one step, as a
                // peer's write is taken ({@see self::applyRemoteRtSync()}): the snapshot a worker is
                // handed is cut from the copy, and a cut between the two - a copy confirmed on the
                // effect turn, an interest read off a link - would miss a write its stream already
                // carries or a reader the walk had passed, for good (HIL-1817).
                $this->sendSyncToWorkers($workerServer, $signal, origin: $dispatch);
                $this->thawOnWorkers($signal->data->collectionKey, $thawed);
            } else {
                yield from $this->syncFrameDelivery($workerServer, $signal);
            }
            $this->handleDaemonSignal($signal);
            yield from $this->peerAnnouncementDelivery($peerServer, function () use ($peerServer, $signal, $dispatch): void {
                $this->broadcastRtSyncToPeers($peerServer, $signal, $dispatch);
                $this->broadcastDbSyncToPeers($peerServer, $signal);
            });
            // A write a worker streamed is answered now: applied here and its further delivery queued.
            if ($signal->data instanceof RtSyncSignalDataInterface) {
                RtSyncStreamSettle::settle($signal->data, true, $dispatch);
            }
        }

        // The access re-decision announcement is fanned out and nothing more (HIL-644): the
        // master resolves nobody and does not apply the fact to itself. It tells its workers
        // and every peer, including slaves, because the subscription mirror lives in the
        // worker of the node serving the page's agent (HIL-1306).
        if ($signal->signalType->getType() === SignalTypeConstants::PAGE_ACCESS_REASSESS_USER) {
            if ($signal->data instanceof PageAccessReassessUserSignalData) {
                yield from $this->workerFrameDelivery(
                    $workerServer,
                    new WorkerPageAccessReassessMessageDTO($signal->data->userId),
                );
                yield from $this->peerAnnouncementDelivery($peerServer,
                    fn() => $this->announcePageAccessReassessToPeers($peerServer, $signal));
            } else {
                Logger::error(
                    'dispatchSignals - access re-decision carries invalid data: ' . get_class($signal->data),
                );
            }
        }

        // Its by-connection twin is fanned out on exactly the same terms (HIL-652). Order is
        // what makes it correct: the runtime write that un-points the connections was queued
        // ahead of it and is drained ahead of it, so every worker already holds "this
        // connection belongs to nobody" by the time it is asked to re-judge.
        if ($signal->signalType->getType() === SignalTypeConstants::PAGE_ACCESS_REASSESS_CONNECTIONS) {
            if ($signal->data instanceof PageAccessReassessConnectionsSignalData) {
                yield from $this->workerFrameDelivery(
                    $workerServer,
                    new WorkerPageAccessReassessConnectionsMessageDTO($signal->data->acceptKeys),
                );
                yield from $this->peerAnnouncementDelivery($peerServer,
                    fn() => $this->announcePageAccessReassessToPeers($peerServer, $signal));
            } else {
                Logger::error(
                    'dispatchSignals - by-connection re-decision carries invalid data: ' . get_class($signal->data),
                );
            }
        }

        // A group leave-all was applied to this master's registry when the worker's frame
        // arrived (HIL-1284); what is left is the fan-out. Every OTHER worker of the node
        // clears its mirror - the sender cleared its own before sending, and may have joined
        // again since - and every other node clears its registry and its workers' mirrors,
        // because a membership is written on the master of the node whose agent admitted the
        // join, not the node holding the socket.
        if ($signal->signalType->getType() === SignalTypeConstants::GROUP_LEAVE_ALL) {
            if ($signal->data instanceof GroupLeaveAllSignalData) {
                yield from $this->workerFrameDelivery(
                    $workerServer,
                    new WorkerGroupLeaveAllDTO(new GroupLeaveAllSignalData($signal->data->acceptKeys)),
                    exceptWorkerIndex: $signal->data->exceptWorkerIndex,
                );
                yield from $this->peerAnnouncementDelivery($peerServer,
                    fn() => $this->announceGroupLeaveAllToPeers($peerServer, $signal->data->acceptKeys));
            } else {
                Logger::error('dispatchSignals - group leave-all carries invalid data: ' . get_class($signal->data));
            }
        }

        // The by-session criterion ends here, in the one process that can answer it (HIL-911):
        // which sockets carry a session is known where they were accepted. The session becomes
        // the accept keys of this node's connections, and the workers are handed the
        // by-connection frame above - the question each of them already answers against its own
        // subscription mirror. The keys it finds also go to every other node as a
        // by-connection announcement (HIL-1306). No local connection means no announcement.
        if ($signal->signalType->getType() === SignalTypeConstants::PAGE_ACCESS_REASSESS_SESSION) {
            if ($signal->data instanceof PageAccessReassessSessionSignalData) {
                $acceptKeys = [];
                if ($webSocketServer !== null) {
                    $acceptKeys = yield from $this->sessionAcceptKeyCandidates($webSocketServer, $signal->data->sessionTokenHash);
                }
                if ($acceptKeys !== []) {
                    yield from $this->workerFrameDelivery($workerServer, new WorkerPageAccessReassessConnectionsMessageDTO($acceptKeys));
                    yield from $this->peerAnnouncementDelivery($peerServer,
                        fn() => $this->announcePageAccessReassessToPeers($peerServer, new SignalDTO(
                            new SignalSource(SignalSource::DAEMON),
                            new SignalType(SignalTypeConstants::PAGE_ACCESS_REASSESS_CONNECTIONS),
                            new SignalName(SignalConstants::PAGE_ACCESS_REASSESS_CONNECTIONS),
                            new PageAccessReassessConnectionsSignalData($acceptKeys),
                        )));

                }
            } else {
                Logger::error(
                    'dispatchSignals - by-session re-decision carries invalid data: ' . get_class($signal->data),
                );
            }
        }

        if ($signal->signalName->getName() === HilosSignalConstants::HILOS_UPLOAD_CANCEL && $signal->data instanceof WebSocketActionSignalDTO
            && $signal->signalSource->getSource() === SignalSource::WEBSOCKET && $signal->signalType->getType() === SignalTypeConstants::ACTION
            && $dispatch->clientTarget?->getClient() !== null) {
            $this->uploadMemory?->rememberCancel($signal->data);
        }
        if ($signal->signalName->getName() === HilosSignalConstants::HILOS_UPLOAD_INIT && $signal->data instanceof WebSocketActionSignalDTO
            && $signal->signalSource->getSource() === SignalSource::WEBSOCKET && $signal->signalType->getType() === SignalTypeConstants::ACTION
            && $dispatch->clientTarget?->getClient() !== null
            && (Hilos::appClass()::getAgentActionRoutes()[HilosSignalConstants::HILOS_UPLOAD_INIT] ?? null) === HilosAgentType::HILOS_UPLOADS) {
            $this->uploadMemory?->getUploadInput($signal->data->acceptKey);
            if ($this->uploadMemory?->rememberInit($signal->data) === false) {
                Hilos::$sr->queueSignal(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::WS_USER),
                    new SignalName(SignalConstants::ACTION_ERROR), PeerUploadActionReply::refusal($signal->data));
                return SignalDispatchPhase::Terminal;
            }
        }
        if (in_array($signal->signalName->getName(), [SignalConstants::ACTION_SUCCESS, SignalConstants::ACTION_ERROR], true)
            && $this->uploadMemory?->observeInitReply($signal) === false) {
            return SignalDispatchPhase::Terminal;
        }
        if ($signal->data instanceof WebSocketSignalData && $signal->data->data instanceof UploadStateSignalData
            && $this->uploadMemory?->acceptsUploadState($signal) === false) {
            return SignalDispatchPhase::Terminal;
        }
        return SignalDispatchPhase::Destinations;
    }

    /**
     * @param SignalDispatch $dispatch Original prepared lifetime
     * @throws EventLoopException When readiness or cron cannot be cued
     */
    public function beginSignalDestinations(SignalDispatch $dispatch): void
    {
        $signal = $dispatch->getSignal();
        $signalName = $signal->signalName->getName();
        $signalType = $signal->signalType->getType();

        // Handle workers ready signal internally (before routing to agents)
        if ($signalType === SignalTypeConstants::SYSTEM && $signalName === SignalConstants::WORKERS_READY) {
            $this->workersReady = true;
            $this->readinessWaitSince = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
            $this->wakeReadiness();
            $this->reconcileCronSchedule();
            Logger::info("Workers ready - cron jobs are now enabled");
        }
    }

    /**
     * @param SignalDispatch $dispatch Original routed lifetime
     * @param bool $hasDestination Whether the router produced a target
     * @throws InvalidArgumentException When an unserved refusal cannot be named
     * @throws InvalidFormatException When subscription recovery configuration is invalid
     */
    public function finishUnservedSignal(SignalDispatch $dispatch, bool $hasDestination): void
    {
        $signal = $dispatch->getSignal();
        $signalName = $signal->signalName->getName();
        $signalType = $signal->signalType->getType();

        if (!$hasDestination && $signal->signalSource instanceof PendingPageRecoverySource && $signal->signalSource->isCurrent()) {
            $signal->signalSource->complete();
        }
        if (!$hasDestination && $signal->signalSource instanceof PendingPageRefusalSource && $signal->signalSource->isCurrent()) {
            $signal->signalSource->complete();
        }

        if (!$hasDestination && $signalType === SignalTypeConstants::GROUP_SUBSCRIBE) {
            $this->refuseUnservedGroupSubscription($signal, $signalName);
        }

        if (!$hasDestination
            && in_array($signalType, [SignalTypeConstants::PAGE_SUBSCRIBE, SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION], true)
        ) {
            $this->refuseSignalSender($signal, null, $dispatch->peerOrigin !== null, new DeliveryRefusal(DeliveryRefusalReason::NoAgent));
        }

        if ($hasDestination && $dispatch->agentsDelivered === [] && $signal->localSend !== null && SignalDelivery::confirms($signal)) {
            $this->refuseSignalSender($signal, null, false, new DeliveryRefusal(DeliveryRefusalReason::NoAgent));
        }

        if (!$hasDestination && Hilos::$sr->expectsDestination($signal)) {
            // The router decides which signals require a declared route.
            $source = SignalSource::describe($signal->signalSource);
            if (SignalDelivery::of($signal) === SignalDelivery::Confirmed) {
                Logger::error("Signal {$signalName} (type {$signalType}) from {$source} has no destination"
                    . " - no route is declared for this signal name");
            }
            // A local refusal belongs to the socket captured by this dispatch.
            if ($signal->signalSource instanceof ActionRequestSource && !$signal->signalSource instanceof PeerActionRequestSource
                && $dispatch->clientResolved && $dispatch->clientTarget?->getClient() === null
            ) {
                return;
            }
            $this->refuseSignalSender($signal, null, $dispatch->peerOrigin !== null, new DeliveryRefusal(DeliveryRefusalReason::NoAgent));
        }
    }

    /**
     * @param SignalDispatch $dispatch Original lifetime and addressed agents
     * @param WorkerServer $workerServer Worker transport
     * @return Generator<int, void> Existing connection-close and subscription cleanup
     * @throws Throwable When final delivery fails
     */
    public function finishSignalDispatch(SignalDispatch $dispatch, WorkerServer $workerServer): Generator
    {
        $signal = $dispatch->getSignal();
        yield from $this->connectionCloseDelivery($dispatch, $workerServer, $signal, $dispatch->agentsDelivered);
        $this->forgetSubscriptionsAfterRouting($dispatch, $signal);
    }

    /**
     * @param SignalDispatch $dispatch Original reply lifetime
     * @param CommandReplyDestination $destination Original correlation
     * @param ?CommandServer $commandServer Local command transport
     * @param ?PeerServer $peerServer Peer transport
     * @throws ClusterConfigurationException When the command origin cannot be compared to this node
     * @throws ClusterDisabledException When the configured cluster cannot supply its identity
     * @throws EnvException When cluster configuration is invalid
     * @return Generator<int, void> Original waiter settlement or bounded peer delivery
     * @throws EventLoopException When a reply deadline cannot be canceled
     */
    public function deliverSignalCommandReply(
        SignalDispatch $dispatch, CommandReplyDestination $destination, ?CommandServer $commandServer, ?PeerServer $peerServer,
    ): Generator
    {
        $signal = $dispatch->getSignal();
        $signalName = $signal->signalName->getName();
        $source = $signal->signalSource;
        $returnRoute = null;
        $attemptId = $signal->meta[SignalDTO::COMMAND_ATTEMPT_ID] ?? null;
        if ($source instanceof LocalRequestSource && $signal->data instanceof CommandReplyDTO) {
            $source->deliver($signal->data);
            return;
        }
        if ($attemptId !== null) {
            $originNodeId = CommandReplyOrigins::attemptNode($attemptId);
            if ($originNodeId === null || (Hilos::$cluster?->isEnabled() && Hilos::$cluster->localNodeId() === $originNodeId)) {
                $this->deliverParkedCommand($signal, $attemptId);
                return;
            }
        } elseif ($source instanceof PeerCommandRefusalSource) {
            $returnRoute = $source->returnRoute;
            $originNodeId = $source->remoteOrigin;
            if ($originNodeId !== null && $returnRoute === null) {
                $this->commandReplyOrigins->take($destination->correlationId, microtime(true), $originNodeId);
            }
        } else {
            $originNodeId = $this->commandReplyOrigins->take($destination->correlationId, microtime(true));
        }
        if ($originNodeId !== null) {
            if ($returnRoute !== null && !$returnRoute()) {
                return;
            }
            if ($peerServer === null) {
                Logger::error("Peer command reply dropped: {$signalName} -> node {$originNodeId} - no peer server");
            } else {
                $delivered = false;
                yield from $peerServer->addressedDelivery($originNodeId,
                    function () use ($peerServer, $originNodeId, $signal, $returnRoute, &$delivered): void {
                        if ($returnRoute === null || $returnRoute()) {
                            $delivered = $peerServer->sendCommandReplyToNode($originNodeId, $signal);
                        }
                    });
                if (!$delivered) {
                    Logger::warning("Peer command reply dropped: {$signalName} -> node {$originNodeId} - peer send refused");
                }
            }
            return;
        }
        $reply = $signal->data;
        if ($reply instanceof CommandReplyDTO) {
            if ($this->pageAgentRestarts->hasWaiter($reply->correlationId)) {
                $this->pageAgentRestarts->acceptReply($reply);
                return;
            }
            if ($this->daemonNodeReportTestRequests->hasWaiter($reply->correlationId)) {
                $this->daemonNodeReportTestRequests->acceptReply($reply);
                return;
            }
            $commandServer?->deliver($destination->correlationId, $reply);
        }
    }

    /**
     * @param SignalDispatch $dispatch Original signal lifetime
     * @param WebSocketServer $server Exact owning browser server
     * @param Destination $destination One local browser address or fan-out marker
     * @return Generator<int, void> Shared frame preparation and bounded physical delivery
     * @throws InvalidFormatException When a matching completion reads an invalid delivery window
     */
    public function deliverSignalClient(SignalDispatch $dispatch, WebSocketServer $server, Destination $destination): Generator
    {
        yield;
        $signal = $dispatch->getSignal();
        if ($signal === null) {
            return;
        }
        if ($signal->signalName->getName() === SignalConstants::DELIVERY_COMPLETE) {
            if ($destination instanceof WebSocketDestination) {
                yield from $this->browserSignalDelivery($dispatch, $server, $signal, $destination);
            }
            return;
        }
        if (($signal->meta[PageHandoffIdentity::META_PROOF] ?? null) === PageHandoffIdentity::PROBE) {
            if ($destination instanceof WebSocketDestination) {
                try {
                    yield from $this->replyToPageHandoffProbe($dispatch, $destination->acceptKey, $signal);
                } catch (Throwable $failure) {
                    Logger::error('Local page handoff proof failed with ' . $failure::class);
                }
            }
            return;
        }
        if ($destination instanceof WebSocketDestination && isset($signal->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID])) {
            $target = yield from $this->clientLookup($dispatch, $server, $destination->acceptKey);
            if ($target?->getClient() !== null && Hilos::$sr->isCurrentClientDestination($destination)
                && (!$signal->signalSource instanceof PendingPageRefusalSource || $signal->signalSource->isCurrent())) {
                $this->sendSignalToWebSocketClient($dispatch, $server, $signal, $destination->acceptKey);
            }
            return;
        }
        if (!$dispatch->framePrepared) {
            $dispatch->frame = $this->prepareSignalFrame($signal);
            $dispatch->framePrepared = true;
        }
        if ($dispatch->frame === null) {
            return;
        }

        if ($destination instanceof WebSocketDestination) {
            if ($destination->acceptKey === '') {
                Logger::error('Accept key is missing in WebSocket destination');
                return;
            }
            yield from $this->clientFrameDelivery($dispatch, $server, $dispatch->frame,
                acceptKey: $destination->acceptKey, subscriptionDestination: $destination);
        } elseif ($destination instanceof AllClientsDestination) {
            yield from $this->clientFrameDelivery($dispatch, $server, $dispatch->frame,
                excludeAcceptKey: $destination->excludeAcceptKey, excludeSessionTokenHash: $destination->excludeSessionTokenHash);
        } elseif ($destination instanceof SessionClientsDestination) {
            yield from $this->clientFrameDelivery($dispatch, $server, $dispatch->frame, sessionTokenHash: $destination->sessionTokenHash);
        }
    }

    /**
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param WorkerServer $workerServer Worker transport
     * @param ?PeerServer $peerServer Peer transport
     * @param AgentAddressedDestination $destination One named agent
     * @param SignalDTO $signal Original envelope
     * @return Generator<int, void, void, AgentDeliveryOutcome> One existing delivery attempt and its domain outcome
     * @throws EnvException When delivery reads invalid cluster configuration
     * @throws Throwable When the delivery hook or predecessor cleanup fails
     */
    private function agentDestinationDelivery(
        SignalDispatch $dispatch,
        WorkerServer $workerServer,
        ?PeerServer $peerServer,
        AgentAddressedDestination $destination,
        SignalDTO $signal,
    ): Generator {
        return $this->signalDispatcher()->agentDestinationDelivery(
            $dispatch, $workerServer, $peerServer, $destination, $signal,
        );
    }

    /**
     * Send sync signal to all worker clients.
     *
     * @param WorkerServer $workerServer Worker server instance
     * @param SignalDTO $signal Signal DTO to send
     * @param ?string $originNodeId Node the write happened on, or null when it was this one
     * @param int $reHydrateRound Round the workers are to answer under; read by the re-hydrate arm alone
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     */
    private function sendSyncToWorkers(
        WorkerServer $workerServer,
        SignalDTO $signal,
        ?string $originNodeId = null,
        int $reHydrateRound = 0,
        ?SignalDispatch $origin = null,
    ): void {
        foreach ($this->syncFrameDelivery($workerServer, $signal, $originNodeId, $reHydrateRound, $origin) as $_) {
        }
    }

    /**
     * Builds the same worker frame before capturing its finite transport roster.
     *
     * @param WorkerServer $workerServer Owning worker server
     * @param SignalDTO $signal Existing DB or RT sync envelope
     * @param ?string $originNodeId Origin node, or null for a local write
     * @param int $reHydrateRound Existing re-hydrate round identity
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @return Generator<int, void> Captured worker delivery, or an empty walk for an unknown sync name
     */
    private function syncFrameDelivery(
        WorkerServer $workerServer,
        SignalDTO $signal,
        ?string $originNodeId = null,
        int $reHydrateRound = 0,
        ?SignalDispatch $origin = null,
    ): Generator {
        $signalName = $signal->signalName->getName();
        $rtData = match ($signalName) {
            SignalConstants::RT_SYNC_CREATED => self::syncSignalData($signal->data, RtSyncCreatedSignalData::class),
            SignalConstants::RT_SYNC_UPDATED => self::syncSignalData($signal->data, RtSyncUpdatedSignalData::class),
            SignalConstants::RT_SYNC_DELETED => self::syncSignalData($signal->data, RtSyncDeletedSignalData::class),
            default => null,
        };
        if ($rtData instanceof RtSyncSignalDataInterface) {
            return $this->workerRtSyncDelivery($workerServer, $rtData, $origin);
        }

        $dto = match ($signalName) {
            SignalConstants::DB_SYNC_CREATED => new WorkerDbSyncCreatedMessageDTO(
                self::syncSignalData($signal->data, DbSyncCreatedSignalData::class),
                $originNodeId,
            ),
            SignalConstants::DB_SYNC_UPDATED => new WorkerDbSyncUpdatedMessageDTO(
                self::syncSignalData($signal->data, DbSyncUpdatedSignalData::class),
                $originNodeId,
            ),
            SignalConstants::DB_SYNC_DELETED => new WorkerDbSyncDeletedMessageDTO(
                self::syncSignalData($signal->data, DbSyncDeletedSignalData::class),
                $originNodeId,
            ),
            SignalConstants::DB_SYNC_CLEARED => new WorkerDbSyncClearedMessageDTO(
                self::syncSignalData($signal->data, DbSyncClearedSignalData::class),
                $originNodeId,
            ),
            // The one sync-family frame with no collection to unwrap: the database was replaced
            // (HIL-479), and all the signal names is the agent waiting to hear that everybody
            // re-read it (HIL-436). The round number is the caller's rather than the signal's:
            // it is minted when the barrier opens, which happens one step above this call, and
            // it is what tells this announcement's answers from the previous one's (HIL-694).
            SignalConstants::DB_REHYDRATE => new WorkerDbReHydrateMessageDTO(
                self::syncSignalData($signal->data, DbReHydrateSignalData::class)->agentId,
                $reHydrateRound,
            ),
            default => null,
        };

        if ($dto === null) {
            return $this->emptySignalDelivery();
        }

        // Both halves are addressed by the collection the fact names (HIL-750). Naming one is
        // what a sync payload is, so the kinds are told apart by the RT half alone and the rest
        // of the family is the DB half. The one frame that belongs to no collection - the re-read
        // after a database swap - is outside the family and stays broadcast: there is no interest
        // it could be matched against, and every worker has to hear it.
        $sourceKind = match (true) {
            $signal->data instanceof RtSyncSignalDataInterface => SourceChange::KIND_RT,
            $signal->data instanceof SyncSignalDataInterface => SourceChange::KIND_DB,
            default => null,
        };

        return $this->workerFrameDelivery(
            $workerServer,
            $dto,
            $sourceKind,
            $signal->data instanceof SyncSignalDataInterface ? $signal->data->collectionKey : null,
        );
    }

    /**
     * Hands one RT write to the ordinary stream of every worker of this node that reads its
     * collection; the stream cuts it into parts and the worker answers it once applied.
     *
     * The same reader map as {@see self::workerFrameDelivery()}: a worker that has not said it
     * reads the collection holds nothing the write could land on.
     *
     * Every caller - {@see self::sendSyncToWorkers()} and {@see self::streamRtSyncToWorkers()} -
     * drains the walk whole, in one step: the write reaches the workers' streams and the master's
     * copy together, since a snapshot cut between the two would miss a write a stream already
     * carries (HIL-1817). Do not hand it to `yield from` for an RT write: that reopens the window.
     *
     * @param WorkerServer $server Owning worker server
     * @param RtSyncSignalDataInterface $data RT sync carrier
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @return Generator<int, void> Effect-free initial yield, then one worker link per yield; the
     *     callers do not spend a step on them, they drain the walk in one
     */
    private function workerRtSyncDelivery(WorkerServer $server, RtSyncSignalDataInterface $data, ?SignalDispatch $origin = null): Generator
    {
        return $this->walkWorkerRtSync($server->clientCandidates(), $data, $origin);
    }

    /**
     * @param WorkerClient $client Candidate worker connection
     * @param string $kind Source kind of the collection
     * @param string $collectionKey Collection named by the frame
     * @return bool Whether this connection has registered the index holding that interest
     */
    private function workerReadsCollection(WorkerClient $client, string $kind, string $collectionKey): bool
    {
        return $client->isRegistered() && $this->agentManagerDaemon->workerReaderMap()->holds(
            AgentManagerDaemon::workerHolderId($client->getWorkerIndex()), $kind, $collectionKey,
        );
    }

    /**
     * Hands the write to each reading worker's stream, one worker link per yield. The yields are
     * not steps of the master's work: every caller drains the walk whole (HIL-1817), see
     * {@see self::workerRtSyncDelivery()}.
     *
     * @param Generator<int, ?ClientInterface> $clients Original worker roster slots
     * @param RtSyncSignalDataInterface $data RT sync carrier, shared by every stream that takes it
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @return Generator<int, void> One worker link per yield after the initial yield, drained whole by the caller
     */
    private function walkWorkerRtSync(Generator $clients, RtSyncSignalDataInterface $data, ?SignalDispatch $origin = null): Generator
    {
        yield;
        foreach ($clients as $client) {
            if ($client instanceof WorkerClient && $this->workerReadsCollection($client, SourceChange::KIND_RT, $data->collectionKey)) {
                $client->rtSyncStream()->send($data, origin: $origin);
            }
            yield;
        }
    }

    /**
     * @param SignalDispatch $origin Operation owning this continuation
     * @param WorkerServer $workerServer Worker server instance
     * @param RtSyncSignalDataInterface $data RT sync carrier for every worker reading its collection
     */
    private function streamRtSyncToWorkers(WorkerServer $workerServer, RtSyncSignalDataInterface $data, SignalDispatch $origin): void
    {
        foreach ($this->workerRtSyncDelivery($workerServer, $data, $origin) as $_) {
        }
    }

    /**
     * Pumps one link's ordinary RT stream as work of this master's own FIFO: each step spends the
     * ordinary share of the current RT pass and gives the step up when it runs out. A wake while
     * the work is queued asks it for one more round instead of queuing a second one.
     *
     * Implements the wake the worker and peer servers hand their links' streams.
     *
     * @param RtSyncStreamChannel $channel Stream with work to do
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     */
    public function wakeRtSyncStream(RtSyncStreamChannel $channel, ?SignalDispatch $origin = null): void
    {
        if ($origin === null && $this->rtReplicaFreezeTimer !== null && isset($this->rtReplicaFreezeChannels[$channel])) {
            $this->wakeUnarmedRtReplicaFreezeRetry();
        }
        $this->rtSyncStreamWakes ??= new WeakMap();
        $wakes = ($this->rtSyncStreamWakes[$channel] ?? 0) + 1;
        $this->rtSyncStreamWakes[$channel] = $wakes;
        if ($wakes > 1) {
            return;
        }
        $this->dispatchSourceWork(fn(SignalDispatch $dispatch): Generator => $this->pumpRtSyncStream($channel, $dispatch), $origin);
    }

    /**
     * @param SignalDispatch $origin Operation owning this continuation
     * @param RtSyncStreamChannel $channel Stream with work to do
     * @return Generator<int, void> One budgeted pump per step, until only credit or input can move it
     */
    private function pumpRtSyncStream(RtSyncStreamChannel $channel, SignalDispatch $origin): Generator
    {
        try {
            do {
                $seen = $this->rtSyncStreamWakes[$channel];
                while ($channel->pump(!($this->signalDispatcher?->isAttached() ?? false)
                    ? new RtWorkBudget()
                    : $this->rtWork->budget(RtWorkLane::Ordinary), $origin)) {
                    yield;
                }
            } while ($this->rtSyncStreamWakes[$channel] !== $seen);
        } finally {
            unset($this->rtSyncStreamWakes[$channel]);
        }
    }

    /**
     * Writes one already-built frame to every worker of this node.
     *
     * The frame is packed once per broadcast rather than once per link, because it is the same
     * string for every worker: the DTO is built by the caller before the loop and knows nothing
     * about which worker receives it, and {@see WorkerClient::send()} only appends the string to
     * an output buffer. This method sits on the master loop, which every sync signal passes
     * through, so a second json_encode of an identical frame is work the master pays for nothing.
     * The WebSocket side similarly prepares one immutable DeliveryFrame in clientDestinationDelivery()
     * and retains it across the original signal's physical recipient portions.
     *
     * Packing is lazy instead of unconditional before the loop so that a node with no registered
     * worker link yet - daemon startup - does not pay for a frame nobody will receive.
     *
     * A frame that names a collection goes only to the workers that read it (HIL-717). Naming it
     * is the caller's business and not this method's: the same link carries frames that belong to
     * no collection at all - a signal to an agent, the re-read after a database swap, an access
     * decision - and those still go to everybody, because there is no interest they could be
     * matched against.
     *
     * The map is the master's, not the worker's word taken on trust: a worker's list arrives on
     * the same link and is written into {@see AgentManagerDaemon::workerReaderMap()} before its
     * snapshot goes out, so a worker missing from it here is one that has not asked yet - and a
     * frame it has not asked for is one it could not apply.
     *
     * A frame can also leave one worker out by index: a group leave-all is not handed back to
     * the worker that sent it, which cleared its own mirror before sending and may have joined
     * again since (HIL-1284).
     *
     * @param WorkerServer $workerServer Worker server instance
     * @param WorkerDTO $dto Frame to write to each worker link
     * @param ?string $kind Source kind of the collection the frame belongs to, or null when it belongs to none
     * @param ?string $collectionKey Collection the frame belongs to, or null when it belongs to none
     * @param ?int $exceptWorkerIndex Worker the frame is not written to, or null to write to every worker
     * @param bool $preserveThaws Whether a freeze follows confirming writes already queued for its rows
     */
    private function writeFrameToWorkers(
        WorkerServer $workerServer,
        WorkerDTO $dto,
        ?string $kind = null,
        ?string $collectionKey = null,
        ?int $exceptWorkerIndex = null,
        bool $preserveThaws = false,
    ): void {
        foreach ($this->workerFrameDelivery($workerServer, $dto, $kind, $collectionKey, $exceptWorkerIndex, $preserveThaws) as $_) {
        }
    }

    /**
     * The legacy adapter drains completely; retained pre-routing portions use the same cursor.
     * Snapshot capture occurs at this call, before the generator's first advancement.
     *
     * @param WorkerServer $server Owning worker server
     * @param WorkerDTO $dto Frame shared by the captured recipients
     * @param ?string $kind Source kind, or null for an unfiltered announcement
     * @param ?string $collectionKey Source collection, or null for an unfiltered announcement
     * @param ?int $exceptWorkerIndex Worker that already applied the announcement
     * @param bool $preserveThaws Whether a freeze follows confirming writes already queued for its rows
     * @return Generator<int, void> Effect-free initial yield, then one physical visit per step
     */
    private function workerFrameDelivery(
        WorkerServer $server,
        WorkerDTO $dto,
        ?string $kind = null,
        ?string $collectionKey = null,
        ?int $exceptWorkerIndex = null,
        bool $preserveThaws = false,
    ): Generator {
        return $this->walkWorkerFrame($server->clientCandidates(), $dto, $kind, $collectionKey, $exceptWorkerIndex, $preserveThaws);
    }

    /**
     * @param Generator<int, ?ClientInterface> $clients Original worker roster slots
     * @param WorkerDTO $dto Frame packed lazily once
     * @param ?string $kind Source kind, or null for every worker
     * @param ?string $collectionKey Source collection, or null for every worker
     * @param ?int $exceptWorkerIndex Excluded worker index
     * @param bool $preserveThaws Whether a freeze follows a confirming write already queued for its rows
     * @return Generator<int, void> One bounded physical visit after the initial yield
     */
    private function walkWorkerFrame(
        Generator $clients,
        WorkerDTO $dto,
        ?string $kind,
        ?string $collectionKey,
        ?int $exceptWorkerIndex,
        bool $preserveThaws,
    ): Generator {
        $frame = null;
        yield;
        foreach ($clients as $client) {
            if ($client instanceof WorkerClient
                && ($exceptWorkerIndex === null || $client->getWorkerIndex() !== $exceptWorkerIndex)
                && ($kind === null || $collectionKey === null || $this->workerReadsCollection($client, $kind, $collectionKey))) {
                $frame ??= $dto->toJson();
                if ($dto instanceof WorkerPageAccessReassessMessageDTO || $dto instanceof WorkerPageAccessReassessConnectionsMessageDTO) {
                    // Pages re-decide against the worker's RT copy, so the writes streamed to it before go first.
                    $client->sendInTurn($frame);
                } elseif ($dto instanceof WorkerRtStalenessMessageDTO) {
                    $client->sendRtStaleness($dto, $frame, preserveThaws: $preserveThaws);
                } else {
                    $client->send($frame);
                    if ($dto instanceof WorkerDbReReadMessageDTO) {
                        $client->noteOrderSent($dto->getType());
                    }
                }
            }
            yield;
        }
    }

    /**
     * @param ?PeerServer $peerServer Peer server, or null off-cluster
     * @param Closure(): void $announce Existing overridable announcement hook
     * @return Generator<int, void> One hook execution followed by its captured physical broadcasts
     */
    private function peerAnnouncementDelivery(?PeerServer $peerServer, Closure $announce): Generator
    {
        if ($peerServer === null) {
            $announce();
            yield;
            return;
        }
        yield from $peerServer->captureBroadcastDelivery($announce);
    }

    /**
     * Source bookkeeping and its physical broadcast stay in the same guarded FIFO entry.
     * The existing peer hook is called once; its transport walk is then retained as usual.
     *
     * @param SignalDispatch $dispatch Operation owning the announcement
     * @param WeakReference<RtSyncMesh|SourceInterestMesh|RtClaimMesh> $mesh Original source transport
     * @param Closure(object, SignalDispatch): void $announce Existing typed source announcement
     * @return Generator<int, void> One announcement followed by its original physical peer visits
     */
    private static function sourceBroadcastDelivery(WeakReference $mesh, Closure $announce, SignalDispatch $dispatch): Generator
    {
        yield;
        $transport = $mesh->get();
        if ($transport === null) {
            return;
        }
        if ($transport instanceof PeerServer) {
            $delivery = $transport->captureBroadcastDelivery(static fn() => $announce($transport, $dispatch));
            unset($transport);
            yield from $delivery;
        } else {
            $announce($transport, $dispatch);
            unset($transport);
            yield;
        }
    }

    /**
     * @param ?SignalDispatch $origin Explicit causal owner, or null for a root
     * @param Closure(SignalDispatch): Generator<int, void> $work One finite source operation on the existing effect FIFO
     * @param bool $defer Whether admission leaves the first portion for the dispatch pass
     * @param bool $inheritCause Whether worker readiness carries the source operation currently running
     */
    private function dispatchSourceWork(Closure $work, ?SignalDispatch $origin, bool $defer = false, bool $inheritCause = false): void
    {
        if ($this->signalDispatcher?->isAttached() ?? false) {
            $this->queueSignalEffectInDispatch($work, $origin, workerLifecycle: $inheritCause, defer: $defer);
            return;
        }
        foreach ($work($origin ?? $this->directSignalDispatch(null)) as $_) {
        }
    }

    /** @return Generator<int, void> Completed delivery without a physical recipient */
    private function emptySignalDelivery(): Generator
    {
        yield from [];
    }

    /**
     * @param ?SignalDTO $signal Independent synchronous envelope, absent for a connection departure
     * @return SignalDispatch Standalone context without another operation's address, hold or prefixes
     */
    private function directSignalDispatch(?SignalDTO $signal): SignalDispatch
    {
        return new SignalDispatch($signal, fn(): Generator => $this->emptySignalDelivery());
    }

    /**
     * Announces a local RT sync fact to the rest of the mesh, and nothing else.
     *
     * Sits in the sync branch of {@see dispatchSignals()}, which carries the DB sync family as
     * well, so the RT filter is the point of the method rather than a formality: the nodes share
     * one database, and re-announcing a DB fact over the mesh would be a second copy of a write
     * they already have. Off-cluster there is no peer server and nothing is announced.
     *
     * What this node has no business announcing is filtered out by {@see announcesRtCollection()},
     * and a fact whose payload does not say which collection it belongs to is not announced at
     * all: the wire carries facts a receiving node applies by their owner's word, so an
     * unattributable one has no owner to speak for it.
     *
     * The frame says how completely this node owns what it wrote, and a claim by keys counts as
     * partial there for the same reason a claim short of an operation does: the rest of the
     * collection belongs to somebody, and the receiving node must not read this fact as a claim
     * over it.
     *
     * Protected rather than private so that what this node tells the mesh can be observed from a
     * subclass; the port it announces through is an interface for the same reason.
     *
     * @param ?RtSyncMesh $mesh Peer server found for this dispatch pass, or null off-cluster
     * @param SignalDTO $signal Signal being dispatched
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     */
    protected function broadcastRtSyncToPeers(?RtSyncMesh $mesh, SignalDTO $signal, ?SignalDispatch $origin = null): void
    {
        if ($mesh === null) {
            return;
        }

        $signalType = $signal->signalType->getType();
        if (!in_array($signalType, RtSyncStreamOperation::SIGNAL_TYPES, true)) {
            return;
        }

        $syncData = $signal->data instanceof SyncSignalDataInterface ? $signal->data : null;
        if ($syncData === null || !$this->announcesRtCollection($syncData->collectionKey)) {
            return;
        }

        $map = $this->agentManagerDaemon->rtNodeSourceMap();
        $mesh->broadcastRtSync(
            $signalType,
            $signal,
            $map->owns($syncData->collectionKey) && !$map->ownsFully($syncData->collectionKey),
            $origin,
        );
    }

    /**
     * Announces a local DB sync fact to the rest of the mesh, and nothing else.
     *
     * Sits in the same branch as {@see broadcastRtSyncToPeers()} and filters the other half of
     * it. There is no ownership question to ask here, which is the whole difference between the
     * two: an RT collection has a truth source and this node may have no business speaking for
     * it, whereas a DB row was just written to the database every node reads - the fact is not
     * this node's opinion, it is what the disk now says.
     *
     * The re-hydrate fact is not among the four and does not travel: replacing the database is a
     * restore, which has its own peer protocol and its own barrier. Off-cluster there is no peer
     * server and nothing is announced.
     *
     * Protected for the reason {@see broadcastRtSyncToPeers()} is: it is how a subclass sees
     * what this node tells the mesh.
     *
     * @param ?DbSyncMesh $mesh Peer server found for this dispatch pass, or null off-cluster
     * @param SignalDTO $signal Signal being dispatched
     */
    protected function broadcastDbSyncToPeers(?DbSyncMesh $mesh, SignalDTO $signal): void
    {
        if ($mesh === null) {
            return;
        }

        $signalType = $signal->signalType->getType();
        if (!in_array($signalType, PeerDbSyncDTO::SIGNAL_TYPES, true)) {
            return;
        }

        $mesh->broadcastDbSync(
            $signalType,
            $signal,
            $signal->data instanceof SyncSignalDataInterface ? $signal->data->collectionKey : null,
        );
    }

    /**
     * Hands what this node owns of every RT collection to one other node of the mesh.
     *
     * Only the owner offers anything, and only to the node it just linked to: everybody else has
     * been kept current by the deltas. What this node merely holds a copy of is not offered at
     * all — passing on somebody else's collection would make this node a second source of it,
     * which is the very thing the map is here to prevent.
     *
     * What "the owner" covers is answered on both axes of the right. The whole owner offers the
     * collection with no scope. An owner of named rows sends its whole claim as the scope, even
     * when it holds no row of it. An owner short of an OPERATION offers nothing at all, because
     * its copy may be missing what its co-owner wrote (HIL-696).
     *
     * Without the scoped half of this, a fleet of one-row owners never converged: nothing was
     * ever handed over, delivery is best-effort with no retries (HIL-183), and so everything
     * written during a broken link was lost for good.
     *
     * An owner of a set sends its set keys as a separate scope (HIL-1116), even when it holds no
     * rows. The receiver sweeps only missing rows it received from this sender. An empty scope
     * sends nothing: it would sweep nothing.
     *
     * Each area is a snapshot cut into the exact reader's session stream
     * ({@see RtSyncMesh::streamRtSnapshotToSession()}): cut when the stream takes it, so every write
     * of this node streamed there before reaches the node ahead of it and every later one behind
     * it, and its rows are read out of the cut as its parts are written. The walk of the claims is
     * the work of this master's FIFO, one area per step.
     *
     * Ownership changes require no interest or repair answer. Their snapshot admission still
     * checks the exact session and its reader filter.
     *
     * Protected for the reason {@see broadcastRtSyncToPeers()} is: it is how a subclass sees
     * what this node hands over.
     *
     * @param ?RtSyncMesh $mesh Peer server of this node, or null off-cluster
     * @param PeerNodeSession $session Exact reader the collections go to
     * @param ?list<string> $onlyCollectionKeys The collections whose areas go, or null for every collection
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     */
    protected function sendRtSnapshotsToNode(
        ?RtSyncMesh $mesh,
        PeerNodeSession $session,
        ?array $onlyCollectionKeys = null,
        ?SignalDispatch $origin = null,
    ): void {
        if ($mesh === null) {
            return;
        }

        $route = $mesh instanceof PeerServer ? $mesh->sourceInterestSessionGuard($session) : static fn (): bool => true;
        $mesh = WeakReference::create($mesh);
        $claims = $this->agentManagerDaemon->rtNodeSourceMap()->sourceReports();
        $work = static function (SignalDispatch $dispatch) use (
            $mesh, $claims, $session, $route, $onlyCollectionKeys,
        ): Generator {
            yield;
            if ($mesh->get() === null || !$route()) {
                return;
            }
            $stream = static function (string $collectionKey, RtSnapshotScope $scope, bool $partialOwner) use (
                $mesh,
                $session,
                $route,
                $onlyCollectionKeys,
                $dispatch,
            ): void {
                if (($onlyCollectionKeys !== null && !in_array($collectionKey, $onlyCollectionKeys, true))
                    || !self::isHandedOverInSnapshot($collectionKey) || $scope->isEmpty() || !$route()) {
                    return;
                }
                $mesh->get()?->streamRtSnapshotToSession($session, $collectionKey, $scope, $partialOwner, $dispatch);
            };
            if ($onlyCollectionKeys !== []) {
                yield from self::streamOwnedRtAreas($claims, $stream);
            }
        };
        $this->dispatchSourceWork($work, $origin);
    }

    /**
     * Walks the areas this node owns of every RT collection, one area per step.
     *
     * @param RtSourceReports $claims Ownership basis the walk reads
     * @param Closure(string, RtSnapshotScope, bool): void $stream Hands one area on
     * @return Generator<int, void> The walk
     */
    private static function streamOwnedRtAreas(RtSourceReports $claims, Closure $stream): Generator
    {
        $plan = $claims->plan();
        yield from $plan->build();
        foreach ($plan->fullyOwnedCollections as $collectionKey) {
            $stream($collectionKey, RtSnapshotScope::whole(), false);
            yield;
        }
        foreach ($plan->keyScopes as $collectionKey => $scopeKeys) {
            $stream($collectionKey, RtSnapshotScope::rows($scopeKeys), true);
            yield;
        }
        foreach ($plan->setScopes as $collectionKey => $setKeys) {
            $stream($collectionKey, RtSnapshotScope::sets($setKeys), true);
            yield;
        }
    }

    /**
     * @param PeerNodeSession $session Exact reader asking for the snapshot
     * @param string $collectionKey RT collection whose area is missing
     * @param int $repairId Exact attempt in that session
     * @param ?SignalDispatch $origin Causal FIFO operation
     */
    public function answerRtSnapshotRequest(PeerNodeSession $session, string $collectionKey, int $repairId, ?SignalDispatch $origin = null): void
    {
        $this->serveRtInterest($this->findPeerServer(), $session, [$collectionKey], null, $repairId, $origin);
    }

    /**
     * @param PeerNodeSession $session Exact reader that published its interest
     * @param list<string> $addedCollectionKeys RT collections newly read by that session
     * @param int $version Version to answer after taking the snapshots
     * @param ?SignalDispatch $origin Causal FIFO operation
     */
    public function answerSourceInterest(PeerNodeSession $session, array $addedCollectionKeys, int $version, ?SignalDispatch $origin = null): void
    {
        $this->serveRtInterest($this->findPeerServer(), $session, $addedCollectionKeys, $version, null, $origin);
    }

    /**
     * @param ?RtSyncMesh $mesh Outbound snapshot and answer port
     * @param PeerNodeSession $session Reader whose snapshots and answer share a session stream
     * @param list<string> $collections Collections newly read or explicitly requested
     * @param ?int $version Version processed when this is a topic answer
     * @param ?int $repairId Addressed attempt when this is a repair answer
     * @param ?SignalDispatch $origin The operation which accepted the report or request
     */
    protected function serveRtInterest(
        ?RtSyncMesh $mesh, PeerNodeSession $session, array $collections, ?int $version, ?int $repairId, ?SignalDispatch $origin,
    ): void {
        if ($mesh === null) {
            return;
        }
        $route = $mesh instanceof PeerServer ? $mesh->sourceInterestSessionGuard($session) : static fn (): bool => true;
        $mesh = WeakReference::create($mesh);
        $claims = $this->agentManagerDaemon->rtNodeSourceMap()->sourceReports();
        $work = static function (SignalDispatch $dispatch) use (
            $mesh, $session, $route, $claims, $collections, $version, $repairId,
        ): Generator {
            yield;
            if (!$route()) {
                return;
            }
            $needed = [];
            foreach ($collections as $collectionKey) {
                if (!$route()) {
                    return;
                }
                $needed[$collectionKey] = true;
                yield;
            }
            $refused = [];
            $failedCollections = [];
            $stream = static function (string $collectionKey, RtSnapshotScope $scope, bool $partialOwner) use (
                $mesh, $session, $route, $needed, $dispatch, &$refused, &$failedCollections,
            ): void {
                if (!isset($needed[$collectionKey]) || !self::isHandedOverInSnapshot($collectionKey) || $scope->isEmpty() || !$route()) {
                    return;
                }
                try {
                    $transport = $mesh->get();
                    $admission = $transport instanceof PeerServer
                        ? $transport->streamAcceptedRtSnapshotToSession($session, $collectionKey, $scope, $partialOwner, $dispatch)
                        : $transport?->streamRtSnapshotToSession($session, $collectionKey, $scope, $partialOwner, $dispatch);
                    if ($admission === PeerSendAdmission::Accepted) {
                        return;
                    }
                } catch (RandomException $fatal) {
                    throw $fatal;
                } catch (Throwable $failure) {
                    Logger::warning("Could not prepare peer RT snapshot of {$collectionKey} for {$session->nodeId}: {$failure->getMessage()}");
                }
                if (!isset($failedCollections[$collectionKey])) {
                    $failedCollections[$collectionKey] = true;
                    $refused[] = $collectionKey;
                }
            };
            if ($collections !== []) {
                foreach (self::streamOwnedRtAreas($claims, $stream) as $_) {
                    if (!$route()) {
                        return;
                    }
                    yield;
                }
            }
            if ($route()) {
                if ($version !== null) {
                    $mesh->get()?->sendSourceInterestAnswered($session, $version, $refused);
                } elseif ($repairId !== null) {
                    $mesh->get()?->sendRtRepairAnswered($session, $repairId, $refused !== []);
                }
            }
        };
        // Finish serving this accepted picture or repair before the next source version can retire its filter.
        if ($origin?->effectId !== null) {
            $origin->continueAfterStep($work($origin));
            return;
        }
        $this->dispatchSourceWork($work, $origin);
    }

    /** @param PeerNodeSession $session Exact recipient whose initial addressing was queued */
    public function beginSourceInterestSubscription(PeerNodeSession $session): void
    {
        $this->agentManagerDaemon->rtCopyConfirmation()->beginInitialAddress($session);
    }

    /**
     * @param PeerNodeSession $session Exact recipient whose initial addressing finished
     * @param SignalDispatch $dispatch The subscription's source operation
     * @return Generator<int, void> Waiting readers that can proceed when the addressing barrier lifts
     */
    public function finishSourceInterestSubscription(PeerNodeSession $session, SignalDispatch $dispatch): Generator
    {
        $confirmed = yield from $this->agentManagerDaemon->rtCopyConfirmation()->finishInitialAddress($session);
        yield from $this->sendConfirmedRtCopiesDelivery($confirmed, $dispatch);
    }

    /**
     * @param PeerNodeSession $session Exact recipient about to take a version
     * @param int $version Version about to be written
     * @param list<string> $collections RT interest advertised in the frame
     * @param bool $snapshot Whether the session starts from this picture
     */
    public function addressSourceInterest(PeerNodeSession $session, int $version, array $collections, bool $snapshot): void
    {
        $this->agentManagerDaemon->rtCopyConfirmation()->address(
            $session, $version, array_values(array_filter($collections, self::isHandedOverInSnapshot(...))), $snapshot,
        );
    }

    /** @return RtCopyConfirmation Owning master's exact RT confirmation gate */
    public function rtCopyConfirmation(): RtCopyConfirmation
    {
        return $this->agentManagerDaemon->rtCopyConfirmation();
    }

    /**
     * @param string $collectionKey Collection about to be asked of a holder
     * @param bool $evenHeld Whether local rows leave the question applicable
     * @return bool Whether current local scope and presence still leave a gap
     */
    public function canQueryRtHolder(string $collectionKey, bool $evenHeld): bool
    {
        return self::isHandedOverInSnapshot($collectionKey) && !$this->agentManagerDaemon->rtNodeSourceMap()->ownsFully($collectionKey)
            && ($evenHeld || !RtSnapshot::hasRows($collectionKey));
    }

    /**
     * @param PeerNodeSession $session Exact admitted recipient
     * @param string $collectionKey Collection whose deferred request was reconsidered
     * @param bool $reconsideredRepair Whether the admission may also unblock the collection's other readers
     */
    public function noteRtInterestAdmissionProgress(PeerNodeSession $session, string $collectionKey, bool $reconsideredRepair = false): void
    {
        if ($session->session->endReason() === null && !$this->rtCopyConfirmation()->isAwaited($collectionKey)) {
            $owner = WeakReference::create($this);
            $holder = $reconsideredRepair ? null : $session;
            $this->dispatchSourceWork(static function (SignalDispatch $dispatch) use ($owner, $collectionKey, $holder): Generator {
                yield from $owner->get()?->sendConfirmedRtCopiesDelivery([$collectionKey], $dispatch, $holder) ?? [];
            }, null, defer: true, inheritCause: true);
        }
    }

    /**
     * @param PeerNodeSession $session Live recipient whose admission failed
     * @param int $version Refused version
     * @param list<string> $collections RT interest advertised in the frame
     * @return Generator<int, void> Applies a local refusal over the session's exact version debts
     */
    public function refuseSourceInterest(PeerNodeSession $session, int $version, array $collections): Generator
    {
        yield from $this->agentManagerDaemon->rtCopyConfirmation()->noteAnsweredDelivery(
            $session, $version, $collections, admissionRefused: true,
        );
    }

    /**
     * @param PeerNodeSession $session Exact sender of the version or repair answer
     * @param PeerSourceInterestAnsweredDTO $answer Outcome after preceding snapshots
     * @param ?SignalDispatch $origin Causal FIFO operation
     */
    public function noteSourceInterestAnswered(PeerNodeSession $session, PeerSourceInterestAnsweredDTO $answer, ?SignalDispatch $origin = null): void
    {
        $owner = WeakReference::create($this);
        $this->dispatchSourceWork(static function (SignalDispatch $dispatch) use ($owner, $session, $answer): Generator {
            yield from $owner->get()?->noteSourceInterestAnsweredInDispatch($dispatch, $session, $answer) ?? [];
        }, $origin, defer: true);
    }

    /**
     * @param SignalDispatch $dispatch Exact operation executing this apply
     * @param PeerNodeSession $session Original generation that answered
     * @param PeerSourceInterestAnsweredDTO $answer Version or repair outcome after staging preceding snapshots
     * @return Generator<int, void> Bounded exact debt settlement and worker delivery
     */
    private function noteSourceInterestAnsweredInDispatch(
        SignalDispatch $dispatch,
        PeerNodeSession $session,
        PeerSourceInterestAnsweredDTO $answer,
    ): Generator {
        if ($session->session->endReason() !== null) {
            return;
        }
        $confirmation = $this->agentManagerDaemon->rtCopyConfirmation();
        if ($answer->version !== null && $answer->refusedCollections !== null) {
            $confirmed = yield from $confirmation->noteAnsweredDelivery($session, $answer->version, $answer->refusedCollections);
            yield from $this->sendConfirmedRtCopiesDelivery($confirmed, $dispatch);
        } elseif ($answer->repairId !== null && $answer->refused !== null) {
            $repair = $session->takeRtSnapshotRepair($answer->repairId);
            if ($repair !== null) {
                yield from $this->sendConfirmedRtCopiesDelivery(
                    $confirmation->noteRepairAnswered($session, $repair, $answer->refused),
                    $dispatch,
                );
            }
        }
    }

    /**
     * @param PeerNodeSession $session Exact source of the missing area
     * @param string $collectionKey Collection whose area is missing
     * @param int $repairId Repair taken by that session before sending
     */
    public function noteRtSnapshotRepair(PeerNodeSession $session, string $collectionKey, int $repairId): void
    {
        $repair = $session->rtSnapshotRepair($repairId);
        if ($repair !== null && self::isHandedOverInSnapshot($collectionKey)
            && !$this->agentManagerDaemon->rtNodeSourceMap()->ownsFully($collectionKey)) {
            $this->agentManagerDaemon->rtCopyConfirmation()->reopen($session, $repair);
        }
    }

    /**
     * @param list<string> $collectionKeys Collections selected for a holder query
     * @return list<string> Collections with no missing owner confirmation
     */
    public function rtCopiesAvailableForQuery(array $collectionKeys): array
    {
        return $this->agentManagerDaemon->rtCopyConfirmation()->availableForQuery($collectionKeys);
    }

    /**
     * Hands the copies just confirmed to the workers that took their collections up while they were
     * awaited: each is sent its first snapshot of them, cut into its stream now
     * ({@see WorkerClient::sendConfirmedRtSnapshot()}).
     *
     * @param list<string> $collectionKeys Collections whose copy was confirmed
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     */
    private function sendConfirmedRtCopies(array $collectionKeys, ?SignalDispatch $origin = null): void
    {
        if ($collectionKeys !== []) {
            $owner = WeakReference::create($this);
            $this->dispatchSourceWork(static function (SignalDispatch $dispatch) use ($owner, $collectionKeys): Generator {
                yield from $owner->get()?->sendConfirmedRtCopiesDelivery($collectionKeys, $dispatch) ?? [];
            }, $origin, defer: true);
        }
    }

    /**
     * @param list<string> $collectionKeys Collections whose copy was confirmed
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @param ?PeerNodeSession $holder Exact unblocked holder when global readiness has not changed
     * @return Generator<int, void> Prepares holder queries and visits waiting worker routes in portions
     */
    private function sendConfirmedRtCopiesDelivery(array $collectionKeys, ?SignalDispatch $origin, ?PeerNodeSession $holder = null): Generator
    {
        if ($collectionKeys === []) {
            return;
        }
        $confirmation = $this->agentManagerDaemon->rtCopyConfirmation();
        $first = [];
        if ($holder === null) {
            foreach ($collectionKeys as $collectionKey) {
                if (!$confirmation->isAwaited($collectionKey)) {
                    array_push($first, ...$confirmation->takeFirstConfirmed([$collectionKey]));
                }
                yield;
            }
        }
        $mesh = $this->findPeerServer();
        if ($first !== []) {
            $this->askHoldersOfConfirmedRtCopies($mesh, $first, $origin);
        }
        $queries = yield from $confirmation->queueDeferredHolderQueriesDelivery($collectionKeys, $holder);
        foreach ($queries as $session => $readyQueries) {
            foreach ($readyQueries as $query) {
                $this->sendRtSnapshotQueryToNode($mesh, $session, $origin, [$query]);
                yield;
            }
        }
        if ($holder !== null) {
            return;
        }
        $workerServer = $this->findWorkerServer();
        foreach ($collectionKeys as $collectionKey) {
            yield;
            if (!$confirmation->isRead($collectionKey) || $confirmation->isAwaited($collectionKey)) {
                continue;
            }
            $reading = $confirmation->readInterest($collectionKey);
            $waiting = $confirmation->takeWaitingWorkers($collectionKey);
            if ($waiting === [] || $workerServer === null) {
                continue;
            }
            foreach ($workerServer->clientCandidates() as $client) {
                if ($confirmation->readInterest($collectionKey) !== $reading) {
                    break;
                }
                if ($client instanceof WorkerClient) {
                    $worker = $client->getWorkerIndex();
                    $request = $waiting[$worker] ?? null;
                    if ($request !== null && $request->belongsTo($client) && $client->awaitsRtSnapshotFor($collectionKey, $request->announcement)
                        && $confirmation->admits($collectionKey, $worker, $request->announcement, $client)) {
                        $client->sendConfirmedRtSnapshot($collectionKey, $request->announcement, $origin);
                    }
                }
                yield;
            }
        }
    }

    /**
     * Handle daemon-internal signal (e.g. start/stop agents, DB/RT sync)
     *
     * Default dispatches DB/RT sync and the DB re-hydrate signal to their apply methods.
     *
     * @param SignalDTO $signal Signal DTO
     * @param ?string $originNodeId Node the write happened on, or null when it was this one
     * @throws HilosException When a collection refuses to be re-read from the replaced database
     * @throws InvalidArgumentException When a re-decision for the changed connection cannot be named
     */
    protected function handleDaemonSignal(SignalDTO $signal, ?string $originNodeId = null): void
    {
        $signalType = $signal->signalType->getType();
        if ($signal->data instanceof SyncSignalDataInterface && DbSyncAdmission::transportOnly($signal->data->collectionKey)
            && in_array($signalType, PeerDbSyncDTO::SIGNAL_TYPES, true)) {
            return;
        }
        $identityPage = $signal->data instanceof RtSyncSignalDataInterface ? $this->identityPageSubscription($signal->data->stateId) : null;
        if ($identityPage !== null && Hilos::$rt?->connectionsRegistry()?->getCollectionName() !== $signal->data->collectionKey) {
            $identityPage = null;
        }
        $identityBefore = $identityPage === null ? null : PageHandoffIdentity::current($identityPage->acceptKey);
        $identitySocket = $signal->data instanceof RtSyncSignalDataInterface
            && $signal->data->collectionKey === Hilos::$rt?->connectionsRegistry()?->getCollectionName()
                ? $this->findWebSocketServer()?->clientTarget($signal->data->stateId)?->getClient() : null;
        $identitySocket?->notePageReturnIdentityChanged();
        match ($signalType) {
            SignalTypeConstants::DB_SYNC_CREATED => DbSyncApplicator::applyCreated(
                self::syncSignalData($signal->data, DbSyncCreatedSignalData::class),
                originNodeId: $originNodeId,
            ),
            SignalTypeConstants::DB_SYNC_UPDATED => DbSyncApplicator::applyUpdated(
                self::syncSignalData($signal->data, DbSyncUpdatedSignalData::class),
                originNodeId: $originNodeId,
            ),
            SignalTypeConstants::DB_SYNC_DELETED => DbSyncApplicator::applyDeleted(
                self::syncSignalData($signal->data, DbSyncDeletedSignalData::class),
                originNodeId: $originNodeId,
            ),
            SignalTypeConstants::DB_SYNC_CLEARED => DbSyncApplicator::applyCleared(
                self::syncSignalData($signal->data, DbSyncClearedSignalData::class),
                originNodeId: $originNodeId,
            ),
            SignalTypeConstants::DB_REHYDRATE => $this->applyReHydrateContained(),
            SignalTypeConstants::RT_SYNC_CREATED => RtSyncApplicator::applyCreated(
                self::syncSignalData($signal->data, RtSyncCreatedSignalData::class),
            ),
            SignalTypeConstants::RT_SYNC_UPDATED => RtSyncApplicator::applyUpdated(
                self::syncSignalData($signal->data, RtSyncUpdatedSignalData::class),
            ),
            SignalTypeConstants::RT_SYNC_DELETED => RtSyncApplicator::applyDeleted(
                self::syncSignalData($signal->data, RtSyncDeletedSignalData::class),
            ),
            default => null,
        };
        if ($signal->data instanceof RtSyncSignalDataInterface
            && $signal->data->collectionKey === StateHilosUpload::RT_COLLECTION) {
            $this->uploadMemory?->onUploadsChanged();
        }
        if ($signal->data instanceof RtSyncSignalDataInterface) {
            $this->signalDispatcher?->onIdentitySourceChanged($signal->data->collectionKey, $signal->data->stateId);
            $identitySocket?->notePageReturnIdentityChanged();
        }
        $identityAfter = $identityPage === null ? null : PageHandoffIdentity::current($identityPage->acceptKey);
        if ($identityPage !== null && $identityAfter !== null && $identityBefore != $identityAfter) {
            $this->queueIdentityPageReassessment($identityPage);
        }
    }

    /**
     * Applies one RT sync fact written on another node and fans it out to this node's workers.
     *
     * Implements {@see RtSyncSink}. What arrives is the very signal the owning node's worker
     * produced, so it takes the same two steps a locally-written fact does — the workers of this
     * node, then the copy this master holds — and stops there. Nothing is announced back to the
     * mesh: the owner already told everyone, and a second announcement is the echo that this
     * transport is built to make impossible rather than to filter.
     *
     * A frame whose inner signal is not the RT sync type it declares is dropped: the seam is
     * reachable from the wire, and applying an arbitrary sync signal by another node's word is
     * the one thing it must not do. The name is checked beside the type because the two steps
     * below read different fields — {@see sendSyncToWorkers()} builds its frame from the signal
     * NAME — so a signal named after another sync fact would reach the workers as that fact
     * however well its type checked out. A payload that is no sync payload at all goes the same
     * way, and it has to: it names no collection, so the ownership question below cannot even be
     * asked of it, and the apply step would be left converting it blind.
     *
     * A replica for a collection an agent of this node owns FULLY is dropped too, and that line
     * in the log is the machine-readable form of the defect this whole ticket is about: one collection
     * with a truth source on two nodes. Applying it would let the two owners overwrite each other
     * for as long as both keep running, and there is no arbitration in the model to decide between
     * them - so the node keeps what it wrote itself and says whose write it refused. The one
     * collection every master co-writes is exempt for the reason given on
     * {@see isMasterCoWritten()}: there the second writer is not a split, it is the design.
     *
     * Two things narrow that refusal since HIL-688, and both say the same thing from one side
     * each. A frame marked as coming from a PARTIAL owner is applied whatever this node holds:
     * the sender wrote what it is entitled to write, and refusing it would break the very
     * arrangement the operation axis exists for. And a node that owns the collection only partly
     * refuses nothing: it does not hold the whole truth, so it has no standing to call another
     * node's write a split. Accepting a partial owner's frame is normal traffic and is not
     * logged - a line per legitimate write would drown the one line that means something.
     *
     * What is judged is the ROW the frame carries, not the collection it belongs to (HIL-589).
     * An agent claiming keys owns those entities and nothing around them, so the fleet pattern -
     * every node writing its own rows of one shared collection - is ordinary traffic rather than
     * a split, while a frame about a row this node does own is refused exactly as before, with
     * the same line. A payload naming no row is judged by the collection, as everything was
     * before there were rows to judge: it says nothing this node could narrow the question with.
     *
     * A streamed operation is applied inside the master's pump of its link, long after it arrived;
     * it brings the receipt taken when its final part arrived, so the same holds for it: a receipt
     * that outlived its runtime, mount or owners applies nothing, and a loss noted since freezes.
     *
     * @param string $originNodeId Id of the node the write happened on
     * @param string $signalType RT sync signal type the frame carried
     * @param SignalDTO $signal RT sync signal to apply and fan out locally
     * @param bool $partialOwner Whether the origin holds only part of the right over the collection
     * @param ?RtReplicaConfirmation $receipt Taken when the fact arrived, or null to take it now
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
    ): void {
        if ($origin !== null) {
            $this->applyRemoteRtSyncInDispatch($origin, $originNodeId, $signalType, $signal, $partialOwner, $receipt);
            return;
        }
        if ($this->signalDispatcher?->isAttached() ?? false) {
            $owner = WeakReference::create($this);
            $this->queueSignalEffectInDispatch(static function (SignalDispatch $dispatch) use (
                $owner, $originNodeId, $signalType, $signal, $partialOwner, $receipt,
            ): Generator {
                $owner->get()?->applyRemoteRtSyncInDispatch($dispatch, $originNodeId, $signalType, $signal, $partialOwner, $receipt);
                yield;
            }, null, peerApplyContext: "RT sync from node '{$originNodeId}'", rtConfirmation: $receipt ?? $this->captureRtSyncReceipt($originNodeId));
            return;
        }
        $this->applyRemoteRtSyncInDispatch($this->directSignalDispatch(null), $originNodeId, $signalType, $signal, $partialOwner, $receipt);
    }

    /**
     * @param SignalDispatch $dispatch Exact operation executing this apply
     * @param string $originNodeId Id of the node the write happened on
     * @param string $signalType RT sync signal type the frame carried
     * @param SignalDTO $signal RT sync signal to apply and fan out locally
     * @param bool $partialOwner Whether the origin holds only part of the right over the collection
     * @param ?RtReplicaConfirmation $receipt Taken when the fact arrived, or null to take it now
     * @throws HilosException When a collection refuses to be re-read from the replaced database
     */
    private function applyRemoteRtSyncInDispatch(
        SignalDispatch $dispatch,
        string $originNodeId,
        string $signalType,
        SignalDTO $signal,
        bool $partialOwner = false,
        ?RtReplicaConfirmation $receipt = null,
    ): void {
        if ($receipt !== null && !$receipt->isCurrent(
            $this->agentManagerDaemon->rtReplicaOriginMap(), $this->agentManagerDaemon->rtNodeSourceMap(),
        )) {
            Logger::warning("Dropping peer RT sync from node '{$originNodeId}': its runtime or owners changed since it arrived");
            self::settleRtSyncStream($signal, false, $dispatch);

            return;
        }
        $carriedType = $signal->signalType->getType();
        $carriedName = $signal->signalName->getName();
        if (
            $carriedType !== $signalType
            || $carriedName !== $signalType
            || !in_array($carriedType, RtSyncStreamOperation::SIGNAL_TYPES, true)
        ) {
            Logger::warning(
                "Dropping peer RT sync from node '{$originNodeId}': declared '{$signalType}',"
                . " carried type '{$carriedType}' name '{$carriedName}'"
                . ' - only a matching RT sync fact is applied',
            );
            self::settleRtSyncStream($signal, false, $dispatch);

            return;
        }

        $syncData = $signal->data instanceof SyncSignalDataInterface ? $signal->data : null;
        if ($syncData === null) {
            Logger::warning(
                "Dropping peer RT sync from node '{$originNodeId}': its payload names no collection"
                . ' - there is nothing to check ownership against',
            );

            return;
        }

        $stateId = $syncData instanceof RtSyncSignalDataInterface ? $syncData->stateId : null;
        if (
            !$partialOwner
            && $this->agentManagerDaemon->rtNodeSourceMap()->ownsFully($syncData->collectionKey, $stateId)
            && !self::isMasterCoWritten($syncData->collectionKey)
        ) {
            $this->rtFramesRefused++;
            Logger::warning(
                "RT collection {$syncData->collectionKey} has truth sources on two nodes:"
                . " local and {$originNodeId}",
            );
            self::settleRtSyncStream($signal, false, $dispatch);

            return;
        }

        $this->rtFramesApplied++;

        // Write down where the row came from, while the frame still says it (HIL-711). After the
        // apply below the replica sits in the collection indistinguishable from a row this node
        // wrote itself, and the origin is the only thing that will let the end of the origin
        // node's session tell which of them stopped being kept up to date. A payload naming no
        // row says nothing to write: it is judged by the collection here for the same reason,
        // having no row to be about.
        //
        // The frame confirms freshness at receipt. A loss received before its retained apply
        // still freezes that data, including a row first created by this frame. A later owner's
        // confirmation can thaw a moved row without a hand-over from the previous owner.
        // A deleted row clears its mark: what no longer exists cannot be out of date.
        //
        // The mark is lifted here at once, and the readers are told once the write is handed to their
        // streams, behind it: a thaw told ahead of the write would read the row as current without it.
        $thawed = [];
        if ($stateId !== null) {
            $originMap = $this->agentManagerDaemon->rtReplicaOriginMap();
            if ($carriedType === SignalTypeConstants::RT_SYNC_DELETED) {
                $thawed = $this->liftStaleness($syncData->collectionKey, [$stateId]);
                $originMap->forget($syncData->collectionKey, $stateId);
            } else {
                $originMap->note($originNodeId, $syncData->collectionKey, [$stateId]);
                $thawed = $this->confirmRemoteRtRows($dispatch, $syncData->collectionKey, [$stateId], $receipt);
            }
        }

        $workerServer = $this->findWorkerServer();
        if ($workerServer !== null) {
            $this->sendSyncToWorkers($workerServer, $signal, origin: $dispatch);
        }
        $this->thawOnWorkers($syncData->collectionKey, $thawed);

        $this->handleDaemonSignal($signal);
        self::settleRtSyncStream($signal, true, $dispatch);
    }

    /**
     * Implements {@see RtSyncSink}: the receipt this node's replica bookkeeping keeps for the
     * origin now, shared by everything that arrives from it until its next loss.
     *
     * @param string $originNodeId Id of the node the fact arrives from
     * @return RtReplicaConfirmation Receipt to hand to {@see self::applyRemoteRtSync()}
     */
    public function captureRtSyncReceipt(string $originNodeId): RtReplicaConfirmation
    {
        return $this->agentManagerDaemon->rtReplicaOriginMap()->captureConfirmation($originNodeId, $this->agentManagerDaemon->rtNodeSourceMap());
    }

    /**
     * @param PeerNodeSession $session Exact live generation that just ended
     * @param float $at Local loss moment before any end observer can resume an import
     * @throws Throwable When an original worker still cannot take the freeze after the other visits
     */
    public function freezeRtSessionReplicas(PeerNodeSession $session, float $at): void
    {
        $departure = $this->captureRtReplicaDeparture($session, $at);
        $this->prepareRtReplicaDeparture($departure);
        if ($departure->preparation === null && $departure->visits->isEmpty() && $departure->pendingHandoverThaws === 0) {
            $session->confirmRtReplicaFreeze();
        }
    }

    /**
     * @param PeerNodeSession $session Exact ended generation
     * @param float $at Local loss moment before any end observer sees it
     * @return RtReplicaDeparture Original row, copy and selected-page boundaries, taken without walking them
     */
    private function captureRtReplicaDeparture(PeerNodeSession $session, float $at): RtReplicaDeparture
    {
        $pages = $this->pendingPageIndex();
        $boundary = $pages->holdNodeRecovery($session->nodeId);
        $recovery = $pages->recoveryCandidates(nodeId: $session->nodeId);
        $origins = $this->agentManagerDaemon->rtReplicaOriginMap();
        $origins->loseConfirmations($session->nodeId, $at);
        $cohort = $origins->captureCohort($session->nodeId);
        if ($session->identity !== null) {
            $cohort->includeRouterRow($session->nodeId);
            RtStaleness::mark(StateHilosClusterNode::RT_COLLECTION, [$session->nodeId], $at);
        }
        $marks = RtStaleness::beginReplicaLoss($origins, $session->nodeId, $at, $cohort->contains(...), $session->identity !== null);
        $departure = new RtReplicaDeparture($session, $origins, $cohort, $origins->admissionCutoff(), $at, $marks, $pages, $boundary, $recovery);
        $this->rtReplicaDepartures ??= new WeakMap();
        $this->rtReplicaDepartures[$session] = $departure;
        $confirmation = $this->rtCopyConfirmation();
        $owner = WeakReference::create($this);
        $confirmation->observeReplicaFreezeReadiness(
            static fn (string $collection, int $through) => $owner->get()?->queueReplicaFreezeReadiness($collection, $through),
        );
        $confirmation->holdReplicaFreeze($session, $cohort);
        $server = $this->findWorkerServer();
        $lastSlot = $server === null ? null : array_key_last($server->getClients());
        if ($lastSlot !== null) {
            $loss = ++$this->rtReplicaFreezeSequence;
            $departure->workerServer = $server;
            $departure->lastWorkerSlot = $lastSlot;
            $departure->lossSequence = $loss;
            $this->rtReplicaPreparing[$loss] = $departure;
            ($this->rtReplicaPreparationPositions ??= new SignalHoldIndex())->add($loss);
            if ($this->rtReplicaHandoverThaws !== []) {
                $departure->handoverRegistration = $this->registerRtReplicaHandoverLoss($departure);
                $this->rtReplicaHandoverRegistrations[$loss] = $departure;
            }
        }

        return $departure;
    }

    /**
     * @param string $collection First-copy address waiting for an exact readiness check
     * @param int $through Original loss tail at the request
     */
    private function queueReplicaFreezeReadiness(string $collection, int $through): void
    {
        $confirmation = $this->rtCopyConfirmation();
        $check = $confirmation->checkReplicaFreezeReadiness($collection, $through, queued: true);
        if (!($this->signalDispatcher?->isAttached() ?? false)) {
            foreach ($check as $_) {
            }
            return;
        }
        $this->dispatchSourceWork(function (SignalDispatch $dispatch) use ($collection, $check, $confirmation): Generator {
            yield from $this->advanceReplicaFreezeReadiness($check);
            if ($this->rtCopyConfirmation() === $confirmation && !$confirmation->isAwaited($collection)) {
                yield from $this->sendConfirmedRtCopiesDelivery([$collection], $dispatch);
            }
        }, null, defer: true);
    }

    /**
     * @param Generator<int, void> $check Original finite loss positions
     * @return Generator<int, void> A share of the ordinary RT budget between event-loop turns
     */
    private function advanceReplicaFreezeReadiness(Generator $check): Generator
    {
        while ($check->valid()) {
            while ($this->rtWork->budget(RtWorkLane::Ordinary)->take() === null) {
                yield;
            }
            $check->next();
        }
    }

    /**
     * Answers the stream an operation came on, if it came on one: applied once it is applied here
     * and queued for this node's workers, refused when it was not.
     *
     * @param SignalDTO $signal RT sync signal of a streamed operation
     * @param bool $applied Whether it was applied
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     */
    private static function settleRtSyncStream(SignalDTO $signal, bool $applied, ?SignalDispatch $origin = null): void
    {
        if ($signal->data instanceof RtSyncSignalDataInterface) {
            RtSyncStreamSettle::settle($signal->data, $applied, $origin);
        }
    }

    /**
     * Applies one DB sync fact written on another node to the rows this node holds.
     *
     * Implements {@see DbSyncSink}. The same two steps as {@see applyRemoteRtSync()} — feed this
     * node's workers, then apply to the master's own copy — and the same seam check on the way
     * in: a frame whose inner signal is not the DB sync type it declares is dropped, because the
     * seam is reachable from the wire and applying an arbitrary sync signal by another node's
     * word is the one thing it must not do. The name is checked beside the type because
     * {@see sendSyncToWorkers()} builds its frame from the signal NAME, so a signal named after
     * another sync fact would reach the workers as that fact however well its type checked out.
     *
     * What is deliberately absent is any ownership refusal. The row was written to the database
     * both nodes read, so refusing the news of it would not undo the write - it would leave this
     * node's copy disagreeing with the disk, which is the very defect being closed. The guard
     * against two writers stands where the write happens.
     *
     * The origin travels with the fact all the way through, and that is what makes the border of
     * the apply expressible: a created row is a row this node has never seen, and only a
     * collection that claims to hold the full set has any reason to take it.
     *
     * The acceptance counter is bumped once the frame has passed the seam check and before
     * anything is applied, because what it exists to report is arrival: on a stand whose nodes
     * carry different schemas, whether the row landed is not a question that can be asked.
     *
     * @param string $originNodeId Id of the node the write happened on
     * @param string $signalType DB sync signal type the frame carried
     * @param SignalDTO $signal DB sync signal to apply and fan out locally
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @throws HilosException When a collection refuses the fact it is handed
     */
    public function applyRemoteDbSync(string $originNodeId, string $signalType, SignalDTO $signal, ?SignalDispatch $origin = null): void
    {
        if ($origin !== null) {
            $this->applyRemoteDbSyncInDispatch($origin, $originNodeId, $signalType, $signal);
            return;
        }
        if ($this->signalDispatcher?->isAttached() ?? false) {
            $owner = WeakReference::create($this);
            $this->queueSignalEffectInDispatch(static function (SignalDispatch $dispatch) use (
                $owner, $originNodeId, $signalType, $signal,
            ): Generator {
                $owner->get()?->applyRemoteDbSyncInDispatch($dispatch, $originNodeId, $signalType, $signal);
                yield;
            }, null, peerApplyContext: "DB sync from node '{$originNodeId}'");
            return;
        }
        $this->applyRemoteDbSyncInDispatch($this->directSignalDispatch(null), $originNodeId, $signalType, $signal);
    }

    /**
     * @param SignalDispatch $dispatch Exact operation executing this apply
     * @param string $originNodeId Id of the node the write happened on
     * @param string $signalType DB sync signal type the frame carried
     * @param SignalDTO $signal DB sync signal to apply and fan out locally
     * @throws HilosException When a collection refuses the fact it is handed
     */
    private function applyRemoteDbSyncInDispatch(
        SignalDispatch $dispatch,
        string $originNodeId,
        string $signalType,
        SignalDTO $signal,
    ): void {
        $carriedType = $signal->signalType->getType();
        $carriedName = $signal->signalName->getName();
        if (
            $carriedType !== $signalType
            || $carriedName !== $signalType
            || !in_array($carriedType, PeerDbSyncDTO::SIGNAL_TYPES, true)
        ) {
            Logger::warning(
                "Dropping peer DB sync from node '{$originNodeId}': declared '{$signalType}',"
                . " carried type '{$carriedType}' name '{$carriedName}'"
                . ' - only a matching DB sync fact is applied',
            );

            return;
        }

        $syncData = $signal->data instanceof SyncSignalDataInterface ? $signal->data : null;
        Hilos::$cluster?->noteDbReplica($syncData?->collectionKey);

        $workerServer = $this->findWorkerServer();
        if ($workerServer !== null) {
            $this->sendSyncToWorkers($workerServer, $signal, $originNodeId, origin: $dispatch);
        }

        $this->handleDaemonSignal($signal, $originNodeId);
    }

    /**
     * Stops believing this node's own copies of database rows when a node session starts.
     *
     * Implements {@see DbSyncSink}. Nothing is asked of the peer and nothing is asked about the
     * gap: the node re-reads from the database, which is where a row comes from in the first
     * place, so the answer is right whatever it missed while the link was down. Lazy collections
     * simply forget and fetch on the next read; eager ones re-read at once.
     *
     * The whole node re-reads, not just the master. Every process of it holds its own copies and
     * every one of them was equally deaf, so the workers are told through a frame of their own -
     * a write into each link's buffer, which is all the master does here besides re-reading what
     * it holds itself.
     *
     * No barrier, unlike a restore's re-hydrate: a barrier exists to hold a freeze until every
     * process has re-read, and here nobody is waiting on the answer. That is also why the
     * failure is contained rather than raised, on the same grounds as
     * {@see applyReHydrateContained()}: this runs on the master loop, from the peer handshake
     * handler, and an exception leaving here would end run() and take the node down the moment
     * a peer links. A node that could not re-read keeps rows it should not trust, which is bad;
     * a node that is dead is worse.
     *
     * @param string $nodeId Node whose new session just started
     */
    public function reReadOnNewSession(string $nodeId): void
    {
        Logger::info("Re-reading database-backed collections on a new session with node '{$nodeId}'");

        $workerServer = $this->findWorkerServer();
        if ($workerServer !== null) {
            $this->writeFrameToWorkers($workerServer, new WorkerDbReReadMessageDTO());
        }

        try {
            Hilos::$db?->reHydrateDbBackedCollections();
        } catch (HilosException $e) {
            Logger::error(
                "Could not re-read database-backed collections on a new session with node '{$nodeId}':"
                . " {$e->getMessage()}",
            );
        }
    }

    /**
     * Runs the existing numbered re-hydrate path and returns its verdict to the local executor.
     *
     * @param Closure(ReHydrateVerdict): void $onComplete Completion, failure, expiry or supersession
     */
    public function catchUpProtectedModeDatabase(Closure $onComplete): void
    {
        $workerServer = $this->findWorkerServer();
        if ($workerServer === null) {
            $onComplete(new ReHydrateVerdict(null, null, false, ['Protected-mode database catch-up has no worker server']));
            return;
        }
        $this->queueSignalEffectInDispatch(fn(SignalDispatch $dispatch): Generator => $this->reHydrateDelivery(
            $workerServer, null, new DbReHydrateSignalData(null), $this->applyReHydrateContained(...), $onComplete,
        ), null);
    }

    /**
     * Stages one snapshot a linked node streamed of its area of an RT collection - the whole
     * collection, or the rows or sets it owns - into this node's copy, and publishes it.
     *
     * Implements {@see RtSyncSink}. The staging is the work of the link's stream, run inside this
     * master's pump of the link ({@see self::pumpRtSyncStream()}) on its share: the rows are taken
     * as their parts are read and prepared before the next are taken, so the snapshot is never held
     * whole, and the stream reads the link's next operation only once the snapshot is answered - a
     * write the node made after the cut lands on the published copy, never under it. Until the
     * publication every reader of the copy sees it as it was.
     *
     * A whole-collection snapshot for a collection an agent of this node owns wholly, or one
     * carrying a row such an agent owns, is refused exactly as a delta is, and for the same reason:
     * two owners is the defect, not an input (HIL-589). The exemption a delta of the co-written
     * collection gets ({@see isMasterCoWritten()}) has no place here: a snapshot is only ever cut by
     * the node whose own agent owns its area ({@see sendRtSnapshotsToNode()}).
     *
     * The rows and sets an agent of this node claims are left out of the area, as on a worker's own
     * staging: never replaced and never swept, and a write of them here is this node's own (HIL-1178).
     * Within the rest of the area the carried rows replace the copy's, and a missing row is swept
     * only when it came from the sender - on every width, the whole collection included: rows of
     * another origin and of no known origin stay. A live change of a row of the area from the
     * snapshot's head on - between its parts as well, while the head of this master's FIFO serves
     * other links, this node's workers and holders' offers - is a writer the cut did not see: it
     * cancels the generation, and the sender is asked for another; its session asks no more after a
     * second such cancellation in a row, as that writer is a second owner of the area
     * ({@see PeerNodeSession::requestRtSnapshotAgain()}). A holder's offer of the collection made by the
     * node whose snapshot of it stages here is passed over meanwhile
     * ({@see self::applyRemoteRtReplicaOffer()}). A snapshot whose runtime or owners changed since
     * its final part arrived is asked for again as well. One a row of which failed its validator is
     * not asked for again, as the same cut would fail again - the next event asks (a new hold, a new
     * hand-over). A collection this process does not hold is read out and answered, as there is
     * nothing to stage it into.
     *
     * A snapshot canceled here and asked for again leaves the copy awaiting its node once more
     * ({@see RtCopyConfirmation::reopen()}): an answer the node already sent behind it does not cover
     * what the cancellation left out. The addressed answer follows the requested snapshot. It
     * names the exact attempt even when the import is canceled again or refused. Rows left
     * without a base keep their marks until the next confirming event.
     *
     * The publication writes down the origin of the rows that arrived and forgets that of the rows
     * swept, confirms the arrived rows as of the receipt of the snapshot's final part, and names the
     * swept rows that were frozen. Then the workers that read the collection are handed the change
     * row by row - a swept row deleted, an arrived one created, deleted first where the copy held it,
     * so a changed row is replaced there as well - and told of the thaw behind it; then the holds the link's stream keeps
     * on the collection's rows are lifted, and the snapshot is answered.
     *
     * @param string $originNodeId Id of the node at the other end of the link, which owns the area
     * @param RtSyncStreamSnapshot $snapshot Snapshot at its head
     * @param Closure(bool): void $settled The stream's answer
     * @param Closure(): void $recover Lifts the holds the link's stream keeps on the rows of the collection
     * @param Closure(bool): bool $askAgain Asks the linked node for another snapshot of the collection, told
     *     whether a live change of its area here canceled this one, and answers whether another is still to come
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @return Generator<int, RtWork, int, void> The staging on the stream's share, answered at its end
     * @throws LogicException When a portion arrives beyond the generation's reserve, or the generation is
     *     published inside a transaction
     * @throws NativeLogicException When a page lease or the selector broke under the generation
     * @throws InvalidArgumentException Never: the allowances are not negative
     * @throws HilosException Whatever a subscriber raises on an announcement of the published rows
     */
    public function stageRemoteRtSnapshot(
        string $originNodeId,
        RtSyncStreamSnapshot $snapshot,
        Closure $settled,
        Closure $recover,
        Closure $askAgain,
        ?SignalDispatch $origin = null,
    ): Generator {
        $origin ??= $this->directSignalDispatch(null);
        $collectionKey = $snapshot->collectionKey;
        $this->rtSnapshotsStaging[$collectionKey][$originNodeId] = ($this->rtSnapshotsStaging[$collectionKey][$originNodeId] ?? 0) + 1;
        try {
            yield from $this->stageRemoteRtSnapshotArea($originNodeId, $snapshot, $settled, $recover, $askAgain, $origin);
        } finally {
            if (--$this->rtSnapshotsStaging[$collectionKey][$originNodeId] === 0) {
                unset($this->rtSnapshotsStaging[$collectionKey][$originNodeId]);
            }
            if ($this->rtSnapshotsStaging[$collectionKey] === []) {
                unset($this->rtSnapshotsStaging[$collectionKey]);
            }
        }
    }

    /**
     * The staging of {@see self::stageRemoteRtSnapshot()}, counted there among the snapshots the node
     * stages here for as long as it runs.
     *
     * @param SignalDispatch $origin Operation owning this continuation
     * @param string $originNodeId Id of the node at the other end of the link, which owns the area
     * @param RtSyncStreamSnapshot $snapshot Snapshot at its head
     * @param Closure(bool): void $settled The stream's answer
     * @param Closure(): void $recover Lifts the holds the link's stream keeps on the rows of the collection
     * @param Closure(bool): bool $askAgain Asks the linked node for another snapshot, told whether a live change canceled this one,
     *     and answers whether another is still to come
     * @return Generator<int, RtWork, int, void> The staging on the stream's share, answered at its end
     * @throws LogicException When a portion arrives beyond the generation's reserve, or the generation is
     *     published inside a transaction
     * @throws NativeLogicException When a page lease or the selector broke under the generation
     * @throws InvalidArgumentException Never: the allowances are not negative
     * @throws HilosException Whatever a subscriber raises on an announcement of the published rows
     */
    private function stageRemoteRtSnapshotArea(
        string $originNodeId,
        RtSyncStreamSnapshot $snapshot,
        Closure $settled,
        Closure $recover,
        Closure $askAgain,
        SignalDispatch $origin,
    ): Generator {
        $collectionKey = $snapshot->collectionKey;
        $sourceMap = $this->agentManagerDaemon->rtNodeSourceMap();
        $originMap = $this->agentManagerDaemon->rtReplicaOriginMap();
        $confirmation = $this->agentManagerDaemon->rtCopyConfirmation();
        if ($snapshot->scope->isWhole() && $sourceMap->ownsFully($collectionKey)) {
            self::refuseSplitRtSnapshot($collectionKey, $originNodeId, $settled);

            return;
        }
        $claimsCurrent = $this->rtClaimScopeGuard($sourceMap, $collectionKey);
        $ownSetKeys = array_fill_keys($sourceMap->claimedSetKeys($collectionKey), true);
        $import = RtSnapshot::stage(
            $collectionKey,
            $snapshot->scope,
            $snapshot->cutRevision,
            leavesOut: static fn (string $stateId, ?string $setKey): bool => $sourceMap->owns($collectionKey, $stateId)
                || ($setKey !== null && isset($ownSetKeys[$setKey])),
            maySweep: static fn (string $stateId): bool => $originMap->nodeOfRow($collectionKey, $stateId) === $originNodeId,
            liveChangeCancels: true,
        );
        if (!$snapshot->scope->isWhole() && $collectionKey === Hilos::$rt?->connectionsRegistry()?->getCollectionName()) {
            // Observe the still-live identity before a later publication can restore an older value.
            $import->beforeRowReplacement(function (string $id): void {
                $this->findWebSocketServer()?->clientTarget($id)?->getClient()?->notePageReturnIdentityChanged();
            });
        }
        $read = $confirmation->readInterest($collectionKey);
        // A generation for a source this process does not hold is canceled from its start, and one
        // for a collection this node no longer reads is canceled here: its copy is being dropped.
        $held = $confirmation->isRead($collectionKey) && $import->advance(new RtWorkBudget(0, 0)) !== RtSnapshotStatus::Canceled;
        if (!$held) {
            $import->cancel();
        }
        $carried = [];
        while (!$snapshot->isWhole() || $snapshot->hasRows()) {
            if ($snapshot->isLost()) {
                $import->cancel();
                Logger::warning("An RT snapshot of {$collectionKey} from node '{$originNodeId}' was lost before its end;"
                    . ' the next event asks for another');

                return;
            }
            $rows = $snapshot->takeRows(RtSnapshotImport::DEFAULT_RESERVE_BYTES);
            if ($rows === null) {
                yield new RtWork();
                continue;
            }
            if ($claimsCurrent()) {
                foreach ($rows->ids as $stateId) {
                    if ($sourceMap->ownsFully($collectionKey, $stateId)) {
                        $import->cancel();
                        self::refuseSplitRtSnapshot($collectionKey, $originNodeId, $settled);

                        return;
                    }
                }
                if ($held) {
                    array_push($carried, ...$rows->ids);
                    $import->append($rows);
                    yield from self::prepareStagedRtSnapshot($import, $claimsCurrent);
                }
            } else {
                $import->cancel();
            }
        }
        if (!$held) {
            $settled(true, $origin);

            return;
        }
        $import->finishInput();
        $receipt = $snapshot->receipt();
        $receipt = $receipt instanceof RtReplicaConfirmation ? $receipt : null;
        $wasFrozen = null;
        $wereHeld = [];
        $published = null;
        $import->whenPublished(function (iterable $arrived, iterable $swept) use (
            $collectionKey,
            $originNodeId,
            $originMap,
            $receipt,
            $origin,
            &$wasFrozen,
            &$wereHeld,
            &$published,
        ): void {
            $arrivedIds = [];
            $sweptIds = [];
            foreach ($arrived as $stateId => $_) {
                $arrivedIds[] = (string)$stateId;
            }
            foreach ($swept as $stateId => $_) {
                $sweptIds[] = (string)$stateId;
            }
            $replacedIds = array_values(array_filter($arrivedIds, static fn (string $stateId): bool => isset($wereHeld[$stateId])));
            $originMap->note($originNodeId, $collectionKey, $arrivedIds);
            foreach ($sweptIds as $stateId) {
                $originMap->forget($collectionKey, $stateId);
            }
            // The publication installed the marks less those of the rows it swept, so the swept rows
            // that thawed are named by the marks taken right before it.
            $thawed = [
                ...array_values(array_filter($sweptIds, static fn (string $stateId): bool => $wasFrozen($stateId) !== null)),
                ...$this->confirmRemoteRtRows($origin, $collectionKey, $arrivedIds, $receipt),
            ];
            $thaws = [];
            foreach ($thawed as $stateId) {
                $thaws[$stateId] = $this->rtReplicaHandoverThaws[$collectionKey][$stateId] = new RtReplicaHandoverThaw($collectionKey, $stateId);
            }
            $published = [$arrivedIds, [...$sweptIds, ...$replacedIds], $thaws];
        });
        $mayPublish = fn (): bool => $claimsCurrent() && $confirmation->isRead($collectionKey)
            && $confirmation->readInterest($collectionKey) === $read && ($receipt === null || $receipt->isCurrent($originMap, $sourceMap));
        while (true) {
            $granted = yield new RtWork(self::RT_SNAPSHOT_BYTES_PER_WORK);
            if ($published === null && !$mayPublish()) {
                $status = RtSnapshotStatus::Canceled;
                break;
            }
            $budget = new RtWorkBudget(self::RT_SNAPSHOT_STEPS_PER_WORK, $granted);
            $status = $import->advance($budget);
            if ($status === RtSnapshotStatus::Ready) {
                yield from $this->finishRtReplicaHandoverRegistrations();
                if (!$mayPublish()) {
                    $status = RtSnapshotStatus::Canceled;
                    break;
                }
                $wasFrozen = RtStaleness::capture($collectionKey);
                $wereHeld = array_flip(RtSnapshot::heldKeys($collectionKey, $carried));
                $import->publish();
            } elseif ($status !== RtSnapshotStatus::Building
                && ($status !== RtSnapshotStatus::Published || !self::isRtWorkSpent($budget))) {
                break;
            }
        }
        if ($status !== RtSnapshotStatus::Published || $published === null) {
            $import->cancel();
            $settled(false, $origin);
            if ($status === RtSnapshotStatus::Refused) {
                Logger::error("A row of the RT snapshot of {$collectionKey} from node '{$originNodeId}' failed its validator;"
                    . ' another is asked for on the next event only');

                return;
            }
            $byLiveChange = $import->wasCanceledByLiveChange();
            Logger::warning("The RT snapshot of {$collectionKey} from node '{$originNodeId}' was canceled "
                . ($byLiveChange ? 'by a write of its area here' : 'before its publication'));
            // A cancellation from a retired period of reading cannot open a repair for its successor.
            if ($confirmation->isRead($collectionKey) && $confirmation->readInterest($collectionKey) === $read) {
                $askAgain($byLiveChange);
            }

            return;
        }
        [$arrivedIds, $droppedIds, $thaws] = $published;
        $this->signalDispatcher?->onIdentitySourceChanged($collectionKey);
        if ($collectionKey === StateHilosUpload::RT_COLLECTION) {
            $this->uploadMemory?->onUploadsChanged();
        }
        $workerServer = $this->findWorkerServer();
        if ($workerServer !== null) {
            $arrived = array_fill_keys($arrivedIds, true);
            foreach ($droppedIds as $stateId) {
                yield new RtWork();
                yield from $this->finishRtReplicaHandoverRegistrations();
                $this->streamRtSyncToWorkers($workerServer, new RtSyncDeletedSignalData($collectionKey, $stateId), $origin);
                if (isset($thaws[$stateId]) && !isset($arrived[$stateId])) {
                    yield from $this->finishRtReplicaHandoverThaw($thaws[$stateId], $workerServer, $origin);
                    unset($thaws[$stateId]);
                }
            }
            foreach ($arrivedIds as $stateId) {
                yield new RtWork();
                yield from $this->finishRtReplicaHandoverRegistrations();
                $row = RtSnapshot::row($collectionKey, $stateId);
                if ($row !== null) {
                    $this->streamRtSyncToWorkers($workerServer, new RtSyncCreatedSignalData($collectionKey, $stateId, $row), $origin);
                }
                if (isset($thaws[$stateId])) {
                    yield from $this->finishRtReplicaHandoverThaw($thaws[$stateId], $workerServer, $origin);
                    unset($thaws[$stateId]);
                }
            }
        }
        foreach ($thaws as $thaw) {
            yield from $this->finishRtReplicaHandoverRegistrations();
            yield from $this->finishRtReplicaHandoverThaw($thaw, null, $origin);
        }
        // The snapshot is a base again for the rows of it whose streamed operation this node refused:
        // the link's later operations of them are applied, and their copy here thaws (H4).
        $recover();
        $confirmation->notePublished($collectionKey, $originNodeId);
        $settled(true, $origin);
    }

    /**
     * Keeps the same local selection from the first input visit through the publication.
     * A claim that was taken and released between visits still invalidates the candidate.
     *
     * @param RtNodeSourceMap $sourceMap Original owner of the master's local claims
     * @param string $collectionKey Collection being staged
     * @return Closure(): bool Whether the original local selection still applies
     */
    private function rtClaimScopeGuard(RtNodeSourceMap $sourceMap, string $collectionKey): Closure
    {
        $revision = $sourceMap->collectionRevision($collectionKey);
        return fn (): bool => $sourceMap === $this->agentManagerDaemon->rtNodeSourceMap()
            && $revision === $sourceMap->collectionRevision($collectionKey);
    }

    /**
     * Refuses a snapshot that reaches for what an agent of this node owns wholly, with the line a
     * delta of it is refused with ({@see self::stageRemoteRtSnapshot()}).
     *
     * @param string $collectionKey RT collection the snapshot is for
     * @param string $originNodeId Node that cut it
     * @param Closure(bool): void $settled The stream's answer
     */
    private static function refuseSplitRtSnapshot(string $collectionKey, string $originNodeId, Closure $settled): void
    {
        Logger::warning("RT collection {$collectionKey} has truth sources on two nodes: local and {$originNodeId}");
        $settled(false);
    }

    /**
     * Advances a generation over the portion just appended, on the stream's share, until its reserve
     * is free for the next portion.
     *
     * @param RtSnapshotImport $import Generation staging a snapshot
     * @param Closure(): bool $claimsCurrent Whether the input still has its original selection
     * @return Generator<int, RtWork, int, void> Its preparation, one unit of work per request
     * @throws NativeLogicException When a page lease or the selector broke under the generation
     * @throws InvalidArgumentException Never: the allowances are not negative
     * @throws HilosException Whatever the generation's preparation raises past its own refusals
     */
    private static function prepareStagedRtSnapshot(RtSnapshotImport $import, Closure $claimsCurrent): Generator
    {
        do {
            $granted = yield new RtWork(self::RT_SNAPSHOT_BYTES_PER_WORK);
            if (!$claimsCurrent()) {
                $import->cancel();
                return;
            }
            $budget = new RtWorkBudget(self::RT_SNAPSHOT_STEPS_PER_WORK, $granted);
            $import->advance($budget);
        } while (self::isRtWorkSpent($budget));
    }

    /**
     * @param RtWorkBudget $budget Allowance a generation advanced on
     * @return bool Whether it ran out on either axis, so the generation may have work left it could not take
     * @throws InvalidArgumentException Never: the probe asks for one byte
     */
    private static function isRtWorkSpent(RtWorkBudget $budget): bool
    {
        return $budget->take(1) === null;
    }

    /**
     * Tops this node's copy of one RT collection up with rows a holder offered it.
     *
     * Implements {@see RtSyncSink}. The other way round from {@see stageRemoteRtSnapshot()} in
     * every respect that matters (HIL-823): the sender owns none of what it sends, speaks for no
     * scope, and therefore nothing here is replaced and nothing is deleted. Rows already present
     * are passed over, so several holders answering one query cost nothing after the first, and a
     * row this node's own workers wrote between the question and the answer survives it.
     *
     * Rows an agent of this node has CLAIMED are passed over too, written or not: this node is
     * their source of truth, and a copy of how they looked elsewhere is not an improvement on
     * having none yet. The rows of a set claimed here are passed over the same way - this node
     * is where they come from (HIL-1116).
     *
     * The whole frame is never refused, and that is the second difference. A snapshot overlapping
     * this node's own claim is the symptom of a truth source that has split in two; an offer
     * overlapping it is ordinary, since a holder keeps replicas of the very rows this node
     * writes. Refusing all ten because one is mine would lose the nine this node came for.
     *
     * The origin map records the replicas that land. The receipt confirms freshness as a
     * hand-over does; a later loss of that origin still freezes a retained offer's rows.
     *
     * An offer of a collection nothing on this node reads is passed over whole, when its turn in
     * the effect queue comes: the answer was asked while a reader was there, and a copy landing
     * after the last one went would be kept current by nobody - the owners stop addressing its
     * deltas here once they hear of it. So is an offer made by a node whose snapshot of the
     * collection stages here then ({@see self::stageRemoteRtSnapshot()}): the snapshot carries the
     * rows the offer does, and a write of them under it would cancel it as a writer of its area.
     * And so is an offer of a collection whose copy waits for the nodes this node's announcement
     * reached ({@see RtCopyConfirmation}): a row a holder still keeps after its owner deleted it
     * would be written under the holder's name, and the owner's snapshot sweeps only its own. Once a
     * snapshot of the collection by a node linked now was published here, an offer of rows that node
     * wrote is passed over too ({@see RtCopyConfirmation::wasHandedOver()}): that node brings its own
     * rows - on the handshake and in answer to the announcement - and a holder's copy of one may be a
     * row it deleted since. The rows of a node whose link closed come from the holders alone, and so do
     * the rows of a linked node no snapshot of the collection came from: an owner short of an operation
     * hands nothing over (HIL-696) - even beside another node's snapshot of its own area of the same
     * collection - and its rows have no other way here.
     *
     * @param PeerNodeSession $session Exact session of the holder offering these rows
     * @param string $originNodeId Id of the node that wrote these rows
     * @param string $collectionKey RT collection being topped up
     * @param array<string, array<string, mixed>> $rows Rows by state id, as the holder keeps them
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @throws HilosException Whatever the write of the missing rows raises
     */
    public function applyRemoteRtReplicaOffer(
        PeerNodeSession $session, string $originNodeId, string $collectionKey, array $rows, ?SignalDispatch $origin = null,
    ): void {
        if ($this->signalDispatcher?->isAttached() ?? false) {
            $owner = WeakReference::create($this);
            $this->queueSignalEffectInDispatch(static function (SignalDispatch $dispatch) use (
                $owner, $session, $originNodeId, $collectionKey, $rows,
            ): Generator {
                if ($session->session->endReason() !== null || ($daemon = $owner->get()) === null) {
                    return;
                }
                $confirmation = $daemon->rtCopyConfirmation();
                while (($through = $confirmation->uncheckedReplicaFreezeTail($collectionKey)) !== null) {
                    yield from $daemon->advanceReplicaFreezeReadiness($confirmation->checkReplicaFreezeReadiness($collectionKey, $through));
                    if ($session->session->endReason() !== null || $daemon->rtCopyConfirmation() !== $confirmation) {
                        return;
                    }
                }
                $daemon->applyRemoteRtReplicaOfferInDispatch($dispatch, $session, $originNodeId, $collectionKey, $rows);
            }, $origin, peerApplyContext: "RT replica offer from node '{$originNodeId}'",
                rtConfirmation: $this->captureRtSyncReceipt($originNodeId), defer: true);
            return;
        }
        $this->applyRemoteRtReplicaOfferInDispatch($origin ?? $this->directSignalDispatch(null), $session, $originNodeId, $collectionKey, $rows);
    }

    /**
     * @param SignalDispatch $dispatch Exact operation executing this apply
     * @param PeerNodeSession $session Original holder, retained across writer changes
     * @param string $originNodeId Id of the node that wrote these rows
     * @param string $collectionKey RT collection being topped up
     * @param array<string, array<string, mixed>> $rows Rows by state id, as the holder keeps them
     * @throws HilosException Whatever the write of the missing rows raises
     */
    private function applyRemoteRtReplicaOfferInDispatch(
        SignalDispatch $dispatch,
        PeerNodeSession $session,
        string $originNodeId,
        string $collectionKey,
        array $rows,
    ): void {
        if ($session->session->endReason() !== null
            || $this->agentManagerDaemon->workerReaderMap()->holders(SourceChange::KIND_RT, $collectionKey) === []) {
            return;
        }
        // The same node's snapshot of the collection stages here: it carries these very rows, and
        // writing them under it would cancel it as a writer of its area.
        if (isset($this->rtSnapshotsStaging[$collectionKey][$originNodeId])) {
            return;
        }
        // While an owner confirmation is missing, a holder can bring back a row the owner has deleted.
        $confirmation = $this->agentManagerDaemon->rtCopyConfirmation();
        if ($confirmation->isAwaited($collectionKey)) {
            return;
        }
        // The node spoke for its rows of the collection: linked, it brings what it wrote itself, and its row
        // a holder still keeps may be one it deleted since.
        if ($confirmation->wasHandedOver($collectionKey, $originNodeId) && $this->isNodeLinked($originNodeId)) {
            return;
        }
        $sourceMap = $this->agentManagerDaemon->rtNodeSourceMap();
        $held = RtSnapshot::heldKeys($collectionKey, array_map(strval(...), array_keys($rows)));
        $ownSetKeys = $sourceMap->claimedSetKeys($collectionKey);
        $missing = [];
        foreach ($rows as $stateId => $row) {
            if (
                in_array((string)$stateId, $held, true)
                || $sourceMap->owns($collectionKey, (string)$stateId)
                || in_array(RtSnapshot::setKeyOfRow($collectionKey, $row), $ownSetKeys, true)
            ) {
                continue;
            }

            $missing[(string)$stateId] = $row;
        }

        if ($missing === []) {
            return;
        }

        // Replacement in the bounds of keys this node holds nothing under, which is creation and
        // nothing else: there is no row inside those bounds for the write to sweep away.
        $delivered = array_map(strval(...), array_keys($missing));
        RtSnapshot::replaceScope($collectionKey, $delivered, $missing);

        $this->agentManagerDaemon->rtReplicaOriginMap()->note($originNodeId, $collectionKey, $delivered);
        $thawed = $this->confirmRemoteRtRows($dispatch, $collectionKey, $delivered);
        $this->signalDispatcher?->onIdentitySourceChanged($collectionKey);

        $workerServer = $this->findWorkerServer();
        if ($workerServer === null) {
            return;
        }

        // Creations only, and not one deletion: nothing was deleted for a worker to be told about.
        // The readers are told of the thaw behind them.
        foreach ($missing as $stateId => $row) {
            $this->streamRtSyncToWorkers($workerServer, new RtSyncCreatedSignalData($collectionKey, (string)$stateId, $row), $dispatch);
        }
        $this->thawOnWorkers($collectionKey, $thawed);
    }

    /**
     * Replaces native handles while retaining the completed same-source ownership cache.
     *
     * @throws EventLoopException When the fact-only ready handle cannot bind
     */
    private function attachRtOwnershipEventLoop(): void
    {
        $this->rtOwnershipAttached = true;
        $this->bindRtOwnershipEventLoop();
        $this->reconcileRtOwnershipSources();
    }

    /** Terminal detach removes only this binding and cancels queued native work before base cleanup. */
    private function detachRtOwnershipEventLoop(): void
    {
        $this->rtOwnershipAttached = false;
        ++$this->rtOwnershipGeneration;
        $this->rtOwnershipWork?->close();
        $this->rtOwnershipWork = null;
        if ($this->rtOwnershipWake !== null) {
            RtMembershipVersion::removeOwnershipWake($this->rtOwnershipWake);
            $this->rtOwnershipWake = null;
        }
        $this->rtOwnershipDue = false;
        $this->rtOwnershipBasisKnown = false;
        $this->rtOwnershipBoundAgents = null;
        $this->rtOwnershipBoundMap = null;
        $this->rtOwnershipBoundRuntime = null;
        $this->rtOwnershipBoundMesh = null;
        $this->rtOwnershipObservedReportRevision = null;
        $this->rtOwnershipMountRevision = null;
    }

    /** @throws EventLoopException When a replacement ready handle cannot bind */
    private function bindRtOwnershipEventLoop(): void
    {
        ++$this->rtOwnershipGeneration;
        $this->rtOwnershipWork?->close();
        if ($this->rtOwnershipWake !== null) {
            RtMembershipVersion::removeOwnershipWake($this->rtOwnershipWake);
        }
        $owner = WeakReference::create($this);
        $generation = $this->rtOwnershipGeneration;
        $this->rtOwnershipWork = $this->eventLoop->createReadyWork(static function () use ($owner, $generation): void {
            $manager = $owner->get();
            if ($manager !== null && $manager->rtOwnershipGeneration === $generation && $manager->rtOwnershipSourcesCurrent()) {
                $manager->rtOwnershipDue = true;
            }
        });
        $this->rtOwnershipWake = static function (?string $collectionKey, ?string $stateId) use ($owner, $generation): void {
            $manager = $owner->get();
            if ($manager === null || $manager->rtOwnershipGeneration !== $generation || !$manager->rtOwnershipSourcesCurrent()) {
                return;
            }
            $map = $manager->rtOwnershipBoundMap?->get();
            if ($collectionKey === null || ($map !== null && $map->hasFullNamedRows($collectionKey)
                && ($stateId === null || $map->ownsFully($collectionKey, $stateId)))) {
                $manager->rtOwnershipDue = true;
                $manager->rtOwnershipWork?->markReady();
            }
        };
        RtMembershipVersion::setOwnershipWake($this->rtOwnershipWake);
        if ($this->rtOwnershipDue) {
            $this->rtOwnershipWork->markReady();
        }
    }

    /** @return bool Whether a native cue still belongs to the exact current source graph */
    private function rtOwnershipSourcesCurrent(): bool
    {
        return $this->rtOwnershipAttached && !$this->shouldExit && $this->rtOwnershipBasisKnown
            && $this->rtOwnershipBoundAgents?->get() === $this->agentManagerDaemon
            && $this->rtOwnershipBoundMap?->get() === $this->agentManagerDaemon->rtNodeSourceMap()
            && !$this->reportFrameSourceChanged($this->rtOwnershipBoundRuntime, Hilos::$rt)
            && !$this->reportFrameSourceChanged($this->rtOwnershipBoundMesh, $this->findPeerServer());
    }

    /**
     * Pre-wait reconciliation reads only pointers and scalar revisions. Every synchronous map
     * note/release, including worker release and equal re-report, advances that ledger's revision.
     * No global membership revision, claim walk, presence read or serialization belongs here.
     *
     * @throws EventLoopException When a changed source needs a replacement native binding
     */
    private function reconcileRtOwnershipSources(): void
    {
        if (!$this->rtOwnershipAttached) {
            return;
        }
        if ($this->shouldExit) {
            $this->detachRtOwnershipEventLoop();
            return;
        }
        $map = $this->agentManagerDaemon->rtNodeSourceMap();
        $runtime = Hilos::$rt;
        $mesh = $this->findPeerServer();
        $revision = $map->revision();
        $mount = $runtime?->snapshotMountRevision();
        if (!$this->rtOwnershipSourcesCurrent()) {
            $this->rtOwnershipBoundAgents = WeakReference::create($this->agentManagerDaemon);
            $this->rtOwnershipBoundMap = WeakReference::create($map);
            $this->rtOwnershipBoundRuntime = $runtime === null ? null : WeakReference::create($runtime);
            $this->rtOwnershipBoundMesh = $mesh === null ? null : WeakReference::create($mesh);
            $this->rtOwnershipBasisKnown = true;
            $this->rtOwnershipDue = true;
            $this->bindRtOwnershipEventLoop();
        }
        if ($this->rtOwnershipObservedReportRevision !== $revision || $this->rtOwnershipMountRevision !== $mount) {
            $this->rtOwnershipObservedReportRevision = $revision;
            $this->rtOwnershipMountRevision = $mount;
            $this->rtOwnershipDue = true;
        }
        if ($this->rtOwnershipDue) {
            $this->rtOwnershipWork?->markReady();
        }
    }

    /**
     * Driver wait eligibility after reconcileRtOwnershipSources(), including synchronous
     * facts arriving after the guarded phase even when the native ready queue has been consumed.
     *
     * @return bool Whether current ownership owes a guarded pass, without walking any live scope
     */
    private function hasRunnableRtOwnership(): bool
    {
        return $this->rtOwnershipAttached && !$this->shouldExit && $this->rtOwnershipDue;
    }

    /**
     * Offers under the ordinary manager guard before interest, missing queries and source dispatch.
     * Native callbacks only cue this phase; failures retain its debt instead of completing a prefix.
     *
     * @throws EventLoopException When source reconciliation cannot bind
     */
    private function dispatchRtOwnership(): void
    {
        $this->reconcileRtOwnershipSources();
        if (!$this->hasRunnableRtOwnership()) {
            return;
        }
        $this->rtOwnershipWork?->cancel();
        $this->rtOwnershipDue = false;
        try {
            $mesh = $this->findPeerServer();
            $this->sendRtClaims($mesh);
            $this->offerRtSnapshotsOnOwnershipChange($mesh);
        } catch (Throwable $failure) {
            $this->rtOwnershipDue = true;
            $this->rtOwnershipWork?->markReady();
            throw $failure;
        } finally {
            $this->reconcileRtOwnershipSources();
        }
    }

    /**
     * Offers this node's RT state to every linked peer when what it owns has just changed.
     *
     * The initial source interest picture covers a new reader. This path covers an owner
     * appearing while the readers' sessions already exist, including between writers. An agent
     * can register after its node joined or move to a node already in the mesh.
     *
     * Without this, that second order loses the row for good. The very first write of a row is
     * a CREATE, and it is announced only if the master already knows its collection is owned here
     * - which is a report travelling from the same worker, in the same breath. Lose that race and
     * the create is never announced; every write after it is an UPDATE, and a node without the row
     * drops updates for it ({@see RtSyncApplicator::applyUpdated()}). Nothing else would ever
     * bring it, because delivery has no retries (HIL-183) and the next hand-over is the next
     * handshake, which may never come.
     *
     * The signature is what this node owns, not the rows: an offer per write would be a snapshot
     * per delta. Unchanged report and membership revisions skip the claim walk entirely. A new
     * basis rebuilds the original signature before deciding whether an offer is owed; a repeated
     * report or unrelated membership change cannot create a second offer by itself.
     *
     * Protected for the reason {@see sendRtSnapshotsToNode()} is: it is how a subclass sees what
     * this node hands over.
     *
     * @param ?RtSyncMesh $mesh Peer server of this node, or null off-cluster
     */
    protected function offerRtSnapshotsOnOwnershipChange(?RtSyncMesh $mesh): void
    {
        $map = $this->agentManagerDaemon->rtNodeSourceMap();
        $agents = WeakReference::create($this->agentManagerDaemon);
        $peer = $mesh instanceof PeerServer ? WeakReference::create($mesh) : null;
        $this->rtCopyConfirmation()->observeLocalOwnership(
            static fn (string $key): ?bool => self::isHandedOverInSnapshot($key) ? $agents->get()?->rtNodeSourceMap()->ownsFully($key) : null,
            $peer === null ? null : static fn (): bool => $peer->get()?->hasRtSnapshotSessions() ?? false,
        );
        $reportRevision = $map->revision();
        $membershipRevision = RtMembershipVersion::current();
        $sameRuntime = Hilos::$rt === null ? $this->rtOwnershipRuntime === null : $this->rtOwnershipRuntime?->get() === Hilos::$rt;
        if (!$this->rtCopyOwnershipPending && $this->rtOwnershipSourceMap?->get() === $map && $this->rtOwnershipReportRevision === $reportRevision
            && $this->rtOwnershipMembershipRevision === $membershipRevision && $sameRuntime) {
            return;
        }
        $owner = WeakReference::create($this);
        $transport = $mesh === null ? null : WeakReference::create($mesh);
        $this->dispatchSourceWork(static function (SignalDispatch $dispatch) use ($owner, $transport): Generator {
            yield from $owner->get()?->publishRtOwnership($transport, $dispatch) ?? [];
        }, null, defer: true);
    }

    /**
     * @param ?WeakReference<RtSyncMesh> $transport Snapshot transport captured on the guarded pass
     * @param SignalDispatch $dispatch Causal operation of the ownership transition
     * @return Generator<int, void> Builds the local claim view, then visits the exact original recipients
     */
    private function publishRtOwnership(?WeakReference $transport, SignalDispatch $dispatch): Generator
    {
        $map = $this->agentManagerDaemon->rtNodeSourceMap();
        $reportRevision = $map->revision();
        $membershipRevision = RtMembershipVersion::current();
        $runtime = Hilos::$rt;
        $current = fn (): bool => $map === $this->agentManagerDaemon->rtNodeSourceMap() && $reportRevision === $map->revision()
            && $runtime === Hilos::$rt && $membershipRevision === RtMembershipVersion::current();
        $plan = $map->sourceReports()->plan();
        yield from $plan->build();
        $signature = yield from self::rtOwnershipSignature($plan);
        if (!$current()) {
            $this->rtOwnershipDue = true;
            $this->rtOwnershipWork?->markReady();
            return;
        }
        if ($transport !== null && $transport->get() === null) {
            return;
        }
        $mesh = $transport?->get();
        $sessions = $mesh instanceof PeerServer ? $mesh->rtSnapshotSessionCandidates() : ($mesh?->rtSnapshotSessions() ?? []);
        if ($this->rtCopyOwnershipPending || $signature !== $this->rtOwnershipSignature) {
            $this->rtCopyOwnershipPending = true;
            yield from $this->refreshRtCopyOwnership($mesh, $plan, $current, $dispatch);
        }
        if ($signature !== $this->rtOwnershipSignature) {
            foreach ($sessions as $session) {
                yield;
                if (!$current()) {
                    $this->rtOwnershipDue = true;
                    $this->rtOwnershipWork?->markReady();
                    return;
                }
                if ($session !== null) {
                    $this->sendRtSnapshotsToNode($mesh, $session);
                }
            }
        }
        if ($current()) {
            $this->rtCopyOwnershipPending = false;
            $this->rtOwnershipSignature = $signature;
            $this->rtOwnershipSourceMap = WeakReference::create($map);
            $this->rtOwnershipRuntime = $runtime === null ? null : WeakReference::create($runtime);
            $this->rtOwnershipReportRevision = $reportRevision;
            $this->rtOwnershipMembershipRevision = $membershipRevision;
        } else {
            $this->rtOwnershipDue = true;
            $this->rtOwnershipWork?->markReady();
        }
    }

    /**
     * @param RtSourcePlan $plan Complete ordered scopes of one report basis
     * @return Generator<int, void, mixed, string> Scope and row presence signature, built one name at a time
     */
    private static function rtOwnershipSignature(RtSourcePlan $plan): Generator
    {
        // Which of the claimed rows this node can actually answer for, and not what is in them.
        // A claim is made when an agent registers; the row it claims is written a moment later,
        // and between the two an offer carries nothing for that key. Keyed on claims alone, the
        // signature does not move when the row finally lands, so no second offer is made and a
        // peer that missed the CREATE never learns the row: every write after the first is an
        // UPDATE, and a node without the row drops it. Presence moves this signature on the first
        // write and on a removal - the two rare events - while an ordinary update leaves it
        // alone, so this is still not a snapshot per delta. A changed basis walks the declared
        // keys and asks presence rather than serializing rows; stable passes skip that rebuild.
        // The rows of a set are left out of presence, and on purpose (HIL-1116): a row of a set
        // is born by ordinary work, and moving the signature on each birth would be a snapshot of
        // the set per write. Every moment a neighbour could have missed a birth - the handshake,
        // a new reader's interest, a change of ownership - hands the set over on its own.
        $signature = hash_init('sha256');
        foreach ($plan->fullyOwnedCollections as $collectionKey) {
            hash_update($signature, serialize($collectionKey));
            yield;
        }
        foreach ([$plan->keyScopes, $plan->setScopes] as $axis => $scopes) {
            hash_update($signature, serialize($axis));
            foreach ($scopes as $collectionKey => $keys) {
                hash_update($signature, serialize([$collectionKey, count($keys)]));
                yield;
                foreach ($keys as $key) {
                    hash_update($signature, serialize($key));
                    if ($axis === 0) {
                        hash_update($signature, serialize(RtSnapshot::heldKeys($collectionKey, [$key]) !== []));
                    }
                    yield;
                }
            }
        }
        return hash_final($signature);
    }

    /**
     * Moves the readiness gate with effective full ownership while the reader picture stays in place.
     * Live remote claims supply the addressed repairs for a collection that was wholly owned here.
     *
     * @param ?RtSyncMesh $mesh Current snapshot transport
     * @param RtSourcePlan $plan Effective local claims
     * @param Closure(): bool $current Whether the captured ownership basis still applies
     * @param SignalDispatch $dispatch Original ownership transition
     * @return Generator<int, void> Local cleanup and registration of the complete release cohort
     */
    private function refreshRtCopyOwnership(?RtSyncMesh $mesh, RtSourcePlan $plan, Closure $current, SignalDispatch $dispatch): Generator
    {
        $confirmation = $this->agentManagerDaemon->rtCopyConfirmation();
        if (!$confirmation->awaitsPeers()) {
            return;
        }
        $eligible = [];
        foreach ($confirmation->readInterests() as $key => $_) {
            yield;
            if (!isset($plan->fullWholeClaims[$key]) && self::isHandedOverInSnapshot((string)$key)) {
                $eligible[] = (string)$key;
            }
        }
        if (!$current()) {
            return;
        }
        $local = yield from $confirmation->useLocalCopiesDelivery($plan->fullyOwnedCollections);
        if (!$current()) {
            return;
        }
        $this->sendConfirmedRtCopies($local, $dispatch);
        $remote = yield from $confirmation->requireRemoteCopiesDelivery($eligible);
        if ($mesh instanceof PeerServer && $remote !== []) {
            yield from $this->repairRtCopiesAfterLocalRelease($mesh, $remote, $current, $dispatch);
        } elseif ($current()) {
            foreach ($remote as $key) {
                yield;
                if (!$current()) {
                    return;
                }
                $confirmation->finishLocalRelease($key);
            }
            $this->sendConfirmedRtCopies($remote, $dispatch);
        }
    }

    /**
     * Registers every exact source before the first repair can answer or end a session inline.
     *
     * @param PeerServer $mesh Owner of the current claims and their sessions
     * @param list<string> $collections Collections that lost full local ownership
     * @param Closure(): bool $current Whether the captured ownership basis still applies
     * @param SignalDispatch $dispatch Original ownership transition
     * @return Generator<int, void> One claim candidate, registration or send per step
     */
    private function repairRtCopiesAfterLocalRelease(
        PeerServer $mesh, array $collections, Closure $current, SignalDispatch $dispatch,
    ): Generator {
        $repairs = [];
        $released = [];
        $confirmation = $this->rtCopyConfirmation();
        foreach ($collections as $collectionKey) {
            $released[$collectionKey] = true;
            yield;
        }
        $transport = WeakReference::create($mesh);
        foreach ($mesh->rtSnapshotSessionCandidates() as $session) {
            yield;
            if (!$current()) {
                break;
            }
            if ($session === null) {
                continue;
            }
            $picture = $mesh->freshRtClaimPicture($session);
            if ($picture === null) {
                continue;
            }
            foreach ($collections as $collectionKey) {
                yield;
                if (!$current()) {
                    break 2;
                }
                if (!isset($picture->repairCollections[$collectionKey]) || $mesh->freshRtClaimPicture($session) !== $picture) {
                    continue;
                }
                $wait = $session->prepareRtSnapshotRepair($collectionKey, claim: static fn (PeerNodeSession $peer): bool =>
                    isset($transport->get()?->freshRtClaimPicture($peer)?->repairCollections[$collectionKey]));
                if ($wait !== null) {
                    $repairs[] = [$session, $wait, $confirmation->readInterest($collectionKey)];
                }
            }
        }
        $failure = null;
        foreach ($repairs as [$session, $wait, $read]) {
            yield;
            if ($failure === null && $current() && $confirmation->readInterest($wait->collectionKey) === $read
                && $this->canQueryRtHolder($wait->collectionKey, true) && $session->rtSnapshotRepair($wait->repairId) === $wait
                && isset($mesh->freshRtClaimPicture($session)?->repairCollections[$wait->collectionKey])) {
                try {
                    $mesh->sendRtSnapshotRepair($session, $wait->collectionKey, $wait->repairId);
                } catch (Throwable $raised) {
                    $failure = $raised;
                }
            } else {
                $session->cancelUnsentRtSnapshotRepair($wait);
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
        $finish = yield from $confirmation->prepareLocalRelease($released);
        if ($current()) {
            $finish();
            $this->sendConfirmedRtCopies($collections, $dispatch);
        }
    }

    /**
     * Queues the current immutable reports independently of row snapshot offers.
     *
     * @param ?RtClaimMesh $mesh Registered publisher, or null off-cluster
     */
    protected function sendRtClaims(?RtClaimMesh $mesh): void
    {
        if ($mesh === null) {
            $this->rtClaimsMesh = null;
            return;
        }
        $map = $this->agentManagerDaemon->rtNodeSourceMap();
        $revision = $map->revision();
        if ($this->rtClaimsMesh?->get() === $mesh && $this->rtClaimsSourceMap?->get() === $map && $this->rtClaimsReportRevision === $revision) {
            return;
        }
        $this->rtClaimsMesh = WeakReference::create($mesh);
        $this->rtClaimsSourceMap = WeakReference::create($map);
        $this->rtClaimsReportRevision = $revision;
        $reports = $map->sourceReports();
        $owner = WeakReference::create($this);
        $transport = $this->rtClaimsMesh;
        $source = $this->rtClaimsSourceMap;
        $this->dispatchSourceWork(static function (SignalDispatch $dispatch) use ($owner, $transport, $source, $reports): Generator {
            $claims = yield from self::buildRtClaims($reports);
            $current = static function () use ($owner, $source, $reports, $transport): bool {
                $daemon = $owner->get();
                $map = $source->get();
                $mesh = $transport->get();
                return $daemon !== null && !$daemon->shouldExit && $transport === $daemon->rtClaimsMesh
                    && $map !== null && $map === $daemon->agentManagerDaemon->rtNodeSourceMap() && $reports === $map->sourceReports()
                    && (!$mesh instanceof PeerServer || $mesh === $daemon->findPeerServer());
            };
            $mesh = $transport->get();
            if ($mesh instanceof PeerServer) {
                yield from $mesh->announceRtClaimsDelivery($claims, $dispatch, $current);
            } elseif ($current()) {
                $mesh?->announceRtClaims($claims, $dispatch);
            }
        }, null);
    }

    /**
     * @param RtSourceReports $reports Immutable snapshot of the node's source reports
     * @return Generator<int, void, mixed, list<PeerRtClaimEntry>> Portioned assembly of the node's complete claims
     */
    private static function buildRtClaims(RtSourceReports $reports): Generator
    {
        $plan = $reports->plan();
        yield from $plan->build();
        $claims = [];
        foreach ($plan->claimEntries() as $claim) {
            $claims[] = $claim;
            yield;
        }
        return $claims;
    }

    /**
     * Captures the peers' fresh pictures at election. One FIFO entry puts the local publication
     * first, then that baseline, before any accepted changes that follow the election.
     *
     * @throws EnvException When cluster configuration cannot be read
     * @throws ClusterConfigurationException When the configured node identity is invalid
     * @throws ClusterDisabledException When the cluster refuses its own identity
     */
    private function queueElectionRtClaims(): void
    {
        $mesh = $this->findPeerServer();
        $term = $this->rtClaimAuthorityTerm();
        if ($mesh === null || $term === null) {
            return;
        }
        $this->rtClaimElectionPendingTerm = $term;
        $nodeId = Hilos::$cluster?->localNodeId() ?? StateHilosClusterNode::STANDALONE_NODE_ID;
        $transport = WeakReference::create($mesh);
        $owner = WeakReference::create($this);
        $this->dispatchSourceWork(static function (SignalDispatch $dispatch) use ($owner, $transport, $nodeId, $term): Generator {
            // A change during the portioned assembly restarts preparation within this same turn.
            while (true) {
                $daemon = $owner->get();
                $mesh = $transport->get();
                if ($daemon === null || $mesh === null || $mesh !== $daemon->findPeerServer() || $term !== $daemon->rtClaimAuthorityTerm()) {
                    return;
                }
                $map = $daemon->agentManagerDaemon->rtNodeSourceMap();
                $reports = $map->sourceReports();
                $source = WeakReference::create($map);
                unset($daemon, $mesh, $map);
                $claims = yield from self::buildRtClaims($reports);
                $daemon = $owner->get();
                $mesh = $transport->get();
                if ($daemon === null || $mesh === null || $mesh !== $daemon->findPeerServer() || $term !== $daemon->rtClaimAuthorityTerm()) {
                    return;
                }
                $map = $daemon->agentManagerDaemon->rtNodeSourceMap();
                if ($source->get() === $map && $reports === $map->sourceReports()) {
                    break;
                }
                unset($daemon, $mesh, $map);
                yield;
            }

            $displaced = $daemon->rtClaimRegistry->publishLocalElectionReport($nodeId, $claims);
            $daemon->rtClaimElectionPendingTerm = null;
            $current = static fn (): bool => $owner->get()?->rtClaimAuthorityTerm() === $term
                && $owner->get()?->findPeerServer() === $transport->get();
            $delivery = $mesh->announceRtClaimsDelivery($claims, $dispatch, $current);
            $replay = $mesh->freshRtClaimsDelivery();
            unset($daemon, $mesh, $map);
            yield from $delivery;
            foreach ($replay as $observation) {
                yield;
                $daemon = $owner->get();
                if ($daemon === null || $daemon->rtClaimAuthorityTerm() !== $term) {
                    break;
                }
                if ($observation !== null) {
                    $daemon->applyRemoteRtClaims($observation->nodeId, $observation->picture->claims, $dispatch, $observation->isCurrent);
                }
                unset($daemon);
            }
            // Release the prior local entries in later steps of the same effect.
            while ($displaced !== []) {
                array_pop($displaced);
                yield;
            }
        }, null);
    }

    /**
     * Leader side: folds one node's ownership report into the cluster map and names any clash.
     *
     * Implements {@see RtClaimSink}. The one place in the cluster where two claims over the same
     * RT state ever meet: a node can see that IT owns a collection and cannot see that another
     * node owns it too, and the replica that would eventually reveal it arrives only once both
     * owners have written something.
     *
     * The holder is whoever reported first, and a claim that loses is not recorded as a holding
     * at all - both are the registry's doing, and both exist so that an owner working correctly
     * is never disturbed by the node that challenged it.
     *
     * Ignored on a node that does not lead - the map is the leader's, and a second judge would
     * refuse claims nobody asked it about. Ignored as well when the report comes from a node the
     * mesh has already lost, which is the one case where a stale report does real damage.
     *
     * Every node reads one thing out of it before that: a claim over a collection this node does
     * not read drops what it holds of the rows claimed, frozen rows of an owner that went away
     * included, and the rows of linked nodes with them - the drop a link's return makes
     * ({@see self::noteNodeReachable()}). A new owner of those rows is the fact that the copy of the
     * old one will not be kept current again; the new owner hands them over when this node reads.
     *
     * @param string $nodeId Node whose agents hold the claims
     * @param list<PeerRtClaimEntry> $claims What each agent of that node owns
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @param ?Closure(): bool $sourceCurrent Freshness of the exact accepted copy, absent for the local fold
     * @throws ClusterException When the addressed picture cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When the executor cannot arm the stop deadline
     */
    public function applyRemoteRtClaims(
        string $nodeId,
        array $claims,
        ?SignalDispatch $origin = null,
        ?Closure $sourceCurrent = null,
    ): void {
        $term = $this->rtClaimAuthorityTerm();
        if ($origin !== null) {
            $this->applyRemoteRtClaimsInDispatch($origin, $nodeId, $claims, $sourceCurrent, $term);
            return;
        }
        if ($this->signalDispatcher?->isAttached() ?? false) {
            $owner = WeakReference::create($this);
            $this->queueSignalEffectInDispatch(static function (SignalDispatch $dispatch) use (
                $owner, $nodeId, $claims, $sourceCurrent, $term,
            ): Generator {
                $owner->get()?->applyRemoteRtClaimsInDispatch($dispatch, $nodeId, $claims, $sourceCurrent, $term);
                yield;
            }, null);
            return;
        }
        $this->applyRemoteRtClaimsInDispatch($this->directSignalDispatch(null), $nodeId, $claims, $sourceCurrent, $term);
    }

    /**
     * @param string $nodeId Owner whose exact copy became stale or departed
     * @param bool $newStart Whether the peer's prior process ended as well
     */
    public function forgetRemoteRtClaims(string $nodeId, bool $newStart = false): void
    {
        $this->rtClaimRegistry->forget($nodeId);
        if ($newStart) {
            $this->rtClaimRegistry->forgetRefusedClaims($nodeId);
        }
        $term = $this->rtClaimAuthorityTerm();
        if ($term !== null) {
            $mesh = $this->findPeerServer();
            $localNodeId = $mesh?->localHandshakeEntry()->nodeId;
            $updates = $this->rtClaimRegistry->refreshRefusals($term, $localNodeId, onlyRemovedHoldings: true);
            if ($mesh !== null && isset($updates[$localNodeId])) {
                $refusals = $updates[$localNodeId][RtClusterClaimRegistry::CURRENT_REFUSALS];
                // The peer cursor owns the displaced local picture, including any inline cleanup portion.
                unset($updates[$localNodeId]);
                try {
                    $this->publishLocalRtClaimRefusals($mesh, $localNodeId, $refusals, null);
                } catch (ClusterException | RandomException $failure) {
                    $this->reportContainedFailure(new ContainedFailure(MasterFailureUnit::CONNECTION, $localNodeId, $failure));
                }
            }
            foreach ($updates as $recipient => $update) {
                $target = (string)$recipient;
                if ($term !== $this->rtClaimAuthorityTerm()) {
                    return;
                }
                $refusals = $update[RtClusterClaimRegistry::CURRENT_REFUSALS];
                if (!$this->rtClaimRegistry->suppliesRefusals($target, $refusals)) {
                    continue;
                }
                try {
                    $mesh?->publishRtClaimRefusals($target, $refusals->entries());
                } catch (ClusterException | RandomException $failure) {
                    $this->reportContainedFailure(new ContainedFailure(MasterFailureUnit::CONNECTION, $target, $failure));
                }
            }
        }
    }

    /** @return ?int Term in which this node can judge claims, or null when it has no authority */
    private function rtClaimAuthorityTerm(): ?int
    {
        if (!$this->amLeader()) {
            return null;
        }
        try {
            $leadership = Hilos::$cluster?->leadership();
        } catch (EnvException $failure) {
            Logger::warning("Cannot confirm RT claim authority: {$failure->getMessage()}");
            return null;
        }
        return $leadership instanceof ConsensusInspection ? $leadership->term() : 0;
    }

    /**
     * @param SignalDispatch $dispatch Exact operation executing this apply
     * @param string $nodeId Node whose agents hold the claims
     * @param list<PeerRtClaimEntry> $claims What each agent of that node owns
     * @param ?Closure(): bool $sourceCurrent Original authenticated peer route, absent for the local fold
     * @param ?int $term Leadership term at admission, when this node was judging
     * @throws ClusterException When the addressed picture cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When the executor cannot arm the stop deadline
     */
    private function applyRemoteRtClaimsInDispatch(
        SignalDispatch $dispatch,
        string $nodeId,
        array $claims,
        ?Closure $sourceCurrent,
        ?int $term,
    ): void {
        if ($sourceCurrent === null ? $this->nodeHasLeftTheMesh($nodeId) : !$sourceCurrent()) {
            return;
        }
        $drops = $this->dropRtCopiesClaimedElsewhere($claims, $dispatch, $sourceCurrent);
        if ($dispatch->effectId !== null) {
            $dispatch->continueAfterStep($drops);
        } else {
            foreach ($drops as $_) {
            }
        }
        if ($term === null || $term === $this->rtClaimElectionPendingTerm || $term !== $this->rtClaimAuthorityTerm()
            || ($sourceCurrent !== null && !$sourceCurrent())) {
            return;
        }
        $this->rtClaimRegistry->fold($nodeId, $claims, $term);
        $mesh = $this->findPeerServer();
        $localNodeId = $mesh?->localHandshakeEntry()->nodeId;
        $updates = $this->rtClaimRegistry->refreshRefusals($term, $localNodeId);
        if ($mesh !== null && isset($updates[$localNodeId])) {
            // Own the picture and its retirement before a remote publication can close a session and fail this fold.
            $refusals = $updates[$localNodeId][RtClusterClaimRegistry::CURRENT_REFUSALS];
            unset($updates[$localNodeId]);
            $this->publishLocalRtClaimRefusals($mesh, $localNodeId, $refusals, $dispatch);
        }
        foreach ($updates as $recipient => $update) {
            if ($term !== $this->rtClaimAuthorityTerm()) {
                return;
            }
            $target = (string)$recipient;
            $refusals = $update[RtClusterClaimRegistry::CURRENT_REFUSALS];
            if ($this->rtClaimRegistry->suppliesRefusals($target, $refusals)) {
                $this->publishAndRevokeRtClaimRefusals($dispatch, $target, $refusals, $update[RtClusterClaimRegistry::PREVIOUS_REFUSALS]);
            }
        }
    }

    /**
     * @param SignalDispatch $dispatch Exact operation executing the current claim judgment
     * @param string $nodeId Recipient of these decisions and any dependent Stop
     * @param RtClaimRefusalList $refusals Current complete list
     * @param RtClaimRefusalList $previous Previous decisions for this recipient
     * @throws ClusterException When the addressed picture cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When the executor cannot arm the stop deadline
     */
    private function publishAndRevokeRtClaimRefusals(
        SignalDispatch $dispatch, string $nodeId, RtClaimRefusalList $refusals, RtClaimRefusalList $previous,
    ): void {
        $mesh = $this->findPeerServer();
        $sendStop = $mesh?->rtClaimRefusalStopRoute($nodeId);
        $mesh?->publishRtClaimRefusals($nodeId, $refusals->entries());
        foreach ($refusals->walk() as $refusal) {
            if ($refusal->authorityTerm !== $this->rtClaimAuthorityTerm()) {
                return;
            }
            if (array_any($previous->entries(), $refusal->equals(...))
                || !array_any($this->rtClaimRegistry->refusalsFor($nodeId), $refusal->equals(...))) {
                continue;
            }
            $this->revokeRtClaim($dispatch, $nodeId, $refusal, $sendStop);
        }
    }

    /**
     * @param PeerServer $mesh Owner of the local refusal continuation
     * @param string $nodeId Local recipient
     * @param RtClaimRefusalList $refusals Complete local list, including a withdrawal
     * @param ?SignalDispatch $origin Exact claim apply, absent for an independent withdrawal
     * @throws ClusterException When the refusal picture cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function publishLocalRtClaimRefusals(
        PeerServer $mesh, string $nodeId, RtClaimRefusalList $refusals, ?SignalDispatch $origin,
    ): void {
        $owner = WeakReference::create($this);
        $mesh->publishLocalRtClaimRefusals(
            $refusals,
            static fn (RtClaimRefusal $refusal): bool => $owner->get()?->rtClaimRegistry->retainsRefusal($nodeId, $refusal) ?? false,
            static function (RtClaimRefusal $refusal, ?SignalDispatch $effect, Closure $admitted) use ($owner, $nodeId): void {
                $owner->get()?->revokeRtClaim($effect, $nodeId, $refusal, localStopAdmitted: $admitted);
            },
            $origin,
        );
    }

    /**
     * @param ?SignalDispatch $dispatch Effect that owns the Stop, absent on a direct local path
     * @param string $nodeId Recipient whose claim was refused
     * @param RtClaimRefusal $refusal New verdict for this recipient
     * @param ?Closure(PeerStopAgentDTO, Closure(PeerRequestOutcome, ?Closure=): void, Closure(): void, Closure(): bool): void $sendStop
     *     Exact route for a remote Stop
     * @param ?Closure(): void $localStopAdmitted Marks transfer to the local placement executor
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When the executor cannot arm the stop deadline
     */
    private function revokeRtClaim(
        ?SignalDispatch $dispatch, string $nodeId, RtClaimRefusal $refusal, ?Closure $sendStop = null, ?Closure $localStopAdmitted = null,
    ): void {
        ++$this->rtClaimConflicts;
        Logger::error(
            "RT collection {$refusal->collectionKey} claimed on two nodes:"
            . " {$refusal->holderNodeId} agent {$refusal->holderAgentId}"
            . " and {$nodeId} agent {$refusal->agentId}"
            . self::claimedRowsSuffix($refusal),
        );
        Hilos::$cluster?->placement()?->refusePlacement(
            $refusal->agentType,
            $refusal->agentIndex,
            $nodeId,
            $this->signalLifecycleSink($dispatch),
            $sendStop,
            $localStopAdmitted,
        );
    }

    /**
     * Drops what this node holds of the rows a node's agents claim in collections this node neither
     * reads nor owns any part of ({@see self::applyRemoteRtClaims()}).
     *
     * @param list<PeerRtClaimEntry> $claims What each agent of the claiming node owns
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @param ?Closure(): bool $sourceCurrent Freshness of the exact copy that supplied the claims
     * @param ?array<string, true> $onlyCollections Newly unread collections, or null to consider every claim
     * @return Generator<int, void> One claim or collection considered for sweeping per step
     */
    private function dropRtCopiesClaimedElsewhere(
        array $claims,
        ?SignalDispatch $origin = null,
        ?Closure $sourceCurrent = null,
        ?array $onlyCollections = null,
    ): Generator {
        $confirmation = $this->agentManagerDaemon->rtCopyConfirmation();
        if (!$confirmation->awaitsPeers()) {
            return;
        }
        $sourceMap = $this->agentManagerDaemon->rtNodeSourceMap();
        foreach ($claims as $claim) {
            yield;
            foreach ($claim->collectionKeys as $collectionKey) {
                yield;
                if ($sourceCurrent !== null && !$sourceCurrent()) {
                    return;
                }
                if (($onlyCollections !== null && !isset($onlyCollections[$collectionKey]))
                    || $confirmation->isRead($collectionKey) || $sourceMap->owns($collectionKey)
                    || !self::isHandedOverInSnapshot($collectionKey) || !RtSnapshot::hasRows($collectionKey)) {
                    continue;
                }
                $claimedKeys = $claim->claimedKeys($collectionKey);
                $owner = WeakReference::create($this);
                $this->dispatchSourceWork(static function (SignalDispatch $dispatch) use (
                    $owner, $collectionKey, $claimedKeys, $sourceCurrent,
                ): Generator {
                    $daemon = $owner->get();
                    if ($daemon === null || ($sourceCurrent !== null && !$sourceCurrent())
                        || $daemon->agentManagerDaemon->rtCopyConfirmation()->isRead($collectionKey)
                        || $daemon->agentManagerDaemon->rtNodeSourceMap()->owns($collectionKey)
                        || !RtSnapshot::hasRows($collectionKey)) {
                        return;
                    }
                    // Stage only when this version's sweep takes its turn. A later accepted
                    // version can otherwise replace the staging before the earlier sweep runs.
                    $drop = yield from $daemon->stageRtCopyDrop($collectionKey, $daemon->linkedOriginSweep(
                        $collectionKey,
                        static fn (string $stateId): bool => $claimedKeys === null || in_array($stateId, $claimedKeys, true),
                    ), $sourceCurrent);
                    unset($daemon);
                    if ($drop !== null) {
                        yield from self::rtCopyDropWork($owner, $collectionKey, $drop, $dispatch);
                    }
                }, $origin);
            }
        }
    }

    /**
     * Asks the mesh whether one node has left it, for {@see applyRemoteRtClaims()} to judge by.
     *
     * Protected for the reason {@see sendRtSnapshotsToNode()} is: it is the seam a subclass
     * answers for the mesh at. A unit has no cluster registry behind it, so without the seam the
     * threshold could only ever be exercised in its silent direction.
     *
     * Off-cluster the answer is false and the report is judged as before: a question about two
     * nodes is not asked on a single installation at all.
     *
     * @param string $nodeId Node whose report arrived
     * @return bool True when the mesh knows the node and has it offline
     */
    protected function nodeHasLeftTheMesh(string $nodeId): bool
    {
        return $this->findPeerServer()?->nodeHasLeftTheMesh($nodeId) ?? false;
    }

    /**
     * Node side: bars an agent of this node from the right it claimed, and says why.
     *
     * Implements {@see RtClaimSink}. The line is written on the node the verdict is against,
     * beside the leader's own, because the two logs have different readers: an administrator
     * looking at this node sees an agent that has stopped and has no way to reach the leader's
     * journal for the reason.
     *
     * The bar is what makes the stop stick where the leader's own view cannot reach: an agent
     * declared per-node is started by this node's bootstrap, not by placement, so without it the
     * replica would be back the next time the workers came ready.
     *
     * @param RtClaimRefusal $refusal What was claimed, by which agent, and who holds it
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When the executor cannot arm the stop deadline
     */
    public function applyRtClaimRefusal(RtClaimRefusal $refusal): void
    {
        $this->rtClaimRefusals++;
        // Marked before the stop frame that follows it, and marked whether or not the agent is
        // running here at this instant: a node whose workers are not ready yet has not started
        // its per-node agents, and the mark is what will meet them when it does.
        $this->findWorkerServer()?->refuseRtClaim($refusal->agentType, $refusal->agentIndex);
        Hilos::$cluster?->placement()?->revokeRefusedLocalPlacement($refusal->agentType, $refusal->agentIndex);
        Logger::error(
            "Agent {$refusal->agentId} stopped: RT collection {$refusal->collectionKey}"
            . " already has a truth source on node {$refusal->holderNodeId}"
            . " (agent {$refusal->holderAgentId})"
            . self::claimedRowsSuffix($refusal) . '.',
        );
    }

    /**
     * Names the rows a verdict is over, or nothing at all when it is over the whole collection.
     *
     * @param RtClaimRefusal $refusal Verdict to describe
     * @return string Row clause to append to a log line, empty for a collection-wide clash
     */
    private static function claimedRowsSuffix(RtClaimRefusal $refusal): string
    {
        $rows = $refusal->joinStateIds(', ');
        return $rows === null ? '' : ' over rows [' . $rows . ']';
    }

    /**
     * Same-source attachment retains complete announcement and query debt; no second delivery binding is needed.
     *
     * A node with a mesh awaits its nodes' answers from here on, before its first announcement: until
     * that one, nothing is read here and every node owes this one what it reads, so a worker taking a
     * collection up meanwhile waits for the announcement's answers like any later one
     * ({@see RtCopyConfirmation::admits()}) instead of being handed the empty copy.
     */
    private function attachReaderInterestEventLoop(): void
    {
        $this->agentManagerDaemon->rtCopyConfirmation()->awaitPeers($this->findPeerServer() !== null);
        $this->readerInterestAttached = true;
        $this->reconcileReaderInterestSources();
    }

    /** Terminal detach stops guarded entry without consuming the source owner's complete pair. */
    private function detachReaderInterestEventLoop(): void
    {
        $this->readerInterestAttached = false;
        $this->readerInterestQueryCollections = null;
        $this->readerInterestQueryOwner = null;
        $this->readerInterestQueryMap = null;
    }

    /**
     * Before waiting and after late FIFO completion, only exact pointers and durable flags matter.
     * Runtime and mesh changes are not reader moves; their explicit handshake paths remain separate.
     */
    private function reconcileReaderInterestSources(): void
    {
        if (!$this->readerInterestAttached) {
            return;
        }
        if ($this->shouldExit) {
            $this->detachReaderInterestEventLoop();
            return;
        }
        $this->bindSourceInterestDeliverySources();
        if ($this->readerInterestQueryCollections !== null && ($this->readerInterestQueryOwner?->get() !== $this->agentManagerDaemon
            || $this->readerInterestQueryMap?->get() !== $this->agentManagerDaemon->workerReaderMap())) {
            $this->readerInterestQueryCollections = null;
            $this->readerInterestQueryOwner = null;
            $this->readerInterestQueryMap = null;
        }
    }

    /**
     * Driver wait eligibility after reconcileReaderInterestSources(). The final source
     * FIFO step can leave a complete pair even when native and effect queues are both empty.
     *
     * @return bool Whether the current source owes announcement or its following missing query
     */
    private function hasRunnableReaderInterest(): bool
    {
        return $this->readerInterestAttached && !$this->shouldExit
            && ($this->agentManagerDaemon->hasChangedReaderInterest() || ($this->readerInterestQueryCollections !== null
                && $this->readerInterestQueryOwner?->get() === $this->agentManagerDaemon
                && $this->readerInterestQueryMap?->get() === $this->agentManagerDaemon->workerReaderMap()));
    }

    /** Enters the protected announcement only for a complete, genuinely changed pair. */
    private function dispatchReaderInterest(): void
    {
        $this->reconcileReaderInterestSources();
        if ($this->readerInterestAttached && !$this->shouldExit && $this->readerInterestQueryCollections === null
            && $this->agentManagerDaemon->hasChangedReaderInterest()) {
            $this->announceReaderInterest($this->findPeerServer());
        }
    }

    /** Spends only the original moved-interest query cue, after the announcement has entered its FIFO. */
    private function dispatchMissingRtCollections(): void
    {
        $this->reconcileReaderInterestSources();
        if ($this->readerInterestAttached && !$this->shouldExit && $this->readerInterestQueryCollections !== null) {
            $this->askRtSnapshotsForMissingCollections($this->findPeerServer());
        }
    }

    /**
     * Tells the mesh what this node reads, on the pass where that has changed.
     *
     * The union of what its workers read, and only when it moved: the map behind it moves far
     * more often than the union does - a page subscribing on a second worker changes who reads a
     * collection here, not whether this node does - so an unconditional announcement would be a
     * frame per subscription for a list the peers already hold.
     *
     * The answer is taken whether or not there is a mesh to tell, so that a node running
     * off-cluster does not accumulate one: what the daemon has consumed here it has announced,
     * and leaving it would announce the same list again on the pass a mesh appeared.
     * An unspent query retains its original names; another pair is consumed only after that
     * query enters the source FIFO, preserving the order of both completed obligations.
     *
     * The announcement is numbered, and the copy of each RT collection it adds waits for every node
     * it is written to to answer that number ({@see RtCopyConfirmation}); a collection this node owns
     * wholly, or one no snapshot hands over, is confirmed at once, and so is everything off-cluster.
     * A collection it stops naming has this node's copy of the other nodes' rows dropped, in the same
     * FIFO work behind the frame ({@see self::dropRtCopy()}): the mesh stops streaming it here once it
     * hears, the operations streamed before that are not applied any more
     * ({@see PeerServer::onRtSyncStreamReceived()}), and a copy nobody keeps current would be the stale
     * first answer of the next reader. A drop still running when the collection is read again is
     * canceled.
     *
     * Protected for the reason {@see offerRtSnapshotsOnOwnershipChange()} is: it is how a
     * subclass sees what this node tells the mesh.
     *
     * @param ?SourceInterestMesh $mesh Peer server of this node, or null off-cluster
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     */
    protected function announceReaderInterest(?SourceInterestMesh $mesh, ?SignalDispatch $origin = null): void
    {
        if ($this->readerInterestQueryCollections !== null) {
            return;
        }
        $reads = $this->agentManagerDaemon->consumeChangedReaderInterest();
        if ($reads === null) {
            return;
        }

        // The next guarded phase asks about this complete pair alone. Later worker reports
        // may already have changed the live map while their union is still preparing.
        $this->readerInterestQueryCollections = $reads[SourceChange::KIND_RT];
        $this->readerInterestQueryOwner = WeakReference::create($this->agentManagerDaemon);
        $this->readerInterestQueryMap = WeakReference::create($this->agentManagerDaemon->workerReaderMap());

        $owner = WeakReference::create($this);
        $mesh = $mesh === null ? null : WeakReference::create($mesh);
        $readerMap = $this->readerInterestQueryMap;
        $this->dispatchSourceWork(static function (SignalDispatch $dispatch) use ($mesh, $owner, $readerMap, $reads): Generator {
            yield from $owner->get()?->publishReaderInterest($mesh, $readerMap, new SourceInterestPicture(
                $reads[SourceChange::KIND_RT], $reads[SourceChange::KIND_DB],
            ), $dispatch) ?? [];
        }, $origin, defer: true);
    }

    /**
     * @param ?WeakReference<SourceInterestMesh> $mesh Publisher, absent off-cluster
     * @param WeakReference<SourceReaderMap> $readerMap Reader source that delivered the pair
     * @param SourceInterestPicture $picture Complete pair in report order
     * @param SignalDispatch $dispatch Causal operation of the announcement
     * @return Generator<int, void> Preparation, atomic publication and retirement of withdrawn reading
     * @throws PeerTransportException When comparing the current source topic encounters a different topic
     */
    private function publishReaderInterest(
        ?WeakReference $mesh, WeakReference $readerMap, SourceInterestPicture $picture, SignalDispatch $dispatch,
    ): Generator {
        $confirmation = $this->agentManagerDaemon->rtCopyConfirmation();
        $transport = $mesh?->get();
        $unchanged = $transport instanceof PeerServer ? (yield from $transport->compareSourceInterest($picture)) : null;
        do {
            $previous = $confirmation->readInterests();
            $basis = $confirmation->readRevision();
            $source = $this->agentManagerDaemon->rtNodeSourceMap();
            $revision = $source->revision();
            $added = [];
            $awaiting = [];
            $full = [];
            foreach ($picture->rtCollections as $collectionKey) {
                if (!isset($previous[$collectionKey])) {
                    $added[] = $collectionKey;
                    if ($mesh !== null && self::isHandedOverInSnapshot($collectionKey)) {
                        if ($source->ownsFully($collectionKey)) {
                            $full[$collectionKey] = true;
                        } else {
                            $awaiting[$collectionKey] = true;
                        }
                    }
                }
                yield;
            }
            $publish = yield from $confirmation->prepareAnnouncement($picture->rtCollections, $awaiting, $full);
            if ($readerMap->get() !== $this->agentManagerDaemon->workerReaderMap()
                || $confirmation !== $this->agentManagerDaemon->rtCopyConfirmation()
                || ($mesh !== null && $mesh->get() === null)) {
                return;
            }
        } while ($basis !== $confirmation->readRevision() || $source !== $this->agentManagerDaemon->rtNodeSourceMap()
            || $revision !== $source->revision());

        if ($mesh === null) {
            $confirmation->awaitPeers(false);
            $publish(null, false);
        } else {
            yield from self::sourceBroadcastDelivery(
                $mesh,
                function (SourceInterestMesh $transport) use ($picture, $publish, $confirmation, $dispatch, $unchanged): void {
                    $hasRecipients = !$transport instanceof PeerServer || $transport->hasSourceInterestRecipients();
                    $begin = static function (?int $version) use ($confirmation, $publish, $hasRecipients): void {
                        $confirmation->awaitPeers(true);
                        $publish($version, $hasRecipients);
                    };
                    $complete = function (int $version) use ($confirmation, $dispatch): Generator {
                        $confirmed = yield from $confirmation->addressedDelivery($version);
                        yield from $this->sendConfirmedRtCopiesDelivery($confirmed, $dispatch);
                    };
                    if ($transport instanceof PeerServer) {
                        $transport->announceSourceInterest($picture, $begin, $complete, $unchanged);
                    } else {
                        $transport->announceSourceInterest($picture, $begin, $complete);
                    }
                },
                $dispatch,
            );
        }
        $this->sendConfirmedRtCopies($added, $dispatch);
        foreach ($added as $collectionKey) {
            yield;
            $drop = $this->rtCopyDrops[$collectionKey] ?? null;
            unset($this->rtCopyDrops[$collectionKey], $this->rtCopyDropSweeps[$collectionKey]);
            $drop?->cancel();
        }
        $unread = [];
        foreach ($previous as $collectionKey => $reading) {
            yield;
            $collectionKey = (string)$collectionKey;
            yield from $confirmation->retireReading($collectionKey, $reading);
            if ($mesh !== null && !$confirmation->isRead($collectionKey) && self::isHandedOverInSnapshot($collectionKey)) {
                $unread[$collectionKey] = true;
                $this->dropRtCopy($collectionKey, $this->linkedOriginSweep($collectionKey), $dispatch);
            }
        }
        $transport = $mesh?->get();
        if ($unread !== [] && $transport instanceof PeerServer) {
            foreach ($transport->freshRtClaimsDelivery() as $observation) {
                yield;
                if ($observation !== null) {
                    yield from $this->dropRtCopiesClaimedElsewhere(
                        $observation->picture->claims, $dispatch, $observation->isCurrent, $unread,
                    );
                }
            }
        }
    }

    /**
     * Drops this node's copy of the rows of an RT collection the sweep names - rows of other nodes
     * this node no longer needs - by a generation staged with no portion and published on this
     * master's FIFO, one bounded step per turn, never by one write of the whole. The rows and sets an
     * agent of this node claims are left out of it, as they are of every snapshot staged here; the
     * origin of the rows it sweeps is forgotten at its publication, and their marks go with them.
     *
     * Canceled once the collection is read here again ({@see self::moveRtCopies()}); a drop another
     * generation of the collection canceled is staged anew while the collection holds rows, so a
     * snapshot of it that was already on its way here does not bring the copy back.
     *
     * @param string $collectionKey RT collection whose copy is dropped
     * @param Closure(string): bool $maySweep Whether the drop sweeps a row, by its id
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @param ?Closure(): bool $sourceCurrent Source of the claim prompting this drop, if any
     */
    private function dropRtCopy(
        string $collectionKey,
        Closure $maySweep,
        ?SignalDispatch $origin = null,
        ?Closure $sourceCurrent = null,
    ): void {
        ($this->rtCopyDrops[$collectionKey] ?? null)?->cancel();
        $owner = WeakReference::create($this);
        $this->dispatchSourceWork(
            static function (SignalDispatch $dispatch) use ($owner, $collectionKey, $maySweep, $sourceCurrent): Generator {
                $drop = yield from $owner->get()?->stageRtCopyDrop($collectionKey, $maySweep, $sourceCurrent) ?? [];
                if ($drop !== null) {
                    yield from self::rtCopyDropWork($owner, $collectionKey, $drop, $dispatch);
                }
            },
            $origin, defer: true,
        );
    }

    /**
     * @param string $collectionKey Collection whose unread rows may be dropped
     * @param Closure(string): bool $maySweep Whether the drop sweeps this row
     * @param ?Closure(): bool $sourceCurrent Freshness of a claim that prompted the drop
     * @return Generator<int, void, mixed, ?RtSnapshotImport> Prepared drop if the read and claim guards still apply
     */
    private function stageRtCopyDrop(string $collectionKey, Closure $maySweep, ?Closure $sourceCurrent): Generator
    {
        do {
            $sourceMap = $this->agentManagerDaemon->rtNodeSourceMap();
            $claimsCurrent = $this->rtClaimScopeGuard($sourceMap, $collectionKey);
            $plan = $sourceMap->sourceReports()->plan();
            yield from $plan->build();
            if ($this->rtCopyConfirmation()->isRead($collectionKey) || ($sourceCurrent !== null && !$sourceCurrent())) {
                return null;
            }
        } while (!$claimsCurrent());
        ($this->rtCopyDrops[$collectionKey] ?? null)?->cancel();
        $originMap = $this->agentManagerDaemon->rtReplicaOriginMap();
        $ownSetKeys = $plan->setClaims[$collectionKey] ?? [];
        $drop = RtSnapshot::stage(
            $collectionKey,
            RtSnapshotScope::whole(),
            0,
            leavesOut: static fn (string $stateId, ?string $setKey): bool => $sourceMap->owns($collectionKey, $stateId)
                || ($setKey !== null && isset($ownSetKeys[$setKey])),
            maySweep: $maySweep,
        );
        $drop->whenPublished(static function (iterable $arrived, iterable $swept) use ($originMap, $collectionKey): void {
            foreach ($swept as $stateId => $_) {
                $originMap->forget($collectionKey, (string)$stateId);
            }
        });
        $drop->finishInput();
        $this->rtCopyDrops[$collectionKey] = $drop;
        $this->rtCopyDropSweeps[$collectionKey] = [$maySweep, $sourceCurrent, $claimsCurrent];
        return $drop;
    }

    /**
     * @param SignalDispatch $origin Operation owning this continuation
     * @param WeakReference<self> $owner Master the drop belongs to
     * @param string $collectionKey RT collection whose copy is dropped
     * @param RtSnapshotImport $drop The drop's generation
     * @return Generator<int, void> One bounded step of the drop per FIFO turn, until it is published or let go of
     * @throws NativeLogicException When a page lease or the selector broke under the generation
     * @throws InvalidArgumentException Never: the allowances are not negative
     * @throws HilosException Whatever a subscriber raises on an announcement of the swept rows
     */
    private static function rtCopyDropWork(
        WeakReference $owner,
        string $collectionKey,
        RtSnapshotImport $drop,
        SignalDispatch $origin,
    ): Generator {
        do {
            yield;
            $daemon = $owner->get();
            if ($daemon === null) {
                return;
            }
            $more = $daemon->advanceRtCopyDrop($collectionKey, $drop, $origin);
        } while ($more);
    }

    /**
     * One bounded step of a drop of this node's copy of a collection ({@see self::dropRtCopy()}).
     *
     * @param SignalDispatch $origin Operation owning this continuation
     * @param string $collectionKey RT collection whose copy is dropped
     * @param RtSnapshotImport $drop The drop's generation
     * @return bool Whether the drop owes another step
     * @throws NativeLogicException When a page lease or the selector broke under the generation
     * @throws InvalidArgumentException Never: the allowances are not negative
     * @throws HilosException Whatever a subscriber raises on an announcement of the swept rows
     */
    private function advanceRtCopyDrop(string $collectionKey, RtSnapshotImport $drop, SignalDispatch $origin): bool
    {
        if (($this->rtCopyDrops[$collectionKey] ?? null) !== $drop) {
            return false;
        }
        [$maySweep, $sourceCurrent, $claimsCurrent] = $this->rtCopyDropSweeps[$collectionKey];
        $current = !$this->rtCopyConfirmation()->isRead($collectionKey) && ($sourceCurrent === null || $sourceCurrent());
        if (!$current || !$claimsCurrent()) {
            $drop->cancel();
        }
        $budget = new RtWorkBudget(self::RT_SNAPSHOT_STEPS_PER_WORK, self::RT_SNAPSHOT_BYTES_PER_WORK);
        $status = $drop->advance($budget);
        if ($status === RtSnapshotStatus::Ready) {
            $drop->publish();

            return true;
        }
        if ($status === RtSnapshotStatus::Building || ($status === RtSnapshotStatus::Published && self::isRtWorkSpent($budget))) {
            return true;
        }
        unset($this->rtCopyDrops[$collectionKey], $this->rtCopyDropSweeps[$collectionKey]);
        if ($status === RtSnapshotStatus::Published) {
            $this->signalDispatcher?->onIdentitySourceChanged($collectionKey);
            if ($collectionKey === StateHilosUpload::RT_COLLECTION) {
                $this->uploadMemory?->onUploadsChanged();
            }
        } elseif ($current && $status === RtSnapshotStatus::Canceled && RtSnapshot::hasRows($collectionKey)) {
            $this->dropRtCopy($collectionKey, $maySweep, $origin, $sourceCurrent);
        }

        return false;
    }

    /**
     * The sweep of a drop of this node's copy of a collection: the rows another node wrote while that
     * node is linked here. The rows of a node this one cannot reach stay as they are - frozen once
     * its session ended - until the node comes back ({@see self::noteNodeReachable()}) or another node
     * claims them ({@see self::applyRemoteRtClaims()}); rows of no known origin are this node's own.
     *
     * @param string $collectionKey RT collection whose copy is dropped
     * @param ?Closure(string): bool $alsoSweeps Rows swept whatever their origin's link, by id; null for none
     * @return Closure(string): bool Whether the drop sweeps a row, by its id
     */
    private function linkedOriginSweep(string $collectionKey, ?Closure $alsoSweeps = null): Closure
    {
        $originMap = $this->agentManagerDaemon->rtReplicaOriginMap();
        $owner = WeakReference::create($this);

        return static function (string $stateId) use ($originMap, $collectionKey, $owner, $alsoSweeps): bool {
            $origin = $originMap->nodeOfRow($collectionKey, $stateId);

            return $origin !== null && (($owner->get()?->isNodeLinked($origin) ?? false)
                || ($alsoSweeps !== null && $alsoSweeps($stateId)));
        };
    }

    /**
     * Whether this node holds a link to another one now.
     *
     * Protected for the reason {@see nodeHasLeftTheMesh()} is: it is the seam a subclass answers for
     * the mesh at.
     *
     * @param string $nodeId Node asked about
     * @return bool True when a handshaked link to it is up
     */
    protected function isNodeLinked(string $nodeId): bool
    {
        return $this->findPeerServer()?->hasActiveLinkToNode($nodeId) ?? false;
    }

    /**
     * Asks every linked node for the RT collections this one reads and holds nothing of.
     *
     * The second of the two moments a node asks (HIL-823), the first being a completed handshake
     * ({@see askRtSnapshotsFromNode()}). Between them they cover both orders in which a node and
     * its workers come up: the link first, or the readers first.
     *
     * Hung off a MOVE of this node's reader interest and never off the state itself, which is why
     * it retains that announcement's names instead of asking again. An empty collection is an ordinary thing to read —
     * nobody has written to it yet — so a step that looked only at what is missing would broadcast
     * a query every pass, for a collection nobody is ever going to answer about. There is no timer
     * and no retry behind it either: the two cues are the two events at which the answer could
     * have become a different one, and delivery here is best-effort throughout (HIL-183).
     *
     * The debt is spent whether or not there is a mesh to tell, the way the interest behind it is
     * consumed: a node running off-cluster would otherwise ask about a move made long ago on the
     * first pass a mesh appeared.
     *
     * A collection whose copy still waits for the nodes the announcement reached is not asked about
     * ({@see RtCopyConfirmation}): its owners hand their areas over and answer, and a holder's offer
     * of it would bring back what an owner deleted. Judged as the query takes its turn in the FIFO,
     * behind the announcement - one that reached nobody leaves nothing to wait for, and the
     * collection is asked about as before. The handshake asks as before ({@see self::askRtSnapshotsFromNode()}),
     * and a copy is asked about once it is confirmed for the first time
     * ({@see self::askHoldersOfConfirmedRtCopies()}).
     *
     * Protected for the reason {@see announceReaderInterest()} is: it is how a subclass sees what
     * this node asks the mesh for.
     *
     * @param ?RtSyncMesh $mesh Peer server of this node, or null off-cluster
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     */
    protected function askRtSnapshotsForMissingCollections(?RtSyncMesh $mesh, ?SignalDispatch $origin = null): void
    {
        if ($this->readerInterestQueryCollections === null) {
            return;
        }

        $collections = $this->readerInterestQueryCollections;
        $this->readerInterestQueryCollections = null;
        $this->readerInterestQueryOwner = null;
        $this->readerInterestQueryMap = null;

        if ($mesh === null) {
            return;
        }

        $this->queueBroadRtHolderQuery($mesh, $collections, $origin, first: false);
    }

    /**
     * Asks every linked node for the collections whose copy was just confirmed for the first time
     * ({@see RtCopyConfirmation::takeFirstConfirmed()}), whether this node holds rows of them by now or
     * not: the move of the interest did not ask while the copy waited
     * ({@see self::askRtSnapshotsForMissingCollections()}), the owners' snapshots carry nothing of a
     * node whose session ended - a node that never held that node's rows has no other way to them - and
     * an owner short of an operation hands nothing over (HIL-696). What the holders offer of rows a
     * linked node wrote is passed over once a snapshot was published, as that node brings its own
     * ({@see self::applyRemoteRtReplicaOffer()}).
     *
     * Protected for the reason {@see askRtSnapshotsForMissingCollections()} is: it is how a subclass
     * sees what this node asks the mesh for.
     *
     * @param ?RtSyncMesh $mesh Peer server of this node, or null off-cluster
     * @param list<string> $collections Collections just confirmed for the first time
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     */
    protected function askHoldersOfConfirmedRtCopies(?RtSyncMesh $mesh, array $collections, ?SignalDispatch $origin = null): void
    {
        if ($mesh === null) {
            return;
        }
        $this->queueBroadRtHolderQuery($mesh, $collections, $origin, first: true);
    }

    /**
     * @param RtSyncMesh $mesh Original transport
     * @param list<string> $collections Names from the original reader pair or first confirmation
     * @param ?SignalDispatch $origin Causal operation, or null for independent work
     * @param bool $first Whether this cue is the first confirmation
     */
    private function queueBroadRtHolderQuery(RtSyncMesh $mesh, array $collections, ?SignalDispatch $origin, bool $first): void
    {
        $confirmation = $this->rtCopyConfirmation();
        $slots = $mesh instanceof PeerServer ? $mesh->rtHolderQuerySlots() : null;
        $firstReads = $first ? $confirmation->readInterests() : null;
        $mesh = WeakReference::create($mesh);
        $confirmation = WeakReference::create($confirmation);
        $reports = $this->agentManagerDaemon->rtNodeSourceMap()->sourceReports();
        $work = static function (
            SignalDispatch $dispatch,
        ) use ($mesh, $confirmation, $collections, $reports, $first, $slots, $firstReads): Generator {
            $reads = $firstReads ?? $confirmation->get()?->readInterests() ?? [];
            return self::missingRtCollectionsDelivery(
                $reports,
                $collections,
                $confirmation,
                static function (array $missing) use ($mesh, $confirmation, $dispatch, $slots, $reads, $first): Generator {
                    if ($missing === []) {
                        return;
                    }
                    if ($slots !== null) {
                        $queries = [];
                        foreach ($missing as $key) {
                            $queries[] = new RtHolderQuery($key, $reads[$key], $first, $first);
                            yield;
                        }
                        $transport = $mesh->get();
                        if ($transport instanceof PeerServer) {
                            $delivery = $transport->rtHolderQueryDelivery($slots, $queries);
                            unset($transport);
                            yield from $delivery;
                        }
                        return;
                    }
                    yield from self::sourceBroadcastDelivery(
                        $mesh,
                        static function (RtSyncMesh $transport) use ($confirmation, $missing): void {
                            $available = $confirmation->get()?->availableForQuery($missing) ?? [];
                            if ($available !== []) {
                                $transport->broadcastRtSnapshotQuery($available);
                            }
                        },
                        $dispatch,
                    );
                },
                evenHeld: $first,
                admit: $slots === null ? null : static fn (string $key): bool => isset($reads[$key])
                    && ($first || $confirmation->get()?->awaitsFirstConfirmation($key) === false),
            );
        };
        $this->dispatchSourceWork($work, $origin);
    }

    /**
     * Names the RT collections this node reads, holds nothing of, and does not own outright.
     *
     * The list both asks are built from. Four questions, and each of them rules out a way the
     * question could be pointless. A collection this node's workers do not read has nowhere to be
     * shown even if a copy arrived, and the copy would be the last thing this node heard about it,
     * since deltas go only to readers. A collection it already holds rows of is not missing - save
     * for the ask on a copy's first confirmation, which is after the rows of a node the owners'
     * snapshots do not carry ({@see self::askHoldersOfConfirmedRtCopies()}). A
     * collection it owns whole has no truth above its own, so an empty one is the answer rather
     * than a gap. And a collection nobody hands over is not asked about for the same reason it is
     * not offered ({@see isHandedOverInSnapshot()}).
     *
     * An owner of named rows is not excluded: it writes some rows of the collection and holds no
     * more claim on the rest of it than any other node does.
     *
     * Presence is asked through the runtime boundary without building row payloads. Collection
     * selection still follows reader interest and ownership, even for a locally empty source.
     *
     * @param RtSourceReports $claims Original finite ownership basis
     * @param iterable<?string> $collections Original reader names; null pays for a duplicate or holder transition
     * @param WeakReference<RtCopyConfirmation> $confirmation Owner of local copy readiness
     * @param Closure(list<string>): Generator<int, void> $send Existing complete query and its physical delivery
     * @param bool $evenHeld Whether a collection this node holds rows of is asked about all the same
     * @param ?Closure(string): bool $admit Whether an addressed query may select an otherwise eligible collection
     * @return Generator<int, void> One name/presence visit per step, followed by the whole query
     */
    private static function missingRtCollectionsDelivery(
        RtSourceReports $claims,
        iterable $collections,
        WeakReference $confirmation,
        Closure $send,
        bool $evenHeld = false,
        ?Closure $admit = null,
    ): Generator {
        $plan = $claims->plan();
        yield from $plan->build();
        $missing = [];
        foreach ($collections as $collectionKey) {
            if ($collectionKey !== null && self::isHandedOverInSnapshot($collectionKey) && !isset($plan->fullWholeClaims[$collectionKey])
                && ($evenHeld || !RtSnapshot::hasRows($collectionKey))
                && ($admit !== null ? $admit($collectionKey) : $confirmation->get()?->isAwaited($collectionKey) === false)) {
                $missing[] = $collectionKey;
            }
            yield;
        }
        yield from $send($missing);
    }

    /**
     * Whether a snapshot reaches for anything an agent of this node owns wholly.
     *
     * The two-owner question, asked of a hand-over. A frame naming no rows claims the collection,
     * so the collection is what it is judged by; a scoped frame is judged by rows it CARRIES, and
     * one row held here is enough to refuse the whole frame — the sender believes it owns what
     * this node writes, and no part of that belief is safe to act on.
     *
     * @param string $collectionKey RT collection the snapshot is for
     * @param list<string> $scopeKeys Rows the snapshot carries; empty means whole collection
     * @return bool True when this node owns the collection, or any row the frame speaks for
     */
    private function ownsAnyOfSnapshotScope(string $collectionKey, array $scopeKeys): bool
    {
        $map = $this->agentManagerDaemon->rtNodeSourceMap();
        if ($scopeKeys === []) {
            return $map->ownsFully($collectionKey);
        }

        foreach ($scopeKeys as $stateId) {
            if ($map->ownsFully($collectionKey, $stateId)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reports what this node holds of every replicated RT collection, and how it judged frames.
     *
     * Implements {@see RtReplicaInspector}. Every mounted collection is named, not just the ones
     * this node owns: what a scenario asks is whether a write made on another node arrived here,
     * and that is a collection this node holds a copy of and owns nothing in. Ownership is asked
     * of the node map and the rows of the copy itself, so the two halves of the answer come from
     * the same places the replication logic reads.
     *
     * Beside what this node WRITES stands what it READS (HIL-717), and that is the whole outside
     * view of addressing: a delta now leaves a peer only toward the nodes that said they read the
     * collection, so a scenario asking why a row did or did not arrive here is asking about this
     * flag. It is the union its workers reported, which is exactly what the mesh was told.
     *
     * The rows travel with their values, not as a list of ids: whether a replica ARRIVED is the
     * smaller half of the question, and whether it arrived CURRENT is the half a converging
     * cluster is actually judged by. A scenario watching a link go down and come back compares
     * the same field over time, which a list of ids cannot answer. The ids stay beside them
     * because most checks are about presence and read plainly that way.
     *
     * The last two counters are about the RIGHT rather than the traffic, and they are the ones
     * that answer before any damage is done (HIL-696). Both move whether or not either owner has
     * written anything yet, and they are counted at opposite ends of the same verdict: the
     * clashes this node named while leading, which stay at zero on a node that does not lead,
     * and the claims of its own agents that a leader refused, which stay at zero on a node whose
     * declaration is sound.
     *
     * The two counters below it are about DELTAS. Ordinary traffic is what carries a split into the open -
     * frame after frame, for as long as both owners keep writing - so a refusal count of zero over
     * a run is the assertion worth making, and it is also how the absence of an echo is seen: a
     * node that passed replicas on would be refusing its own writes back within seconds.
     *
     * @return array<string, mixed> Collections by key, plus the applied and refused counts
     */
    public function inspectRtReplicas(): array
    {
        $map = $this->agentManagerDaemon->rtNodeSourceMap();
        $reads = $this->agentManagerDaemon->workerReaderMap()->collections(SourceChange::KIND_RT);
        $collections = [];
        foreach (Hilos::$rt?->collectionKeys() ?? [] as $collectionKey) {
            $rows = RtSnapshot::rows($collectionKey);
            $collections[$collectionKey] = [
                ClusterCommandConstants::FIELD_RT_OWNED => $map->owns($collectionKey),
                ClusterCommandConstants::FIELD_RT_FULLY_OWNED => $map->ownsFully($collectionKey),
                ClusterCommandConstants::FIELD_RT_READ => in_array($collectionKey, $reads, true),
                ClusterCommandConstants::FIELD_RT_ROW_IDS => array_map(strval(...), array_keys($rows)),
                ClusterCommandConstants::FIELD_RT_ROWS => $rows,
                ClusterCommandConstants::FIELD_RT_STALE_ROWS => RtStaleness::staleRows($collectionKey),
            ];
        }

        return [
            ClusterCommandConstants::FIELD_RT_COLLECTIONS => $collections,
            // The one thing the database half of the reader map makes observable (HIL-750). There
            // is nothing per collection to show beside it: the rows are in the shared database
            // rather than in a replica of this node's, so what a scenario can ask about is who
            // is on the address list.
            ClusterCommandConstants::FIELD_DB_COLLECTIONS_READ
                => $this->agentManagerDaemon->workerReaderMap()->collections(SourceChange::KIND_DB),
            ClusterCommandConstants::FIELD_RT_APPLIED => $this->rtFramesApplied,
            ClusterCommandConstants::FIELD_RT_REFUSED => $this->rtFramesRefused,
            ClusterCommandConstants::FIELD_RT_CLAIM_CONFLICTS => $this->rtClaimConflicts,
            ClusterCommandConstants::FIELD_RT_CLAIM_REFUSALS => $this->rtClaimRefusals,
        ];
    }

    /**
     * Asks a node that just linked for the RT collections this one reads and holds nothing of.
     *
     * Implements {@see RtSyncSink}. While a node's fleet of workers is being replaced,
     * a collection may have no owner. The node with the empty copy asks and any holder may answer.
     *
     * Sent after the new session's source interest snapshot. The answer is filtered by the
     * reader map that the interest fills in. See
     * {@see PeerServer::sendRtReplicaOfferToNode()}.
     *
     * @param PeerNodeSession $session Exact initial recipient after its interest snapshot
     */
    public function askRtSnapshotsFromNode(PeerNodeSession $session): void
    {
        $this->sendRtSnapshotQueryToNode($this->findPeerServer(), $session);
    }

    /**
     * Asks one node for what this one is missing, over the port it is reachable through.
     *
     * Protected for the reason {@see sendRtSnapshotsToNode()} is: it is how a subclass sees what
     * this node asks the mesh for.
     *
     * @param ?RtSyncMesh $mesh Peer server of this node, or null off-cluster
     * @param PeerNodeSession $session Exact initial recipient after its interest snapshot
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @param ?list<RtHolderQuery> $deferred Original cues postponed on an earlier pass, or null for initial selection
     */
    protected function sendRtSnapshotQueryToNode(
        ?RtSyncMesh $mesh, PeerNodeSession $session, ?SignalDispatch $origin = null, ?array $deferred = null,
    ): void {
        if ($mesh === null) {
            return;
        }
        $gate = $this->rtCopyConfirmation();
        $guard = $mesh instanceof PeerServer ? $mesh->sourceInterestSessionGuard($session) : static fn (): bool => true;
        $owned = WeakReference::create($this);
        $mesh = WeakReference::create($mesh);
        $wireInterest = $mesh->get() instanceof PeerServer && $mesh->get()->rtCopyConfirmation() === $gate;
        $send = static function (array $queries, array $names = []) use ($mesh, $session, $owned, $guard, $wireInterest): void {
            if (!$guard()) {
                return;
            }
            $transport = $mesh->get();
            if ($transport instanceof PeerServer && $wireInterest) {
                $transport->sendRtSnapshotQueryToNode($session, [], queries: $queries);
                return;
            }
            $manager = $owned->get();
            $confirmation = $manager?->rtCopyConfirmation();
            $names = array_values(array_filter($names, static fn (string $key): bool => $manager?->canQueryRtHolder($key, false)
                && $confirmation?->isAwaited($key) === false));
            foreach ($queries as $query) {
                if ($manager?->canQueryRtHolder($query->collectionKey, $query->evenHeld)
                    && $confirmation?->admitsHolderQuery($session, $query, interestAdmitted: true)) {
                    $names[] = $query->collectionKey;
                }
            }
            if ($names !== []) {
                $transport?->sendRtSnapshotQueryToNode($session, $names);
            }
        };
        if ($deferred !== null) {
            $this->dispatchSourceWork(static function () use ($send, $deferred): Generator {
                yield;
                $send($deferred);
            }, $origin, defer: true);
            return;
        }
        $transport = $mesh->get();
        $bounded = $transport instanceof PeerServer;
        $collections = $transport instanceof PeerServer ? $transport->localRtReaderInterest()
            : $this->agentManagerDaemon->workerReaderMap()->collectionCandidates(SourceChange::KIND_RT);
        $reports = $this->agentManagerDaemon->rtNodeSourceMap()->sourceReports();
        $reads = $gate->readInterests();
        $gate = WeakReference::create($gate);
        $work = static function () use ($collections, $reports, $gate, $reads, $wireInterest, $send, $bounded): Generator {
            return self::missingRtCollectionsDelivery(
                $reports,
                $collections,
                $gate,
                static function (array $missing) use ($reads, $wireInterest, $send, $bounded): Generator {
                    $queries = [];
                    $names = [];
                    foreach ($missing as $key) {
                        if (isset($reads[$key])) {
                            $queries[] = new RtHolderQuery($key, $reads[$key], first: true, evenHeld: false);
                        } elseif (!$wireInterest) {
                            $names[] = $key;
                        }
                        if ($bounded && count($queries) + count($names) === PeerServer::RT_HOLDER_QUERY_KEYS_PER_FRAME) {
                            $send($queries, $names);
                            $queries = [];
                            $names = [];
                        }
                        yield;
                    }
                    if ($queries !== [] || $names !== []) {
                        $send($queries, $names);
                    }
                },
                admit: static fn (string $key): bool => !$wireInterest || isset($reads[$key]),
            );
        };
        $this->dispatchSourceWork($work, $origin, defer: true);
    }

    /**
     * Answers a node's request with the rows this node holds of the collections it named.
     *
     * Implements {@see RtSyncSink}.
     *
     * @param PeerNodeSession $session Exact session that asked
     * @param list<string> $collectionKeys RT collections it asked about
     * @return Generator<int, void> Preparation and delivery at the query's FIFO position
     * @throws InvalidArgumentException When the pass allowance refuses a request
     * @throws InvalidFormatException When a stored row identity is malformed
     * @throws NativeLogicException When a source's version pages closed under the read
     */
    public function answerRtSnapshotQuery(PeerNodeSession $session, array $collectionKeys): Generator
    {
        return $this->sendRtReplicaOffersToNode($this->findPeerServer(), $session, $collectionKeys);
    }

    /**
     * Offers a node that asked whatever this one holds of the collections it named.
     *
     * The one path on which this node hands RT state to a peer without owning it, and it is the
     * request that opens the right: the asker holds nothing of the collection, so nothing of its
     * own can be overwritten by what goes back. Everything else stays as it was — a hand-over is
     * still the owner's to make ({@see sendRtSnapshotsToNode()}).
     *
     * The rows are split by the node that WROTE them rather than sent under this one's name.
     * Staleness is marked per origin ({@see noteNodeUnreachable()}), so an answer signed by the
     * holder would freeze rows whose owner is up and leave a dead owner's rows looking current.
     * A row whose origin this node cannot name travels in no frame at all: there is nothing to
     * sign it with, and a row with no source is one the receiver could never freeze. The rows of
     * a set claimed here are this node's own, as the rows of {@see RtNodeSourceMap::owns()} are
     * (HIL-1116): a row written here has no origin to name, and without that the owner of a set
     * would not answer with its rows at all.
     *
     * A collection nobody hands over is passed over exactly as it is in a hand-over, and so is
     * one this node holds no rows of: silence rather than a frame saying nothing.
     *
     * Protected for the reason {@see sendRtSnapshotsToNode()} is: it is how a subclass sees what
     * this node hands over.
     *
     * @param ?RtSyncMesh $mesh Peer server of this node, or null off-cluster
     * @param PeerNodeSession $session Exact session that asked
     * @param list<string> $collectionKeys RT collections it asked about
     * @return Generator<int, void> One source transition, portion or whole origin send per step
     * @throws InvalidArgumentException When the pass allowance refuses a request
     * @throws InvalidFormatException When a stored row identity is malformed
     * @throws NativeLogicException When a source's version pages closed under the read
     */
    protected function sendRtReplicaOffersToNode(?RtSyncMesh $mesh, PeerNodeSession $session, array $collectionKeys): Generator
    {
        if ($mesh === null) {
            return $this->emptySignalDelivery();
        }

        $basis = new RtSnapshotBasis();
        $sources = (static function () use ($collectionKeys, $basis): Generator {
            foreach ($collectionKeys as $collectionKey) {
                yield self::isHandedOverInSnapshot($collectionKey) ? new RtSnapshotRead($collectionKey, basis: $basis) : null;
            }
        })();
        return new RtReplicaOfferBuild(
            $mesh,
            $session,
            $this->agentManagerDaemon->rtNodeSourceMap()->sourceReports(),
            $this->agentManagerDaemon->rtReplicaOriginMap(),
            $sources,
            $this->rtWork,
            acceptedQuery: true,
        )->delivery();
    }

    /**
     * Freezes this node's replicas of a node the peer transport can no longer reach.
     *
     * Implements {@see RtSyncSink}. The rows go on being served exactly as they are — what
     * changes is that they now answer "is my source still reachable" with no, since this moment
     * (HIL-711). Which rows those are is the origin map's answer ({@see RtReplicaOriginMap}), and
     * it is the only one there is: after the apply, a replica is a row of the collection like any
     * other, and rows this node writes itself are simply absent from the map and stay fresh.
     *
     * The moment is the caller's, by this node's clock, for the reason the whole mark is measured
     * here: the reader's question is how long IT has been unable to hear about the row, and node
     * clocks are not synchronised well enough to answer any other one.
     *
     * Beside the replicas, the departing node's own row in the node-local router is frozen too
     * (HIL-876). This master writes that row itself, out of its own registry observation, so no
     * origin map mentions it - and it is stale all the same, because what the mark answers is
     * whether the row's SUBJECT can still be heard from, and the subject is the node that just
     * went away. A session whose writer certified the node can freeze its router row even if
     * the registry cannot be read during departure.
     *
     * The exact session's waits are settled after the marks and ahead of independent page recovery.
     *
     * @param string $nodeId Node that can no longer be reached
     * @param float $at Microtime of this node's clock when the node's session ended
     * @param ?PeerNodeSession $ended Exact generation whose debt the freeze completes, if there is one
     * @throws Throwable When freezing a departure outside the peer port fails, or the recovery request is malformed
     */
    public function noteNodeUnreachable(string $nodeId, float $at, ?PeerNodeSession $ended = null): void
    {
        if ($ended === null) {
            $this->agentManagerDaemon->rtReplicaOriginMap()->loseConfirmations($nodeId, $at);
            $this->freezeRtReplicas($this->rtReplicaRowsToFreeze($nodeId, true), $at);
            $this->recoverPendingPageDeliveries(nodeId: $nodeId);
            return;
        }
        if ($ended->rtReplicaLossAt === null) {
            $ended->noteRtReplicaLoss($at);
            $this->freezeRtSessionReplicas($ended, $at);
        }
        $departure = $this->rtReplicaDepartures[$ended] ?? null;
        if ($ended->rtReplicasFrozen && $departure !== null) {
            $this->finishRtReplicaDeparture($departure);
        }
    }

    /** @param RtReplicaDeparture $departure Original departure whose worker freezes are complete */
    private function finishRtReplicaDeparture(RtReplicaDeparture $departure): void
    {
        $ended = $departure->session;
        unset($this->rtReplicaDepartures[$ended]);
        $owner = WeakReference::create($this);
        $confirmation = $this->rtCopyConfirmation();
        $this->dispatchSourceWork(static function (SignalDispatch $dispatch) use ($owner, $confirmation, $ended, $departure): Generator {
            $confirmed = yield from $confirmation->noteUnreachableDelivery($ended);
            $addressed = yield from $confirmation->finishInitialAddress($ended);
            $frozen = yield from $confirmation->finishReplicaFreeze($ended);
            yield from $ended->endRtSnapshotRepairsDelivery();
            $daemon = $owner->get();
            if ($daemon !== null && $daemon->rtCopyConfirmation() === $confirmation) {
                $departure->pages->releaseNodeRecovery($ended->nodeId, $departure->pageBoundary);
                $daemon->queueSignalEffectInDispatch(
                    static fn (SignalDispatch $effect): Generator => $daemon->walkPendingPageRecovery(
                        $effect, $departure->pageCandidates, retryRefused: true,
                    ),
                    $dispatch,
                    defer: true,
                );
                yield from $daemon->sendConfirmedRtCopiesDelivery(array_merge($confirmed, $addressed, $frozen), $dispatch);
            }
        }, null, defer: true);
    }

    /**
     * @param string $nodeId Origin whose replica rows have lost their live producer
     * @param bool $freezeRouter Whether this generation represents the node's router row
     * @return array<string, list<string>> Original replica rows to freeze
     */
    private function rtReplicaRowsToFreeze(string $nodeId, bool $freezeRouter): array
    {
        $frozen = $this->agentManagerDaemon->rtReplicaOriginMap()->rowsOfNode($nodeId);
        if ($freezeRouter) {
            $frozen[StateHilosClusterNode::RT_COLLECTION] = [$nodeId];
        }
        return $frozen;
    }

    /**
     * @param array<string, list<string>> $frozen Rows captured at the original loss
     * @param float $at Local loss moment carried by the existing unaddressed freeze
     * @throws Throwable When an original worker still cannot take its freeze
     */
    private function freezeRtReplicas(array $frozen, float $at): void
    {
        foreach ($frozen as $collectionKey => $stateIds) {
            RtStaleness::mark((string)$collectionKey, $stateIds, $at);
        }
        $workerServer = $this->findWorkerServer();
        if ($workerServer === null) {
            return;
        }
        $retry = new SplQueue();
        $legacyMarks = [];
        $legacyFrames = [];
        foreach ($workerServer->clientCandidates() as $slot => $client) {
            if (!$client instanceof WorkerClient) {
                continue;
            }
            foreach ($frozen as $collectionKey => $stateIds) {
                if (!$workerServer->isCurrentClient($slot, $client)
                    || !$this->workerReadsCollection($client, SourceChange::KIND_RT, (string)$collectionKey)) {
                    continue;
                }
                $mark = $legacyMarks[$collectionKey] ??= new WorkerRtStalenessMessageDTO((string)$collectionKey, $stateIds, $at);
                $frame = $legacyFrames[$collectionKey] ??= $mark->toJson();
                try {
                    $client->sendRtStaleness($mark, $frame);
                } catch (Throwable) {
                    $retry->enqueue(new RtReplicaFreezeVisit($workerServer, $slot, $client, null, $mark, $frame));
                }
            }
        }
        $visits = $this->retryRtReplicaFreezeVisits($retry);
        foreach ($visits as $_) {
        }
        $failure = $visits->getReturn();
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param RtReplicaDeparture $departure Session owning the original visit cohort
     * @throws Throwable When the original first or second visit fails
     */
    private function prepareRtReplicaDeparture(RtReplicaDeparture $departure): void
    {
        $preparation = $this->prepareRtReplicaFreezeVisits($departure, $departure->workerServer?->clientCandidates());
        $departure->preparation = $preparation;
        $attached = $this->signalDispatcher?->isAttached() ?? false;
        $budget = new RtWorkBudget();
        while ((!$attached || $budget->take() !== null) && $preparation->valid()) {
            $preparation->next();
        }
        if ($preparation->valid()) {
            $this->queueRtReplicaDepartureRetry($departure);
            $this->queueRtReplicaFreezeRetry();
            return;
        }
        $departure->preparation = null;

        if ($attached && $departure->visits->count() > RtWorkBudget::DEFAULT_STEPS - $budget->usedSteps()) {
            $this->queueRtReplicaDepartureRetry($departure);
            $this->queueRtReplicaFreezeRetry();
            return;
        }
        $visits = $this->retryRtReplicaFreezeVisits($departure->visits);
        foreach ($visits as $_) {
            $budget->take();
        }
        if (!$departure->visits->isEmpty() || $departure->pendingHandoverThaws > 0) {
            $this->queueRtReplicaDepartureRetry($departure);
        }
        $failure = $visits->getReturn();
        if ($failure !== null) {
            $this->armRtReplicaFreezeRetry();
            throw $failure;
        }
    }

    /**
     * The published handover does not replace or release its promises before an earlier
     * loss has registered against them. Both owners can advance the same finite cursor.
     *
     * @return Generator<int, RtWork, int, void> One registration step per structural allowance
     */
    private function finishRtReplicaHandoverRegistrations(): Generator
    {
        while ($this->rtReplicaHandoverRegistrations !== []) {
            yield new RtWork();
            $this->advanceRtReplicaHandoverRegistration();
        }
    }

    /** Advances the earliest loss by one registration step, including an exhausted cursor. */
    private function advanceRtReplicaHandoverRegistration(): void
    {
        $loss = array_key_first($this->rtReplicaHandoverRegistrations);
        if ($loss === null) {
            return;
        }
        $departure = $this->rtReplicaHandoverRegistrations[$loss];
        $registration = $departure->handoverRegistration;
        $registration->next();
        if (!$registration->valid()) {
            $departure->handoverRegistration = null;
            unset($this->rtReplicaHandoverRegistrations[$loss]);
        }
    }

    /**
     * @param RtReplicaDeparture $departure Loss registered against the original published rows
     * @return Generator<int, void> Effect-free admission, then one original position per step
     */
    private function registerRtReplicaHandoverLoss(RtReplicaDeparture $departure): Generator
    {
        yield;
        foreach ($departure->cohort->rows() as $row) {
            if ($row !== null) {
                [$collection, $id] = $row;
                $thaw = $this->rtReplicaHandoverThaws[$collection][$id] ?? null;
                if ($thaw !== null) {
                    $thaw->losses[] = [$departure, $departure->moment($collection, $id)];
                    $roster = $departure->workerServer;
                    $slots = $thaw->lastWorkerSlots ??= new WeakMap();
                    $slots[$roster] = max($slots[$roster] ?? $departure->lastWorkerSlot, $departure->lastWorkerSlot);
                    ++$departure->pendingHandoverThaws;
                    $departure->handoverRows[$collection][$id] = true;
                }
            }
            yield;
        }
    }

    /**
     * @param WorkerServer $server Roster owning the worker
     * @param int $slot The worker's monotonic transport slot
     * @param WorkerClient $worker Exact physical recipient
     */
    private function watchWorkerReplicaFreezePreparations(WorkerServer $server, int $slot, WorkerClient $worker): void
    {
        $owner = WeakReference::create($this);
        $link = WeakReference::create($worker);
        $observed = $this->rtReplicaFreezeSequence;
        $worker->setRtReplicaFreezePreparation(static function (RtSyncStreamChannel $channel) use ($owner, $server, $slot, $link, &$observed): void {
            $daemon = $owner->get();
            if ($daemon === null || $daemon->rtReplicaFreezeSequence === $observed) {
                return;
            }
            $worker = $link->get();
            if ($worker !== null && $server->isCurrentClient($slot, $worker)) {
                $daemon->observeWorkerReplicaFreezePreparations($server, $slot, $link, $channel, $observed);
            }
            $observed = $daemon->rtReplicaFreezeSequence;
        });
    }

    /**
     * Seal the current loss tail and the link's positions before credit or a new write can move them.
     * The ordered turn follows thaws admitted earlier to this same physical link.
     *
     * @param WorkerServer $server Roster owning the outgoing stream
     * @param int $slot Original slot of the exact transport
     * @param WeakReference<WorkerClient> $link Physical worker link
     * @param RtSyncStreamChannel $channel Its original outgoing direction
     * @param int $observed Last previously observed loss sequence
     */
    private function observeWorkerReplicaFreezePreparations(
        WorkerServer $server, int $slot, WeakReference $link, RtSyncStreamChannel $channel, int $observed,
    ): void {
        $through = $this->rtReplicaPreparationPositions?->lastIdentity();
        if ($through === null || $through <= $observed) {
            return;
        }
        $owner = WeakReference::create($this);
        $revision = $channel->outgoingRevision();
        $turns = $channel->workerThawTurns();
        $thaws = $turns->capture();
        $ordered = $turns->hasQueuedThaws() ? new RtMetadataMap() : null;
        $end = 0;
        $scanned = false;
        $channel->queueReplicaFreezeAdmission(static function (RtSyncStreamChannel $channel) use (
            $owner, $server, $slot, $link, $revision, $thaws, $through, $ordered, &$observed, &$end, &$scanned,
        ): bool {
            $daemon = $owner->get();
            $client = $link->get();
            $loss = $daemon?->rtReplicaPreparationPositions?->successor($observed);
            if ($loss === null || $loss > $through || $client === null || !$server->isCurrentClient($slot, $client)) {
                return $scanned = true;
            }
            $observed = $loss;
            $departure = $daemon->rtReplicaPreparing[$loss];
            if ($departure->workerServer === $server && $slot <= $departure->lastWorkerSlot && !isset($departure->workers[$slot])) {
                $worker = $daemon->reserveWorkerReplicaFreeze($departure, $slot, $client, $channel, $revision, $thaws);
                if ($ordered !== null) {
                    $ordered->put((string)++$end, WeakReference::create($worker));
                }
            }
            return $scanned = $loss === $through;
        });
        if ($ordered !== null) {
            $next = 1;
            $channel->reserveFreezeTurn(
                static function () use ($ordered, &$next, &$end, &$scanned): bool {
                    return $next > $end ? $scanned : ($ordered->get((string)$next)?->get()?->isPrepared() ?? true);
                },
                static function () use ($owner, $ordered, &$next, &$end, &$scanned): bool {
                    if ($next <= $end) {
                        $worker = $ordered->get((string)$next)?->get();
                        if ($worker !== null && !$worker->ordered->isEmpty()) {
                            $owner->get()?->sendReplicaFreezeInTurn($worker->ordered->dequeue());
                        }
                        if ($worker === null || $worker->ordered->isEmpty()) {
                            $ordered->forget((string)$next++);
                        }
                    }
                    return $scanned && $next > $end;
                },
            );
        }
    }

    /**
     * @param RtReplicaDeparture $departure Original loss that covers this slot
     * @param int $slot Exact original worker slot
     * @param WorkerClient $client Physical worker link in that slot
     * @param RtSyncStreamChannel $channel Outgoing stream of the physical worker
     * @param int $revision Original revision before any later outgoing admission
     * @param RtWorkerThawCapture $thaws Original view of preceding queued thaws
     * @return RtReplicaFreezeWorker Exact old turn and still-unprepared cuts
     */
    private function reserveWorkerReplicaFreeze(
        RtReplicaDeparture $departure, int $slot, WorkerClient $client, RtSyncStreamChannel $channel, int $revision, RtWorkerThawCapture $thaws,
    ): RtReplicaFreezeWorker {
        $cohort = $departure->cohort;
        $worker = new RtReplicaFreezeWorker($slot, $client, $channel, $revision, $thaws);
        $departure->workers[$slot] = $worker;
        $channel->holdFreezePreparation($departure->lossSequence,
            static fn (RtSyncStreamOperation|RtSyncStreamSnapshot $operation): bool => $cohort->contains($operation->collectionKey)
                && ($operation instanceof RtSyncStreamSnapshot || $operation->revision > $revision));

        return $worker;
    }

    /** @param RtReplicaDeparture $departure Original departure with remaining preparation or visits */
    private function queueRtReplicaDepartureRetry(RtReplicaDeparture $departure): void
    {
        if (!$departure->retryQueued) {
            $departure->retryQueued = true;
            $this->rtReplicaFreezeRetries ??= new SplQueue();
            $this->rtReplicaFreezeRetries->enqueue($departure);
        }
    }

    /**
     * @param RtReplicaDeparture $departure Original session owning the work
     * @param ?Generator<int, ?ClientInterface> $workers Original roster slots, absent with no original links
     * @return Generator<int, void> Bounded batch preparation and original worker visits
     * @throws Throwable When the frames or queued cut cannot be prepared
     */
    private function prepareRtReplicaFreezeVisits(RtReplicaDeparture $departure, ?Generator $workers): Generator
    {
        yield;
        while ($departure->handoverRegistration !== null) {
            $this->advanceRtReplicaHandoverRegistration();
            yield;
        }
        $batches = [];
        try {
            yield from $this->prepareRtReplicaFreezeBatches($departure, $workers !== null, $batches);
            $departure->releaseRows();
            $server = $departure->workerServer;
            foreach ($workers ?? [] as $slot => $client) {
                if (!$client instanceof WorkerClient || !$server->isCurrentClient($slot, $client)) {
                    yield;
                    continue;
                }
                $channel = $client->rtSyncStream();
                $channel->observeReplicaFreezePreparation();
                while (!isset($departure->workers[$slot]) && $server->isCurrentClient($slot, $client)) {
                    $channel->advanceReplicaFreezeAdmission();
                    yield;
                }
                if (!$server->isCurrentClient($slot, $client)) {
                    continue;
                }
                $worker = $departure->workers[$slot];
                foreach ($batches as [$mark, $frame]) {
                    if (!$server->isCurrentClient($worker->slot, $worker->client)) {
                        break;
                    }
                    if ($this->workerReadsCollection($worker->client, SourceChange::KIND_RT, $mark->collectionKey)) {
                        yield from $this->visitWorkerReplicaFreeze($departure, $server, $worker, $mark, $frame);
                    }
                    yield;
                }
                $worker->finishPreparation();
                $worker->channel->releaseFreezePreparation($departure->lossSequence);
                if ($server->isCurrentClient($worker->slot, $worker->client)) {
                    $this->wakeRtSyncStream($worker->channel);
                }
                yield;
            }
        } finally {
            RtNativeRetirement::detach($batches);
            RtNativeRetirement::detach($departure->handoverRows);
            unset($this->rtReplicaPreparing[$departure->lossSequence]);
            $this->rtReplicaPreparationPositions?->remove($departure->lossSequence);
        }
    }

    /**
     * @param RtReplicaDeparture $departure Owner of the original row and mark cut
     * @param bool $pack Whether any original worker can use a notice
     * @param list<array{WorkerRtStalenessMessageDTO, string}> $batches Prepared notices shared by all workers
     * @return Generator<int, void> One original row or bounded encoding per step
     * @throws InvalidFormatException When an original notice cannot be packed
     */
    private function prepareRtReplicaFreezeBatches(RtReplicaDeparture $departure, bool $pack, array &$batches): Generator
    {
        $collection = null;
        $groups = [];
        $count = 0;
        $bytes = 0;
        foreach ($departure->cohort->rows() as $row) {
            if ($row !== null) {
                [$key, $id] = $row;
                $since = $departure->moment($key, $id);
                $departure->materialize($key, $id, $since);
                if ($pack && !isset($departure->handoverRows[$key][$id])) {
                    if ($key !== $collection || $count >= self::RT_FREEZE_ROWS_PER_BATCH || $bytes >= self::RT_FREEZE_BYTES_PER_BATCH) {
                        yield from $this->packRtReplicaFreezeBatches($collection, $groups, $batches);
                        $groups = [];
                        $count = 0;
                        $bytes = 0;
                        $collection = $key;
                    }
                    $moment = sprintf('%.17h', $since);
                    $groups[$moment] ??= [$since, []];
                    $groups[$moment][1][] = $id;
                    ++$count;
                    $bytes += self::RT_FREEZE_MAX_ESCAPED_BYTES_PER_ID_BYTE * strlen($id);
                }
            }
            yield;
        }
        yield from $this->packRtReplicaFreezeBatches($collection, $groups, $batches);
    }

    /**
     * @param ?string $collection Original affected RT collection, absent in an empty batch
     * @param array<string, array{float, list<string>}> $groups Bounded groups of ids with identical effective moments
     * @param list<array{WorkerRtStalenessMessageDTO, string}> $batches Prepared notices shared by all workers
     * @return Generator<int, void> One bounded encoding step per group
     * @throws InvalidFormatException When an original notice cannot be packed
     */
    private function packRtReplicaFreezeBatches(?string $collection, array $groups, array &$batches): Generator
    {
        foreach ($groups as [$since, $ids]) {
            $mark = new WorkerRtStalenessMessageDTO($collection, $ids, $since);
            $batches[] = [$mark, $mark->toJson()];
            yield;
        }
    }

    /**
     * @param RtReplicaDeparture $departure Original departure retaining any refused notice
     * @param WorkerServer $server Owner of the physical worker roster
     * @param RtReplicaFreezeWorker $worker Exact captured slot, link and original stream turn
     * @param WorkerRtStalenessMessageDTO $mark Bounded group sharing an effective time
     * @param string $frame Packed original group shared by the workers
     * @return Generator<int, void> A bounded cut preparation or one addressed transport visit per step
     * @throws InvalidFormatException When a worker-specific subset cannot be packed
     * @throws NativeLogicException When a queued snapshot has no sending cut
     */
    private function visitWorkerReplicaFreeze(
        RtReplicaDeparture $departure, WorkerServer $server, RtReplicaFreezeWorker $worker,
        WorkerRtStalenessMessageDTO $mark, string $frame,
    ): Generator {
        $groups = [[], []];
        $marks = [];
        $afterThaw = [];
        foreach ($mark->stateIds as $id) {
            if ($worker->hasWrittenLaterThaw($mark->collectionKey, $id)) {
                continue;
            }
            $thaw = $worker->queuedThawRevision($mark->collectionKey, $id);
            if ($thaw !== null) {
                $afterThaw[$id] = $thaw;
            }
            $groups[(int)($thaw !== null)][] = $id;
            $marks[$id] = $mark->since;
        }
        yield from $worker->channel->prepareFreezeMetadata($mark->collectionKey, $worker->revision, $marks, $afterThaw);
        foreach ($groups as $ordered => $ids) {
            $ids = array_values(array_filter($ids, static fn (string $id): bool => !$worker->hasWrittenLaterThaw($mark->collectionKey, $id)));
            if ($ids === [] || !$server->isCurrentClient($worker->slot, $worker->client)) {
                continue;
            }
            $notice = $ids === $mark->stateIds ? $mark : new WorkerRtStalenessMessageDTO($mark->collectionKey, $ids, $mark->since);
            $visit = new RtReplicaFreezeVisit(
                $server, $worker->slot, $worker->client, $worker->channel, $notice, $notice === $mark ? $frame : $notice->toJson(),
            );
            if ($ordered === 0) {
                try {
                    $worker->client->sendRtStaleness($notice, $visit->frame, replicaDeparture: true);
                    yield;
                    continue;
                } catch (Throwable) {
                    $visit->heldSnapshot = $worker->channel->holdStartedSnapshot($mark->collectionKey);
                    $worker->client->watchRefusedFreezeTurn($visit);
                }
            } else {
                $visit->waitsForTurn = true;
                $worker->ordered->enqueue($visit);
            }
            $this->retainRtReplicaFreezeVisit($departure, $visit);
            yield;
        }
    }

    /**
     * @param RtReplicaDeparture $departure Departed session owning the unfinished visit
     * @param RtReplicaFreezeVisit $visit Exact transport and notice to keep
     */
    private function retainRtReplicaFreezeVisit(RtReplicaDeparture $departure, RtReplicaFreezeVisit $visit): void
    {
        $this->rtReplicaFreezeWorkers ??= new WeakMap();
        $this->rtReplicaFreezeWorkers[$visit->client] = $visit->channel;
        $this->rtReplicaFreezeChannels ??= new WeakMap();
        $this->rtReplicaFreezeChannels[$visit->channel] = ($this->rtReplicaFreezeChannels[$visit->channel] ?? 0) + 1;
        $departure->visits->enqueue($visit);
    }

    /**
     * @param RtReplicaHandoverThaw $thaw Promise to release after the published row's write is taken
     * @param ?WorkerServer $server Live worker server, absent when there were no writes to queue
     * @param SignalDispatch $origin Operation owning the original handover
     * @return Generator<int, RtWork, int, void> One visit admission or departure debt per step after reserving the turns
     * @throws InvalidFormatException When a notice cannot be packed
     */
    private function finishRtReplicaHandoverThaw(RtReplicaHandoverThaw $thaw, ?WorkerServer $server, SignalDispatch $origin): Generator
    {
        $collection = $thaw->collectionKey;
        $id = $thaw->stateId;
        if (($this->rtReplicaHandoverThaws[$collection][$id] ?? null) === $thaw) {
            unset($this->rtReplicaHandoverThaws[$collection][$id]);
            if ($this->rtReplicaHandoverThaws[$collection] === []) {
                unset($this->rtReplicaHandoverThaws[$collection]);
            }
        }
        if ($thaw->losses === []) {
            $this->thawOnWorkers($collection, [$id]);
            return;
        }
        $frames = [];
        $turns = new SplQueue();
        if ($server !== null) {
            $this->reserveRtReplicaHandoverTurns($thaw, $server, new WorkerRtStalenessMessageDTO($collection, [$id], null), $turns, $frames);
        }
        foreach ($thaw->lastWorkerSlots as $roster => $_) {
            if ($roster !== $server) {
                $this->reserveRtReplicaHandoverTurns($thaw, $roster, null, $turns, $frames);
            }
        }
        while (!$turns->isEmpty()) {
            [$channel, $preparation] = $turns->dequeue();
            yield from $preparation;
            $this->wakeRtSyncStream($channel, $origin);
            yield new RtWork();
        }
        foreach ($thaw->losses as [$departure]) {
            yield new RtWork();
            --$departure->pendingHandoverThaws;
            $this->queueRtReplicaDepartureRetry($departure);
        }
        if ($this->signalDispatcher?->isAttached() ?? false) {
            $this->queueRtReplicaFreezeRetry();
        } else {
            foreach ($this->retryRtReplicaFreezes($origin, false) as $_) {
            }
        }
    }

    /**
     * Reserve each original link's freeze turn in the same pass that admits the thaw.
     * A later confirming write can take its position while visits are being prepared.
     *
     * @param RtReplicaHandoverThaw $thaw Original publication and its exact losses
     * @param WorkerServer $server Owner of the monotonic worker slots
     * @param ?WorkerRtStalenessMessageDTO $notice Thaw to send on the roster that took the write
     * @param SplQueue<array{RtSyncStreamChannel, Generator}> $turns Original reservations to prepare on the source FIFO
     * @param array<string, array{WorkerRtStalenessMessageDTO, string}> $frames Freeze frames shared across the original links
     * @throws InvalidFormatException When the thaw cannot be packed
     * @throws NativeLogicException When a queued snapshot has no sending cut
     * @throws InvalidArgumentException Never: a fresh thaw needs no negative allowance
     */
    private function reserveRtReplicaHandoverTurns(
        RtReplicaHandoverThaw $thaw, WorkerServer $server, ?WorkerRtStalenessMessageDTO $notice, SplQueue $turns, array &$frames,
    ): void {
        $owner = WeakReference::create($this);
        $message = null;
        $lastSlot = $thaw->lastWorkerSlots[$server] ?? null;
        foreach ($server->clientCandidates() as $slot => $client) {
            if ($notice === null && ($lastSlot === null || $slot > $lastSlot)) {
                break;
            }
            if (!$client instanceof WorkerClient || !$server->isCurrentClient($slot, $client)
                || !$this->workerReadsCollection($client, SourceChange::KIND_RT, $thaw->collectionKey)) {
                continue;
            }
            if ($notice !== null) {
                $client->sendRtStaleness($notice, $message ??= $notice->toJson());
            }
            if ($lastSlot === null || $slot > $lastSlot) {
                continue;
            }
            $channel = $client->rtSyncStream();
            $channel->observeReplicaFreezePreparation();
            $ordered = new SplQueue();
            $preparation = $this->prepareRtReplicaHandoverTurn($thaw, $server, $slot, $client, $channel, $ordered, $frames);
            $channel->reserveFreezeTurn(static fn (): bool => !$preparation->valid(), static function () use ($owner, $ordered): bool {
                if (!$ordered->isEmpty()) {
                    $owner->get()?->sendReplicaFreezeInTurn($ordered->dequeue());
                }
                return $ordered->isEmpty();
            });
            $turns->enqueue([$channel, $preparation]);
        }
    }

    /**
     * @param RtReplicaHandoverThaw $thaw Original row and its retained losses
     * @param WorkerServer $server Owner of the original slot
     * @param int $slot Worker slot that took the turn
     * @param WorkerClient $client Exact physical connection at admission
     * @param RtSyncStreamChannel $channel Exact outgoing stream
     * @param SplQueue<RtReplicaFreezeVisit> $ordered Notices owed at the reserved turn
     * @param array<string, array{WorkerRtStalenessMessageDTO, string}> $frames Shared freeze encoding by effective moment
     * @return Generator<int, RtWork, int, void> Effect-free initial yield, then one original loss per step
     * @throws InvalidFormatException When a freeze cannot be packed
     */
    private function prepareRtReplicaHandoverTurn(
        RtReplicaHandoverThaw $thaw, WorkerServer $server, int $slot, WorkerClient $client, RtSyncStreamChannel $channel,
        SplQueue $ordered, array &$frames,
    ): Generator {
        foreach ($thaw->losses as [$departure, $since]) {
            yield new RtWork();
            if (!$server->isCurrentClient($slot, $client)) {
                break;
            }
            if ($departure->workerServer !== $server || ($departure->workers[$slot] ?? null)?->client !== $client) {
                continue;
            }
            $moment = sprintf('%.17h', $since);
            [$notice, $frame] = $frames[$moment] ??= $this->packRtReplicaRowFreeze($thaw->collectionKey, $thaw->stateId, $since);
            $visit = new RtReplicaFreezeVisit($server, $slot, $client, $channel, $notice, $frame);
            $visit->waitsForTurn = true;
            $this->retainRtReplicaFreezeVisit($departure, $visit);
            $ordered->enqueue($visit);
        }
    }

    /**
     * @param string $collection Collection whose handover row was confirmed then lost
     * @param string $id Exact published row
     * @param float $since Effective freshness moment of the loss
     * @return array{WorkerRtStalenessMessageDTO, string} One original notice shared by reading workers
     * @throws InvalidFormatException When the notice cannot be packed
     */
    private function packRtReplicaRowFreeze(string $collection, string $id, float $since): array
    {
        $notice = new WorkerRtStalenessMessageDTO($collection, [$id], $since);

        return [$notice, $notice->toJson()];
    }

    /**
     * @param RtReplicaFreezeVisit $visit Original worker and pending notice at its IPC turn
     * @throws RandomException When the worker send encounters an entropy refusal
     */
    private function sendReplicaFreezeInTurn(RtReplicaFreezeVisit $visit): void
    {
        $visit->waitsForTurn = false;
        if (!$visit->server->isCurrentClient($visit->slot, $visit->client)) {
            return;
        }
        try {
            // This notice is still before later writes, regardless of what the master has applied since.
            $visit->client->sendRtStaleness($visit->mark, $visit->frame, replicaDeparture: true);
        } catch (Throwable $failure) {
            $visit->client->watchRefusedFreezeTurn($visit);
            $this->armRtReplicaFreezeRetry();
            if ($failure instanceof RandomException) {
                throw $failure;
            }
            Logger::warning('A worker replica freeze failed in its turn: ' . $failure->getMessage());
            return;
        }
        $visit->delivered = true;
        $this->queueRtReplicaFreezeRetry();
    }

    /**
     * @param RtReplicaFreezeVisit $visit Original notice, possibly superseded for some of its rows
     * @throws InvalidFormatException When the current subset cannot be packed
     * @throws NativeLogicException When a legacy freeze finds an invalid stream cut
     */
    private function sendCurrentReplicaFreeze(RtReplicaFreezeVisit $visit): void
    {
        if ($visit->channel === null) {
            $visit->client->sendRtStaleness($visit->mark, $visit->frame);
            return;
        }
        $mark = $visit->mark;
        // A held cut still precedes every confirming write that could supersede its notice.
        // Once the cut has gone, an old moment has no place after that confirmation.
        if ($visit->heldSnapshot === null || !$visit->channel->continuesHeldSnapshot($visit->heldSnapshot)) {
            $ids = array_values(array_filter($mark->stateIds, static fn (string $id): bool => !$visit->refusedThaws[$id]->written));
            if ($ids === []) {
                return;
            }
            if ($ids !== $mark->stateIds) {
                $subset = new WorkerRtStalenessMessageDTO($mark->collectionKey, $ids, $mark->since);
                $visit->client->sendRtStaleness($subset, $subset->toJson(), replicaDeparture: true);
                return;
            }
        }
        $visit->client->sendRtStaleness($mark, $visit->frame, replicaDeparture: true);
    }

    /**
     * @param SplQueue<RtReplicaFreezeVisit> $visits Owed visits in their original order
     * @param ?SignalDispatch $dispatch Timer's source operation, absent for the immediate second visit
     * @return Generator<int, void, mixed, ?Throwable> One exact worker visit per step; refusals remain queued
     */
    private function retryRtReplicaFreezeVisits(SplQueue $visits, ?SignalDispatch $dispatch = null): Generator
    {
        $failure = null;
        $count = $visits->count();
        for ($position = 0; $position < $count; ++$position) {
            $visit = $visits->dequeue();
            if (!$visit->server->isCurrentClient($visit->slot, $visit->client)) {
                if ($visit->refusedThaws !== []) {
                    $visit->client->forgetRefusedFreezeTurn($visit);
                }
                if ($visit->channel !== null) {
                    unset($this->rtReplicaFreezeWorkers[$visit->client], $this->rtReplicaFreezeChannels[$visit->channel]);
                }
                yield;
                continue;
            }
            if ($visit->waitsForTurn) {
                $visits->enqueue($visit);
                yield;
                continue;
            }
            try {
                if (!$visit->delivered) {
                    $this->sendCurrentReplicaFreeze($visit);
                }
            } catch (Throwable $raised) {
                $visits->enqueue($visit);
                if ($failure === null || $raised instanceof RandomException) {
                    $failure = $raised;
                }
                yield;
                continue;
            }
            if ($visit->refusedThaws !== []) {
                $visit->client->forgetRefusedFreezeTurn($visit);
            }
            if ($visit->heldSnapshot !== null && $visit->channel !== null) {
                $visit->channel->releaseStartedSnapshot($visit->heldSnapshot);
                $this->wakeRtSyncStream($visit->channel, $dispatch);
            }
            if ($visit->channel !== null && --$this->rtReplicaFreezeChannels[$visit->channel] === 0) {
                unset($this->rtReplicaFreezeWorkers[$visit->client], $this->rtReplicaFreezeChannels[$visit->channel]);
            }
            yield;
        }
        return $failure;
    }

    /**
     * Schedules one finite pass, leaving persistent refusals parked between passes.
     *
     * @param bool $fallback Whether a new loss or attach may request one immediate pass if arming fails
     */
    private function armRtReplicaFreezeRetry(bool $fallback = true): void
    {
        if ($this->nativeOwnersRetired || !($this->signalDispatcher?->isAttached() ?? false)) {
            return;
        }
        if ($this->rtReplicaFreezeRetryQueued) {
            $this->rtReplicaFreezeRetryRequested = true;
            return;
        }
        if ($this->rtReplicaFreezeRetries === null || $this->rtReplicaFreezeRetries->isEmpty()) {
            return;
        }
        if ($this->rtReplicaFreezeTimer === null) {
            $owner = WeakReference::create($this);
            $this->rtReplicaFreezeTimer = $this->eventLoop->createTimer(static function () use ($owner): void {
                $owner->get()?->queueRtReplicaFreezeRetry();
            });
        }
        if ($this->rtReplicaFreezeTimer->getDeadline() !== null) {
            return;
        }
        try {
            $this->rtReplicaFreezeTimer->armAt(
                hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND + self::RT_REPLICA_FREEZE_RETRY_SECONDS,
            );
        } catch (EventLoopException $failure) {
            Logger::warning('Could not arm the replica freeze retry: ' . $failure->getMessage());
            if ($fallback) {
                $this->wakeUnarmedRtReplicaFreezeRetry();
            }
        }
    }

    /** Cues one retry from a new fact while there is no armed timer. */
    private function wakeUnarmedRtReplicaFreezeRetry(): void
    {
        if ($this->nativeOwnersRetired || !($this->signalDispatcher?->isAttached() ?? false)
            || $this->rtReplicaFreezeTimer?->getDeadline() !== null) {
            return;
        }
        if ($this->rtReplicaFreezeRetryQueued) {
            $this->rtReplicaFreezeRetryRequested = true;
            return;
        }
        if ($this->rtReplicaFreezeRetries === null || $this->rtReplicaFreezeRetries->isEmpty()) {
            return;
        }
        if ($this->rtReplicaFreezeWake === null) {
            $owner = WeakReference::create($this);
            $this->rtReplicaFreezeWake = $this->eventLoop->createReadyWork(static function () use ($owner): void {
                $daemon = $owner->get();
                if ($daemon !== null && $daemon->rtReplicaFreezeTimer?->getDeadline() === null) {
                    $daemon->queueRtReplicaFreezeRetry(fallback: true);
                }
            });
        }
        $this->rtReplicaFreezeWake->markReady();
    }

    /**
     * Cues completion and retries on the source FIFO without walking recipients from the timer.
     *
     * @param bool $fallback Whether the wake is the substitute for a failed timer
     */
    private function queueRtReplicaFreezeRetry(bool $fallback = false): void
    {
        if ($this->nativeOwnersRetired || !($this->signalDispatcher?->isAttached() ?? false)) {
            return;
        }
        if ($this->rtReplicaFreezeRetryQueued) {
            $this->rtReplicaFreezeRetryRequested = true;
            return;
        }
        if ($this->rtReplicaFreezeRetries === null || $this->rtReplicaFreezeRetries->isEmpty()) {
            return;
        }
        $this->rtReplicaFreezeRetryQueued = true;
        $this->dispatchSourceWork(
            fn (SignalDispatch $dispatch): Generator => $this->advanceRtReplicaFreezePass($this->retryRtReplicaFreezes($dispatch, $fallback)),
            null, defer: true,
        );
    }

    /**
     * @param Generator<int, void> $pass Finite pass over the original departure and visit boundaries
     * @return Generator<int, void> One allowance, with the remaining pass appended behind ready source work
     * @throws Throwable When original visit preparation or completion fails
     */
    private function advanceRtReplicaFreezePass(Generator $pass): Generator
    {
        yield;
        $budget = new RtWorkBudget(self::RT_SNAPSHOT_STEPS_PER_WORK, self::RT_SNAPSHOT_BYTES_PER_WORK);
        while ($pass->valid() && $budget->take() !== null) {
            $pass->next();
        }
        if ($pass->valid()) {
            $this->dispatchSourceWork(
                fn (): Generator => $this->advanceRtReplicaFreezePass($pass), null, defer: true,
            );
        }
    }

    /**
     * @param SignalDispatch $dispatch Source operation owning the current retry pass
     * @param bool $fallback Whether this pass already substitutes for a failed native arm
     * @return Generator<int, void> Bounded exact visits and departure completions
     * @throws RandomException When an original worker visit encounters an entropy refusal
     */
    private function retryRtReplicaFreezes(SignalDispatch $dispatch, bool $fallback): Generator
    {
        $retryable = false;
        try {
            $queue = $this->rtReplicaFreezeRetries;
            $count = $queue->count();
            for ($position = 0; $position < $count; ++$position) {
                $departure = $queue->dequeue();
                $departure->retryQueued = false;
                $session = $departure->session;
                if (($this->rtReplicaDepartures[$session] ?? null) === $departure) {
                    try {
                        if ($departure->preparation !== null) {
                            yield from $departure->preparation;
                            $departure->preparation = null;
                        }
                        $failure = yield from $this->retryRtReplicaFreezeVisits($departure->visits, $dispatch);
                    } finally {
                        if ($departure->preparation !== null || !$departure->visits->isEmpty() || $departure->pendingHandoverThaws > 0) {
                            $this->queueRtReplicaDepartureRetry($departure);
                        }
                    }
                    if ($departure->preparation === null && $departure->visits->isEmpty() && $departure->pendingHandoverThaws === 0) {
                        $session->confirmRtReplicaFreeze();
                        $this->finishRtReplicaDeparture($departure);
                    }
                    $retryable = $retryable || $failure !== null;
                    if ($failure instanceof RandomException) {
                        throw $failure;
                    }
                }
                yield;
            }
        } finally {
            $this->rtReplicaFreezeRetryQueued = false;
            $requested = $this->rtReplicaFreezeRetryRequested;
            $this->rtReplicaFreezeRetryRequested = false;
            if ($retryable) {
                $this->armRtReplicaFreezeRetry(fallback: !$fallback || $requested);
            } elseif ($requested) {
                $this->queueRtReplicaFreezeRetry($fallback);
            }
        }
    }

    /**
     * Thaws the peer's router row when its link is restored.
     *
     * Implements {@see RtSyncSink}. A link does not confirm each replica, so it leaves their
     * stale marks in place. Snapshots, row deltas, and holder offers clear them when received.
     * A row none of these paths sends remains marked until its next write (HIL-1178).
     *
     * The node's own router row thaws here too, the mirror of the freeze above (HIL-876).
     * {@see self::clearStaleness()} decides by itself whether a frame is owed, so there is no
     * need to ask first whether that row was ever frozen.
     *
     * The rows of that node this one holds of a collection it does not read are dropped
     * ({@see self::dropRtCopy()}): they stayed, frozen, when the last reader here went while the node
     * was out of reach, and now that it is back nothing here needs them, or their mark. The link by
     * itself lifts no mark; only that drop takes the rows nobody needs.
     *
     * @param string $nodeId Node this one can reach again
     */
    public function noteNodeReachable(string $nodeId): void
    {
        $this->clearStaleness(StateHilosClusterNode::RT_COLLECTION, [$nodeId]);
        $this->wakePeerPageReturns($nodeId);
        $confirmation = $this->agentManagerDaemon->rtCopyConfirmation();
        if (!$confirmation->awaitsPeers()) {
            return;
        }
        foreach (array_keys($this->agentManagerDaemon->rtReplicaOriginMap()->rowsOfNode($nodeId)) as $collectionKey) {
            $collectionKey = (string)$collectionKey;
            if (!$confirmation->isRead($collectionKey) && self::isHandedOverInSnapshot($collectionKey)) {
                $this->dropRtCopy($collectionKey, $this->linkedOriginSweep($collectionKey));
            }
        }
        foreach ($this->findPeerServer()?->freshRtClaims($nodeId) ?? [] as $observation) {
            $owner = WeakReference::create($this);
            $this->dispatchSourceWork(static function (SignalDispatch $dispatch) use ($owner, $observation): Generator {
                yield from $owner->get()?->dropRtCopiesClaimedElsewhere(
                    $observation->picture->claims, $dispatch, $observation->isCurrent,
                ) ?? [];
            }, null, defer: true);
        }
    }

    /**
     * A retained receipt confirms data as of arrival, before any subsequent loss of its origin.
     * Late-created rows inherit that loss too; no transient worker thaw is sent.
     *
     * The mark is lifted here at once, and the workers that read the rows are told by the caller once
     * the write that confirmed them is handed to their streams ({@see self::thawOnWorkers()}); a freeze
     * is told to them at once.
     *
     * @param SignalDispatch $dispatch Operation owning the confirmation
     * @param string $collectionKey RT collection the receipt speaks for
     * @param list<string> $stateIds Confirmed rows, excluding deletions
     * @param ?RtReplicaConfirmation $receipt Receipt the rows arrived with, or null for the retained work's own
     * @return list<string> Rows thawed here, whose readers are still to be told
     */
    private function confirmRemoteRtRows(
        SignalDispatch $dispatch,
        string $collectionKey,
        array $stateIds,
        ?RtReplicaConfirmation $receipt = null,
    ): array
    {
        $lostAt = ($receipt ?? $dispatch->rtConfirmation)?->lostAt;
        if ($lostAt === null) {
            return $this->liftStaleness($collectionKey, $stateIds);
        }
        RtStaleness::mark($collectionKey, $stateIds, $lostAt);
        $workerServer = $this->findWorkerServer();
        if ($workerServer !== null && $stateIds !== []) {
            $this->writeFrameToWorkers($workerServer, new WorkerRtStalenessMessageDTO($collectionKey, $stateIds, $lostAt),
                SourceChange::KIND_RT, $collectionKey, preserveThaws: true);
        }

        return [];
    }

    /**
     * Marks the rows a link's RT stream holds - writes this master refused, of a worker or of a
     * linked node - the way every other mark of this master's copy goes: here, and to the workers
     * that read their collection ({@see self::confirmRemoteRtRows()}), since their copies came from
     * this one and froze with it. A worker that wrote the rows is not told: its copy is the one they
     * are written to, and nothing froze there. A node's write has no such worker here, so every
     * reader is told. A hold let go of lifts the mark here at once; the readers are told behind the
     * snapshot that gave the rows a base again: its apply may still wait in the effect queue, and
     * hands the rows to their streams there, so the thaw is queued behind it
     * ({@see self::thawOnWorkers()}).
     *
     * The first row a node session's stream holds of a collection also asks the node for a snapshot
     * of it; the session asks, as it is the one that knows the node and keeps one request per
     * collection until a snapshot arrives ({@see PeerNodeSession::requestRtSnapshot()}).
     *
     * Implements the hold the worker and peer servers hand their links' streams.
     *
     * @param ?int $workerIndex Worker whose link holds the rows, or null for a peer link
     * @param string $collectionKey RT collection the rows belong to
     * @param list<string> $stateIds Rows held, or let go of
     * @param ?float $since Microtime the hold began, or null when the rows have a base again
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @throws InvalidArgumentException When the protected-mode thaw cannot be named
     */
    private function markRtSyncStreamHold(
        ?int $workerIndex,
        string $collectionKey,
        array $stateIds,
        ?float $since,
        ?SignalDispatch $origin = null,
    ): void
    {
        if ($since === null) {
            $stateIds = $this->liftStaleness($collectionKey, $stateIds);
            if ($collectionKey === StateProtectedModeRuntime::RT_ITEM && $stateIds !== [] && Hilos::$sr !== null) {
                $this->queueProtectedModeThaw($stateIds);
                return;
            }
            if ($stateIds !== [] && $origin === null && ($this->signalDispatcher?->isAttached() ?? false)) {
                $owner = WeakReference::create($this);
                $this->queueSignalEffectInDispatch(static function (SignalDispatch $dispatch) use (
                    $owner, $workerIndex, $collectionKey, $stateIds,
                ): Generator {
                    $owner->get()?->markRtSyncStreamHoldInDispatch($dispatch, $workerIndex, $collectionKey, $stateIds, null);
                    yield;
                }, null);
                return;
            }
        }
        $this->markRtSyncStreamHoldInDispatch($origin ?? $this->directSignalDispatch(null), $workerIndex, $collectionKey, $stateIds, $since);
    }

    /**
     * @param list<string> $stateIds Thawed singleton row, after the master installed its decision
     * @throws InvalidArgumentException When the queued signal cannot be named
     */
    private function queueProtectedModeThaw(array $stateIds): void
    {
        $collectionKey = StateProtectedModeRuntime::RT_ITEM;
        $revision = RtStaleness::revision($collectionKey);
        $owner = WeakReference::create($this);
        // The general effect FIFO can run ahead of ordinary signals. Take the same queue position
        // as a ready outcome, after the source write and before any result of that write.
        Hilos::$sr?->queueSignalEnvelope(new ProtectedModeWorkerDispatch(
            new RtSyncUpdatedSignalData($collectionKey, StateProtectedModeRuntime::ID, []),
            static function () use ($owner, $collectionKey, $stateIds, $revision): void {
                if (RtStaleness::revision($collectionKey) === $revision) {
                    $owner->get()?->thawOnWorkers($collectionKey, $stateIds);
                }
            },
        ));
    }

    /**
     * @param SignalDispatch $dispatch Operation holding or recovering the rows
     * @param ?int $workerIndex Writing worker, or null for a peer
     * @param string $collectionKey Held collection
     * @param list<string> $stateIds Held rows, or rows whose local mark was already lifted
     * @param ?float $since Hold moment, or null for the worker thaw
     */
    private function markRtSyncStreamHoldInDispatch(
        SignalDispatch $dispatch, ?int $workerIndex, string $collectionKey, array $stateIds, ?float $since,
    ): void {
        if ($since === null) {
            $this->thawOnWorkers($collectionKey, $stateIds);
            return;
        }
        RtStaleness::mark($collectionKey, $stateIds, $since);
        $workerServer = $this->findWorkerServer();
        if ($workerServer !== null && $stateIds !== []) {
            $this->writeFrameToWorkers($workerServer, new WorkerRtStalenessMessageDTO($collectionKey, $stateIds, $since),
                SourceChange::KIND_RT, $collectionKey, $workerIndex, preserveThaws: $collectionKey !== StateProtectedModeRuntime::RT_ITEM);
        }
    }

    /**
     * Lifts the mark from some rows here and on the workers that read their collection. A lift no
     * write brought - the handshake's own router row - tells the workers at once; a write's own lift
     * tells them behind the write ({@see self::liftStaleness()}).
     *
     * @param string $collectionKey RT collection the rows belong to
     * @param list<string> $stateIds Rows that are current again
     */
    private function clearStaleness(string $collectionKey, array $stateIds): void
    {
        $this->thawOnWorkers($collectionKey, $this->liftStaleness($collectionKey, $stateIds));
    }

    /**
     * Lifts the mark from some rows here, at once, and names those that were frozen: only they owe the
     * workers that read their collection a thaw. A write that lifts it - a row delta, a hand-over, a
     * holder offer, a worker's own write - tells them once it is handed to their streams
     * ({@see self::thawOnWorkers()}), so the thaw goes behind it there.
     *
     * @param string $collectionKey RT collection the rows belong to
     * @param list<string> $stateIds Rows that are current again
     * @return list<string> Rows of them that were frozen here
     */
    private function liftStaleness(string $collectionKey, array $stateIds): array
    {
        $wasFrozen = array_values(array_filter($stateIds, static fn (string $id): bool => RtStaleness::staleSince($collectionKey, $id) !== null));
        RtStaleness::clear($collectionKey, $stateIds);
        if ($collectionKey === StateHilosUpload::RT_COLLECTION && $wasFrozen !== []) {
            $this->uploadMemory?->onUploadsChanged();
        }

        return $wasFrozen;
    }

    /**
     * Tells the workers that read a collection that rows of it thawed here. Each link writes the thaw
     * in its turn behind the writes streamed to its worker before it ({@see WorkerClient::sendRtStaleness()}),
     * so a caller whose write lifted the mark hands the write to the streams first. Nothing frozen is
     * nothing to tell: a lift announcing that nothing changed is a socket write per worker for no
     * reader at all.
     *
     * Rows frozen here again by now are left out: a caller may lift the mark and tell the workers
     * later - behind a write it yields to hand on, or from the effect queue - and a freeze of the
     * same rows that came in between went to the workers at once; a thaw naming them would follow
     * it and leave the workers reading as current a row this master holds frozen. An empty list leaves
     * before any other work, and the rest is asked row by row: this runs on every RT write the master
     * parses, so what it costs follows the rows named and not the rows the collection holds frozen.
     *
     * @param string $collectionKey RT collection the rows belong to
     * @param list<string> $thawed Rows that were frozen here and are current again
     */
    private function thawOnWorkers(string $collectionKey, array $thawed): void
    {
        if ($thawed === []) {
            return;
        }

        $thawed = array_values(array_filter(
            $thawed,
            static fn (string $stateId): bool => RtStaleness::staleSince($collectionKey, $stateId) === null,
        ));
        if ($thawed === []) {
            return;
        }

        $workerServer = $this->findWorkerServer();
        if ($workerServer !== null) {
            $this->writeFrameToWorkers(
                $workerServer,
                new WorkerRtStalenessMessageDTO($collectionKey, $thawed, null),
                SourceChange::KIND_RT,
                $collectionKey,
            );
        }

        if ($collectionKey === Hilos::$rt?->connectionsRegistry()?->getCollectionName()) {
            $this->queueSignalEffectInDispatch(
                fn (SignalDispatch $dispatch): Generator => $this->reassessThawedPageDeliveries($dispatch, $thawed),
                null,
            );
        }
    }

    /**
     * @param SignalDispatch $dispatch Local RT recovery effect
     * @param list<string> $acceptKeys Only the connection rows the RT publication confirmed
     * @return Generator<int, void> One exact socket lookup per portion
     * @throws InvalidArgumentException When the addressed reassessment cannot be named
     */
    private function reassessThawedPageDeliveries(SignalDispatch $dispatch, array $acceptKeys): Generator
    {
        yield;
        foreach ($acceptKeys as $acceptKey) {
            $client = $this->deliveryClient($dispatch, $acceptKey);
            if ($client !== null) {
                $original = $this->identityPageSubscription($acceptKey);
                $subscription = $original?->subscription;
                $identity = PageHandoffIdentity::current($acceptKey);
                if ($subscription?->deliveryId !== null && $identity !== null
                    && $client->needsPageHandoffRecovery($subscription->page, $subscription->deliveryId, $identity)) {
                    $this->queueIdentityPageReassessment($original);
                }
            }
            yield;
        }
    }

    /**
     * Retries page handoffs whose destination node has become reachable again.
     *
     * @param string $nodeId Node this one can now reach
     */
    public function recoverPeerPageHandoffs(string $nodeId): void
    {
        $this->wakePeerPageReturns($nodeId);
        $this->recoverRefusedPageHandoffs($this->pendingPageIndex()->recoveryCandidates(nodeId: $nodeId));
    }

    /**
     * @param string $nodeId Peer whose browser routes changed on its current session
     * @param list<string> $closed Socket addresses explicitly retired by that peer
     */
    public function recoverPeerPageReturns(string $nodeId, array $closed = []): void
    {
        if ($closed !== []) {
            $this->queueSignalEffectInDispatch(function (SignalDispatch $dispatch) use ($nodeId, $closed): Generator {
                yield;
                foreach ($closed as $acceptKey) {
                    $mintedNode = ClusterAcceptKey::nodeOf($acceptKey);
                    if (($mintedNode === null || $mintedNode === $nodeId)
                        && Hilos::$cluster?->clientConnections()?->announcingNode($acceptKey) === null
                        && $this->deliveryClient($dispatch, $acceptKey) === null) {
                        $this->cancelPendingPageDeliveries($dispatch, $acceptKey, cancelSocket: false);
                    }
                    yield;
                }
            }, null, defer: true);
        }
        $this->wakePeerPageReturns($nodeId, hasConnectionPicture: true);
    }

    /** @param PeerNodeSession $session Ended socket-master generation whose return authority expired */
    public function retirePeerPageReturns(PeerNodeSession $session): void
    {
        $pages = $this->pendingPageIndex();
        $synthetic = $pages->retireSyntheticPageAdmissions($session);
        $this->queueSignalEffectInDispatch(function () use ($pages, $session, $synthetic): Generator {
            yield from $synthetic ?? [];
            yield from $pages->retireTrackedPageReturns($session, $this->settlePendingPageDelivery(...));
        }, null, defer: true);
    }

    /**
     * @param string $nodeId Reachable peer
     * @param bool $hasConnectionPicture Whether an earlier missing browser route can be looked up again
     */
    private function wakePeerPageReturns(string $nodeId, bool $hasConnectionPicture = false): void
    {
        $pages = $this->pendingPageIndex();
        $pages->releaseSocketRecoveryEffects();
        $recoveries = $pages->releasePeerRecoveryEffects($nodeId, $hasConnectionPicture);
        if ($recoveries !== null) {
            $this->queueSignalEffectInDispatch(fn (SignalDispatch $dispatch): Generator =>
                $this->walkReleasedPageRecoveries($dispatch, $recoveries), null, defer: true);
        }
        $refusals = $pages->peerRefusalCandidates($nodeId);
        $unlocated = $hasConnectionPicture ? $pages->peerRefusalCandidates(null) : null;
        if ($refusals !== null || $unlocated !== null) {
            $this->queueSignalEffectInDispatch(function () use ($pages, $refusals, $unlocated): Generator {
                yield;
                foreach ([$refusals, $unlocated] as $candidates) {
                    foreach ($candidates ?? [] as $sourceId) {
                        $pending = $pages->candidate($sourceId);
                        if ($pending !== null && !$pages->holdsNodeRecovery($pending)) {
                            $this->dispatchTrackedPageRefusal($pages, $sourceId, $pending);
                        }
                        yield;
                    }
                }
            }, null, defer: true);
        }
    }

    /**
     * Writes one signal forwarded from another node to the browser it is addressed to.
     *
     * Implements {@see ClientSignalSink}. The routing was done on the sending node, so this end
     * only encodes and writes — through the very method a locally resolved signal goes through,
     * which is what keeps a forwarded frame indistinguishable from a local one at the socket.
     *
     * @param string $acceptKey Accept key of the connection to deliver to
     * @param SignalDTO $signal Signal to write to that connection
     * @param ?string $pageRecoveryDeliveryId Original socket token for terminal page recovery
     * @param ?string $pageAdmissionId Original socket admission echoed by the serving master
     * @param ?PeerNodeSession $sender Authenticated logical peer session of the page return
     * @throws InvalidFormatException When the delivery window or recovery parameters are malformed
     * @throws InvalidArgumentException When the terminal recovery signal cannot be named
     * @throws EventLoopException When the socket deadline cannot be rearmed after cancellation
     * @throws Throwable When the exact abandoned hold fails to dispose
     */
    public function deliverSignalToClient(
        string $acceptKey,
        SignalDTO $signal,
        ?string $pageRecoveryDeliveryId = null,
        ?string $pageAdmissionId = null,
        ?PeerNodeSession $sender = null,
    ): void
    {
        if (($signal->meta[PageHandoffIdentity::META_PROOF] ?? null) === PageHandoffIdentity::PROBE) {
            $this->queueSignalEffectInDispatch(
                fn(SignalDispatch $dispatch): Generator => $this->replyToPageHandoffProbe($dispatch, $acceptKey, $signal),
                null,
                peerApplyContext: 'page handoff authority',
            );
            return;
        }

        // Counted on acceptance, before the socket is looked for: what this records is that the
        // mesh reached this node, which is what a cluster scenario asserts on and what the
        // scenario, which opens no browser, has no other way of seeing.
        Hilos::$cluster?->clientConnections()?->noteAddressedDelivery($acceptKey);
        Hilos::$cluster?->clientConnections()?->noteTestDelivery($signal->signalName);

        $webSocketServer = $this->findWebSocketServer();
        if ($webSocketServer === null) {
            Logger::warning(
                "Forwarded client signal dropped for '{$acceptKey}': this node serves no browser connections",
            );
            return;
        }

        $dispatch = $this->directSignalDispatch($signal);
        if ($pageAdmissionId !== null || $sender !== null) {
            $client = $this->deliveryClient($dispatch, $acceptKey);
            $target = $signal->data;
            if ($client === null || !$target instanceof WebSocketSignalData) {
                return;
            }
            if ($signal->signalName->getName() === SignalConstants::DELIVERY_COMPLETE
                && $target->data instanceof DeliveryCompleteSignalData) {
                $completion = $client->pageReturnAdmission($target->data->deliveryId);
                if ($completion?->refusalReceived && $completion->page === $target->data->page) {
                    if ($completion->peer->session !== $sender || $completion->peer->session->session->endReason() !== null) {
                        return;
                    }
                    if ($completion->refusalPending) {
                        $completion->completionAfterRefusal = $signal;
                        return;
                    }
                }
            }
            $requestId = $pageRecoveryDeliveryId ?? $signal->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID] ?? null;
            $admission = $client->pageReturnAdmission(is_string($requestId) ? $requestId : null, $pageAdmissionId);
            if ($pageAdmissionId !== null) {
                if ($admission?->peer->id !== $pageAdmissionId || $admission->peer->session !== $sender
                    || !($admission->current)() || !$admission->matchesIdentity($acceptKey)) {
                    return;
                }
                if ($target->data instanceof PageResubscribeSignalData && $admission->deliveryId !== null) {
                    $this->acceptTerminalPageRecovery(
                        $dispatch, $client, $target->data->page, $target->data->params, $admission->deliveryId,
                        $admission, $pageRecoveryDeliveryId !== null,
                    );
                    return;
                }
                if (!$target->data instanceof PageSubscriptionErrorSignalData || $target->data->page !== $admission->page) {
                    return;
                }
                if (!$admission->refusalReceived) {
                    $admission->refusalReceived = true;
                    $admission->refusalPending = true;
                    $refusal = $this->admitPeerPageRefusal($dispatch, $webSocketServer, WeakReference::create($client), $admission, $signal);
                    if ($refusal->valid()) {
                        $this->queueSignalEffectInDispatch(static fn (): Generator => $refusal, $dispatch, defer: true);
                    }
                }
                return;
            } elseif ($target->data instanceof PageResubscribeSignalData) {
                if ($pageRecoveryDeliveryId === null
                    || !$this->pendingPageIndex()->get($acceptKey, $pageRecoveryDeliveryId)?->handoff) {
                    return;
                }
            } elseif ($target->data instanceof PageSubscriptionErrorSignalData && ($admission !== null
                || in_array($target->data->errorCode, [self::SUBSCRIPTION_AGENT_UNAVAILABLE_CODE, self::SUBSCRIPTION_NODE_UNREACHABLE_CODE], true))) {
                return;
            }
        }
        if ($pageRecoveryDeliveryId !== null) {
            $target = $signal->data;
            if ($target instanceof WebSocketSignalData && $target->targetAcceptKey === $acceptKey
                && $target->data instanceof PageResubscribeSignalData) {
                $client = $this->deliveryClient($dispatch, $acceptKey);
                if ($client !== null) {
                    $this->acceptTerminalPageRecovery($dispatch, $client, $target->data->page, $target->data->params, $pageRecoveryDeliveryId);
                }
            }
            return;
        }
        $this->sendSignalToWebSocketClient($dispatch, $webSocketServer, $signal, $acceptKey);
    }

    /**
     * @param SignalDispatch $dispatch Original peer error dispatch
     * @param WebSocketServer $server Server owning the original socket
     * @param WeakReference<WebSocketClient> $socket Original physical connection
     * @param PageReturnAdmission $admission Serving coordinate that owns the error
     * @param SignalDTO $signal Original error before enqueue
     * @return Generator<int, void> One retry per refused admission, with the exact completion held until the error resolves
     * @throws InvalidFormatException When completion reads an invalid delivery window
     * @throws InvalidStateException When the socket handshake is incomplete
     * @throws EventLoopException When completion still holds the request after a timer refusal
     */
    private function admitPeerPageRefusal(
        SignalDispatch $dispatch, WebSocketServer $server, WeakReference $socket, PageReturnAdmission $admission, SignalDTO $signal,
    ): Generator {
        try {
            $frame = $this->prepareSignalFrame($signal);
            while (($client = $socket->get()) !== null && $frame !== null && ($admission->current)()
                && $admission->matchesIdentity($client->acceptKey)
                && $client->pageReturnAdmission($admission->deliveryId, $admission->peer->id) === $admission
                && ($admission->deliveryId === null || $client->isDeliveryPending($admission->page, $admission->deliveryId))) {
                $opening = $client->pageOpeningId($admission->page);
                if ($opening === null) {
                    break;
                }
                try {
                    $scoped = $admission->deliveryId === null ? $frame->withPageScope($opening) : $frame;
                    if ($client->admitDeliveryFrame($scoped) !== BrowserDeliveryAdmission::Ended) {
                        $this->releaseRefusedPageHandoff($dispatch, $client);
                    }
                    break;
                } catch (InvalidFormatException $failure) {
                    Logger::error("Failed to prepare page refusal for acceptKey {$client->acceptKey}: " . $failure->getMessage());
                    unset($client);
                    yield;
                }
            }
        } finally {
            $completion = $admission->completionAfterRefusal;
            $admission->completionAfterRefusal = null;
            $admission->refusalPending = false;
        }
        $client = $socket->get();
        if ($completion !== null && $admission->peer->session->session->endReason() === null
            && $client?->getSocket() !== null && !$client->shouldClose()) {
            $this->sendSignalToWebSocketClient($this->directSignalDispatch($completion), $server, $completion, $client->acceptKey);
        }
    }

    /**
     * The serving worker asks only once it can run the handoff. The socket's current token is
     * checked at the reply effect, after any peer transport yield and before an affirmative reply.
     *
     * @param SignalDispatch $dispatch Original probe's dispatch lifetime
     * @param string $acceptKey Socket named by the addressed probe
     * @param SignalDTO $probe Request for proof from a ready serving worker
     * @return Generator<int, void> Existing local worker or addressed peer delivery
     * @throws Throwable When the transport or terminal effect fails
     */
    private function replyToPageHandoffProbe(SignalDispatch $dispatch, string $acceptKey, SignalDTO $probe): Generator
    {
        yield;
        $probeData = $probe->data;
        $request = $probeData instanceof WebSocketSignalData ? $probeData->data : null;
        $agentType = $probe->signalSource->getType();
        $agentIndex = $probe->signalSource->getIndex();
        $identity = PageHandoffIdentity::fromMeta($probe->meta);
        $challenge = $probe->meta[PageHandoffIdentity::META_CHALLENGE] ?? null;
        $expiry = $probe->meta[PageHandoffIdentity::META_TERMINAL_REFUSAL] ?? null;
        if ($probe->signalType->getType() !== SignalTypeConstants::WS_USER
            || $probe->signalName->getName() !== SignalTypeConstants::PAGE_ACCESS_REASSESS
            || $probe->signalSource->getSource() !== SignalSource::AGENT
            || !$request instanceof WebSocketPageSubscribeSignalDTO || $request->acceptKey !== $acceptKey
            || $request->page === null || $request->deliveryId === null || $agentType === null || $identity === null
            || ($expiry === null ? !PageHandoffIdentity::isChallenge($challenge) : $expiry !== $request->deliveryId)
            || $probeData->targetAcceptKey !== $acceptKey) {
            return;
        }
        $replyNode = $probe->meta[PageHandoffIdentity::META_REPLY_NODE] ?? null;
        if ($replyNode !== null && !is_string($replyNode)) {
            return;
        }
        $relayFrom = $probe->meta[PageHandoffIdentity::META_RELAY_FROM] ?? null;
        $relayOrder = PageHandoffIdentity::relayOrder($probe->meta);
        $workerOrder = PageHandoffIdentity::workerOrder($probe->meta);
        if ($expiry !== null) {
            yield from $this->resolveSignalEffectClient($dispatch, $acceptKey);
            $pending = $this->pendingPageIndex()->get($acceptKey, $expiry);
            $client = $this->deliveryClient($dispatch, $acceptKey);
            if ($client?->isCurrentPageSubscription($request->page, $expiry) === true
                && $client->isDeliveryPending($request->page, $expiry)
                && $pending?->handoff && !$pending->awaitsRecovery && $pending->page === $request->page
                && self::samePageParams($pending->params, $request->params) && $pending->identity == $identity
                && $pending->agentId === $this->agentManagerDaemon->buildAgentId($agentType, $agentIndex)
                && $this->matchesPageHandoffExpirySender($pending, $replyNode, $relayFrom, $relayOrder, $workerOrder)) {
                $this->completeExpiredPageHandoff($client, $pending);
            }
            return;
        }

        $reply = function () use (
            $dispatch, $request, $agentType, $agentIndex, $identity, $challenge, $replyNode, $relayFrom, $relayOrder, $workerOrder,
        ): SignalDTO {
            $subscription = Hilos::$sr->pageSubscription($request->acceptKey);
            $client = $this->deliveryClient($dispatch, $request->acceptKey);
            $pending = $this->pendingPageIndex()->get($request->acceptKey, $request->deliveryId);
            $granted = $subscription?->deliveryId === $request->deliveryId && $subscription->page === $request->page
                && $subscription->agentType === $agentType && $subscription->agentIndex === $agentIndex
                && $client?->isCurrentPageSubscription($request->page, $request->deliveryId) === true
                && $client->isDeliveryPending($request->page, $request->deliveryId)
                && $pending?->handoff === true && !$pending->awaitsRecovery
                && $pending->agentId === $this->agentManagerDaemon->buildAgentId($agentType, $agentIndex)
                && $pending->page === $request->page && self::samePageParams($pending->params, $request->params)
                && $pending->identity == $identity && $identity == PageHandoffIdentity::current($request->acceptKey)
                && $this->permitsPageHandoffProbe($pending, $agentType, $agentIndex, $replyNode, $relayFrom, $relayOrder, $workerOrder);
            if ($granted && $pending->nodeId !== $replyNode) {
                // The verified relay changes the serving node on the original socket ledger.
                $this->signalDispatcher()->recordPendingPageDelivery(new PendingPageDelivery(
                    $pending->acceptKey, $pending->page, $pending->deliveryId, $pending->params, $pending->agentId,
                    $replyNode, handoff: true, identity: $identity, placementOrder: $workerOrder,
                ));
                $subscription->handoffServingNode = $replyNode;
            }
            if ($client?->isPageHandoffDue($request->deliveryId) === true) {
                $client->expireDuePageHandoff();
                $granted = false;
            }

            return new SignalDTO(
                new SignalSource(SignalSource::DAEMON),
                new SignalType(SignalTypeConstants::PAGE_ACCESS_REASSESS),
                new SignalName($request->page),
                $request,
                [
                    ...$identity->toMeta(),
                    PageHandoffIdentity::META_CHALLENGE => $challenge,
                    PageHandoffIdentity::META_PROOF => $granted ? PageHandoffIdentity::GRANTED : PageHandoffIdentity::REFUSED,
                    ...($granted && $workerOrder !== null ? [PageHandoffIdentity::META_WORKER_ORDER => $workerOrder->toArray()] : []),
                ],
            );
        };
        if (is_string($replyNode)) {
            $peer = $this->findPeerServer();
            if ($peer !== null) {
                yield from $peer->addressedDelivery($replyNode, function () use (
                    $peer, $replyNode, $agentType, $agentIndex, $reply, $request,
                ): void {
                    $signal = $reply();
                    $pages = $this->pendingPageIndex();
                    $pending = $pages->get($request->acceptKey, $request->deliveryId);
                    $sourceId = $pending === null ? null : $pages->sourceId($pending);
                    if (!$peer->sendSignalToNode($replyNode, $agentType, $agentIndex, $signal)
                        && $signal->meta[PageHandoffIdentity::META_PROOF] === PageHandoffIdentity::GRANTED) {
                        $this->answerRemotePageRefusal($signal, $sourceId);
                    }
                });
            }
            return;
        }
        $workers = $this->findWorkerServer();
        if ($workers !== null) {
            $this->deliverSignalToAgentInDispatch($dispatch, $agentType, $agentIndex, $reply());
        }
    }

    /**
     * An expiry can end the exact historical attempt even when its giver can no longer grant it.
     * The linked node either owns that ledger address or received the request from that address.
     *
     * @param PendingPageDelivery $pending Exact live request on the socket
     * @param ?string $replyNode Authenticated reporting node, absent for a local worker
     * @param mixed $relayFrom Prior holder stamped at the authenticated relay ingress
     * @param ?PlacementId $relayOrder Original order that carried the request across the relay
     * @param ?PlacementId $workerOrder Order under which the concrete worker received it
     * @return bool Whether this report names the outstanding wait without changing its address
     */
    private function matchesPageHandoffExpirySender(
        PendingPageDelivery $pending, ?string $replyNode, mixed $relayFrom, ?PlacementId $relayOrder, ?PlacementId $workerOrder,
    ): bool {
        if ($pending->nodeId === $replyNode) {
            return $pending->placementOrder === null || $pending->placementOrder->equals($workerOrder);
        }

        return $replyNode !== null && $pending->nodeId !== null && $relayFrom === $pending->nodeId && $relayOrder !== null;
    }

    /**
     * Releases a proven expiry as a single refusal while preserving adjacent application frames.
     *
     * @param WebSocketClient $client Socket holding the exact expired request
     * @param PendingPageDelivery $pending Ledger entry whose worker exhausted its deadline
     * @throws Throwable When the refusal cannot be prepared, the hold released, or socket work rearmed
     */
    private function completeExpiredPageHandoff(WebSocketClient $client, PendingPageDelivery $pending): void
    {
        $this->settleExpiredPageHandoff($pending);
        $message = null;
        if ($pending->identity !== null) {
            $client->bindPageDeliveryIdentity($pending->deliveryId, $pending->identity);
        }
        if ($client->hasCurrentPageDeliveryIdentity($pending->identity)) {
            $message = $this->prepareSignalFrame(new SignalDTO(
                new SignalSource(SignalSource::DAEMON),
                new SignalType(SignalTypeConstants::WS_USER),
                new SignalName(SignalConstants::SUBSCRIPTION_PAGE_ERROR),
                new WebSocketSignalData(PageSubscriptionErrorSignalData::forStatus(
                    page: $pending->page,
                    httpCode: HttpConstants::HTTP_SERVICE_UNAVAILABLE,
                    errorCode: self::SUBSCRIPTION_AGENT_UNAVAILABLE_CODE,
                ), targetAcceptKey: $pending->acceptKey),
                [
                    WebSocketPageSubscribeSignalDTO::PAGE => $pending->page,
                    WebSocketPageSubscribeSignalDTO::DELIVERY_ID => $pending->deliveryId,
                ],
            ));
        } else {
            $client->notePageDeliveryIdentityLost();
        }
        $client->expirePageDelivery($pending->page, $pending->deliveryId, $message);
    }

    /**
     * @param PendingPageDelivery $pending Socket's last certified serving address
     */
    private function releaseExpiredPageHandoff(PendingPageDelivery $pending): void
    {
        $agent = AgentId::fromId($pending->agentId);
        $this->sendPageHandoffRelease(
            $agent->type, $agent->index, $pending->nodeId, $pending->acceptKey, $pending->page, $pending->deliveryId,
        );
    }

    /**
     * @param string $agentType Historical owner type
     * @param ?string $agentIndex Historical owner index
     * @param ?string $nodeId Historical peer, or null for the local worker path
     * @param string $acceptKey Connection that held the subscription
     * @param string $page Original page
     * @param string $deliveryId Original token
     */
    private function sendPageHandoffRelease(
        string $agentType, ?string $agentIndex, ?string $nodeId, string $acceptKey, string $page, string $deliveryId,
    ): void {
        try {
            $release = $this->pageHandoffRelease($acceptKey, $page, $deliveryId);
            if ($nodeId !== null) {
                $this->findPeerServer()?->sendSignalToNode($nodeId, $agentType, $agentIndex, $release);
                return;
            }
            $this->releaseLocalPageDelivery($agentType, $agentIndex, $release, $release->data, $deliveryId);
        } catch (Throwable $failure) {
            Logger::error('Serving page handoff release failed with ' . $failure::class);
        }
    }

    /**
     * Finish the attempt on this master or at its already-started local holder.
     * A stopped holder's worker retires its exact mirror when it handles the stop.
     *
     * @param string $agentType Historical owner type
     * @param ?string $agentIndex Historical owner index
     * @param SignalDTO $signal Addressed unsubscribe envelope
     * @param WebSocketPageUnsubscribeSignalDTO $request Unsubscribe carried by the envelope
     * @param string $deliveryId Original token
     * @throws Throwable When the historical hold or worker delivery fails
     */
    private function releaseLocalPageDelivery(
        string $agentType, ?string $agentIndex, SignalDTO $signal, WebSocketPageUnsubscribeSignalDTO $request, string $deliveryId,
    ): void {
        $agentId = $this->agentManagerDaemon->buildAgentId($agentType, $agentIndex);
        $pending = $this->pendingPageIndex()->get($request->acceptKey, $deliveryId);
        if ($pending !== null && $pending->nodeId === null && $pending->agentId === $agentId
            && $pending->page === ($request->page ?? $signal->signalName->getName())) {
            $stillHeld = $pending->handoff && $this->agentSignalHolds()->pageDeliveryHold($pending) !== null;
            $this->settlePendingPageDelivery($pending);
            if ($stillHeld) {
                return;
            }
        }
        $workers = $this->findWorkerServer();
        if ($this->agentManagerDaemon->isAgentStarted($agentId)) {
            $workers?->sendSignalToAgent($agentType, $agentIndex, new DaemonAgentMessageDTO($agentId, $signal));
        } else {
            $workers?->releaseRestartPageMirror(new DaemonAgentMessageDTO($agentId, $signal));
        }
    }

    /**
     * @param string $acceptKey Connection that held the subscription
     * @param string $page Original page
     * @param ?string $deliveryId Original token, absent for a legacy subscription
     * @return SignalDTO Addressed release that can never remove a replacement token
     * @throws InvalidArgumentException When the original page cannot name the release
     */
    private function pageHandoffRelease(string $acceptKey, string $page, ?string $deliveryId): SignalDTO
    {
        return new SignalDTO(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(SignalTypeConstants::PAGE_UNSUBSCRIBE),
            new SignalName($page),
            new WebSocketPageUnsubscribeSignalDTO(acceptKey: $acceptKey),
            $deliveryId === null ? [] : [WebSocketPageSubscribeSignalDTO::DELIVERY_ID => $deliveryId],
        );
    }

    /**
     * @param PendingPageDelivery $pending Exact expiry on the worker's master or the socket master
     */
    private function settleExpiredPageHandoff(PendingPageDelivery $pending): void
    {
        try {
            $this->settlePendingPageDelivery($pending);
        } catch (Throwable $failure) {
            // The ledger and hold indexes have retired. A disposal failure must leave
            // the report free to reach the socket and release its application hold.
            Logger::error('Page handoff expiry cleanup failed with ' . $failure::class);
        }
    }

    /**
     * @param PendingPageDelivery $pending Socket's original selected address
     * @param string $agentType Logical source of the probe
     * @param ?string $agentIndex Logical source index
     * @param ?string $replyNode Node authenticated by the peer link, or null for the local worker
     * @param mixed $relayFrom Node that relayed the addressed handoff, if any
     * @param ?PlacementId $relayOrder Order that confirmed the relayed destination
     * @param ?PlacementId $workerOrder Order stamped when this attempt was handed to the serving worker
     * @return bool Whether this holder may claim the original attempt
     * @throws EnvException When the placement lookup reads invalid cluster configuration
     * @throws ClusterConfigurationException When the local socket node is misconfigured
     * @throws ClusterDisabledException When the local socket node loses its identity
     */
    private function permitsPageHandoffProbe(
        PendingPageDelivery $pending,
        string $agentType,
        ?string $agentIndex,
        ?string $replyNode,
        mixed $relayFrom,
        ?PlacementId $relayOrder,
        ?PlacementId $workerOrder,
    ): bool {
        $placement = self::pageHandoffPlacement($agentType);
        $sameNode = $pending->nodeId === $replyNode;
        if ($placement === null) {
            $address = Hilos::$sr->placeAgentDestination(new AgentDestination($agentType, $agentIndex));
            return $sameNode && ($replyNode === null
                ? $address instanceof AgentDestination && $this->agentManagerDaemon->isAgentStarted($pending->agentId)
                : $address instanceof RemoteAgentDestination && $address->nodeId === $replyNode);
        }

        $expected = $sameNode ? $pending->placementOrder : $relayOrder;
        if ($workerOrder === null || ($expected !== null && !$workerOrder->equals($expected))
            || (!$sameNode && ($pending->nodeId === null || $relayFrom !== $pending->nodeId || $relayOrder === null))) {
            return false;
        }

        if ($replyNode === null) {
            return $this->agentManagerDaemon->isAgentStarted($pending->agentId)
                && $workerOrder->equals($placement->confirmedLocalWorkerOrder($pending->agentId));
        }

        return $placement->permitsWorkerRelay($pending->agentId, $replyNode, $workerOrder);
    }

    /**
     * @param string $agentId Logical owner addressed by the handoff grant
     * @param SignalDTO $signal Grant carried to the worker
     * @return bool Whether the serving node still has authority to start writing the grant
     */
    public static function isCurrentPageHandoffGrant(string $agentId, SignalDTO $signal): bool
    {
        $agent = AgentId::fromId($agentId);
        $placement = self::pageHandoffPlacement($agent->type);
        if ($placement === null) {
            return !isset($signal->meta[PageHandoffIdentity::META_WORKER_ORDER])
                && self::isLocalPageHandoffOwner($agent->type, $agent->index);
        }

        return PageHandoffIdentity::workerOrder($signal->meta)?->equals($placement->confirmedLocalWorkerOrder($agentId)) === true;
    }

    /**
     * @param string $agentType Type of the handoff owner
     * @param ?string $agentIndex Index of the handoff owner
     * @return bool Whether the placement route still addresses this node
     */
    private static function isLocalPageHandoffOwner(string $agentType, ?string $agentIndex): bool
    {
        try {
            return Hilos::$sr->placeAgentDestination(new AgentDestination($agentType, $agentIndex)) instanceof AgentDestination;
        } catch (EnvException $failure) {
            Logger::warning('Could not verify page grant placement: ' . $failure::class);
            return false;
        }
    }

    /**
     * @param string $agentType Type of the handoff owner
     * @return ?ClusterPlacement Coordinator when this agent follows an explicit cluster placement order
     */
    private static function pageHandoffPlacement(string $agentType): ?ClusterPlacement
    {
        return AgentRegistry::placement(Hilos::appClass()::AGENTS[$agentType] ?? null) === AgentPlacement::POLICY
            ? Hilos::$cluster?->placement() : null;
    }

    /**
     * Writes an agent's HTTP reply, forwarded from the node the agent answered on, to the
     * connection this node parked for it.
     *
     * Implements {@see ClientSignalSink}. The reply is already addressed by its correlation id,
     * so this end writes it the way a reply resolved here is written - through the HTTP server's
     * own delivery, which also writes down a reply whose connection has gone.
     *
     * @param SignalDTO $signal HTTP_REPLY signal to write
     */
    public function deliverHttpReply(SignalDTO $signal): void
    {
        $reply = $signal->data;
        if (!$reply instanceof HttpReplyDTO) {
            Logger::warning('Forwarded HTTP reply dropped: the frame carries ' . get_debug_type($reply) . ', not a reply');
            return;
        }

        $source = LocalRequestSource::parked($reply->correlationId);
        if ($source !== null) {
            $source->deliver($reply);
            return;
        }
        if ($signal->signalSource->getSource() === SignalSource::AGENT) {
            HttpServer::reportUnheldReply($reply->correlationId);
            return;
        }
        $httpServer = $this->findHttpServer();
        if ($httpServer === null) {
            Logger::warning("Forwarded HTTP reply to #{$reply->correlationId} dropped: this node serves no HTTP");
            return;
        }

        $httpServer->deliver($reply->correlationId, $reply);
    }

    /**
     * Completes a forwarded reply's page wait, or delivers it to this node's held console.
     *
     * The receiving peer session waits for the RT prefix declared on the reply before dispatch.
     * The reply then rides the master's effect queue so its caller reads the applied writes.
     *
     * @param SignalDTO $signal COMMAND_REPLY signal already addressed by correlation id
     * @throws EventLoopException When the next restart caller deadline cannot be armed or canceled
     */
    public function deliverCommandReply(SignalDTO $signal): void
    {
        if ($this->signalDispatcher?->isAttached() ?? false) {
            $owner = WeakReference::create($this);
            $this->queueSignalEffectInDispatch(static function (SignalDispatch $dispatch) use ($owner, $signal): Generator {
                $owner->get()?->deliverCommandReplyInDispatch($dispatch, $signal);
                yield;
            }, null, peerApplyContext: 'forwarded command reply');
            return;
        }
        $this->deliverCommandReplyInDispatch($this->directSignalDispatch($signal), $signal);
    }

    /**
     * @param SignalDispatch $dispatch Original root delivery lifetime
     * @param SignalDTO $signal COMMAND_REPLY signal already addressed by correlation id
     * @throws EventLoopException When the next restart caller deadline cannot be armed or canceled
     */
    private function deliverCommandReplyInDispatch(SignalDispatch $dispatch, SignalDTO $signal): void
    {
        $reply = $signal->data;
        if (!$reply instanceof CommandReplyDTO) {
            Logger::warning('Forwarded command reply dropped: the frame carries ' . get_debug_type($reply) . ', not a reply');
            return;
        }

        $attemptId = $signal->meta[SignalDTO::COMMAND_ATTEMPT_ID] ?? null;
        if ($attemptId !== null) {
            $this->deliverParkedCommand($signal, $attemptId);
            return;
        }
        if ($this->pageAgentRestarts->hasWaiter($reply->correlationId)) {
            $this->pageAgentRestarts->acceptReply($reply);
            return;
        }
        $commandServer = $this->findCommandServer();
        if ($commandServer === null) {
            Logger::warning("Forwarded command reply to #{$reply->correlationId} dropped: this node serves no commands");
            return;
        }

        $commandServer->deliver($reply->correlationId, $reply);
    }

    /**
     * @param SignalDTO $signal Returned command envelope
     * @param string $attemptId Original socket parking identity
     * @throws EventLoopException When the held deadline cannot be canceled
     */
    private function deliverParkedCommand(SignalDTO $signal, string $attemptId): void
    {
        $reply = $signal->data;
        if (!$reply instanceof CommandReplyDTO) {
            return;
        }
        $source = LocalRequestSource::parked($attemptId);
        if ($source === null) {
            Logger::warning("Command channel: reply to #{$reply->correlationId} arrived with nobody holding it");
            return;
        }
        $source->deliver($reply);
    }

    /**
     * Asks the cluster to place an agent nobody could address, when the agent is one that starts
     * by being addressed (HIL-628).
     *
     * The other half of the two branches that meet an unknown address: they say the frame goes
     * nowhere, and this says why it might go somewhere next time. An instance agent has no
     * bootstrap that brings it up — the first frame to it IS its start — so on a cluster the very
     * first address is answered before the agent exists anywhere, and without this the answer
     * would never change.
     *
     * Both singleton and indexed CLUSTER+POLICY agents ask on an unknown address. Delivery pools
     * need no idle window; a singleton whose bootstrap is waiting needs a final verdict for this
     * frame too. NODE replicas and LEADER agents do not ask the placement policy.
     *
     * Protected rather than private so a subclass can observe the asks the release repeats
     * while a frame waits on a placement verdict (HIL-1041).
     *
     * @param string $agentType Agent type that could not be addressed
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param ?PlacementVerdictSink $immediateVerdict Only the current call may answer through this port
     * @throws EnvException When the cluster-enabled flag value is invalid
     * @throws EventLoopException When the unresolved address's existing retry deadline cannot be armed
     */
    protected function requireOnDemandPlacement(string $agentType, ?string $agentIndex, ?PlacementVerdictSink $immediateVerdict = null): void
    {
        $registryEntry = Hilos::appClass()::AGENTS[$agentType] ?? null;
        if (AgentRegistry::scope($registryEntry) !== AgentScope::CLUSTER
            || AgentRegistry::placement($registryEntry) !== AgentPlacement::POLICY) {
            return;
        }

        $agentId = $this->agentManagerDaemon->buildAgentId($agentType, $agentIndex);
        $signal = $immediateVerdict instanceof SignalLifecycleSink ? $immediateVerdict : null;
        if ($signal !== null && $signal->origin === null) {
            // Independent discovery uses the registered start and verdict sinks.
            $immediateVerdict = null;
        }
        Hilos::$cluster?->placement()?->requirePlacement(
            $agentType, $agentIndex, $immediateVerdict, $immediateVerdict instanceof AgentStartSink ? $immediateVerdict : null,
            onAttemptFailure: $signal === null ? null : $signal->onPlacementAttemptFailure(...),
        );
        $this->signalDispatcher?->rearmPlacementSignalTimer($agentId, reportOrdinaryFailure: $signal === null);
    }

    /**
     * Answers the browser when a page subscription could not be carried to the node that serves
     * it (HIL-668).
     *
     * The browser waits for the page to answer. The sender queues the ordinary subscription
     * error for the node holding that socket, where the original attempt can receive it.
     *
     * Everything else dropped here stays dropped with its log line. A late push has no addressee
     * to be answered on behalf of, and inventing an error for it would put a failure on screen
     * for something the person never asked for.
     *
     * A signal that cannot be carried ends in one outcome at its sender, and the framework
     * does not send it again on the sender's behalf: docs/agents/architecture/transport.md,
     * "The Outcome A Sender Is Owed" (HIL-2363).
     *
     * Protected rather than private so a subclass can observe what this node answers, the same
     * way {@see announceConnectionChanges()} is.
     *
     * @param SignalDTO $signal Signal that could not be carried to the node hosting its agent
     * @throws InvalidArgumentException When the subscription-error signal cannot be named
     * @throws InvalidFormatException When the tracked delivery has an invalid completion address
     */
    protected function answerUnreachableSubscription(SignalDTO $signal): void
    {
        $source = $signal->signalSource;
        $this->refuseUnreachablePage(PageDeliveryRefusal::forSignal($signal), source: $source instanceof PendingPageRefusalSource ? $source : null);
    }

    /**
     * @param SignalDTO $signal Original envelope whose immediate peer send was refused
     * @param ?int $sourceId Exact page address before admission, absent for untracked frames
     * @throws InvalidArgumentException When a refusal cannot be named
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     */
    private function answerRemotePageRefusal(SignalDTO $signal, ?int $sourceId): void
    {
        $pages = $this->pendingPageIndex();
        if ($sourceId === null) {
            $this->answerUnreachableSubscription($signal);
            return;
        }
        $refusal = PageDeliveryRefusal::forSignal($signal);
        if ($refusal !== null) {
            $this->queueTrackedPageRefusal($pages, $sourceId, $refusal, $signal);
        }
    }

    /**
     * @param PendingPageIndex $pages Ledger that owned the actual position
     * @param int $sourceId Exact selected address of the failed delivery
     * @param PageDeliveryRefusal $refusal Effect owed by the failure
     * @param ?SignalDTO $signal Original synchronous refusal envelope, when the observer hook is owed
     * @throws InvalidArgumentException When a refusal cannot be named
     */
    private function queueTrackedPageRefusal(PendingPageIndex $pages, int $sourceId, PageDeliveryRefusal $refusal, ?SignalDTO $signal = null): void
    {
        $current = $pages->candidate($sourceId);
        if ($current === null || $current->awaitsRecovery || $pages->hasNodeRefusal($sourceId)) {
            return;
        }
        $pages->deferNodeRefusal($sourceId, $refusal);
        if (!$pages->holdsNodeRecovery($current)) {
            $this->dispatchTrackedPageRefusal($pages, $sourceId, $current, $signal);
        }
    }

    /**
     * @param PendingPageIndex $pages Ledger that still owns the effect
     * @param int $sourceId Exact selected address of the failed delivery
     * @param PendingPageDelivery $pending Attempt still awaiting the effect
     * @param ?SignalDTO $signal Original synchronous refusal envelope, when the observer hook is owed
     * @throws InvalidArgumentException When a refusal cannot be named
     * @throws InvalidFormatException When the refusal's completion address is invalid
     */
    private function dispatchTrackedPageRefusal(PendingPageIndex $pages, int $sourceId, PendingPageDelivery $pending, ?SignalDTO $signal = null): void
    {
        $source = $pages->claimNodeRefusal($sourceId, $pending->acceptKey, self::SUBSCRIPTION_NODE_UNREACHABLE_REASON);
        if ($source === null) {
            return;
        }
        try {
            if ($source->needsOnlyCompletion()) {
                $this->completeRefusedDelivery($pending->acceptKey, $pending->page, $pending->deliveryId, $source);
            } elseif ($signal === null) {
                $this->refuseUnreachablePage($source->refusal, source: $source);
            } else {
                $this->answerUnreachableSubscription(new SignalDTO($source, $signal->signalType, $signal->signalName, $signal->data, $signal->meta));
            }
        } catch (Throwable $failure) {
            $source->returnToLedger();
            throw $failure;
        }
    }

    /**
     * @param ?PageDeliveryRefusal $page Address of the request owed a subscription refusal
     * @param bool $relayed Whether the socket owner now holds the attempt
     * @param ?PageRerouteRefusalSource $reroute Original registration of a synthetic subscribe
     * @param ?PendingPageRefusalSource $source Exact local source of a refusal released after freeze
     * @throws InvalidArgumentException When the subscription-error signal cannot be named
     */
    private function refuseUnreachablePage(
        ?PageDeliveryRefusal $page, bool $relayed = false, ?PageRerouteRefusalSource $reroute = null, ?PendingPageRefusalSource $source = null,
    ): void {
        $this->answerRefusedSubscription(
            $page,
            HttpConstants::HTTP_SERVICE_UNAVAILABLE,
            self::SUBSCRIPTION_NODE_UNREACHABLE_CODE,
            self::SUBSCRIPTION_NODE_UNREACHABLE_REASON,
            $relayed,
            $reroute,
            $source,
        );
    }

    /**
     * Answers a page subscription whose agent belongs on this node and could not be started here.
     *
     * The sibling of {@see answerUnreachableSubscription()}, for the one refusal that is about
     * THIS node (HIL-999): no free worker, or a start that failed. The browser waits on the same
     * loading flag either way and gets the same frame and sentence; the error code is its own,
     * because 'node_unreachable' would name a node that is neither another one nor unreachable.
     *
     * Protected for the same reason as its sibling: a subclass observes the two reasons apart.
     *
     * @param SignalDTO $signal Signal whose agent could not be started on this node
     * @throws InvalidArgumentException When the subscription-error signal cannot be named
     * @throws InvalidFormatException When the tracked delivery has an invalid completion address
     */
    protected function answerStartRefusedSubscription(SignalDTO $signal): void
    {
        $this->answerRefusedSubscription(
            PageDeliveryRefusal::forSignal($signal),
            HttpConstants::HTTP_SERVICE_UNAVAILABLE,
            self::SUBSCRIPTION_AGENT_UNAVAILABLE_CODE,
            'the agent serving it could not be started on this node',
            pageAdmission: $signal->signalSource instanceof PeerPageRequestSource ? $signal->signalSource->admission : null,
        );
    }

    /**
     * Answers a page subscription that no page class registered by the project serves.
     *
     * Protected for the same reason as the other subscription refusals: a test
     * subclass observes what the master answers without opening a socket.
     *
     * @param SignalDTO $signal Subscription with no page route
     * @throws InvalidArgumentException When the subscription-error signal cannot be named
     * @throws InvalidFormatException When the tracked delivery has an invalid completion address
     */
    protected function answerUnservedSubscription(SignalDTO $signal): void
    {
        $this->answerRefusedSubscription(
            PageDeliveryRefusal::forSignal($signal),
            HttpConstants::HTTP_NOT_FOUND,
            PageErrorCode::NOT_SERVED,
            'no page of this project serves it',
        );
    }

    /**
     * @param PeerDTO $frame Numbered frame being packed for the peer session
     * @return ?Closure(string, ?string): void Existing application refusal for a position never handed to a writer
     */
    private function preparePeerRefusal(PeerDTO $frame): ?Closure
    {
        if (!$frame instanceof PeerSignalDTO || $frame->uploadReservation !== null) {
            return null;
        }
        $signal = $frame->signal;
        $proof = $signal->meta[PageHandoffIdentity::META_PROOF] ?? null;
        if ($proof === PageHandoffIdentity::GRANTED) {
            return $this->preparePeerPageRefusal($signal);
        }
        if ($proof !== null || $signal->signalType->getType() === SignalTypeConstants::PAGE_UNSUBSCRIBE) {
            return null;
        }
        if ($signal->signalType->getType() === SignalTypeConstants::ACTION) {
            if (!$frame->actionRefusalAllowed || ($frame->placementRecoveryRelay && !$signal->signalSource instanceof PeerActionRequestSource)) {
                return null;
            }
            return $this->prepareUndeliveredAction($signal);
        }
        $data = $signal->data;
        $local = $signal->signalSource instanceof LocalRequestSource ? $signal->signalSource : null;
        if ($data instanceof CommandRequestDTO && $data->correlationId !== '') {
            $id = $data->correlationId;
            $command = $data->command;
            $remoteOrigin = $data->originNodeId === $frame->originNodeId ? null : $data->originNodeId;
            $source = $local ?? ($data->originNodeId === null ? null : new PeerCommandRefusalSource($remoteOrigin));
            $attemptId = $signal->meta[SignalDTO::COMMAND_ATTEMPT_ID] ?? null;
            return fn () => $this->queueCommandRefusal($id, $command, self::COMMAND_NODE_UNREACHABLE_MESSAGE, $source, $attemptId);
        }
        if ($data instanceof HttpRequestDTO && $data->correlationId !== '') {
            $reply = HttpReplyDTO::refusal($data, HttpConstants::HTTP_SERVICE_UNAVAILABLE);
            $address = "{$data->method} {$data->path}";
            return fn () => $this->queueHttpRefusal($reply, $address, self::AGENT_UNREACHABLE_REASON, $local);
        }
        return $this->preparePeerPageRefusal($signal, $frame->placementRecoveryRelay);
    }

    /**
     * @param SignalDTO $signal Subscription, update or granted handoff at its original send
     * @param bool $relayed Whether an accepted recovery send releases this master's pending entry
     * @return ?Closure(): void Refusal conditional on that exact attempt still being active
     */
    private function preparePeerPageRefusal(SignalDTO $signal, bool $relayed = false): ?Closure
    {
        $page = PageDeliveryRefusal::forSignal($signal);
        if ($page === null) {
            return null;
        }
        if ($page->deliveryId === null) {
            $subscription = Hilos::$sr?->pageSubscription($page->acceptKey);
            if ($page->update || $subscription === null || $subscription->page !== $page->page) {
                return null;
            }
            $reroute = new PageRerouteRefusalSource($subscription);
            return function () use ($reroute, $page): void {
                if ($reroute->currentRegistration($page->acceptKey) !== null) {
                    $this->refuseUnreachablePage($page, reroute: $reroute);
                }
            };
        }
        $pages = $this->pendingPageIndex();
        $pending = $pages->get($page->acceptKey, $page->deliveryId);
        $sourceId = $pending === null ? null : $pages->sourceId($pending);
        if ($sourceId === null || $pending->page !== $page->page || $pending->identity != $page->identity || $pending->awaitsRecovery) {
            return null;
        }
        $relayReleased = false;
        if ($relayed) {
            $pending->releasePeerRefusal = static function () use (&$relayReleased): void {
                $relayReleased = true;
            };
        }
        return function () use ($pages, $sourceId, $page, &$relayReleased): void {
            if ($relayReleased && $pages->get($page->acceptKey, $page->deliveryId) === null) {
                // Admission released the relay's entry. The socket owner can still settle the original token.
                $this->refuseUnreachablePage($page, relayed: true);
                return;
            }
            $this->queueTrackedPageRefusal($pages, $sourceId, $page);
        };
    }

    /**
     * Sends the subscription error a page waiting on an undelivered subscribe is owed.
     *
     * Shared by the refusal doors above; what differs between them is the status, the code,
     * the sentence and the reason the journal line gives. An undelivered tracked update ends
     * its service token without a new user-facing reply. Other signal types are left alone.
     *
     * @param ?PageDeliveryRefusal $data Address to refuse, absent for other signals
     * @param int $httpCode HTTP status of the refusal
     * @param string $errorCode Error code of the refusal, one of the SUBSCRIPTION_* codes
     * @param string $reason Why the subscription went unanswered, as the journal line ends
     * @param bool $relayed Whether an accepted recovery relay already released its handoff entry
     * @param ?PageRerouteRefusalSource $reroute Registration that must still hold at physical delivery
     * @param ?PendingPageRefusalSource $source Original local source of a refusal released after freeze
     * @param ?PeerPageAdmission $pageAdmission Original socket admission of the accepted peer request
     * @throws InvalidArgumentException When the subscription-error signal cannot be named
     */
    private function answerRefusedSubscription(
        ?PageDeliveryRefusal $data,
        int $httpCode,
        string $errorCode,
        string $reason,
        bool $relayed = false,
        ?PageRerouteRefusalSource $reroute = null,
        ?PendingPageRefusalSource $source = null,
        ?PeerPageAdmission $pageAdmission = null,
    ): void {
        if ($data === null) {
            return;
        }
        $page = $data->page;
        if ($pageAdmission !== null && $data->deliveryId === null) {
            $pages = $this->pendingPageIndex();
            $current = static fn (): bool => $pages->ownsSyntheticPageAdmission($data->acceptKey, $page, $pageAdmission);
            $syntheticError = new SignalDTO(
                new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::WS_USER),
                new SignalName(SignalConstants::SUBSCRIPTION_PAGE_ERROR),
                new WebSocketSignalData(PageSubscriptionErrorSignalData::forStatus(page: $page, httpCode: $httpCode, errorCode: $errorCode),
                    targetAcceptKey: $data->acceptKey),
            );
            $this->queueSignalEffectInDispatch(fn (): Generator => $this->returnStandalonePageOutcome(
                $data->acceptKey, $page, $syntheticError,
                offered: static fn () => $pages->finishSyntheticPageAdmission($data->acceptKey, $page, $pageAdmission),
                pageAdmission: $pageAdmission, admissionCurrent: $current,
            ), null, defer: true);
            return;
        }
        if ($source === null && $reroute === null && $data->deliveryId !== null && $data->identity === null
            && ($pageAdmission !== null || Hilos::$cluster?->clientLocation()?->nodeFor($data->acceptKey) !== null)) {
            $this->queueStandalonePageRefusal($data, $httpCode, $errorCode, $reason, $pageAdmission);
            return;
        }
        if ($data->update) {
            $this->completeRefusedDelivery($data->acceptKey, $page, $data->deliveryId, $source);
            return;
        }
        if ($source === null) {
            Logger::warning("Page subscription to '{$page}' refused for '{$data->acceptKey}': {$reason}");
        }

        $error = new WebSocketSignalData(
            data: PageSubscriptionErrorSignalData::forStatus(page: $page, httpCode: $httpCode, errorCode: $errorCode),
            targetAcceptKey: $data->acceptKey,
        );
        if ($data->identity !== null) {
            if (!$relayed && $source === null) {
                $pending = $this->pendingPageIndex()->get($data->acceptKey, $data->deliveryId);
                if ($pending === null || $pending->awaitsRecovery) {
                    return;
                }
                $pending->awaitsRecovery = true;
            }
            Hilos::$sr->queueSignalEnvelope(new SignalDTO(
                $source ?? new SignalSource(SignalSource::DAEMON),
                new SignalType(SignalTypeConstants::WS_USER),
                new SignalName(SignalConstants::SUBSCRIPTION_PAGE_ERROR),
                $error,
                [
                    WebSocketPageSubscribeSignalDTO::PAGE => $page,
                    WebSocketPageSubscribeSignalDTO::DELIVERY_ID => $data->deliveryId,
                    PageHandoffIdentity::META_TERMINAL_REFUSAL => $data->deliveryId,
                    ...$data->identity->toMeta(),
                ],
            ));
            return;
        }
        if ($source !== null) {
            $source->afterError(fn () => $this->completeRefusedDelivery($data->acceptKey, $page, $data->deliveryId, $source));
        }
        $queueError = static fn () => Hilos::$sr->queueSignal(
            signalSource: $source ?? $reroute ?? new SignalSource(SignalSource::DAEMON),
            signalType: new SignalType(SignalTypeConstants::WS_USER),
            signalName: new SignalName(SignalConstants::SUBSCRIPTION_PAGE_ERROR),
            signalData: $error,
        );
        if ($data->deliveryId !== null && $errorCode === self::SUBSCRIPTION_NODE_UNREACHABLE_CODE) {
            Hilos::$sr->withPageAnswerAuthority(
                new WebSocketPageSubscribeSignalDTO($data->acceptKey, $page, deliveryId: $data->deliveryId), $queueError,
            );
        } else {
            $queueError();
        }
        if ($source === null) {
            $this->completeRefusedDelivery($data->acceptKey, $page, $data->deliveryId);
        }
    }

    /**
     * @param PageDeliveryRefusal $request Original remote socket request
     * @param int $httpCode HTTP status of the refusal
     * @param string $errorCode Stable page refusal code
     * @param string $reason Refusal reason written when the error is offered
     * @param ?PeerPageAdmission $pageAdmission Receipt of the request on its original socket's session
     * @throws InvalidArgumentException When an exact phase cannot be named
     */
    private function queueStandalonePageRefusal(
        PageDeliveryRefusal $request, int $httpCode, string $errorCode, string $reason, ?PeerPageAdmission $pageAdmission = null,
    ): void {
        $completion = self::refusedDeliveryCompletion($request->acceptKey, $request->page, $request->deliveryId, null);
        $pages = $this->pendingPageIndex();
        $pending = $pages->get($request->acceptKey, $request->deliveryId);
        $sourceId = $pending?->page === $request->page ? $pages->sourceId($pending) : null;
        $pageAdmission ??= $sourceId === null ? null : $pending->pageAdmission;
        $settled = $sourceId === null ? null : function () use ($pages, $sourceId): void {
            $pending = $pages->candidate($sourceId);
            if ($pending !== null) {
                $this->settlePendingPageDelivery($pending);
            }
        };
        $complete = fn () => $this->queueSignalEffectInDispatch(fn (): Generator => $this->returnStandalonePageOutcome(
            $request->acceptKey, $request->page, $completion, offered: $settled, sourceId: $sourceId, pageAdmission: $pageAdmission,
        ), null, defer: true);
        if ($request->update) {
            $complete();
            return;
        }

        $error = new SignalDTO(
            new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::WS_USER),
            new SignalName(SignalConstants::SUBSCRIPTION_PAGE_ERROR),
            new WebSocketSignalData(PageSubscriptionErrorSignalData::forStatus(page: $request->page, httpCode: $httpCode, errorCode: $errorCode),
                targetAcceptKey: $request->acceptKey),
            [WebSocketPageSubscribeSignalDTO::PAGE => $request->page, WebSocketPageSubscribeSignalDTO::DELIVERY_ID => $request->deliveryId],
        );
        $offered = static function () use ($request, $reason, $complete): void {
            Logger::warning("Page subscription to '{$request->page}' refused for '{$request->acceptKey}': {$reason}");
            $complete();
        };
        $this->queueSignalEffectInDispatch(fn (): Generator => $this->returnStandalonePageOutcome(
            $request->acceptKey, $request->page, $error, offered: $offered, sourceId: $sourceId, pageAdmission: $pageAdmission,
        ), null, defer: true);
    }

    /**
     * Queues the internal boundary after an early refusal, without inventing an update reply.
     *
     * @param string $acceptKey Connection whose delivery was refused
     * @param string $page Page address of the request
     * @param ?string $deliveryId Internal token, absent for untracked requests
     * @param PendingPageRefusalSource|PendingPageRecoverySource|null $source Exact selected address of the refusal or recovery
     * @throws InvalidArgumentException When the completion signal cannot be named
     */
    private function completeRefusedDelivery(
        string $acceptKey, string $page, ?string $deliveryId, PendingPageRefusalSource|PendingPageRecoverySource|null $source = null,
    ): void {
        if ($deliveryId === null || $page === '') {
            return;
        }

        $signal = self::refusedDeliveryCompletion($acceptKey, $page, $deliveryId, $source);
        Hilos::$sr->queueSignal($signal->signalSource, $signal->signalType, $signal->signalName, $signal->data);
    }

    /**
     * @param string $acceptKey Connection whose delivery was refused
     * @param string $page Page address of the request
     * @param string $deliveryId Original socket token
     * @param PendingPageRefusalSource|PendingPageRecoverySource|null $source Exact authority for the return
     * @return SignalDTO Existing internal completion envelope
     * @throws InvalidArgumentException When the completion signal cannot be named
     */
    private static function refusedDeliveryCompletion(
        string $acceptKey, string $page, string $deliveryId, PendingPageRefusalSource|PendingPageRecoverySource|null $source,
    ): SignalDTO {
        return new SignalDTO(
            $source ?? new SignalSource(SignalSource::DAEMON),
            new SignalType(SignalTypeConstants::WS_USER),
            new SignalName(SignalConstants::DELIVERY_COMPLETE),
            new WebSocketSignalData(
                data: new DeliveryCompleteSignalData($page, $deliveryId),
                targetAcceptKey: $acceptKey,
            ),
        );
    }

    /**
     * Writes down one agent of this node that did not come up, and tells the project.
     *
     * The node's own record of a refused start (HIL-999), made whoever asked: the journal line
     * first, the card second, the order every contained failure keeps. What it does NOT do is
     * answer the asker - only the walk knows who that is, and the two record-driven deliveries
     * owe nobody an answer at all.
     *
     * The line carries the failure's own message: the refusal is no longer only a missing
     * worker, and a fixed sentence would be wrong for every other failure the catch now holds.
     *
     * Protected so a subclass can observe what this node records, the same way the subscription
     * answers are.
     *
     * @param string $agentId Id of the agent that did not come up
     * @param string $agentLabel Agent as the journal names it, type and index
     * @param string $signalType Type of the signal that asked for it
     * @param string $signalName Name of the signal that asked for it
     * @param HilosException $failure Failure the start or the reach raised
     */
    protected function answerRefusedAgentStart(
        string $agentId,
        string $agentLabel,
        string $signalType,
        string $signalName,
        HilosException $failure,
    ): void {
        Logger::error("Agent start refused: {$signalType}/{$signalName} -> agent: {$agentLabel} - {$failure->getMessage()}");

        $this->reportContainedFailure(new ContainedFailure(MasterFailureUnit::AGENT_START, $agentId, $failure));
    }

    /**
     * Answers a join to a group no registered class serves.
     *
     * The one refusal the master owns, and it owns it because it is the only process that can
     * see it: the name resolved to no owner, so no worker was sent the frame and no group class
     * will ever hear of it. Everything else about a join - admission, the address check, the
     * answer - is decided in the worker that owns the group, and every one of those paths ends
     * in a frame of its own. This is what keeps the last of them from being silence.
     *
     * A join carrying no accept key is left alone rather than answered: there is no socket to
     * answer, and queueing a frame addressed at nobody is a delivery that fails later and
     * further away than the drop it replaced.
     *
     * @param SignalDTO $signal Group subscribe signal that resolved to no owner
     * @param string $signalName Signal name, which carries the group when the payload does not
     * @throws InvalidArgumentException When the refusal signal cannot be named
     */
    private function refuseUnservedGroupSubscription(SignalDTO $signal, string $signalName): void
    {
        $data = $signal->data;
        if (!$data instanceof WebSocketGroupSubscribeSignalDTO || $data->acceptKey === '') {
            return;
        }

        $group = $data->group ?? $signalName;
        Logger::warning(
            "Group subscription to '{$group}' refused for '{$data->acceptKey}': no group class serves it",
        );

        Hilos::$sr->queueSignal(
            signalSource: new SignalSource(SignalSource::DAEMON),
            signalType: new SignalType(SignalTypeConstants::WS_USER),
            signalName: new SignalName(SignalConstants::SUBSCRIPTION_GROUP_ERROR),
            signalData: new WebSocketSignalData(
                data: new GroupSubscriptionErrorSignalData(
                    group: $group,
                    httpCode: HttpConstants::HTTP_NOT_FOUND,
                    errorCode: GroupErrorCode::NOT_SERVED,
                    message: self::SUBSCRIPTION_GROUP_UNSERVED_MESSAGE,
                ),
                targetAcceptKey: $data->acceptKey,
            ),
        );
    }

    /**
     * Answers a command no agent of this installation owns.
     *
     * The command channel's half of {@see refuseUnservedGroupSubscription()}, and it is here for
     * the same reason: the name resolved to no owner, so no worker was sent the frame and no
     * agent will ever hear of it. Left alone, the operator's terminal waits out its five-second
     * budget and blames the daemon for not answering - a hang where a "no" belongs.
     *
     * One sentence covers both ways the name can be unowned - a command that does not exist, and
     * a command whose feature this installation never activated. Telling them apart would need
     * the CLI registry, which the master deliberately does not hold: the daemon knows the agents
     * it routes to, not the commands a terminal offers.
     *
     * A request carrying no correlation id is left alone rather than answered: nothing is held
     * for it, so the reply would address nobody - the same clause the group refusal carries about
     * a join with no accept key. A parked HTTP request is answered here too, with the status
     * {@see refuseParkedHttpRequest()} writes.
     *
     * @param SignalDTO $signal Signal that resolved to no destination, a command request or not
     * @throws InvalidArgumentException When the reply signal cannot be named
     */
    private function refuseUnownedCommand(SignalDTO $signal): void
    {
        $data = $signal->data;
        $local = $signal->signalSource instanceof LocalRequestSource ? $signal->signalSource : null;
        if ($data instanceof HttpRequestDTO) {
            $this->refuseParkedHttpRequest($data, 'no agent of this installation answers it', $local);

            return;
        }

        if (!$data instanceof CommandRequestDTO || $data->correlationId === '') {
            return;
        }

        Logger::warning("Command '{$data->command}' refused: no agent of this installation owns it");

        Hilos::$sr->queueSignal(
            signalSource: $local ?? new SignalSource(SignalSource::DAEMON),
            signalType: new SignalType(SignalTypeConstants::COMMAND_REPLY),
            signalName: new SignalName($data->correlationId),
            signalData: CommandReplyDTO::error(
                $data->correlationId,
                sprintf(self::COMMAND_UNOWNED_MESSAGE, $data->command),
            )->forAttempt($signal->meta[SignalDTO::COMMAND_ATTEMPT_ID] ?? null),
        );
    }

    /**
     * @param SignalDTO $signal Original envelope whose source names its sender
     * @param bool $localOnly Whether the signal came already addressed from a peer
     * @return ?string Sender ID when the envelope identifies an agent on this node
     */
    private function localSignalSender(SignalDTO $signal, bool $localOnly): ?string
    {
        $source = $signal->signalSource;
        // A peer can name the same agent ID as a local sender.
        return !$localOnly && $source->getSource() === SignalSource::AGENT
            ? $this->agentManagerDaemon->buildAgentId($source->getType(), $source->getIndex())
            : null;
    }

    /**
     * @param SignalDTO $signal Original envelope of a signal refused by the master
     * @param ?string $addressee Addressed agent, absent when there was no route
     * @param bool $localOnly Whether the signal came already addressed from a peer or its origin is unknown
     * @param DeliveryRefusal $refusal Terminal reason for this delivery
     * @param ?string $commandReason Place-specific command reply, absent when there was no route
     * @param ?PeerRequestReply $peerReply Answer of the peer request whose delivery was refused
     * @throws InvalidArgumentException When a reply signal cannot be named
     * @throws InvalidFormatException When a refusal or a tracked completion address is inconsistent
     */
    private function refuseSignalSender(
        SignalDTO $signal, ?string $addressee, bool $localOnly, DeliveryRefusal $refusal, ?string $commandReason = null,
        ?PeerRequestReply $peerReply = null,
    ): void {
        if ($peerReply !== null) {
            $peerReply->refuse($refusal->reason, $refusal->until);
            return;
        }
        $this->answerSender(DeliveryOutcome::Refused, $refusal, $addressee, $signal->signalName->getName(),
            $this->localSignalSender($signal, $localOnly), $signal->localSend, $signal, $commandReason);
    }

    /**
     * Answers a local terminal outcome. A worker report carries the original names from its
     * delivery record, while a refusal before delivery can also answer the original request.
     *
     * @param DeliveryOutcome $outcome Terminal outcome of this send
     * @param ?DeliveryRefusal $refusal Reason when delivery was refused
     * @param ?LocalAgentSignalSend $localSend Original IPC number, success subscription and connection
     * @param ?string $addressee Addressed agent, absent when there was no route
     * @param string $signalName Original signal name
     * @param ?string $senderAgentId Originating agent on this master, if identified
     * @param ?SignalDTO $signal Original envelope, absent for a worker's numbered report
     * @param ?string $commandReason Place-specific command reply, absent when there was no route or request
     * @param bool $frozen Whether protected mode refused the start, leaving page and HTTP requests quiet
     * @param bool $actionNotDelivered Whether this master proved terminal non-delivery without a named refusal
     * @throws InvalidArgumentException When a reply signal cannot be named
     * @throws InvalidFormatException When a refusal or a tracked completion address is inconsistent
     */
    private function answerSender(
        DeliveryOutcome $outcome, ?DeliveryRefusal $refusal, ?string $addressee, string $signalName,
        ?string $senderAgentId, ?LocalAgentSignalSend $localSend, ?SignalDTO $signal = null, ?string $commandReason = null, bool $frozen = false,
        bool $actionNotDelivered = false,
    ): void {
        if ($signal !== null && SignalDelivery::of($signal) === SignalDelivery::Unconfirmed) {
            if ($refusal !== null) {
                Logger::debug($refusal->describe($signalName, $addressee));
            }
            return;
        }
        if ($signal !== null && ($actionNotDelivered || ($outcome === DeliveryOutcome::Refused && in_array($refusal?->reason, [
            DeliveryRefusalReason::NoAgent, DeliveryRefusalReason::StartRefused, DeliveryRefusalReason::HoldFull,
        ], true)))) {
            $this->prepareUndeliveredAction($signal)?->__invoke();
        }
        if ($signal !== null && $refusal !== null) {
            $data = $signal->data;
            $page = PageDeliveryRefusal::forSignal($signal);
            if ($frozen) {
                if ($page !== null || $data instanceof HttpRequestDTO) {
                    Logger::debug($refusal->describe($signalName, $addressee));
                    return;
                }
                $commandReason = self::COMMAND_FROZEN_OUT_MESSAGE;
            } else {
                if ($addressee !== null) {
                    if ($refusal->reason === DeliveryRefusalReason::NoAgent) {
                        $this->answerUnreachableSubscription($signal);
                    } elseif ($refusal->reason === DeliveryRefusalReason::HoldFull) {
                        $this->answerRefusedSubscription(
                            $page,
                            HttpConstants::HTTP_SERVICE_UNAVAILABLE,
                            self::SUBSCRIPTION_AGENT_UNAVAILABLE_CODE,
                            'too many requests are already waiting for the agent serving it',
                            pageAdmission: $signal->signalSource instanceof PeerPageRequestSource ? $signal->signalSource->admission : null,
                        );
                    } else {
                        $this->answerStartRefusedSubscription($signal);
                    }
                } elseif ($page !== null) {
                    $this->answerUnservedSubscription($signal);
                }
                if ($page !== null) {
                    return;
                }
            }
            if (($data instanceof CommandRequestDTO || $data instanceof HttpRequestDTO) && $data->correlationId !== '') {
                if ($refusal->reason === DeliveryRefusalReason::HoldFull) {
                    $commandReason = self::COMMAND_HOLD_FULL_MESSAGE;
                }
                if ($commandReason === null) {
                    $this->refuseUnownedCommand($signal);
                } else {
                    $this->refuseUndeliveredCommand($signal, $commandReason);
                }
                return;
            }
        }

        if ($senderAgentId !== null && $localSend !== null) {
            if ($signal === null || SignalDelivery::confirms($signal)) {
                $localSend->finish($senderAgentId, $signalName, $addressee, $outcome, $refusal);
            }
            return;
        }
        if ($refusal !== null) {
            Logger::warning($refusal->describe($signalName, $addressee));
        }
    }

    /**
     * Keeps the correlation for a delivery refusal without retaining the action body.
     * Upload actions have their own delivery failure owner.
     *
     * @param SignalDTO $signal Original signal to an agent
     * @return ?Closure(): void Reply for a tracked browser action if its delivery is refused
     */
    private function prepareUndeliveredAction(SignalDTO $signal): ?Closure
    {
        $source = $signal->signalSource;
        if (!$source instanceof ActionRequestSource || !$source->refusalAllowed
            || ($action = ActionRequestSource::trackedAction($signal)) === null) {
            return null;
        }
        $origin = $source instanceof PeerActionRequestSource ? $source->origin : null;
        if ($source instanceof PeerActionRequestSource && $origin === null) {
            return null;
        }
        $acceptKey = $action->acceptKey;
        $actionName = $action->action;
        $requestId = $action->requestId;
        return fn () => $this->queueUndeliveredAction($acceptKey, $actionName, $requestId, $origin);
    }

    /**
     * @param string $acceptKey Original socket address
     * @param string $action Original action name
     * @param string $requestId Browser correlation for this action
     * @param ?PeerNodeSession $origin Original peer session, absent for a local browser
     * @throws InvalidArgumentException When the reply signal cannot be named
     */
    private function queueUndeliveredAction(string $acceptKey, string $action, string $requestId, ?PeerNodeSession $origin): void
    {
        $target = $origin === null ? $this->findWebSocketServer()?->clientTarget($acceptKey) : null;
        if ($origin === null && $target === null) {
            return;
        }
        $source = new SignalSource(SignalSource::DAEMON);
        $type = new SignalType(SignalTypeConstants::WS_USER);
        $name = new SignalName(SignalConstants::ACTION_ERROR);
        $data = new WebSocketSignalData(
            new PageActionErrorSignalData($action, self::ACTION_UNDELIVERED_REASON, $requestId),
            targetAcceptKey: $acceptKey,
        );
        if ($origin !== null) {
            $peer = $this->findPeerServer();
            if ($peer?->pageDeliverySession($origin->nodeId) !== $origin) {
                return;
            }
            $finish = $origin->holdActionRefusal();
            $this->queueSignalEffectInDispatch(fn (): Generator => $this->signalDispatcher()->returnUndeliveredPeerAction(
                $peer, $origin, $acceptKey, new SignalDTO($source, $type, $name, $data), $finish,
            ), null, workerLifecycle: true, defer: true);
            return;
        }
        Hilos::$sr->queueGuardedSignal(
            $source,
            $type,
            $name,
            $data,
            static fn (): bool => $target->getClient() !== null,
        );
    }

    /**
     * Answers a command whose owning agent could not be reached.
     *
     * The delivery walk knows two ways an addressed agent goes missing, and both used to end the
     * command's journey in a log line. The caller supplies the message for a missing placement
     * or a peer send refusal so the operator knows which delivery step failed.
     *
     * A request carrying no correlation id is left alone, as in {@see refuseUnownedCommand()}, and
     * a parked HTTP request is answered here too ({@see refuseParkedHttpRequest()}).
     *
     * @param SignalDTO $signal Signal that could not be delivered, a command request or not
     * @param string $message Refusal format taking the command name, one of the COMMAND_* messages
     * @throws InvalidArgumentException When the reply signal cannot be named
     */
    private function refuseUndeliveredCommand(SignalDTO $signal, string $message): void
    {
        $data = $signal->data;
        $local = $signal->signalSource instanceof LocalRequestSource ? $signal->signalSource : null;
        if ($data instanceof HttpRequestDTO) {
            $this->refuseParkedHttpRequest($data, self::AGENT_UNREACHABLE_REASON, $local);

            return;
        }

        if (!$data instanceof CommandRequestDTO || $data->correlationId === '') {
            return;
        }

        $this->queueCommandRefusal($data->correlationId, $data->command, $message, $local, $signal->meta[SignalDTO::COMMAND_ATTEMPT_ID] ?? null);
    }

    /**
     * @param string $id Original command correlation
     * @param string $command Command the caller is waiting on
     * @param string $message Refusal format taking the command name
     * @param LocalRequestSource|PeerCommandRefusalSource|null $source Return address of the parked request or peer send
     * @param ?string $attemptId Master-issued parking identity for this continuation
     * @throws InvalidArgumentException When the reply signal cannot be named
     */
    private function queueCommandRefusal(string $id, string $command, string $message, LocalRequestSource|PeerCommandRefusalSource|null $source,
        ?string $attemptId): void
    {
        Logger::warning("Command '{$command}' refused: " . self::AGENT_UNREACHABLE_REASON);
        if ($attemptId === null && $source instanceof PeerCommandRefusalSource && $source->remoteOrigin !== null) {
            $this->commandReplyOrigins->note($id, $source->remoteOrigin, microtime(true));
        }
        Hilos::$sr->queueSignal(
            signalSource: $source ?? new SignalSource(SignalSource::DAEMON),
            signalType: new SignalType(SignalTypeConstants::COMMAND_REPLY),
            signalName: new SignalName($id),
            signalData: CommandReplyDTO::error($id, sprintf($message, $command))->forAttempt($attemptId),
        );
    }

    /**
     * Answers a parked HTTP request the master could not hand to its agent with 503.
     *
     * The HTTP half of the two command refusals above, and called from inside them, so every place
     * a command is refused for want of its agent refuses a parked request as well - and a place
     * added later does not have to remember HTTP. A browser has no reason to read, only a status,
     * so the reason goes to the log alone. A request with no correlation id is left alone, as a
     * command is: nothing is held for it.
     *
     * @param HttpRequestDTO $request Request that will not reach its agent
     * @param string $reason Why, for the log line
     * @param ?LocalRequestSource $local Return address captured when the connection parked
     * @throws InvalidArgumentException When the reply signal cannot be named
     */
    private function refuseParkedHttpRequest(HttpRequestDTO $request, string $reason, ?LocalRequestSource $local): void
    {
        if ($request->correlationId === '') {
            return;
        }

        $this->queueHttpRefusal(
            HttpReplyDTO::refusal($request, HttpConstants::HTTP_SERVICE_UNAVAILABLE),
            "{$request->method} {$request->path}",
            $reason,
            $local,
        );
    }

    /**
     * @param HttpReplyDTO $reply Ordinary 503 addressed to the parked connection
     * @param string $address Request method and path for the journal
     * @param string $reason Why the request was refused
     * @param ?LocalRequestSource $local Return address captured when the connection parked
     * @throws InvalidArgumentException When the reply signal cannot be named
     */
    private function queueHttpRefusal(HttpReplyDTO $reply, string $address, string $reason, ?LocalRequestSource $local): void
    {
        Logger::warning("HTTP {$address} refused: {$reason}");
        Hilos::$sr->queueSignal(
            signalSource: $local ?? new SignalSource(SignalSource::DAEMON),
            signalType: new SignalType(SignalTypeConstants::HTTP_REPLY),
            signalName: new SignalName($reply->correlationId),
            signalData: $reply,
        );
    }

    /**
     * Fans one signal forwarded from another node out to the browsers this node holds.
     *
     * Implements {@see ClientSignalSink}. Nothing arrived resolved, because nothing could be:
     * who receives a fan-out is answered by a subscription registry that only ever knew this
     * node's own browsers. So the resolving happens here, through the router's local-only
     * entry point, and the writing goes through the very helpers a locally raised fan-out uses
     * — which is what makes a forwarded frame indistinguishable from a local one at the socket.
     *
     * @param string $originNodeId Id of the node the fan-out started on (trace only)
     * @param SignalDTO $signal Signal to expand against this node's subscriptions
     * @throws Throwable When the existing peer delivery guard must contain a failed local portion
     */
    public function deliverFanoutToClients(string $originNodeId, SignalDTO $signal): void
    {
        Hilos::$cluster?->clientConnections()?->noteFanoutDelivery();
        Hilos::$cluster?->clientConnections()?->noteTestDelivery($signal->signalName);

        $webSocketServer = $this->findWebSocketServer();
        if ($webSocketServer === null) {
            Logger::warning(
                "Forwarded client fanout from node '{$originNodeId}' dropped:"
                . " this node serves no browser connections",
            );
            return;
        }
        $this->signalDispatcher()->queueClientFanout($originNodeId, $signal, $webSocketServer);
        $this->signalDispatcher?->markReady();
    }

    /**
     * Closes only the sibling sockets this master holds on another master's request.
     *
     * @param string $originNodeId Id of the master that spent the rotation ticket
     * @param list<string> $acceptKeys Sibling keys to close when held here
     */
    public function dropConnectionsForNode(string $originNodeId, array $acceptKeys): void
    {
        $closed = 0;
        foreach ($acceptKeys as $acceptKey) {
            try {
                if ($this->dropWebSocketConnection($acceptKey)) {
                    $closed++;
                }
            } catch (SocketException | HilosException $exception) {
                Logger::error('Session rotation could not drop a connection', [
                    'error' => $exception->getMessage(),
                    'origin' => $originNodeId,
                ]);
            }
        }

        if ($closed > 0) {
            Logger::info(sprintf(
                'Dropped %d connection(s) of a rotated session at the request of node %s',
                $closed,
                $originNodeId,
            ));
        }
    }

    /**
     * Delivers a remote page access re-decision to this node's workers.
     *
     * The announcement rides the same effect queue as incoming RT and DB facts, so the
     * worker links see it after everything the same peer sent before it. Nothing is
     * rebroadcast.
     *
     * @param string $originNodeId Id of the announcing node
     * @param SignalDTO $signal By-user or by-connection announcement
     */
    public function deliverPageAccessReassess(string $originNodeId, SignalDTO $signal): void
    {
        if ($this->signalDispatcher?->isAttached() ?? false) {
            $owner = WeakReference::create($this);
            $this->queueSignalEffectInDispatch(static function (SignalDispatch $dispatch) use ($owner, $originNodeId, $signal): Generator {
                $owner->get()?->deliverPageAccessReassessInDispatch($dispatch, $originNodeId, $signal);
                yield;
            }, null, peerApplyContext: "page access re-decision from node '{$originNodeId}'");
            return;
        }
        $this->deliverPageAccessReassessInDispatch($this->directSignalDispatch($signal), $originNodeId, $signal);
    }

    /**
     * @param SignalDispatch $dispatch Original root delivery lifetime
     * @param string $originNodeId Id of the announcing node
     * @param SignalDTO $signal By-user or by-connection announcement
     */
    private function deliverPageAccessReassessInDispatch(SignalDispatch $dispatch, string $originNodeId, SignalDTO $signal): void
    {
        $workerServer = $this->findWorkerServer();
        if ($workerServer === null) {
            return;
        }

        $type = $signal->signalType->getType();
        $data = $signal->data;
        if ($type === SignalTypeConstants::PAGE_ACCESS_REASSESS_USER && $data instanceof PageAccessReassessUserSignalData) {
            $this->writeFrameToWorkers($workerServer, new WorkerPageAccessReassessMessageDTO($data->userId));
            return;
        }
        if ($type === SignalTypeConstants::PAGE_ACCESS_REASSESS_CONNECTIONS
            && $data instanceof PageAccessReassessConnectionsSignalData
        ) {
            $this->writeFrameToWorkers($workerServer, new WorkerPageAccessReassessConnectionsMessageDTO($data->acceptKeys));
            return;
        }

        Logger::warning(sprintf(
            "Dropping peer page access re-decision from node '%s': carried '%s' with %s"
            . ' - only a by-user or by-connection announcement is fanned out',
            $originNodeId,
            $type,
            get_class($data),
        ));
    }

    /**
     * Drops every group membership of connections whose person changed on another node (HIL-1284).
     *
     * Applied on arrival, to this master's registry and to every worker of the node: none of them
     * sent the frame, so none can have joined again since. Not queued and not forwarded - the
     * announcing node broadcast it to every node itself.
     *
     * @param string $originNodeId Id of the announcing node
     * @param list<string> $acceptKeys Connections leaving every group
     */
    public function deliverGroupLeaveAll(string $originNodeId, array $acceptKeys): void
    {
        foreach ($acceptKeys as $acceptKey) {
            Hilos::$sr->unsubscribeFromAllGroups($acceptKey);
        }

        $workerServer = $this->findWorkerServer();
        if ($workerServer === null) {
            return;
        }

        $this->writeFrameToWorkers($workerServer, new WorkerGroupLeaveAllDTO(new GroupLeaveAllSignalData($acceptKeys)));
    }

    /**
     * Re-reads every DB-backed collection of the daemon after the database was replaced (HIL-479).
     *
     * The failure is contained here and nowhere else. {@see DbSyncApplicator::applyReHydrate()}
     * stays throwing because the agent that announced the swap is about to read the new database
     * and has to learn that it could not; the daemon has nothing to do with that answer and no
     * error path to put it in - an exception raised here would leave {@see dispatchSignals()} and
     * end the run loop, killing the master in the minute after a restore. That is also why the
     * sibling arms of the same match look safe: {@see DbSyncApplicator::applyCleared()} already
     * contains its own re-read.
     *
     * Contained is not the same as unreported (HIL-436): the outcome is the daemon's own answer to
     * the barrier it just opened, so a master that could not re-read keeps the node closed instead
     * of quietly counting itself as ready.
     *
     * The master's analytics collector forgets the replaced database before anything else and
     * whatever the re-read's outcome (HIL-910). A follower node gets here too, from the same signal
     * queued off the mesh.
     */
    private function applyReHydrateContained(): void
    {
        CustomTriggerWriteColumnSource::invalidate();
        Hilos::$ac?->forgetReplacedDatabase();

        $round = $this->agentManagerDaemon->currentReHydrateRound();

        try {
            DbSyncApplicator::applyReHydrate();
            $this->agentManagerDaemon->ackReHydrateParticipant(
                $round,
                ReHydrateRound::daemonParticipant(),
                true,
                null,
            );
        } catch (HilosException | LogicException $e) {
            Logger::error('DB re-hydrate apply could not re-read the database', ['error' => $e->getMessage()]);
            $this->agentManagerDaemon->ackReHydrateParticipant(
                $round,
                ReHydrateRound::daemonParticipant(),
                false,
                $e->getMessage(),
            );
        }
    }

    /**
     * Captures original transport and registration cohorts. The walk publishes the registration
     * announcement before returning control to the loop or exposing the cohort to new arrivals.
     *
     * @param WorkerServer $workers Exact worker server
     * @param ?PeerServer $peers Exact peer server, absent off-cluster or during local protected-mode catch-up
     * @param DbReHydrateSignalData $announcement Existing initiator and remote round address
     * @param Closure(): void $apply Existing contained local apply or project signal hook
     * @param ?Closure(ReHydrateVerdict): void $onComplete Existing local protected-mode continuation
     * @return Generator<int, void> Finite participant preparation and physical delivery
     */
    private function reHydrateDelivery(WorkerServer $workers, ?PeerServer $peers, DbReHydrateSignalData $announcement,
        Closure $apply, ?Closure $onComplete = null): Generator
    {
        $replySession = $peers?->reHydrateReplySession($announcement);
        $replyRound = $announcement->replyToRound;
        if ($replySession !== null && $replyRound !== null) {
            $onComplete = static function (ReHydrateVerdict $verdict) use ($peers, $replySession, $replyRound): void {
                $peers->sendDbReHydrated($replySession->nodeId, $replyRound, $verdict->complete, $verdict->problems, $replySession);
            };
        }
        return $this->walkReHydrateDelivery($workers, $workers->getClients(), $workers->registrationSnapshot(), $workers->workerLaunchSnapshot(),
            $peers, $peers?->activeLinkSnapshot() ?? [], $announcement, $apply, $onComplete);
    }

    /**
     * @param WorkerServer $workers Original worker owner
     * @param array<int, ClientInterface> $clients Original worker connection slots
     * @param array<int, int> $registered Original registered indexes by connection identity
     * @param ?int $lastLaunch Last child launched when the cohorts were captured
     * @param ?PeerServer $peers Original peer owner
     * @param array<string, PeerLink> $links Original authenticated routes identifying the selected sessions
     * @param DbReHydrateSignalData $announcement Existing return address
     * @param Closure(): void $apply Existing local apply, once after announcements
     * @param ?Closure(ReHydrateVerdict): void $onComplete Local catch-up or a reply bound to the peer session
     * @return Generator<int, void> One captured participant or physical target per step
     */
    private function walkReHydrateDelivery(WorkerServer $workers, array $clients, array $registered, ?int $lastLaunch,
        ?PeerServer $peers, array $links, DbReHydrateSignalData $announcement, Closure $apply, ?Closure $onComplete): Generator
    {
        $abandonedRound = $this->agentManagerDaemon->currentReHydrateRound();
        $superseded = $this->agentManagerDaemon->supersedeReHydrateRound();
        $supersededContinuation = $this->reHydrateContinuationRound === $abandonedRound ? $this->reHydrateContinuation : null;
        $this->reHydrateContinuation = null;
        $this->reHydrateContinuationRound = null;
        $round = $this->agentManagerDaemon->beginReHydrateDispatch($announcement->agentId,
            $announcement->replyToNodeId, $announcement->replyToRound,
            hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND + $this->reHydrateTimeoutSeconds());
        $this->reHydrateContinuation = $onComplete;
        $this->reHydrateContinuationRound = $onComplete === null ? null : $round;
        try {
            $workerFrame = (new WorkerDbReHydrateMessageDTO($announcement->agentId, $round))->toJson();
            $workers->rememberDbReHydrate(
                $round, $workerFrame, array_key_last($clients), $lastLaunch,
                localCatchUp: $onComplete !== null && $announcement->replyToNodeId === null,
            );
            if ($superseded !== null) {
                Logger::warning('DB re-hydrate round superseded by a newer announcement', [
                    'superseded' => $abandonedRound,
                    'opened' => $round,
                    'refused' => $superseded->agentId ?? $superseded->replyToNodeId,
                ]);
                $this->deliverReHydrateVerdict($superseded, $supersededContinuation);
            }
            unset($superseded, $supersededContinuation);
            yield;
            foreach ($clients as $slot => $client) {
                if ($this->agentManagerDaemon->currentReHydrateRound() !== $round) {
                    return;
                }
                if ($client instanceof WorkerClient && $client->canReceiveDbReHydrate() && $workers->isCurrentClient($slot, $client)
                    && isset($registered[spl_object_id($client)])
                    && $client->getWorkerIndex() === $registered[spl_object_id($client)]) {
                    $this->agentManagerDaemon->includeReHydrateParticipant($round,
                        ReHydrateRound::workerParticipant($registered[spl_object_id($client)]), $client);
                }
                yield;
            }
            $announcedHere = $announcement->replyToNodeId === null;
            if ($announcedHere && $peers !== null) {
                foreach ($links as $nodeId => $link) {
                    if ($this->agentManagerDaemon->currentReHydrateRound() !== $round) {
                        return;
                    }
                    $peer = $link->nodeSession();
                    if ($peer !== null) {
                        $this->agentManagerDaemon->includeReHydrateParticipant($round, ReHydrateRound::nodeParticipant($nodeId), $peer);
                        $reason = $peer->session->endReason();
                        if ($reason !== null) {
                            $this->agentManagerDaemon->endReHydratePeerSession($peer, $reason);
                        }
                    }
                    yield;
                }
                $peerFrameDto = null;
                $peerFrame = null;
                foreach ($links as $link) {
                    if ($this->agentManagerDaemon->currentReHydrateRound() !== $round) {
                        return;
                    }
                    $peer = $link->nodeSession();
                    if ($peer !== null && $this->agentManagerDaemon->expectsReHydratePeer($peer)) {
                        $route = $peers->activeReHydrateLink($peer);
                        $refused = true;
                        if ($route !== null) {
                            $peerFrameDto ??= new PeerDbReHydrateDTO($round);
                            $peerFrame ??= $peerFrameDto->toJson();
                            $route->sendPackedFrame($peerFrameDto, $peerFrame, $refused);
                        }
                        if ($this->agentManagerDaemon->currentReHydrateRound() === $round) {
                            $this->agentManagerDaemon->noteReHydratePeerDelivery(
                                $peer, $refused ? 'database replacement announcement could not be sent' : null,
                            );
                        }
                    }
                    yield;
                }
            }
            foreach ($clients as $slot => $client) {
                if ($this->agentManagerDaemon->currentReHydrateRound() !== $round) {
                    return;
                }
                $originalIndex = $registered[spl_object_id($client)] ?? null;
                if ($client instanceof WorkerClient && $workers->isCurrentClient($slot, $client)
                    && ($originalIndex === null || ($client->canReceiveDbReHydrate() && $client->getWorkerIndex() === $originalIndex))) {
                    $client->sendDbReHydrate($round, $workerFrame, registration: $originalIndex === null);
                } elseif ($client instanceof WorkerClient && $originalIndex !== null) {
                    $this->agentManagerDaemon->dropReHydrateParticipant(ReHydrateRound::workerParticipant($originalIndex), $client);
                }
                yield;
            }
            if ($this->agentManagerDaemon->currentReHydrateRound() === $round) {
                $apply();
            }
        } finally {
            $this->agentManagerDaemon->completeReHydrateDispatch($round);
        }
    }

    /** Binds post-start and frozen-node rounds independently of the startup readiness gate. */
    private function attachReHydrateEventLoop(): void
    {
        $this->detachReHydrateEventLoop();
        $generation = $this->reHydrateBindingGeneration;
        $owner = WeakReference::create($this);
        $this->reHydrateWake = static function () use ($owner, $generation): void {
            $daemon = $owner->get();
            if ($daemon === null || $daemon->reHydrateBindingGeneration !== $generation) {
                return;
            }
            $daemon->reHydrateRoundReady = true;
            $daemon->reHydrateWork?->markReady();
        };
        $this->reHydrateWork = $this->eventLoop->createReadyWork(static function (): void {
            // Verdict delivery belongs to the guarded phase after announcements.
        });
        $this->reHydrateTimer = $this->eventLoop->createTimer($this->reHydrateWake);
        $this->reHydrateOwner = $this->agentManagerDaemon;
        $this->reHydrateOwner->setReHydrateWake($this->reHydrateWake);
    }

    /** Closes old native and queued callbacks; the live round, deadline and continuation stay owned. */
    private function detachReHydrateEventLoop(): void
    {
        ++$this->reHydrateBindingGeneration;
        if ($this->reHydrateWake !== null) {
            $this->reHydrateOwner?->removeReHydrateWake($this->reHydrateWake);
        }
        $this->reHydrateOwner = null;
        $this->reHydrateWake = null;
        $this->reHydrateTimer?->close();
        $this->reHydrateTimer = null;
        $this->reHydrateWork?->close();
        $this->reHydrateWork = null;
        $this->reHydrateTimerRound = 0;
        $this->reHydrateRoundReady = false;
    }

    /**
     * Consumes only a real round fact or deadline. An incomplete dispatch holds verdicts even
     * after expiry; its existing finite continuation supplies the completion wake. A past
     * deadline is never rearmed while waiting for that completion.
     *
     * @param ?float $now Explicit monotonic observation, absent for the process clock
     * @throws EventLoopException When the original round deadline cannot be armed or canceled
     */
    private function dispatchReHydrateRound(?float $now = null): void
    {
        if (!$this->reHydrateRoundReady) {
            return;
        }
        $now ??= hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
        $round = $this->agentManagerDaemon->currentReHydrateRound();
        if ($this->reHydrateTimerRound !== $round) {
            $this->reHydrateTimer?->armAt(null);
            $this->reHydrateTimerRound = $round;
        }
        $verdict = $this->agentManagerDaemon->pollReHydrateVerdict($now);
        $this->reHydrateRoundReady = false;
        $this->reHydrateWork?->cancel();
        $deadline = $this->agentManagerDaemon->reHydrateDeadline();
        $this->reHydrateTimer?->armAt($deadline !== null && $deadline > $now ? $deadline : null);
        if ($verdict !== null) {
            $continuation = $this->reHydrateContinuationRound === $round ? $this->reHydrateContinuation : null;
            if ($this->reHydrateContinuationRound === $round) {
                $this->reHydrateContinuation = null;
                $this->reHydrateContinuationRound = null;
            }
            $this->deliverReHydrateVerdict($verdict, $continuation);
        }
    }

    /**
     * Routes one settled re-hydrate verdict to whoever is waiting for it.
     *
     * Split out of {@see dispatchReHydrateRound()} so the round abandoned by a newer announcement
     * leaves by the very same road an ordinary one does (HIL-694) - to the agent on the node that
     * announced the swap, back over the mesh on a node that was told about it. Two roads would be
     * two places to get the addressing wrong, and the abandoned round is the one whose initiator
     * has nothing else left to end its wait.
     *
     * @param ReHydrateVerdict $verdict Settled verdict and the one address waiting for it
     * @param ?Closure(ReHydrateVerdict): void $onComplete Local catch-up or a reply bound to the peer session
     */
    private function deliverReHydrateVerdict(ReHydrateVerdict $verdict, ?Closure $onComplete = null): void
    {
        if (!$verdict->complete) {
            Logger::error(
                'DB re-hydrate barrier did not close',
                ['problems' => implode('; ', $verdict->problems)],
            );
        }
        if ($onComplete !== null) {
            $onComplete($verdict);
            return;
        }

        // Both halves of the mesh address or neither: a verdict that names the node but not the
        // round has no question to answer, and falling through reports it where a lost verdict is
        // already reported rather than sending an answer nobody asked for.
        $replyToRound = $verdict->replyToRound;
        if ($verdict->replyToNodeId !== null && $replyToRound !== null) {
            $this->findPeerServer()?->sendDbReHydrated(
                $verdict->replyToNodeId,
                $replyToRound,
                $verdict->complete,
                $verdict->problems,
            );

            return;
        }

        $this->findWorkerServer()?->deliverDbReHydrateComplete(
            new DbReHydrateCompleteDTO($verdict->agentId, $verdict->complete, $verdict->problems),
        );
    }

    /**
     * Writes the one line a caller of the master facade ever gets about a failed delivery.
     *
     * The facade returns void on purpose, so this line is the whole report: it names the
     * signal, who it was for, and why it did not arrive. The level drops to info while the
     * node is leaving, because workers and links disappearing during shutdown is the design
     * and not a fault - the same distinction {@see dispatchSignals()} already draws.
     *
     * @param string $signalName Signal name the caller addressed
     * @param string $addressee Addressee, already spelled the way the line names it
     * @param string $reason Why the signal did not arrive
     * @param SignalDelivery $delivery Delivery class declared by the master producer
     */
    private function reportMasterSignalDropped(
        string $signalName, string $addressee, string $reason, SignalDelivery $delivery = SignalDelivery::Confirmed,
    ): void {
        if (in_array($signalName, [
            HilosSignalConstants::DAEMON_MASTER_PROCESS_ROSTER,
            HilosSignalConstants::DAEMON_MASTER_CRON,
            HilosSignalConstants::DAEMON_MASTER_STANDING,
            HilosSignalConstants::DAEMON_MASTER_HTTP,
            HilosSignalConstants::DAEMON_MASTER_MEASUREMENTS,
        ], true)) {
            if ($reason === ($this->masterFrameDeliveryProblems[$signalName] ?? null)) {
                return;
            }
            $this->masterFrameDeliveryProblems[$signalName] = $reason;
        }
        $line = "Master signal '{$signalName}' to {$addressee} dropped: {$reason}";

        $delivery->logDrop($line, $this->shouldExit ? Logger::info(...) : Logger::error(...));
    }

    /**
     * @return ?PeerServer Registered peer server, or null when cluster mode is off
     */
    private function findPeerServer(): ?PeerServer
    {
        return array_find($this->servers, fn($server) => $server instanceof PeerServer);
    }

    /**
     * @return ?WebSocketServer Registered WebSocket server, or null when this daemon serves no browsers
     */
    private function findWebSocketServer(): ?WebSocketServer
    {
        return array_find($this->servers, fn($server) => $server instanceof WebSocketServer);
    }

    /**
     * @return ?HttpServer Registered HTTP server, or null when this daemon serves no HTTP
     */
    private function findHttpServer(): ?HttpServer
    {
        return array_find($this->servers, fn($server) => $server instanceof HttpServer);
    }

    /** @return ?CommandServer Registered command server, or null when this daemon serves no commands */
    private function findCommandServer(): ?CommandServer
    {
        return array_find($this->servers, fn($server) => $server instanceof CommandServer);
    }

    /** Same-source reattachment preserves the last attempted input basis without installing a native handle. */
    private function attachConnectionChangesEventLoop(): void
    {
        $this->connectionChangesAttached = true;
        $this->reconcileConnectionChangesSources();
    }

    /** Terminal cleanup disables reconciliation; weak consumed origins may remain without retaining the old graph. */
    private function detachConnectionChangesEventLoop(): void
    {
        $this->connectionChangesAttached = false;
        $this->connectionChangesDue = false;
    }

    /**
     * Pre-wait and post-phase checks use only exact weak identities and scalar local revisions.
     * Missing mesh/index is dormant. Shutdown keeps observing actual removals until final detach:
     * closing the listener alone does not close any browser.
     */
    private function reconcileConnectionChangesSources(): void
    {
        if (!$this->connectionChangesAttached) {
            return;
        }
        $cluster = Hilos::$cluster;
        $index = $cluster?->clientConnections();
        $mesh = $this->findPeerServer();
        $server = $this->findWebSocketServer();
        $this->connectionChangesDue = $index !== null && $mesh !== null
            && (!$this->connectionChangesBasisKnown
                || $this->reportFrameSourceChanged($this->connectionChangesCluster, $cluster)
                || $this->reportFrameSourceChanged($this->connectionChangesIndex, $index)
                || $this->reportFrameSourceChanged($this->connectionChangesMesh, $mesh)
                || $this->reportFrameSourceChanged($this->connectionChangesServer, $server)
                || $this->connectionChangesSocketRevision !== $server?->localConnectionRevision()
                || $this->connectionChangesAttachmentRevision !== $index->localAttachmentRevision());
    }

    /**
     * Driver wait eligibility after reconciliation, including synchronous late mutations
     * after the last effect/native ticket. Existing sockets and dormant dirty sources are not work.
     *
     * @return bool Whether an eligible local input change owes one guarded diff
     */
    private function hasRunnableConnectionChanges(): bool
    {
        return $this->connectionChangesAttached && $this->connectionChangesDue;
    }

    /** Captures the attempted basis before extensions can mutate it; the original diff owns announcement advancement. */
    /**
     * @throws ClusterException When the change cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function dispatchConnectionChanges(): void
    {
        $this->reconcileConnectionChangesSources();
        if (!$this->hasRunnableConnectionChanges()) {
            return;
        }
        $cluster = Hilos::$cluster;
        $index = $cluster->clientConnections();
        $mesh = $this->findPeerServer();
        $server = $this->findWebSocketServer();
        $this->connectionChangesBasisKnown = true;
        $this->connectionChangesCluster = WeakReference::create($cluster);
        $this->connectionChangesIndex = WeakReference::create($index);
        $this->connectionChangesMesh = WeakReference::create($mesh);
        $this->connectionChangesServer = $server === null ? null : WeakReference::create($server);
        $this->connectionChangesSocketRevision = $server?->localConnectionRevision();
        $this->connectionChangesAttachmentRevision = $index->localAttachmentRevision();
        $this->connectionChangesDue = false;
        try {
            $this->announceConnectionChanges($mesh);
        } finally {
            $this->reconcileConnectionChangesSources();
        }
    }

    /**
     * Announces what changed in this node's browser connections since it last spoke (HIL-668).
     *
     * One diff after central keyed-roster or test-attachment changes, rather than sends on open
     * and close. All mutations before this phase join the same current set, so even a reconnect
     * storm produces one batch. The main-loop guard returns before this entry on unrelated I/O.
     *
     * Silent off-cluster and while nothing changed. An announcement advances the topic
     * even if it has no peer sessions yet.
     *
     * Protected rather than private so that what this node tells the mesh can be observed from a
     * subclass, the same way {@see broadcastRtSyncToPeers()} is.
     *
     * @param ?ClientMesh $mesh Peer server of this node, or null off-cluster
     * @throws ClusterException When the change cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    protected function announceConnectionChanges(?ClientMesh $mesh): void
    {
        $connections = Hilos::$cluster?->clientConnections();
        if ($mesh === null || $connections === null) {
            return;
        }

        $delta = $connections->diffLocal($this->connectedAcceptKeys());
        if ($delta['opened'] === [] && $delta['closed'] === []) {
            return;
        }

        $mesh->broadcastConnectionsDelta($delta['opened'], $delta['closed']);
    }

    /**
     * Broadcasts sibling keys this master could not find to every other master.
     *
     * @param ?ClientMesh $mesh Peer server of this node, or null off-cluster
     * @param list<string> $acceptKeys Sibling keys not held here
     */
    protected function dropConnectionsOnPeers(?ClientMesh $mesh, array $acceptKeys): void
    {
        if ($mesh === null || $acceptKeys === []) {
            return;
        }

        $mesh->broadcastConnectionDrop($acceptKeys);
    }

    /**
     * Broadcasts a valid local page access re-decision to every other node.
     *
     * @param ?ClientMesh $mesh Peer server of this node, or null off-cluster
     * @param SignalDTO $signal By-user or by-connection announcement
     */
    protected function announcePageAccessReassessToPeers(?ClientMesh $mesh, SignalDTO $signal): void
    {
        $mesh?->broadcastPageAccessReassess($signal);
    }

    /**
     * Broadcasts a group leave-all to every other node, slaves included (HIL-1284).
     *
     * @param ?ClientMesh $mesh Peer server of this node, or null off-cluster
     * @param list<string> $acceptKeys Connections leaving every group
     */
    protected function announceGroupLeaveAllToPeers(?ClientMesh $mesh, array $acceptKeys): void
    {
        $mesh?->broadcastGroupLeaveAll($acceptKeys);
    }

    /**
     * Lists the accept keys of the browser connections this node holds right now.
     *
     * A socket that has not finished its handshake carries no accept key yet and is left out:
     * it has no address to be reached at, so announcing it would index a connection nothing
     * can address. It is picked up by the next diff, one tick after it is addressable.
     *
     * @return list<string> Accept keys of the connected clients
     */
    private function connectedAcceptKeys(): array
    {
        $webSocketServer = $this->findWebSocketServer();
        if ($webSocketServer === null) {
            return [];
        }

        $acceptKeys = [];
        foreach ($webSocketServer->getClients() as $client) {
            if ($client instanceof WebSocketClient && $client->acceptKey !== '') {
                $acceptKeys[] = $client->acceptKey;
            }
        }

        return $acceptKeys;
    }

    /**
     * How long the barrier waits before writing off whoever is still silent.
     *
     * The env read is contained here for the same reason the re-read above is: this runs inside
     * the daemon loop, and an exception escaping it would end the run loop - killing the master in
     * the minute after a restore, which is the worst possible moment. A misconfigured timeout
     * degrades to the catalog's own default instead.
     *
     * @return float Seconds to wait for the barrier
     */
    private function reHydrateTimeoutSeconds(): float
    {
        try {
            return (float)Hilos::$env[EnvConstants::HILOS_DB_REHYDRATE_TIMEOUT]->int();
        } catch (EnvException $e) {
            Logger::error('DB re-hydrate timeout is unreadable', ['error' => $e->getMessage()]);

            return self::DB_REHYDRATE_TIMEOUT_FALLBACK_SECONDS;
        }
    }

    /**
     * @template T of SignalDataInterface
     *
     * @param class-string<T> $expectedClass
     * @return T
     */
    private static function syncSignalData(SignalDataInterface $data, string $expectedClass): SignalDataInterface
    {
        if ($data instanceof $expectedClass) {
            return $data;
        }

        return $expectedClass::fromArray($data->toArray());
    }

    /**
     * Inject envelope-level metadata (outcome, time) from an
     * {@see WebSocketEnvelopeAware} DTO into the
     * outgoing WebSocket frame array.
     *
     * Order of keys is preserved: type first, then data, then optional
     * metadata. Consumers rely on this for log readability.
     *
     * @param array<string, mixed> $message Frame array (mutated in place)
     * @param SignalDataInterface $inner Inner signal data
     */
    private function mergeEnvelopeMetadata(array &$message, SignalDataInterface $inner): void
    {
        if (!$inner instanceof WebSocketEnvelopeAware) {
            return;
        }
        $outcome = $inner->getEnvelopeOutcome();
        if ($outcome !== null) {
            $message['outcome'] = $outcome;
        }
        $requestId = $inner->getEnvelopeRequestId();
        if ($requestId !== null) {
            $message[SignalPayloadConstants::FIELD_REQUEST_ID] = $requestId;
        }
        $time = $inner->getEnvelopeTime();
        if ($time !== null) {
            $message['time'] = $time;
        }
    }

    /**
     * Send a signal to one WebSocket client by accept key.
     *
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param WebSocketServer $server WebSocket server
     * @param SignalDTO $signal Signal DTO
     * @param string $acceptKey Accept key
     * @throws InvalidFormatException When a matching completion reads an invalid delivery window
     * @throws EventLoopException When the completion still holds its token after the socket timer refusal
     */
    private function sendSignalToWebSocketClient(SignalDispatch $dispatch, WebSocketServer $server, SignalDTO $signal, string $acceptKey): void
    {
        if ($signal->signalName->getName() === SignalConstants::DELIVERY_COMPLETE) {
            $targeting = $signal->data;
            if ($signal->signalType->getType() === SignalTypeConstants::WS_USER
                && $targeting instanceof WebSocketSignalData && $targeting->data instanceof DeliveryCompleteSignalData
                && $targeting->targetAcceptKey === $acceptKey
            ) {
                $walk = $this->clientLookup($dispatch, $server, $acceptKey);
                foreach ($walk as $_) {
                }
                $client = $walk->getReturn()?->getClient();
                if ($signal->signalSource instanceof PendingPageRefusalSource && !$signal->signalSource->isCurrent()) {
                    return;
                }
                if ($client !== null) {
                    $this->completeSocketPageDelivery($client, $targeting->data);
                }
                $this->acceptPageDeliveryControl($dispatch, $signal, localSocketSettled: true);
            }
            return;
        }

        $deliveryId = $signal->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID] ?? null;
        $target = $signal->data;
        if (is_string($deliveryId) && $signal->signalType->getType() === SignalTypeConstants::WS_USER
            && $signal->signalName->getName() === SignalConstants::PAGE_RESUBSCRIBE
            && $target instanceof WebSocketSignalData && $target->targetAcceptKey === $acceptKey
            && $target->data instanceof PageResubscribeSignalData) {
            $client = $this->deliveryClient($dispatch, $acceptKey);
            if ($client !== null) {
                try {
                    $this->acceptTerminalPageRecovery($dispatch, $client, $target->data->page, $target->data->params, $deliveryId);
                } catch (Throwable $failure) {
                    Logger::error('Exact page recovery failed with ' . $failure::class);
                }
            }
            return;
        }
        if ($this->isStalePageRecovery($dispatch, $signal)) {
            return;
        }
        $page = $signal->meta[WebSocketPageSubscribeSignalDTO::PAGE] ?? null;
        if (is_string($deliveryId)) {
            $client = $this->deliveryClient($dispatch, $acceptKey);
            $identity = PageHandoffIdentity::fromMeta($signal->meta);
            if (!is_string($page) || $client?->isCurrentPageSubscription($page, $deliveryId) !== true) {
                return;
            }
            if ($signal->signalSource->getSource() === SignalSource::DAEMON && $target instanceof WebSocketSignalData
                && $target->data instanceof PageSubscriptionErrorSignalData && $target->data->errorCode === self::SUBSCRIPTION_NODE_UNREACHABLE_CODE
                && !$client->isDeliveryPending($page, $deliveryId)) {
                return;
            }
            if ($client->isPageHandoffDue($deliveryId)) {
                $client->expireDuePageHandoff();
                return;
            }
            if (!$client->hasCurrentPageDeliveryIdentity($identity)) {
                $client->notePageDeliveryIdentityLost();
                return;
            }
            if ($identity !== null) {
                $client->bindPageDeliveryIdentity($deliveryId, $identity);
            }
        }
        $this->acceptPageDeliveryControl($dispatch, $signal);
        $message = $this->prepareSignalFrame($signal);
        if ($message === null) {
            return;
        }
        $this->sendToClient($dispatch, $server, $acceptKey, $message);
    }

    /**
     * @param SignalDispatch $dispatch Refusal that just passed socket delivery
     * @param WebSocketClient $client Exact socket that admitted the error
     */
    private function releaseRefusedPageHandoff(SignalDispatch $dispatch, WebSocketClient $client): void
    {
        $signal = $dispatch->getSignal();
        $deliveryId = $signal?->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID] ?? null;
        $page = $signal?->meta[WebSocketPageSubscribeSignalDTO::PAGE] ?? null;
        if (is_string($deliveryId) && is_string($page)
            && ($signal->meta[PageHandoffIdentity::META_TERMINAL_REFUSAL] ?? null) === $deliveryId) {
            $pending = $this->pendingPageIndex()->get($client->acceptKey, $deliveryId);
            if ($pending?->handoff && $pending->page === $page) {
                $pending->awaitsRecovery = true;
                try {
                    $client->releasePageDeliveryHold($page, $deliveryId);
                } finally {
                    $this->queueSignalEffectInDispatch(function (SignalDispatch $recovery) use ($pending): Generator {
                        yield;
                        yield from $this->recoverRefusedPageHandoff($recovery, $pending);
                    }, $dispatch);
                }
            }
        }
    }

    /**
     * Captures the exact lookup roster before completion can yield to another portion.
     *
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param WebSocketServer $server Owning browser server
     * @param SignalDTO $signal Internal completion envelope
     * @param WebSocketDestination $destination Original local recipient
     * @return Generator<int, void> Bounded lookup and one matching completion
     * @throws InvalidFormatException When a matching completion reads an invalid delivery window
     * @throws EventLoopException When the completion still holds its token after the socket timer refusal
     */
    private function browserSignalDelivery(
        SignalDispatch $dispatch, WebSocketServer $server, SignalDTO $signal, WebSocketDestination $destination,
    ): Generator {
        return $this->walkBrowserCompletion($dispatch, $this->clientLookup($dispatch, $server, $destination->acceptKey), $signal, $destination);
    }

    /**
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param Generator<int, void, void, ?BrowserDeliveryTarget> $lookup Captured exact transport search
     * @param SignalDTO $signal Internal completion envelope
     * @param WebSocketDestination $destination Original local recipient
     * @return Generator<int, void> One lookup visit per step, without serializing a control frame
     * @throws InvalidFormatException When completion reads an invalid delivery window
     * @throws EventLoopException When the completion still holds its token after the socket timer refusal
     */
    private function walkBrowserCompletion(
        SignalDispatch $dispatch, Generator $lookup, SignalDTO $signal, WebSocketDestination $destination,
    ): Generator {
        yield;
        $targeting = $signal->data;
        if ($signal->signalType->getType() !== SignalTypeConstants::WS_USER
            || $signal->signalName->getName() !== SignalConstants::DELIVERY_COMPLETE
            || !$targeting instanceof WebSocketSignalData || !$targeting->data instanceof DeliveryCompleteSignalData
            || $targeting->targetAcceptKey !== $destination->acceptKey) {
            return;
        }

        $target = yield from $lookup;
        $client = $target?->getClient();
        $current = $client !== null && Hilos::$sr->isCurrentClientDestination($destination);
        if (($signal->signalSource instanceof PendingPageRefusalSource || $signal->signalSource instanceof PendingPageRecoverySource)
            && (!$current || !$signal->signalSource->isCurrent())) {
            return;
        }
        if ($current) {
            $this->completeSocketPageDelivery($client, $targeting->data);
        }
        $this->acceptPageDeliveryControl($dispatch, $signal, localSocketSettled: true);
    }

    /**
     * @param WebSocketClient $client Socket acknowledging completion
     * @param DeliveryCompleteSignalData $completion Exact original request token
     * @throws InvalidFormatException When delivery has an invalid window
     * @throws EventLoopException When the socket still holds the request after a timer refusal
     */
    private function completeSocketPageDelivery(WebSocketClient $client, DeliveryCompleteSignalData $completion): void
    {
        try {
            $client->completeDelivery($completion->page, $completion->deliveryId);
        } catch (EventLoopException $failure) {
            if ($client->isDeliveryPending($completion->page, $completion->deliveryId)) {
                throw $failure;
            }
        }
    }

    /**
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param string $acceptKey Connection accepted on this node
     * @return ?WebSocketClient Its live transport, absent for remote or closed connections
     */
    private function deliveryClient(SignalDispatch $dispatch, string $acceptKey): ?WebSocketClient
    {
        if ($dispatch->clientResolved
            && $dispatch->clientAcceptKey === $acceptKey) {
            return $dispatch->clientTarget?->getClient();
        }
        $server = $this->findWebSocketServer();
        if ($server === null) {
            return null;
        }
        $walk = $this->clientLookup($dispatch, $server, $acceptKey);
        foreach ($walk as $_) {
        }

        return $walk->getReturn()?->getClient();
    }

    /**
     * Admission and DELIVERY_COMPLETE capture the same exact indexed address before yielding.
     *
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param WebSocketServer $server Exact browser server being searched
     * @param string $acceptKey Target connection
     * @return Generator<int, void, void, ?BrowserDeliveryTarget> One constant-time lookup and retained incarnation check
     */
    private function clientLookup(SignalDispatch $dispatch, WebSocketServer $server, string $acceptKey): Generator
    {
        if ($dispatch->clientResolved
            && $dispatch->clientServer === $server
            && $dispatch->clientAcceptKey === $acceptKey) {
            return $this->knownClientLookup($dispatch->clientTarget);
        }
        return $this->knownClientLookup($server->clientTarget($acceptKey));
    }

    /**
     * @param ?BrowserDeliveryTarget $target Exact prior lookup result for this signal and server
     * @return Generator<int, void, void, ?BrowserDeliveryTarget> One O(1) lifetime recheck without another roster scan
     */
    private function knownClientLookup(?BrowserDeliveryTarget $target): Generator
    {
        yield;
        return $target?->getClient() === null ? null : $target;
    }

    /**
     * Recheck the original socket at the send boundary, after any retained delivery steps.
     * A stale stamp becomes absent so the addressed owner sends the normal action refusal.
     *
     * @param SignalDispatch $dispatch Lifetime retaining the original browser target
     * @param SignalDTO $signal Envelope about to enter a worker or peer queue
     * @param bool $fromPeer Whether another master already handed off the action
     * @return ?SignalDTO Envelope for this send, or null when the originating socket has left
     */
    private function recheckActionProofForSend(SignalDispatch $dispatch, SignalDTO $signal, bool $fromPeer): ?SignalDTO
    {
        $data = $signal->data;
        if ($fromPeer || !$data instanceof WebSocketActionSignalDTO || $data->pageSubscriptionProof === null) {
            return $signal;
        }

        $client = $dispatch->clientTarget?->getClient();
        if ($client === null) {
            return null;
        }
        if ($data->pageSubscriptionDeliveryId === null || $data->pageSubscriptionDeliveryId === $client->actionPageSubscriptionDeliveryId()) {
            return $signal;
        }

        return new SignalDTO($signal->signalSource, $signal->signalType, $signal->signalName, new WebSocketActionSignalDTO(
            acceptKey: $data->acceptKey,
            action: $data->action,
            data: $data->data,
            requestId: $data->requestId,
            clientIp: $data->clientIp,
            sessionIdentity: $data->sessionIdentity,
            pageSubscriptionProof: $data->pageSubscriptionProof,
        ), $signal->meta);
    }

    /**
     * @param ?SignalDispatch $dispatch Current delivery, absent when probing a parked request before release
     * @param SignalDTO $signal Queued or released browser request
     * @param bool $localOnly Whether this request was forwarded by a peer to this serving node
     * @return bool Whether a socket-local token was superseded before dispatch
     */
    private function isAbandonedPageDelivery(?SignalDispatch $dispatch, SignalDTO $signal, bool $localOnly = false): bool
    {
        $data = $signal->data;
        if (!$data instanceof WebSocketPageSubscribeSignalDTO && !$data instanceof WebSocketPageUpdateSubscriptionSignalDTO) {
            return false;
        }
        if ($data->deliveryId === null) {
            return false;
        }
        $client = $dispatch === null ? $this->findWebSocketServer()?->clientTarget($data->acceptKey)?->getClient()
            : $this->deliveryClient($dispatch, $data->acceptKey);

        if ($client !== null) {
            return !$client->isDeliveryPending($data->page ?? $signal->signalName->getName(), $data->deliveryId);
        }

        return $localOnly
            ? $this->pendingPageIndex()->get($data->acceptKey, $data->deliveryId) === null
            : $this->findWebSocketServer() !== null;
    }

    /**
     * Record the selected address before writing to a worker or a peer. Unknown placement is
     * deliberately absent; start parking retains the actual local agent it waits for.
     *
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param SignalDTO $signal Request being dispatched
     * @param AgentAddressedDestination $destination Selected serving address
     * @return ?PendingPageDelivery Exact attempt recorded for this send
     * @throws EventLoopException When the original socket deadline cannot be armed
     */
    private function trackPageDelivery(SignalDispatch $dispatch, SignalDTO $signal, AgentAddressedDestination $destination): ?PendingPageDelivery
    {
        $data = $signal->data;
        $identity = PageHandoffIdentity::fromMeta($signal->meta);
        $handoff = $data instanceof WebSocketPageSubscribeSignalDTO
            && $identity !== null && !isset($signal->meta[PageHandoffIdentity::META_PROOF]);
        if ((!$handoff && $signal->signalType->getType() !== SignalTypeConstants::PAGE_SUBSCRIBE
                && $signal->signalType->getType() !== SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION)
            || (!$data instanceof WebSocketPageSubscribeSignalDTO && !$data instanceof WebSocketPageUpdateSubscriptionSignalDTO)
            || $data->deliveryId === null
        ) {
            return null;
        }
        if ($signal->signalType->getType() === SignalTypeConstants::PAGE_SUBSCRIBE && $data instanceof WebSocketPageSubscribeSignalDTO
            && $this->pendingPageIndex()->get($data->acceptKey, $data->deliveryId) === null) {
            $this->cancelPendingPageDeliveries($dispatch, $data->acceptKey, cancelSocket: false);
        }
        $pending = new PendingPageDelivery(
            $data->acceptKey,
            $data->page ?? $signal->signalName->getName(),
            $data->deliveryId,
            $data->params,
            $this->agentManagerDaemon->buildAgentId($destination->agentType, $destination->agentIndex),
            $destination instanceof RemoteAgentDestination ? $destination->nodeId : null,
            handoff: $handoff,
            identity: $handoff ? $identity : null,
            pageAdmission: $destination instanceof RemoteAgentDestination || !$signal->signalSource instanceof PeerPageRequestSource
                ? null : $signal->signalSource->admission,
        );
        $this->signalDispatcher()->recordPendingPageDelivery($pending);
        if ($handoff) {
            $client = $this->deliveryClient($dispatch, $data->acceptKey);
            if ($client !== null) {
                $client->bindPageDeliveryIdentity($data->deliveryId, $identity);
                $subscription = Hilos::$sr->pageSubscription($pending->acceptKey);
                if ($subscription?->deliveryId === $pending->deliveryId && $subscription->page === $pending->page
                    && !$destination instanceof UnknownAgentDestination) {
                    $subscription->handoffServingNode = $pending->nodeId;
                }
                if ($destination instanceof RemoteAgentDestination) {
                    $owner = WeakReference::create($this);
                    $deliveryId = $pending->deliveryId;
                    $client->watchRemotePageHandoff($pending->page, $deliveryId,
                        static function (WebSocketClient $socket) use ($owner, $deliveryId): void {
                            $owner->get()?->expireUnansweredPageHandoff($socket, $deliveryId);
                        },
                    );
                }
            }
        }
        return $pending;
    }

    /**
     * @param SignalDispatch $dispatch Original addressed request
     * @param PeerServer $peer Transport that owns the selected serving generation
     * @param RemoteAgentDestination $destination Agent and node selected before the first send
     * @param SignalDTO $signal Original application request
     * @return ?PageReturnAdmission Admission owned by the originating opening
     * @throws RandomException When an admission id cannot be minted
     */
    private function capturePageReturnAdmission(
        SignalDispatch $dispatch, PeerServer $peer, RemoteAgentDestination $destination, SignalDTO $signal,
    ): ?PageReturnAdmission {
        if (!PeerSignalDTO::admitsPageCorrelation($signal) || $signal->signalSource instanceof PeerPageRequestSource) {
            return null;
        }
        $request = $signal->data;
        $page = $request->page ?? $signal->signalName->getName();
        $client = $this->deliveryClient($dispatch, $request->acceptKey);
        $opening = $client?->pageOpeningId($page);
        $registration = Hilos::$sr?->pageSubscription($request->acceptKey);
        $session = $opening === null ? null : $peer->pageDeliverySession($destination->nodeId);
        if ($registration === null || $opening === null || $session === null) {
            return null;
        }
        $agentId = $this->agentManagerDaemon->buildAgentId($destination->agentType, $destination->agentIndex);
        $original = $request->deliveryId === null ? null : $client->pageReturnAdmission($request->deliveryId);
        if ($original !== null && $original->peer->session === $session && $original->agentId === $agentId && ($original->current)()
            && $original->matchesIdentity($request->acceptKey) && self::samePageParams($original->params, $request->params)) {
            return $original;
        }
        $acceptKey = $request->acceptKey;
        $proof = $client->pageConnectionIdentity();
        $identity = $proof->handoff;
        $placement = Hilos::$cluster?->placement();
        $order = $placement?->confirmedWorkerOrder($agentId, $destination->nodeId);
        $socket = WeakReference::create($client);
        $current = static function () use (
            $acceptKey, $page, $opening, $registration, $identity, $socket, $session, $placement, $agentId, $order,
        ): bool {
            $client = $socket->get();
            $live = Hilos::$sr?->pageSubscription($acceptKey);
            return $client?->getSocket() !== null && !$client->shouldClose() && $client->isCurrentPageSubscription($page, $opening)
                && $live !== null && $registration->isSamePageReturnRegistration($live) && $live->admitsPageAnswer($acceptKey)
                && $session->session->endReason() === null
                && ($order === null || $order->equals($placement?->confirmedWorkerOrder($agentId, $session->nodeId)))
                && $client->hasCurrentPageDeliveryIdentity($identity);
        };
        $admission = new PageReturnAdmission(
            new PeerPageAdmission(RandomHelper::secureHex(PageReturnAdmission::ID_BYTES), $session),
            $page, $agentId, $request->deliveryId, $request->params, $proof, $socket, $current,
            $identity === null ? null : RtStaleness::retainFreshness(
                $identity->collectionKey, $acceptKey, $this->agentManagerDaemon->rtReplicaOriginMap(),
            ),
        );
        $client->rememberPageReturnAdmission($admission);

        return $admission;
    }

    /**
     * @param WebSocketClient $client Socket that still owns the attempt's fallback deadline
     * @param string $deliveryId Original token, even if its serving address moved
     */
    private function expireUnansweredPageHandoff(WebSocketClient $client, string $deliveryId): void
    {
        $pending = $this->pendingPageIndex()->get($client->acceptKey, $deliveryId);
        if ($pending?->handoff && !$pending->awaitsRecovery && $client->isCurrentPageSubscription($pending->page, $deliveryId)
            && $client->isDeliveryPending($pending->page, $deliveryId)) {
            try {
                $this->completeExpiredPageHandoff($client, $pending);
            } catch (Throwable $failure) {
                Logger::error('Socket page handoff expiry failed with ' . $failure::class);
                $client->markShouldClose();
            } finally {
                $this->releaseExpiredPageHandoff($pending);
            }
        }
    }

    /**
     * @param SignalDispatch $dispatch Completion's original dispatch
     * @param SignalDTO $signal Completion or an unrelated envelope
     * @return SignalDTO Envelope retaining the exact serving address until the socket or peer takes it
     */
    private function bindPageCompletionOutcome(SignalDispatch $dispatch, SignalDTO $signal): SignalDTO
    {
        $target = $signal->data;
        if ($signal->signalType->getType() !== SignalTypeConstants::WS_USER
            || $signal->signalName->getName() !== SignalConstants::DELIVERY_COMPLETE
            || !$target instanceof WebSocketSignalData || !$target->data instanceof DeliveryCompleteSignalData
            || $target->targetAcceptKey === null || $signal->signalSource instanceof PendingPageRefusalSource
            || $signal->signalSource instanceof PendingPageRecoverySource || Hilos::$cluster?->clientLocation() === null
            || $this->deliveryClient($dispatch, $target->targetAcceptKey) !== null) {
            return $signal;
        }
        $pages = $this->pendingPageIndex();
        $pending = $pages->get($target->targetAcceptKey, $target->data->deliveryId);
        $sourceId = $pending === null ? null : $pages->sourceId($pending);
        if ($sourceId === null || $pending->page !== $target->data->page) {
            return $signal;
        }
        return $this->exactPageCompletionOutcome($pages, $sourceId, $signal);
    }

    /**
     * @param PendingPageIndex $pages Original serving ledger
     * @param int $sourceId Exact attempt whose ordinary completion is owed
     * @param SignalDTO $signal Original completion phase
     * @return SignalDTO Completion with the same authority on every retry
     */
    private function exactPageCompletionOutcome(PendingPageIndex $pages, int $sourceId, SignalDTO $signal): SignalDTO
    {
        $source = new PendingPageRecoverySource($pages, $sourceId, $this->settlePendingPageDelivery(...),
            function () use ($pages, $sourceId, $signal): Generator {
                yield;
                if ($pages->candidate($sourceId) !== null) {
                    Hilos::$sr->queueSignalEnvelope($this->exactPageCompletionOutcome($pages, $sourceId, $signal));
                }
            }, fn (?Closure $resume, ?string $peer) => $this->advancePageReturnAfterWrite(null, $peer), $signal->signalSource);
        return new SignalDTO($source, $signal->signalType, $signal->signalName, $signal->data, $signal->meta);
    }

    /**
     * @param ?Closure(SignalDispatch): Generator<int, void> $cohort Remaining stop cohort after a delayed writer
     * @param ?string $peer Peer that accepted the preceding exact outcome
     */
    private function advancePageReturnAfterWrite(?Closure $cohort, ?string $peer): void
    {
        if ($cohort !== null) {
            $this->queueSignalEffectInDispatch($cohort, null, defer: true);
        }
        if ($peer !== null) {
            $this->wakePeerPageReturns($peer);
        }
    }

    /**
     * Completion forgets only its exact attempt. Local completion decides at the socket and
     * an addressed completion keeps its serving ledger until the writer takes its position.
     *
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param SignalDTO $signal Addressed internal boundary or existing page recovery control
     * @param bool $localSocketSettled Whether the local socket already decided the completion
     */
    private function acceptPageDeliveryControl(SignalDispatch $dispatch, SignalDTO $signal, bool $localSocketSettled = false): void
    {
        $target = $signal->data;
        if ($signal->signalType->getType() !== SignalTypeConstants::WS_USER
            || !$target instanceof WebSocketSignalData || $target->targetAcceptKey === null
            || (($signal->signalSource instanceof PendingPageRefusalSource || $signal->signalSource instanceof PendingPageRecoverySource)
                && !$signal->signalSource->isCurrent())) {
            return;
        }
        if ($signal->signalName->getName() === SignalConstants::DELIVERY_COMPLETE && $target->data instanceof DeliveryCompleteSignalData) {
            // A tracked refusal keeps its address until the local socket or peer admits it.
            if (!$localSocketSettled && ($signal->signalSource instanceof PendingPageRefusalSource
                || $signal->signalSource instanceof PendingPageRecoverySource
                || $this->deliveryClient($dispatch, $target->targetAcceptKey)?->isDeliveryPending(
                    $target->data->page, $target->data->deliveryId,
                ) === true)) {
                return;
            }
            $pending = $this->pendingPageIndex()->get($target->targetAcceptKey, $target->data->deliveryId);
            if ($pending?->page === $target->data->page) {
                $this->pendingPageIndex()->remove($pending->acceptKey, $pending->deliveryId);
            }
        } elseif (($signal->meta[PageHandoffIdentity::META_PROOF] ?? null) === PageHandoffIdentity::PROBE
            && $signal->signalName->getName() === SignalTypeConstants::PAGE_ACCESS_REASSESS
            && $signal->signalSource->getSource() === SignalSource::AGENT && $target->data instanceof WebSocketPageSubscribeSignalDTO
            && $target->data->acceptKey === $target->targetAcceptKey && $target->data->deliveryId !== null
            && ($signal->meta[PageHandoffIdentity::META_TERMINAL_REFUSAL] ?? null) === $target->data->deliveryId
            && $this->deliveryClient($dispatch, $target->targetAcceptKey) === null) {
            $pending = $this->pendingPageIndex()->get($target->targetAcceptKey, $target->data->deliveryId);
            if ($pending?->handoff && $pending->nodeId === null && $pending->page === $target->data->page
                && $pending->agentId === $this->agentManagerDaemon->buildAgentId($signal->signalSource->getType(), $signal->signalSource->getIndex())
                && $pending->identity == PageHandoffIdentity::fromMeta($signal->meta)
                && self::samePageParams($pending->params, $target->data->params)
                && $this->matchesPageHandoffExpirySender($pending, null, null, null, PageHandoffIdentity::workerOrder($signal->meta))) {
                $this->settleExpiredPageHandoff($pending);
            }
        } elseif ($signal->signalName->getName() === SignalConstants::PAGE_RESUBSCRIBE
            && $target->data instanceof PageResubscribeSignalData && !isset($signal->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID])
            && !$this->isStalePageRecovery($dispatch, $signal)) {
            $this->cancelPendingPageDeliveries($dispatch, $target->targetAcceptKey, $target->data->page);
        }
    }

    /**
     * The socket's admission remains current after completion removes a newer token. Check it
     * at the effect, with no yield between the verdict, exact cancellation and browser send.
     *
     * @param SignalDispatch $dispatch Original recovery lifetime
     * @param WebSocketClient $client Live socket holding the exact attempt
     * @param string $page Original request page
     * @param array<string, mixed> $params Original request params
     * @param string $deliveryId Socket token that the serving master is recovering
     * @param ?PageReturnAdmission $admission Proven return to the original opening
     * @param bool $requiresRequest Whether the frame explicitly requires its original request to be pending
     * @throws InvalidFormatException When the recovery parameters are malformed
     * @throws InvalidArgumentException When the recovery signal cannot be named
     * @throws Throwable When the exact abandoned hold fails to dispose
     */
    private function acceptTerminalPageRecovery(
        SignalDispatch $dispatch, WebSocketClient $client, string $page, array $params, string $deliveryId,
        ?PageReturnAdmission $admission = null, bool $requiresRequest = true,
    ): void {
        $request = $client->pendingPageDeliveryRequest($page, $deliveryId);
        if ($admission !== null && ($admission->page !== $page || !($admission->current)()
            || !$admission->matchesIdentity($client->acceptKey) || $client->pageReturnAdmission($deliveryId) !== $admission)) {
            return;
        }
        if ($request !== null ? !self::samePageParams($request->params, $params)
            : ($requiresRequest || $admission === null || !$client->isLatestPageDelivery($deliveryId)
                || !self::samePageParams($admission->params, $params))) {
            return;
        }
        $acceptKey = $client->acceptKey;
        $pages = $this->pendingPageIndex();
        $pending = $pages->get($acceptKey, $deliveryId);
        $sourceId = $pending === null ? null : $pages->sourceId($pending);
        $boundary = $sourceId === null ? null : $pages->blockingNodeAddress($pending->nodeId, $sourceId);
        if ($boundary !== null) {
            $socket = WeakReference::create($client);
            $pages->deferRecoveryEffect($boundary, $acceptKey, $page,
                function (SignalDispatch $retry) use (
                    $pages, $sourceId, $acceptKey, $socket, $page, $params, $deliveryId, $admission, $requiresRequest,
                ): Generator {
                    yield from $this->resolveSignalEffectClient($retry, $acceptKey);
                    $client = $this->deliveryClient($retry, $acceptKey);
                    if (($pages->candidate($sourceId) !== null || (!$requiresRequest && $admission !== null))
                        && $client !== null && $client === $socket->get()) {
                        $this->acceptTerminalPageRecovery($retry, $client, $page, $params, $deliveryId, $admission, $requiresRequest);
                    }
                });
            return;
        }
        $router = Hilos::$sr;
        $registration = $router?->pageSubscription($acceptKey);
        $original = $registration?->page === $page ? new PageSubscriptionContext($router, $acceptKey, $registration) : null;
        $current = $admission === null ? ($original === null ? null : $this->pageRegistrationRecoveryGuard($original, $client))
            : static fn (): bool => ($admission->current)() && $admission->matchesIdentity($acceptKey);
        $recover = $client->isLatestPageDelivery($deliveryId);
        if ($request !== null) {
            $client->cancelDelivery($page, $deliveryId);
        }
        if ($pending?->page === $page && $sourceId !== null && $pages->candidate($sourceId) === $pending) {
            $this->settlePendingPageDelivery($pending);
        }
        if (!$recover) {
            return;
        }
        if (!$pages->hasPage($acceptKey, $page) && !$client->hasPendingDeliveries($page)) {
            $this->cancelPendingPageDeliveries($dispatch, $acceptKey, $page);
        }
        try {
            $this->sendCanceledPageRecovery($client, $page, $original?->currentRecoveryRegistration()?->params ?? $params, $deliveryId);
        } catch (InvalidFormatException) {
            $socket = WeakReference::create($client);
            $resume = fn (SignalDispatch $retry): Generator => $this->resumeCanceledPageRecovery(
                $retry, $socket, $acceptKey, $page, $params, $deliveryId, $sourceId, $pending?->nodeId, $original, $current,
            );
            $this->queueSignalEffectInDispatch($resume, $dispatch, defer: true);
        }
    }

    /**
     * @param SignalDispatch $dispatch Fact waking the original effect
     * @param WeakReference<WebSocketClient> $socket Original physical connection
     * @param string $acceptKey Socket address
     * @param string $page Original request page
     * @param array<string, mixed> $params Original request params
     * @param string $deliveryId Exact request removed by the partial cancellation
     * @param ?int $sourceId Original selected address
     * @param ?string $nodeId Node of the original selected address
     * @param ?PageSubscriptionContext $original Registration at cancellation
     * @param ?Closure(): bool $current Admission of that original registration
     * @return Generator<int, void> Bounded exact-socket lookup and control
     * @throws InvalidFormatException When the recovery parameters are malformed
     * @throws InvalidArgumentException When the recovery signal cannot be named
     * @throws InvalidStateException When the matched socket cannot accept application frames before its handshake
     */
    private function resumeCanceledPageRecovery(
        SignalDispatch $dispatch,
        WeakReference $socket,
        string $acceptKey,
        string $page,
        array $params,
        string $deliveryId,
        ?int $sourceId,
        ?string $nodeId,
        ?PageSubscriptionContext $original,
        ?Closure $current,
    ): Generator {
        yield from $this->resolveSignalEffectClient($dispatch, $acceptKey);
        $client = $this->deliveryClient($dispatch, $acceptKey);
        if ($client === null || $client !== $socket->get() || !$client->isLatestPageDelivery($deliveryId)
            || ($current !== null && !$current())) {
            return;
        }
        $pages = $this->pendingPageIndex();
        if ($pages->get($acceptKey, $deliveryId) !== null || $client->isDeliveryPending($page, $deliveryId)) {
            return;
        }
        $resume = fn (SignalDispatch $retry): Generator => $this->resumeCanceledPageRecovery(
            $retry, $socket, $acceptKey, $page, $params, $deliveryId, $sourceId, $nodeId, $original, $current,
        );
        $boundary = $sourceId === null ? null : $pages->blockingNodeAddress($nodeId, $sourceId);
        if ($boundary !== null) {
            $pages->deferRecoveryEffect($boundary, $acceptKey, $page, $resume);
            return;
        }
        try {
            $this->sendCanceledPageRecovery($client, $page, $original?->currentRecoveryRegistration()?->params ?? $params, $deliveryId);
        } catch (InvalidFormatException $failure) {
            Logger::error("Failed to prepare recovery for acceptKey {$acceptKey}: " . $failure->getMessage());
            $this->queueSignalEffectInDispatch($resume, $dispatch, defer: true);
        }
    }

    /**
     * @param WebSocketClient $client Socket of the canceled request
     * @param string $page Original request page
     * @param array<string, mixed> $params Full route when the registration is known
     * @param string $deliveryId Original authority for the control
     * @throws InvalidFormatException When the recovery parameters are malformed
     * @throws InvalidArgumentException When the recovery signal cannot be named
     * @throws InvalidStateException When the matched socket cannot accept application frames before its handshake
     */
    private function sendCanceledPageRecovery(
        WebSocketClient $client, string $page, array $params, string $deliveryId,
    ): void {
        $acceptKey = $client->acceptKey;
        if (!$client->isLatestPageDelivery($deliveryId) || $this->pendingPageIndex()->hasPage($acceptKey, $page)
            || $client->hasPendingDeliveries($page)) {
            return;
        }

        $message = $this->prepareSignalFrame(self::terminalPageRecoverySignal($acceptKey, $page, $params));
        if ($message !== null) {
            $client->sendPageRecovery($page, $deliveryId, $message);
        }
    }

    /**
     * @param PendingPageDelivery $pending Exact attempt owned by this master's ledger
     * @throws Throwable When the exact abandoned hold fails to dispose
     */
    private function settlePendingPageDelivery(PendingPageDelivery $pending): void
    {
        $this->pendingPageIndex()->remove($pending->acceptKey, $pending->deliveryId);
        $hold = $this->agentSignalHolds()->pageDeliveryHold($pending);
        if ($hold !== null) {
            $this->agentSignalHolds()->settle($hold->id);
        }
    }

    /**
     * Compare before mutating any socket, ledger or start queue. The accepted socket request
     * outranks the dispatched registry; the serving node can instead use its address ledger.
     *
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param SignalDTO $signal Possible addressed recovery control
     * @return bool Whether a known current subscription disagrees with the control's identity
     */
    private function isStalePageRecovery(SignalDispatch $dispatch, SignalDTO $signal): bool
    {
        $target = $signal->data;
        if ($signal->signalType->getType() !== SignalTypeConstants::WS_USER
            || $signal->signalName->getName() !== SignalConstants::PAGE_RESUBSCRIBE
            || !$target instanceof WebSocketSignalData || $target->targetAcceptKey === null
            || !$target->data instanceof PageResubscribeSignalData
            || isset($signal->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID])) {
            return false;
        }

        if (!Hilos::$sr->isSignalApplicable($signal)) {
            return true;
        }
        $current = $this->deliveryClient($dispatch, $target->targetAcceptKey)?->pendingPageSubscribe()
            ?? Hilos::$sr->pageSubscription($target->targetAcceptKey);
        if ($current !== null) {
            return $current->page !== $target->data->page || !self::samePageParams($current->params, $target->data->params);
        }
        $pending = $this->pendingPageIndex()->last($target->targetAcceptKey);
        if ($pending !== null) {
            return $pending->page !== $target->data->page || !self::samePageParams($pending->params, $target->data->params);
        }

        return false;
    }

    /**
     * @param mixed $left Current JSON parameter value
     * @param mixed $right Recovery JSON parameter value
     * @return bool Structural equality, with strict scalar types, ordered lists and unordered map keys
     */
    private static function samePageParams(mixed $left, mixed $right): bool
    {
        if (!is_array($left) || !is_array($right)) {
            return $left === $right;
        }
        if (array_is_list($left) !== array_is_list($right) || count($left) !== count($right)) {
            return false;
        }
        foreach ($left as $key => $value) {
            if (!array_key_exists($key, $right) || !self::samePageParams($value, $right[$key])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Cancel before recovery/unsubscribe can queue anything else. Both start queues are filtered:
     * a frame already released by a start report must not resurrect the abandoned attempt.
     *
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param string $acceptKey Connection whose transport obligation ended
     * @param ?string $page Page being abandoned, or null for the whole connection
     * @param bool $cancelSocket Whether to cancel the transport too, false when recording a new attempt
     */
    private function cancelPendingPageDeliveries(SignalDispatch $dispatch, string $acceptKey, ?string $page = null, bool $cancelSocket = true): void
    {
        $pendingCleanup = $this->pendingPageIndex()->cancelConnection($acceptKey, $page);
        if ($cancelSocket) {
            $this->deliveryClient($dispatch, $acceptKey)?->cancelDeliveries($page);
        }
        $identityCleanup = $this->identitySignals()->cancelConnection($acceptKey, $page);
        // Invalidate at admission. Whichever effect takes a canceled hold settles its exact observed lifetime.
        $this->queueSignalEffectInDispatch(function (SignalDispatch $cleanupDispatch) use (
            $acceptKey, $page, $pendingCleanup, $identityCleanup,
        ): Generator {
            $cleanup = $this->agentSignalHolds()->cancelConnection($acceptKey, $page,
                fn(AgentSignalHold $hold) => $this->signalDispatcher()->settleEffectHold($cleanupDispatch, $hold));
            return (static function () use ($pendingCleanup, $identityCleanup, $cleanup): Generator {
                yield from $pendingCleanup;
                yield from $identityCleanup;
                yield from $cleanup;
            })();
        }, $dispatch);
        $this->signalDispatcher?->markReady();
    }

    /**
     * Loss is an event, never a timeout. Only pending attempts at the lost address are asked to
     * subscribe again; completed pages have no record here. A serving node knows its own agent
     * roster and sends the existing addressed control back over the ordinary client route.
     *
     * @param list<string> $agentIds Local agents lost with a worker or stopped
     * @param ?string $nodeId Remote node lost by the socket master, or null for local agents
     * @param ?string $acceptKey One connection moving to a different owner, or null for an owner loss
     * @param ?string $page Previous page of that connection
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @throws InvalidFormatException When the recovery page or params are malformed
     */
    private function recoverPendingPageDeliveries(
        array $agentIds = [],
        ?string $nodeId = null,
        ?string $acceptKey = null,
        ?string $page = null,
        ?SignalDispatch $origin = null,
    ): void {
        $recovery = $this->pendingPageIndex()->recoveryCandidates($agentIds, $nodeId, $acceptKey, $page);
        $this->queueSignalEffectInDispatch(fn(SignalDispatch $dispatch): Generator => $this->walkPendingPageRecovery($dispatch, $recovery), $origin);
    }

    /**
     * @param ?Generator<int, ?int> $candidates Selected addresses that may have become available
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     */
    private function recoverRefusedPageHandoffs(?Generator $candidates, ?SignalDispatch $origin = null): void
    {
        if ($candidates === null) {
            return;
        }
        $this->queueSignalEffectInDispatch(function (SignalDispatch $dispatch) use ($candidates): Generator {
            yield;
            foreach ($candidates as $sourceId) {
                yield;
                $pending = $sourceId === null ? null : $this->pendingPageIndex()->candidate($sourceId);
                if ($pending !== null) {
                    yield from $this->recoverRefusedPageHandoff($dispatch, $pending);
                }
            }
        }, $origin, workerLifecycle: true);
    }

    /**
     * @param SignalDispatch $dispatch Original recovery lifetime
     * @param PendingPageDelivery $pending Exact refusal or placement candidate
     * @return Generator<int, void> Existing client recovery if this attempt can be retried
     * @throws Throwable When placement or the terminal recovery effect fails
     */
    private function recoverRefusedPageHandoff(SignalDispatch $dispatch, PendingPageDelivery $pending): Generator
    {
        $pages = $this->pendingPageIndex();
        $sourceId = $pages->sourceId($pending);
        if (!$pending->awaitsRecovery || $sourceId === null || $pages->holdsNodeRecovery($pending)
            || !$this->isPageHandoffAddressAvailable($pending)) {
            return;
        }
        $client = $this->deliveryClient($dispatch, $pending->acceptKey);
        if (($client !== null && $pending->identity != PageHandoffIdentity::current($pending->acceptKey))
            || $pages->candidate($sourceId) !== $pending || $pages->holdsNodeRecovery($pending)) {
            return;
        }
        yield from $this->terminalPageRecovery($dispatch, $pending, $client);
    }

    /**
     * @param PendingPageDelivery $pending Refused handoff that still belongs to this ledger
     * @return bool Whether the selected agent address may accept a new request
     * @throws EnvException When placement reads invalid cluster configuration
     */
    private function isPageHandoffAddressAvailable(PendingPageDelivery $pending): bool
    {
        $agent = AgentId::fromId($pending->agentId);
        $address = Hilos::$sr->placeAgentDestination(new AgentDestination($agent->type, $agent->index));
        $policy = AgentRegistry::placement(Hilos::appClass()::AGENTS[$agent->type] ?? null) === AgentPlacement::POLICY;
        return match (true) {
            $address instanceof AgentDestination => $this->agentManagerDaemon->isAgentStarted($pending->agentId),
            $address instanceof RemoteAgentDestination => ($this->findPeerServer()?->hasActiveLinkToNode($address->nodeId) ?? false)
                && (!$policy || Hilos::$cluster?->placement()?->hasConfirmedWorker($pending->agentId, $address->nodeId) === true),
            default => false,
        };
    }

    /**
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param list<string> $agentIds Original local loss cohort
     * @param ?string $nodeId Lost remote node
     * @param ?string $acceptKey Connection changing its page owner
     * @param ?string $page Its original page
     * @return Generator<int, void> Recovery over the original immutable attempt records
     */
    private function pendingPageRecovery(SignalDispatch $dispatch, array $agentIds = [], ?string $nodeId = null,
        ?string $acceptKey = null, ?string $page = null): Generator
    {
        return $this->walkPendingPageRecovery($dispatch, $this->pendingPageIndex()->recoveryCandidates($agentIds, $nodeId, $acceptKey, $page));
    }

    /**
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param Generator<int, ?int> $candidates Original selected-address identities, never pending payload snapshots
     * @param bool $preservePlacementRecovery Whether this is a local stop that may pause a replay
     * @param bool $retryRefused Whether a finished departure also resumes its now-serviceable refused handoffs
     * @param ?SignalRouter $stopRouter Original router at an ordinary stop or worker loss
     * @param ?int $stopRegistrationThrough Last page registration incarnation before that loss
     * @param ?int $stopReturnsThrough Last peer return registration visible to the original loss
     * @param list<string> $stoppedAgents Agents whose completed peer registrations can still need a stop control
     * @return Generator<int, void> One original source or physical client step per visit
     * @throws InvalidFormatException When recovery has malformed page params
     * @throws InvalidArgumentException When a recovery or completion signal cannot be named
     * @throws EventLoopException When the socket deadline cannot be rearmed after cancellation
     * @throws EnvException When destination placement reads invalid cluster configuration
     * @throws ClusterConfigurationException When a named-node route cannot read its local node
     * @throws PeerTransportException When the recovery metadata is invalid for the signal
     * @throws Throwable When an abandoned hold fails to dispose
     */
    private function walkPendingPageRecovery(
        SignalDispatch $dispatch,
        Generator $candidates,
        bool $preservePlacementRecovery = false,
        bool $retryRefused = false,
        ?SignalRouter $stopRouter = null,
        ?int $stopRegistrationThrough = null,
        ?int $stopReturnsThrough = null,
        array $stoppedAgents = [],
    ): Generator
    {
        $pages = $this->pendingPageIndex();
        $pages->releaseSocketRecoveryEffects();
        yield;
        yield from $this->walkReleasedPageRecoveries($dispatch, $pages->releasedRegistrationRecoveries());
        $remoteStops = [];
        $localStops = [];
        foreach ($candidates as $sourceId) {
            yield;
            if ($sourceId === null) {
                continue;
            }
            $pending = $pages->candidate($sourceId);
            $registration = $pending === null || $stopRegistrationThrough === null || Hilos::$sr !== $stopRouter
                ? null : $stopRouter?->pageSubscriptionThrough($pending->acceptKey, $stopRegistrationThrough);
            $original = $registration === null ? null : new PageSubscriptionContext($stopRouter, $pending->acceptKey, $registration);
            yield from $this->pendingPageRecoveryCandidate(
                $dispatch, $sourceId, $preservePlacementRecovery, $retryRefused, $remoteStops, $localStops, $original, $stopReturnsThrough,
            );
        }
        if ($stopReturnsThrough !== null) {
            foreach ($pages->completedTrackedReturns($stoppedAgents, $stopReturnsThrough) as $tracked) {
                if ($tracked !== null) {
                    $remoteStops[$tracked->acceptKey][$tracked->page] ??= [[], null];
                    $remoteStops[$tracked->acceptKey][$tracked->page][1] ??= $tracked;
                }
                yield;
            }
        }
        foreach ($localStops as [$original, $current, $addresses]) {
            yield from $this->recoverPageRegistration($dispatch, $original, $current, $addresses, stopped: true);
        }
        foreach ($remoteStops as $connection) {
            foreach ($connection as [$attempts, $tracked]) {
                yield from $this->returnRemotePageStop($attempts, $tracked);
            }
            yield;
        }
    }

    /**
     * @param SignalDispatch $dispatch Original fact that woke these effects
     * @param Generator<int, ?Closure(SignalDispatch): Generator<int, void>> $released Finite released work
     * @return Generator<int, void> One deferred visit or cleanup per step
     */
    private function walkReleasedPageRecoveries(SignalDispatch $dispatch, Generator $released): Generator
    {
        yield;
        foreach ($released as $resume) {
            yield;
            if ($resume !== null) {
                try {
                    yield from $resume($dispatch);
                } catch (Throwable $failure) {
                    Logger::error('Deferred page recovery failed: ' . $failure->getMessage());
                }
            }
        }
    }

    /**
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param int $sourceId Original selected-address generation
     * @param bool $preservePlacementRecovery Whether this is a local stop that may pause a replay
     * @param bool $retryRefused Whether this is the completed departure's own recovery
     * @param array<string, array<string, array{list<int>, ?PendingPageDelivery}>> $remoteStops Original requests and their serving coordinate
     * @param array<string, array{PageSubscriptionContext, Closure(): bool, array<int, PendingPageRecoveryAddress>}> $localStops Local stop cohorts
     * @param ?PageSubscriptionContext $original Registration captured at stop, before the socket lookup
     * @param ?int $stopReturnsThrough Last peer return registration visible to the original stop or worker loss
     * @return Generator<int, void> One exact original attempt, with no payload local held across client lookup yields
     * @throws InvalidFormatException When its recovery parameters are malformed
     * @throws InvalidArgumentException When a recovery or completion signal cannot be named
     * @throws EventLoopException When the socket deadline cannot be rearmed after cancellation
     * @throws EnvException When destination placement reads invalid cluster configuration
     * @throws ClusterConfigurationException When a named-node route cannot read its local node
     * @throws PeerTransportException When the recovery metadata is invalid for the signal
     * @throws Throwable When an abandoned hold fails to dispose
     */
    private function pendingPageRecoveryCandidate(
        SignalDispatch $dispatch, int $sourceId, bool $preservePlacementRecovery, bool $retryRefused,
        array &$remoteStops, array &$localStops = [], ?PageSubscriptionContext $original = null, ?int $stopReturnsThrough = null,
    ): Generator {
        $pages = $this->pendingPageIndex();
        $pending = $pages->candidate($sourceId);
        if ($pending === null || ($preservePlacementRecovery && $this->hasPendingPagePlacementRecovery($pending))) {
            return;
        }
        $acceptKey = $pending->acceptKey;
        unset($pending);
        yield from $this->resolveSignalEffectClient($dispatch, $acceptKey);
        $pending = $pages->candidate($sourceId);
        if ($pending === null || ($preservePlacementRecovery && $this->hasPendingPagePlacementRecovery($pending))) {
            return;
        }
        if ($pages->holdsNodeRecovery($pending)) {
            return;
        }
        if ($pages->hasNodeRefusal($sourceId)) {
            if (!$pending->awaitsRecovery) {
                $this->dispatchTrackedPageRefusal($pages, $sourceId, $pending);
                return;
            }
            $pages->finishNodeHandoffRefusal($sourceId);
        }
        $client = $this->deliveryClient($dispatch, $acceptKey);
        if ($pending->awaitsRecovery) {
            if ($retryRefused) {
                yield from $this->recoverRefusedPageHandoff($dispatch, $pending);
            }
            return;
        }
        if ($client !== null && !$pending->handoff && $original?->subscription->page === $pending->page) {
            $address = $pages->recoveryAddress($sourceId);
            if ($address !== null) {
                $localStops[$acceptKey] ??= [$original, $this->pageRegistrationRecoveryGuard($original, $client), []];
                $localStops[$acceptKey][2][$sourceId] = $address;
            }
            return;
        }
        $locations = Hilos::$cluster?->clientLocation();
        if ($client === null && $pending->pageAdmission === null && $locations !== null && ClusterAcceptKey::nodeOf($acceptKey) !== null
            && $locations->nodeFor($acceptKey) === null) {
            $this->settlePendingPageDelivery($pending);
            return;
        }
        if ($client === null && !$pending->handoff
            && ($preservePlacementRecovery || ($stopReturnsThrough !== null && ($this->findPeerServer() !== null || $locations !== null)))) {
            $remoteStops[$acceptKey][$pending->page] ??= [[], null];
            $remoteStops[$acceptKey][$pending->page][0][] = $sourceId;
            if ($stopReturnsThrough !== null && $pending->pageAdmission !== null) {
                $remoteStops[$acceptKey][$pending->page][1] ??= $pages->trackedReturnThrough($pending, $stopReturnsThrough);
            }
            return;
        }
        if ($client !== null || $pending->handoff) {
            yield from $this->terminalPageRecovery($dispatch, $pending, $client);
            return;
        }

        // The addressed control keeps the original ledger until the remote socket can be reached.
        $this->queueOrdinaryPageRecoveryReturn($pages, $sourceId);
    }

    /**
     * Complete older requests at the peer before admitting terminal recovery. A later
     * request can still own the page when placement recovery kept it out of this stop.
     * A blocked or refused send leaves the cursor at the same exact source.
     *
     * @param list<int> $attempts Original selected addresses of the registration
     * @param ?PendingPageDelivery $tracked Original serving coordinate independent of completion
     * @param int $position First unadmitted address in the captured order
     * @return Generator<int, void> One bounded addressed attempt per step
     * @throws InvalidArgumentException When an original frame cannot be named
     * @throws InvalidFormatException When the original route was malformed
     */
    private function returnRemotePageStop(array $attempts, ?PendingPageDelivery $tracked, int $position = 0): Generator
    {
        $pages = $this->pendingPageIndex();
        $count = count($attempts);
        for (; $position < $count; ++$position) {
            yield;
            $sourceId = $attempts[$position];
            $pending = $pages->candidate($sourceId);
            if ($pending === null) {
                continue;
            }
            $resume = fn (): Generator => $this->returnRemotePageStop($attempts, $tracked, $position);
            $current = $tracked === null ? null : static fn (): bool => $pages->ownsTrackedReturn($tracked);
            $terminal = $position + 1 === $count && !$pages->hasLaterPageDelivery($sourceId)
                && ($tracked === null ? $pending->pageAdmission === null : $pending === $tracked && $current());
            $source = new PendingPageRecoverySource(
                $pages, $sourceId, $this->settlePendingPageDelivery(...), $resume, $this->advancePageReturnAfterWrite(...),
                afterWrite: $terminal && $tracked !== null ? static fn () => $pages->finishTrackedReturn($tracked) : null,
            );
            if (!$source->isCurrent()) {
                return;
            }
            $signal = $terminal ? self::terminalPageRecoverySignal($pending->acceptKey, $pending->page, $pending->params, source: $source)
                : self::refusedDeliveryCompletion($pending->acceptKey, $pending->page, $pending->deliveryId, $source);
            try {
                $admission = $terminal ? $pending->pageAdmission : null;
                yield from $this->signalDispatcher()->terminalPageRecoveryDelivery(
                    $this->findPeerServer(), $signal, $pending->acceptKey, $terminal && $admission === null ? $pending->deliveryId : null,
                    authority: $terminal ? $current : null, pageAdmission: $admission,
                );
            } catch (Throwable $failure) {
                Logger::error('Remote page stop return failed: ' . $failure->getMessage());
            }
            if ($pages->candidate($sourceId) === null) {
                continue;
            }
            $source->finishDispatch();
            return;
        }
        if ($tracked !== null && $pages->ownsTrackedReturn($tracked)) {
            yield from $this->returnStandalonePageOutcome(
                $tracked->acceptKey, $tracked->page, self::terminalPageRecoverySignal($tracked->acceptKey, $tracked->page, $tracked->params),
                offered: static fn () => $pages->finishTrackedReturn($tracked), pageAdmission: $tracked->pageAdmission,
                admissionCurrent: static fn (): bool => $pages->ownsTrackedReturn($tracked), trackedReturn: true,
            );
        }
    }

    /**
     * @param PendingPageIndex $pages Original ledger of the unstarted return
     * @param int $sourceId Exact selected address of the lost page attempt
     * @throws InvalidFormatException When the original recovery parameters are malformed
     * @throws InvalidArgumentException When the recovery signal cannot be named
     */
    private function queueOrdinaryPageRecoveryReturn(PendingPageIndex $pages, int $sourceId): void
    {
        $pending = $pages->candidate($sourceId);
        if ($pending === null) {
            return;
        }
        $source = new PendingPageRecoverySource($pages, $sourceId, $this->settlePendingPageDelivery(...),
            function () use ($pages, $sourceId): Generator {
                yield;
                $this->queueOrdinaryPageRecoveryReturn($pages, $sourceId);
            });
        Hilos::$sr->queueSignalEnvelope(self::terminalPageRecoverySignal(
            $pending->acceptKey, $pending->page, $pending->params, $pending->deliveryId, $source,
        ));
    }

    /**
     * @param SignalDispatch $dispatch Original stop effect
     * @param PendingPageDelivery $pending Terminal attempt whose replay no longer owns it
     * @param ?WebSocketClient $client Original local socket, absent on a remote serving master
     * @return Generator<int, void> Local settlement or existing addressed peer delivery
     * @throws InvalidFormatException When its recovery parameters are malformed
     * @throws InvalidArgumentException When a recovery or completion signal cannot be named
     * @throws EventLoopException When the socket deadline cannot be rearmed after cancellation
     * @throws EnvException When destination placement reads invalid cluster configuration
     * @throws ClusterConfigurationException When a named-node route cannot read its local node
     * @throws PeerTransportException When the recovery metadata is invalid for the signal
     * @throws Throwable When the exact abandoned hold fails to dispose
     */
    private function terminalPageRecovery(SignalDispatch $dispatch, PendingPageDelivery $pending, ?WebSocketClient $client): Generator
    {
        if ($client !== null) {
            if ($client->isDeliveryPending($pending->page, $pending->deliveryId)) {
                $this->acceptTerminalPageRecovery($dispatch, $client, $pending->page, $pending->params, $pending->deliveryId);
            } else {
                $this->settlePendingPageDelivery($pending);
            }
            return;
        }

        $pages = $this->pendingPageIndex();
        $sourceId = $pages->sourceId($pending);
        if ($sourceId === null) {
            return;
        }
        $source = new PendingPageRecoverySource($pages, $sourceId, $this->settlePendingPageDelivery(...),
            function (SignalDispatch $retry) use ($pages, $sourceId, $pending): Generator {
                yield;
                if ($pages->candidate($sourceId) === $pending) {
                    yield from $this->terminalPageRecovery($retry, $pending, null);
                }
            });
        if ($pages->hasOtherPageDelivery($pending)) {
            $this->completeRefusedDelivery($pending->acceptKey, $pending->page, $pending->deliveryId, $source);
            return;
        }
        yield from $this->signalDispatcher()->terminalPageRecoveryDelivery(
            $this->findPeerServer(), self::terminalPageRecoverySignal($pending->acceptKey, $pending->page, $pending->params, source: $source),
            $pending->acceptKey, $pending->deliveryId, pageAdmission: $pending->pageAdmission,
        );
        $source->finishDispatch();
    }

    /**
     * @param SignalDispatch $dispatch Original recovery relay lifetime
     * @param string $acceptKey Socket that admitted the attempt
     * @param string $page Original request page
     * @param array<string, mixed> $params Original request parameters
     * @param string $deliveryId Exact socket token from the relayed request
     * @return Generator<int, void> Settlement at the socket owner, by local or addressed delivery
     * @throws Throwable When the terminal recovery cannot be constructed, sent or settled
     */
    private function returnRelayedPageDelivery(
        SignalDispatch $dispatch, string $acceptKey, string $page, array $params, string $deliveryId,
    ): Generator {
        yield from $this->resolveSignalEffectClient($dispatch, $acceptKey);
        $client = $this->deliveryClient($dispatch, $acceptKey);
        if ($client !== null) {
            $this->acceptTerminalPageRecovery($dispatch, $client, $page, $params, $deliveryId);
            return;
        }
        yield from $this->returnStandalonePageOutcome(
            $acceptKey, $page, self::terminalPageRecoverySignal($acceptKey, $page, $params), $deliveryId,
        );
    }

    /**
     * @param string $acceptKey Connection that admitted the original request
     * @param string $page Original open page
     * @param SignalDTO $signal Exact phase owed to the remote socket
     * @param ?string $deliveryId Original socket recovery token, when the phase is a control
     * @param ?Closure(): void $offered Phase to queue once the writer has taken this one
     * @param ?int $sourceId Original serving address when this master holds a tracked attempt
     * @param ?PeerPageAdmission $pageAdmission Receipt of the request on its original socket's session
     * @param ?Closure(): bool $admissionCurrent Whether the exact synthetic request still owns this phase
     * @param bool $trackedReturn Whether the admission belongs to a tracked registration rather than a synthetic subscribe
     * @return Generator<int, void> Bounded delivery retaining the same phase on refusal
     * @throws EnvException When destination placement reads invalid cluster configuration
     * @throws ClusterConfigurationException When a named-node route cannot read its local node
     * @throws InvalidArgumentException When a moderation kind directory is malformed
     * @throws PeerTransportException When the recovery metadata is invalid for the signal
     */
    private function returnStandalonePageOutcome(
        string $acceptKey, string $page, SignalDTO $signal, ?string $deliveryId = null, ?Closure $offered = null, ?int $sourceId = null,
        ?PeerPageAdmission $pageAdmission = null, ?Closure $admissionCurrent = null,
        bool $trackedReturn = false,
    ): Generator {
        $pages = $this->pendingPageIndex();
        $resume = fn (): Generator => $this->returnStandalonePageOutcome(
            $acceptKey, $page, $signal, $deliveryId, $offered, $sourceId, $pageAdmission, $admissionCurrent, $trackedReturn,
        );
        $blocked = false;
        $current = static function () use ($pages, $sourceId, $acceptKey, $page, $resume, &$blocked, $pageAdmission, $admissionCurrent): bool {
            if ($blocked || ($pageAdmission !== null && $pageAdmission->session->session->endReason() !== null)
                || ($admissionCurrent !== null && !$admissionCurrent())) {
                return false;
            }
            if ($sourceId === null) {
                return true;
            }
            $pending = $pages->candidate($sourceId);
            if ($pending === null) {
                return false;
            }
            $boundary = $pages->blockingNodeAddress($pending->nodeId, $sourceId);
            if ($boundary !== null) {
                $blocked = true;
                $pages->deferRecoveryEffect($boundary, $acceptKey, $page, $resume, $pageAdmission?->session);
                return false;
            }
            return true;
        };
        if (!$current()) {
            return;
        }
        yield from $this->signalDispatcher()->terminalPageRecoveryDelivery(
            $this->findPeerServer(), $signal, $acceptKey, $deliveryId,
            static function (?string $nodeId) use (
                $pages, $acceptKey, $page, $resume, $current, $admissionCurrent, $pageAdmission, $trackedReturn,
            ): void {
                if ($current()) {
                    $pages->deferPeerRecoveryEffect(
                        $nodeId, $acceptKey, $page, $resume, $admissionCurrent !== null && !$trackedReturn ? $pageAdmission : null,
                        $pageAdmission?->session,
                    );
                }
            },
            $offered,
            $current,
            $pageAdmission,
        );
    }

    /**
     * @param string $acceptKey Connection that admitted the attempt
     * @param string $page Original request page
     * @param array<string, mixed> $params Original request params
     * @param ?string $deliveryId Correlation for a queued internal control, omitted from browser output
     * @param ?PendingPageRecoverySource $source Original address when the control is returned by a serving master
     * @return SignalDTO Addressed control with its ordinary browser payload
     * @throws InvalidFormatException When the recovery parameters are malformed
     * @throws InvalidArgumentException When the recovery signal cannot be named
     */
    private static function terminalPageRecoverySignal(
        string $acceptKey, string $page, array $params, ?string $deliveryId = null, ?PendingPageRecoverySource $source = null,
    ): SignalDTO {
        return new SignalDTO($source ?? new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::WS_USER),
            new SignalName(SignalConstants::PAGE_RESUBSCRIBE),
            new WebSocketSignalData(new PageResubscribeSignalData($page, $params), targetAcceptKey: $acceptKey),
            $deliveryId === null ? [] : [WebSocketPageSubscribeSignalDTO::DELIVERY_ID => $deliveryId]);
    }

    /**
     * @param PendingPageDelivery $pending Exact local attempt selected by the stop cursor
     * @return bool Whether its original FIFO hold still owns the attempt
     */
    private function hasPendingPagePlacementRecovery(PendingPageDelivery $pending): bool
    {
        $hold = $this->agentSignalHolds()->pageDeliveryHold($pending);
        if ($hold === null || $this->agentSignalHolds()->isCanceled($hold)) {
            return false;
        }
        $recovery = ($hold->parked ?? $hold->dispatch?->release)?->recovery;

        return $recovery !== null && !$recovery->canceled
            && Hilos::$cluster?->placement()?->isPlacementRecoveryCanceled($pending->agentId, $recovery) !== true;
    }

    /**
     * The session answer releases the browser's first page subscribe. Earlier session
     * notifications may already have opened cadence, but this reply must not wait for it.
     * The socket's whole-subscription hold still takes precedence over urgency.
     *
     * @param SignalDTO $signal Signal whose encoded text is shared by every local recipient
     * @return ?DeliveryFrame Immutable prepared text, absent when the encoder refused it
     */
    public function prepareSignalFrame(SignalDTO $signal): ?DeliveryFrame
    {
        $json = $this->encodeSignalFrame($signal);
        $inner = $signal->data instanceof WebSocketSignalData ? $signal->data->data : $signal->data;
        $deliveryId = $signal->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID] ?? null;

        return $json === null ? null : DeliveryFrame::fromJson(
            $json,
            urgent: $inner instanceof HandshakeResponseSignalData,
            pageDeliveryId: is_string($deliveryId) ? $deliveryId : null,
        );
    }

    /**
     * Serialize a signal into the outgoing WebSocket frame JSON.
     *
     * Unwraps WebSocketSignalData targeting metadata down to the inner payload,
     * then builds the type/data frame with optional envelope metadata. Shared by
     * single-client and all-clients delivery so both send an identical frame.
     *
     * Protected rather than private only so a test subclass can call it. Building
     * such a subclass is how this class is already exercised — DaemonManagerRoleTickTest,
     * DaemonManagerClusterReactionTest, DaemonManagerEntropyFailureTest and
     * DaemonManagerSubscriptionUpdateTest each carry one — and the widening is what
     * lets that subclass reach the encoder. No override is expected of anyone. It is
     * not the standing answer either: the neighboring tickServers is left private on
     * purpose and taken by reflection from its own test, so the difference between
     * the two is named here rather than read as an oversight.
     *
     * @param SignalDTO $signal Signal DTO
     * @return ?string Frame JSON ready for sendFrame(), or null when it cannot be encoded
     */
    protected function encodeSignalFrame(SignalDTO $signal): ?string
    {
        // Service markers must never enter a browser envelope, including broadcast paths.
        if ($signal->signalName->getName() === SignalConstants::DELIVERY_COMPLETE) {
            return null;
        }

        $signalData = $signal->data;

        // Extract inner data from WebSocketSignalData if present
        $innerData = $signalData instanceof WebSocketSignalData
            ? $signalData->data
            : $signalData;

        $message = [
            'type' => $signal->signalName->getName(),
            'data' => $innerData instanceof StatusFilesChangedSignalData ? (object)[] : $innerData->toArray(),
        ];
        $this->mergeEnvelopeMetadata($message, $innerData);

        $messageJson = json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($messageJson === false) {
            Logger::error("Signal frame dropped: {$signal->signalName->getName()} cannot be encoded - " . json_last_error_msg());

            return null;
        }

        return $messageJson;
    }

    /**
     * Send message to specific client
     *
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param WebSocketServer $server WebSocket server
     * @param string $acceptKey Accept key
     * @param DeliveryFrame $message Shared immutable application frame
     */
    private function sendToClient(SignalDispatch $dispatch, WebSocketServer $server, string $acceptKey, DeliveryFrame $message): void
    {
        foreach ($this->clientFrameDelivery($dispatch, $server, $message, acceptKey: $acceptKey) as $_) {
        }
    }

    /**
     * Captures an indexed address incarnation, or the exact original roster for a fan-out.
     * The initial yield performs no delivery. Each later step checks one physical target,
     * including a filtered, removed or replaced client; addressed delivery never scans the roster.
     *
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param WebSocketServer $server Owning browser server
     * @param DeliveryFrame $message Frame prepared once for the original signal
     * @param ?string $acceptKey One connection, or null for a fan-out
     * @param ?string $sessionTokenHash Session to include, or null for every session
     * @param ?string $excludeAcceptKey Connection to exclude
     * @param ?string $excludeSessionTokenHash Session to exclude
     * @param ?WebSocketDestination $subscriptionDestination Original local subscription, rechecked at send
     * @return Generator<int, void> Effect-free initial yield, then one physical visit per step
     */
    private function clientFrameDelivery(
        SignalDispatch $dispatch,
        WebSocketServer $server,
        DeliveryFrame $message,
        ?string $acceptKey = null,
        ?string $sessionTokenHash = null,
        ?string $excludeAcceptKey = null,
        ?string $excludeSessionTokenHash = null,
        ?WebSocketDestination $subscriptionDestination = null,
    ): Generator {
        if ($acceptKey !== null && $sessionTokenHash === null && $excludeAcceptKey === null && $excludeSessionTokenHash === null) {
            $target = $dispatch->clientResolved && $dispatch->clientServer === $server
                && $dispatch->clientAcceptKey === $acceptKey
                ? $dispatch->clientTarget : $server->clientTarget($acceptKey);
            return $this->walkTargetClientFrame($dispatch, $target, $message, $subscriptionDestination);
        }
        return $this->walkClientFrame(
            $sessionTokenHash === null ? $server->clientCandidates() : $server->sessionClientCandidates($sessionTokenHash),
            $message,
            $acceptKey,
            $sessionTokenHash,
            $excludeAcceptKey,
            $excludeSessionTokenHash,
            $subscriptionDestination,
        );
    }

    /**
     * @param SignalDispatch $dispatch Original signal and its local delivery authority
     * @param ?BrowserDeliveryTarget $target Exact bounded lookup result for this signal
     * @param DeliveryFrame $message Shared application frame
     * @param ?WebSocketDestination $destination Original subscription guard, if any
     * @return Generator<int, void> Bounded exact-socket checks and admission of the original frame
     */
    private function walkTargetClientFrame(
        SignalDispatch $dispatch, ?BrowserDeliveryTarget $target, DeliveryFrame $message, ?WebSocketDestination $destination,
    ): Generator {
        yield;
        $signal = $dispatch->getSignal();
        $source = $signal?->signalSource;
        $canRetry = $source instanceof PendingPageRefusalSource || $source instanceof PageRerouteRefusalSource;
        while (true) {
            $client = $target?->getClient();
            if ($client === null || ($destination !== null && !Hilos::$sr->isCurrentClientDestination($destination))
                || ($signal !== null && Hilos::$sr?->isSignalApplicable($signal) === false)
                || ($source instanceof PendingPageRefusalSource && !$source->isCurrent())) {
                return;
            }
            $frame = $message;
            if ($source instanceof PageRerouteRefusalSource) {
                $registration = $source->currentRegistration($client->acceptKey);
                if ($registration?->socketDeliveryId === null
                    || !$client->isCurrentPageSubscription($registration->page, $registration->socketDeliveryId)) {
                    return;
                }
                $frame = $message->withPageScope($registration->socketDeliveryId, $source);
            }
            try {
                if ($source instanceof PendingPageRefusalSource || $source instanceof PageRerouteRefusalSource) {
                    if ($client->admitDeliveryFrame($frame) === BrowserDeliveryAdmission::Ended) {
                        if ($source instanceof PendingPageRefusalSource) {
                            $source->complete();
                        }
                        return;
                    }
                } else {
                    $client->sendDeliveryFrame($frame);
                }
            } catch (Throwable $failure) {
                Logger::error("Failed to send message to acceptKey {$client->acceptKey}: " . $failure->getMessage());
                if (!$canRetry || !$failure instanceof InvalidFormatException) {
                    return;
                }
                $canRetry = false;
                yield;
                continue;
            }
            if ($source instanceof PendingPageRefusalSource) {
                $source->admitError();
            }
            $this->releaseRefusedPageHandoff($dispatch, $client);
            return;
        }
    }

    /**
     * @param Generator<int, ?ClientInterface> $clients Captured roster, including stale slots
     * @param DeliveryFrame $message Shared prepared frame
     * @param ?string $acceptKey Target connection, or null for a fan-out
     * @param ?string $sessionTokenHash Included session, or null for every session
     * @param ?string $excludeAcceptKey Excluded connection
     * @param ?string $excludeSessionTokenHash Excluded session
     * @param ?WebSocketDestination $subscriptionDestination Exact original subscription, if any
     * @return Generator<int, void> One visited slot after the initial effect-free yield
     */
    private function walkClientFrame(
        Generator $clients,
        DeliveryFrame $message,
        ?string $acceptKey,
        ?string $sessionTokenHash,
        ?string $excludeAcceptKey,
        ?string $excludeSessionTokenHash,
        ?WebSocketDestination $subscriptionDestination,
    ): Generator {
        yield;
        foreach ($clients as $client) {
            if ($client instanceof WebSocketClient
                && ($acceptKey === null || $client->acceptKey === $acceptKey)
                && ($subscriptionDestination === null || Hilos::$sr->isCurrentClientDestination($subscriptionDestination))
                && ($excludeAcceptKey === null || $client->acceptKey !== $excludeAcceptKey)
                && ($sessionTokenHash === null || ($client->sessionTokenHash !== null
                    && hash_equals($sessionTokenHash, $client->sessionTokenHash)))
                && ($excludeSessionTokenHash === null || $client->sessionTokenHash === null
                    || !hash_equals($excludeSessionTokenHash, $client->sessionTokenHash))) {
                try {
                    $client->sendDeliveryFrame($message);
                    if ($acceptKey !== null) {
                        return;
                    }
                } catch (Throwable $failure) {
                    Logger::error("Failed to send message to acceptKey {$client->acceptKey}: " . $failure->getMessage());
                }
            }
            yield;
        }
    }

    /**
     * By-session reassessment collects its original keys across portions and announces
     * only the complete set. The index also visits original unfinished handshakes.
     *
     * @param WebSocketServer $server Browser server that holds the session
     * @param string $sessionTokenHash Session being reassessed
     * @return Generator<int, void, void, list<string>> One indexed visit per step; complete keys at the end
     */
    private function sessionAcceptKeyCandidates(WebSocketServer $server, string $sessionTokenHash): Generator
    {
        return $this->walkSessionAcceptKeys($server->sessionClientCandidates($sessionTokenHash), $sessionTokenHash);
    }

    /**
     * @param Generator<int, ?ClientInterface> $clients Indexed session members and original unfinished handshakes
     * @param string $sessionTokenHash Included session
     * @return Generator<int, void, void, list<string>> Whole key set, without exposing a partial announcement
     */
    private function walkSessionAcceptKeys(Generator $clients, string $sessionTokenHash): Generator
    {
        $acceptKeys = [];
        yield;
        foreach ($clients as $client) {
            if ($client instanceof WebSocketClient && $client->sessionTokenHash !== null
                && hash_equals($sessionTokenHash, $client->sessionTokenHash)) {
                $acceptKeys[] = $client->acceptKey;
            }
            yield;
        }
        return $acceptKeys;
    }

    /**
     * Update user subscriptions based on signal type
     *
     * Updates subscriptions in Hilos::$sr for subscribe/unsubscribe/update_subscription signals.
     * This must be called BEFORE routing, as routing may depend on current subscriptions.
     *
     * An update aimed at a subscription the client does not hold is logged and dropped:
     * the signal arrives from the browser, so it must not escape into the daemon loop.
     * Only the three subscription exceptions are contained here - a broader catch would
     * hide real router failures.
     *
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param SignalDTO $signal Signal DTO
     * @throws EnvException When locating the replaced subscription's agent reads cluster configuration and it is invalid
     * @throws InvalidArgumentException When the unsubscribe of a replaced subscription cannot be named
     * @throws InvalidFormatException When a pending recovery address is malformed
     * @throws Throwable When abandoning the replaced subscription fails during retained cleanup
     */
    protected function updateSubscriptions(SignalDispatch $dispatch, SignalDTO $signal): void
    {
        foreach ($this->walkSubscriptionPreparation($dispatch, $signal) as $_) {
        }
    }

    /**
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param SignalDTO $signal Subscription envelope
     * @return Generator<int, void> Inherited framework phases, or one existing project callback
     * @throws EnvException When a replaced subscription cannot locate its agent
     * @throws InvalidArgumentException When an unsubscribe cannot be named
     * @throws InvalidFormatException When a pending recovery address is malformed
     */
    private function subscriptionPreparation(SignalDispatch $dispatch, SignalDTO $signal): Generator
    {
        if (static::USE_SUBSCRIPTION_CALLBACK) {
            $this->updateSubscriptions($dispatch, $signal);
            yield;
            return;
        }
        yield from $this->walkSubscriptionPreparation($dispatch, $signal);
    }

    /**
     * Addresses the previous subscription's release before writing the new record.
     *
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param SignalDTO $signal Subscription envelope
     * @return Generator<int, void> One-time subscription preparation, including an old-owner physical lookup
     * @throws EnvException When locating a replaced subscription reads invalid cluster configuration
     * @throws InvalidArgumentException When its unsubscribe cannot be named
     * @throws InvalidFormatException When a pending recovery address is malformed
     */
    private function walkSubscriptionPreparation(SignalDispatch $dispatch, SignalDTO $signal): Generator
    {
        yield;
        $signalType = $signal->signalType->getType();
        $signalName = $signal->signalName->getName();

        switch ($signalType) {
            case SignalTypeConstants::PAGE_SUBSCRIBE:
                if (!($signal->data instanceof WebSocketPageSubscribeSignalDTO)) {
                    return;
                }
                $page = $signal->data->page ?? $signalName;
                $address = $this->settledPageAgentAddress($page, $signal->data->acceptKey, $signal->data->params);
                $original = yield from $this->unsubscribeReplacedPageDelivery($dispatch, $signal->data->acceptKey, $page, $address);
                if (!$original->isCurrent()) {
                    $dispatch->cancel();
                    return;
                }
                Hilos::$sr->subscribeToPage($page, $signal->data);
                $identityRouted = $signal->data->deliveryId !== null
                    && Hilos::$sr->pageAgentIndexRoute($page)?->source?->followsConnectionIdentity() === true;
                if ($identityRouted) {
                    // Release may have yielded while the master's connection row changed.
                    $identity = PageHandoffIdentity::current($signal->data->acceptKey);
                    $address = $this->settledPageAgentAddress($page, $signal->data->acceptKey, $signal->data->params);
                }
                if ($address !== null) {
                    Hilos::$sr->bindPageAgent(
                        $signal->data->acceptKey,
                        $page,
                        $address->agentType,
                        $address->agentIndex,
                        $address->agentNode,
                    );
                }
                if ($identityRouted) {
                    if ($identity === null) {
                        $this->answerStartRefusedSubscription($signal);
                        $dispatch->cancel();
                        return;
                    }
                    $dispatch->replaceSignal(new SignalDTO(
                        $signal->signalSource, $signal->signalType, $signal->signalName, $signal->data,
                        [...$signal->meta, ...$identity->toMeta()],
                    ));
                }
                break;

            // A re-decision can hand the live subscription to the owner selected by the
            // connection's confirmed identity. The browser stays on the same page.
            case SignalTypeConstants::PAGE_ACCESS_REASSESS:
                if (!($signal->data instanceof WebSocketPageSubscribeSignalDTO)) {
                    return;
                }
                $reassessedPage = $signal->data->page ?? $signalName;
                // A re-decision is built from a WORKER's mirror of the subscriptions
                // ({@see PageAccessReassessment::sweepThisWorker()}), so it can name a page this
                // connection has already navigated away from. Re-addressing on it would take the
                // page the connection IS on away from the agent serving it and point that record
                // at the agent of the page it left - a live page dead with nothing to notice it.
                $subscription = Hilos::$sr->pageSubscription($signal->data->acceptKey);
                if ($subscription?->page !== $reassessedPage) {
                    return;
                }
                if (Hilos::$sr->pageAgentIndexRoute($reassessedPage)?->source?->followsConnectionIdentity() === true) {
                    yield from $this->prepareIdentityPageReassessment(
                        $dispatch, $signal, new PageSubscriptionContext(Hilos::$sr, $signal->data->acceptKey, $subscription),
                    );
                    break;
                }
                $reassessedAddress = $this->settledPageAgentAddress(
                    $reassessedPage,
                    $signal->data->acceptKey,
                    $signal->data->params,
                );
                if ($reassessedAddress !== null) {
                    $original = yield from $this->unsubscribeReplacedPageDelivery(
            $dispatch,
                        $signal->data->acceptKey, $reassessedPage, $reassessedAddress,
                    );
                    if (!$original->isCurrent()) {
                        $dispatch->cancel();
                        return;
                    }
                    Hilos::$sr->bindPageAgent(
                        $signal->data->acceptKey,
                        $reassessedPage,
                        $reassessedAddress->agentType,
                        $reassessedAddress->agentIndex,
                        $reassessedAddress->agentNode,
                    );
                }
                break;

            case SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION:
                if (!($signal->data instanceof WebSocketPageUpdateSubscriptionSignalDTO)) {
                    return;
                }
                $updatedPage = $signal->data->page ?? $signalName;
                try {
                    Hilos::$sr->updatePageSubscription($updatedPage, $signal->data);
                } catch (PageSubscriptionMismatchException | PageSubscriptionNotFoundException $e) {
                    Logger::error("Dropped {$signalType} for page '{$updatedPage}': {$e->getMessage()}");
                    return;
                }
                break;

            case SignalTypeConstants::PAGE_UNSUBSCRIBE:
                // The registry entry itself is dropped after routing, by
                // {@see forgetSubscriptionsAfterRouting()}: it is what names the addressee.
                if ($signal->data instanceof WebSocketPageUnsubscribeSignalDTO) {
                    $acceptKey = $signal->data->acceptKey;
                    $previous = Hilos::$sr->pageSubscription($acceptKey);
                    if ($previous?->page === $signalName && $previous->deliveryId !== null) {
                        $dispatch->replaceSignal(new SignalDTO(
                            $signal->signalSource, $signal->signalType, $signal->signalName, $signal->data,
                            [...$signal->meta, WebSocketPageSubscribeSignalDTO::DELIVERY_ID => $previous->deliveryId],
                        ));
                    }
                }
                break;

            // GROUP_SUBSCRIBE is deliberately absent: the master no longer writes a membership off
            // the client frame. It knows neither who is behind the socket nor the full name that
            // identity builds, and it may not read a session to find out - so the worker that owns
            // the group judges the join and tells the master what to record
            // ({@see WorkerClient::handleGroupJoinMessage()}). Leaving the write here would also
            // make the default of DENY meaningless: the connection would already be on the
            // fan-out list while its verdict was still being taken (HIL-721).
            case SignalTypeConstants::GROUP_UPDATE_SUBSCRIPTION:
            case SignalTypeConstants::GROUP_UNSUBSCRIBE:
                yield from $this->prepareGroupSubscriptionOperation($dispatch, $signal);
                break;
        }
    }

    /**
     * Only an unchanged absent lookup keeps the requested name for its existing worker refusal.
     * Capture remaining authority after the operation's own mutation, without an intervening yield.
     *
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param SignalDTO $signal Original group update or unsubscribe
     * @return Generator<int, void> Bounded original name lookup and one local preparation
     */
    private function prepareGroupSubscriptionOperation(SignalDispatch $dispatch, SignalDTO $signal): Generator
    {
        $update = $signal->signalType->getType() === SignalTypeConstants::GROUP_UPDATE_SUBSCRIPTION;
        if (($update && !$signal->data instanceof WebSocketGroupUpdateSubscriptionSignalDTO)
            || (!$update && !$signal->data instanceof WebSocketGroupUnsubscribeSignalDTO)) {
            return;
        }
        $acceptKey = $signal->data->acceptKey;
        $requested = $signal->data->group ?? $signal->signalName->getName();
        $router = Hilos::$sr;
        $revision = $router->groupSubscriptionRevision($acceptKey);
        $group = yield from $router->groupSubscriptionNameCandidates($acceptKey, $requested);
        if (Hilos::$sr !== $router || ($group === null && $router->groupSubscriptionRevision($acceptKey) !== $revision)) {
            $dispatch->cancel();
            return;
        }
        if ($update) {
            try {
                $router->updateGroupSubscription($group ?? $requested, $signal->data);
            } catch (GroupSubscriptionNotFoundException $e) {
                Logger::error("Dropped {$signal->signalType->getType()} for group '" . ($group ?? $requested) . "': {$e->getMessage()}");
            }
        } else {
            $router->unsubscribeFromGroup($group ?? $requested, $signal->data);
        }
        $dispatch->groupOperation = $router->groupOperationAuthority($acceptKey, $requested, $group);
    }

    /**
     * @param string $acceptKey Connection whose identity source changed
     * @return ?PageSubscriptionContext Open page that opts into identity-driven answers
     */
    private function identityPageSubscription(string $acceptKey): ?PageSubscriptionContext
    {
        $router = Hilos::$sr;
        $subscription = $router?->pageSubscription($acceptKey);
        if ($subscription === null || $router->pageAgentIndexRoute($subscription->page)?->source?->followsConnectionIdentity() !== true) {
            return null;
        }

        return new PageSubscriptionContext($router, $acceptKey, $subscription);
    }

    /**
     * @param PageSubscriptionContext $original Exact subscription affected by the connection fact
     * @throws InvalidArgumentException When its reassessment cannot be named
     */
    private function queueIdentityPageReassessment(PageSubscriptionContext $original): void
    {
        $subscription = $original->subscription;
        $original->router->queueSignal(
            new PageReassessmentSource(SignalSource::RT, $original, identityChanged: true),
            new SignalType(SignalTypeConstants::PAGE_ACCESS_REASSESS),
            new SignalName($subscription->page),
            new WebSocketPageSubscribeSignalDTO($original->acceptKey, $subscription->page, $subscription->params),
        );
    }

    /**
     * Addresses the previous owner's exact release before handing the page to the new owner.
     * When both owners share a worker, it retires any remaining older mirror
     * before the new owner's hook. A rights re-decision at the existing address keeps its records.
     *
     * @param SignalDispatch $dispatch Delivery whose envelope will name its authorized subscription
     * @param SignalDTO $signal Original re-decision, including its analytics metadata
     * @param PageSubscriptionContext $original Live subscription when the re-decision was prepared
     * @return Generator<int, void> Ordered release and bind before ordinary destination delivery
     * @throws EnvException When the old owner's placement reads invalid cluster configuration
     * @throws InvalidArgumentException When the release or reassessment cannot be named
     * @throws InvalidFormatException When a pending recovery address is malformed
     */
    private function prepareIdentityPageReassessment(SignalDispatch $dispatch, SignalDTO $signal, PageSubscriptionContext $original): Generator
    {
        $subscription = $original->subscription;
        $acceptKey = $original->acceptKey;
        $page = $subscription->page;
        $router = $original->router;
        $address = $this->settledPageAgentAddress($page, $acceptKey, $subscription->params);
        $identity = PageHandoffIdentity::current($acceptKey);
        if ($address === null || $identity === null) {
            $dispatch->cancel();
            return;
        }

        $ownerChanged = $subscription->agentType !== $address->agentType || $subscription->agentIndex !== $address->agentIndex;
        $identityChanged = $signal->signalSource instanceof PageReassessmentSource && $signal->signalSource->identityChanged;
        $source = $signal->signalSource->getSource();
        $request = new WebSocketPageSubscribeSignalDTO($acceptKey, $page, $subscription->params);
        $renew = $identityChanged && $subscription->deliveryId !== null;
        if ($ownerChanged || $renew) {
            yield from $this->replacedPageDelivery($dispatch, $original, $page, $address, releaseSameOwner: $renew);
            if (!$original->isCurrent() || $identity != PageHandoffIdentity::current($acceptKey)) {
                $dispatch->cancel();
                return;
            }
            if ($subscription->deliveryId !== null) {
                $request = $this->deliveryClient($dispatch, $acceptKey)?->beginPageHandoff(
                    $page, $subscription->params, $subscription->deliveryId,
                );
                if ($request === null) {
                    $dispatch->cancel();
                    return;
                }
                $pending = $this->pendingPageIndex()->get($acceptKey, $subscription->deliveryId);
                if ($pending !== null) {
                    $this->settlePendingPageDelivery($pending);
                }
                $router->subscribeToPage($page, $request);
            }
            $router->bindPageAgent($acceptKey, $page, $address->agentType, $address->agentIndex);
            $source = SignalSource::DAEMON;
        } elseif ($subscription->deliveryId !== null
            && $this->pendingPageIndex()->get($acceptKey, $subscription->deliveryId)?->handoff === true) {
            $dispatch->cancel();
            return;
        }

        $dispatch->replaceSignal(new SignalDTO(
            new PageReassessmentSource($source, new PageSubscriptionContext($router, $acceptKey, $router->pageSubscription($acceptKey))),
            $signal->signalType,
            new SignalName($page),
            $request,
            [...$signal->meta, ...$identity->toMeta()],
        ));
    }

    /**
     * Resolves which agent instance serves a subscription to one page.
     *
     * Null for a page that declares no per-instance route: it is served by its agent type,
     * nothing is bound, and routing takes the path it always took. A page that declares one
     * resolves to the instance named by its source, or - when the source names nothing usable -
     * to the fallback agent the page itself declared, which then answers the client the way any
     * page agent does. The master never answers a client itself.
     *
     * The value form matches what an indexed agent signal accepts for its index
     * ({@see SignalRouter}): a positive int or a non-empty string. Whether the row behind that
     * index exists is not asked here - the master must not read the database, and the ordinary
     * DB_EXISTS guards ask it inside the agent. Topology is read through the router, which is
     * where the project facade is named.
     *
     * @param string $page Page the subscription names
     * @param string $acceptKey Connection holding the subscription
     * @param array<string, mixed> $params Subscription params
     * @return ?PageAgentAddress Address to bind, the pending state, or null when the page is not per-instance
     */
    private function resolvePageAgentAddress(string $page, string $acceptKey, array $params): ?PageAgentAddress
    {
        $route = Hilos::$sr->pageAgentIndexRoute($page);
        if ($route === null) {
            return null;
        }

        $value = match ($route->source) {
            PageAgentIndexSource::PARAM => $route->param === null ? null : ($params[$route->param] ?? null),
            PageAgentIndexSource::NODE_PARAM => $route->param === null ? null : ($params[$route->param] ?? null),
            PageAgentIndexSource::SESSION_USER, PageAgentIndexSource::SESSION_USER_OR_GUEST => $this->sessionUserIndexValue($acceptKey),
        };

        if ($value instanceof PageAgentAddress) {
            return $value;
        }

        $agentIndex = self::pageAgentIndexValue($value);

        if ($route->source === PageAgentIndexSource::NODE_PARAM) {
            if ($agentIndex === null) {
                return PageAgentAddress::to($route->fallbackAgentType, null);
            }

            $cluster = Hilos::$cluster;
            $localNodeId = $cluster?->localNodeId() ?? StateHilosClusterNode::STANDALONE_NODE_ID;
            if ($agentIndex === $localNodeId
                || ($cluster?->isEnabled() === true && $cluster->registry()->isOnline($agentIndex))) {
                return PageAgentAddress::toNode($this->pageAgentTypeFor($page, $route->fallbackAgentType), $agentIndex);
            }

            return PageAgentAddress::to($route->fallbackAgentType, null);
        }

        return $agentIndex === null
            ? PageAgentAddress::to($route->fallbackAgentType, null)
            : PageAgentAddress::to($this->pageAgentTypeFor($page, $route->fallbackAgentType), $agentIndex);
    }

    /**
     * Reads a raw value as the instance index it names, or as naming none.
     *
     * The one definition of the form, shared by the resolution that addresses a subscription
     * and by the veto that keeps an update from moving it: two readings of "which instance is
     * this" would eventually disagree, and the disagreement would show up as a subscription
     * addressed to one instance while the client is shown another. The form itself is the one
     * an indexed agent signal accepts for its index field ({@see SignalRouter}).
     *
     * @param mixed $value Raw value carried by a subscription param or read off the connection
     * @return ?string Index as it is addressed, or null when the value names no instance
     */
    private static function pageAgentIndexValue(mixed $value): ?string
    {
        return match (true) {
            is_int($value) && $value > 0 => (string) $value,
            is_string($value) && $value !== '' => $value,
            default => null,
        };
    }

    /**
     * Resolves an address fit to be written onto a subscription record.
     *
     * Everything that mutates a record goes through here rather than through
     * {@see resolvePageAgentAddress()} directly, so a pending address can never be bound. A
     * pending one only ever reaches this point once its wait is over
     * ({@see probeIdentitySignals()}), and an identity that never arrived is answered the same
     * way an absent one is: the page's fallback agent takes the subscription and refuses, or
     * serves, the client itself.
     *
     * @param string $page Page the subscription names
     * @param string $acceptKey Connection holding the subscription
     * @param array<string, mixed> $params Subscription params
     * @return ?PageAgentAddress Settled address to bind, or null when the page is not per-instance
     */
    private function settledPageAgentAddress(string $page, string $acceptKey, array $params): ?PageAgentAddress
    {
        $address = $this->resolvePageAgentAddress($page, $acceptKey, $params);
        if ($address === null || !$address->pending) {
            return $address;
        }

        $route = Hilos::$sr->pageAgentIndexRoute($page);

        return $route === null ? null : PageAgentAddress::to($route->fallbackAgentType, null);
    }

    /**
     * Reads the durable user behind a connection out of the master's own runtime copy.
     *
     * The very seam the access guards are judged through ({@see BrowserContext::connectionIdentity}),
     * so what the router is allowed to look at stays one row of one connection - the master reads
     * no database and keeps no second copy of who a person is.
     *
     * @param string $acceptKey Connection holding the subscription
     * @return int|PageAgentAddress|null User id, the pending address when the identity has not arrived, null for a guest
     */
    private function sessionUserIndexValue(string $acceptKey): int|PageAgentAddress|null
    {
        $identity = Hilos::$browser?->connectionIdentity($acceptKey);
        if ($identity === null) {
            return null;
        }

        return $identity->pending ? PageAgentAddress::pending() : $identity->userId;
    }

    /**
     * Names the agent type that serves a page, falling back to what the page declared for the
     * case where no instance can be named.
     *
     * @param string $page Page the subscription names
     * @param string $fallbackAgentType Agent type the page declared for an undeterminable instance
     * @return string Agent type to address
     */
    private function pageAgentTypeFor(string $page, string $fallbackAgentType): string
    {
        $agentType = Hilos::$sr->getPageSubscriptionAgentType($page);

        return is_string($agentType) && $agentType !== '' ? $agentType : $fallbackAgentType;
    }

    /**
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param string $acceptKey Original connection
     * @param string $page Next page
     * @param ?PageAgentAddress $address Next resolved page owner
     * @return Generator<int, void, void, PageSubscriptionContext> Captured original record after its old-owner delivery
     * @throws EnvException When its placement reads invalid cluster configuration
     * @throws InvalidArgumentException When its unsubscribe cannot be named
     * @throws InvalidFormatException When a pending recovery address is malformed
     */
    private function unsubscribeReplacedPageDelivery(SignalDispatch $dispatch, string $acceptKey, string $page, ?PageAgentAddress $address): Generator
    {
        $router = Hilos::$sr;
        return $this->replacedPageDelivery($dispatch, new PageSubscriptionContext($router, $acceptKey, $router->pageSubscription($acceptKey)),
            $page, $address);
    }

    /**
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param PageSubscriptionContext $original Original routing and subscription incarnation
     * @param string $page Next page
     * @param ?PageAgentAddress $address Next resolved page owner
     * @param bool $releaseSameOwner Whether a new token retires the old one at the same logical agent
     * @param ?Closure(): Generator<int, void, mixed, bool> $nodeRerouteCurrent Exact node reroute authority, including its own settlement
     * @return Generator<int, void, void, PageSubscriptionContext> Original context, including an abandoned lifetime
     * @throws EnvException When the old-owner placement reads invalid cluster configuration
     * @throws InvalidArgumentException When its unsubscribe cannot be named
     * @throws InvalidFormatException When a pending recovery address is malformed
     */
    private function replacedPageDelivery(
        SignalDispatch $dispatch,
        PageSubscriptionContext $original,
        string $page,
        ?PageAgentAddress $address,
        bool $releaseSameOwner = false,
        ?Closure $nodeRerouteCurrent = null,
    ): Generator {
        yield;
        $previous = $nodeRerouteCurrent === null
            ? ($original->isCurrent() ? $original->subscription : null)
            : $original->currentRecoveryRegistration();
        $previousAgent = $previous === null ? null : $original->router->pageServingAgent($previous);
        if ($previousAgent === null || ($nodeRerouteCurrent !== null && !(yield from $nodeRerouteCurrent()))) {
            return $original;
        }

        $nextAgent = $address !== null
            ? $original->router->pageServingAgent(new PageSubscription(
                $page, [], $address->agentType, $address->agentIndex, $address->agentNode,
            ))
            : $original->router->pageServingAgent(new PageSubscription($page));
        if (!$releaseSameOwner && $nextAgent !== null && self::samePageAgent($previousAgent, $nextAgent)) {
            return $original;
        }

        if ($previous->deliveryId !== null) {
            $pages = $this->pendingPageIndex();
            $pending = $pages->get($original->acceptKey, $previous->deliveryId);
            $sourceId = $pending === null || $nodeRerouteCurrent === null ? null : $pages->sourceId($pending);
            $releasePending = $pending !== null && ($sourceId === null || !$pages->hasNodeRefusal($sourceId));
            if ($pending?->handoff
                || $original->router->pageAgentIndexRoute($previous->page)?->source?->followsConnectionIdentity() === true) {
                $nodeId = $pending?->handoff ? $pending->nodeId : $previous->handoffServingNode;
                if ($nodeId !== null && $releasePending) {
                    $this->settlePendingPageDelivery($pending);
                }
                $this->sendPageHandoffRelease(
                    $previousAgent->agentType,
                    $previousAgent->agentIndex,
                    $nodeId,
                    $original->acceptKey,
                    $previous->page,
                    $previous->deliveryId,
                );
                return $original;
            }
            if ($releasePending) {
                $this->settlePendingPageDelivery($pending);
            }
        } elseif ($nodeRerouteCurrent === null) {
            yield from $this->whileSubscriptionCurrent($original,
                $this->pendingPageRecovery($dispatch, acceptKey: $original->acceptKey, page: $previous->page));
        }
        $workerServer = $this->findWorkerServer();
        if ($workerServer === null || ($nodeRerouteCurrent === null ? !$original->isCurrent() : !(yield from $nodeRerouteCurrent()))) {
            return $original;
        }

        yield from $this->whileSubscriptionCurrent($original, $this->agentDestinationDelivery(
            $dispatch,
            $workerServer,
            $this->findPeerServer(),
            $original->router->placeAgentDestination($previousAgent),
            $this->pageHandoffRelease($original->acceptKey, $previous->page, $previous->deliveryId),
        ), $nodeRerouteCurrent);
        return $original;
    }

    /**
     * The physical cursor starts with an effect-free yield and performs one existing step per next().
     * Recheck the original record before each step, including the step that sends the frame.
     *
     * @param PageSubscriptionContext $original Exact original subscription lifetime
     * @param Generator<int, void> $work Existing bounded recovery or delivery continuation
     * @param ?Closure(): Generator<int, void, mixed, bool> $nodeRerouteCurrent Whether a node reroute can still run after settlement
     * @return Generator<int, void> Physical steps while the original routing lifetime still holds
     */
    private function whileSubscriptionCurrent(PageSubscriptionContext $original, Generator $work, ?Closure $nodeRerouteCurrent = null): Generator
    {
        while (($nodeRerouteCurrent === null ? $original->isCurrent() : (yield from $nodeRerouteCurrent())) && $work->valid()) {
            yield;
            if ($nodeRerouteCurrent === null ? !$original->isCurrent() : !(yield from $nodeRerouteCurrent())) {
                return;
            }
            $work->next();
        }
    }

    /**
     * @param AgentAddressedDestination $left First agent address
     * @param AgentAddressedDestination $right Second agent address
     * @return bool Whether both addresses name the same replica or placed instance
     */
    private static function samePageAgent(AgentAddressedDestination $left, AgentAddressedDestination $right): bool
    {
        return $left->agentType === $right->agentType
            && $left->agentIndex === $right->agentIndex
            && ($left instanceof RemoteAgentDestination ? $left->nodeId : null)
                === ($right instanceof RemoteAgentDestination ? $right->nodeId : null);
    }

    /**
     * Refuses a subscription update that would move the connection to a different instance.
     *
     * Another instance is another page, and a page change arrives as a subscribe. The
     * refusal is a veto on the whole signal and not only on the record: a frame let through
     * is applied on the far side, where the accepted params settle into the subscription
     * record and the page is re-rendered from them
     * ({@see PageSignalRouter::dispatchPageUpdateSubscription}).
     * Keeping the record and delivering the frame would leave the master addressing one
     * instance while the client is shown another - a disagreement nothing later resolves.
     *
     * @param SignalDTO $signal Signal about to be routed
     * @return bool Whether the signal was refused instead of routed
     */
    private function refusePageInstanceMove(SignalDTO $signal): bool
    {
        if ($signal->signalType->getType() !== SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION) {
            return false;
        }

        $data = $signal->data;
        if (!$data instanceof WebSocketPageUpdateSubscriptionSignalDTO) {
            return false;
        }

        $page = $data->page ?? $signal->signalName->getName();
        $route = Hilos::$sr->pageAgentIndexRoute($page);
        if ($route === null || !in_array($route->source, [PageAgentIndexSource::PARAM, PageAgentIndexSource::NODE_PARAM], true)
            || $route->param === null) {
            return false;
        }

        if (!array_key_exists($route->param, $data->params)) {
            return false;
        }

        $subscription = Hilos::$sr->pageSubscription($data->acceptKey);
        if ($subscription === null || $subscription->page !== $page) {
            return false;
        }

        // Judged on the index the two param sets NAME, not on the raw values: a subscription
        // that named no instance is served by the fallback agent, and an update handing it one
        // moves it just as surely as an update handing it a different one. Both sides are read
        // through the one form the address is resolved by, so a value that names nothing on
        // either side moves nothing and is let through.
        $current = self::pageAgentIndexValue($subscription->params[$route->param] ?? null);
        $updated = self::pageAgentIndexValue($data->params[$route->param]);
        if ($current === $updated) {
            return false;
        }

        Logger::error(
            "Refused page_update_subscription for page '{$page}': it would move the subscription"
            . ' from ' . ($current === null ? 'no instance' : "instance '{$current}'")
            . ' to ' . ($updated === null ? 'no instance' : "instance '{$updated}'")
            . ' - another instance is another page and arrives as a subscribe',
        );

        return true;
    }

    /**
     * Notifies the original page owner before forgetting the subscription. A page bound to an
     * instance keeps that address; a page served by type keeps its declared fallback owner.
     * Already addressed lifecycle destinations are skipped to avoid a duplicate close.
     *
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param WorkerServer $workerServer Worker transport
     * @param SignalDTO $signal Original connection-close envelope
     * @param list<AgentAddressedDestination> $agentsDelivered Already addressed destinations
     * @return Generator<int, void> Bounded deduplication and exact page-owner delivery before forgetting the subscription
     * @throws EnvException When page-owner placement configuration is invalid
     */
    private function connectionCloseDelivery(
        SignalDispatch $dispatch,
        WorkerServer $workerServer,
        SignalDTO $signal,
        array $agentsDelivered,
    ): Generator {
        yield;
        if ($signal->signalType->getType() !== SignalTypeConstants::CONNECTION_CLOSE) {
            return;
        }

        $data = $signal->data;
        if (!$data instanceof WebSocketCloseSignalDTO || $data->acceptKey === '') {
            return;
        }

        $subscription = Hilos::$sr->pageSubscription($data->acceptKey);
        $servingAgent = $subscription === null ? null : Hilos::$sr->pageServingAgent($subscription);
        if ($servingAgent === null) {
            return;
        }

        foreach ($agentsDelivered as $delivered) {
            if ($subscription->agentNode === null
                ? ($delivered->agentType === $servingAgent->agentType
                    && $delivered->agentIndex === $servingAgent->agentIndex)
                : self::samePageAgent($delivered, $servingAgent)) {
                return;
            }
            yield;
        }

        yield from $this->agentDestinationDelivery(
            $dispatch,
            $workerServer,
            $this->findPeerServer(),
            Hilos::$sr->placeAgentDestination($servingAgent),
            $signal,
        );
    }

    /**
     * Drops the subscription records a routed signal has ended.
     *
     * Runs after routing and not before it, which is the whole point: the record carries the
     * address the unsubscribe has to reach, and a record removed first takes that address with
     * it (HIL-627).
     *
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param SignalDTO $signal Signal just routed
     */
    private function forgetSubscriptionsAfterRouting(SignalDispatch $dispatch, SignalDTO $signal): void
    {
        $data = $signal->data;

        if ($signal->signalType->getType() === SignalTypeConstants::PAGE_UNSUBSCRIBE
            && $data instanceof WebSocketPageUnsubscribeSignalDTO
        ) {
            $deliveryId = $signal->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID] ?? null;
            if (is_string($deliveryId)) {
                if (Hilos::$sr->pageSubscription($data->acceptKey)?->deliveryId !== $deliveryId) {
                    return;
                }
                $this->cancelPendingPageDeliveries($dispatch, $data->acceptKey, $signal->signalName->getName(), cancelSocket: false);
            } else {
                $this->cancelPendingPageDeliveries($dispatch, $data->acceptKey, $signal->signalName->getName());
            }
            Hilos::$sr->unsubscribeFromPage($signal->signalName->getName(), $data);

            return;
        }

        if ($signal->signalType->getType() === SignalTypeConstants::CONNECTION_CLOSE
            && $data instanceof WebSocketCloseSignalDTO
            && $data->acceptKey !== ''
        ) {
            $this->cancelPendingPageDeliveries($dispatch, $data->acceptKey);
            Hilos::$sr->unsubscribeFromAll($data->acceptKey);
        }
    }

    /**
     * Forgets undelivered command or HTTP frames, including those a start report already released.
     *
     * Silently, unlike every other way a hold ends: the refusal the other endings write is
     * addressed to the caller, and here the caller is precisely what has gone. A page's held
     * subscribe is dropped the same way and for the same reason
     * ({@see cancelPendingPageDeliveries()}).
     *
     * @param string $correlationId Correlation id of the request that was given up on
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     */
    private function dropParkedCommandSignals(string $correlationId, ?SignalDispatch $origin = null): void
    {
        $this->signalDispatcher()->dropParkedCommandSignals($correlationId, $origin);
    }

    /**
     * Holds a subscription signal whose address cannot be resolved until the identity arrives.
     *
     * Only a page whose instance IS the person behind the connection can be undecidable this
     * way, so every other signal passes straight through and nothing about their timing changes.
     * A held signal keeps its place ahead of the queue when it is released
     * ({@see probeIdentitySignals()}).
     *
     * @param SignalDTO $signal Signal about to be routed
     * @return bool Whether the signal was held instead of routed
     */
    private function parkUntilIdentified(SignalDTO $signal): bool
    {
        $signalType = $signal->signalType->getType();
        if ($signalType !== SignalTypeConstants::PAGE_SUBSCRIBE
            && $signalType !== SignalTypeConstants::PAGE_ACCESS_REASSESS
        ) {
            return false;
        }

        $data = $signal->data;
        if (!$data instanceof WebSocketPageSubscribeSignalDTO) {
            return false;
        }

        $page = $data->page ?? $signal->signalName->getName();
        $address = $this->resolvePageAgentAddress($page, $data->acceptKey, $data->params);
        $waitsForConfirmedRow = $data->deliveryId !== null
            && Hilos::$sr->pageAgentIndexRoute($page)?->source?->followsConnectionIdentity() === true
            && PageHandoffIdentity::current($data->acceptKey) === null;
        if (!$waitsForConfirmedRow && $address?->pending !== true) {
            return false;
        }

        if ($signalType === SignalTypeConstants::PAGE_ACCESS_REASSESS && !$signal->signalSource instanceof PageReassessmentSource) {
            $identityPage = $this->identityPageSubscription($data->acceptKey);
            if ($identityPage?->subscription?->page === $page) {
                $signal = new SignalDTO(new PageReassessmentSource($signal->signalSource->getSource(), $identityPage),
                    $signal->signalType, $signal->signalName, $signal->data, $signal->meta);
            } elseif (Hilos::$sr->pageAgentIndexRoute($page)?->source?->followsConnectionIdentity() === true) {
                return false;
            }
        }
        $this->signalDispatcher()->parkIdentitySignal($signal, $data->acceptKey, $page);

        return true;
    }

    /**
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param SignalDTO $signal Signal the walk was delivering
     * @param string $agentId Agent it waits for
     * @param bool $awaitingPlacement Whether the wait is for a placement verdict rather than a start here
     * @param bool $localOnly Whether the frame arrived already addressed over the peer mesh
     * @param bool $awaitingResume Whether the frame is a connection's close waiting for the lift to bring its agent back
     * @param bool $awaitingPlacementOrder Whether the leader's order to start the agent here has not arrived
     * @return AgentDeliveryOutcome Held, or the terminal outcome already handled at admission
     * @throws LogicException When a retained obligation changes its addressed agent
     * @throws EnvException When held-agent discovery reads invalid placement configuration
     * @throws EventLoopException When a placement retry deadline cannot be armed
     * @throws InvalidArgumentException When a refusal reply cannot be named
     * @throws InvalidFormatException When a refusal cannot form its envelope
     */
    private function parkUntilAgentUp(
        SignalDispatch $dispatch,
        SignalDTO $signal,
        string $agentId,
        bool $awaitingPlacement = false,
        bool $localOnly = false,
        bool $awaitingResume = false,
        bool $awaitingPlacementOrder = false,
    ): AgentDeliveryOutcome {
        return $this->parkSignalAgent($dispatch, $signal, $agentId,
            $awaitingPlacement, $localOnly, $awaitingResume, $awaitingPlacementOrder);
    }

    /**
     * Holds a frame for one agent that is not up yet, instead of handing it to nobody (HIL-629).
     *
     * Three doors lead here and they wait on different things (HIL-1041, HIL-1208). The local
     * delivery door holds for an agent whose start is under way on this node: that wait ends on a
     * fact the node is going to hear, and a clock over it would answer the asker while the start
     * it is waiting for is still running. The same door holds a connection's close for an agent
     * the protected-mode freeze stopped, until the lift brings it back. The walk holds for an
     * agent no node is known to host and marks the hold as waiting on a placement verdict,
     * because that is the fact that is coming. In every case the frame is let go by
     * the dispatcher's released-agent traversal.
     *
     * @param ?SignalDispatch $dispatch Exact causal owner; null is a root
     * @param SignalDTO $signal Signal the walk was delivering
     * @param string $agentId Agent it waits for
     * @param bool $awaitingPlacement Whether the wait is for a placement verdict rather than a start here
     * @param bool $localOnly Whether the frame arrived already addressed over the peer mesh
     * @param bool $awaitingResume Whether the frame is a connection's close waiting for the lift to bring its agent back
     * @param bool $awaitingPlacementOrder Whether the leader's order to start the agent here has not arrived
     * @return AgentDeliveryOutcome Held, or the terminal outcome already handled at admission
     * @throws LogicException When a retained obligation changes its addressed agent
     * @throws EnvException When held-agent discovery reads invalid placement configuration
     * @throws EventLoopException When a placement retry deadline cannot be armed
     * @throws InvalidArgumentException When a refusal reply cannot be named
     * @throws InvalidFormatException When a refusal cannot form its envelope
     */
    public function parkSignalAgent(
        ?SignalDispatch $dispatch,
        SignalDTO $signal,
        string $agentId,
        bool $awaitingPlacement = false,
        bool $localOnly = false,
        bool $awaitingResume = false,
        bool $awaitingPlacementOrder = false,
    ): AgentDeliveryOutcome {
        return $this->signalDispatcher()->parkSignalAgent($dispatch, $signal, $agentId, $this->findWorkerServer(),
            $awaitingPlacement, $localOnly, $awaitingResume, $awaitingPlacementOrder);
    }

    /** @return AgentSignalHolds Sole payload owner for this master's agent waits */
    public function agentSignalHolds(): AgentSignalHolds
    {
        return $this->signalDispatcher()->agentSignalHolds();
    }

    /** @return IdentitySignalIndex Scalar index over this master's original parked and ready arrays */
    public function identitySignals(): IdentitySignalIndex
    {
        return $this->signalDispatcher()->identitySignals();
    }

    /** @return PendingPageIndex Scalar indexes over the original process-private pending payload ledger */
    private function pendingPageIndex(): PendingPageIndex
    {
        return $this->signalDispatcher()->pendingPageIndex();
    }

    /**
     * The one test for "a start for this agent is under way HERE", asked by the two places that
     * must agree on it: the delivery door, which holds a frame rather than write it behind a start,
     * and the release, which stops waiting on a placement verdict once that agent has turned up
     * starting here.
     *
     * Under way means a start that has not reported yet AND is running: linked to a worker, or
     * waiting for a worker of its type to connect - a monopolistic one raised for it (HIL-998) or
     * a regular one already launched (HIL-1671) - or for its earlier stop report. A start the
     * freeze or a placement gate refuses quietly is neither - and that is the point of asking,
     * because a frame held for one of those would wait on a report nobody is going to send.
     *
     * The reported half of the question is not a formality. An agent that came up long ago is
     * linked to a worker too, and reading the link alone would call its start "under way" forever:
     * the release would then stop waiting on a placement verdict for a frame whose agent is already
     * running and hold it for the life of the process, because the report that lets it go came and
     * went before the frame was ever parked.
     *
     * @param WorkerServer $workerServer Worker server hosting the agents of this node
     * @param string $agentId Agent to ask about
     * @return bool Whether a start for that agent is under way on this node
     */
    public function isAgentStartUnderWay(WorkerServer $workerServer, string $agentId): bool
    {
        if ($this->agentManagerDaemon->isAgentStarted($agentId)) {
            return false;
        }

        return $this->agentManagerDaemon->getAgent($agentId)?->hasWorkerClient() === true
            || $workerServer->isAgentAwaitingWorker($agentId)
            || $workerServer->isAgentAwaitingStopReport($agentId);
    }

    /**
     * @param CommandRequestDTO $request Request admitted by the command server's test:* gate
     * @return CommandReplyDTO Exact current pool snapshot or one refusal
     */
    public function answerUploadPoolTest(CommandRequestDTO $request): CommandReplyDTO
    {
        try {
            if (!NonProductionGate::admitted()) {
                throw new InvalidFormatException('Upload pool test driver requires a non-production environment');
            }
            $test = UploadMemoryTestRequest::fromArray($request->payload);
            if ($this->uploadMemory === null) {
                $this->uploadMemory = new UploadMemoryMaster(sprintf('%s:%d:%s',
                    Hilos::$cluster?->localNodeId() ?? StateHilosClusterNode::STANDALONE_NODE_ID,
                    getmypid(), RandomHelper::secureHex(self::UPLOAD_MASTER_ID_BYTES)));
                $this->uploadMemory->bindOwnerRoster($this->agentManagerDaemon);
                foreach ($this->servers as $server) {
                    if ($server instanceof WorkerServer) {
                        $server->setUploadMemoryPoolSink($this->uploadMemory);
                    } elseif ($server instanceof PeerServer) {
                        $server->setUploadMemoryMaster($this->uploadMemory);
                    }
                }
            }
            if ($test->operation === UploadMemoryTestRequest::LIMIT) {
                $this->uploadMemory->setTestLimit($test->memoryPoolBytes);
            } elseif ($test->operation === UploadMemoryTestRequest::ENQUEUE) {
                $entry = Hilos::appClass()::AGENTS[$test->agentType] ?? null;
                if ($entry === null || !ClusterProbe::isProbe(AgentRegistry::workerClass($entry))) {
                    throw new InvalidFormatException('Upload fixture target must be a registered test probe agent');
                }
                $destination = Hilos::$sr->placeAgentDestination(new AgentDestination($test->agentType, $test->agentIndex));
                $localNodeId = Hilos::$cluster?->localNodeId();
                if ($destination instanceof RemoteAgentDestination) {
                    $started = false;
                    foreach (Hilos::$cluster?->placement()?->placementSnapshot()?->records ?? [] as $record) {
                        if ($record->agentType === $test->agentType && $record->agentIndex === $test->agentIndex
                            && $record->nodeId === $test->targetNodeId && $record->state === PlacementState::Started) {
                            $started = true;
                            break;
                        }
                    }
                    if (!$started || $destination->nodeId !== $test->targetNodeId
                        || $this->findPeerServer()?->uploadSessionToNode($test->targetNodeId) === null) {
                        throw new InvalidFormatException('Upload fixture target has no matching live node');
                    }
                } elseif (!$destination instanceof AgentDestination || $test->targetNodeId !== $localNodeId
                    || !$this->agentManagerDaemon->isAgentStarted($this->agentManagerDaemon->buildAgentId($test->agentType, $test->agentIndex))) {
                    throw new InvalidFormatException('Upload fixture target is not a live agent on that node');
                }
                $this->uploadMemory->enqueueTest($test->targetNodeId, $test->agentType, $test->agentIndex, $test->bytes,
                    function (UploadMemoryTestDelivery $delivery, SignalDTO $signal): void {
                        $workers = $this->findWorkerServer();
                        if ($workers === null) {
                            return;
                        }
                        $destination = Hilos::$sr->placeAgentDestination(new AgentDestination($delivery->agentType, $delivery->agentIndex));
                        if (($destination instanceof RemoteAgentDestination && $destination->nodeId !== $delivery->targetNodeId)
                            || ($destination instanceof AgentDestination && $delivery->targetNodeId !== Hilos::$cluster?->localNodeId())
                            || $destination instanceof UnknownAgentDestination) {
                            return;
                        }
                        $this->deliverToAgentDestination(
                            $this->directSignalDispatch($signal), $workers, $this->findPeerServer(), $destination, $signal,
                        );
                    });
            }

            return CommandReplyDTO::ok($request->correlationId, $this->uploadMemory->inspect());
        } catch (HilosException | RandomException $e) {
            return CommandReplyDTO::error($request->correlationId, $e->getMessage());
        }
    }

    /**
     * The final send door also runs inside nested peer and predecessor continuations.
     *
     * @param SignalDispatch $dispatch Exact original delivery being guarded
     * @throws Throwable When canceling the stale lifetime encounters a disposal failure
     */
    private function guardGroupOperation(SignalDispatch $dispatch): void
    {
        $this->signalDispatcher()->guardGroupOperation($dispatch);
    }

    /**
     * @param SignalDTO $signal Routed envelope about to address an agent
     * @return ?PageSubscription Original subscription whose unsubscribe goes straight to its serving holder
     */
    private function pageHandoffReleaseSubscription(SignalDTO $signal): ?PageSubscription
    {
        if ($signal->signalType->getType() !== SignalTypeConstants::PAGE_UNSUBSCRIBE || !$signal->data instanceof WebSocketPageUnsubscribeSignalDTO) {
            return null;
        }
        $deliveryId = $signal->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID] ?? null;
        $subscription = Hilos::$sr->pageSubscription($signal->data->acceptKey);
        return is_string($deliveryId) && $subscription?->deliveryId === $deliveryId && $subscription->page === $signal->signalName->getName()
            && $subscription->agentType !== null ? $subscription : null;
    }

    /**
     * Reaches one agent wherever the placement lookup says it runs, and reports what came of it.
     *
     * The one path from the master to an addressed agent. It exists because three callers used
     * to have their own: the ordinary destination walk knew all three cases, while the
     * connection-close fan-out and the unsubscribe of a replaced subscription knew only the
     * local one and delivered into this node's workers whatever the answer was (HIL-745). On a
     * follower that reaches workers running no such agent; on a leader it starts a second
     * instance of an entity whose owner already runs elsewhere.
     *
     * Three cases, one per answer the placement gives: an agent here is handed the signal
     * through the worker server, an agent on another node is forwarded over the peer channel,
     * and an agent nobody can place is dropped with a line and no delivery attempt at all - not
     * even a local one, which is the defect that named {@see UnknownAgentDestination} (HIL-670).
     * The peer transport can queue numbered control across a cut. An immediate refusal is
     * logged here and returned to the caller. A sender's handling outcome is described in
     * docs/agents/architecture/transport.md, "The Outcome A Sender Is Owed" (HIL-2363).
     *
     * What it deliberately does NOT do is react. It answers no subscription and asks for no
     * placement, because the right reaction differs by caller: the walk owes an answer to a
     * browser waiting on a subscription, and the two record-driven deliveries owe nobody one -
     * the connection whose close is being fanned out is the very connection that left.
     *
     * An agent of this node that does not come up is the one case written down in here rather
     * than by the caller - the journal line and the project's card are the node's own record,
     * owed whoever asked - and it no longer escapes as an exception: one agent without a worker
     * is that agent's failure, not the loop's (HIL-999).
     *
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param WorkerServer $workerServer Worker server hosting the agents of this node
     * @param ?AgentSignalMesh $mesh Outbound peer port for the cross-node forward, or null when cluster mode is off
     * @param AgentAddressedDestination $destination Agent to reach, already placed
     * @param SignalDTO $signal Signal to deliver
     * @return AgentDeliveryOutcome Delivered, or the reason it reached nobody
     * @throws Throwable When canceling stale group authority or addressing an agent fails
     */
    protected function deliverToAgentDestination(
        SignalDispatch $dispatch,
        WorkerServer $workerServer,
        ?AgentSignalMesh $mesh,
        AgentAddressedDestination $destination,
        SignalDTO $signal,
    ): AgentDeliveryOutcome {
        if ($dispatch->groupOperation !== null && $dispatch->getSignal() === $signal) {
            $this->guardGroupOperation($dispatch);
            if (!$dispatch->hasWork()) {
                return AgentDeliveryOutcome::Delivered;
            }
        }
        $signalType = $signal->signalType->getType();
        $signalName = $signal->signalName->getName();

        $subscription = $this->pageHandoffReleaseSubscription($signal);
        if ($subscription !== null) {
            $this->sendPageHandoffRelease(
                $subscription->agentType, $subscription->agentIndex, $subscription->handoffServingNode,
                $signal->data->acceptKey, $signalName, $subscription->deliveryId,
            );
            return AgentDeliveryOutcome::Delivered;
        }

        if (!$destination instanceof AgentDestination) {
            $recoveryOutcome = $this->parkForPlacementRecovery($dispatch, $workerServer, $destination, $signal);
            if ($recoveryOutcome !== null) {
                return $recoveryOutcome;
            }
            $destination = $workerServer->confirmedSignalDestination($destination, $signal);
            if ($destination instanceof UnknownAgentDestination && $signalType === SignalTypeConstants::AGENT_SIGNAL) {
                $agentId = $this->agentManagerDaemon->buildAgentId($destination->agentType, $destination->agentIndex);
                if ($workerServer->awaitsSignalPlacement($agentId, agentSignal: true)) {
                    $destination = new AgentDestination($destination->agentType, $destination->agentIndex);
                }
            }
        }

        if ($destination instanceof RemoteAgentDestination) {
            $relay = $dispatch->release?->recovery !== null && $dispatch->release->localOnly;
            if ($relay && $signal->signalSource instanceof PeerPageRequestSource) {
                $request = PageDeliveryRefusal::forSignal($signal);
                $pages = $this->pendingPageIndex();
                $original = $request?->deliveryId === null ? null : $pages->get($request->acceptKey, $request->deliveryId);
                if ($original?->pageAdmission === $signal->signalSource->admission && $original->nodeId === null) {
                    // The addressed relay would only ask the socket to recover. The original serving registration owns that return.
                    $sourceId = $pages->sourceId($original);
                    if ($sourceId !== null) {
                        $this->queueOrdinaryPageRecoveryReturn($pages, $sourceId);
                        return AgentDeliveryOutcome::Delivered;
                    }
                }
            }
            $pending = $this->trackPageDelivery($dispatch, $signal, $destination);
            $dispatch->remotePageRefusalSourceId = $pending === null ? null : $this->pendingPageIndex()->sourceId($pending);
            $reportsOutcome = $dispatch->peerReply !== null || ($signal->localSend !== null && SignalDelivery::confirms($signal)
                && $this->localSignalSender($signal, $dispatch->release?->localOnly ?? false) !== null);
            if ($mesh === null) {
                if (!$reportsOutcome) {
                    SignalDelivery::of($signal)->logDrop("Peer signal dropped: {$signalType}/{$signalName}"
                        . " -> node {$destination->nodeId} agent {$destination->agentType} - no peer server", Logger::error(...));
                }

                return AgentDeliveryOutcome::RemoteUnreachable;
            }

            $relayOrder = $relay && $pending?->handoff
                ? Hilos::$cluster?->placement()?->confirmedWorkerOrder($pending->agentId, $destination->nodeId) : null;
            $prepared = $this->recheckActionProofForSend($dispatch, $signal, $relay);
            if ($prepared === null) {
                return AgentDeliveryOutcome::Delivered;
            }
            $outbound = $relayOrder === null ? $prepared
                : new SignalDTO($signal->signalSource, $signal->signalType, $signal->signalName, $prepared->data, [
                    ...$signal->meta,
                    PageHandoffIdentity::META_RELAY_LEADER => $relayOrder->leaderNodeId,
                    PageHandoffIdentity::META_RELAY_TERM => $relayOrder->term,
                    PageHandoffIdentity::META_RELAY_SEQUENCE => $relayOrder->sequence,
                ]);
            if ($dispatch->peerReply?->withdrawSignalIfDue()) {
                return AgentDeliveryOutcome::Delivered;
            }
            $agentId = $this->agentManagerDaemon->buildAgentId($destination->agentType, $destination->agentIndex);
            $outbound = Hilos::$sr->offerAgentSend($outbound, $agentId);
            $onOutcome = !$dispatch->linkBoundUpload && PeerRequestWire::confirmsSignal($outbound)
                ? $this->peerSignalOutcome($dispatch, $destination, $outbound) : null;
            $sourceId = $dispatch->remotePageRefusalSourceId;
            $refusal = $relay && $pending !== null && $sourceId !== null && $mesh instanceof PeerServer
                ? PageDeliveryRefusal::forSignal($outbound) : null;
            if ($refusal !== null) {
                $pages = $this->pendingPageIndex();
                $reply = new PeerFrameReply(
                    PeerSignalDTO::MESSAGE_TYPE,
                    fn () => $this->queueTrackedPageRefusal($pages, $sourceId, $refusal),
                    static function () use ($pages, $sourceId, $pending): void {
                        if ($pages->candidate($sourceId) === $pending) {
                            $pages->remove($pending->acceptKey, $pending->deliveryId);
                        }
                    },
                );
                $admission = $mesh->sendPageRelayToNode(
                    $destination->nodeId, $destination->agentType, $destination->agentIndex, $outbound, $reply,
                    static fn (): bool => $pages->candidate($sourceId) === $pending && !$pages->holdsNodeRecovery($pending),
                );
                if ($admission === PeerSendAdmission::Refused) {
                    return AgentDeliveryOutcome::RemoteUnreachable;
                }
                $dispatch->peerReply?->finishSignalWait();
                return AgentDeliveryOutcome::Delivered;
            }
            $admission = !$relay && $mesh instanceof PeerServer
                ? $this->capturePageReturnAdmission($dispatch, $mesh, $destination, $outbound) : null;
            $delivered = $admission === null
                ? $mesh->sendSignalToNode($destination->nodeId, $destination->agentType, $destination->agentIndex, $outbound,
                    placementRecoveryRelay: $relay, onOutcome: $onOutcome)
                : $mesh->sendSignalToNode($destination->nodeId, $destination->agentType, $destination->agentIndex, $outbound,
                    onOutcome: $onOutcome, pageAdmission: $admission->peer);
            if (!$delivered) {
                // A position retained on overflow belongs to the session. A refused send still belongs to this dispatch.
                if (!$reportsOutcome) {
                    SignalDelivery::of($signal)->logDrop("Peer signal dropped: {$signalType}/{$signalName}"
                        . " -> node {$destination->nodeId} agent {$destination->agentType} - peer send refused");
                }

                return AgentDeliveryOutcome::RemoteUnreachable;
            }

            if ($onOutcome !== null) {
                $outbound->localSend?->admit();
                $dispatch->peerReply?->admitSignal();
            }
            $dispatch->peerReply?->finishSignalWait();
            $pages = $this->pendingPageIndex();
            if ($relay && $pending !== null && $dispatch->remotePageRefusalSourceId !== null
                && $pages->candidate($dispatch->remotePageRefusalSourceId) === $pending
                && !$pages->holdsNodeRecovery($pending)) {
                // The peer accepted the relay. Both the serving node and an unwritten position answer the socket owner.
                $pending->releasePeerRefusal?->__invoke();
                $pages->remove($pending->acceptKey, $pending->deliveryId);
            }
            return AgentDeliveryOutcome::Delivered;
        }

        if ($destination instanceof UnknownAgentDestination) {
            if (PageHandoffIdentity::fromMeta($signal->meta) !== null) {
                $this->trackPageDelivery($dispatch, $signal, $destination);
            }
            SignalDelivery::of($signal)->logDrop("Signal dropped: {$signalType}/{$signalName}"
                . " -> agent {$destination->agentType} has no known node");

            return AgentDeliveryOutcome::AddressUnknown;
        }

        // Neither rewrite the placement can make, so what is left is the agent running here -
        // the case the walk had first, and the only one the two branches above do not take. The
        // callee's parameter type is what holds that reasoning to account, loudly, if a fourth
        // addressed destination is ever added without this method being told about it.
        return $this->sendSignalToAgentDestination($dispatch, $workerServer, $destination, $signal);
    }

    /**
     * @param SignalDispatch $dispatch Origin of the signal or its retained recovery hold
     * @param RemoteAgentDestination $destination Node and agent selected for this hop
     * @param SignalDTO $signal Original envelope carrying the local sender's return address
     * @return Closure(PeerRequestOutcome): void Terminal action after the peer request settles
     */
    private function peerSignalOutcome(SignalDispatch $dispatch, RemoteAgentDestination $destination, SignalDTO $signal): Closure
    {
        if ($dispatch->peerReply !== null) {
            return $dispatch->peerReply->relay(...);
        }
        $sender = $this->localSignalSender($signal, $dispatch->release?->localOnly ?? false);
        $source = $sender ?? SignalSource::describe($signal->signalSource);
        $name = $signal->signalName->getName();
        $agent = $this->agentManagerDaemon->buildAgentId($destination->agentType, $destination->agentIndex);
        $node = $destination->nodeId;
        $localSend = $signal->localSend;
        return function (PeerRequestOutcome $result) use ($sender, $source, $name, $agent, $node, $localSend): void {
            $refusal = $result->outcome === DeliveryOutcome::Refused ? new DeliveryRefusal($result->reason, $result->until) : null;
            if (($sender !== null && $localSend !== null) || $refusal !== null) {
                $this->answerSender($result->outcome, $refusal, $agent, $name, $sender, $localSend);
            } elseif ($result->outcome !== DeliveryOutcome::Done) {
                Logger::warning("Peer signal {$name} from {$source} to {$agent} on node {$node}: {$result->outcome->value}");
            }
        };
    }

    /**
     * Sends one signal to one agent instance through the worker server.
     *
     * The single door to an agent of THIS node. It used to be called from three places directly
     * - the ordinary destination walk, the connection-close fan-out and the unsubscribe of a
     * replaced subscription - and the latter two called it whatever the placement said, which is
     * the defect HIL-745 closed. Two callers reach it now, and the second one is the exception
     * that proves what the first is for: {@see deliverToAgentDestination()}, which picks this
     * door or the peer channel by where the placement lookup says the agent runs, and
     * {@see deliverSignalToAgent()}, which comes here on purpose BECAUSE it must not ask the
     * placement - the frame it carries arrived from another node with the address already
     * resolved (HIL-1040). Any caller that has a choice belongs on the method above this one.
     *
     * Every failure the worker server declares for the reach is caught, not only the worker
     * pick: the agent lookup that follows a start raises about the same agent that did not come
     * up, and a project's agent-daemon factory failing is still one agent's failure. Containing
     * one of them and not the others would leave the node dying on the neighbouring line from
     * the same event. An Error is not caught - that is the node's own defect, which the loop's
     * guard exists for.
     *
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param WorkerServer $workerServer Worker server hosting the agents
     * @param AgentDestination $destination Agent instance to reach
     * @param SignalDTO $signal Signal to deliver
     * @param bool $localOnly Whether the frame arrived already addressed over the peer mesh
     * @return AgentDeliveryOutcome Delivered, Held while the agent's start is under way or while a connection's
     *     close waits for the protected-mode lift or placement awaits the leader, or a terminal failure
     * @throws InvalidArgumentException When a local report-now refusal cannot be named
     */
    private function sendSignalToAgentDestination(
        SignalDispatch $dispatch,
        WorkerServer $workerServer,
        AgentDestination $destination,
        SignalDTO $signal,
        bool $localOnly = false,
    ): AgentDeliveryOutcome {
        $agentType = $destination->agentType;
        $agentIndex = $destination->agentIndex;
        if ($dispatch->peerReply?->withdrawSignalIfDue()) {
            return AgentDeliveryOutcome::Delivered;
        }
        // An agent destination names its agent type, so the id is always
        // built; there is nothing here for a fallback to stand in for.
        $agentId = $this->agentManagerDaemon->buildAgentId($agentType, $agentIndex);
        $agentLabel = $agentIndex !== null ? "{$agentType} (index: {$agentIndex})" : $agentType;
        $signalType = $signal->signalType->getType();
        $signalName = $signal->signalName->getName();

        $starting = false;
        try {
            $recoveryOutcome = $this->parkForPlacementRecovery($dispatch, $workerServer, $destination, $signal, $localOnly);
            if ($recoveryOutcome !== null) {
                return $recoveryOutcome;
            }
            if ($signalType === SignalTypeConstants::AGENT_SIGNAL && $workerServer->waitsForSignalWorker($agentId)) {
                if ($localOnly && $workerServer->confirmedSignalDestination(Hilos::$sr->placeAgentDestination($destination), $signal)
                    instanceof RemoteAgentDestination) {
                    return AgentDeliveryOutcome::StartRefused;
                }
                return $this->parkUntilAgentUp($dispatch, $signal, $agentId, true, $localOnly);
            }
            $pending = $this->trackPageDelivery($dispatch, $signal, $destination);
            // An agent that has not reported its start is started here, as being addressed always
            // started it, and the frame waits in the master for the report instead of being written
            // behind the start: a start that fails inside the worker takes with it every frame
            // written after it (HIL-629). A frame waits for as long as the start runs: the wait
            // ends on a fact, never on a clock (HIL-1040). A policy agent
            // whose view names this node also waits for the leader's start order (HIL-2121).
            // A start the freeze refuses uses the protected-mode answer in WorkerServer.
            if (!$this->agentManagerDaemon->isAgentStarted($agentId)) {
                $wait = $workerServer->localSignalWait($destination, $signalType);
                // The one frame a stopped agent is still owed: its worker keeps the subscription mirror,
                // the reader interest, the page router's pages and the agent's subscriber sets through
                // the stop, the lift puts the agent back into that worker, and only the close, with its
                // hooks, lets them go. Held before the start, because an agent the walk is about to
                // bring back to its own worker must not be started by this frame on another one (HIL-1208).
                if ($wait === LocalSignalWait::ProtectedResume) {
                    Logger::debug(
                        "Signal {$signalType}/{$signalName} held for agent {$agentLabel}"
                        . ' until protected mode brings it back',
                    );
                    return $this->parkUntilAgentUp($dispatch, $signal, $agentId, false, $localOnly, true);
                }

                if ($wait === LocalSignalWait::Placement && !$this->isAgentStartUnderWay($workerServer, $agentId)) {
                    return $this->signalDispatcher()->parkSignalAgent($dispatch, $signal, $agentId, $workerServer, true, $localOnly,
                        requestPlacement: function () use ($dispatch, $agentType, $agentIndex, $signalType, $workerServer, $agentId): void {
                            if ($signalType !== SignalTypeConstants::AGENT_SIGNAL || !$workerServer->signalPlacementAskWaits($agentId)) {
                                $this->requireSignalPlacement($dispatch, $agentType, $agentIndex);
                            }
                        });
                }
                $starting = true;
                $workerServer->ensureAgentUp($agentType, $agentIndex, $this->signalLifecycleSink($dispatch));
                $starting = false;
                if ($this->isAgentStartUnderWay($workerServer, $agentId)) {
                    return $this->parkUntilAgentUp($dispatch, $signal, $agentId, false, $localOnly);
                }

                if ($workerServer->needsPlacementOrder($agentType)) {
                    $placed = Hilos::$sr->placeAgentDestination(new AgentDestination($agentType, $agentIndex));
                    if ($placed instanceof AgentDestination) {
                        Logger::info("Signal {$signalType}/{$signalName} held for agent {$agentLabel}"
                            . " until the leader's order to start it here arrives");
                        return $this->parkUntilAgentUp($dispatch, $signal, $agentId, false, $localOnly, false, true);
                    }

                    if ($placed instanceof UnknownAgentDestination && $localOnly) {
                        Logger::info("Signal {$signalType}/{$signalName} held for agent {$agentLabel}"
                            . ' until the leader names its node');
                        return $this->signalDispatcher()->parkSignalAgent($dispatch, $signal, $agentId, $workerServer, true, true,
                            requestPlacement: fn () => $this->requireSignalPlacement($dispatch, $agentType, $agentIndex));
                    }

                    if ($placed instanceof RemoteAgentDestination && $localOnly) {
                        SignalDelivery::of($signal)->logDrop("Peer signal dropped: {$signalType}/{$signalName} -> agent {$agentLabel}"
                            . " is placed on node {$placed->nodeId}, not here");

                        return AgentDeliveryOutcome::StartRefused;
                    }
                }
            }

            if ($pending?->handoff) {
                $order = self::pageHandoffPlacement($agentType)?->confirmedLocalWorkerOrder($agentId);
                $pending->placementOrder = $order;
                if ($order !== null) {
                    $signal = new SignalDTO($signal->signalSource, $signal->signalType, $signal->signalName, $signal->data, [
                        ...$signal->meta, PageHandoffIdentity::META_WORKER_ORDER => $order->toArray(),
                    ]);
                }
            }

            $prepared = $this->recheckActionProofForSend($dispatch, $signal, $localOnly);
            if ($prepared === null) {
                return AgentDeliveryOutcome::Delivered;
            }
            $hold = $dispatch->heldId === null ? null : $this->agentSignalHolds()->get($dispatch->heldId);
            $message = new DaemonAgentMessageDTO(
                $agentId,
                $prepared,
                senderAgentId: $this->localSignalSender($signal, $localOnly),
                holdSlot: $hold?->agentId === $agentId ? $hold->slot : null,
                peerReply: $dispatch->peerReply,
                localSend: $signal->localSend?->offer($agentId),
            );
            $workerServer->sendSignalToAgent($agentType, $agentIndex, $message, $this->signalLifecycleSink($dispatch));
        } catch (HilosException $failure) {
            if ((isset($message) && $message->localSend?->admitted) || $dispatch->peerReply?->signalAdmitted || $dispatch->agentDeliveryParked) {
                Logger::warning("Agent delivery to {$agentId} failed after handoff: {$failure->getMessage()}");
                return AgentDeliveryOutcome::Delivered;
            }
            $workerUnavailable = isset($message) && ($failure instanceof AgentDaemonCreationFailedException
                || $failure instanceof NoSuitableWorkerException
                || $failure instanceof AgentNotFoundException || $failure instanceof AgentNotLinkedToWorkerException
                || $failure instanceof WorkerClientNotFoundException);
            $confirmed = $dispatch->peerReply !== null || ($signal->localSend !== null && SignalDelivery::confirms($signal));
            if ($confirmed && !$starting && !$workerUnavailable) {
                Logger::warning("Agent delivery to {$agentId} failed before admission: {$failure->getMessage()}");
                return AgentDeliveryOutcome::AdmissionFailed;
            }
            if ($signalType === SignalTypeConstants::ACTION && !$starting) {
                Logger::warning("Action delivery to {$agentId} failed: {$failure->getMessage()}");
                return AgentDeliveryOutcome::Delivered;
            }
            $report = $signal->data;
            if (!$localOnly
                && $agentType === HilosAgentType::HILOS_DAEMON_NODE && $agentIndex === null
                && $signal->signalSource->getSource() === SignalSource::DAEMON
                && $signalType === SignalTypeConstants::AGENT_SIGNAL
                && $signalName === HilosSignalConstants::DAEMON_MASTER_REPORT_NOW
                && $report instanceof AgentSignalData && $report->data instanceof DaemonMasterReportNowSignalData
                && $this->daemonNodeReportTestRequests->hasWaiter($report->data->correlationId)) {
                // Queue only: completing the owner here would put its timer failure inside the sender's catch.
                Hilos::$sr->queueSignal(
                    signalSource: new SignalSource(SignalSource::DAEMON),
                    signalType: new SignalType(SignalTypeConstants::COMMAND_REPLY),
                    signalName: new SignalName($report->data->correlationId),
                    signalData: CommandReplyDTO::error($report->data->correlationId, $failure->getMessage()),
                );
            }

            // A node on its way out has no workers for any of these - not a refusal worth a card
            if ($this->shouldExit) {
                SignalDelivery::of($signal)->logDrop("Signal skipped during shutdown: {$signalType}/{$signalName}"
                    . " -> agent: {$agentLabel} - {$failure->getMessage()}", Logger::info(...));

                return AgentDeliveryOutcome::ShutdownSkipped;
            }

            $this->answerRefusedAgentStart($agentId, $agentLabel, $signalType, $signalName, $failure);

            return AgentDeliveryOutcome::StartRefused;
        }

        return AgentDeliveryOutcome::Delivered;
    }

    /**
     * @param SignalDispatch $dispatch Original addressed delivery
     * @param WorkerServer $workers Local start owner
     * @param AgentAddressedDestination $destination Address selected by the ordinary route
     * @param SignalDTO $signal Original envelope
     * @param bool $localOnly Whether the frame has already crossed the mesh
     * @return ?AgentDeliveryOutcome Admission outcome when this destination belongs to a live replay
     * @throws LogicException When an existing obligation cannot change its addressee
     * @throws EnvException When held-agent discovery reads invalid placement configuration
     * @throws EventLoopException When a placement retry deadline cannot be armed
     * @throws InvalidArgumentException When a refusal reply cannot be named
     * @throws InvalidFormatException When a refusal cannot form its envelope
     */
    private function parkForPlacementRecovery(
        SignalDispatch $dispatch,
        WorkerServer $workers,
        AgentAddressedDestination $destination,
        SignalDTO $signal,
        bool $localOnly = false,
    ): ?AgentDeliveryOutcome {
        if ($dispatch->release?->recovery !== null) {
            return null;
        }
        if ($signal->data instanceof WebSocketFrameBinarySignalDTO && $this->uploadMemory?->isBudgeted($signal->data)) {
            $dispatch->linkBoundUpload = true;
        }
        $placement = Hilos::$cluster?->placement();
        if ($placement === null || $dispatch->linkBoundUpload
            || !$workers->allowsPlacementRecovery($destination->agentType, $destination->agentIndex)) {
            return null;
        }

        $agentId = $this->agentManagerDaemon->buildAgentId($destination->agentType, $destination->agentIndex);
        $recovery = $placement->placementRecovery($agentId);
        if ($recovery === null) {
            // Worker proof opens delivery, while the recovery FIFO still owns any earlier frame.
            $head = $this->agentSignalHolds()->recoveryHead($agentId);
            if ($head !== null && ($dispatch->heldId === null || $head->id < $dispatch->heldId)) {
                $recovery = ($head->parked ?? $head->dispatch?->release)?->recovery;
            }
            if ($recovery === null || $placement->isPlacementRecoveryCanceled($agentId, $recovery)) {
                return null;
            }
        }

        $pending = $this->trackPageDelivery($dispatch, $signal, $destination);
        return $this->signalDispatcher()->parkSignalAgent(
            $dispatch, $signal, $agentId, $workers, localOnly: $localOnly, recovery: $recovery, selectedPage: $pending,
        );
    }

    /**
     * Schedules this role's next own work; every actual guarded pass still calls its hook once.
     * Overrides explicitly arm their next deadline: there is no periodic compatibility wake.
     * Before startup the deadline is retained for binding; terminal detach ends that lifetime.
     *
     * @param ?float $monotonicAt Absolute hrtime(true) seconds, or null to cancel
     * @throws EventLoopException When detached, the deadline is not finite, or native arming fails
     */
    protected function armRoleTickAt(?float $monotonicAt): void
    {
        if ($this->nativeOwnersRetired || $this->roleTickDetached || ($monotonicAt !== null && !is_finite($monotonicAt))) {
            throw new EventLoopException('A role deadline needs a live owner and a finite monotonic time.');
        }
        $this->reconcileRoleTickSource();
        $this->roleTickTimer?->armAt($monotonicAt);
        $this->roleTickDeadline = $monotonicAt;
        $this->roleTickDue = false;
    }

    /**
     * Rebinding preserves an unchanged role's original deadline and already consumed native cue.
     * Explicit attachment after terminal detach starts a fresh role lifetime.
     *
     * @throws EventLoopException When the retained role deadline cannot bind
     */
    private function attachRoleTickEventLoop(): void
    {
        if ($this->nativeOwnersRetired) {
            return;
        }
        ++$this->roleTickGeneration;
        $this->roleTickTimer?->close();
        $this->roleTickTimer = null;
        $this->roleTickLoop = WeakReference::create($this->eventLoop);
        $this->roleTickDetached = false;
        $this->reconcileRoleTickSource();
    }

    /** Terminal detach cancels native and queued work and releases every source reference. */
    private function detachRoleTickEventLoop(): void
    {
        $this->roleTickDetached = true;
        $this->invalidateRoleTick();
        $this->roleTickLoop = null;
        $this->roleTickCluster = null;
        $this->roleTickLeadership = null;
        $this->roleTickSourceChanged = false;
    }

    /**
     * Leadership loss is announced before the coordinator swaps roles: cancel now, resolve under guard.
     * Quorum and leadership observers share this invalidation without claiming another callback slot.
     */
    private function invalidateRoleTick(): void
    {
        ++$this->roleTickGeneration;
        $this->roleTickTimer?->close();
        $this->roleTickTimer = null;
        $this->roleTickDeadline = null;
        $this->roleTickDue = false;
        $this->roleTickState = null;
        $this->roleTickSourceChanged = !$this->roleTickDetached;
    }

    /**
     * Cheap source/phase reconciliation before polling and after facade-changing guarded work.
     * No registry walk or business hook runs here; a new incarnation owes one guarded pass.
     *
     * @throws EventLoopException When the unchanged role's retained deadline cannot bind
     */
    private function reconcileRoleTickSource(): void
    {
        if ($this->roleTickDetached) {
            return;
        }
        $leadership = null;
        $state = $this->resolveLifecycleState($leadership);
        $cluster = Hilos::$cluster;
        if ($this->roleTickState !== $state
            || ($this->roleTickCluster === null) !== ($cluster === null)
            || $this->roleTickCluster?->get() !== $cluster
            || ($this->roleTickLeadership === null) !== ($leadership === null)
            || $this->roleTickLeadership?->get() !== $leadership) {
            $this->invalidateRoleTick();
            $this->roleTickState = $state;
            $this->roleTickCluster = $cluster === null ? null : WeakReference::create($cluster);
            $this->roleTickLeadership = $leadership === null ? null : WeakReference::create($leadership);
        }
        $loop = $this->roleTickLoop?->get();
        if ($loop === null || $this->roleTickTimer !== null) {
            return;
        }
        $owner = WeakReference::create($this);
        $generation = $this->roleTickGeneration;
        $this->roleTickTimer = $loop->createTimer(static function () use ($owner, $generation): void {
            $manager = $owner->get();
            if ($manager === null || $manager->roleTickGeneration !== $generation || $manager->roleTickDetached) {
                return;
            }
            $leadership = null;
            $state = $manager->resolveLifecycleState($leadership);
            if ($manager->roleTickState === $state && $manager->roleTickCluster?->get() === Hilos::$cluster
                && ($manager->roleTickCluster === null) === (Hilos::$cluster === null)
                && $manager->roleTickLeadership?->get() === $leadership
                && ($manager->roleTickLeadership === null) === ($leadership === null)) {
                $manager->roleTickDue = true;
            }
        });
        if (!$this->roleTickDue) {
            $this->roleTickTimer->armAt($this->roleTickDeadline);
        }
    }

    /**
     * Native readiness alone misses synchronous source facts and deadlines due before polling.
     * The driver asks after source reconciliation, including after late guarded effects.
     *
     * @return bool Whether this owner needs another guarded pass, never merely a future deadline
     */
    private function hasRunnableRoleTick(): bool
    {
        return !$this->roleTickDetached && ($this->roleTickDue || $this->roleTickSourceChanged
            || ($this->roleTickDeadline !== null
                && $this->roleTickDeadline <= hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND));
    }

    /**
     * Calls exactly one current-role hook per actual guarded pass, regardless of its wake source.
     * Consumes due before the hook; unrelated I/O retains a future deadline exactly as armed.
     * A hook changing its source leaves the next pass runnable rather than running a second hook.
     *
     * @throws HilosException When the role hook fails or its next deadline cannot bind
     */
    private function dispatchRoleTick(): void
    {
        $this->reconcileRoleTickSource();
        if ($this->roleTickDetached) {
            return;
        }
        if ($this->roleTickDue || ($this->roleTickDeadline !== null
            && $this->roleTickDeadline <= hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND)) {
            $this->roleTickTimer?->armAt(null);
            $this->roleTickDeadline = null;
            $this->roleTickDue = false;
        }
        $this->roleTickSourceChanged = false;
        try {
            $this->runPhaseTick($this->roleTickState);
        } finally {
            $this->reconcileRoleTickSource();
        }
    }

    /**
     * Resolves the current node lifecycle phase, defaulting to Standalone.
     *
     * A cluster misconfiguration must not tear down the daemon loop, so any
     * failure reading the phase is logged and treated as Standalone (the same
     * defensive stance the peer transport takes on the registry).
     *
     * @param ?Leadership $leadership Receives the exact phase source when requested by role reconciliation
     * @return NodeLifecycleState Current lifecycle phase, or Standalone on failure
     */
    private function resolveLifecycleState(?Leadership &$leadership = null): NodeLifecycleState
    {
        $leadership = null;
        try {
            $state = Hilos::$cluster?->lifecycleState() ?? NodeLifecycleState::Standalone;
            $leadership = Hilos::$cluster?->leadership();
            return $state;
        } catch (Throwable $e) {
            Logger::error("Cluster lifecycle state unavailable, falling back to standalone: {$e->getMessage()}");
            return NodeLifecycleState::Standalone;
        }
    }

    /**
     * Whether the local node currently holds cluster leadership.
     *
     * True for a standalone daemon (its own leader when cluster mode is off), true
     * for a clustered master that won the election, false for a follower or a master
     * without quorum. A failure reading the seam must not silence a single-node
     * daemon's duties, so it is treated as leader — the same defensive fallback
     * {@see resolveLifecycleState()} uses.
     *
     * @return bool True when the node is the leader, cluster mode is off, or leadership is unreadable
     */
    private function amLeader(): bool
    {
        try {
            return Hilos::$cluster?->amLeader() ?? true;
        } catch (Throwable $e) {
            Logger::error("Cluster leadership unavailable, assuming standalone leader: {$e->getMessage()}");
            return true;
        }
    }

    /** Attachment preserves the existing once flag and any worker-loss debt. */
    private function attachSingletonStart(): void
    {
        $this->singletonStartAttached = true;
    }

    /** Terminal disposal cannot be undone by a readiness, role or source change. */
    private function detachSingletonStart(): void
    {
        $this->singletonStartAttached = false;
    }

    /**
     * Reads current facts directly, including synchronous readiness after the native queue empties.
     * No source cache, inventory walk, callback or retry timer is needed for the durable once flag.
     * Driver wait accounting calls this before waiting and after late guarded effects.
     *
     * @return bool Whether eligible bootstrap debt needs a guarded pass right now
     */
    private function hasRunnableSingletonStart(): bool
    {
        return $this->singletonStartAttached && !$this->singletonsStarted && !$this->shouldExit
            && $this->workersReady && $this->amLeader() && $this->findWorkerServer() !== null;
    }

    /** Enters the existing once-only business hook after the role hook and before policy/probe duties. */
    private function dispatchSingletonStart(): void
    {
        if (!$this->hasRunnableSingletonStart()) {
            return;
        }
        $this->ensureSingletonsStarted();
    }

    /**
     * Starts this node's cluster-singleton agents once per leadership term, and once more
     * after every worker that dies hosting agents, which re-arms it ({@see rearmSingletonStart()});
     * never while the node is leaving.
     *
     * The ensure-once for the "leader AND workers ready" start condition: called only
     * on the leader (or standalone) node, it fires {@see WorkerServer::onBecameSingletonHost()}
     * the first time workers are ready and remembers it in {@see $singletonsStarted}.
     * The two conditions may arrive in any order — a node promoted before its workers
     * register, or workers ready before promotion — and this covers both without a
     * per-tick liveness scan. {@see stopClusterSingletons()} clears the flag on
     * leadership loss so a later promotion re-runs the start; {@see rearmSingletonStart()}
     * clears it when a worker dies with agents. Returns at once when the node is leaving,
     * so a death a tick before the leave request cannot start agents a tick after.
     */
    private function ensureSingletonsStarted(): void
    {
        if ($this->singletonsStarted || !$this->workersReady || $this->shouldExit) {
            return;
        }

        $workerServer = $this->findWorkerServer();
        if ($workerServer === null) {
            return;
        }

        // The hook is the project's, and a project's override starts agents directly - one of
        // them without a free worker used to end the loop. Contained whole, the way the per-node
        // start is contained, and marked done all the same: re-running a half-finished hook each
        // tick would queue a fresh initial start each tick. A later promotion runs it anew.
        try {
            $workerServer->onBecameSingletonHost();
        } catch (Throwable $failure) {
            Logger::error("This node's cluster-singleton start did not finish: {$failure->getMessage()}");
            $this->reportContainedFailure(new ContainedFailure(MasterFailureUnit::AGENT_START, self::SINGLETON_HOST_ADDRESS, $failure));
        }

        $this->singletonsStarted = true;
    }

    /**
     * Places every cluster-wide, unindexed agent the registry hands to the placement policy.
     *
     * The framework half of the two placement axes: an agent declared
     * {@see AgentScope::CLUSTER} with {@see AgentPlacement::POLICY} exists exactly once
     * cluster-wide, on the node best-fit picks, and nothing but this pass would ever ask for
     * it — the start gate refuses it everywhere else. Indexed pools are left alone: how many
     * members a pool has and under which indexes is known only to the project that declared
     * it.
     *
     * A declaration pass: every tracked record, including Failed and Unplaced, suppresses
     * placement. ClusterPlacement alone retries those waiting records; this caller only declares
     * missing singletons. Nor does it race a term: a fresh leader places
     * nothing it has no record of until its rebuild is settled (HIL-1217), so a policy agent
     * still running on a node that has not reported yet is adopted rather than placed a second
     * time.
     *
     * Standalone linked starts and accepted waits resolve this caller's debt. Only an exception
     * without a tracked declaration owns the original five-second retry; native callbacks only
     * cue it, and the existing guard contains business refusals.
     *
     * @throws EventLoopException When the original declaration retry cannot arm
     */
    private function ensurePolicyAgentsPlaced(): void
    {
        try {
            $this->reconcileDeclarationSources();
            $this->policyDeclarations->dispatch();
        } catch (EventLoopException $e) {
            throw $e;
        } catch (Throwable $e) {
            Logger::warning("Could not place the policy-placed agents: {$e->getMessage()}");
        }
    }

    /** @throws EventLoopException When an original declaration retry cannot bind */
    private function attachDeclarationEventLoop(): void
    {
        if ($this->nativeOwnersRetired) {
            return;
        }
        $this->policyDeclarations->attachEventLoop($this->eventLoop);
        $this->probeFleetSupervisor->attachEventLoop($this->eventLoop);
    }

    /** Terminal disposal forbids a late capacity, role or settlement callback from starting work. */
    private function detachDeclarationEventLoop(): void
    {
        $this->policyDeclarations->detachEventLoop();
        $this->probeFleetSupervisor->detachEventLoop();
    }

    /**
     * Driver wait reconciliation before waiting and after late source/FIFO effects.
     * Stable calls inspect only current identities and eligibility; business stays at its old site.
     *
     * @throws EnvException When declaration source eligibility cannot be read
     */
    private function reconcileDeclarationSources(): void
    {
        if ($this->nativeOwnersRetired) {
            return;
        }
        if ($this->policyDeclarationApp !== Hilos::appClass()) {
            $this->policyDeclarationApp = Hilos::appClass();
            $this->policyDeclarations->replaceTargets($this->policyDeclarationTargets());
        }
        $eligible = !$this->shouldExit && $this->amLeader();
        $this->policyDeclarations->reconcile($this->findWorkerServer(),
            $eligible && (Hilos::$cluster?->placement() !== null || $this->workersReady));
        $this->probeFleetSupervisor->reconcile($eligible);
        $this->bindParkedSignalOwners();
    }

    /** @return Generator<string, AgentId> Only the unindexed CLUSTER POLICY catalog addresses */
    private function policyDeclarationTargets(): Generator
    {
        foreach (Hilos::appClass()::AGENTS as $agentType => $entry) {
            if (AgentRegistry::scope($entry) === AgentScope::CLUSTER
                && AgentRegistry::placement($entry) === AgentPlacement::POLICY && !AgentRegistry::requiresIndex($entry)) {
                yield $agentType => new AgentId($agentType);
            }
        }
    }

    /** @return bool Synchronous declaration debt, even after native and source queues have emptied */
    private function hasRunnableDeclarations(): bool
    {
        return $this->policyDeclarations->hasReadyWork() || $this->probeFleetSupervisor->hasReadyWork();
    }

    /**
     * Stops this node's cluster-singleton agents and re-arms the ensure-once.
     *
     * The reaction side of leadership loss: it fires {@see WorkerServer::onLostSingletonHost()}
     * to stop every leader-only agent, then clears {@see $singletonsStarted} so a later
     * promotion re-runs {@see ensureSingletonsStarted()} from scratch. No-op when no worker
     * server is registered. A truth source therefore never outlives the term it was
     * elected for.
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    private function stopClusterSingletons(): void
    {
        $this->findWorkerServer()?->onLostSingletonHost();
        $this->singletonsStarted = false;
    }

    /**
     * Re-arms the leader's bootstrap start after a worker died hosting agents.
     *
     * The death took agents the leader's start had raised, and no later address brings back
     * the ones nobody addresses — the moderator, the context analyzer, the bots, the delivery
     * shards. The start already had to be repeatable, because promoting a follower runs it
     * again. Clearing the flag on a follower changes nothing: the start is called only under
     * amLeader(). A node that is leaving still clears the flag here;
     * {@see ensureSingletonsStarted()} is what refuses to run the start while the node is
     * leaving, because the death can arrive a tick before the leave request and the start a
     * tick after.
     */
    private function rearmSingletonStart(): void
    {
        $this->singletonsStarted = false;
    }

    /**
     * Whether cluster mode is enabled, defended against a misconfiguration.
     *
     * A failure reading the flag must not derail the shutdown sequence, so any error is
     * swallowed and treated as off — the graceful-leave work-stop simply does not fire.
     *
     * @return bool True when cluster mode is enabled
     */
    private function clusterEnabled(): bool
    {
        try {
            return Hilos::$cluster?->isEnabled() ?? false;
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * @return ?WorkerServer The registered worker server, or null when none is registered
     */
    private function findWorkerServer(): ?WorkerServer
    {
        return array_find($this->servers, fn($server) => $server instanceof WorkerServer);
    }

    /**
     * Routes one main-loop tick to the hook for the given lifecycle phase.
     *
     * @param NodeLifecycleState $state Lifecycle phase to dispatch
     * @throws HilosException Whatever the project's current role hook raises
     */
    private function runPhaseTick(NodeLifecycleState $state): void
    {
        match ($state) {
            NodeLifecycleState::Standalone => $this->onTickStandalone(),
            NodeLifecycleState::MasterLeader => $this->onTickLeaderMaster(),
            NodeLifecycleState::MasterFollowerOrCandidate,
            NodeLifecycleState::MasterNoQuorum => $this->onTickNotLeaderMaster(),
            NodeLifecycleState::Slave => $this->onTickSlave(),
        };
    }

    /**
     * Per-iteration hook for a single-node (non-clustered) daemon.
     *
     * This is the app-specific daemon tick: child classes override it for their
     * own per-loop logic. Default implementation does nothing. An override uses armRoleTickAt()
     * for its next own work; other actual passes still call it once. It must stay non-blocking.
     *
     * @throws HilosException Whatever the project's standalone work raises
     */
    protected function onTickStandalone(): void
    {
        // Default: do nothing, child classes should override
    }

    /**
     * Per-iteration hook for a clustered master that holds leadership.
     *
     * A project override point for leader-only per-loop logic. The framework's own
     * leader duties (cluster-singleton start and cron) are gated on
     * {@see amLeader()} in the main loop rather than here, so they also cover the
     * standalone phase; the default is a no-op. An override explicitly arms its next own work
     * through armRoleTickAt() and stays non-blocking; no periodic wake is inferred.
     *
     * @throws HilosException Whatever the project's leader work raises
     */
    protected function onTickLeaderMaster(): void
    {
        // Default: do nothing, child classes may override for leader-only per-loop logic
    }

    /**
     * Per-iteration hook for a clustered master that is not the leader.
     *
     * Covers both the no-quorum and follower/candidate phases; changing between them cancels
     * the previous phase's deadline. An override arms its next own work through armRoleTickAt()
     * and stays non-blocking. The default has no work and schedules nothing.
     *
     * @throws HilosException Whatever the project's non-leader work raises
     */
    protected function onTickNotLeaderMaster(): void
    {
        // Default: no project-specific non-leader work.
    }

    /**
     * Per-iteration hook for a clustered slave (data-plane) node.
     *
     * A slave hosts the agents the leader places on it (HIL-179); that work is
     * event-driven — a placed agent launches when a place-agent frame arrives over the
     * peer channel, not on a timer — so there is no periodic slave work in this phase. The
     * base stays a no-op; a project overrides it for its own per-loop slave logic. Runs on
     * the daemon master loop, so an override must stay non-blocking and explicitly arm its
     * next own work through armRoleTickAt().
     *
     * @throws HilosException Whatever the project's slave work raises
     */
    protected function onTickSlave(): void
    {
        // Default: do nothing; placement execution is event-driven, not per-tick. Child classes may override.
    }

    /**
     * Hook called when a node joins the cluster mesh (or comes back online).
     *
     * Invoked by the cluster context after the peer transport merged the join into the
     * master registry. The framework default drives placement recovery: a returning node
     * cancels a pending failover for its agents, and a newly-capable node lets the leader
     * retry any agent that failover had left unplaced. A project may override to react, calling
     * parent::onNodeJoined() first. Runs on the daemon master loop, so it must stay
     * non-blocking.
     *
     * RT hand-over follows the new session's source interest picture through {@see answerSourceInterest()}.
     *
     * @param ClusterNode $node Node that joined
     * @throws EventLoopException When a native placement deadline cannot be armed
     */
    public function onNodeJoined(ClusterNode $node): void
    {
        Hilos::$cluster?->placement()?->noteNodeOnline(
            $node->nodeId,
            hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND,
        );
        Hilos::$cluster?->clock()?->onNodeJoined($node->nodeId);
        try {
            $this->rerouteNodeAddressedPages($node->nodeId);
        } catch (EnvException | InvalidArgumentException | InvalidFormatException $e) {
            Logger::error("Could not reroute pages for joined node {$node->nodeId}: {$e->getMessage()}");
        }
        // Last, so the roster workers read is published after this node has decided what the join
        // means and not between the decision and its execution (HIL-337).
        $this->publishClusterNodes();
    }

    /**
     * Hook called when a node leaves the cluster mesh (goes offline).
     *
     * Invoked by the cluster context after the peer transport marked the node offline in the
     * master registry. The framework default drives placement failover: the leader arms
     * re-placement of the agents the node hosted, and a node isolated from its placing leader
     * arms its self-fence (both after their grace). A project may override to react, calling
     * parent::onNodeLeft() first. Runs on the daemon master loop, so it must stay
     * non-blocking.
     *
     * @param ClusterNode $node Node that left
     * @throws InvalidFormatException When the recovery page or params are malformed
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws EventLoopException When the next restart caller deadline cannot be armed or canceled
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    public function onNodeLeft(ClusterNode $node): void
    {
        $this->agentRestarts->onNodeLeft($node->nodeId);
        Hilos::$cluster?->placement()?->noteNodeOffline(
            $node->nodeId,
            hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND,
        );
        // The browser connections that node held go with it (HIL-668). Driven by membership
        // rather than by the link dropping, because a dropped link is re-dialed and forgetting
        // its clients meanwhile would blind this node to every browser attached there.
        Hilos::$cluster?->clientConnections()?->forgetNode($node->nodeId);
        $this->commandReplyOrigins->forgetNode($node->nodeId);
        // And so do the RT rights its agents held (HIL-696). Without this the leader would go on
        // holding a claim for a node that is gone, and failover - which re-places that very agent
        // on a surviving node - would have its new host refused in favour of the dead one. A
        // report still in flight can no longer undo this: the membership check at the top of
        // applyRemoteRtClaims() drops whatever that node says from here on (HIL-913).
        $this->forgetRemoteRtClaims($node->nodeId);
        try {
            $this->rerouteNodeAddressedPages($node->nodeId);
        } catch (EnvException | InvalidArgumentException | InvalidFormatException $e) {
            Logger::error("Could not reroute pages for departed node {$node->nodeId}: {$e->getMessage()}");
        }
        $this->recoverPendingPageDeliveries(nodeId: $node->nodeId);
        // Last, for the reason given in {@see onNodeJoined()}. The departed node keeps its row and
        // turns offline in it; the registry does not forget it either (HIL-337).
        $this->publishClusterNodes();
    }

    /**
     * Binds the persistent consensus cue independently of startup readiness.
     *
     * @throws EnvException When cluster configuration cannot be read
     * @throws ClusterDisabledException When the enabled cluster loses its configuration
     * @throws ClusterConfigurationException When the node identity cannot be initialized
     */
    private function attachLeaderPageRecoveryEventLoop(): void
    {
        $this->detachLeaderPageRecoveryEventLoop();
        $this->leaderPageRecoveryWork = $this->eventLoop->createReadyWork(static function (): void {
            // Only the guarded manager phase advances the socket cohort and queues delivery.
        });
        $this->bindLeaderPageRecovery();
    }

    /** Temporary detach keeps the current cohort and its basis, without retaining the old loop. */
    private function detachLeaderPageRecoveryEventLoop(): void
    {
        ++$this->leaderPageRecoveryGeneration;
        if ($this->leaderPageRecoveryWake !== null) {
            $this->leaderPageRecoveryOwner?->removeEpochWake($this->leaderPageRecoveryWake);
        }
        $this->leaderPageRecoveryOwner = null;
        $this->leaderPageRecoveryWake = null;
        $this->leaderPageRecoveryWork?->close();
        $this->leaderPageRecoveryWork = null;
        $this->leaderPageRecoveryReady = false;
    }

    /**
     * Reuses the epoch on loop rebind; a different consensus or router starts a new basis.
     * Called at the existing peer/router binding seams and before the guarded portion.
     *
     * @throws EnvException When cluster configuration cannot be read
     * @throws ClusterDisabledException When the enabled cluster loses its configuration
     * @throws ClusterConfigurationException When the node identity cannot be initialized
     */
    private function bindLeaderPageRecovery(): void
    {
        if ($this->leaderPageRecoveryWork === null) {
            return;
        }
        $cluster = Hilos::$cluster;
        $leadership = $cluster?->isEnabled() === true && $cluster->identity()->role === NodeRole::Master
            ? $cluster->leadership() : null;
        $owner = $leadership instanceof ClusterCoordinator && Hilos::$sr !== null ? $leadership : null;
        $router = $owner !== null ? Hilos::$sr : null;
        if ($this->leaderPageRecoveryOwner === $owner
            && $this->leaderPageRecoveryBasisRouter?->get() === $router
            && ($owner === null || $this->leaderPageRecoveryWake !== null)) {
            return;
        }

        ++$this->leaderPageRecoveryGeneration;
        if ($this->leaderPageRecoveryWake !== null) {
            $this->leaderPageRecoveryOwner?->removeEpochWake($this->leaderPageRecoveryWake);
        }
        $this->leaderPageRecoveryOwner = $owner;
        $this->leaderPageRecoveryWake = null;
        if ($this->leaderPageRecoveryBasisOwner?->get() !== $owner || $this->leaderPageRecoveryBasisRouter?->get() !== $router) {
            $this->leaderPageRecovery = null;
            $this->leaderPageRecoveryAddresses = null;
            $this->leaderPageRecoveryRevision = null;
            $this->leaderPageRecoveryBasisOwner = $owner !== null ? WeakReference::create($owner) : null;
            $this->leaderPageRecoveryBasisRouter = $router !== null ? WeakReference::create($router) : null;
        }
        if ($owner === null) {
            $this->leaderPageRecoveryReady = false;
            $this->leaderPageRecoveryWork->cancel();
            return;
        }

        $generation = $this->leaderPageRecoveryGeneration;
        $daemon = WeakReference::create($this);
        $this->leaderPageRecoveryWake = static function () use ($daemon, $generation): void {
            $manager = $daemon->get();
            if ($manager !== null && $manager->leaderPageRecoveryGeneration === $generation) {
                $manager->leaderPageRecoveryReady = true;
                $manager->leaderPageRecoveryWork?->markReady();
                $manager->noteSlaveSyncAuthorityChanged();
            }
        };
        $owner->setEpochWake($this->leaderPageRecoveryWake);
    }

    /** Shares actual placement/consensus facts without replacing either owner's callback slot. */
    private function noteSlaveSyncAuthorityChanged(): void
    {
        $switch = Hilos::$cluster?->protectedMode();
        if ($switch instanceof ProtectedModeSyncScheduler) {
            $switch->noteSlaveSyncChanged();
        }
    }

    /**
     * Asks this master's original LEADER-page viewers to register with the current owner.
     * Each socket spends one step, including closed, navigated and unsubscribed candidates.
     *
     * @throws EnvException When cluster configuration cannot be read
     * @throws ClusterDisabledException When the enabled cluster loses its configuration
     * @throws ClusterConfigurationException When the node identity cannot be initialized
     */
    private function dispatchLeaderPageRecovery(): void
    {
        $this->bindLeaderPageRecovery();
        if (!$this->leaderPageRecoveryReady) {
            return;
        }
        $this->leaderPageRecoveryReady = false;
        $this->leaderPageRecoveryWork?->cancel();
        $leadership = $this->leaderPageRecoveryOwner;
        $router = $this->leaderPageRecoveryBasisRouter?->get();
        if ($leadership === null || $router === null) {
            return;
        }
        $leader = $leadership->leaderId();
        if (!$leadership->hasQuorum() || $leader === null) {
            $this->leaderPageRecoveryRevision = null;
            $this->leaderPageRecovery = null;
            $this->leaderPageRecoveryAddresses = null;
            return;
        }

        if ($leadership->epochRevision() !== $this->leaderPageRecoveryRevision) {
            $this->leaderPageRecoveryRevision = $leadership->epochRevision();
            $pages = $this->pendingPageIndex();
            $this->leaderPageRecoverySourceWatermark = $pages->sourceWatermark();
            $this->leaderPageRecoveryAddresses = $pages->captureRegistrationAddresses();
            $this->leaderPageRecovery = $this->leaderPageRecoveryCandidates(
                $this->findWebSocketServer()?->getClients() ?? [],
                $router->pageSubscriptionRecords(),
            );
        }

        for ($examined = 0; $examined < self::LEADER_PAGE_RECOVERY_SOCKETS_PER_PASS; $examined++) {
            if ($this->leaderPageRecovery === null || !$this->leaderPageRecovery->valid()) {
                $this->leaderPageRecovery = null;
                $this->leaderPageRecoveryAddresses = null;
                return;
            }
            $client = $this->leaderPageRecovery->key();
            $subscription = $this->leaderPageRecovery->current();
            $this->leaderPageRecovery->next();
            if (!$client instanceof WebSocketClient || $client->getSocket() === null || $client->shouldClose() || $subscription === null
                || new PageSubscriptionContext($router, $client->acceptKey, $subscription)->currentRecoveryRegistration() === null) {
                continue;
            }

            try {
                $agent = $router->pageServingAgent($subscription);
                if ($agent === null) {
                    continue;
                }
                $entry = Hilos::appClass()::AGENTS[$agent->agentType] ?? null;
                if (AgentRegistry::scope($entry) !== AgentScope::CLUSTER
                    || AgentRegistry::placement($entry) !== AgentPlacement::LEADER) {
                    continue;
                }

                $this->queueLeaderPageRecovery(
                    $router, $client, $subscription, $this->leaderPageRecoverySourceWatermark, $this->leaderPageRecoveryAddresses,
                );
            } catch (Throwable $failure) {
                $this->logException('Leader page recovery refused for ' . $client->acceptKey . ': ' . $failure->getMessage());
            }
        }
        if ($this->leaderPageRecovery?->valid() === true) {
            $this->leaderPageRecoveryReady = true;
            $this->leaderPageRecoveryWork?->markReady();
        } else {
            $this->leaderPageRecovery = null;
            $this->leaderPageRecoveryAddresses = null;
        }
    }

    /**
     * @param SignalRouter $router Router of this leader epoch's original viewer
     * @param WebSocketClient $client Socket captured by the epoch walk
     * @param PageSubscription $subscription Exact registration selected by that walk
     * @param int $sourceWatermark Last selected page address when this epoch walk began
     * @param ?Closure(string, string, int): Generator<int, ?PendingPageRecoveryAddress> $addresses Original epoch addresses
     * @throws InvalidFormatException When the recovery parameters are malformed
     * @throws InvalidArgumentException When the recovery signal cannot be named
     */
    private function queueLeaderPageRecovery(
        SignalRouter $router,
        WebSocketClient $client,
        PageSubscription $subscription,
        int $sourceWatermark,
        ?Closure $addresses = null,
    ): void
    {
        $original = new PageSubscriptionContext($router, $client->acceptKey, $subscription);
        $current = $this->pageRegistrationRecoveryGuard($original, $client);
        if (!$current()) {
            return;
        }
        $pages = $this->pendingPageIndex();
        $addresses ??= $pages->captureRegistrationAddresses();
        $candidates = $addresses($original->acceptKey, $subscription->page, $sourceWatermark);
        if ($subscription->socketDeliveryId === null && $pages->last($original->acceptKey) === null && !$candidates->valid()) {
            if (!$client->hasPendingDeliveries($subscription->page)) {
                $this->queueCompletedPageRecovery($original, $current);
            }
            return;
        }
        $this->queueSignalEffectInDispatch(function (SignalDispatch $dispatch) use ($original, $current, $candidates): Generator {
            $addresses = yield from self::capturePageRecoveryAddresses($candidates);
            yield from $this->recoverPageRegistration($dispatch, $original, $current, $addresses);
        }, null, defer: true);
    }

    /**
     * @param PageSubscriptionContext $original Registration that owned the page at the recovery fact
     * @param WebSocketClient $client Exact browser transport of that registration
     * @return Closure(?PageSubscriptionContext=): bool Original identity with the original or explicitly rebound registration
     */
    private function pageRegistrationRecoveryGuard(PageSubscriptionContext $original, WebSocketClient $client): Closure
    {
        $socket = WeakReference::create($client);
        $identity = $client->pageConnectionIdentity();
        $freshness = $identity->handoff === null ? null : RtStaleness::retainFreshness(
            $identity->handoff->collectionKey, $original->acceptKey, $this->agentManagerDaemon->rtReplicaOriginMap(),
        );
        return static function (?PageSubscriptionContext $bound = null) use ($original, $socket, $identity, $freshness): bool {
            $client = $socket->get();
            $registration = ($bound ?? $original)->currentRecoveryRegistration();
            return $registration !== null && $client?->getSocket() !== null && !$client->shouldClose()
                && ($registration->socketDeliveryId === null
                    || $client->isCurrentPageSubscription($registration->page, $registration->socketDeliveryId))
                && ($freshness?->isCurrent() ?? true) && $identity === $client->pageConnectionIdentity();
        };
    }

    /**
     * @param PageSubscriptionContext $original Open page whose earlier attempts have already completed
     * @param Closure(): bool $current Original socket and registration guard
     * @throws InvalidFormatException When the registered route is malformed
     * @throws InvalidArgumentException When the recovery signal cannot be named
     */
    private function queueCompletedPageRecovery(PageSubscriptionContext $original, Closure $current): void
    {
        $registration = $original->currentRecoveryRegistration();
        if ($registration === null) {
            return;
        }
        $original->router->queueGuardedSignal(
            new SignalSource(SignalSource::DAEMON),
            new SignalType(SignalTypeConstants::WS_USER),
            new SignalName(SignalConstants::PAGE_RESUBSCRIBE),
            new WebSocketSignalData(new PageResubscribeSignalData($registration->page, $registration->params), $original->acceptKey),
            fn (): bool => $current() && $this->pendingPageIndex()->last($original->acceptKey) === null,
        );
    }

    /**
     * @param Generator<int, ?PendingPageRecoveryAddress> $candidates Original finite page cohort
     * @return Generator<int, void, mixed, array<int, PendingPageRecoveryAddress>> Original addresses only, by selected source
     */
    private static function capturePageRecoveryAddresses(Generator $candidates): Generator
    {
        $addresses = [];
        foreach ($candidates as $address) {
            if ($address !== null) {
                $addresses[$address->sourceId] = $address;
            }
            yield;
        }
        return $addresses;
    }

    /**
     * @param SignalDispatch $dispatch Original recovery effect or the wake that released it
     * @param PageSubscriptionContext $original Original open page
     * @param Closure(?PageSubscriptionContext=): bool $current Original socket and identity guard, including after the bind
     * @param array<int, PendingPageRecoveryAddress> $addresses Attempts selected when the recovery was requested
     * @param ?Closure(SignalDispatch): Generator<int, void> $resume Membership continuation when recovery is part of a bind
     * @param ?PageAgentAddress $bind New owner to bind in the same turn as the socket effect
     * @param ?Closure(): Generator<int, void, mixed, bool> $admits Admission shared with a previous owner release
     * @return Generator<int, void> Exact attempt settlements and one whole route for the surviving registration
     * @throws Throwable When original attempt settlement or browser delivery fails
     * @param bool $stopped Whether the control must also precede any post-stop update
     */
    private function recoverPageRegistration(
        SignalDispatch $dispatch,
        PageSubscriptionContext $original,
        Closure $current,
        array $addresses,
        ?Closure $resume = null,
        ?PageAgentAddress $bind = null,
        ?Closure $admits = null,
        bool $stopped = false,
    ): Generator {
        $resume ??= fn (SignalDispatch $effect): Generator => $this->recoverPageRegistration(
            $effect, $original, $current, $addresses, bind: $bind, stopped: $stopped,
        );
        yield from $this->resolveSignalEffectClient($dispatch, $original->acceptKey);
        $admits ??= $this->pageRegistrationRecoveryAdmission($original, $current, $addresses, $resume);
        if (!(yield from $admits())) {
            return;
        }
        $client = $this->deliveryClient($dispatch, $original->acceptKey);
        $registration = $original->currentRecoveryRegistration();
        if ($client === null || $registration === null || ($bind !== null
            && $bind != $this->settledPageAgentAddress($registration->page, $original->acceptKey, $registration->params))) {
            return;
        }
        $pages = $this->pendingPageIndex();
        $latest = null;
        foreach ($addresses as $address) {
            yield;
            if (!(yield from $admits())) {
                return;
            }
            if ($client->isLatestPageDelivery($address->deliveryId)) {
                $latest = $address->deliveryId;
            }
            $pending = $pages->candidate($address->sourceId);
            if ($pending === null || $pages->hasNodeRefusal($address->sourceId)) {
                continue;
            }
            $request = $client->pendingPageDeliveryRequest($registration->page, $address->deliveryId);
            if ($request !== null && self::samePageParams($request->params, $pending->params)) {
                $client->cancelDelivery($registration->page, $address->deliveryId);
            }
            if ($pages->candidate($address->sourceId) === $pending) {
                $this->settlePendingPageDelivery($pending);
            }
        }
        if (!(yield from $admits())) {
            return;
        }
        $registration = $original->currentRecoveryRegistration();
        if ($registration === null
            || ($stopped && ($registration !== $original->subscription || $client->hasPendingDeliveries($registration->page)))
            || ($bind !== null && $bind != $this->settledPageAgentAddress($registration->page, $original->acceptKey, $registration->params))) {
            return;
        }
        if ($bind !== null) {
            $original->router->bindPageAgent($original->acceptKey, $registration->page, $bind->agentType, $bind->agentIndex, $bind->agentNode);
        }
        if ($registration->socketDeliveryId === null) {
            $this->queueCompletedPageRecovery($original, $current);
            return;
        }
        $bound = $original->router->pageSubscription($original->acceptKey);
        $target = new PageSubscriptionContext($original->router, $original->acceptKey, $bound);
        yield from $this->admitRegistrationRecoveryControl(
            $target, WeakReference::create($client), static fn (): bool => $current($target), $addresses, $latest, $bind, $stopped,
        );
    }

    /**
     * @param PageSubscriptionContext $target Exact registration after the original cancellation and optional bind
     * @param WeakReference<WebSocketClient> $socket Original physical connection
     * @param Closure(): bool $current Original identity and exact registration after binding
     * @param array<int, PendingPageRecoveryAddress> $addresses Attempts already canceled or settled by the original effect
     * @param ?string $latest Latest original request when the cancellation was admitted
     * @param ?PageAgentAddress $bind Serving address selected by this fact, if it bound the page
     * @param bool $stopped Whether any subsequent update ends this stop control
     * @param bool $revalidate Whether a failed enqueue waited on a subsequent freeze boundary
     * @return Generator<int, void> One socket admission per portion, without repeating cancellation or the bind
     * @throws InvalidArgumentException When the recovery signal cannot be named
     * @throws InvalidStateException When the socket handshake is incomplete
     * @throws EnvException When placement reads invalid cluster configuration
     * @throws ClusterConfigurationException When a named-node route cannot read its local node
     */
    private function admitRegistrationRecoveryControl(
        PageSubscriptionContext $target,
        WeakReference $socket,
        Closure $current,
        array $addresses,
        ?string $latest,
        ?PageAgentAddress $bind,
        bool $stopped,
        bool $revalidate = false,
    ): Generator {
        if ($target->subscription?->socketDeliveryId === null || $socket->get() === null) {
            return;
        }
        $resume = fn (): Generator => $this->admitRegistrationRecoveryControl(
            $target, $socket, $current, $addresses, $latest, $bind, $stopped, revalidate: true,
        );
        $recheck = $this->pageRegistrationRecoveryAdmission($target, $current, $addresses, $resume);
        if ($revalidate && !(yield from $recheck())) {
            return;
        }
        while ($current() && ($client = $socket->get()) !== null) {
            $registration = $target->currentRecoveryRegistration();
            if ($registration === null
                || ($stopped && ($registration !== $target->subscription || $client->hasPendingDeliveries($registration->page)))
                || ($bind !== null && $bind != $this->settledPageAgentAddress($registration->page, $target->acceptKey, $registration->params))) {
                return;
            }
            $message = $this->prepareSignalFrame(self::terminalPageRecoverySignal(
                $target->acceptKey, $registration->page, $registration->params,
            ));
            if ($message === null) {
                return;
            }
            try {
                if ($latest === $registration->socketDeliveryId && $client->isLatestPageDelivery($latest)
                    && !$client->hasPendingDeliveries($registration->page)) {
                    $client->sendPageRecovery($registration->page, $latest, $message);
                } else {
                    $client->sendDeliveryFrame($message->withPageScope($registration->socketDeliveryId));
                }
                return;
            } catch (InvalidFormatException $failure) {
                Logger::error("Failed to prepare recovery for acceptKey {$target->acceptKey}: " . $failure->getMessage());
                unset($client);
                yield;
            }
            if (!(yield from $recheck())) {
                return;
            }
        }
    }

    /**
     * An admission proof survives ordinary replies. A new freeze or address selection
     * invalidates the proof before the next physical step, which rechecks in portions.
     *
     * @param PageSubscriptionContext $original Original open page
     * @param Closure(): bool $current Exact socket and registration guard
     * @param array<int, PendingPageRecoveryAddress> $addresses Selected addresses captured with the fact
     * @param Closure(SignalDispatch): Generator<int, void> $resume Exact registration effect to wake at the boundary's release
     * @return Closure(): Generator<int, void, mixed, bool> Admission shared by the fact's physical steps
     */
    private function pageRegistrationRecoveryAdmission(
        PageSubscriptionContext $original, Closure $current, array $addresses, Closure $resume,
    ): Closure {
        $pages = $this->pendingPageIndex();
        $acceptKey = $original->acceptKey;
        $page = $original->subscription->page;
        $proof = null;
        $blocked = false;
        return static function () use ($pages, $acceptKey, $page, $current, $addresses, $resume, &$proof, &$blocked): Generator {
            while (!$blocked && $current()) {
                $revision = $pages->recoveryGuardRevision($acceptKey, $page);
                if ($revision === $proof) {
                    return true;
                }
                foreach ($addresses as $address) {
                    yield;
                    if (!$current()) {
                        return false;
                    }
                    if ($pages->recoveryGuardRevision($acceptKey, $page) !== $revision) {
                        continue 2;
                    }
                    $pending = $pages->get($acceptKey, $address->deliveryId);
                    if ($address->replacedAt !== null || ($pending !== null && $pages->sourceId($pending) !== $address->sourceId)) {
                        return false;
                    }
                    $boundary = $pages->blockingNodeAddress($address->nodeId, $address->sourceId);
                    if ($boundary !== null) {
                        $pages->deferRecoveryEffect($boundary, $acceptKey, $page, $resume);
                        $blocked = true;
                        return false;
                    }
                }
                $proof = $revision;
                return true;
            }
            return false;
        };
    }

    /**
     * Captures the existing arrays by value without copying a registry or building window state.
     * Every socket yields once, including those without a subscription, so the pass is bounded.
     *
     * @param list<WebSocketClientInterface> $clients This server's sockets at the start of the epoch walk
     * @param array<string, PageSubscription> $subscriptions Immutable records at the same epoch
     * @return Generator<WebSocketClientInterface, ?PageSubscription> Socket and its original subscription
     */
    private function leaderPageRecoveryCandidates(array $clients, array $subscriptions): Generator
    {
        foreach ($clients as $client) {
            yield $client => $client instanceof WebSocketClient ? ($subscriptions[$client->acceptKey] ?? null) : null;
        }
    }

    /**
     * Rebinds open pages naming a node whose membership changed and gives their new
     * owner the original subscribe frame. The browser's table windows stay intact.
     *
     * @param string $nodeId Node whose membership changed
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     */
    private function rerouteNodeAddressedPages(string $nodeId, ?SignalDispatch $origin = null): void
    {
        $router = Hilos::$sr;
        if ($router === null) {
            return;
        }

        $candidates = $router->nodePageCandidates($nodeId);
        $pages = $this->pendingPageIndex();
        $watermark = $pages->sourceWatermark();
        $addresses = $pages->captureRegistrationAddresses();
        $this->queueSignalEffectInDispatch(
            fn (SignalDispatch $dispatch): Generator =>
                $this->nodePageReroute($dispatch, $router, $nodeId, $candidates, $watermark, $addresses),
            $origin,
        );
    }

    /**
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param SignalRouter $router Exact routing incarnation at the membership fact
     * @param string $nodeId Original requested node
     * @param Generator<int, int> $candidates Finite indexed subscription cohort, excluding future navigation
     * @param int $watermark Last address at the membership fact
     * @param Closure(string, string, int): Generator<int, ?PendingPageRecoveryAddress> $addresses Original membership addresses
     * @return Generator<int, void> Old-owner delivery, binding and fresh subscribe in that order
     */
    private function nodePageReroute(
        SignalDispatch $dispatch, SignalRouter $router, string $nodeId, Generator $candidates, int $watermark, Closure $addresses,
    ): Generator {
        yield;
        try {
            foreach ($candidates as $slot) {
                yield from $this->nodePageRerouteCandidate($dispatch, $router, $nodeId, $slot, $watermark, $addresses);
            }
        } catch (EnvException | InvalidArgumentException | InvalidFormatException $failure) {
            Logger::error("Could not reroute pages for node {$nodeId}: {$failure->getMessage()}");
            $this->signalDispatcher()->failPrefixes($dispatch);
            $dispatch->fail();
        }
    }

    /**
     * @param SignalDispatch $dispatch Original membership cursor
     * @param SignalRouter $router Exact routing incarnation at the membership fact
     * @param string $nodeId Original requested node
     * @param int $slot Original slot, retired when the page is replaced or changes its requested node
     * @param int $watermark Last address at the membership fact
     * @param Closure(string, string, int): Generator<int, ?PendingPageRecoveryAddress> $addresses Original membership addresses
     * @return Generator<int, void> One original page's ordered owner change
     * @throws Throwable When exact recovery or release fails
     */
    private function nodePageRerouteCandidate(
        SignalDispatch $dispatch, SignalRouter $router, string $nodeId, int $slot, int $watermark, Closure $addresses,
    ): Generator {
        $acceptKey = $router->nodePageAcceptKey($slot, $nodeId);
        $subscription = $acceptKey === null ? null : $router->pageSubscription($acceptKey);
        if ($subscription === null || Hilos::$sr !== $router) {
            yield;
            return;
        }
        $original = new PageSubscriptionContext($router, $acceptKey, $subscription);
        $client = $this->deliveryClient($dispatch, $acceptKey);
        if ($client === null) {
            yield;
            return;
        }
        $currentRegistration = $this->pageRegistrationRecoveryGuard($original, $client);
        $current = static fn (?PageSubscriptionContext $bound = null): bool =>
            $router->nodePageAcceptKey($slot, $nodeId) === $acceptKey && $currentRegistration($bound);
        yield from $this->resolveSignalEffectClient($dispatch, $acceptKey);
        if ($this->deliveryClient($dispatch, $acceptKey) !== $client || !$current()) {
            return;
        }
        $originalAddresses = yield from self::capturePageRecoveryAddresses($addresses($acceptKey, $subscription->page, $watermark));
        yield from $this->rerouteNodePage($dispatch, $original, $current, $originalAddresses);
    }

    /**
     * @param SignalDispatch $dispatch Original membership or completed-freeze cursor
     * @param PageSubscriptionContext $original Registration to move
     * @param Closure(?PageSubscriptionContext=): bool $current Original socket and identity guard, including after the bind
     * @param array<int, PendingPageRecoveryAddress> $addresses Original attempts, even if they have completed
     * @return Generator<int, void> Exact former-owner release and current binding change
     * @throws Throwable When exact recovery or release fails
     */
    private function rerouteNodePage(SignalDispatch $dispatch, PageSubscriptionContext $original, Closure $current, array $addresses): Generator
    {
        $router = $original->router;
        $acceptKey = $original->acceptKey;
        $resume = fn (SignalDispatch $effect): Generator => $this->rerouteNodePage($effect, $original, $current, $addresses);
        $admits = $this->pageRegistrationRecoveryAdmission($original, $current, $addresses, $resume);
        if (!(yield from $admits())) {
            return;
        }
        $subscription = $original->currentRecoveryRegistration();
        if ($subscription === null) {
            return;
        }
        $page = $subscription->page;
        $address = $this->settledPageAgentAddress($page, $acceptKey, $subscription->params);
        $previous = $router->pageServingAgent($subscription);
        $next = $address === null ? null : $router->pageServingAgent(new PageSubscription(
            $page, [], $address->agentType, $address->agentIndex, $address->agentNode,
        ));
        if ($address === null || $next === null) {
            return;
        }
        if ($previous !== null && self::samePageAgent($previous, $next)) {
            if ($addresses !== []) {
                yield from $this->recoverPageRegistration($dispatch, $original, $current, $addresses, $resume, admits: $admits);
            }
            return;
        }

        $release = new PageSubscriptionContext($router, $acceptKey, $subscription);
        yield from $this->replacedPageDelivery($dispatch, $release, $page, $address, nodeRerouteCurrent: $admits);
        if (!(yield from $admits())) {
            return;
        }
        $subscription = $original->currentRecoveryRegistration();
        if ($subscription === null || $address != $this->settledPageAgentAddress($page, $acceptKey, $subscription->params)) {
            return;
        }
        if ($addresses !== []) {
            yield from $this->recoverPageRegistration($dispatch, $original, $current, $addresses, $resume, $address, $admits);
            return;
        }
        $router->bindPageAgent($acceptKey, $page, $address->agentType, $address->agentIndex, $address->agentNode);
        $workerServer = $this->findWorkerServer();
        if ($workerServer === null) {
            return;
        }
        $bound = new PageSubscriptionContext($router, $acceptKey, $router->pageSubscription($acceptKey));
        yield from $this->whileSubscriptionCurrent($bound, $this->agentDestinationDelivery(
            $dispatch,
            $workerServer, $this->findPeerServer(), $router->placeAgentDestination($next),
            new SignalDTO(new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
                new SignalName($page), new WebSocketPageSubscribeSignalDTO($acceptKey, $page, $subscription->params)),
        ));
    }

    /**
     * Hook called when this node wins cluster leadership for a term.
     *
     * Rebuilds the leader-side placement and RT claim views, publishing this node's claims ahead
     * of peer replies. Runs on the daemon master loop and must stay non-blocking.
     * Project overrides call the parent first, then take up their singleton duties.
     *
     * @param int $term Election term in which leadership was won
     * @throws HilosException Whatever the project's own leadership duties raise
     */
    public function onBecameLeader(int $term): void
    {
        $this->invalidateRoleTick();
        $this->markCronFrameDirty();
        $this->reconcileCronSchedule();
        // Placement tracking is soft-state: a fresh leader rebuilds its view from the mesh, and
        // places nothing it has no record of until that rebuild is settled (HIL-1217).
        Hilos::$cluster?->placement()?->onBecameLeader(
            hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND,
            $term,
        );

        // Rebuild authority from the published topics, with this node holding its claim first.
        $this->rtClaimRegistry->clear();
        $this->queueElectionRtClaims();

        // The new leader takes up the protected-mode freeze orchestration.
        Hilos::$cluster?->protectedModeLeadership()?->onBecameLeader();
        $this->protectedModeWatchdog->noteChanged();
        Hilos::$cluster?->clock()?->onBecameLeader();
    }

    /**
     * Hook called when this node loses cluster leadership.
     *
     * Fired when the coordinator steps down — on a newer observed term or on losing
     * quorum (anti-split-brain). Narrow and ex-leader only. The framework default
     * relinquishes the singleton duties this node held as leader: it stops the
     * cluster-singleton agents and resets the ensure-once so a later promotion re-runs
     * the start (the mirror of {@see WorkerServer::onBecameSingletonHost()}), and drops the
     * leader-side placement view (the next leader rebuilds it from the mesh). The placement layer
     * then tells every linked node that this node leads no more, and a node that answered to it
     * fences its placed work unless a leader takes it over (HIL-1287) - so a project override that
     * skips parent::onLostLeadership() leaves the slaves of this node running. Only the agents
     * declared {@see AgentScope::CLUSTER} with {@see AgentPlacement::LEADER} are stopped: a
     * policy-placed one lives on the node the policy picked and outlives the term, and a
     * replica was never tied to it. A project
     * may override to add its own teardown, calling parent::onLostLeadership() first.
     * Runs on the daemon master loop, so overrides must stay non-blocking.
     * An opened WebSocket stays open, so a former leader accepts browsers like any master.
     *
     * @param int $term Election term in which leadership was held and then lost
     * @throws EventLoopException When the next restart caller deadline cannot be armed or canceled
     */
    public function onLostLeadership(int $term): void
    {
        $this->invalidateRoleTick();
        Hilos::$cluster?->protectedModeLeadership()?->onLostLeadership();
        $this->policyDeclarations->suspend();
        $this->probeFleetSupervisor->suspend();
        $this->markCronFrameDirty();
        $this->suspendCronSchedule();
        try {
            $this->agentRestarts->onLostLeadership();
        } catch (EventLoopPollException $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            Logger::error('Agent restart cleanup failed during leadership loss: ' . $failure->getMessage());
        }
        $this->stopClusterSingletons();

        // Drop the leader-side placement view; the placed agents keep running (data-plane)
        // and the next leader rebuilds the view from the mesh.
        Hilos::$cluster?->placement()?->onLostLeadership();

        $this->protectedModeWatchdog->noteChanged();
        Hilos::$cluster?->clock()?->onLostLeadership();

        // And the cluster-wide map of RT ownership, which was this node's answer to a question it
        // no longer owns; the next leader rebuilds it from the mesh (HIL-696).
        $this->rtClaimRegistry->clear();
    }

    /**
     * Hook called when this node gains a quorum of the master set.
     *
     * Reconsiders unresolved placement holds on their newly available basis. Overrides
     * call parent first and remain non-blocking on the daemon master loop.
     */
    public function onQuorumGained(): void
    {
        $this->invalidateRoleTick();
        $this->noteSlaveSyncAuthorityChanged();
        $this->signalDispatcher?->notePlacementFact(null);
    }

    /**
     * Hook called when this node loses its quorum of the master set.
     *
     * Fired on every node of a minority partition (leader and followers alike). The
     * framework default fires the broad {@see onClusterWorkStop()} directive: without a
     * quorum a node must halt all in-flight business work immediately until quorum
     * returns, so a split cluster never runs the same work on both sides. A project may
     * override to add its own reaction, calling parent::onQuorumLost() first. Runs on the
     * daemon master loop, so overrides must stay non-blocking.
     *
     * A master hosting placed work arms its self-fence here whatever leader it answered to - a
     * minority has no leader to take the work over; a former leader's placed work was left
     * running before (HIL-1217).
     *
     * @throws PeerTransportException When the departing leader's placement snapshot metadata is invalid
     * @throws EventLoopException When a native placement deadline cannot be armed
     */
    public function onQuorumLost(): void
    {
        $this->invalidateRoleTick();
        Hilos::$cluster?->protectedModeLeadership()?->onFreezeAuthorityLost();
        Hilos::$cluster?->placement()?->noteQuorumLost(
            hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND,
        );
        $this->onClusterWorkStop();
    }

    /**
     * Hook called when this node must stop all in-flight cluster business work.
     *
     * The broad, cause-agnostic project directive to halt and (if it wishes) persist
     * business work: fired on quorum loss (every node of a minority partition) and on a
     * planned graceful-leave, before the node departs. Distinct from
     * {@see onLostLeadership()}, which is the ex-leader's narrow singleton teardown — a
     * follower loses no leadership yet must still stop working. The framework only
     * delivers this event; persisting and resurrecting the work is project code, which
     * resumes through the existing {@see onQuorumGained()} / {@see onBecameLeader()}
     * hooks and the slave work-grant. Default is a no-op. May fire more than once
     * (quorum lost then shutdown), so an override must be idempotent, and it runs on the
     * daemon master loop, so it must stay non-blocking.
     */
    public function onClusterWorkStop(): void
    {
        // Default: do nothing, child classes may override to persist and stop their work
    }

    /**
     * Hook called when failover could not re-place an orphaned agent on any capable node.
     *
     * Fired on the leader when a node hosting a placed agent went down and no other
     * capable+online node was available, so the agent is degraded to unplaced. The framework
     * only reports it and retries automatically once a capable node joins; a project overrides
     * to alert or shed dependent work. Default is a no-op. Runs on the daemon master loop, so
     * an override must stay non-blocking.
     *
     * @param string $agentType Agent type left unplaced
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     */
    public function onPlacementDegraded(string $agentType, ?string $agentIndex): void
    {
        // Default: do nothing, child classes may override
    }

    /**
     * @param string $agentType Agent type placed again
     * @param ?string $agentIndex Agent index
     * @param string $nodeId New host
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws EventLoopException When the next restart caller deadline cannot be armed or canceled
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    public function onRestartPlaced(string $agentType, ?string $agentIndex, string $nodeId): void
    {
        $this->agentRestarts->onRestartPlaced($agentType, $agentIndex, $nodeId);
    }

    /**
     * @param string $agentType Agent type not placed
     * @param ?string $agentIndex Agent index
     * @param string $reason Placement refusal
     * @throws EventLoopException When the next restart caller deadline cannot be armed or canceled
     */
    public function onRestartNotPlaced(string $agentType, ?string $agentIndex, string $reason): void
    {
        $this->agentRestarts->onRestartNotPlaced($agentType, $agentIndex, $reason);
    }

    /**
     * Called when a cron job should be executed
     *
     * Default implementation queues a DAEMON/CRON signal for routing via SignalRouter.
     * Override only when cron work must run directly in the daemon process.
     *
     * @param CronRule $rule Cron rule that should be executed
     * @throws InvalidArgumentException When the cron rule carries an empty name
     */
    protected function onCron(CronRule $rule): void
    {
        Hilos::$sr->queueSignal(
            new SignalSource(SignalSource::DAEMON),
            new SignalType(SignalTypeConstants::CRON),
            new SignalName($rule->name),
            new CronSignalDTO(cronName: $rule->name, cronExpression: $rule->expression),
        );
    }

    /**
     * Add a project cron rule.
     *
     * The name is accepted as {@see CronRuleOrigin::PROJECT}, so a project cannot register a name
     * under the reserved prefix or replace a framework rule that already holds it.
     *
     * @param string $name Cron job name (unique identifier)
     * @param string $expression Cron expression (minute hour day month weekday), e.g., "*\/5 * * * *"
     * @throws CronRuleNameException When the name uses the reserved framework prefix
     * @throws EventLoopException When the calendar deadline cannot be armed
     */
    protected function addCronRule(string $name, string $expression): void
    {
        $this->registerCronRule(new CronRule($name, $expression));
    }

    /**
     * Stores an already checked rule and marks the cron picture dirty.
     *
     * @param CronRule $rule Rule whose name was accepted for its origin
     * @throws EventLoopException When the calendar deadline cannot be armed
     */
    private function registerCronRule(CronRule $rule): void
    {
        $this->cronRules[$rule->name] = $rule;
        $this->markCronFrameDirty();
        $this->reconcileCronSchedule();
    }

    /**
     * Update cron rule expression.
     *
     * @param string $name Cron job name
     * @param string $expression New cron expression (minute hour day month weekday)
     * @return bool True if rule was found and updated
     * @throws EventLoopException When the calendar deadline cannot be armed
     */
    protected function updateCronRule(string $name, string $expression): bool
    {
        if (!isset($this->cronRules[$name])) {
            return false;
        }

        $this->cronRules[$name]->expression = $expression;
        $this->markCronFrameDirty();
        $this->reconcileCronSchedule();
        return true;
    }

    /**
     * Remove cron rule.
     *
     * @param string $name Cron job name
     * @return bool True if rule was found and removed
     * @throws EventLoopException When the calendar deadline cannot be canceled
     */
    protected function removeCronRule(string $name): bool
    {
        if (!isset($this->cronRules[$name])) {
            return false;
        }

        unset($this->cronRules[$name]);
        $this->markCronFrameDirty();
        $this->reconcileCronSchedule();
        return true;
    }

    /**
     * Get all cron rules.
     *
     * @return array<string, CronRule> Cron rules by name
     */
    public function getCronRules(): array
    {
        return $this->cronRules;
    }

    /**
     * Registers a daemon cron rule for each daemon-mechanism backup schedule entry.
     *
     * The framework owns backup scheduling: the daemon-mechanism entries of the project backup
     * schedule ({@see BackupSchedule}) become daemon cron rules here, so when one fires
     * {@see onCron()} routes its named DAEMON/CRON signal to the backup agent. Gated on
     * {@see EnvConstants::BACKUP_ENABLED} so a disabled subsystem registers nothing; the default
     * schedule is entirely agent-mechanism, so a project that opts into no daemon entries also
     * registers nothing. Delivering the named signal to the backup agent is the project's
     * routing concern (schedule-name ownership via topology, or a forward from its default cron
     * owner).
     *
     * @throws BackupScheduleException When the project backup schedule is malformed
     */
    private function registerBackupCronRules(): void
    {
        if (!Hilos::$env[EnvConstants::BACKUP_ENABLED]->bool()) {
            return;
        }

        foreach (BackupSchedule::fromCatalog()->daemonEntries() as $entry) {
            $this->registerCronRule(new CronRule($entry->name, $entry->expression, $entry->origin));
        }
    }

    /**
     * Register the master-local clock check only for a clustered node.
     *
     * @throws EnvException When the cluster-enabled flag cannot be read
     */
    private function registerClusterClockCheckRule(): void
    {
        if (Hilos::$cluster?->isEnabled()) {
            $this->registerCronRule(new CronRule(
                ClusterClock::CRON_RULE,
                ClusterClock::CRON_EXPRESSION,
                CronRuleOrigin::FRAMEWORK,
            ));
        }
    }

    /**
     * Registers the daemon master as the non-agent truth source for the protected-mode
     * runtime singleton, on every process that carries runtime state.
     *
     * Protected mode is a daemon-owned framework singleton: the leader master writes the
     * freeze row by its own decision and each follower master writes it in reaction to the
     * peer QUIESCE/LIFT frames, so no owner agent stands behind the write. The RT write-guard
     * accepts such an agent-less writer only for a collection-wide source, so every node's
     * master registers one here (this runs on the master, so the guard checks against this
     * process's registry). The early return is not a project opting out - the framework mounts
     * the row for every project that has an RT context, so it means Hilos::$rt is null and there
     * is no runtime state in this process to own.
     */
    private function registerProtectedModeTruthSource(): void
    {
        if (Hilos::$rt?->hilosProtectedModeRuntime === null) {
            return;
        }

        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
    }

    /**
     * Registers the daemon master as the non-agent truth source for the test-only table lag
     * singleton (HIL-1020).
     *
     * The master answers `test:table:lag` itself, the way it answers `test:connection:drop`, so no
     * owner agent stands behind the write, and the RT write-guard accepts such an agent-less writer
     * only for a collection-wide source. Like the protected-mode row it is node-local: the lag
     * holds on the node whose master took the command, and a replica of it would be one node's lag
     * overwriting another's. The early return means Hilos::$rt is null - the framework mounts the
     * row for every project that has an RT context.
     */
    private function registerTableLagTruthSource(): void
    {
        if (Hilos::$rt?->hilosTableLagRuntime === null) {
            return;
        }

        RtTruthSourceRegistry::registerDaemon(StateTableLagRuntime::RT_ITEM);
    }

    /**
     * Registers the daemon master as the non-agent truth source for the test-only table refusal
     * singleton (HIL-1131).
     *
     * The master answers `test:table:refuse` itself, the way it answers `test:table:lag`, so no
     * owner agent stands behind the write, and the RT write-guard accepts such an agent-less writer
     * only for a collection-wide source. Like the lag row it is node-local: the refusal holds on the
     * node whose master took the command, and a replica of it would be one node's refusal
     * overwriting another's. The early return means Hilos::$rt is null - the framework mounts the
     * row for every project that has an RT context.
     */
    private function registerTableRefusalTruthSource(): void
    {
        if (Hilos::$rt?->hilosTableRefusalRuntime === null) {
            return;
        }

        RtTruthSourceRegistry::registerDaemon(StateTableRefusalRuntime::RT_ITEM);
    }

    /**
     * Registers the daemon master as the non-agent truth source for the admin view mode singleton
     * (HIL-1249).
     *
     * The master writes the row twice over and no agent stands behind either write: once at the end
     * of {@see boot()} with what the start decided, and in answer to `test:admin-view-mode` on a
     * stand. The row is node-local: it says what this node decided, and a replica of it would be one
     * node's decision overwriting another's. The early return means Hilos::$rt is null - the
     * framework mounts the row for every project that has an RT context.
     */
    private function registerAdminViewModeTruthSource(): void
    {
        if (Hilos::$rt?->hilosAdminViewModeRuntime === null) {
            return;
        }

        RtTruthSourceRegistry::registerDaemon(StateAdminViewModeRuntime::RT_ITEM);
    }

    /**
     * Puts back the freeze this node went down under, before a single socket is bound.
     *
     * Runtime state is memory only, so without this a daemon restarted in the middle of a restore
     * comes back open and serves clients over a half-written database - the one failure protected
     * mode exists to prevent, reached by the mundane route of a restart. The read happens here, at
     * the end of composition and before {@see run()} starts any server, so the first handshake after
     * the restart is already locked out. It has to run after
     * {@see registerProtectedModeTruthSource()}: the write it makes is refused until this master is
     * the row's registered writer.
     *
     * The node comes back frozen with nothing running behind it, which is exactly what
     * {@see ProtectedModeWatchdog} reports on its first tick - so the operator hears about it
     * through the one channel that already exists, and the way out stays the operator ladder. On a
     * single node the ladder is taken by the switch {@see run()} builds, which adopts this row as the
     * freeze it holds ({@see StandaloneProtectedMode::adoptStandingFreeze()}).
     *
     * A file that cannot be read refuses the startup rather than degrading to "no freeze": it is
     * there because this node was frozen, and guessing the other way opens it.
     *
     * @throws EnvException When the daemon log path the freeze is stored beside cannot be read
     * @throws ProtectedModeFreezeUnreadableException When a freeze was left on disk and cannot be read
     * @throws RtActionsCollectionNameNullException When the freeze row has no collection name to sync under
     * @throws RtTruthSourceWriteNotAllowedException When this master may not write the freeze row
     */
    private function restoreProtectedModeFreeze(): void
    {
        $view = Hilos::$rt?->hilosProtectedModeRuntime;
        if ($view === null) {
            return;
        }

        $row = new ProtectedModeFreezeStore()->load();
        if ($row === null || $row->phase === StateProtectedModeRuntime::PHASE_INACTIVE) {
            return;
        }

        $view->actions->restoreFromDisk($row);
        $this->protectedModeWatchdog->markRestoredFromDisk();

        Logger::warning(
            "Protected mode: this node came up still frozen for '"
            . ($row->operation ?? self::UNNAMED_FROZEN_OPERATION)
            . "' on phase '{$row->phase}'; the operation behind it did not survive the restart",
        );
    }

    /**
     * Decides the admin view mode of this node and puts it on the node's runtime row (HIL-1249).
     *
     * Here, at the end of composition, because the decision reads the log directory and on
     * production the database, and this is the last moment before {@see run()} binds a server or
     * starts a worker: a one-time bootstrap read, which the master is allowed before its loop. Every
     * worker is handed the row by the master when it comes up - every mounted singleton is read
     * process-wide - so none of them ever reads the mode before it is decided. It has to run
     * after {@see registerAdminViewModeTruthSource()}: the write is refused until this master is
     * the row's registered writer.
     *
     * {@see AdminViewModeStartup::run()} never refuses the start, so neither does this: a latch it
     * cannot read keeps the mode off with an ERROR line, and the node comes up.
     *
     * @throws RtActionsCollectionNameNullException When the mode row has no collection name to sync under
     * @throws RtTruthSourceWriteNotAllowedException When this master may not write the mode row
     */
    private function applyAdminViewMode(): void
    {
        $enabled = AdminViewModeStartup::run();
        Hilos::$rt?->hilosAdminViewModeRuntime?->actions->set($enabled);
    }

    /**
     * Registers the daemon master as a truth source for the pending token rotations, so it
     * may burn the row whose ticket a handshake just traded (HIL-582).
     *
     * The one runtime collection with two writers, and the split is by act rather than by
     * row: the agent owning the session seam announces a rotation from a worker, and the
     * master ends it on the 101 that spends its ticket. Neither can do the other's half -
     * the announcement needs the session ORM the master must not touch, and the burn has to
     * happen in the same breath as the Set-Cookie, or a ticket would buy a second handshake.
     * Both registrations are process-local, so this one covers the master alone and does not
     * hand any worker a license to write.
     *
     * The early return means this process carries no runtime state at all - the framework
     * mounts the collection for every project that has an RT context - and a project whose
     * agent never claims the store simply never has a row here to burn.
     */
    private function registerSessionRotationTruthSource(): void
    {
        if (Hilos::$rt === null) {
            return;
        }

        RtTruthSourceRegistry::registerDaemon(StateHilosSessionRotation::RT_COLLECTION);
    }

    /**
     * Registers this node's master as the truth source for the cluster roster, and publishes it
     * for the first time (HIL-337).
     *
     * The third agent-less writer, and it is neither of the other two. Like the protected-mode
     * row it is node-local - every master writes its own copy and the mesh is never told, which
     * is what keeps the roster readable through a lost quorum or a split, since it is this node's
     * own observation rather than a frozen replica of an owner it can no longer reach. Unlike it,
     * what it writes is not about this node but about all of them: the master is the only process
     * holding {@see ClusterRegistry}, so without this a worker had no way to learn that any other
     * node exists.
     *
     * The first publication belongs here rather than to a later event because on a node started
     * without clustering there is no later event: membership never changes, and a reader that
     * found the collection empty until something happened would wait forever.
     *
     * The early return means this process carries no runtime state at all - the framework mounts
     * the collection for every project that has an RT context.
     */
    private function registerClusterNodesTruthSource(): void
    {
        if (Hilos::$rt === null) {
            return;
        }

        RtTruthSourceRegistry::registerDaemon(StateHilosClusterNode::RT_COLLECTION);
        $this->publishClusterNodes();
    }

    /**
     * Brings the runtime roster level with what the registry says right now (HIL-337).
     *
     * Rebuilt from {@see ClusterRegistry::snapshot()} rather than from whatever the event that
     * called it carried: the registry also changes where no observer is invoked - a reload merges
     * this node's own re-read record - and a mirror assembled from caught events would drift from
     * its source exactly there, which is to say silently and permanently. The membership version
     * is the guard, and it only saves the walk: an unmoved row queues no frame anyway, because
     * {@see RtState::sync()} diffs it against the baseline it kept.
     *
     * Rows are only ever written, never dropped. That is the registry's own contract - it marks a
     * departed node offline instead of forgetting it - and a roster that dropped rows would answer
     * "no such node" for a node that is merely down.
     *
     * Nothing is written to the log on the way through. Membership events are rare, but it is the
     * master that handles them, and the one process that must not be delayed is the last place to
     * spend a line on something going right.
     *
     * Nothing is thrown out of here either. A write this master is not (or no longer) the source
     * for raises, and an exception escaping the master loop ends {@see run()} and takes the node
     * down - so the failure is written and the node goes on serving, the same contract
     * {@see sendToAgent()} keeps for the same reason. That contract is why the catch below wears
     * the read-refusal marker rather than letting the wiring refusal past it: everywhere else a
     * refusal is raised so it cannot be mistaken for an answer, and here there is no caller to
     * raise it to - only the loop, which would end.
     */
    private function publishClusterNodes(): void
    {
        if (Hilos::$rt === null) {
            return;
        }

        try {
            if (Hilos::$cluster?->isEnabled() !== true) {
                $nodeId = Hilos::$cluster?->localNodeId() ?? StateHilosClusterNode::STANDALONE_NODE_ID;
                // Published once and never again: with no cluster there is no membership to
                // change, and the row's own presence is what records that it has been said.
                if (isset(Hilos::$rt->hilosClusterNodes[$nodeId])) {
                    return;
                }

                Hilos::$rt->hilosClusterNodes->actions->publish(
                    $nodeId,
                    Hilos::$cluster?->localNodeName() ?? NodeName::fromEnv(),
                    NodeRole::Master->value,
                    [],
                    null,
                    true,
                    microtime(true),
                );

                return;
            }

            $registry = Hilos::$cluster->registry();
            $version = $registry->version();
            if ($this->publishedClusterVersion === $version) {
                return;
            }

            foreach ($registry->snapshot() as $node) {
                Hilos::$rt->hilosClusterNodes->actions->publish(
                    $node->nodeId,
                    $node->name,
                    $node->role->value,
                    $node->capabilities,
                    $node->address?->toString(),
                    $node->online,
                    $node->lastSeen,
                );
            }

            // Stamped only once the whole snapshot is through, so a publication that broke halfway
            // is retried by the next membership event rather than remembered as done.
            $this->publishedClusterVersion = $version;
        // The master loop is the one place a refusal may not leave by a throw, and the line
        // below names its species and its message, so nothing about it is hidden either.
        // read-refusal-swallowed: a throw here would end run() and take the node down
        } catch (Throwable $e) {
            Logger::error(
                'Cluster nodes: publishing ' . StateHilosClusterNode::RT_COLLECTION . ' failed: '
                . get_class($e) . ': ' . $e->getMessage(),
            );
        }
    }

    /**
     * Names the one runtime collection every node's master writes beside its owning agent.
     *
     * The two registrations above are what the node-level ownership map cannot see: it is built
     * from agent reports, and these two writers are masters. They are opposites, which is why the
     * exception is this narrow. The protected-mode freeze row is node-local by design - each
     * master writes its own - so it is nobody's to announce and is refused as any other write of
     * a collection this node writes itself. The rotation store is the opposite: one cluster-wide
     * store, written by the agent that owns the session seam and by whichever master trades a
     * ticket on a 101 (HIL-582). That second writer is a master, on any node, so the burn travels
     * and is applied where the agent lives. That is bookkeeping, not the guard of the one-time
     * property: a ticket whose burn did not travel can be presented again only by the browser that
     * did not receive its 101, the person it was issued to (HIL-1047).
     *
     * @param string $collectionKey Runtime collection a write belongs to
     * @return bool True for the collection masters co-write with its owner
     */
    private static function isMasterCoWritten(string $collectionKey): bool
    {
        return $collectionKey === StateHilosSessionRotation::RT_COLLECTION;
    }

    /**
     * Names the runtime collections a node hands over when another node links to it.
     *
     * The rotation store is the one that is not, and its reason is its own (HIL-589): a ticket
     * lives for seconds and is spent once, so a node that just came up has no use for the ones
     * outstanding before it existed - the deltas bring it whatever is issued from now on, which
     * is everything it can ever trade. Handing the store over would replace a live store with a
     * list of tickets about to expire, for no reader.
     *
     * A separate predicate from {@see isMasterCoWritten()}, which names the same collection
     * today. They answer different questions - who may write it, and what is offered on a new
     * link - and a single predicate serving both would answer one of them wrongly for the very
     * next store that needs only one of the two. If a third such list appears, that is the
     * signal to stop naming stores here and give the rows tombstones instead.
     *
     * @param string $collectionKey Runtime collection a hand-over would carry
     * @return bool True when a node linking to this one is offered the collection
     */
    public static function isHandedOverInSnapshot(string $collectionKey): bool
    {
        return $collectionKey !== StateHilosSessionRotation::RT_COLLECTION;
    }

    /**
     * Tells whether a write to a runtime collection is this node's to announce to the mesh.
     *
     * Announcing is a claim of ownership, and this node may make it for what its own agents
     * registered - {@see RtNodeSourceMap} is that list - plus the store every master co-writes.
     * Everything else it holds is somebody else's, kept current by that owner's announcements:
     * passing such a write on would make this node a second source of it, which is the split the
     * receiving side warns about rather than an update.
     *
     * @param string $collectionKey Runtime collection the write belongs to
     * @return bool True when the mesh should hear about the write
     */
    private function announcesRtCollection(string $collectionKey): bool
    {
        return $this->agentManagerDaemon->rtNodeSourceMap()->owns($collectionKey)
            || self::isMasterCoWritten($collectionKey);
    }

    /**
     * Check cron jobs and execute if needed.
     *
     * Checks all cron rules and executes jobs that are due.
     * This method is called on each loop iteration but only
     * performs actual checks once per minute for performance.
     * Optimized: first checks if minute changed, only then checks rules.
     * Cron jobs are only executed after workers are ready.
     * Checks happen at the start of each minute for precise timing.
     *
     * @throws EnvException When the project time zone cannot be read
     * @throws InvalidArgumentException When a cron rule carries an empty name
     */
    private function checkCronJobs(): void
    {
        // Don't run cron jobs until workers are ready
        if (!$this->workersReady) {
            return;
        }

        // Lightweight check: only check cron rules when minute changes
        // Use minute-level timestamp for precise minute-level comparison
        $currentMinuteTimestamp = (int)floor(time() / 60);

        // Early return if still in the same minute - no need to check rules
        if ($this->lastCronCheckMinute === $currentMinuteTimestamp) {
            return;
        }

        $this->lastCronCheckMinute = $currentMinuteTimestamp;

        // Check each cron rule when minute changed
        foreach ($this->cronRules as $rule) {
            $this->runCronRuleIfDue($rule);
        }
    }

    /**
     * Checks one cron rule and runs it when due: the step of {@see checkCronJobs()} for each rule.
     *
     * @param CronRule $rule Rule to check
     * @throws EnvException When the project time zone cannot be read
     * @throws InvalidArgumentException When the cron rule carries an empty name
     */
    private function runCronRuleIfDue(CronRule $rule): void
    {
        if ($rule->shouldRun()) {
            if ($rule->name === ClusterClock::CRON_RULE) {
                Hilos::$cluster?->clock()?->checkAll();
            } else {
                $this->onCron($rule);
            }
            $this->markCronFrameDirty();
        }
    }

    /**
     * Fires a rule of this daemon once now, for test:cron:fire, and words the console's answer.
     *
     * Refused where its schedule would not run either: a rule this daemon does not hold, a node
     * that is not the leader, workers not ready yet. Otherwise the rule is armed and checked at
     * once by the step {@see checkCronJobs()} takes for each rule, past that method's minute guard,
     * which is the scheduler's and not the rule's: only the armed rule is checked, and its own
     * guard keeps the schedule from firing it again in the same minute.
     *
     * @param string $correlationId Held console correlation
     * @param string $ruleName Name of the daemon's rule to fire
     * @return CommandReplyDTO The moment it fired, in epoch milliseconds, or the refusal
     */
    private function fireDaemonCronRuleForTest(string $correlationId, string $ruleName): CommandReplyDTO
    {
        if (!NonProductionGate::admitted()) {
            return CommandReplyDTO::error($correlationId, TestOnlyCommandOnProductionException::message(CliCommands::CRON_TEST_FIRE));
        }
        $rule = $this->cronRules[$ruleName] ?? null;
        if ($rule === null) {
            return CommandReplyDTO::error($correlationId, "The daemon has no cron rule {$ruleName}.");
        }
        if (!$this->amLeader()) {
            return CommandReplyDTO::error($correlationId, 'Daemon cron rules run on the leader; this node is not the leader.');
        }
        if (!$this->workersReady) {
            return CommandReplyDTO::error($correlationId, "The daemon's workers are not ready yet.");
        }

        try {
            $rule->fireOnNextCheck();
            $this->runCronRuleIfDue($rule);
        } catch (Throwable $failure) {
            return CommandReplyDTO::error($correlationId, $failure->getMessage());
        }

        return CommandReplyDTO::ok($correlationId, [
            CommandConstants::FIELD_FIRED_AT => $rule->lastFiredAt === null ? null : $rule->lastFiredAt * TimeConstants::MS_PER_SECOND,
        ]);
    }

    /**
     * The decoded selector addresses cancellation only; the current rule owns the exact key.
     *
     * @param string $pauseId Unpadded base64url JSON tuple received from the command channel
     * @return array{?string, string} Owner and rule at this serialization boundary
     * @throws InvalidFormatException When the key is not a complete canonical pause id
     */
    private function decodeCronPauseId(string $pauseId): array
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/D', $pauseId) !== 1) {
            throw new InvalidFormatException("No pause {$pauseId}");
        }
        $json = base64_decode(strtr($pauseId, '-_', '+/'), true);
        if ($json === false || rtrim(strtr(base64_encode($json), '+/', '-_'), '=') !== $pauseId) {
            throw new InvalidFormatException("No pause {$pauseId}");
        }
        $selector = json_decode($json);
        if (!is_array($selector) || !array_is_list($selector) || count($selector) !== self::CRON_PAUSE_SELECTOR_FIELDS
            || ($selector[0] !== null && (!is_string($selector[0]) || $selector[0] === ''))
            || !is_string($selector[1]) || $selector[1] === ''
            || !is_string($selector[2]) || preg_match('/^[a-f0-9]{32}$/D', $selector[2]) !== 1) {
            throw new InvalidFormatException("No pause {$pauseId}");
        }
        return [$selector[0], $selector[1]];
    }

    /**
     * @param string $correlationId Held command correlation
     * @param string $ruleName Current registered daemon rule
     * @param CronScheduleTestOperation $operation Pause mutation
     * @param string $pauseId Exact pause key
     * @return CommandReplyDTO Applied mutation or owner refusal
     */
    private function changeDaemonCronScheduleForTest(
        string $correlationId,
        string $ruleName,
        CronScheduleTestOperation $operation,
        string $pauseId,
    ): CommandReplyDTO {
        $rule = $this->cronRules[$ruleName] ?? null;
        if ($rule === null) {
            return CommandReplyDTO::error($correlationId, "The daemon has no cron rule {$ruleName}.");
        }
        if (!$this->amLeader()) {
            return CommandReplyDTO::error($correlationId, 'Daemon cron rules run on the leader; this node is not the leader.');
        }
        if (!$this->workersReady) {
            return CommandReplyDTO::error($correlationId, "The daemon's workers are not ready yet.");
        }
        if ($operation === CronScheduleTestOperation::Pause) {
            $rule->pauseSchedule($pauseId);
        } else {
            try {
                $rule->resumeSchedule($pauseId);
            } catch (CronException) {
                return CommandReplyDTO::error($correlationId, "No pause {$pauseId}");
            }
        }
        Logger::info("Cron schedule {$operation->value} daemon/{$ruleName}: pause {$pauseId}");
        return $operation === CronScheduleTestOperation::Pause
            ? CommandReplyDTO::ok($correlationId, [CommandConstants::FIELD_PAUSE_ID => $pauseId])
            : CommandReplyDTO::ok($correlationId);
    }

    /**
     * Returns manager name for logging.
     *
     * @return string Manager name for logging.
     */
    protected function getManagerName(): string
    {
        return "Daemon";
    }

    /**
     * Logs error message.
     *
     * @param string $message Error message to log.
     */
    protected function logError(string $message): void
    {
        Logger::error($message);
    }

    /**
     * Logs exception message.
     *
     * @param string $message Exception message to log.
     */
    protected function logException(string $message): void
    {
        Logger::error($message);
    }

    /**
     * Logs shutdown message.
     *
     * @param string $message Shutdown message to log.
     */
    protected function logShutdown(string $message): void
    {
        Logger::error($message);
    }

    /**
     * Answers a failure the master contained, for the project to react to.
     *
     * Empty by default: a node that swallows a bad connection and keeps serving is the
     * framework's behavior, and this is where a project adds its own on top of it. The
     * units that reach here are the master's ({@see MasterFailureUnit}) - a connection,
     * an accept, an iteration of the loop, and the hook itself.
     *
     * Called AFTER the journal line and never instead of it. The record of a contained
     * failure is not overridable, because a guard whose record a project can replace is
     * the silent place the guard was built to prevent.
     *
     * Called on EVERY contained failure, not in step with the journal's rate limiter.
     * The limiter keeps a storm out of the log; a project counting failures needs the
     * storm counted honestly, since the storm is the thing worth reacting to. In one it
     * is called hundreds of times a minute.
     *
     * It must not throw - a failure raised here is written as the hook's own and the
     * hook is not called with it again ({@see reportContainedFailure()}).
     *
     * It runs on the master loop, which serves every connection of this node, so it does
     * no database, no file, no network and no waiting: nothing costlier than a line or a
     * counter. Anything above that leaves through {@see MasterSignalSender} - a signal to
     * an agent or to the workers of this node, where blocking is allowed
     * (docs/agents/architecture/daemon-lifecycle.md).
     *
     * Not to be confused with {@see onException()}: that one answers a failure PHP could
     * not place anywhere and asks the process to leave, while this one is a report in the
     * other direction - the failure was caught and life goes on.
     *
     * @param ContainedFailure $failure Failure, the unit it belongs to and where it happened
     */
    protected function onContainedFailure(ContainedFailure $failure): void
    {
    }

    /**
     * Answers a worker that died hosting agents, for the project to react to.
     *
     * Empty by default: the framework has already done the whole of its part by the time this
     * is called - the agents are off the roster, so the next frame addressed to one starts it
     * again, and whatever the leader's bootstrap started comes back on its next tick. This is
     * where a project adds what only it knows, and usually that is nothing.
     *
     * Called AFTER the journal line and never instead of it, the same bargain
     * {@see onContainedFailure()} keeps. The record of a lost worker is not overridable,
     * because it is the one report that answered a day of looking for silent mail.
     *
     * NOT a failure hook. No throwable reaches here, because a death observed on a socket has
     * none, and no {@see MasterFailureUnit} names a worker - a unit there is what can fail
     * without its neighbours being any the worse for it, and every agent on this worker is
     * worse off. NOT {@see onPlacementDegraded()} either: that one is the leader saying an
     * agent could be placed nowhere at all, while these come back on this node by themselves.
     *
     * What it is for is the work that was in flight on that worker and nobody will finish:
     * a project that handed an agent a job and is waiting for the answer learns here that the
     * answer is not coming. Restarting the agent is not its business - that already happens.
     *
     * It must not throw - a failure raised here is written as the hook's own and the hook is
     * not called with it again ({@see reportAgentsLostWithWorker()}).
     *
     * It runs on the master loop, which serves every connection of this node, so it does no
     * database, no file, no network and no waiting: nothing costlier than a line or a counter.
     * Anything above that leaves through {@see MasterSignalSender}.
     *
     * @param int $workerIndex Index of the worker that died
     * @param bool $isMonopolistic True when that worker was monopolistic
     * @param list<string> $agentIds Ids of the agents it was hosting, in roster order
     */
    protected function onAgentsLostWithWorker(int $workerIndex, bool $isMonopolistic, array $agentIds): void
    {
    }

    /**
     * Handles error event.
     *
     * Sets exit flag to stop daemon loop, and marks the departure forced: a node leaving
     * over a PHP error did not leave healthy.
     */
    protected function onError(): void
    {
        $this->departure = DaemonDeparture::Failed;
        $this->shouldExit = true;
    }

    /**
     * Handles exception event.
     *
     * Sets exit flag to stop daemon loop, and marks the departure forced. In production
     * this never reaches the return from run() at all - PHP ends the process itself after
     * an uncaught exception - and it is marked so that the list of forced paths is
     * complete in one place.
     */
    protected function onException(): void
    {
        $this->departure = DaemonDeparture::Failed;
        $this->shouldExit = true;
    }

    /**
     * Handles shutdown event.
     *
     * Sets exit flag to stop daemon loop, and marks the departure forced. Like
     * {@see onException()} it does not reach the return from run() in production, PHP
     * being on its way out of the process already; it is marked for the same reason.
     */
    protected function onShutdown(): void
    {
        $this->departure = DaemonDeparture::Failed;
        $this->shouldExit = true;
    }

    /**
     * Handles shutdown signal event.
     *
     * Daemon-specific shutdown logic (none needed).
     */
    protected function onShutdownSignal(): void
    {
        // Daemon-specific shutdown logic (none needed)
    }

    /**
     * Handles restart signal event.
     *
     * Daemon-specific restart logic (none needed).
     */
    protected function onRestartSignal(): void
    {
        // Daemon-specific restart logic (none needed)
    }

}
