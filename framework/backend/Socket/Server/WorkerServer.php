<?php

declare(strict_types=1);

namespace Hilos\Socket\Server;

use Hilos\Backup\Agent\BackupAgent;
use Hilos\Core\Analytics\VisitRestore;
use Hilos\Socket\Client\WorkerVisitDispatch;
use Hilos\Utils\Helpers\RandomHelper;
use Hilos\Core\Daemon\ActionRequestSource;
use Hilos\Core\Daemon\AgentSignalHolds;
use Hilos\Core\Daemon\DirectSignalDecision;
use Hilos\Core\Daemon\SignalDispatch;
use Generator;
use WeakMap;
use WeakReference;
use Closure;
use Hilos\Cluster\Peer\Topic\ConnectionsApplied;
use Hilos\Cluster\Peer\Topic\ConnectionsOrder;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Core\Agent\Daemon\AgentStartSink;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\PlacementRecovery;
use Hilos\Cluster\Exception\ClusterConfigurationException;
use Hilos\Cluster\Exception\ClusterDisabledException;
use Hilos\Cluster\Placement\PlacementCapabilityRequirements;
use Hilos\Cluster\Placement\PlacementExecutor;
use Hilos\HilosException;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\RtWriteBackpressureException;
use Hilos\Runtime\Exception\Actions\RtActionsCollectionNameNullException;
use Hilos\Runtime\Exception\TruthSource\RtTruthSourceWriteNotAllowedException;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\ProtectedMode\FreezeDispatchBudget;
use Hilos\ProtectedMode\FrozenAgentPlacement;
use Hilos\ProtectedMode\ProtectedModeAgentFreezer;
use Hilos\ProtectedMode\ProtectedModeFreezeStore;
use Hilos\ProtectedMode\ProtectedModeSwitch;
use Hilos\ProtectedMode\VisitRestoreMark;
use Hilos\Cluster\Placement\ResourceProfile;
use Hilos\Cluster\Probe\ClusterProbe;
use Hilos\Constants\AgentConstants;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\LogStreamConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\WorkerConstants;
use Hilos\Core\Agent\AgentId;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\PageHandoffIdentity;
use Hilos\Core\Daemon\PeerPageOpening;
use Hilos\Core\Agent\AgentRegistry;
use Hilos\Core\Daemon\ContainedFailure;
use Hilos\DaemonSection\DaemonWorkerBusy;
use Hilos\DaemonSection\DaemonWorkerPicture;
use Hilos\Core\Daemon\LiveConnectionRoster;
use Hilos\Core\Daemon\Master\MasterFailureUnit;
use Hilos\Core\Daemon\PageAgentRestartDoor;
use Hilos\Core\Daemon\ProtectedModeSnapshotSource;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Agent\Exception\AgentDaemonCreationFailedException;
use Hilos\Core\Agent\Exception\AgentNotFoundException;
use Hilos\Core\Agent\Exception\AgentNotLinkedToWorkerException;
use Hilos\Core\Agent\Exception\NoSuitableWorkerException;
use Hilos\Core\Agent\Exception\WorkerClientNotFoundException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\LogicException as FrameworkLogicException;
use Hilos\Core\Exception\Process\CouldNotStartException;
use Hilos\Core\Exception\Process\FailedToClosePipeException;
use Hilos\Core\Exception\Process\FailedToGetStatusException;
use Hilos\Core\Exception\Process\FailedToReadStdOutException;
use Hilos\Core\Exception\Process\FailedToSetNonBlockingException;
use Hilos\Core\Exception\Process\FailedToSetStdErrException;
use Hilos\Core\Exception\Process\FailedToTerminateProcessException;
use Hilos\Core\Exception\Process\FailedToWriteStdInException;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Process;
use Hilos\Core\Daemon\MasterHeartbeat;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\ReadyWork;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Constants\TimeConstants;
use Hilos\Files\Upload\UploadWorkerWrite;
use Hilos\Files\Upload\UploadMemoryDeliverySink;
use Hilos\Socket\WebSocket\Delivery\DeliveryCleanup;
use Hilos\Socket\WebSocket\Delivery\DeliverySettingsSink;
use Hilos\Files\Upload\UploadMemoryWorkerLifetime;
use Hilos\Socket\WebSocket\DTO\WebSocketFrameBinarySignalDTO;
use Hilos\Core\Router\Destination\AgentAddressedDestination;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\Destination\RemoteAgentDestination;
use Hilos\Core\Router\Destination\UnknownAgentDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\LocalAgentSignalSend;
use Hilos\Core\Router\SignalDelivery;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Environment\Exception\EnvException;
use Hilos\Fs\Exception\DirectoryCreateException;
use Hilos\Fs\FsPath;
use Hilos\Hilos;
use Hilos\Log\AgentLogStream;
use Hilos\Notification\Delivery\DeliveryChannelOwners;
use Hilos\ProtectedMode\DaemonProtectedModeExecutor;
use Hilos\Runtime\State\Item\HilosClusterNode as StateHilosClusterNode;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Socket\Client\ClientInterface;
use Hilos\Socket\Client\Interface\WorkerClientInterface;
use Hilos\Socket\Client\WorkerAgentDeliveries;
use Hilos\Socket\Client\WorkerAgentDelivery;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\SocketException;
use Hilos\Socket\Client\WorkerDeliveryPackingException;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusal;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\Worker\WorkerCircleWork;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\DbReHydrateCompleteDTO;
use Hilos\Socket\Worker\DTO\SystemSignalDTO;
use Hilos\Status\Exception\StatusComponentDeclarationException;
use Hilos\Utils\Helpers\ArgumentHelper;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Utils\ClientReadFailureLog;
use Hilos\Utils\Logger;
use Hilos\ProtectedMode\ProtectedModeSourceBinding;
use Random\RandomException;
use Throwable;
use LogicException;
use Hilos\Core\Daemon\CronFireTestDoor;
use Hilos\Core\Daemon\AccountOperationProbeTestDoor;
use Hilos\Core\Daemon\DaemonNodeReportTestDoor;
use Hilos\Core\Daemon\TestOrmForgetDoor;
use Hilos\Socket\Worker\DTO\WorkerRegisterDTO;
use Hilos\Socket\Worker\DTO\WorkerTestCronFireDTO;
use Hilos\Socket\Worker\DTO\WorkerTestAccountOperationProbeDTO;
use Hilos\Socket\Worker\DTO\WorkerTestCronScheduleDTO;
use Hilos\Socket\Worker\WorkerBusy;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Socket\Worker\DTO\WorkerTestOrmForgetDTO;

/**
 * WorkerServer - Worker communication server implementation.
 *
 * Manages worker server socket and accepts incoming connections from workers.
 * Also manages worker processes lifecycle - starts, monitors and stops them.
 * Works with epoll in daemon main loop.
 *
 * This is an abstract class - child classes must implement onStart() and onInitialWorkersReady().
 * Agent manager daemon is passed via constructor.
 *
 * @extends AbstractServer<WorkerClientInterface>
 */
abstract class WorkerServer extends AbstractServer implements
    PlacementCapabilityRequirements,
    ProtectedModeAgentFreezer
{
    /** Second wave of a stop: the first wave still has workers running. */
    private const int SECOND_WAVE_WAITING = 0;

    /** Second wave: first-wave exits and links are settled; final dispatch is awaited. */
    private const int SECOND_WAVE_FIRST_GONE = 1;

    /** Second wave: the complete final-frame prefix has passed dispatch. */
    private const int SECOND_WAVE_DISPATCHED = 2;

    /** Second wave: agent_stop went to the held agents; their workers go once each has reported them stopped. */
    private const int SECOND_WAVE_AGENTS_STOPPED = 3;

    /** Initial local confirmed-signal allowance, in Unix epoch milliseconds from admission. */
    private const int AGENT_DELIVERY_TIMEOUT_MS = 30_000;

    private const int VISIT_START_BYTES = 8;

    /** Maximum worker wait probes visited in one portion. */
    private const int WORKER_WAITS_PER_PORTION = 64;

    /** Maximum released stop-report starts visited in one portion. */
    private const int STOP_REPORT_WAITS_PER_PORTION = 64;

    /** Maximum held agent or process stops visited in one second-wave portion. */
    private const int SECOND_WAVE_STOPS_PER_PORTION = 64;

    /**
     * How long an agent waits in {@see self::$agentsAwaitingWorker} for a worker that is on its way to
     * connect, regular and monopolistic alike (HIL-1671).
     *
     * One phase of the start, not the whole of it: the data sources the worker then waits for keep
     * their own {@see AgentConstants::START_DEADLINE_SECONDS}.
     */
    private const float WORKER_CONNECT_WAIT_SECONDS = 10.0;

    /** Retry a refused initial announcement at its former process-check cadence. */
    private const float INITIAL_REGISTRATION_RETRY_SECONDS = 1.0;

    /**
     * Agent types the full-stop policy leaves running, besides the initiator the row names.
     *
     * The start gate, the stop walk and the published list all read this one list, in this order.
     *
     * @var list<string>
     */
    private const array PROTECTED_MODE_PRESERVED_AGENT_TYPES = [
        HilosAgentType::HILOS_MAIL,
        HilosAgentType::HILOS_STATUS,
    ];

    /** Bounds preparation independently of the portion of stops or replays. */
    private const int PROTECTED_MODE_PREPARATION_PER_PORTION = 64;

    /** Maximum agents one roster portion stops or brings back, like {@see self::SECOND_WAVE_STOPS_PER_PORTION} (HIL-2122). */
    private const int PROTECTED_MODE_WALK_PER_PORTION = 64;

    /** Failure address when a channel cannot describe its delivery owners. */
    private const string DELIVERY_CHANNEL_FAILURE_ADDRESS = 'delivery channel ';

    /** Decimals the silent-worker incident line keeps of the silence it reports. */
    private const int INCIDENT_SILENCE_DECIMALS = 1;

    /** Word the silent-worker incident line writes for a list with nothing in it. */
    private const string INCIDENT_EMPTY_LIST = 'none';

    /**
     * @var array<string, array<string, Process|string|int>> Workers indexed by key (format:
     *     "type:index"), values: WorkerConstants::FIELD_WORKER_*
     */
    private array $workers = [];

    /** Only this master assigns launches and matches them to its local process slots. */
    private int $launchesIssued = 0;

    private ?UploadMemoryDeliverySink $uploadMemoryPoolSink = null;

    /** The master's guarded dispatch advances the losses detached from a worker link. */
    private ?DeliveryCleanup $deliveryCleanup = null;

    /**
     * @var ?Closure(DeliveryOutcome, ?DeliveryRefusal, string, string, ?string, ?LocalAgentSignalSend, ?SignalDTO): void
     *     The master's local delivery answer
     */
    private ?Closure $agentSignalOutcomeSink = null;

    /** @var ?Closure(SignalDTO): ?Closure Factory for a refusal that retains only the browser correlation */
    private ?Closure $undeliveredActionFactory = null;

    private ?AgentSignalHolds $agentSignalHolds = null;

    private int $agentDeliverySequence = 0;

    /** Counts starts dispatched to any worker of this master, including restarts under the same placement. */
    private int $agentStartSequence = 0;

    private ?string $standaloneVisitStart = null;

    /** @var array<int, int> Visit dispatch still capable of writing, keyed by process identity, even after IPC loss */
    private array $visitExecutions = [];

    /** The roster owes physical stops only for a database replacement. */
    private bool $stoppingForRestore = false;

    private ?ProtectedModeFreezeStore $freezeStore = null;

    /** A required round with no coordinates closes visit replay until a known replacement. */
    private bool $visitRestoreRequired = false;
    private ?VisitRestore $visitRestore = null;

    /** Orders both classes of signal independently of the numbers a worker can report. */
    private int $agentAddressSequence = 0;

    /** Closed IPC cohorts whose bounded loss walks have not finished. */
    private int $agentLossWalks = 0;

    /** @var array<string, WorkerAgentAdmissions> Original order and exact IPC owners, indexed before a channel closes */
    private array $agentAdmissions = [];

    /** @var ?WeakMap<DaemonAgentMessageDTO, ?EventLoopTimer> Direct admissions that still owe their first byte */
    private ?WeakMap $directSignalTimers = null;

    /** @var ?WeakMap<WorkerClient, true> Physical IPC links with group debt in their admission index */
    private ?WeakMap $groupAttemptDebt = null;

    /** @var array<string, WorkerAgentRecovery> Only local addressees waiting for unwritten IPC delivery */
    private array $agentRecoveries = [];

    /** @var array<int, array<string, int>> Recovery heads waiting for a change on the exact IPC link */
    private array $busySignalWaits = [];

    /** @var array<string, WorkerAgentRecovery> IPC FIFOs awaiting a placement answer or a change of authority */
    private array $placementWaits = [];

    /** Identifies placement-wide wakes whose visits can straddle later request outcomes. */
    private int $placementWakeGeneration = 0;

    /** @var array<string, PlacementId> Last local order while the bound master hosts, stops or holds this address */
    private array $signalPlacementOrders = [];

    /** Master-owned receiver for delivery window reports. */
    private ?DeliverySettingsSink $deliverySettingsSink = null;
    /** @var ?Closure(RtSyncStreamChannel, ?SignalDispatch): void The master's pass a worker link's RT stream is pumped on; null pumps at once */
    private ?Closure $rtSyncStreamWake = null;
    /**
     * @var ?Closure(int, string, list<string>, ?float, ?SignalDispatch): void The master's mark of rows a worker link's RT stream holds,
     *      by the link's worker; null marks them in this process alone
     */
    private ?Closure $rtSyncStreamHold = null;

    /** @var array<int, UploadMemoryWorkerLifetime> Registered process/connection pairs retained through both exit facts */
    private array $uploadWorkerLifetimes = [];

    /** @var array<int, int> Original registered worker index by exact connection identity */
    private array $registeredClients = [];

    /** Last opening from the active signal, including database replacements received from a peer. */
    private ?WorkerReHydrateAnnouncement $signalReHydrate = null;

    /** Last opening from the local catch-up effect FIFO, which can advance while the active signal is suspended. */
    private ?WorkerReHydrateAnnouncement $catchUpReHydrate = null;

    /** @var array<int, WorkerClient> Registration of each exact process, retained until its slot is released. */
    private array $processLinks = [];

    /** Live worker membership revision for the master's process roster. */
    private int $rosterRevision = 0;

    /** @var array<int, true> Worker indexes lost unexpectedly and awaiting a replacement start */
    private array $lostWorkersAwaitingReplacement = [];

    /** @var list<int> Successful replacement times in this master's lifetime */
    private array $workerRestartTimes = [];

    private const int RESTART_WINDOW_SECONDS = 86400;

    /** @var array<int> Available worker indices (sorted, can be reused) */
    private array $availableIndices = [];

    /**
     * @var array<string, list<string>> Second wave of a stop: worker key to the ids of the agents on it that stop
     *     after the other workers (HIL-1154); empty while no stop holds a worker back
     */
    private array $secondStopWave = [];

    /** @var int Step of the second wave, one of the SECOND_WAVE_* constants */
    private int $secondStopWaveStep = self::SECOND_WAVE_WAITING;

    /** @var int Next worker index to assign if no available */
    private int $nextWorkerIndex = 1;

    /** @var float Graceful shutdown timeout in seconds */
    protected float $shutdownTimeout = 5.0;

    /** @var string Path to worker bootstrap script */
    private string $workerScript;

    /** @var string Working directory for worker processes */
    private string $workingDirectory;

    /** @var int Minimum number of regular workers */
    private int $minRegular;

    /** @var int Minimum number of monopolistic workers */
    private int $minMonopolistic;

    /** @var int Maximum number of regular workers */
    private int $maxRegular;

    /** @var int Maximum held obligations and unwritten IPC slots per addressed agent */
    private int $maxHeldSignalsPerAgent = AgentSignalHolds::MAX_HELD_PER_AGENT;

    /** @var AgentManagerDaemon Agent manager daemon instance */
    private AgentManagerDaemon $agentManager;

    /** @var bool Whether onInitialWorkersReady() has been called */
    private bool $initialWorkersReadyCalled = false;

    private ?ReadyWork $registrationWork = null;

    private ?EventLoopTimer $registrationRetry = null;

    /** @var ?LiveConnectionRoster Master seam naming the node's live sockets, wired at registration */
    private ?LiveConnectionRoster $liveConnectionRoster = null;

    /** Master handling of addressed group requests admitted on this server. */
    public private(set) ?DaemonManager $groupAttempts = null;

    /** Page-only restart entrance, wired by this server's master at registration. */
    private ?PageAgentRestartDoor $pageAgentRestartDoor = null;

    /**
     * @var array<string, true> Agents this node may not start, keyed by agent id (HIL-696).
     *
     * Node-local and never persisted, like every other refusal in the cluster. It exists because
     * the leader's own terminal mark cannot reach the one case that needs it most: an agent the
     * registry declares {@see AgentScope::NODE} is started by this node's own bootstrap, which
     * the leader neither sees nor is asked about, so a stop frame would be answered by the next
     * {@see startPerNodeAgents()} bringing the very same replica back up.
     */
    private array $rtClaimRefused = [];

    /**
     * @var array<string, AwaitingWorkerAgent> Agents waiting for a worker of their type to connect -
     *     a monopolistic one raised for them (HIL-998) or a regular one already launched (HIL-1671) -
     *     keyed by agent id, in the order they asked
     */
    private array $agentsAwaitingWorker = [];

    /** @var array<string, AwaitingStopReportStart> Starts held until the old worker reports the agent stopped */
    private array $agentsAwaitingStopReport = [];

    /** @var array<string, FrozenAgentPlacement> Freeze replays still held behind an old stop, indexed at each wait mutation */
    private array $protectedModeWaitingReplays = [];

    private ?ReadyWork $workerWaitWork = null;

    private ?EventLoopTimer $workerWaitTimer = null;

    /** @var array<string, AwaitingWorkerAgent> Remaining probes released by a capacity or deadline fact */
    private array $workerWaitPending = [];

    /** @var array<string, int> Waiting agents by WorkerConstants::TYPE_*, updated with queue membership */
    private array $workerWaitCounts = [WorkerConstants::TYPE_REGULAR => 0, WorkerConstants::TYPE_MONOPOLISTIC => 0];

    /** @var array<string, int> Unvisited probes by worker kind, so blocked remainder never self-queues */
    private array $workerWaitPendingCounts = [WorkerConstants::TYPE_REGULAR => 0, WorkerConstants::TYPE_MONOPOLISTIC => 0];

    private ?ReadyWork $stopReportWork = null;

    /** @var array<string, AwaitingStopReportStart> Starts released by their exact old connection */
    private array $stopReportPending = [];

    /** @var array<int, array<string, AwaitingStopReportStart>> Blocked starts indexed by exact connection */
    private array $stopReportWaiters = [];

    /**
     * @var array<int, array<string, int>> Stop reports read, and departures of connections a start waited on, while
     *      writes the workers streamed before them were not settled yet, by exact connection and agent: the number of
     *      the last such mark. A departed connection keeps its marks until they settle. Framework-first: the same
     *      process-local bookkeeping of this master's starts as the waits beside it; nothing else reads it and nothing
     *      replicates it.
     */
    private array $settlingStopReports = [];

    /**
     * Number of the last mark this master set in {@see self::$settlingStopReports}. Framework-first: the same
     * process-local bookkeeping as those marks.
     */
    private int $stopReports = 0;

    /**
     * @var array<int, array<string, list<Closure(): void>>> Callers waiting for a stopped instance to be gone
     *      ({@see self::revokePlacement()}), by the exact connection whose report of the stop - or departure - they
     *      wait on and by agent, in the order they asked. They run and leave once that report or departure is behind
     *      the writes the workers streamed before it ({@see self::settleStopReport()}); a departed connection keeps
     *      them until then. Framework-first: the same process-local bookkeeping of this master's stops as the waits
     *      beside it; nothing else reads it and nothing replicates it.
     */
    private array $stopCompletions = [];

    /**
     * @var array<string, WorkerClient> Agents lost with their worker, by the link that left with them, while the
     *      writes read from that link before it left are not handed on yet: the next start of such an agent waits
     *      behind them ({@see self::holdStartsOfLostAgents()}), a link gone from the clients being one the start would
     *      not find otherwise. An agent leaves once its mark settles ({@see self::settleStopReport()}). Framework-first:
     *      the same process-local bookkeeping of this master's starts as the waits beside it; nothing else reads it and
     *      nothing replicates it.
     */
    private array $lostAgentLinks = [];

    private bool $queuesStopping = false;

    /** @var ?Closure(): bool Same-process read of the master's recorded voter set write failure */
    private ?Closure $voterSetWriteFailed = null;

    /** All worker IPCs are leaving. Their unwritten positions have no replacement. */
    private bool $retiringDeliveries = false;

    private ?ReadyWork $secondStopWork = null;

    private int $stopDispatchGeneration = 0;

    /** @var ?Closure(): void Master's local dispatch cue; opening an empty barrier still owes completion */
    private ?Closure $stopDispatchWake = null;

    /** @var ?Closure(?string): void Actual start/resume progress; null names resume completion */
    private ?Closure $agentHoldWake = null;

    /** @var array<int, Process> First-wave incarnations whose complete exit has not been observed */
    private array $firstStopProcesses = [];

    /** @var array<string, Process> Held incarnations; reusable slots cannot authorize a replacement stop */
    private array $heldStopProcesses = [];

    /** @var array<string, WorkerClient> Exact connections receiving held agent stops */
    private array $heldStopClients = [];

    /** @var array<string, true> Held agent stops still to append after dispatch */
    private array $secondStopAgents = [];

    /** @var float Interval between worker processes tick checks in seconds */
    private const float WORKER_PROCESSES_TICK_INTERVAL = 1.0;

    /** @var string PHP binary used to spawn worker processes */
    private const string PHP_BINARY = 'php';

    /** @var string Worker count limit key: minimum */
    private const string LIMIT_MIN = 'min';

    /** @var string Worker count limit key: maximum */
    private const string LIMIT_MAX = 'max';

    /** @var int Directory permissions for worker/agent log files */
    private const int LOG_DIR_PERMISSIONS = 0755;

    /** @var int Placeholder worker index before agent is linked to a worker */
    private const int UNLINKED_WORKER_INDEX = 0;

    /** Master owning the test-only ORM waits on this server. */
    private ?TestOrmForgetDoor $testOrmForgetDoor = null;

    /** Master owning the test-only cron firing waits on this server. */
    private ?CronFireTestDoor $cronFireTestDoor = null;

    /** Local master entrance for the account operation probe. */
    private ?AccountOperationProbeTestDoor $accountOperationProbeTestDoor = null;

    /** Master owning the local node-report waits on this server. */
    private ?DaemonNodeReportTestDoor $daemonNodeReportTestDoor = null;

    /** Shared ready work for worker photographs, standalone notifications and their retirement. */
    private ?WorkerCircleWork $circleWork = null;

    /** Process scheduling shares the master's base but outlives initial registration. */
    private ?EventLoop $processLoop = null;

    private ?ReadyWork $processSweepWork = null;

    private ?EventLoopTimer $processSweepTimer = null;

    /** @var array<int, array<string, Process|string|int>> Failed incarnations retained until nonblocking reap */
    private array $retiredWorkerProcesses = [];

    /** @var array<int, array<int, string>> Partial log lines by exact process id and output descriptor */
    private array $workerOutputTails = [];

    /** @var ?string Cached log directory path */
    private ?string $cachedLogDirectory = null;

    /**
     * @var list<FrozenAgentPlacement> Agents the current freeze stopped and the workers they
     *     stood on, replayed on lift; empty outside a freeze
     */
    private array $protectedModeStoppedAgents = [];

    /** @var array<string, AgentDaemonInterface> Original agent incarnations left to stop, front first */
    private array $protectedModeStopQueue = [];

    /** @var ?Generator<string, AwaitingWorkerAgent|AgentDaemonInterface> Original request's finite preparation cohort */
    private ?Generator $protectedModeStopPreparation = null;

    /** @var ?string Initiator agent id the stop in flight leaves running, null when no stop is in flight */
    private ?string $protectedModeStopInitiator = null;

    /**
     * @var ?array<int, FrozenAgentPlacement> Agents left to bring back for the lift in flight, front first;
     *     null when no lift is in flight, which an empty list is not - a lift with nothing to replay
     *     still has to be finished
     */
    private ?array $protectedModeResumeQueue = null;

    /** @var int Master passes the walk in flight has taken, for its one closing log line */
    private int $protectedModeWalkPasses = 0;

    /** @var int Agents the walk in flight has stopped or asked back so far, for the same line */
    private int $protectedModeWalkAgents = 0;

    /** @var int Distinct waiting replays captured by this stop request, even if their waits have since ended */
    private int $protectedModeWalkWaitingReplays = 0;

    private int $protectedModeRosterEpoch = 0;

    private ?ReadyWork $protectedModeRosterWork = null;

    private ?ReadyWork $protectedModeDiagnosticsWork = null;

    private bool $protectedModeDiagnosticsDirty = true;

    private int $protectedModeBindingGeneration = 0;

    private ?ProtectedModeSourceBinding $protectedModeSourceBinding = null;

    /**
     * Create worker server with host, port, script paths and agent manager.
     *
     * @param string $host Host to bind
     * @param int $port Port to bind
     * @param string $workerScript Path to worker bootstrap script
     * @param string $workingDirectory Working directory for worker processes
     * @param AgentManagerDaemon $agentManager Agent manager daemon instance
     * @throws EnvException If worker or log env values are missing or invalid
     */
    public function __construct(string $host, int $port, string $workerScript, string $workingDirectory, AgentManagerDaemon $agentManager)
    {
        parent::__construct($host, $port);

        $this->workerScript = $workerScript;
        $this->workingDirectory = $workingDirectory;
        $this->agentManager = $agentManager;

        // Get worker configuration from environment
        $this->minRegular = Hilos::$env[EnvConstants::WORKER_MIN_REGULAR]->int();
        $this->minMonopolistic = Hilos::$env[EnvConstants::WORKER_MIN_MONOPOLISTIC]->int();
        $this->maxRegular = Hilos::$env[EnvConstants::WORKER_MAX_REGULAR]->int();
        $this->maxHeldSignalsPerAgent = Hilos::$env->nodeMemoryCeilings()?->agentSignalHoldMaxPerAgent
            ?? Hilos::$env[EnvConstants::AGENT_SIGNAL_HOLD_MAX_PER_AGENT]->int();

        // Ensure log directory exists at startup to avoid repeated is_dir() checks
        $this->ensureLogDirectory();
    }

    /**
     * Wires the seam that names the node's live sockets, for the agent starts this server sends.
     *
     * Held by the server rather than reached for at the moment of use, the same way the
     * WebSocket server holds its connection dropper: the start path must not know the
     * concrete manager behind the master.
     *
     * @param LiveConnectionRoster $liveConnectionRoster Master seam naming the node's live sockets
     */
    public function setLiveConnectionRoster(LiveConnectionRoster $liveConnectionRoster): void
    {
        $this->liveConnectionRoster = $liveConnectionRoster;
    }

    /** @param DaemonManager $master Owner of the addressed group attempts received here */
    public function setGroupAttempts(DaemonManager $master): void
    {
        $this->groupAttempts = $master;
    }

    /**
     * @param WorkerClient $origin Exact IPC that owns the indexed slots
     * @param bool $pending Whether it now holds any group debt
     */
    public function noteGroupAttemptDebt(WorkerClient $origin, bool $pending): void
    {
        if ($pending) {
            $this->groupAttemptDebt ??= new WeakMap();
            $this->groupAttemptDebt[$origin] = true;
        } elseif ($this->groupAttemptDebt !== null) {
            unset($this->groupAttemptDebt[$origin]);
        }
    }

    /** @return bool Whether any IPC owes group work, including admissions before numbering */
    public function hasGroupAttemptDebt(): bool
    {
        return $this->groupAttemptDebt !== null && count($this->groupAttemptDebt) > 0;
    }

    /** @param TestOrmForgetDoor $door Master owning the command waits */
    public function setTestOrmForgetDoor(TestOrmForgetDoor $door): void
    {
        $this->testOrmForgetDoor = $door;
    }

    /** @return ?TestOrmForgetDoor Master entrance, or null before wiring */
    public function testOrmForgetDoor(): ?TestOrmForgetDoor
    {
        return $this->testOrmForgetDoor;
    }

    /**
     * Queues only on an existing registered channel; it never starts a worker.
     *
     * @param int $workerId Signed regular or monopolistic worker id
     * @param WorkerTestOrmForgetDTO $request Request to queue
     * @return ?WorkerClient Exact channel used, or null when no live target exists
     */
    public function sendTestOrmForget(int $workerId, WorkerTestOrmForgetDTO $request): ?WorkerClient
    {
        return $this->sendToLiveWorker($workerId, $request);
    }

    /** @param CronFireTestDoor $door Master owning the cron firing waits */
    public function setCronFireTestDoor(CronFireTestDoor $door): void
    {
        $this->cronFireTestDoor = $door;
    }

    /** @return ?CronFireTestDoor Master entrance, or null before wiring */
    public function cronFireTestDoor(): ?CronFireTestDoor
    {
        return $this->cronFireTestDoor;
    }

    /** @param AccountOperationProbeTestDoor $door Master owning local probe waits */
    public function setAccountOperationProbeTestDoor(AccountOperationProbeTestDoor $door): void
    {
        $this->accountOperationProbeTestDoor = $door;
    }

    /** @return ?AccountOperationProbeTestDoor Local master entrance, or null before wiring */
    public function accountOperationProbeTestDoor(): ?AccountOperationProbeTestDoor
    {
        return $this->accountOperationProbeTestDoor;
    }

    /** @param DaemonNodeReportTestDoor $door Master owning the node-report waits */
    public function setDaemonNodeReportTestDoor(DaemonNodeReportTestDoor $door): void
    {
        $this->daemonNodeReportTestDoor = $door;
    }

    /** @return ?DaemonNodeReportTestDoor Master entrance, or null before wiring */
    public function daemonNodeReportTestDoor(): ?DaemonNodeReportTestDoor
    {
        return $this->daemonNodeReportTestDoor;
    }

    /**
     * Queues only on an existing registered channel; it never starts a worker.
     *
     * @param int $workerId Signed id of the worker the master's roster names for the agent
     * @param WorkerTestCronFireDTO $request Request to queue
     * @return ?WorkerClient Exact channel used, or null when no live target exists
     */
    public function sendTestCronFire(int $workerId, WorkerTestCronFireDTO $request): ?WorkerClient
    {
        return $this->sendToLiveWorker($workerId, $request);
    }

    /**
     * @param int $workerId Signed id from the master's existing local roster
     * @param WorkerTestAccountOperationProbeDTO $request Probe operation without agent start or placement
     * @return ?WorkerClient Exact live registered channel, or null when unavailable
     */
    public function sendTestAccountOperationProbe(int $workerId, WorkerTestAccountOperationProbeDTO $request): ?WorkerClient
    {
        return $this->sendToLiveWorker($workerId, $request);
    }

    /**
     * @param int $workerId Signed id of the worker already running the agent
     * @param WorkerTestCronScheduleDTO $request Pause mutation to queue without starting a worker
     * @return ?WorkerClient Exact live registered channel, or null when unavailable
     */
    public function sendTestCronSchedule(int $workerId, WorkerTestCronScheduleDTO $request): ?WorkerClient
    {
        return $this->sendToLiveWorker($workerId, $request);
    }

    /** @param PageAgentRestartDoor $door This server's master entrance for admitted page requests */
    public function setPageAgentRestartDoor(PageAgentRestartDoor $door): void
    {
        $this->pageAgentRestartDoor = $door;
    }

    /**
     * @return PageAgentRestartDoor Registered page restart entrance
     * @throws FrameworkLogicException When server registration never wired the entrance
     */
    public function getPageAgentRestartDoor(): PageAgentRestartDoor
    {
        return $this->pageAgentRestartDoor ?? throw new FrameworkLogicException('Worker server has no page agent restart door');
    }

    /**
     * Called when a new worker client connection is accepted.
     *
     * @param resource $socket Client socket
     * @return WorkerClientInterface Client instance
     * @throws EnvException When socket read buffer env value is missing or invalid
     */
    protected function onCreateClient($socket): WorkerClientInterface
    {
        $client = new WorkerClient($socket, $this->agentManager, $this);
        $client->setRtSyncStreamWake($this->rtSyncStreamWake);
        $client->setRtSyncStreamHold($this->rtSyncStreamHold);
        if ($this->deliverySettingsSink !== null) {
            $client->setDeliverySettingsSink($this->deliverySettingsSink);
        }
        if ($this->uploadMemoryPoolSink !== null) {
            $client->setUploadMemoryPoolSink($this->uploadMemoryPoolSink);
        }
        return $client;
    }

    /**
     * @param ?Closure(RtSyncStreamChannel, ?SignalDispatch): void $wake The master's pass each worker link's RT stream is pumped on
     */
    public function setRtSyncStreamWake(?Closure $wake): void
    {
        $this->rtSyncStreamWake = $wake;
        foreach ($this->clients as $client) {
            if ($client instanceof WorkerClient) {
                $client->setRtSyncStreamWake($wake);
            }
        }
    }

    /**
     * @param ?Closure(int, string, list<string>, ?float, ?SignalDispatch): void $hold The master's mark of rows each worker link's RT
     *        stream holds, given the link's worker
     */
    public function setRtSyncStreamHold(?Closure $hold): void
    {
        $this->rtSyncStreamHold = $hold;
        foreach ($this->clients as $client) {
            if ($client instanceof WorkerClient) {
                $client->setRtSyncStreamHold($hold);
            }
        }
    }

    /**
     * @param DeliverySettingsSink $sink Receiver shared with this master's WebSocket delivery mirror
     */
    public function setDeliverySettingsSink(DeliverySettingsSink $sink): void
    {
        $this->deliverySettingsSink = $sink;
        foreach ($this->clients as $client) {
            if ($client instanceof WorkerClient) {
                $client->setDeliverySettingsSink($sink);
            }
        }
    }

    /**
     * @param UploadMemoryDeliverySink $sink The same owner injected into the WebSocket server
     * @throws FrameworkLogicException When an already registered channel has no tracked process
     */
    public function setUploadMemoryPoolSink(UploadMemoryDeliverySink $sink): void
    {
        $this->uploadMemoryPoolSink = $sink;
        foreach ($this->clients as $client) {
            if ($client instanceof WorkerClient) {
                $client->setUploadMemoryPoolSink($sink);
                if ($client->isRegistered()) {
                    $this->registerUploadWorker($client);
                }
            }
        }
    }

    /**
     * Capture the process at registration, before its index can ever be recycled.
     *
     * @param WorkerClient $worker Newly registered real channel
     * @throws FrameworkLogicException When the registered channel has no tracked process
     */
    public function registerUploadWorker(WorkerClient $worker): void
    {
        if ($this->uploadMemoryPoolSink === null) {
            return;
        }
        $processKey = $this->buildWorkerKey($worker->isMonopolistic(), $worker->getWorkerIndex());
        $process = $this->workers[$processKey][WorkerConstants::FIELD_WORKER_PROCESS] ?? null;
        if ($process === null) {
            throw new FrameworkLogicException('Upload worker registration needs its tracked process incarnation');
        }
        $this->uploadWorkerLifetimes[spl_object_id($worker)] ??= new UploadMemoryWorkerLifetime($worker, $process);
    }

    /**
     * Get server name for logging.
     *
     * @return string Server name
     */
    public function getServerName(): string
    {
        return "Worker Server";
    }

    /**
     * Build agent ID from type and index.
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index (optional)
     * @return string Agent ID (format: "type" or "type:index")
     */
    final protected function buildAgentId(string $agentType, ?string $agentIndex): string
    {
        return $agentIndex !== null ? $agentType . AgentConstants::ID_SEPARATOR . $agentIndex : $agentType;
    }

    /**
     * Parses an agent ID into its type and index.
     *
     * @param string $agentId Agent ID (format: "type" or "type:index")
     * @return AgentId Parsed agent identity
     */
    final protected function parseAgentId(string $agentId): AgentId
    {
        return AgentId::fromId($agentId);
    }

    /**
     * Called once when this node's local workers are ready.
     *
     * This is a per-node hook: it fires on every node when the minimum number of
     * registered workers (both regular and monopolistic) has been reached, whether
     * or not the node is the cluster leader. It does not start cluster-singleton
     * agents — that is the leader-gated {@see onBecameSingletonHost()}, driven by the
     * daemon's ensure-once. The base starts every agent the project registry declares
     * {@see AgentScope::NODE} (an empty per-node set is a normal no-op); a per-agent start
     * failure is contained and logged so it never strands the others. Child classes may
     * override for local, non-singleton setup, calling parent::onInitialWorkersReady() first.
     */
    protected function onInitialWorkersReady(): void
    {
        $this->startPerNodeAgents();
    }

    /**
     * Starts every agent the project registry declares {@see AgentScope::NODE}.
     *
     * Shared by the workers-ready bootstrap and by the protected-mode lift default
     * ({@see onProtectedModeLifted()}), which needs exactly this loop, containment included.
     * A per-agent start failure is contained and logged so it never strands the others; an
     * empty per-node set is a normal no-op.
     */
    final protected function startPerNodeAgents(): void
    {
        foreach (Hilos::appClass()::AGENTS as $agentType => $registryEntry) {
            if (!AgentRegistry::startsOnEveryNode($registryEntry)) {
                continue;
            }

            try {
                $this->startAgent($agentType, null);
            } catch (Throwable $throwable) {
                // Contain a per-node start failure so the remaining per-node agents still start.
                Logger::error("Failed to start per-node agent {$agentType}: " . $throwable->getMessage());
                $this->reportContainedFailure(new ContainedFailure(
                    MasterFailureUnit::AGENT_START,
                    $this->buildAgentId($agentType, null),
                    $throwable,
                ));
            }
        }
    }

    /**
     * Starts this node's cluster-singleton agents; fired once per leadership term, and
     * again after a worker dies hosting agents.
     *
     * Invoked by the daemon's leader-gated ensure-once once this node is the cluster
     * leader (or the sole node when cluster mode is off) and its workers are ready.
     * The base queues INITIAL_AGENTS_START so the project bootstrap agent list is
     * launched through the existing signal routing, then directly starts the enabled
     * change-log agent, Status catalog's leader-hosted components and registered delivery
     * channel owners, containing their failures independently. Child classes override to start their own
     * cluster-singletons (e.g. one agent per active bot), calling parent first.
     *
     * Every agent started here still passes the placement gate in {@see startAgent()}, so an
     * agent the registry declares {@see AgentScope::NODE} is unaffected. Re-fires when a
     * follower is later promoted, and on this node after every worker that dies hosting
     * agents (HIL-502), so it must stay idempotent.
     *
     * @throws InvalidArgumentException When the initial-agents signal cannot be named
     * @throws HilosException Whatever the project's own cluster-singleton start raises
     * @throws StatusComponentDeclarationException When the enabled Status catalog is invalid
     */
    public function onBecameSingletonHost(): void
    {
        Hilos::$sr->queueSignal(
            new SignalSource(SignalSource::DAEMON),
            new SignalType(SignalTypeConstants::SYSTEM),
            new SignalName(SignalConstants::INITIAL_AGENTS_START),
            new SystemSignalDTO(systemName: SignalConstants::INITIAL_AGENTS_START),
        );

        $this->startChangeLogAgent();
        $this->startStatusComponentAgents();
        $this->startDeliveryChannelOwners();
    }

    /**
     * Stops this node's cluster-singleton agents; the mirror of {@see onBecameSingletonHost()}.
     *
     * Invoked by the daemon when this node loses leadership, so a truth source never
     * outlives the term it was elected for: every running agent the registry declares
     * {@see AgentScope::CLUSTER} with {@see AgentPlacement::LEADER} is stopped. The two other
     * cells are left alone on purpose — an every-node replica was never tied to the term, and a
     * policy-placed singleton lives on the node the policy picked, its failover owned by
     * placement rather than by the leader's list. Idempotent — safe to call with nothing to
     * stop — so a second leadership-loss signal is harmless. A child that starts extra
     * cluster-singletons in {@see onBecameSingletonHost()} may override to release matching
     * resources, calling parent::onLostSingletonHost() first.
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    public function onLostSingletonHost(): void
    {
        foreach (array_keys($this->agentManager->getAgents()) as $agentId) {
            $parsed = $this->parseAgentId($agentId);
            $registryEntry = Hilos::appClass()::AGENTS[$parsed->type] ?? null;
            if (
                AgentRegistry::scope($registryEntry) !== AgentScope::CLUSTER
                || AgentRegistry::placement($registryEntry) !== AgentPlacement::LEADER
            ) {
                continue;
            }

            $this->stopAgent($parsed->type, $parsed->index);
        }
    }

    /**
     * Get count of active regular worker processes.
     *
     * @return int Number of active regular workers
     */
    public function getRegularWorkersCount(): int
    {
        return count(array_filter($this->workers, fn($worker) => $worker[WorkerConstants::FIELD_WORKER_TYPE] === WorkerConstants::TYPE_REGULAR));
    }

    /**
     * Get count of active monopolistic worker processes.
     *
     * @return int Number of active monopolistic workers
     */
    public function getMonopolisticWorkersCount(): int
    {
        return count(array_filter($this->workers, fn($worker) => $worker[WorkerConstants::FIELD_WORKER_TYPE] === WorkerConstants::TYPE_MONOPOLISTIC));
    }

    /**
     * Build worker key from type and index.
     *
     * @param bool $isMonopolistic True if monopolistic
     * @param int $index Worker index
     * @return string Worker key (format: "type:index")
     */
    private function buildWorkerKey(bool $isMonopolistic, int $index): string
    {
        $type = $isMonopolistic ? WorkerConstants::TYPE_MONOPOLISTIC : WorkerConstants::TYPE_REGULAR;
        return "{$type}" . WorkerConstants::KEY_SEPARATOR . "{$index}";
    }

    /**
     * Parse worker key to extract type and index.
     *
     * @param string $key Worker key (format: "type:index")
     * @return array<string, string|int> Parsed type and index (keys: WorkerConstants::FIELD_WORKER_TYPE, WorkerConstants::FIELD_WORKER_INDEX)
     */
    private function parseWorkerKey(string $key): array
    {
        [$type, $index] = explode(WorkerConstants::KEY_SEPARATOR, $key, WorkerConstants::KEY_MAX_PARTS);
        return [
            WorkerConstants::FIELD_WORKER_TYPE => $type,
            WorkerConstants::FIELD_WORKER_INDEX => (int)$index
        ];
    }

    /**
     * Get workers count by type
     *
     * @param string $type Worker type (WorkerConstants::TYPE_REGULAR or WorkerConstants::TYPE_MONOPOLISTIC)
     * @return int Count
     */
    private function getWorkersCountByType(string $type): int
    {
        return count(array_filter($this->workers, fn($worker) => $worker[WorkerConstants::FIELD_WORKER_TYPE] === $type));
    }

    /**
     * Get next available worker index
     *
     * @return int Worker index
     */
    private function getNextWorkerIndex(): int
    {
        if (!empty($this->availableIndices)) {
            return array_shift($this->availableIndices);
        }

        return $this->nextWorkerIndex++;
    }

    /**
     * Remove worker from tracking
     *
     * @param string $key Worker key
     * @param string $type Worker type
     * @param int $index Worker index
     */
    private function removeWorker(string $key, string $type, int $index): void
    {
        if (!isset($this->workers[$key])) {
            return;
        }
        if (!$this->preparingShutdown) {
            $this->lostWorkersAwaitingReplacement[$index] = true;
        }
        $process = $this->workers[$key][WorkerConstants::FIELD_WORKER_PROCESS];
        $id = spl_object_id($process);
        $link = $this->processLinks[$id] ?? null;
        if ($link !== null && !isset($this->registeredClients[spl_object_id($link)])) {
            $link->detachEventLoop();
        }
        $process->detachEventLoop();
        unset($this->workers[$key], $this->processLinks[$id]);
        $this->availableIndices[] = $index;
        sort($this->availableIndices); // Keep sorted
        $this->rosterRevision++;
        $this->noteWorkerCapacityChanged();
    }

    /** @return int Revision of live worker membership */
    public function rosterRevision(): int
    {
        return $this->rosterRevision;
    }

    /**
     * @return list<DaemonWorkerPicture> Live worker identities and declarations; the builder supplies RSS and agent lists
     * @throws InvalidFormatException When an internally tracked worker has invalid identity fields
     */
    public function liveWorkerPictures(): array
    {
        $workers = [];
        foreach ($this->workers as $worker) {
            $process = $worker[WorkerConstants::FIELD_WORKER_PROCESS];
            try {
                $status = $process->getStatus();
            } catch (FailedToGetStatusException) {
                continue;
            }
            if ($status[Process::STATUS_RUNNING] !== true) {
                continue;
            }
            $busy = ($this->processLinks[spl_object_id($process)] ?? null)?->busy();
            $workers[] = new DaemonWorkerPicture(
                $worker[WorkerConstants::FIELD_WORKER_INDEX],
                $worker[WorkerConstants::FIELD_WORKER_TYPE],
                $process->getPid(),
                null,
                [],
                $busy === null ? null : new DaemonWorkerBusy($busy->agentId, $busy->what, $busy->untilEpochMs),
            );
        }
        usort($workers, static fn (DaemonWorkerPicture $left, DaemonWorkerPicture $right): int => $left->index <=> $right->index);
        return $workers;
    }

    /**
     * @param ?int $now Time for pruning; current time by default
     * @return int Successful crash replacements still inside the rolling window
     */
    public function workerRestarts24h(?int $now = null): int
    {
        $cutoff = ($now ?? time()) - self::RESTART_WINDOW_SECONDS;
        $this->workerRestartTimes = array_values(array_filter(
            $this->workerRestartTimes,
            static fn (int $startedAt): bool => $startedAt > $cutoff,
        ));
        return count($this->workerRestartTimes);
    }

    /**
     * Get maximum number of regular worker processes
     *
     * @return int Maximum number of regular workers
     */
    public function getMaxRegularWorkers(): int
    {
        return $this->maxRegular;
    }

    /** @param FreezeDispatchBudget $budget Shared allowance for this master's freeze work */
    public function shareFreezeWorkBudget(FreezeDispatchBudget $budget): void
    {
        $this->circleWork()->share($budget);
    }

    /**
     * Binds registration, process and queue lifetimes independently to the master's existing loop.
     * This server alone owns SIGCHLD; TERM/INT/HUP remain with the manager until its migration.
     *
     * @param EventLoop $loop Owning master's loop
     * @throws EventLoopException When a process deadline cannot be armed
     * @throws EnvException When the local diagnostic identity cannot be read
     * @throws ClusterConfigurationException When the node configuration is invalid
     * @throws ClusterDisabledException When the enabled cluster loses its identity
     */
    public function attachEventLoop(EventLoop $loop): void
    {
        $this->detachEventLoop();
        $this->processLoop = $loop;
        $this->circleWork()->bind($loop);
        foreach ($this->directSignalTimers ?? [] as $message => $timer) {
            $this->armDirectSignalDeadline($message);
        }
        foreach (array_keys($this->agentRecoveries) as $agentId) {
            $this->wakeAgentRecovery((string)$agentId);
        }
        $this->workerWaitWork = $loop->createReadyWork($this->advanceAgentsAwaitingWorker(...));
        $this->workerWaitTimer = $loop->createTimer($this->releaseWorkerWaits(...));
        $this->stopReportWork = $loop->createReadyWork($this->advanceAgentsAwaitingStopReport(...));
        $this->secondStopWork = $loop->createReadyWork($this->advanceSecondStopWave(...));
        $this->agentManager->setWorkerCapacityWake($this->noteWorkerCapacityChanged(...));
        if ($this->queuesStopping) {
            $this->releaseWorkerWaitProbes();
        } else {
            $this->noteWorkerCapacityChanged();
        }
        $this->armWorkerWait();
        $this->stopReportPending = $this->agentsAwaitingStopReport;
        if ($this->stopReportPending !== []) {
            $this->stopReportWork->markReady();
        }
        if ($this->secondStopWave !== []) {
            $this->secondStopWork->markReady();
        }
        if ($this->pendingStopDispatch() !== null) {
            $this->stopDispatchWake?->__invoke();
        }
        $this->processSweepWork = $loop->createReadyWork($this->runProcessSweep(...));
        $this->processSweepTimer = $loop->createTimer(function (): void {
            $this->processSweepWork?->markReady();
            $this->armProcessSweep();
        });
        $loop->registerSignal(SIGCHLD, function (): void {
            $this->processSweepWork?->markReady();
        });
        foreach ($this->workers as $key => $worker) {
            $this->bindWorkerProcess($key, $worker);
        }
        foreach ($this->retiredWorkerProcesses as $id => $worker) {
            $this->bindRetiredWorkerProcess($id, $worker);
        }
        $this->processSweepWork->markReady();
        $this->armProcessSweep();
        $this->attachProtectedModeEventLoop($loop);
        if ($this->initialWorkersReadyCalled || $this->preparingShutdown) {
            return;
        }

        $this->registrationWork = $loop->createReadyWork($this->checkWorkerRegistration(...));
        $this->registrationRetry = $loop->createTimer(function (): void {
            $this->registrationWork?->markReady();
        });
        $this->registrationWork->markReady();
    }

    /** Releases all owned generations and SIGCHLD before final cleanup or rebind. */
    public function detachEventLoop(): void
    {
        foreach ($this->directSignalTimers ?? [] as $message => $timer) {
            $timer?->close();
            $this->directSignalTimers[$message] = null;
        }
        foreach ($this->agentRecoveries as $recovery) {
            $recovery->timer?->close();
            $recovery->timer = null;
        }
        $this->circleWork?->bind(null);
        $this->detachProtectedModeEventLoop();
        $this->detachRegistrationEventLoop();
        $this->agentManager->setWorkerCapacityWake(null);
        $this->workerWaitTimer?->close();
        $this->workerWaitTimer = null;
        $this->workerWaitWork?->close();
        $this->workerWaitWork = null;
        $this->workerWaitPending = [];
        $this->workerWaitPendingCounts = [WorkerConstants::TYPE_REGULAR => 0, WorkerConstants::TYPE_MONOPOLISTIC => 0];
        $this->stopReportWork?->close();
        $this->stopReportWork = null;
        $this->stopReportPending = [];
        $this->secondStopWork?->close();
        $this->secondStopWork = null;
        $this->stopDispatchGeneration++;
        $this->processSweepTimer?->close();
        $this->processSweepTimer = null;
        $this->processSweepWork?->close();
        $this->processSweepWork = null;
        $this->processLoop?->unregisterSignal(SIGCHLD);
        foreach ($this->processLinks as $link) {
            if (!isset($this->registeredClients[spl_object_id($link)])) {
                $link->detachEventLoop();
            }
        }
        foreach ([$this->workers, $this->retiredWorkerProcesses] as $workers) {
            foreach ($workers as $worker) {
                $worker[WorkerConstants::FIELD_WORKER_PROCESS]->detachEventLoop();
            }
        }
        $this->processLoop = null;
    }

    /**
     * Each loop duty holds only a weak owner; old queued closures cannot survive a rebind.
     *
     * @param EventLoop $loop Current master loop
     * @throws EnvException When the local diagnostic identity cannot be read
     * @throws ClusterConfigurationException When the node configuration is invalid
     * @throws ClusterDisabledException When the enabled cluster loses its identity
     */
    private function attachProtectedModeEventLoop(EventLoop $loop): void
    {
        $owner = WeakReference::create($this);
        $generation = $this->protectedModeBindingGeneration;
        $this->protectedModeRosterWork = $loop->createReadyWork(static function () use ($owner, $generation): void {
            $server = $owner->get();
            if ($server !== null && $server->protectedModeBindingGeneration === $generation) {
                $server->advanceProtectedModeRoster();
            }
        });
        $this->protectedModeDiagnosticsWork = $loop->createReadyWork(static function () use ($owner, $generation): void {
            $server = $owner->get();
            if ($server !== null && $server->protectedModeBindingGeneration === $generation) {
                $server->reconcileProtectedModeSource();
                if ($server->protectedModeDiagnosticsDirty) {
                    $server->protectedModeDiagnosticsDirty = false;
                    $server->publishProtectedModeAgentDiagnostics();
                }
            }
        });
        if ($this->protectedModeRosterRunnable()) {
            $this->protectedModeRosterWork->markReady();
        }
        $this->protectedModeSourceBinding ??= new ProtectedModeSourceBinding();
        $this->protectedModeSourceBinding->registerWorkerServer($this);
        $this->reconcileProtectedModeSource();
        $this->noteProtectedModeDiagnosticsChanged();
    }

    /** Detach cancels tickets, preserving the finite walk and any unpublished dirty fact. */
    private function detachProtectedModeEventLoop(): void
    {
        ++$this->protectedModeBindingGeneration;
        $this->protectedModeSourceBinding?->removeWorkerServer($this);
        $this->protectedModeRosterWork?->close();
        $this->protectedModeRosterWork = null;
        $this->protectedModeDiagnosticsWork?->close();
        $this->protectedModeDiagnosticsWork = null;
    }

    /**
     * Reconciles public facade assignment at a guarded boundary, without scanning source rows.
     * The blocking master must call this before waiting: assigning Hilos::$rt cannot wake a sleeper.
     * A missing context or unmounted row remains missing, never a published zero.
     *
     * @throws EnvException When the local diagnostic identity cannot be read
     * @throws ClusterConfigurationException When the node configuration is invalid
     * @throws ClusterDisabledException When the enabled cluster loses its identity
     */
    public function reconcileProtectedModeSource(): void
    {
        $this->protectedModeSourceBinding?->reconcile();
    }

    /**
     * The manager and this server share one source owner; standalone server fixtures own it locally.
     *
     * @param ProtectedModeSourceBinding $binding Concrete shared source fan-out
     * @throws EnvException When the local diagnostic identity cannot be read
     * @throws ClusterConfigurationException When the node configuration is invalid
     * @throws ClusterDisabledException When the enabled cluster loses its identity
     */
    public function registerProtectedModeSourceBinding(ProtectedModeSourceBinding $binding): void
    {
        if ($this->protectedModeSourceBinding === $binding) {
            return;
        }
        $this->protectedModeSourceBinding?->removeWorkerServer($this);
        $this->protectedModeSourceBinding = $binding;
        if ($this->protectedModeDiagnosticsWork !== null) {
            $binding->registerWorkerServer($this);
            $binding->reconcile();
        }
    }

    /** Source callbacks only coalesce readiness; publication stays in the guarded owner portion. */
    public function noteProtectedModeDiagnosticsChanged(): void
    {
        $this->protectedModeDiagnosticsDirty = true;
        $this->protectedModeDiagnosticsWork?->markReady();
    }

    /** Initial readiness and shutdown cancel only the registration duty. */
    private function detachRegistrationEventLoop(): void
    {
        $this->registrationRetry?->close();
        $this->registrationRetry = null;
        $this->registrationWork?->close();
        $this->registrationWork = null;
    }

    /**
     * @param WorkerRegisterDTO $dto Slot and launch named by the registering connection
     * @return bool Whether this master issued that launch for the current occupant, or has never launched a child
     */
    public function acceptsRegistration(WorkerRegisterDTO $dto): bool
    {
        if ($this->launchesIssued === 0) {
            return true;
        }
        $key = $this->buildWorkerKey($dto->monopolistic, $dto->workerIndex);
        return ($this->workers[$key][WorkerConstants::FIELD_WORKER_LAUNCH] ?? null) === $dto->launch;
    }

    /**
     * A completed registration releases worker waits as well as the initial minimums.
     *
     * @param WorkerClient $client Exact connection that completed registration
     */
    public function noteWorkerRegistered(WorkerClient $client): void
    {
        $key = $this->buildWorkerKey($client->isMonopolistic(), $client->getWorkerIndex());
        $process = $this->workers[$key][WorkerConstants::FIELD_WORKER_PROCESS] ?? null;
        if ($process !== null) {
            $this->processLinks[spl_object_id($process)] ??= $client;
        }
        $this->registeredClients[spl_object_id($client)] = $client->getWorkerIndex();
        if (!$client->awaitingRegistrationDbReHydrate()) {
            $this->noteWorkerReadyForWork();
        }
        if ($this->secondStopWave !== []) {
            $this->secondStopWork?->markReady();
        }
    }

    /** Re-probes startup readiness and agent starts after the channel can take work. */
    public function noteWorkerReadyForWork(): void
    {
        $this->registrationWork?->markReady();
        $this->noteWorkerCapacityChanged();
    }

    /** @return ?int Latest child launch, null when the process roster does not track launches */
    public function workerLaunchSnapshot(): ?int
    {
        return $this->launchesIssued === 0 ? null : $this->launchesIssued;
    }

    /**
     * Each path opens its snapshots in capture order. Every still-live socket in an earlier
     * snapshot of that path is also in its next one, even if the earlier walk stopped before visiting it.
     *
     * @param int $round Number issued by the barrier owner
     * @param string $frame Encoded announcement shared by physical delivery and late registration
     * @param ?int $lastSlot Last transport slot of the original snapshot, null if empty
     * @param ?int $lastLaunch Last child launched before capture, null when launches are not tracked
     * @param bool $localCatchUp Whether the opening belongs to the local catch-up effect
     */
    public function rememberDbReHydrate(int $round, string $frame, ?int $lastSlot, ?int $lastLaunch, bool $localCatchUp): void
    {
        $announcement = new WorkerReHydrateAnnouncement($round, $frame, $lastSlot, $lastLaunch);
        if ($localCatchUp) {
            $this->catchUpReHydrate = $announcement;
        } else {
            $this->signalReHydrate = $announcement;
        }
    }

    /**
     * @param WorkerClient $client Exact newly accepted connection, after its registration ACK is queued
     * @param int $launch Accepted launch whose bootstrap may have read the preceding database
     */
    public function sendRegistrationDbReHydrate(WorkerClient $client, int $launch): void
    {
        $latest = $this->registrationDbReHydrateFor($client, $launch);
        if ($latest !== null) {
            $client->sendDbReHydrate($latest->round, $latest->frame, registration: true);
        }
    }

    /**
     * Registration and its eventual answer both use the same published launch and socket cohorts.
     *
     * @internal
     * @param WorkerClient $client Accepted connection whose registration needs confirmation
     * @param int $launch Accepted launch whose bootstrap may have read the preceding database
     * @return ?WorkerReHydrateAnnouncement Latest applicable publication, even before its dispatch has visited the connection
     */
    public function registrationDbReHydrateFor(WorkerClient $client, int $launch): ?WorkerReHydrateAnnouncement
    {
        $latest = null;
        foreach ([$this->signalReHydrate, $this->catchUpReHydrate] as $announcement) {
            if ($announcement !== null
                && ($announcement->lastLaunch === null || $launch <= $announcement->lastLaunch
                    || $this->isClientInSnapshot($client, $announcement->lastSlot))
                && ($latest === null || $announcement->round > $latest->round)) {
                $latest = $announcement;
            }
        }

        return $latest;
    }

    /** @return array<int, int> Original registered worker indexes, without retaining another payload roster */
    public function registrationSnapshot(): array
    {
        return $this->registeredClients;
    }

    /**
     * Publish the new worker picture and wake its delivery heads and starts waiting for a seat.
     * @param WorkerClient $client Exact link that declared, replaced or cleared its busy state
     */
    public function noteWorkerBusyChanged(WorkerClient $client): void
    {
        ++$this->rosterRevision;
        $this->noteWorkerCapacityChanged();
        $link = spl_object_id($client);
        $waits = $this->busySignalWaits[$link] ?? [];
        if ($waits !== []) {
            unset($this->busySignalWaits[$link]);
            $this->deliveryCleanup->schedule($this->walkBusySignalWaits($client, $waits));
        }
    }

    /**
     * @param WorkerClient $client Link that owned the detached waits
     * @param array<string, int> $waits Waiting delivery IDs at the busy change
     * @return Generator<int, void> One guarded address wake per step
     */
    private function walkBusySignalWaits(WorkerClient $client, array $waits): Generator
    {
        yield;
        foreach ($waits as $agentId => $id) {
            $recovery = $this->agentRecoveries[$agentId] ?? null;
            if ($recovery?->head()?->addressPosition === $id && $recovery->busyWorker === $client) {
                $this->wakeAgentRecovery((string)$agentId);
            }
            yield;
        }
    }

    /**
     * @param WorkerClient $client Link whose deadline the master observed
     * @return bool Whether this process is now under a silence stop
     * @throws FailedToGetStatusException When the child cannot be observed
     * @throws FailedToTerminateProcessException When SIGTERM fails
     */
    public function replaceSilentWorker(WorkerClient $client): bool
    {
        $index = $client->getWorkerIndex();
        $key = $this->buildWorkerKey($client->isMonopolistic(), $index);
        $process = $this->workers[$key][WorkerConstants::FIELD_WORKER_PROCESS] ?? null;
        if ($this->preparingShutdown || $this->queuesStopping || $process === null
            || ($this->processLinks[spl_object_id($process)] ?? null) !== $client) {
            return false;
        }
        $watch = $client->silenceWatch();
        $now = $client->pulseNow();
        $staleAt = $watch->staleAt();
        if ($staleAt === null || $now < $staleAt) {
            return false;
        }
        $status = $process->getStatus();
        if (!$status[Process::STATUS_RUNNING]) {
            return false;
        }
        $hosted = [];
        foreach ($this->agentManager->getAgents() as $agentId => $agent) {
            if ($agent->hasWorkerClient() && $agent->getWorkerClient() === $client) {
                $hosted[] = $agentId;
            }
        }
        $type = $this->workerTypeName($client->isMonopolistic());
        $seconds = round($now - $staleAt + MasterHeartbeat::STALE_SECONDS, self::INCIDENT_SILENCE_DECIMALS);
        $busy = $client->busy();
        $declaration = $busy === null ? 'no declaration' : "declared: {$busy->agentId} — {$busy->what}, until "
            . date('H:i:s', intdiv($busy->untilEpochMs, TimeConstants::MS_PER_SECOND));
        $lastOrder = $watch->lastOrder();
        $unanswered = $client->unansweredStarts();
        $incident = "Worker #{$index} [type={$type}] silent for {$seconds}s past its allowance ({$declaration}); hosting: "
            . ($hosted === [] ? self::INCIDENT_EMPTY_LIST : implode(', ', $hosted))
            . '; starts unanswered: ' . ($unanswered === [] ? self::INCIDENT_EMPTY_LIST : implode(', ', $unanswered))
            . ($lastOrder === null ? '' : "; silent since the master's order {$lastOrder}")
            . '; SIGTERM, SIGKILL in 5s';
        Logger::error(strtr($incident, ["\r" => '\r', "\n" => '\n']));
        $process->stopFromStatus($status);
        $watch->beginStop($client->pulseNow());
        $this->noteWorkerCapacityChanged();
        return true;
    }

    /**
     * @param WorkerClient $client Exact connection condemned by the master, possibly already closed
     * @throws FailedToGetStatusException When the child cannot be observed
     * @throws FailedToTerminateProcessException When SIGKILL fails
     */
    public function killSilentWorker(WorkerClient $client): void
    {
        $key = $this->buildWorkerKey($client->isMonopolistic(), $client->getWorkerIndex());
        $worker = $this->workers[$key] ?? null;
        $process = $worker[WorkerConstants::FIELD_WORKER_PROCESS] ?? null;
        if (!$client->killDue()) {
            return;
        }
        if ($process === null || ($this->processLinks[spl_object_id($process)] ?? null) !== $client) {
            $client->silenceWatch()->markKilled();
            return;
        }
        $status = $process->getStatus();
        if ($status[Process::STATUS_RUNNING]) {
            $process->killFromStatus($status);
            if ($client->silenceWatch()->outlivedLink()) {
                Logger::error("Worker #{$client->getWorkerIndex()} [type={$this->workerTypeName($client->isMonopolistic())}] "
                    . 'outlived its closed link by ' . MasterHeartbeat::STOP_GRACE_SECONDS . 's; SIGKILL');
            }
        }
        $client->silenceWatch()->markKilled();
        if (!isset($this->registeredClients[spl_object_id($client)])) {
            $this->retireWorker($key, $worker);
        } elseif ($status[Process::STATUS_RUNNING]) {
            $client->markShouldClose();
        }
    }

    /** A real change in available seats releases one bounded FIFO probe of the waits. */
    public function noteWorkerCapacityChanged(): void
    {
        $this->agentHoldWake?->__invoke(null);
        $this->releaseWorkerWaits();
    }

    /** An existing wait deadline releases the same FIFO probes without inventing new capacity. */
    private function releaseWorkerWaits(): void
    {
        if ($this->queuesStopping || $this->agentsAwaitingWorker === []) {
            return;
        }
        $this->releaseWorkerWaitProbes();
    }

    /** Snapshot a real fact's FIFO probes and their kinds without walking the blocked queue. */
    private function releaseWorkerWaitProbes(): void
    {
        $this->workerWaitPending = $this->agentsAwaitingWorker;
        $this->workerWaitPendingCounts = $this->workerWaitCounts;
        if ($this->workerWaitPending !== []) {
            $this->workerWaitWork?->markReady();
        }
    }

    /**
     * A consumed report releases only the start waiting on this exact connection, and only behind the writes the
     * workers streamed before it, once the dispatch has handed them to the workers' streams
     * ({@see AgentManagerDaemon::afterStreamedWrites()}): the link reads the report as soon as those writes are queued
     * here ({@see WorkerClient::waitsForRtSyncStream()}), and a start sent to another worker ahead of them would find
     * nothing of the old instance's last write on that worker's link to wait behind. Until then the report still holds
     * the start ({@see self::stopReportHolds()}), one asked for meanwhile as well. A report of a stop nobody asked for -
     * the agent stopped itself or went idle - holds the next start the same way. The second stop wave hears of the
     * report at once.
     *
     * @param WorkerClient $client Reporting connection
     * @param string $agentId Agent actually reported stopped, asked to or not
     */
    public function noteWorkerStopReport(WorkerClient $client, string $agentId): void
    {
        $this->settleStopReport($client, $agentId);
        if (in_array($client, $this->heldStopClients, true)) {
            $this->secondStopWork?->markReady();
        }
    }

    /**
     * Holds the next start of every agent lost with the worker of a link that left behind the writes the link handed
     * the dispatch before it left, as a start that waited for the report of a stop is held ({@see self::settleStopReport()}):
     * the new instance would reach another worker ahead of the old instance's last write. The node starts some of them
     * at once, with nobody asking - its per-node agents ({@see self::removeClient()}), the leader's singletons - so the
     * hold is set as the link closes, before the first of those starts. The link is noted for each agent first: with no
     * write left to hand on the mark settles at once and takes the note with it.
     *
     * @param WorkerClient $client Link that left
     * @param list<string> $agentIds Agents lost with its worker
     */
    public function holdStartsOfLostAgents(WorkerClient $client, array $agentIds): void
    {
        foreach ($agentIds as $agentId) {
            $this->lostAgentLinks[$agentId] = $client;
            $this->settleStopReport($client, $agentId);
        }
    }

    /**
     * Holds the start of the agent waiting on this exact connection behind the writes the workers streamed before now,
     * and releases it once the dispatch has handed them on ({@see AgentManagerDaemon::afterStreamedWrites()}) - at once
     * when nothing is left to hand on. The callers waiting on the connection for the stopped instance to be gone are
     * told then too, in the order they asked ({@see self::$stopCompletions}) - every one, even behind one that raises,
     * whose failure goes on to whoever ended the wait once all are told. A later mark of the same agent on the
     * connection replaces this one. The work holds the connection itself, so its number is not handed to another
     * connection before the mark is gone.
     *
     * @param WorkerClient $client Connection the report was read on, or that left
     * @param string $agentId Agent whose start waits
     */
    private function settleStopReport(WorkerClient $client, string $agentId): void
    {
        $report = ++$this->stopReports;
        $this->settlingStopReports[spl_object_id($client)][$agentId] = $report;
        $this->agentManager->afterStreamedWrites(function () use ($client, $agentId, $report): void {
            $link = spl_object_id($client);
            if (($this->settlingStopReports[$link][$agentId] ?? null) !== $report) {
                return;
            }
            unset($this->settlingStopReports[$link][$agentId]);
            if ($this->settlingStopReports[$link] === []) {
                unset($this->settlingStopReports[$link]);
            }
            $awaiting = $this->stopReportWaiters[$link][$agentId] ?? null;
            if ($awaiting !== null) {
                $this->stopReportPending[$agentId] = $awaiting;
                $this->stopReportWork?->markReady();
            }
            // Taken before they run: one may stop the agent again, and that stop waits for its own report.
            $completions = $this->stopCompletions[$link][$agentId] ?? [];
            unset($this->stopCompletions[$link][$agentId]);
            if (($this->stopCompletions[$link] ?? null) === []) {
                unset($this->stopCompletions[$link]);
            }
            if (($this->lostAgentLinks[$agentId] ?? null) === $client) {
                unset($this->lostAgentLinks[$agentId]);
                $this->wakeAgentRecovery($agentId);
                $this->agentHoldWake?->__invoke($agentId);
            }
            $failure = null;
            foreach ($completions as $stopped) {
                try {
                    $stopped();
                } catch (Throwable $raised) {
                    $failure ??= $raised;
                }
            }
            if ($failure !== null) {
                throw $failure;
            }
        });
    }

    /**
     * Whether a start of the agent still waits on this exact connection: its worker has not reported the stop the
     * link sent it while the link is up, or the report - or the link's departure - came behind writes the workers
     * streamed that the dispatch has not handed on yet ({@see self::settleStopReport()}).
     *
     * @param WorkerClient $client Connection the stop was sent on
     * @param string $agentId Agent whose start waits
     * @return bool True while the start must not go
     */
    private function stopReportHolds(WorkerClient $client, string $agentId): bool
    {
        return isset($this->settlingStopReports[spl_object_id($client)][$agentId])
            || ($client->awaitsStopReport($agentId) && in_array($client, $this->clients, true));
    }

    /**
     * The connection a stopped instance of the agent is still awaited on: a connected one whose worker owes the report
     * of the stop it was sent, or one - connected or gone - whose report or departure is not behind the writes the
     * workers streamed before it yet ({@see self::settleStopReport()}).
     *
     * @param string $agentId Agent just stopped
     * @return ?int Exact connection, or null when no stopped instance of the agent is awaited
     */
    private function stoppedInstanceLink(string $agentId): ?int
    {
        foreach ($this->clients as $client) {
            if ($client instanceof WorkerClient && $client->awaitsStopReport($agentId)) {
                return spl_object_id($client);
            }
        }
        foreach ($this->settlingStopReports as $link => $agentIds) {
            if (isset($agentIds[$agentId])) {
                return $link;
            }
        }

        return null;
    }

    /**
     * Process clients and reconcile the process-local protected source binding.
     *
     * Process status, output and stop deadlines have their own loop duties. A worker
     * process failure is contained by its owner portion, as the parent contains a
     * client failure here.
     *
     * @throws RandomException When the secure random source refuses a handshake secret
     * @throws HilosException Whatever the project's agent-daemon factory raises
     * @throws EnvException When the local diagnostic identity cannot be read
     * @throws ClusterConfigurationException When the node configuration is invalid
     * @throws ClusterDisabledException When the enabled cluster loses its identity
     */
    public function onTick(): void
    {
        // Process clients (read/write)
        // Registration timeout is owned by WorkerClient's independent native timer.
        parent::onTick();

        $this->reconcileProtectedModeSource();
    }

    /**
     * Check worker registration
     *
     * Checks if initial workers are ready and calls onInitialWorkersReady() once.
     * Agent messages are now processed directly in WorkerClient.
     *
     * A readiness announcement that cannot be named is logged rather than thrown -
     * leaving the tick loop would cost this node every connection it is serving. It is
     * announced BEFORE the once-only latch and the hook, so a refusal leaves the node
     * exactly as it was and the existing one-second retry tries the whole step again: workersReady gates
     * the WebSocket open, the cluster singletons and cron, and a node that latched
     * without announcing would sit half-started with nothing left to retry. Queueing
     * ahead of the hook is not observable - the daemon dispatches the queue after the
     * owner portion, not at the call.
     *
     * @throws EventLoopException When a refused announcement's retry cannot be armed
     */
    private function checkWorkerRegistration(): void
    {
        // Check if initial workers are ready (only once)
        if (!$this->initialWorkersReadyCalled && !$this->preparingShutdown) {
            // Count registered workers
            $registeredRegular = 0;
            $registeredMonopolistic = 0;

            foreach ($this->clients as $client) {
                if (!$client instanceof WorkerClient || !$client->isRegistered() || $client->awaitingRegistrationDbReHydrate()) {
                    continue;
                }

                if ($client->isMonopolistic()) {
                    $registeredMonopolistic++;
                } else {
                    $registeredRegular++;
                }
            }

            // Check if both types meet minimum requirements
            $regularReady = $registeredRegular >= $this->minRegular;
            $monopolisticReady = ($this->minMonopolistic === 0) || ($registeredMonopolistic >= $this->minMonopolistic);

            if ($regularReady && $monopolisticReady) {
                // Send workers ready signal to daemon
                try {
                    Hilos::$sr->queueSignal(
                        new SignalSource(SignalSource::DAEMON),
                        new SignalType(SignalTypeConstants::SYSTEM),
                        new SignalName(SignalConstants::WORKERS_READY),
                        new SystemSignalDTO(systemName: SignalConstants::WORKERS_READY),
                    );
                } catch (InvalidArgumentException $exception) {
                    Logger::error(
                        'Workers ready signal could not be named, node stays unannounced until the next tick: '
                        . $exception->getMessage()
                    );
                    if ($this->registrationRetry?->getDeadline() === null) {
                        $this->registrationRetry?->armAt(
                            hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND
                            + self::INITIAL_REGISTRATION_RETRY_SECONDS,
                        );
                    }
                    return;
                }

                $this->initialWorkersReadyCalled = true;
                $this->detachRegistrationEventLoop();
                $this->onInitialWorkersReady();
            }
        }
    }

    /**
     * @param ClientInterface $client Worker leaving the server
     * @throws HilosException When detach, physical close or worker cleanup fails
     */
    public function dropClient(ClientInterface $client): void
    {
        try {
            parent::dropClient($client);
        } catch (Throwable $failure) {
            try {
                if ($client instanceof WorkerClient && $client->getSocket() !== null) {
                    $client->retireAgentSendsAfterFailedDrop(recover: !$this->retiringDeliveries);
                }
            } finally {
                throw $failure;
            }
        }
    }

    /**
     * Remove client from server, and put back what a dead worker took that nothing will ask for.
     *
     * An agent forgotten with its worker comes back by being addressed - a frame, an action, a
     * cron rule, which outlives the agent that registered it. A node-scoped one has none of
     * that by declaration: the registry says it runs on every node, so the start pass is the
     * only thing that ever asks for it, and the agent lifecycle says as much - a node replica
     * "comes up from the bootstrap, and nothing would address it back into existence". Without
     * this it would stay down until the daemon restarts, silently, exactly the shape of defect
     * the roster cleanup above it was written to end.
     *
     * Here and not beside that cleanup, because here the order is certain: a client is closed
     * before it is removed, so {@see WorkerClient::onClose()} has already emptied the roster of
     * this worker, and a start pass that ran first would find the dead agents still listed and
     * do nothing. {@see startPerNodeAgents()} is idempotent, so the ones on the surviving
     * workers are untouched, and it contains a per-agent failure of its own.
     *
     * Nothing is started while the node is leaving - a shutdown that starts what it is about to
     * stop never ends - and nothing is started for a client that never registered as a worker,
     * which carried no agents to lose.
     *
     * A start that waited on this connection for the report of its agent's stop, or of an agent that was lost with its
     * worker, goes once the writes read from it are handed on, whether the worker reported the stop or left without it
     * ({@see self::settleStopReport()}): those writes still wait in the dispatch, and the start would reach another
     * worker ahead of them. The per-node starts below are such starts: the close has already held them
     * ({@see self::holdStartsOfLostAgents()}). A caller waiting on this connection for a stopped instance to be gone is
     * told the same way ({@see self::revokePlacement()}). Every agent of the connection is settled and all of the above
     * is done even behind one that raises, whose failure goes on to whoever removed the client once all is done.
     *
     * @param ClientInterface $client Client to remove
     */
    public function removeClient(ClientInterface $client): void
    {
        $link = spl_object_id($client);
        unset($this->registeredClients[$link]);
        parent::removeClient($client);
        $failure = null;
        foreach ($this->stopReportWaiters[$link] ?? [] as $agentId => $awaiting) {
            if (!isset($this->settlingStopReports[$link][$agentId])) {
                try {
                    $this->settleStopReport($awaiting->awaitedWorker, $agentId);
                } catch (Throwable $raised) {
                    $failure ??= $raised;
                }
            }
        }
        if ($client instanceof WorkerClient) {
            foreach (array_keys($this->stopCompletions[$link] ?? []) as $agentId) {
                if (!isset($this->settlingStopReports[$link][$agentId])) {
                    try {
                        $this->settleStopReport($client, $agentId);
                    } catch (Throwable $raised) {
                        $failure ??= $raised;
                    }
                }
            }
        }
        try {
            $this->endRemovedClient($client);
        } catch (Throwable $raised) {
            $failure ??= $raised;
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * What a removed client leaves to do once the starts and callers that waited on it are told: the capacity, the
     * stop wave, the upload buffers and, while the node is not leaving, the per-node agents a lost worker took
     * ({@see self::removeClient()}).
     *
     * A registered process that outlived its link, not condemned for silence, gets SIGTERM at once and SIGKILL after
     * {@see MasterHeartbeat::STOP_GRACE_SECONDS} while the node is not stopping, whoever closed the link: its slot goes
     * on its exit or on the kill, and the pool replaces it the usual way
     * ({@see self::stopWorkerOutlivingItsLink()}).
     *
     * @param ClientInterface $client Client removed
     * @throws SocketException When standalone window cleanup cannot report a lost outcome
     * @throws FailedToGetStatusException When the process that outlived its link cannot be observed
     * @throws FailedToTerminateProcessException When SIGTERM to the process that outlived its link fails
     * @throws EventLoopException When the grace of the process that outlived its link cannot bind to the process loop
     */
    private function endRemovedClient(ClientInterface $client): void
    {
        $this->noteWorkerCapacityChanged();
        if ($this->secondStopWave !== []) {
            $this->secondStopWork?->markReady();
        }

        if ($client instanceof WorkerClient) {
            $client->discardUploadBuffers();
            $key = $this->buildWorkerKey($client->isMonopolistic(), $client->getWorkerIndex());
            $worker = $this->workers[$key] ?? null;
            $process = $worker[WorkerConstants::FIELD_WORKER_PROCESS] ?? null;
            if ($process !== null && ($this->processLinks[spl_object_id($process)] ?? null) === $client) {
                $watch = $client->silenceWatch();
                if ($process->hasExited() || (($watch->isStopping() || $client->processFailed) && $watch->killAt() === null)) {
                    $this->retireWorker($key, $worker);
                } elseif ($watch->killAt() !== null) {
                    $this->watchClosedWorker($key, $worker, $client);
                } elseif (!$this->preparingShutdown && !$this->queuesStopping) {
                    $this->stopWorkerOutlivingItsLink($key, $worker, $client);
                }
            }
            $lifetime = $this->uploadWorkerLifetimes[spl_object_id($client)] ?? null;
            if ($lifetime !== null) {
                $lifetime->queuesDiscarded = true;
                $this->settleExitedUploadWorkers();
            }
        }

        if ($this->preparingShutdown) {
            return;
        }

        if (!$client instanceof WorkerClient || $client->getWorkerIndex() <= 0) {
            return;
        }

        $this->startPerNodeAgents();
    }

    /**
     * Tick all worker processes - check status and read output
     */
    private function tickWorkerProcesses(): void
    {
        foreach ($this->workers as $key => $worker) {
            $this->runWorkerProcess($key, $worker);
        }
        foreach ($this->retiredWorkerProcesses as $id => $worker) {
            $this->reapRetiredWorkerProcess($id, $worker);
        }
    }

    /** One normal sweep or coalesced SIGCHLD; unrelated I/O never resets the sweep deadline. */
    private function runProcessSweep(): void
    {
        $this->tickWorkerProcesses();
        // The failure can precede prepareShutdown(); account for exits without refilling the pool.
        if (($this->voterSetWriteFailed)?->__invoke() === true) {
            return;
        }

        try {
            $this->ensureMinWorkers();
        } catch (CouldNotStartException $e) {
            Logger::error('Failed to start worker process: ' . $e->getMessage());
        } catch (FailedToSetNonBlockingException $e) {
            Logger::error('Failed to set non-blocking mode for worker process: ' . $e->getMessage());
        }
        $this->armProcessSweep();
    }

    /** Keeps the existing one-second pool duty only while the running server owes one. */
    private function armProcessSweep(): void
    {
        if ($this->preparingShutdown || ($this->workers === [] && $this->minRegular === 0 && $this->minMonopolistic === 0)) {
            $this->processSweepTimer?->armAt(null);
            return;
        }
        if ($this->processSweepTimer?->getDeadline() === null) {
            $this->processSweepTimer?->armAt(
                hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND
                + self::WORKER_PROCESSES_TICK_INTERVAL,
            );
        }
    }

    /**
     * @param string $key Current worker slot
     * @param array<string, Process|string|int> $worker Exact process incarnation and its log identity
     */
    private function bindWorkerProcess(string $key, array $worker): void
    {
        if ($this->processLoop !== null) {
            $process = $worker[WorkerConstants::FIELD_WORKER_PROCESS];
            $process->attachEventLoop($this->processLoop, function () use ($key, $worker): void {
                $this->runWorkerProcess($key, $worker);
            });
            $link = $this->processLinks[spl_object_id($process)] ?? null;
            if ($link?->silenceWatch()->killAt() !== null && !isset($this->registeredClients[spl_object_id($link)])) {
                $this->watchClosedWorker($key, $worker, $link);
            }
        }
    }

    /**
     * @param string $key Pool slot
     * @param array<string, Process|string|int> $worker Captured incarnation
     * @param WorkerClient $link Closed socket whose child still owes a kill deadline
     * @throws EventLoopException When the remaining grace cannot bind to the process loop
     */
    private function watchClosedWorker(string $key, array $worker, WorkerClient $link): void
    {
        if ($this->processLoop !== null) {
            $link->watchStopAfterClose($this->processLoop, fn () => $this->runWorkerProcess($key, $worker));
        }
    }

    /**
     * Gives a registered process that outlived its link the tail of a silence stop: SIGTERM now, SIGKILL after the
     * same grace. A process already gone, or one the master cannot observe or signal, leaves its slot at once.
     *
     * @param string $key Pool slot
     * @param array<string, Process|string|int> $worker Captured incarnation
     * @param WorkerClient $link Closed registered socket of this process
     * @throws FailedToGetStatusException When the child cannot be observed
     * @throws FailedToTerminateProcessException When SIGTERM fails
     * @throws EventLoopException When the grace cannot bind to the process loop
     */
    private function stopWorkerOutlivingItsLink(string $key, array $worker, WorkerClient $link): void
    {
        $process = $worker[WorkerConstants::FIELD_WORKER_PROCESS];
        try {
            $status = $process->getStatus();
            if (!$status[Process::STATUS_RUNNING]) {
                $this->retireWorker($key, $worker);
                return;
            }
            $process->stopFromStatus($status);
        } catch (FailedToGetStatusException | FailedToTerminateProcessException $failure) {
            $this->retireWorker($key, $worker);
            throw $failure;
        }
        $link->silenceWatch()->beginStopAfterClose($link->pulseNow());
        $this->watchClosedWorker($key, $worker, $link);
    }

    /**
     * Contains the same per-worker failures for sweep, pipe readiness and stop deadlines.
     *
     * @param string $key Worker slot, which a replacement may reuse
     * @param array<string, Process|string|int> $worker Captured incarnation
     */
    private function runWorkerProcess(string $key, array $worker): void
    {
        $process = $worker[WorkerConstants::FIELD_WORKER_PROCESS];
        if (($this->workers[$key][WorkerConstants::FIELD_WORKER_PROCESS] ?? null) !== $process) {
            return;
        }
        $type = $worker[WorkerConstants::FIELD_WORKER_TYPE];
        $index = $worker[WorkerConstants::FIELD_WORKER_INDEX];
        $link = $this->processLinks[spl_object_id($process)] ?? null;
        try {
            if ($link !== null && !isset($this->registeredClients[spl_object_id($link)]) && $link->killDue()) {
                $this->killSilentWorker($link);
            } else {
                $this->tickWorkerProcess($process, $type, $index, $key);
            }
        } catch (
            FailedToClosePipeException | FailedToTerminateProcessException | FailedToGetStatusException
            | FailedToReadStdOutException | FailedToSetStdErrException | FailedToWriteStdInException
        ) {
            $process->detachEventLoop();
            if ($link !== null && isset($this->registeredClients[spl_object_id($link)])) {
                $link->endInputAfterProcessFailure();
                if (!$link->shouldClose()) {
                    return; // onClose releases this index after the last accepted IPC portion.
                }
                try {
                    $this->dropClient($link);
                } catch (Throwable $failure) {
                    Logger::error("Failed to close {$type} worker #{$index}: " . $failure->getMessage());
                    $this->reportContainedFailure(new ContainedFailure(
                        MasterFailureUnit::CONNECTION, ClientReadFailureLog::connectionAddress($this->getServerName(), $link), $failure,
                    ));
                    if (isset($this->registeredClients[spl_object_id($link)])) {
                        return; // Detach failed before close; the connection still owns the slot.
                    }
                }
            }
            if ($link?->silenceWatch()->killAt() !== null && !$link->killDue()) {
                return; // The closed connection's timer still owns this process's grace.
            }
            if (($this->workers[$key][WorkerConstants::FIELD_WORKER_PROCESS] ?? null) === $process) {
                $this->retireWorker($key, $worker);
            }
        }
        if (!isset($this->workers[$key])) {
            $this->processSweepWork?->markReady();
        }
    }

    /**
     * Releases the slot while retaining the process handle until exit is observed.
     *
     * @param string $key Slot of this process
     * @param array<string, Process|string|int> $worker Captured worker and its log identity
     */
    private function retireWorker(string $key, array $worker): void
    {
        $id = spl_object_id($worker[WorkerConstants::FIELD_WORKER_PROCESS]);
        $this->removeWorker($key, $worker[WorkerConstants::FIELD_WORKER_TYPE], $worker[WorkerConstants::FIELD_WORKER_INDEX]);
        $this->retiredWorkerProcesses[$id] = $worker;
        $this->bindRetiredWorkerProcess($id, $worker);
        $this->processSweepWork?->markReady();
    }

    /**
     * @param int $id Exact retired process identity, unrelated to a reusable worker slot
     * @param array<string, Process|string|int> $worker Failed incarnation
     */
    private function bindRetiredWorkerProcess(int $id, array $worker): void
    {
        if ($this->processLoop !== null) {
            $worker[WorkerConstants::FIELD_WORKER_PROCESS]->attachEventLoop($this->processLoop, function () use ($id, $worker): void {
                $this->reapRetiredWorkerProcess($id, $worker);
            });
        }
    }

    /**
     * @param int $id Retired process identity
     * @param array<string, Process|string|int> $worker Original output identity
     */
    private function reapRetiredWorkerProcess(int $id, array $worker): void
    {
        $process = $worker[WorkerConstants::FIELD_WORKER_PROCESS];
        try {
            $process->halt();
            $this->saveWorkerOutput($process, $worker[WorkerConstants::FIELD_WORKER_TYPE], $worker[WorkerConstants::FIELD_WORKER_INDEX]);
            if (!$process->isInFlight()) {
                foreach ($this->uploadWorkerLifetimes as $lifetime) {
                    if ($lifetime->process === $process) {
                        $lifetime->processExited = true;
                    }
                }
                $this->settleExitedUploadWorkers();
                unset($this->retiredWorkerProcesses[$id], $this->firstStopProcesses[$id]);
                $this->secondStopWork?->markReady();
            }
        } catch (
            FailedToClosePipeException | FailedToTerminateProcessException | FailedToGetStatusException
            | FailedToReadStdOutException | FailedToSetStdErrException
        ) {
            // Retain it for the next real exit notification, without spinning on a failed pipe.
            $process->detachEventLoop();
        } finally {
            if ($process->hasExited()) {
                $this->endVisitExecution($id);
            }
        }
    }

    /** Release only after BOTH facts for the exact captured process and connection. */
    private function settleExitedUploadWorkers(): void
    {
        foreach ($this->uploadWorkerLifetimes as $id => $lifetime) {
            if ($lifetime->queuesDiscarded && $lifetime->processExited) {
                $this->uploadMemoryPoolSink?->discardUploadWorker($lifetime->worker);
                unset($this->uploadWorkerLifetimes[$id]);
            }
        }
    }

    /**
     * Tick single worker process - check status and read output
     *
     * @param Process $process Worker process
     * @param string $type Worker type
     * @param int $index Worker index
     * @param string $key Worker key
     */
    private function tickWorkerProcess(Process $process, string $type, int $index, string $key): void
    {
        $process->tick();

        // Check if process is still running
        $status = $process->getStatus();

        $link = $this->processLinks[spl_object_id($process)] ?? null;
        if (!$status[Process::STATUS_RUNNING]) {
            $this->endVisitExecution(spl_object_id($process));
            if ($link?->silenceWatch()->killAt() !== null) {
                $link->silenceWatch()->markKilled();
            }
            foreach ($this->uploadWorkerLifetimes as $lifetime) {
                if ($lifetime->process === $process) {
                    $lifetime->processExited = true;
                }
            }
            $this->settleExitedUploadWorkers();
        }

        // Read and save stdout/stderr to files (after status check to ensure we capture final output)
        $this->saveWorkerOutput($process, $type, $index);

        if (!$status[Process::STATUS_RUNNING] && !$process->isInFlight()) {
            if ($link !== null && isset($this->registeredClients[spl_object_id($link)])) {
                return; // EOF drains the final frames before onClose releases this index.
            }
            // Worker died, remove from tracking
            Logger::info("Worker #{$index} stopped [type={$type}]");
            unset($this->firstStopProcesses[spl_object_id($process)]);
            $this->removeWorker($key, $type, $index);
            $this->secondStopWork?->markReady();
        }
    }

    /**
     * Ensure log directory exists
     *
     * Checks and creates log directory if it doesn't exist.
     * Called once in constructor to avoid repeated is_dir() checks during runtime.
     */
    private function ensureLogDirectory(): void
    {
        $logDirectory = $this->getLogDirectory();

        try {
            FsPath::ensureDirectory($logDirectory, self::LOG_DIR_PERMISSIONS);
        } catch (DirectoryCreateException) {
            Logger::error("Failed to create log directory: {$logDirectory}");
        }
    }

    /**
     * Get log directory path
     *
     * Caches the result to avoid repeated env lookups.
     *
     * @return string Log directory path
     */
    private function getLogDirectory(): string
    {
        if ($this->cachedLogDirectory === null) {
            // Determine log directory from daemon log file path (same directory)
            // DAEMON_LOG_FILE must be set in environment configuration
            $daemonLogFile = Hilos::$env[EnvConstants::DAEMON_LOG_FILE]->string();
            $this->cachedLogDirectory = dirname($daemonLogFile);
        }

        return $this->cachedLogDirectory;
    }

    /**
     * Save worker stdout and stderr output to files
     *
     * @param Process $process Worker process
     * @param string $workerType Worker type (WorkerConstants::TYPE_REGULAR or WorkerConstants::TYPE_MONOPOLISTIC)
     * @param int $workerIndex Worker index
     */
    private function saveWorkerOutput(Process $process, string $workerType, int $workerIndex): void
    {
        // Get log directory (already ensured to exist in constructor)
        $logDirectory = $this->getLogDirectory();

        // Read stdout and write to file
        $stdout = $this->consumeWorkerOutputLines($process, 1, $process->getStdOut());
        if (!empty($stdout)) {
            $stdoutFile = $logDirectory . '/' . LogStreamConstants::WORKER_STREAM_PREFIX
                . $workerType . LogStreamConstants::WORKER_TYPE_SEPARATOR . $workerIndex . LogStreamConstants::STREAM_SUFFIX;
            $this->processWorkerOutput($stdout, $stdoutFile, $logDirectory, false);
        }

        // Read stderr and write to file
        $stderr = $this->consumeWorkerOutputLines($process, 2, $process->getStdErr());
        if (!empty($stderr)) {
            $stderrFile = $logDirectory . '/' . LogStreamConstants::WORKER_STREAM_PREFIX
                . $workerType . LogStreamConstants::WORKER_TYPE_SEPARATOR . $workerIndex . LogStreamConstants::ERROR_STREAM_SUFFIX;
            $this->processWorkerOutput($stderr, $stderrFile, $logDirectory, true);
        }
    }

    /**
     * Preserve log records across bounded reads; an exited child's final tail is a record too.
     *
     * @param Process $process Exact child, independent of a reusable worker index
     * @param int $descriptor Stdout or stderr descriptor
     * @param string $output Newly drained bytes
     * @return string Complete lines, or the final tail once the child is reaped
     */
    private function consumeWorkerOutputLines(Process $process, int $descriptor, string $output): string
    {
        $id = spl_object_id($process);
        if (isset($this->workerOutputTails[$id][$descriptor])) {
            $output = $this->workerOutputTails[$id][$descriptor] . $output;
            unset($this->workerOutputTails[$id][$descriptor]);
            if ($this->workerOutputTails[$id] === []) {
                unset($this->workerOutputTails[$id]);
            }
        }
        if (!$process->isInFlight()) {
            return $output;
        }
        $lastNewline = strrpos($output, "\n");
        if ($lastNewline === false) {
            if ($output !== '') {
                $this->workerOutputTails[$id][$descriptor] = $output;
            }
            return '';
        }
        if ($lastNewline + 1 < strlen($output)) {
            $this->workerOutputTails[$id][$descriptor] = substr($output, $lastNewline + 1);
        }
        return substr($output, 0, $lastNewline + 1);
    }

    /**
     * Process worker output and extract agent logs
     *
     * Parses stdout/stderr to find agent log lines and writes them to separate agent log files.
     * Format: Logger::AGENT_LOG_MARKER + agentId|level|message
     *
     * @param string $output Worker output (stdout or stderr)
     * @param string $workerLogFile Worker log file path
     * @param string $logDirectory Log directory for agent logs
     * @param bool $isStderr Whether this is stderr (for error logs)
     */
    private function processWorkerOutput(string $output, string $workerLogFile, string $logDirectory, bool $isStderr): void
    {
        $agentLogMarker = Logger::AGENT_LOG_MARKER;
        $lines = explode("\n", $output);
        $workerLogContent = [];
        $agentLogs = [];

        // Process each line
        foreach ($lines as $line) {
            if (str_starts_with($line, $agentLogMarker)) {
                // This is an agent log line
                $this->parseAgentLogLine($line, $agentLogMarker, $agentLogs);
            } else {
                // Regular worker log line (skip empty lines)
                if ($line !== '') {
                    $workerLogContent[] = $line;
                }
            }
        }

        // Write worker log (without agent log lines)
        if (!empty($workerLogContent)) {
            $workerLogText = implode("\n", $workerLogContent);
            if (!empty(trim($workerLogText))) {
                $this->appendWorkerOutputLog(static function () use ($workerLogFile, $workerLogText): void {
                    file_put_contents($workerLogFile, $workerLogText . "\n", FILE_APPEND | LOCK_EX);
                });
            }
        }

        // Write agent logs to separate files
        $this->writeAgentLogs($agentLogs, $logDirectory, $isStderr);
    }

    /**
     * The master's recorded voter set write failure commits it to shutdown before queue preparation runs.
     * Intercept the append warning from that point so worker exit accounting can proceed.
     * Otherwise the warning follows the master's normal error path.
     *
     * @param Closure(): void $append One synchronous append to a worker or agent log file
     */
    private function appendWorkerOutputLog(Closure $append): void
    {
        if (($this->voterSetWriteFailed)?->__invoke() !== true) {
            $append();
            return;
        }

        set_error_handler(static fn (): bool => true, E_WARNING);
        try {
            $append();
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Parse agent log line
     *
     * Format: Logger::AGENT_LOG_MARKER + agentId|level|message
     *
     * @param string $line Log line
     * @param string $marker Agent log marker
     * @param array<string, array<string, array<string>>> $agentLogs Output array for agent logs [agentId][level][] = message
     */
    private function parseAgentLogLine(string $line, string $marker, array &$agentLogs): void
    {
        // Remove marker
        $content = substr($line, strlen($marker));

        // Split by pipe: agentId|level|message
        $parts = explode(Logger::AGENT_LOG_FIELD_SEPARATOR, $content, Logger::AGENT_LOG_FIELDS_COUNT);
        if (count($parts) < Logger::AGENT_LOG_FIELDS_COUNT) {
            // Invalid format, skip
            return;
        }

        [$agentId, $level, $message] = $parts;
        $agentId = trim($agentId);
        $level = trim($level);
        $message = trim($message);

        if (empty($agentId) || empty($level) || empty($message)) {
            return;
        }

        // Store agent log
        if (!isset($agentLogs[$agentId])) {
            $agentLogs[$agentId] = [];
        }
        if (!isset($agentLogs[$agentId][$level])) {
            $agentLogs[$agentId][$level] = [];
        }
        $agentLogs[$agentId][$level][] = $message;
    }

    /**
     * Write agent logs to separate files
     *
     * @param array<string, array<string, array<string>>> $agentLogs Agent logs [agentId][level][] = message
     * @param string $logDirectory Log directory
     * @param bool $isStderr Whether this is from stderr
     */
    private function writeAgentLogs(array $agentLogs, string $logDirectory, bool $isStderr): void
    {
        foreach ($agentLogs as $agentId => $levels) {
            foreach ($levels as $level => $messages) {
                foreach ($messages as $message) {
                    $this->appendWorkerOutputLog(static function () use ($logDirectory, $agentId, $level, $message, $isStderr): void {
                        AgentLogStream::append($logDirectory, (string) $agentId, $level, $message, $isStderr);
                    });
                }
            }
        }
    }

    /**
     * Ensure minimum number of workers are running
     *
     * Starts missing workers one at a time (not more than one per tick).
     * Process startup takes about a second, so we start one and wait for next tick.
     *
     * For monopolistic workers the minimum is a warm-up, not a ceiling: the pool grows past it
     * one worker per agent that finds none free ({@see orderMonopolisticWorkerFor()}, HIL-998), so
     * the minimum only decides how many agents come up without that wait.
     *
     * @throws CouldNotStartException If worker cannot be started
     * @throws FailedToSetNonBlockingException If non-blocking mode cannot be set
     */
    private function ensureMinWorkers(): void
    {
        // Don't start new workers if preparing for shutdown
        if ($this->preparingShutdown) {
            return;
        }

        $types = [
            WorkerConstants::TYPE_REGULAR => [self::LIMIT_MIN => $this->minRegular, self::LIMIT_MAX => $this->maxRegular],
            WorkerConstants::TYPE_MONOPOLISTIC => [self::LIMIT_MIN => $this->minMonopolistic]
        ];

        foreach ($types as $type => $limits) {
            $count = $this->getWorkersCountByType($type);
            $isMonopolistic = ($type === WorkerConstants::TYPE_MONOPOLISTIC);

            // Check if we need to start a worker of this type
            if ($count < $limits[self::LIMIT_MIN]) {
                // For regular workers, also check max limit
                if ($type === WorkerConstants::TYPE_REGULAR && $count >= $limits[self::LIMIT_MAX]) {
                    continue;
                }
                // For monopolistic workers, skip if min is 0
                if ($type === WorkerConstants::TYPE_MONOPOLISTIC && $limits[self::LIMIT_MIN] === 0) {
                    continue;
                }

                $this->startWorker($isMonopolistic);
                return; // Exit after starting one - next tick will check again
            }
        }
    }

    /**
     * Start worker process
     *
     * Uses next available index (reused from stopped workers if available, otherwise next sequential).
     * All workers share the same index space regardless of type.
     *
     * Protected rather than private so a test can stand in for the process launch and still drive
     * the pool growth that orders it ({@see orderMonopolisticWorkerFor()}).
     *
     * @param bool $isMonopolistic True if monopolistic worker
     * @throws CouldNotStartException If worker cannot be started
     * @throws FailedToSetNonBlockingException If non-blocking mode cannot be set
     * @throws EventLoopException When the new child's process deadline cannot be armed
     */
    protected function startWorker(bool $isMonopolistic): void
    {
        $type = $isMonopolistic ? WorkerConstants::TYPE_MONOPOLISTIC : WorkerConstants::TYPE_REGULAR;

        // Get next available index
        $workerIndex = $this->getNextWorkerIndex();

        $launch = ++$this->launchesIssued;
        $process = $this->createWorkerProcess($workerIndex, $isMonopolistic, $launch);

        // Store worker
        $key = $this->buildWorkerKey($isMonopolistic, $workerIndex);
        $this->workers[$key] = [
            WorkerConstants::FIELD_WORKER_PROCESS => $process,
            WorkerConstants::FIELD_WORKER_TYPE => $type,
            WorkerConstants::FIELD_WORKER_INDEX => $workerIndex,
            WorkerConstants::FIELD_WORKER_LAUNCH => $launch,
        ];
        $this->recordWorkerStarted($workerIndex);
        $this->bindWorkerProcess($key, $this->workers[$key]);
        $this->armProcessSweep();

        // Log worker start
        Logger::info("Worker #{$workerIndex} started [type={$type}]");
    }

    /**
     * @param int $workerIndex Reserved pool index
     * @param bool $isMonopolistic Whether the child serves a single agent
     * @param int $launch Number the child must present when registering
     * @return Process Newly launched process
     * @throws CouldNotStartException When the child could not be started
     * @throws FailedToSetNonBlockingException When its pipes cannot be configured
     */
    protected function createWorkerProcess(int $workerIndex, bool $isMonopolistic, int $launch): Process
    {
        return new Process(
            self::PHP_BINARY,
            array_merge([$this->workerScript], ArgumentHelper::buildWorkerArgs($workerIndex, $isMonopolistic, $launch)),
            $this->workingDirectory,
            [Process::DESCRIPTOR_PIPE, Process::PIPE_READ],
            [Process::DESCRIPTOR_PIPE, Process::PIPE_WRITE],
            [Process::DESCRIPTOR_PIPE, Process::PIPE_WRITE],
        );
    }

    /**
     * @param int $workerIndex Index of a child successfully started by proc_open
     */
    protected function recordWorkerStarted(int $workerIndex): void
    {
        $this->rosterRevision++;
        if (isset($this->lostWorkersAwaitingReplacement[$workerIndex])) {
            unset($this->lostWorkersAwaitingReplacement[$workerIndex]);
            $this->workerRestartTimes[] = time();
        }
    }

    /**
     * Stop all worker processes with graceful shutdown - in two waves when an agent asks for it.
     *
     * The first wave is SIGTERM to every worker but the ones hosting an agent whose daemon answers
     * {@see AgentDaemonInterface::stopsAfterOtherWorkers()} - the node's analytics journal, which
     * the others hand their last batch to on the way out (HIL-1154). Those are held for the second
     * wave, {@see self::advanceSecondStopWave()}, and with no such agent the stop is one wave, as
     * it always was. The master's shutdown ceiling covers both waves.
     */
    public function stop(): void
    {
        if ($this->queuesStopping) {
            return;
        }
        $this->queuesStopping = true;
        foreach (array_keys($this->agentRecoveries) as $agentId) {
            $this->wakeAgentRecovery((string)$agentId);
        }
        $this->workerWaitTimer?->close();
        $this->workerWaitTimer = null;
        $this->releaseWorkerWaitProbes();
        $this->stopReportPending = $this->agentsAwaitingStopReport;
        if ($this->stopReportPending !== []) {
            $this->stopReportWork?->markReady();
        }
        $this->detachRegistrationEventLoop();
        $this->processSweepTimer?->close();
        $this->processSweepTimer = null;
        $this->secondStopWave = $this->workersStoppingLast();
        $this->secondStopWaveStep = self::SECOND_WAVE_WAITING;
        $this->stopDispatchGeneration++;
        foreach ($this->secondStopWave as $key => $agentIds) {
            $this->heldStopProcesses[$key] = $this->workers[$key][WorkerConstants::FIELD_WORKER_PROCESS];
            $worker = $this->parseWorkerKey($key);
            $client = $this->findWorkerClientById($this->agentManager->calculateWorkerId(
                $worker[WorkerConstants::FIELD_WORKER_INDEX],
                $worker[WorkerConstants::FIELD_WORKER_TYPE] === WorkerConstants::TYPE_MONOPOLISTIC,
            ));
            if ($client !== null) {
                $this->heldStopClients[$key] = $client;
            }
            foreach ($agentIds as $agentId) {
                $this->secondStopAgents[$agentId] = true;
            }
        }
        foreach ($this->retiredWorkerProcesses as $id => $worker) {
            $this->firstStopProcesses[$id] = $worker[WorkerConstants::FIELD_WORKER_PROCESS];
        }
        if ($this->secondStopWave !== []) {
            $this->secondStopWork?->markReady();
        }

        foreach ($this->workers as $key => $worker) {
            $process = $worker[WorkerConstants::FIELD_WORKER_PROCESS];
            $index = $worker[WorkerConstants::FIELD_WORKER_INDEX];
            $type = $worker[WorkerConstants::FIELD_WORKER_TYPE];

            if (isset($this->secondStopWave[$key])) {
                Logger::debug("Holding {$type} worker #{$index} for the second wave of the stop");
                continue;
            }

            $this->firstStopProcesses[spl_object_id($process)] = $process;
            if (($this->processLinks[spl_object_id($process)] ?? null)?->silenceWatch()->isStopping()) {
                continue;
            }
            try {
                $process->stop($this->shutdownTimeout); // Send SIGTERM with timeout
                Logger::debug("Sent stop signal to {$type} worker #{$index}");
            } catch (Throwable $e) {
                Logger::error("Failed to stop {$type} worker #{$index}: " . $e->getMessage());
                // Force remove if stop failed
                $this->removeWorker($key, $type, $index);
                $id = spl_object_id($process);
                $this->retiredWorkerProcesses[$id] = $worker;
                $this->bindRetiredWorkerProcess($id, $worker);
            }
        }

        // Note: Do NOT call parent::stop() here - we don't want to close worker client connections.
        // Workers need to complete their work and disconnect themselves gracefully.
        // Socket will be closed when daemon stops, but worker connections should remain until workers disconnect.
    }

    /**
     * @internal
     * @param Closure(): bool $readFailure Reads the master's recorded voter set write failure
     */
    final public function setVoterSetWriteFailureReader(Closure $readFailure): void
    {
        $this->voterSetWriteFailed = $readFailure;
    }

    /**
     * Cues completion without dispatching recursively. Binding observes an already open barrier too.
     * This master binding outlives a server-loop rebind; the master releases it on its own detach.
     *
     * @param ?Closure(): void $wake Local dispatch owner, null to detach
     */
    public function setStopDispatchWake(?Closure $wake): void
    {
        $this->stopDispatchWake = $wake;
        if ($this->pendingStopDispatch() !== null) {
            $this->stopDispatchWake?->__invoke();
        }
    }

    /** @param Closure(): void $wake Exact master binding being detached, leaving a replacement intact */
    public function removeStopDispatchWake(Closure $wake): void
    {
        if ($this->stopDispatchWake === $wake) {
            $this->stopDispatchWake = null;
        }
    }

    /** @param ?Closure(?string): void $wake Master's independent bounded hold-discovery binding */
    public function setAgentHoldWake(?Closure $wake): void
    {
        $this->agentHoldWake = $wake;
    }

    /** @param Closure(?string): void $wake Exact departing master binding */
    public function removeAgentHoldWake(Closure $wake): void
    {
        if ($this->agentHoldWake === $wake) {
            $this->agentHoldWake = null;
            $this->signalPlacementOrders = [];
        }
    }

    /**
     * @return ?int Current shutdown barrier, captured before a complete signal dispatch
     */
    public function pendingStopDispatch(): ?int
    {
        return $this->secondStopWave !== [] && $this->secondStopWaveStep === self::SECOND_WAVE_FIRST_GONE
            ? $this->stopDispatchGeneration
            : null;
    }

    /**
     * Retained master prefix validation uses this O(1) blocker read.
     *
     * @param int $generation Exact captured dispatch barrier
     * @param string $agentId Agent with a pending final delivery
     * @return bool Whether this same barrier must wait for that agent's final obligation
     */
    public function isStopDispatchAgent(int $generation, string $agentId): bool
    {
        return $generation === $this->pendingStopDispatch() && isset($this->secondStopAgents[$agentId]);
    }

    /**
     * Confirms every signal and destination in the captured prefix has passed dispatch.
     * A partial signal/destination drain must retain the barrier until its whole prefix ends.
     *
     * @param int $generation Barrier captured before dispatch; stale lifetimes cannot release it
     * @param list<string> $pendingAgentIds Dispatch deliveries still held for a start report
     */
    public function completeStopDispatch(int $generation, array $pendingAgentIds = []): void
    {
        if ($generation !== $this->pendingStopDispatch()) {
            return;
        }
        foreach ($pendingAgentIds as $agentId) {
            if (isset($this->secondStopAgents[$agentId])) {
                return;
            }
        }
        $this->secondStopWaveStep = self::SECOND_WAVE_DISPATCHED;
        $this->secondStopWork?->markReady();
    }

    /**
     * Advances only from process exit, link departure, consumed stop report or completed dispatch.
     *
     * First-wave processes and their links must both leave. Closing the master's remembered
     * analytics connections then opens a dispatch barrier. Only its explicit completion permits
     * agent_stop to join each held connection's FIFO, behind the final frames. SIGTERM waits for
     * every held report or the loss of its exact connection, under the existing master ceiling.
     *
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws AgentNotLinkedToWorkerException When a held daemon cannot resolve its linked worker
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    protected function advanceSecondStopWave(): void
    {
        if ($this->secondStopWave === []) {
            return;
        }

        if ($this->secondStopWaveStep === self::SECOND_WAVE_WAITING) {
            if ($this->firstStopProcesses !== [] || $this->firstStopWaveConnected()) {
                return;
            }
            $this->secondStopWaveStep = self::SECOND_WAVE_FIRST_GONE;
            Hilos::$ac?->closeOpenConnections();
            $this->stopDispatchWake?->__invoke();
            return;
        }
        if ($this->secondStopWaveStep === self::SECOND_WAVE_FIRST_GONE) {
            return;
        }

        if ($this->secondStopWaveStep === self::SECOND_WAVE_DISPATCHED) {
            $this->secondStopWork?->markReady();
            $remaining = self::SECOND_WAVE_STOPS_PER_PORTION;
            while ($remaining-- > 0 && $this->secondStopAgents !== []) {
                $agentId = array_key_first($this->secondStopAgents);
                unset($this->secondStopAgents[$agentId]);
                $daemon = $this->agentManager->getAgent($agentId);
                if ($daemon?->hasWorkerClient() === true && !in_array($daemon->getWorkerClient(), $this->heldStopClients, true)) {
                    continue;
                }
                $agent = $this->parseAgentId($agentId);
                $this->stopAgent($agent->type, $agent->index);
            }
            if ($this->secondStopAgents === []) {
                $this->secondStopWaveStep = self::SECOND_WAVE_AGENTS_STOPPED;
            }
            // The queued portion appends remaining stops or checks already satisfied reports.
            return;
        }

        if ($this->heldAgentsAwaitStopReport()) {
            return;
        }

        $remaining = self::SECOND_WAVE_STOPS_PER_PORTION;
        while ($remaining-- > 0 && $this->secondStopWave !== []) {
            $key = array_key_first($this->secondStopWave);
            unset($this->secondStopWave[$key]);
            $worker = $this->workers[$key] ?? null;
            if ($worker === null || $worker[WorkerConstants::FIELD_WORKER_PROCESS] !== $this->heldStopProcesses[$key]) {
                continue;
            }

            try {
                $worker[WorkerConstants::FIELD_WORKER_PROCESS]->stop($this->shutdownTimeout);
                Logger::debug("Sent stop signal to {$worker[WorkerConstants::FIELD_WORKER_TYPE]} worker "
                    . "#{$worker[WorkerConstants::FIELD_WORKER_INDEX]} in the second wave");
            } catch (Throwable $e) {
                Logger::error("Failed to stop {$worker[WorkerConstants::FIELD_WORKER_TYPE]} worker "
                    . "#{$worker[WorkerConstants::FIELD_WORKER_INDEX]}: " . $e->getMessage());
                $this->removeWorker($key, $worker[WorkerConstants::FIELD_WORKER_TYPE], $worker[WorkerConstants::FIELD_WORKER_INDEX]);
                $id = spl_object_id($worker[WorkerConstants::FIELD_WORKER_PROCESS]);
                $this->retiredWorkerProcesses[$id] = $worker;
                $this->bindRetiredWorkerProcess($id, $worker);
            }
        }
        if ($this->secondStopWave !== []) {
            $this->secondStopWork?->markReady();
        } else {
            $this->heldStopProcesses = [];
            $this->heldStopClients = [];
        }
    }

    /**
     * Whether a worker of the first wave of a stop still has its connection open, with what it sent unread.
     *
     * @return bool True while such a connection is open
     */
    private function firstStopWaveConnected(): bool
    {
        foreach ($this->clients as $client) {
            if (!$client instanceof WorkerClient) {
                continue;
            }

            if (!in_array($client, $this->heldStopClients, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a held worker still owes the report that its held agents stopped;
     * a worker whose link is gone owes nothing.
     *
     * @return bool True while a connected held worker owes a stop report
     */
    private function heldAgentsAwaitStopReport(): bool
    {
        foreach ($this->secondStopWave as $key => $agentIds) {
            $client = $this->heldStopClients[$key] ?? null;
            if ($client === null || !in_array($client, $this->clients, true)) {
                continue;
            }

            foreach ($agentIds as $agentId) {
                if ($client->awaitsStopReport($agentId)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The workers hosting an agent whose daemon stops after the other workers, with those agents.
     *
     * @return array<string, list<string>> Worker key to the ids of its agents that stop last
     */
    private function workersStoppingLast(): array
    {
        $held = [];
        foreach ($this->agentManager->getAgents() as $agentId => $agentDaemon) {
            if (!$agentDaemon->stopsAfterOtherWorkers()) {
                continue;
            }

            $workerInfo = $this->agentManager->getAgentWorkerInfo($agentId);
            if ($workerInfo === null) {
                continue;
            }

            $key = $this->buildWorkerKey($workerInfo->isMonopolistic, $workerInfo->workerIndex);
            $process = $this->workers[$key][WorkerConstants::FIELD_WORKER_PROCESS] ?? null;
            if ($process === null) {
                continue;
            }
            $link = $this->processLinks[spl_object_id($process)] ?? null;
            if (!$link?->silenceWatch()->isStopping()) {
                $held[$key][] = $agentId;
            }
        }

        return $held;
    }

    /**
     * Starts the agent a frame is addressed to, without delivering the frame.
     *
     * Being addressed is what starts an agent, so the master's delivery door keeps starting it at
     * the moment it is addressed; what it no longer does there is write the frame. A frame for an
     * agent that has not reported its start is held by the master until the report arrives
     * (HIL-629), and {@see sendSignalToAgent()} is reached only once it has.
     *
     * A start refused quietly - the freeze, or a gate that keeps the agent off this node - leaves
     * no linked record behind, and that is how the caller tells it from a start under way. An
     * agent that found no free worker while one of its type is on its way is a start under way
     * without a link: it waits for that worker - a monopolistic one raised for it (HIL-998), a
     * regular one already launched (HIL-1671) - and {@see isAgentAwaitingWorker()} says so.
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param ?AgentStartSink $immediateStartSink Synchronous reports for this call only; deferred reports use the registered sink
     * @throws AgentDaemonCreationFailedException If agent daemon cannot be created
     * @throws NoSuitableWorkerException If no suitable worker is available
     * @throws HilosException Whatever the project's agent-daemon factory raises
     */
    public function ensureAgentUp(string $agentType, ?string $agentIndex, ?AgentStartSink $immediateStartSink = null): void
    {
        $this->startAgent($agentType, $agentIndex, $immediateStartSink);
    }

    /**
     * Start agent on appropriate worker
     *
     * Agent router: selects appropriate worker and starts agent.
     * For monopolistic agents, uses monopolistic worker.
     * For regular agents, uses regular worker (load balancing).
     *
     * An ordinary start carries no placement sanction, so a cluster-wide agent whose node the
     * policy picks ({@see AgentPlacement::POLICY}) comes up here only on the leader; the
     * placement path reaches the same start through {@see executePlacement()}.
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index (optional)
     * @param ?AgentStartSink $immediateStartSink Synchronous reports for this call only; deferred reports use the registered sink
     * @throws AgentDaemonCreationFailedException If agent daemon cannot be created
     * @throws NoSuitableWorkerException If no suitable worker is available
     * @throws HilosException Whatever the project's agent-daemon factory raises
     */
    protected function startAgent(string $agentType, ?string $agentIndex = null, ?AgentStartSink $immediateStartSink = null): void
    {
        $this->startAgentInternal($agentType, $agentIndex, false, immediateStartSink: $immediateStartSink);
    }

    /**
     * The start every entry point shares, retaining placement sanction and the origin of freeze replays.
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index (optional)
     * @param bool $placedByLeader True when this node hosts the agent because placement said so
     * @param ?int $preferredWorkerId Worker to hand it back to when that worker is still able to take it
     * @param bool $seatFromQueue True only for the queue's own seat, which takes any free worker
     * @param bool $protectedModeReplay True only when replaying the freeze's remembered set
     * @param ?PlacementId $placementId Exact local order that sanctioned this start
     * @param ?AgentStartSink $immediateStartSink Synchronous reports for this call only; deferred reports use the registered sink
     * @throws AgentDaemonCreationFailedException If agent daemon cannot be created
     * @throws NoSuitableWorkerException If no suitable worker is available
     * @throws HilosException Whatever the project's agent-daemon factory raises
     */
    private function startAgentInternal(
        string $agentType,
        ?string $agentIndex,
        bool $placedByLeader,
        ?int $preferredWorkerId = null,
        bool $seatFromQueue = false,
        bool $protectedModeReplay = false,
        ?AgentStartSink $immediateStartSink = null,
        ?PlacementId $placementId = null,
    ): void {
        $agentId = $this->buildAgentId($agentType, $agentIndex);
        $placement = Hilos::$cluster?->placement();
        if ($placementId !== null && !$placementId->equals($placement?->localPlacementId($agentId))) {
            return;
        }
        if (!$placedByLeader && $this->awaitsSignalPlacement($agentId)) {
            return;
        }
        if ($protectedModeReplay && $placement !== null && $this->isPolicyPlacement($agentType) && $placementId === null) {
            return;
        }
        $visits = $agentId === HilosAgentType::HILOS_ANALYTICS_VISITS;
        if ($visits && $this->visitRestoreRequired
            && ($this->visitRestore === null || ($this->visitRestore->freezeId === null) !== ($placementId === null))) {
            return;
        }

        // Check if agent already exists and is linked
        $agentExisted = $this->agentManager->hasAgent($agentId);
        if ($agentExisted) {
            $agentDaemon = $this->agentManager->getAgent($agentId);
            if ($agentDaemon !== null && $agentDaemon->hasWorkerClient()) {
                return; // Agent already running and linked to worker
            }
        }

        // A worker is already on order for this agent: its start is under way, and a second frame
        // addressed to it neither orders another nor counts as a refusal (HIL-998)
        if (isset($this->agentsAwaitingWorker[$agentId])) {
            return;
        }

        // A worker handles stop before a later start on its link, but an agent placed on a
        // different worker could report its old stop after the new instance was registered.
        // Keep the start out of the roster until that report or the link's departure, and the
        // writes read before it are handed on. The same holds for an agent that stopped unasked,
        // and for one that was lost with its worker, whose link - gone from the clients by then -
        // is the one noted for it. Once recorded, only the advance pass ends this wait: it
        // reports a gate's quiet refusal.
        $awaiting = $this->agentsAwaitingStopReport[$agentId] ?? null;
        $awaitedWorker = $awaiting?->awaitedWorker;
        if ($awaitedWorker === null) {
            $lost = $this->lostAgentLinks[$agentId] ?? null;
            if ($lost !== null && $this->stopReportHolds($lost, $agentId)) {
                $awaitedWorker = $lost;
            }
        }
        if ($awaitedWorker === null) {
            foreach ($this->clients as $client) {
                if ($client instanceof WorkerClient && $this->stopReportHolds($client, $agentId)) {
                    $awaitedWorker = $client;
                    break;
                }
            }
        }

        if ($awaitedWorker !== null) {
            if ($awaiting !== null && $placementId !== null && !$placementId->equals($awaiting->placementId)) {
                $awaiting->awaitedWorker->discardRestartPageMirrors($agentId);
            }
            $next = new AwaitingStopReportStart(
                $agentId,
                $agentType,
                $agentIndex,
                $placedByLeader || ($awaiting?->placedByLeader ?? false),
                $awaiting?->preferredWorkerId ?? $preferredWorkerId,
                $awaitedWorker->getWorkerId(),
                $awaitedWorker,
                $protectedModeReplay || ($placementId === null && ($awaiting?->protectedModeReplay ?? false)),
                $placementId ?? $awaiting?->placementId,
            );
            $this->agentsAwaitingStopReport[$agentId] = $next;
            $this->stopReportWaiters[spl_object_id($awaitedWorker)][$agentId] = $next;
            if (isset($this->stopReportPending[$agentId])) {
                $this->stopReportPending[$agentId] = $next;
            }
            if ($next->protectedModeReplay) {
                $this->protectedModeWaitingReplays[$agentId] = new FrozenAgentPlacement(
                    $this->parseAgentId($agentId),
                    $next->preferredWorkerId,
                    $next->placementId,
                );
            }
            $this->agentHoldWake?->__invoke($agentId);

            return;
        }

        if ($placementId !== null && $placement?->isLocalPlacementCurrent($agentId, $placementId) !== true) {
            $placement?->stopRejectedLocalStart($agentType, $agentIndex, $placementId);
            return;
        }

        // Protected-mode freeze gate: while the node is frozen only the initiator agent may
        // start, so an inbound signal cannot revive an agent the freeze just stopped. It sits
        // here, above the temporary record, because a freeze refuses everyone alike - unlike the
        // placement gate below, which refuses only this node and therefore has to leave the
        // record the way a later promotion or placement expects to find it.
        if ($this->protectedModeRefusesStart($agentType, $agentIndex)) {
            Logger::debug("Agent {$agentId} not started: protected mode holds the node");
            return;
        }

        // Cluster probe gate: a probe is a test instrument of a cluster stand, and it starts
        // only on a clustered node of a non-production environment (HIL-1211). Anywhere else a
        // project listing it simply does not run it - on one node, on its own Playwright stand
        // and in production alike - so it is passed over here quietly, above the temporary
        // record and without a failure card. A per-node replica meets this gate too, since its
        // start comes through here.
        if (
            ClusterProbe::isProbe(AgentRegistry::workerClass(Hilos::appClass()::AGENTS[$agentType] ?? null))
            && !ClusterProbe::mayRunHere()
        ) {
            Logger::debug("Agent {$agentId} not started: a cluster probe starts only on a clustered node of a non-production environment");
            return;
        }

        // Create agent daemon if it doesn't exist (temporary, will be linked to worker below)
        if (!$this->agentManager->hasAgent($agentId)) {
            // Create agent daemon with dummy worker info (will be updated when linked)
            $this->agentManager->createAndAddAgent($agentType, $agentIndex, self::UNLINKED_WORKER_INDEX, false);
        }

        $agentDaemon = $this->agentManager->getAgent($agentId)
            ?? throw new AgentDaemonCreationFailedException($agentType, $agentIndex);

        // Placement gate: the registry's two axes decide whether this node may host the agent.
        // An every-node replica starts anywhere; a leader-hosted cluster singleton starts only
        // where leadership sits; a policy-placed cluster singleton starts only where placement
        // put it, which keeps "exactly one cluster-wide" a mechanism rather than a convention
        // the callers are trusted to observe. Standalone nodes are always the leader, so this
        // is a no-op off-cluster.
        $registryEntry = Hilos::appClass()::AGENTS[$agentType] ?? null;
        if (AgentRegistry::scope($registryEntry) === AgentScope::CLUSTER && !$this->amClusterLeader()) {
            $placedByPolicy = $this->needsPlacementOrder($agentType);
            if (!$placedByPolicy || !$placedByLeader) {
                // Roll back the temporary record so a later promotion starts it cleanly.
                if (!$agentExisted) {
                    $this->agentManager->removeAgent($agentId);
                }
                Logger::debug($placedByPolicy
                    ? "Agent {$agentId} not started: a cluster-wide agent placed by policy starts only where the leader placed it"
                    : "Agent {$agentId} not started: node is not the cluster leader");
                return;
            }
        }

        // RT-claim gate: an agent refused the truth source it claimed does not come up here again
        // (HIL-696). Below the placement gate and above the worker pick, because it answers the
        // same shape of question — may THIS node host it — and rolls the temporary record back
        // the same way, so the refusal narrows to this node and leaves the agent placeable
        // wherever the right actually belongs.
        if ($this->rtClaimRefusesStart($agentType, $agentIndex)) {
            if (!$agentExisted) {
                $this->agentManager->removeAgent($agentId);
            }
            Logger::debug("Agent {$agentId} not started: an RT collection it claims is owned on another node");
            return;
        }

        // Select appropriate worker. While agents wait in the queue, the free monopolistic workers
        // are theirs first: a direct start takes one only while more are free than wait, and
        // otherwise finds none and orders its own below, joining the tail - it never takes the
        // worker a waiting agent was raised for. The queue's own seat takes any free one.
        $workerClient = null;
        if ($agentDaemon->requiresMonopolisticProcess() && !$seatFromQueue) {
            $free = $this->freeMonopolisticWorkerCount();
            $waiting = $this->workerWaitCounts[WorkerConstants::TYPE_MONOPOLISTIC];
            if ($free > $waiting) {
                $workerClient = $this->selectWorkerForAgent(true, $preferredWorkerId);
            } elseif ($free > 0) {
                Logger::info("Monopolistic pool: agent {$agentId} leaves {$free} free worker(s) to {$waiting} waiting agent(s) and orders its own");
            }
        } else {
            $workerClient = $this->selectWorkerForAgent(
                $agentDaemon->requiresMonopolisticProcess(),
                $preferredWorkerId,
            );
        }

        // No suitable worker: a monopolistic agent orders one and waits for it (HIL-998), and a
        // regular agent waits for a launched worker to connect or become available,
        // both keeping the temporary record - it is an agent somebody asked to run.
        // Anything else rolls the record back the way the two gates above do, so the refusal
        // leaves no agent behind that nobody was ever asked to run (HIL-999)
        if ($workerClient === null) {
            $requiresMonopolistic = $agentDaemon->requiresMonopolisticProcess();
            if ($this->mayGrowMonopolisticPoolFor($agentDaemon, $agentIndex)) {
                try {
                    $this->startWorker(true);
                    $this->awaitWorkerFor($agentId, $agentType, $agentIndex, $placedByLeader, true, $placementId, $protectedModeReplay);
                    Logger::info("Monopolistic pool: worker ordered for agent {$agentId}");

                    return;
                } catch (CouldNotStartException | FailedToSetNonBlockingException $e) {
                    // A launch that fails now will fail on a retry too: refused like a shortage
                    Logger::error("Monopolistic pool: worker for agent {$agentId} could not be launched: {$e->getMessage()}");
                }
            } elseif ($requiresMonopolistic && $agentIndex !== null) {
                Logger::error("Agent {$agentId} is monopolistic and indexed: the pool does not grow one worker per instance");
            } elseif (!$requiresMonopolistic && $this->regularWorkerExpected()) {
                $this->awaitWorkerFor($agentId, $agentType, $agentIndex, $placedByLeader, false, $placementId, $protectedModeReplay);
                Logger::info("Regular pool: agent {$agentId} waits for a regular worker to become available");

                return;
            }

            if (!$agentExisted) {
                $this->agentManager->removeAgent($agentId);
            }

            throw new NoSuitableWorkerException($this->workerTypeName($requiresMonopolistic), $requiresMonopolistic);
        }

        if ($placementId !== null && $placement?->isLocalPlacementCurrent($agentId, $placementId) !== true) {
            $placement?->stopRejectedLocalStart($agentType, $agentIndex, $placementId);
            if (!$agentExisted && $this->agentManager->getAgent($agentId) === $agentDaemon) {
                $this->agentManager->removeAgent($agentId);
            }
            return;
        }

        $masterStart = null;
        if ($visits && Hilos::$cluster !== null) {
            try {
                $masterStart = Hilos::$cluster->isEnabled()
                    ? Hilos::$cluster->localStart()
                    : ($this->standaloneVisitStart ??= RandomHelper::secureHex(self::VISIT_START_BYTES));
            } catch (RandomException $failure) {
                throw new InvalidFormatException('Cannot label the visit dispatch', previous: $failure);
            }
        }

        // Update agent daemon mapping with actual worker info
        $this->agentManager->removeAgent($agentId);
        $this->agentManager->addAgent($agentId, $agentDaemon, $workerClient->getWorkerIndex(), $workerClient->isMonopolistic());

        // Link agent daemon to selected worker
        $agentDaemon->setWorkerClient($workerClient);
        Hilos::$cluster?->protectedModeEntryGate()?->noteRosterChanged();

        // Send agent_start with live keys from this node's sockets and the cluster index:
        // the agent coming up may strike rows left by tabs that closed while it was down,
        // but must keep rows for browsers attached to another master (HIL-664, HIL-1304).
        $liveAcceptKeys = $this->liveConnectionRoster?->liveAcceptKeys() ?? [];
        $startSequence = ++$this->agentStartSequence;
        if ($masterStart !== null && $placementId !== null) {
            $placement?->bindVisitDispatch($placementId, $startSequence);
        }
        $workerClient->sendAgentStart(
            $agentType,
            $agentIndex,
            $liveAcceptKeys,
            $placementId,
            $startSequence,
            $masterStart,
            $visits ? $this->visitRestore : null,
        );
        if ($placementId !== null && $this->agentHoldWake !== null) {
            $this->signalPlacementOrders[$agentId] = $placementId;
        }
        $this->agentHoldWake?->__invoke($agentId);
    }

    /**
     * Whether an agent that found no free worker may have one raised for it (HIL-998).
     *
     * Every reason is a named one. The regular pool keeps its own maximum and its own load
     * logic, so only a monopolistic agent grows the pool. A node on its way out gains nothing
     * from a process it is about to kill. And a per-instance agent does not grow it: the pool
     * would then follow the number of entities rather than the agent types the node hosts, and
     * that is the one bound growth has. The rule sits here and not in the topology validator,
     * because monopolistic-ness is declared by the daemon instance, which the validator never
     * builds.
     *
     * An agent already waiting never gets this far - {@see startAgentInternal()} returns for it
     * before the worker pick.
     *
     * @param AgentDaemonInterface $agentDaemon Daemon of the agent that found no worker
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @return bool True when a worker may be ordered for the agent
     */
    private function mayGrowMonopolisticPoolFor(AgentDaemonInterface $agentDaemon, ?string $agentIndex): bool
    {
        return $agentDaemon->requiresMonopolisticProcess()
            && !$this->preparingShutdown
            && $agentIndex === null;
    }

    /**
     * Whether a launched regular worker is connecting, busy, or awaiting replacement.
     *
     * A declaration can take the last registered seat out of the pool. Its first fresh frame
     * wakes the same queue as a new registration. Between losing the last process and the
     * next pool sweep, the configured minimum can already promise a replacement.
     * Nothing is launched from here - the regular pool keeps its own minimum, maximum and
     * replacement of the dead in {@see ensureMinWorkers()}.
     *
     * @return bool Whether the existing regular pool may give a waiting start a seat
     */
    private function regularWorkerExpected(): bool
    {
        if ($this->preparingShutdown || $this->queuesStopping) {
            return false;
        }

        $departing = false;
        foreach ($this->workers as $worker) {
            if ($worker[WorkerConstants::FIELD_WORKER_TYPE] !== WorkerConstants::TYPE_REGULAR) {
                continue;
            }

            $process = $worker[WorkerConstants::FIELD_WORKER_PROCESS];
            $link = $this->processLinks[spl_object_id($process)] ?? null;
            if ($process->hasExited()) {
                $departing = true;
                continue;
            }
            if ($link === null) {
                return true; // Launched and still connecting.
            }
            if ($link->busy() !== null && !$link->isDeparting()) {
                return true; // Temporarily unavailable until the worker sends its next frame.
            }
            $departing = true;
        }

        return ($departing || $this->lostWorkersAwaitingReplacement !== [])
            && $this->minRegular > 0 && $this->maxRegular > 0;
    }

    /**
     * Records an agent as waiting for a worker of its type to connect (HIL-998, HIL-1671).
     *
     * One queue for both types: the wait is the same - the agent keeps its temporary record, the
     * master holds its frames, and the wait ends seated or refused by
     * {@see advanceAgentsAwaitingWorker()} - and only the worker that ends it differs.
     *
     * @param string $agentId Agent that found no worker
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param bool $placedByLeader Whether the start carried the placement sanction
     * @param bool $requiresMonopolistic Whether the agent waits for a monopolistic worker rather than a regular one
     * @param ?PlacementId $placementId Exact managed order, if any
     * @param bool $protectedModeReplay Whether this wait belongs to the freeze replay
     */
    private function awaitWorkerFor(
        string $agentId,
        string $agentType,
        ?string $agentIndex,
        bool $placedByLeader,
        bool $requiresMonopolistic,
        ?PlacementId $placementId,
        bool $protectedModeReplay,
    ): void {
        $type = $this->workerTypeName($requiresMonopolistic);
        $this->workerWaitCounts[$type]++;
        $this->workerWaitPendingCounts[$type]++;
        $this->agentsAwaitingWorker[$agentId] = new AwaitingWorkerAgent(
            $agentId,
            $agentType,
            $agentIndex,
            $placedByLeader,
            hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND + self::WORKER_CONNECT_WAIT_SECONDS,
            $requiresMonopolistic,
            $placementId,
            $protectedModeReplay,
        );
        $this->workerWaitPending[$agentId] = $this->agentsAwaitingWorker[$agentId];
        $this->workerWaitWork?->markReady();
        $this->agentHoldWake?->__invoke($agentId);
        Hilos::$cluster?->protectedModeEntryGate()?->noteRosterChanged();
    }

    /** The insertion order is also deadline order: a repeated ask never replaces its wait. */
    private function armWorkerWait(): void
    {
        $head = reset($this->agentsAwaitingWorker);
        $this->workerWaitTimer?->armAt($this->queuesStopping || $head === false ? null : $head->deadline);
        if ($this->workerWaitPending === []) {
            $this->workerWaitWork?->cancel();
        }
    }

    /**
     * @param string $agentId Wait whose exact queued probe must also be canceled
     */
    private function removeWorkerWait(string $agentId): void
    {
        $type = $this->workerTypeName($this->agentsAwaitingWorker[$agentId]->requiresMonopolistic);
        $this->workerWaitCounts[$type]--;
        if (isset($this->workerWaitPending[$agentId])) {
            $this->workerWaitPendingCounts[$type]--;
        }
        unset($this->agentsAwaitingWorker[$agentId], $this->workerWaitPending[$agentId]);
        $this->workerWaitWork?->markReady();
        Hilos::$cluster?->protectedModeEntryGate()?->noteRosterChanged();
    }

    /**
     * @param string $agentId Start whose blocked index and released probe must also be canceled
     */
    private function removeStopReportWait(string $agentId): void
    {
        $awaiting = $this->agentsAwaitingStopReport[$agentId] ?? null;
        if ($awaiting !== null) {
            $id = spl_object_id($awaiting->awaitedWorker);
            unset($this->stopReportWaiters[$id][$agentId]);
            if ($this->stopReportWaiters[$id] === []) {
                unset($this->stopReportWaiters[$id]);
            }
        }
        unset(
            $this->agentsAwaitingStopReport[$agentId],
            $this->stopReportPending[$agentId],
            $this->protectedModeWaitingReplays[$agentId],
        );
        if ($this->stopReportPending === []) {
            $this->stopReportWork?->cancel();
        }
    }

    /**
     * @param bool $isMonopolistic Whether the worker is monopolistic
     * @return string Worker type, one of the WorkerConstants::TYPE_* values
     */
    private function workerTypeName(bool $isMonopolistic): string
    {
        return $isMonopolistic ? WorkerConstants::TYPE_MONOPOLISTIC : WorkerConstants::TYPE_REGULAR;
    }

    /**
     * Takes at most one portion of FIFO probes released by a capacity or deadline fact.
     * The ordinary start repeats all gates and selection; blocked waits do not self-queue.
     *
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws RtActionsStateCollectionNullException When reporting a failed placement cannot reach the cluster registry
     * @throws EventLoopException When the next worker wait deadline cannot be armed
     */
    protected function advanceAgentsAwaitingWorker(): void
    {
        // Isolated legacy fixtures may explicitly request a pass; production is bound to the loop.
        if ($this->workerWaitWork === null) {
            $this->releaseWorkerWaitProbes();
        }
        $now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
        $remaining = self::WORKER_WAITS_PER_PORTION;
        try {
            while ($remaining-- > 0 && $this->workerWaitPending !== []) {
                $agentId = array_key_first($this->workerWaitPending);
                $awaiting = $this->workerWaitPending[$agentId];
                unset($this->workerWaitPending[$agentId]);
                $this->workerWaitPendingCounts[$this->workerTypeName($awaiting->requiresMonopolistic)]--;
                if (($this->agentsAwaitingWorker[$agentId] ?? null) !== $awaiting) {
                    continue;
                }
                if ($this->queuesStopping) {
                    $this->stopAgent($awaiting->agentType, $awaiting->agentIndex);
                } elseif ($this->selectWorkerForAgent($awaiting->requiresMonopolistic) !== null) {
                    $this->removeWorkerWait($agentId);
                    $this->seatAwaitingAgent($awaiting);
                } elseif ($awaiting->deadline <= $now) {
                    $this->removeWorkerWait($agentId);
                    $workerType = $this->workerTypeName($awaiting->requiresMonopolistic);
                    Logger::error("Agent {$agentId} waited " . self::WORKER_CONNECT_WAIT_SECONDS
                        . "s for a {$workerType} worker and did not get one");
                    $this->refuseAwaitingAgent(
                        $agentId, new NoSuitableWorkerException($workerType, $awaiting->requiresMonopolistic), $awaiting->placementId,
                    );
                }
            }
        } finally {
            $head = reset($this->agentsAwaitingWorker);
            if ($this->workerWaitPending !== [] && (
                $this->queuesStopping
                || ($head !== false && $head->deadline <= $now)
                || ($this->workerWaitPendingCounts[WorkerConstants::TYPE_REGULAR] > 0 && $this->selectWorkerForAgent(false) !== null)
                || ($this->workerWaitPendingCounts[WorkerConstants::TYPE_MONOPOLISTIC] > 0 && $this->selectWorkerForAgent(true) !== null)
            )) {
                $this->workerWaitWork?->markReady();
            } else {
                $this->workerWaitPending = [];
                $this->workerWaitPendingCounts = [WorkerConstants::TYPE_REGULAR => 0, WorkerConstants::TYPE_MONOPOLISTIC => 0];
            }
            $this->armWorkerWait();
        }
    }

    /**
     * Starts a waiting agent now that a free worker of its type exists (HIL-998, HIL-1671).
     *
     * Through the ordinary start, so every gate it passed when it asked is asked again: a node
     * that lost leadership or an RT claim in the meantime keeps the agent off it as it would have
     * then. A start that ends without a worker link was refused quietly by one of those gates -
     * quietly to the gate, not to the master: the wait ends out loud, because the frames held for
     * this agent are waiting on exactly that word (HIL-1040).
     *
     * @param AwaitingWorkerAgent $awaiting Agent to seat
     */
    private function seatAwaitingAgent(AwaitingWorkerAgent $awaiting): void
    {
        $workerType = $this->workerTypeName($awaiting->requiresMonopolistic);
        try {
            $this->startAgentInternal(
                $awaiting->agentType,
                $awaiting->agentIndex,
                $awaiting->placedByLeader,
                seatFromQueue: true,
                protectedModeReplay: $awaiting->protectedModeReplay,
                placementId: $awaiting->placementId,
            );
        } catch (Throwable $e) {
            Logger::error("Worker wait: agent {$awaiting->agentId} could not be seated on a {$workerType} worker: {$e->getMessage()}");
            $this->refuseAwaitingAgent($awaiting->agentId, $e, $awaiting->placementId);

            return;
        }

        // Still under way in a wait of its own, which answers for it when it ends
        if ($this->isAgentAwaitingStopReport($awaiting->agentId) || $this->isAgentAwaitingWorker($awaiting->agentId)) {
            return;
        }

        $agentDaemon = $this->agentManager->getAgent($awaiting->agentId);
        if ($agentDaemon === null || !$agentDaemon->hasWorkerClient()) {
            $this->reportWaitEndedWithoutStart(
                $awaiting->agentId,
                "a gate refused the start when its {$workerType} worker came free",
                recovery: $this->refrozenPlacementRecovery($awaiting->agentId, $awaiting->placementId, remember: true),
            );

            return;
        }

        Logger::info("Worker wait: agent {$awaiting->agentId} seated on {$workerType} worker"
            . " #{$agentDaemon->getWorkerClient()->getWorkerIndex()}");
    }

    /**
     * Continues starts once their old worker reports the stop, or its link closes, and the writes read before are
     * handed on.
     *
     * The ordinary start asks every current gate again. A quiet refusal must be reported to
     * the master because it may be holding frames for this start.
     */
    private function advanceAgentsAwaitingStopReport(): void
    {
        if ($this->stopReportWork === null) {
            $this->stopReportPending = $this->agentsAwaitingStopReport;
        }
        $remaining = self::STOP_REPORT_WAITS_PER_PORTION;
        try {
            while ($remaining-- > 0 && $this->stopReportPending !== []) {
                $agentId = array_key_first($this->stopReportPending);
                $awaiting = $this->stopReportPending[$agentId];
                unset($this->stopReportPending[$agentId]);
                if (($this->agentsAwaitingStopReport[$agentId] ?? null) !== $awaiting) {
                    continue;
                }
                if ($this->queuesStopping) {
                    $this->stopAgent($awaiting->agentType, $awaiting->agentIndex);
                    continue;
                }
                if ($this->stopReportHolds($awaiting->awaitedWorker, $agentId)) {
                    continue;
                }

                $this->removeStopReportWait($agentId);
                $seatedOnOriginalLink = false;
                try {
                    $this->startAgentInternal(
                        $awaiting->agentType,
                        $awaiting->agentIndex,
                        $awaiting->placedByLeader,
                        $awaiting->preferredWorkerId,
                        protectedModeReplay: $awaiting->protectedModeReplay,
                        placementId: $awaiting->placementId,
                    );
                    $agent = $this->agentManager->getAgent($agentId);
                    $seatedOnOriginalLink = $agent?->hasWorkerClient() === true && $agent->getWorkerClient() === $awaiting->awaitedWorker;
                } catch (Throwable $failure) {
                    Logger::error("Agent {$agentId} could not start after its earlier stop: {$failure->getMessage()}");
                    $this->refuseAwaitingAgent($agentId, $failure, $awaiting->placementId);

                    continue;
                } finally {
                    if (!$seatedOnOriginalLink) {
                        $awaiting->awaitedWorker->discardRestartPageMirrors($agentId);
                    }
                }

                if ($this->isAgentAwaitingStopReport($agentId) || $this->isAgentAwaitingWorker($agentId)) {
                    continue;
                }
                if ($this->agentManager->getAgent($agentId)?->hasWorkerClient() !== true) {
                    $this->reportWaitEndedWithoutStart(
                        $agentId,
                        'a gate refused the start once its earlier stop was reported',
                        recovery: $this->refrozenPlacementRecovery($agentId, $awaiting->placementId),
                    );
                }
            }
        } finally {
            if ($this->stopReportPending !== []) {
                $this->stopReportWork?->markReady();
            }
        }
    }

    /**
     * Ends a wait that produced no agent: the record goes, and the asker and the project are told
     * (HIL-998).
     *
     * The same answer a start refused for want of a worker gets (HIL-999), and at once, plus one
     * {@see MasterFailureUnit::AGENT_START} card for the project - which is what separates this
     * from the other ends of the wait: nobody asked for those, this one is a failure.
     *
     * @param string $agentId Agent whose wait ended without a worker
     * @param Throwable $failure What the start was refused with
     * @param ?PlacementId $placementId Order invalidated by the failed wait
     */
    private function refuseAwaitingAgent(string $agentId, Throwable $failure, ?PlacementId $placementId): void
    {
        $rosterEntry = $this->agentManager->getAgent($agentId);
        $recovery = $this->reportPlacementStartFailure($agentId, $placementId, $failure->getMessage());
        if ($this->agentManager->getAgent($agentId) === $rosterEntry && $rosterEntry?->hasWorkerClient() !== true
            && !$this->isAgentAwaitingWorker($agentId) && !$this->isAgentAwaitingStopReport($agentId)) {
            $this->reportWaitEndedWithoutStart($agentId, $failure->getMessage(), recovery: $recovery);
        }
        $this->reportContainedFailure(new ContainedFailure(MasterFailureUnit::AGENT_START, $agentId, $failure));
    }

    /**
     * @internal Keep physical lifetime separate from admission, the roster and the reusable worker slot.
     * @param WorkerClient $client Original link, the only one that can report this stop
     * @param int $sequence Exact visit start
     * @return Closure(): void Release after the report's preceding writes have been handed on
     */
    public function trackVisitExecution(WorkerClient $client, int $sequence): Closure
    {
        $key = $this->buildWorkerKey($client->isMonopolistic(), $client->getWorkerIndex());
        $process = $this->workers[$key][WorkerConstants::FIELD_WORKER_PROCESS] ?? null;
        // A link without an observed process can prove a stop only through its own report.
        $id = $process !== null && ($this->processLinks[spl_object_id($process)] ?? null) === $client
            ? spl_object_id($process) : -$sequence;
        $this->visitExecutions[$id] = $sequence;
        return function () use ($id, $sequence): void {
            if (($this->visitExecutions[$id] ?? null) === $sequence) {
                $this->endVisitExecution($id);
            }
        };
    }

    /** @return ProtectedModeFreezeStore This master's file state, shared by bootstrap and the local phase executor */
    public function protectedModeFreezeStore(): ProtectedModeFreezeStore
    {
        return $this->freezeStore ??= new ProtectedModeFreezeStore();
    }

    /**
     * Bootstrap and a descriptor installed without a new walk also owe this check.
     *
     * @param VisitRestoreMark $mark Newly installed restore, possibly unidentified
     */
    public function expectVisitRestore(VisitRestoreMark $mark): void
    {
        $this->visitRestoreRequired = true;
        $this->visitRestore = $mark->round;
    }

    /**
     * @internal Called only on a timely installed report for the current placement and IPC.
     * @param WorkerVisitDispatch $dispatch Dispatch that installed the new writer
     */
    public function settleVisitRestore(WorkerVisitDispatch $dispatch): void
    {
        if ($dispatch->restore !== null && $dispatch->restore === $this->visitRestore) {
            $this->visitRestore = null;
            $this->visitRestoreRequired = false;
        }
    }

    /** @return int Roster epoch captured by a visit claim through its final settlement */
    public function visitClaimEpoch(): int
    {
        return $this->protectedModeRosterEpoch;
    }

    /**
     * @internal Placement confirmation is checked separately before acting on this execution.
     * @param WorkerClient $client Original IPC
     * @param WorkerVisitDispatch $dispatch Execution linked to that worker
     * @return bool Whether the local claim still belongs to this launch and roster round
     * @throws EnvException When the cluster mode cannot be read
     */
    public function retainsVisitExecution(WorkerClient $client, WorkerVisitDispatch $dispatch): bool
    {
        if ($dispatch->claimEpoch !== $this->protectedModeRosterEpoch || $this->preparingShutdown || $this->queuesStopping
            || $dispatch->restore !== $this->visitRestore || ($this->visitRestoreRequired && $dispatch->restore === null)
            || ($this->registeredClients[spl_object_id($client)] ?? null) !== $client->getWorkerIndex()
            || Hilos::$cluster === null || !$this->allowsPlacementRecovery(HilosAgentType::HILOS_ANALYTICS_VISITS, null)) {
            return false;
        }
        if (!Hilos::$cluster->isEnabled()) {
            return $dispatch->placementId === null && $this->standaloneVisitStart === $dispatch->masterStart;
        }
        return $dispatch->masterStart === Hilos::$cluster->localStart() && $dispatch->placementId !== null
            && Hilos::$cluster->placement()?->retainsVisitOrder($dispatch->placementId) === true;
    }

    /** Sample supersession before another placement fact can overtake this one. */
    private function wakeVisitSettlement(): void
    {
        if ($this->visitExecutions !== []) {
            $agent = $this->agentManager->getAgent(HilosAgentType::HILOS_ANALYTICS_VISITS);
            if ($agent?->hasWorkerClient()) {
                $agent->getWorkerClient()->noteVisitPlacementChanged();
            }
        }
    }

    /**
     * @param string $agentId Agent that still owns the worker start
     * @param PlacementId $placementId Order attached to the worker request
     * @return bool Whether this exact start can take effect on the master
     */
    public function acceptsPlacementStartReport(string $agentId, PlacementId $placementId): bool
    {
        $agent = $this->parseAgentId($agentId);

        return $this->allowsPlacementRecovery($agent->type, $agent->index)
            && Hilos::$cluster?->placement()?->isLocalPlacementCurrent($agentId, $placementId) === true;
    }

    /**
     * Stops the same linked instance whose start report was refused. A refreeze can replay it again.
     *
     * @param string $agentId Agent that still owns the worker link
     * @param PlacementId $placementId Order attached to the refused report
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    public function rejectPlacementStartReport(string $agentId, PlacementId $placementId): void
    {
        $agent = $this->parseAgentId($agentId);
        $placement = Hilos::$cluster?->placement();
        if ($placement?->isLocalPlacementCurrent($agentId, $placementId) === true
            && $this->protectedModeRefusesStart($agent->type, $agent->index) && !$this->rtClaimRefusesStart($agent->type, $agent->index)) {
            $placement->beginLocalPlacementRecovery($agentId, $placementId);
            $this->rememberInterruptedPlacement($agentId, $placementId);
            $this->stopAgent($agent->type, $agent->index);
            return;
        }
        if ($placement !== null) {
            $placement->stopRejectedLocalStart($agent->type, $agent->index, $placementId);
        } else {
            $this->stopAgent($agent->type, $agent->index);
        }
    }

    /**
     * @param WorkerClient $client Actual link reporting a managed start without a roster entry
     * @param AgentId $agent Address reported by the link
     * @param PlacementId $placementId Order attached to that worker request
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When a native stop deadline cannot be armed
     */
    public function stopOrphanedPlacement(WorkerClient $client, AgentId $agent, PlacementId $placementId): void
    {
        $placement = Hilos::$cluster?->placement();
        if ($placement === null) {
            $client->sendAgentStop($agent->type, $agent->index);
            return;
        }
        $agentId = $this->buildAgentId($agent->type, $agent->index);
        $placement->stopRejectedLocalStart($agent->type, $agent->index, $placementId,
            function (Closure $stopped) use ($client, $agent, $agentId): void {
                if (!$this->stopReportHolds($client, $agentId)) {
                    $client->sendAgentStop($agent->type, $agent->index);
                }
                $this->completeWorkerStopOnLink($agentId, spl_object_id($client), $stopped);
            },
        );
    }

    /**
     * @param string $agentId Agent that still owns the worker start
     * @param PlacementId $placementId Order attached to the worker request
     * @param ?AgentDaemonInterface $execution Exact roster execution reporting on its worker link
     * @param ?string $keptPageMirrorGeneration Original generation when KEEP continued on that link
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws EventLoopException When a live restart caller deadline cannot be canceled
     */
    public function reportPlacementWorkerStarted(
        string $agentId, PlacementId $placementId, ?AgentDaemonInterface $execution = null, ?string $keptPageMirrorGeneration = null,
    ): void {
        if ($this->acceptsPlacementStartReport($agentId, $placementId)) {
            $agent = $this->parseAgentId($agentId);
            Hilos::$cluster?->placement()?->noteAgentStarted(
                $agent->type, $agent->index, placementId: $placementId, afterWrites: $this->agentManager->afterStreamedWrites(...),
                execution: $execution, keptPageMirrorGeneration: $keptPageMirrorGeneration,
            );
        }
    }

    /**
     * Finishes an exact failed start while its placement and the gates still permit the attempt.
     *
     * @param string $agentId Agent that was starting
     * @param ?PlacementId $placementId Managed order, if any
     * @param string $reason Reason supplied by the wait or worker
     * @param ?Closure(Closure): void $afterWrites Schedules the hosting fact and exact outcome after cleanup and local writes
     * @return ?PlacementRecovery Live replay obligation captured before forgetting the hosted order
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    public function reportPlacementStartFailure(
        string $agentId,
        ?PlacementId $placementId,
        string $reason,
        ?Closure $afterWrites = null,
    ): ?PlacementRecovery {
        $placement = Hilos::$cluster?->placement();
        if ($placementId === null || !$placementId->equals($placement?->localPlacementId($agentId))) {
            return null;
        }
        unset($this->signalPlacementOrders[$agentId]);
        $agent = $this->parseAgentId($agentId);
        if ($this->rtClaimRefusesStart($agent->type, $agent->index)) {
            $placement->cancelPlacementRecovery($agentId);
            $placement->discardLocalStart($agentId, $placementId, $afterWrites);
            return null;
        }
        if (!$placement->isLocalPlacementCurrent($agentId, $placementId)) {
            $placement->discardLocalStart($agentId, $placementId, $afterWrites);
            return $placement->placementRecovery($agentId);
        }
        if ($this->protectedModeRefusesStart($agent->type, $agent->index)) {
            return $this->refrozenPlacementRecovery($agentId, $placementId, remember: true);
        }

        $recovery = $placement->placementRecovery($agentId);
        $placement->noteAgentStartFailed($agent->type, $agent->index, $reason, placementId: $placementId, afterWrites: $afterWrites);

        return $recovery;
    }

    /**
     * @param string $agentId Agent whose wait was interrupted
     * @param ?PlacementId $placementId Exact order kept by the wait
     * @param bool $remember Whether the freeze still needs to retain the interrupted start for its next lift
     * @return ?PlacementRecovery Live recovery that survives this freeze
     */
    private function refrozenPlacementRecovery(string $agentId, ?PlacementId $placementId, bool $remember = false): ?PlacementRecovery
    {
        $placement = Hilos::$cluster?->placement();
        if ($placementId === null || $placement === null) {
            return null;
        }
        $agent = $this->parseAgentId($agentId);
        if ($this->rtClaimRefusesStart($agent->type, $agent->index)) {
            return null;
        }
        if (!$placement->isLocalPlacementCurrent($agentId, $placementId)) {
            return $placement->placementRecovery($agentId);
        }
        if (!$this->protectedModeRefusesStart($agent->type, $agent->index)) {
            return null;
        }

        if ($remember) {
            $this->rememberInterruptedPlacement($agentId, $placementId);
        }
        $recovery = $placement->placementRecovery($agentId);

        return $recovery === null || $placement->isPlacementRecoveryCanceled($agentId, $recovery) ? null : $recovery;
    }

    /**
     * @param string $agentId Agent interrupted before its worker reported a start
     * @param PlacementId $placementId Order kept for the next lift
     */
    private function rememberInterruptedPlacement(string $agentId, PlacementId $placementId): void
    {
        Hilos::$cluster?->placement()?->suspendLocalPlacement($agentId, $placementId);
        $agent = $this->parseAgentId($agentId);
        $this->protectedModeStoppedAgents[] = new FrozenAgentPlacement(
            $agent, $this->agentManager->getAgentWorkerId($agentId), $placementId,
        );
    }

    /**
     * Tells the master that a wait for a worker ended and the agent will not start.
     *
     * EVERY way out of that wait comes through here, because the frames the master holds for a
     * starting agent end on a fact and on nothing else since HIL-1040: a wait that simply stopped
     * being would leave a page loading and an operator's command unanswered for as long as the
     * process lives. Before that they ran out on a six-second ceiling, which is why three of these
     * ways out used to be able to say nothing at all.
     *
     * Reported as a start that failed, which drops the master's record and answers those frames in
     * the words of a start refused on this node. The record is the temporary one
     * {@see startAgentInternal()} writes for a waiting agent and is linked to no worker, so there
     * is no live agent for the drop to take away.
     *
     * A refusal that cannot be named is written and swallowed: the record is gone by then, nothing
     * is left to unwind, and raising here would take the loop down over a frame nobody can be told
     * about. That frame is stranded, and this line is the only account of it there will be.
     *
     * @param string $agentId Agent whose wait ended without a start
     * @param string $reason Why it will not start, as the master reports it on
     * @param ?AgentStartSink $immediateStartSink Synchronous reports for this call only; deferred reports use the registered sink
     * @param ?PlacementRecovery $recovery Replay obligation that survives this failed wait
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    private function reportWaitEndedWithoutStart(
        string $agentId,
        string $reason,
        ?AgentStartSink $immediateStartSink = null,
        ?PlacementRecovery $recovery = null,
    ): void {
        $this->refuseAgentRecovery($agentId);
        try {
            $this->agentManager->reportAgentStartFailed($agentId, $reason, $immediateStartSink, $recovery);
        } catch (InvalidArgumentException $failure) {
            Logger::error("Worker wait: the end of agent {$agentId}'s wait"
                . " could not be answered: {$failure->getMessage()}");
        }
    }

    /**
     * Whether an agent is waiting for a worker of its type to connect (HIL-998, HIL-1671).
     *
     * A start under way like one whose worker has not reported yet: the master holds frames
     * addressed to it instead of delivering them, and a freeze counts it as still starting.
     *
     * @param string $agentId Agent id
     * @return bool True while the agent waits for its worker
     */
    public function isAgentAwaitingWorker(string $agentId): bool
    {
        return isset($this->agentsAwaitingWorker[$agentId]);
    }

    /**
     * @param string $agentId Agent id
     * @return bool Whether its next start awaits the earlier worker stop report
     */
    public function isAgentAwaitingStopReport(string $agentId): bool
    {
        return isset($this->agentsAwaitingStopReport[$agentId]);
    }

    /**
     * @param string $agentType Agent type whose start is addressed to this node
     * @return bool Whether starting it here requires the cluster leader's placement order
     */
    public function needsPlacementOrder(string $agentType): bool
    {
        return $this->isPolicyPlacement($agentType) && !$this->amClusterLeader();
    }

    /**
     * @param string $agentType Agent type being placed
     * @return bool Whether its cluster host is chosen by policy
     */
    private function isPolicyPlacement(string $agentType): bool
    {
        $registryEntry = Hilos::appClass()::AGENTS[$agentType] ?? null;
        return AgentRegistry::scope($registryEntry) === AgentScope::CLUSTER
            && AgentRegistry::placement($registryEntry) === AgentPlacement::POLICY;
    }

    /**
     * @param string $agentType Declared type of the signal's destination
     * @return ?ClusterPlacement Master's managed placement owner for this type
     */
    private function signalPlacement(string $agentType): ?ClusterPlacement
    {
        return $this->isPolicyPlacement($agentType) ? Hilos::$cluster?->placement() : null;
    }

    /**
     * @param AgentAddressedDestination $destination Published address selected for this signal
     * @param SignalDTO $signal Original routed envelope
     * @return AgentAddressedDestination Reported local worker, unresolved older remote order, or the published route
     */
    public function confirmedSignalDestination(AgentAddressedDestination $destination, SignalDTO $signal): AgentAddressedDestination
    {
        if ($destination instanceof AgentDestination || $signal->signalType->getType() !== SignalTypeConstants::AGENT_SIGNAL
            || !Hilos::$sr?->isPlacementDestination($destination)) {
            return $destination;
        }
        $agentId = $this->buildAgentId($destination->agentType, $destination->agentIndex);
        if ($this->confirmedSignalOrder($agentId) !== null) {
            return new AgentDestination($destination->agentType, $destination->agentIndex);
        }
        if ($destination instanceof RemoteAgentDestination) {
            return $this->confirmedRemoteSignalDestination($agentId, $destination)
                ?? new UnknownAgentDestination($destination->agentType, $destination->agentIndex);
        }
        return $destination;
    }

    /**
     * @param string $agentId Address whose last local order may already have left hosted placement
     * @param RemoteAgentDestination $destination Remote route selected by placement
     * @return ?RemoteAgentDestination Published replacement worker, or the ordinary route when no local order binds the signal
     */
    private function confirmedRemoteSignalDestination(string $agentId, RemoteAgentDestination $destination): ?RemoteAgentDestination
    {
        $placement = $this->signalPlacement($destination->agentType);
        $local = $placement?->localPlacementId($agentId);
        $previous = ($this->agentRecoveries[$agentId] ?? null)?->admittedOrder ?? $this->signalPlacementOrders[$agentId] ?? null;
        if ($local === null && $previous === null) {
            return $destination;
        }
        $node = $placement?->publishedRemoteHost($agentId);
        $remote = $node === null ? null : $placement->confirmedWorkerOrder($agentId, $node);
        if ($remote === null || ($local !== null && !$local->precedes($remote)) || ($previous !== null && !$previous->precedes($remote))) {
            return null;
        }
        return $node === $destination->nodeId ? $destination : new RemoteAgentDestination($node, $destination->agentType, $destination->agentIndex);
    }

    /** @param string $agentId Address of a signal joining the local placement wait */
    public function retainSignalPlacementOrder(string $agentId): void
    {
        $order = ($this->agentRecoveries[$agentId] ?? null)?->admittedOrder;
        if ($order !== null) {
            $this->signalPlacementOrders[$agentId] = $order;
        }
    }

    /**
     * @param string $agentId Local AGENT_SIGNAL address
     * @return bool Whether a started roster still needs current worker confirmation before IPC admission
     */
    public function waitsForSignalWorker(string $agentId): bool
    {
        return $this->signalPlacement($this->parseAgentId($agentId)->type) !== null
            && $this->agentManager->isAgentStarted($agentId)
            && ($this->confirmedSignalOrder($agentId) === null || $this->signalPlacementWaitsForStop($agentId));
    }

    /** @param string $agentId Address with no remaining startup holds, after a placement or hold change */
    public function retireSignalPlacementOrder(string $agentId): void
    {
        if (isset($this->signalPlacementOrders[$agentId]) && !$this->signalPlacementWaitsForStop($agentId)
            && $this->signalPlacement($this->parseAgentId($agentId)->type)?->localPlacementId($agentId) === null) {
            unset($this->signalPlacementOrders[$agentId]);
        }
        if (($this->agentRecoveries[$agentId] ?? null)?->head() === null) {
            Hilos::$cluster?->placement()?->retireSignalStartWait($agentId);
        }
    }

    /**
     * @param string $agentId Address selected for a local signal
     * @return ?PlacementId Worker-confirmed local order, including one ahead of the published view
     */
    private function confirmedSignalOrder(string $agentId): ?PlacementId
    {
        $placement = $this->signalPlacement($this->parseAgentId($agentId)->type);
        $order = $placement?->confirmedLocalWorkerOrder($agentId);
        if ($order === null || !$this->agentManager->isAgentStarted($agentId)) {
            return null;
        }
        $holder = $this->agentManager->getAgent($agentId);
        return $holder?->hasWorkerClient() === true && $holder->getWorkerClient()->isRegistered()
            ? $order : null;
    }

    /**
     * @param string $agentId Address whose old IPC may still own the roster or a stop barrier
     * @return bool Whether a placement request or a local signal start must wait for the departing instance
     */
    public function signalPlacementWaitsForStop(string $agentId): bool
    {
        $agent = $this->parseAgentId($agentId);
        $placement = $this->signalPlacement($agent->type);
        if ($placement === null) {
            return false;
        }
        if (isset($this->lostAgentLinks[$agentId]) || $placement->hasPendingLocalStop($agentId)) {
            return true;
        }
        if ($placement->localPlacementId($agentId) === null && !isset($this->agentRecoveries[$agentId])) {
            return false;
        }
        $holder = $this->agentManager->getAgent($agentId);
        return $holder?->hasWorkerClient() === true && $holder->getWorkerClient()->isDeparting();
    }

    /**
     * @param string $agentId Address of a new AGENT_SIGNAL
     * @return bool Whether its placement demand is already waiting for a stop or a hosted order
     */
    public function signalPlacementAskWaits(string $agentId): bool
    {
        $placement = $this->signalPlacement($this->parseAgentId($agentId)->type);
        $previous = ($this->agentRecoveries[$agentId] ?? null)?->admittedOrder ?? $this->signalPlacementOrders[$agentId] ?? null;
        return $this->signalPlacementWaitsForStop($agentId) || $placement?->localPlacementId($agentId) !== null
            || ($previous !== null && $placement?->awaitsAnnouncedSignalStart($agentId, $previous) === true);
    }

    /**
     * @param string $agentId Address whose earlier confirmed IPC admissions are being recovered
     * @param bool $agentSignal Whether this admission also follows a hosted or recently stopped signal order
     * @return bool Whether a fresh signal shares a managed restart at this address
     */
    public function awaitsSignalPlacement(string $agentId, bool $agentSignal = false): bool
    {
        $placement = $this->signalPlacement($this->parseAgentId($agentId)->type);
        return $placement !== null && (isset($this->agentRecoveries[$agentId]) || isset($this->agentAdmissions[$agentId])
            || $this->signalPlacementWaitsForStop($agentId)
            || ($agentSignal && (isset($this->signalPlacementOrders[$agentId]) || $placement->localPlacementId($agentId) !== null)));
    }

    /**
     * @param AgentDestination $destination Local agent that has not reported its start
     * @param string $signalType Type of the addressed envelope
     * @return ?LocalSignalWait Worker-side reason to hold the signal, absent when ordinary start handling applies
     */
    public function localSignalWait(AgentDestination $destination, string $signalType): ?LocalSignalWait
    {
        if ($signalType === SignalTypeConstants::CONNECTION_CLOSE
            && $this->awaitsProtectedModeResume($destination->agentType, $destination->agentIndex)) {
            return LocalSignalWait::ProtectedResume;
        }
        $agentId = $this->buildAgentId($destination->agentType, $destination->agentIndex);
        if ($this->awaitsSignalPlacement($agentId, $signalType === SignalTypeConstants::AGENT_SIGNAL)
            && $this->allowsPlacementRecovery($destination->agentType, $destination->agentIndex)) {
            return LocalSignalWait::Placement;
        }
        return null;
    }

    /**
     * Records that the leader refused this agent the RT right it claimed here (HIL-696).
     *
     * Only the mark; the agent itself comes down through the ordinary revoke the leader orders
     * with a stop frame. Marked separately from that stop, and before it, so the agent cannot be
     * started again in the window between the two.
     *
     * @param string $agentType Agent type whose claim was refused
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     */
    public function refuseRtClaim(string $agentType, ?string $agentIndex): void
    {
        $agentId = $this->buildAgentId($agentType, $agentIndex);
        $this->rtClaimRefused[$agentId] = true;
        Hilos::$cluster?->placement()?->cancelPlacementRecovery($agentId);
    }

    /**
     * Whether a refused RT claim keeps this agent from starting on this node (HIL-696).
     *
     * A pure read of the set, with no state of its own, and it never opens again on its own: the
     * declaration that put two owners on one collection is a configuration a person changes, and
     * an automatic reopening would be a flap between the two nodes rather than a fix. The mark
     * dies with the process, and if the declaration is still wrong the leader says so again.
     *
     * @param string $agentType Agent type asking to start
     * @param ?string $agentIndex Agent index asking to start, or null for a singleton
     * @return bool True when this node was refused the right this agent needs
     */
    private function rtClaimRefusesStart(string $agentType, ?string $agentIndex): bool
    {
        return isset($this->rtClaimRefused[$this->buildAgentId($agentType, $agentIndex)]);
    }

    /**
     * @param string $agentType Addressed agent type
     * @param ?string $agentIndex Addressed instance, or null for a singleton
     * @return bool Whether this node can admit an ordinary frame to replay recovery now
     */
    public function allowsPlacementRecovery(string $agentType, ?string $agentIndex): bool
    {
        return !$this->protectedModeRefusesStart($agentType, $agentIndex) && !$this->rtClaimRefusesStart($agentType, $agentIndex);
    }

    /**
     * Whether the local node currently holds cluster leadership.
     *
     * Off-cluster the facade reports the node as its own leader, so this is true for
     * a standalone daemon. A failure reading the leadership seam must not block agent
     * start on a single-node daemon, so it is treated as leader (the same defensive
     * stance the daemon takes when resolving its lifecycle phase).
     *
     * @return bool True when the node is the leader, cluster mode is off, or leadership is unreadable
     */
    private function amClusterLeader(): bool
    {
        try {
            return Hilos::$cluster?->amLeader() ?? true;
        } catch (Throwable $e) {
            Logger::error("Cluster leadership unavailable, assuming standalone leader: {$e->getMessage()}");
            return true;
        }
    }

    /**
     * Whether the protected-mode freeze refuses to let this agent start right now.
     *
     * A pure read of the freeze row, with no state of its own: the gate opens again the
     * moment the phase returns to inactive, even if the resume that follows the lift fails.
     * Every non-inactive phase holds except the verification window - a follower stands on
     * activating until its leader says every node has stopped, and a window during deactivating
     * would reopen the very defect the gate closes. {@see StateProtectedModeRuntime::PHASE_VERIFYING} is the
     * exception because that phase exists to bring the agents back: a verifier has nothing to
     * look at while the page agents are stopped, and a gate still closed there would refuse the
     * very resume the phase orders, start by start, handing the verifier an empty system.
     * An active freeze with no initiator recorded refuses everyone: during a live freeze an
     * unknown initiator must read as "nobody may start", never as "everybody may". Fail-open
     * without a mounted row is safe by construction - the mode cannot be entered at all
     * there ({@see DaemonProtectedModeExecutor::enterActivating()}), so there is no freeze
     * to protect.
     *
     * @param string $agentType Agent type asking to start
     * @param ?string $agentIndex Agent index asking to start, or null for a singleton
     * @return bool True when the freeze refuses this start
     */
    private function protectedModeRefusesStart(string $agentType, ?string $agentIndex): bool
    {
        $freeze = Hilos::$rt?->hilosProtectedModeRuntime;
        if (
            $freeze === null
            || $freeze->phase === StateProtectedModeRuntime::PHASE_INACTIVE
            || $freeze->phase === StateProtectedModeRuntime::PHASE_VERIFYING
        ) {
            return false;
        }

        if (in_array($agentType, self::PROTECTED_MODE_PRESERVED_AGENT_TYPES, true)) {
            // Raw mail carries freeze alerts; Status keeps public files and heartbeat alive.
            // Their database halves obey the freeze independently. This grants no DB writer
            // an exemption from silence (AbstractDeliveryChannelAgent and StatusAgent).
            return false;
        }

        if ($freeze->initiatorAgentType === null) {
            return true;
        }

        $initiatorAgentId = $this->buildAgentId(
            $freeze->initiatorAgentType,
            $freeze->initiatorAgentIndex === null ? null : (string)$freeze->initiatorAgentIndex,
        );

        return $this->buildAgentId($agentType, $agentIndex) !== $initiatorAgentId;
    }

    /**
     * Select worker for agent based on monopolistic requirement
     *
     * For monopolistic agents: selects from monopolistic workers with exactly 0 agents.
     * For regular agents: selects from regular workers with load balancing (random choice among workers with minimum agent count).
     *
     * A caller that knows where the agent stood a moment ago may say so, and then the pick is
     * not a pick at all: if that worker is still linked, still of the right kind and still able
     * to take the agent, it gets it back. The lift of a protected-mode freeze is the caller this
     * is for - it restarts a roster it stopped itself, and choosing afresh for every one of them
     * deals the whole node out again on each freeze, with an agent ending a run of 25 freezes
     * having lived on a dozen workers. A preference that no longer holds falls through to the
     * ordinary choice below, so this never keeps an agent off a node it can still run on.
     *
     * @param bool $requiresMonopolistic True if agent requires monopolistic worker
     * @param ?int $preferredWorkerId Worker the agent should go back to when that worker can still take it
     * @return ?WorkerClient Selected worker client or null if no suitable worker available
     */
    private function selectWorkerForAgent(bool $requiresMonopolistic, ?int $preferredWorkerId = null): ?WorkerClient
    {
        $candidates = [];
        $workerAgentCounts = [];

        // Collect suitable worker candidates
        foreach ($this->clients as $client) {
            if (!$client instanceof WorkerClient || !$this->availableForStart($client, $requiresMonopolistic)) {
                continue;
            }

            $workerIndex = $client->getWorkerIndex();
            $agentCount = $this->agentManager->getAgentCountOnWorker($workerIndex, $requiresMonopolistic);

            // For monopolistic workers: must have exactly 0 agents
            // For regular workers: collect all (will select by load later)
            if ($requiresMonopolistic) {
                if ($agentCount === 0) {
                    $candidates[] = $client;
                }
            } else {
                $candidates[] = $client;
                $workerAgentCounts[$workerIndex] = $agentCount;
            }
        }

        // If no candidates found, return null
        if (empty($candidates)) {
            return null;
        }

        // Hand it back where it stood, when that worker is among the ones that could take it now.
        if ($preferredWorkerId !== null) {
            foreach ($candidates as $candidate) {
                $candidateId = $this->agentManager->calculateWorkerId(
                    $candidate->getWorkerIndex(),
                    $candidate->isMonopolistic(),
                );
                if ($candidateId === $preferredWorkerId) {
                    return $candidate;
                }
            }
        }

        // For monopolistic: return random candidate (all have 0 agents)
        if ($requiresMonopolistic) {
            return $candidates[array_rand($candidates)];
        }

        // Find minimum agent count
        $minCount = min($workerAgentCounts);

        // Filter candidates to only those with minimum agent count
        $minLoadCandidates = [];
        foreach ($candidates as $client) {
            $workerIndex = $client->getWorkerIndex();
            if ($workerAgentCounts[$workerIndex] === $minCount) {
                $minLoadCandidates[] = $client;
            }
        }

        // Return random worker from minimum load candidates
        return $minLoadCandidates[array_rand($minLoadCandidates)];
    }

    /**
     * @param WorkerClient $client Registered link to consider for the pool
     * @param bool $monopolistic Type of worker requested
     * @return bool Whether the link and its tracked child may accept a start without polling the child
     */
    private function availableForStart(WorkerClient $client, bool $monopolistic): bool
    {
        if (!$client->isRegistered() || $client->isMonopolistic() !== $monopolistic || $client->unavailableForStart()) {
            return false;
        }
        $key = $this->buildWorkerKey($monopolistic, $client->getWorkerIndex());
        $process = $this->workers[$key][WorkerConstants::FIELD_WORKER_PROCESS] ?? null;
        return $process === null || (($this->processLinks[spl_object_id($process)] ?? null) === $client && !$process->hasExited());
    }

    /**
     * Counts the monopolistic workers {@see selectWorkerForAgent()} would offer a monopolistic agent now.
     *
     * The same pick, counted instead of chosen: registered, not closing, monopolistic and holding
     * no agent. A walk over this master's links with nothing read from outside them, so it costs
     * the master loop what the pick itself does.
     *
     * @return int Number of free monopolistic workers
     */
    private function freeMonopolisticWorkerCount(): int
    {
        $free = 0;
        foreach ($this->clients as $client) {
            if (
                $client instanceof WorkerClient
                && $this->availableForStart($client, true)
                && $this->agentManager->getAgentCountOnWorker($client->getWorkerIndex(), true) === 0
            ) {
                $free++;
            }
        }

        return $free;
    }

    /**
     * Queues a test-only control frame on a registered worker that is not closing.
     *
     * @param int $workerId Signed regular or monopolistic worker id
     * @param WorkerDTO $frame Frame to queue
     * @return ?WorkerClient Exact channel used, or null when no live target exists
     */
    private function sendToLiveWorker(int $workerId, WorkerDTO $frame): ?WorkerClient
    {
        $worker = $this->findWorkerClientById($workerId);
        if ($worker === null || !$worker->isRegistered() || $worker->shouldClose()) {
            return null;
        }
        $worker->send($frame->toJson());
        return $worker;
    }

    /**
     * Find worker client by worker ID
     *
     * @internal
     * @param int $workerId Worker ID (negative = monopolistic, positive = regular)
     * @return ?WorkerClient Worker client or null if not found
     */
    public function findWorkerClientById(int $workerId): ?WorkerClient
    {
        $isMonopolistic = $workerId < 0;
        $workerIndex = abs($workerId);

        foreach ($this->clients as $client) {
            if (!$client instanceof WorkerClient || !$client->isRegistered()) {
                continue;
            }
            if ($client->getWorkerIndex() === $workerIndex && $client->isMonopolistic() === $isMonopolistic) {
                return $client;
            }
        }

        return null;
    }

    /**
     * @internal
     * @param Closure(DeliveryOutcome, ?DeliveryRefusal, string, string, ?string, ?LocalAgentSignalSend, ?SignalDTO): void $sink
     *     Master local delivery answer
     */
    public function setAgentSignalOutcomeSink(Closure $sink): void
    {
        $this->agentSignalOutcomeSink = $sink;
    }

    /**
     * @internal
     * @param Closure(SignalDTO): ?Closure $factory Prepares the master's existing browser reply for an ordinary action
     */
    public function setUndeliveredActionFactory(Closure $factory): void
    {
        $this->undeliveredActionFactory = $factory;
    }

    /**
     * @internal Bind before delivery begins so startup holds and IPC share the address count.
     * @param AgentSignalHolds $holds This master's agent hold owner
     */
    public function setAgentSignalHolds(AgentSignalHolds $holds): void
    {
        $this->agentSignalHolds = $holds;
    }

    /**
     * Send signal to agent
     *
     * If agent doesn't exist or is not linked to worker, starts it first, then sends signal.
     * Throws exception if agent cannot be started or found.
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index (optional)
     * @param DaemonAgentMessageDTO $messageDto Message DTO containing signal data
     * @param ?AgentStartSink $immediateStartSink Synchronous reports for this call only; deferred reports use the registered sink
     * @throws AgentDaemonCreationFailedException If agent daemon cannot be created
     * @throws NoSuitableWorkerException If no suitable worker is available
     * @throws AgentNotFoundException If agent does not exist after startAgent() call
     * @throws AgentNotLinkedToWorkerException If agent is not linked to worker
     * @throws WorkerClientNotFoundException If worker client is not found for agent
     * @throws InvalidFormatException When an admission or refusal cannot form its envelope
     * @throws FrameworkLogicException When an unwritten position cannot reserve its checked capacity
     * @throws HilosException Whatever the project's agent-daemon factory raises
     */
    public function sendSignalToAgent(
        string $agentType,
        ?string $agentIndex,
        DaemonAgentMessageDTO $messageDto,
        ?AgentStartSink $immediateStartSink = null,
    ): void
    {
        if ($messageDto->peerReply?->withdrawSignalIfDue()) {
            return;
        }
        // Use agentId from messageDto (it already contains the correct agentId)
        $agentId = $messageDto->agentId;

        // Parse agentId to get type and index for startAgent if needed
        $parsed = $this->parseAgentId($agentId);
        $parsedAgentType = $parsed->type;
        $parsedAgentIndex = $parsed->index;

        // The freeze settles the delivery here with start_refused.
        // If it reached the gate in startAgent() it would look like AgentNotFoundException,
        // which would send a card to the project and an error page to the asker (HIL-999).
        // Delivery to the still-running initiator continues through the normal branch.
        $needsStart = $this->agentManager->getAgent($agentId)?->hasWorkerClient() !== true;
        if ($needsStart && $this->protectedModeRefusesStart($parsedAgentType, $parsedAgentIndex)) {
            if ($messageDto->maintenanceSubscribe !== null) {
                $messageDto->maintenanceSubscribe->finish();
                $messageDto->writeRevoked?->__invoke();
                return;
            }
            $this->reportAgentSignalRefusal($messageDto, DeliveryRefusalReason::StartRefused);
            return;
        }
        $isAction = $messageDto->signal->signalType->getType() === SignalTypeConstants::ACTION;
        try {
            if ($needsStart) {
                $this->startAgent($parsedAgentType, $parsedAgentIndex, $immediateStartSink);
            }
            $agentDaemon = $this->agentManager->getAgent($agentId) ?? throw new AgentNotFoundException($agentId);
            $workerInfo = $this->agentManager->getAgentWorkerInfo($agentId) ?? throw new AgentNotLinkedToWorkerException($agentId);
            if ($agentDaemon->hasWorkerClient()) {
                $workerClient = $agentDaemon->getWorkerClient();
            } else {
                $workerClient = $this->findWorkerClientById($this->agentManager->getAgentWorkerId($agentId))
                    ?? throw new WorkerClientNotFoundException($agentId, $workerInfo->workerIndex, $workerInfo->isMonopolistic);
                $agentDaemon->setWorkerClient($workerClient);
                Hilos::$cluster?->protectedModeEntryGate()?->noteRosterChanged();
            }
        } catch (HilosException $failure) {
            if (!$isAction) {
                throw $failure;
            }
            Logger::warning("Action delivery to {$agentId} refused before reaching worker IPC: {$failure->getMessage()}");
            $this->reportAgentSignalRefusal($messageDto, DeliveryRefusalReason::StartRefused);
            return;
        }

        if ($this->uploadMemoryPoolSink !== null && $messageDto->signal->data instanceof WebSocketFrameBinarySignalDTO) {
            $lifetime = $this->uploadWorkerLifetimes[spl_object_id($workerClient)] ?? null;
            if ($lifetime === null || $lifetime->processExited) {
                throw new FrameworkLogicException('Upload worker delivery needs its registered live process incarnation');
            }
            $assignment = $this->uploadMemoryPoolSink->assignUploadFrame($messageDto->signal->data, $workerClient,
                static function (UploadWorkerWrite $upload) use ($workerClient, $agentId, $messageDto): void {
                    $line = new DaemonAgentMessageDTO($agentId, $messageDto->signal, $upload->receiptId);
                    $workerClient->sendUploadInTurn($line->toJson(), $agentId, $upload);
                },
            );
            if ($assignment !== null) {
                return;
            }
        }

        // Agent exists and is linked: the signal goes behind the RT writes streamed to its worker before it.
        $signal = $messageDto->signal;
        if (SignalDelivery::usesAgentOrder($signal) && $messageDto->uploadReceiptId === null
            && $workerClient->isRegistered() && $this->agentManager->isAgentStarted($agentId)) {
            $holds = $this->agentSignalHolds();
            if ($messageDto->holdSlot === null && $holds->isFull($agentId)) {
                $this->reportAgentSignalRefusal($messageDto, DeliveryRefusalReason::HoldFull);
                return;
            }
            $boundChannel = SignalDelivery::of($signal) === SignalDelivery::Unconfirmed ? $workerClient->agentDeliveryChannel() : null;
            $message = $this->orderedAgentMessage($messageDto, $boundChannel);
            $id = $message->addressPosition;
            $message->peerReply?->onSignalWithdrawal(function (PeerRequestReply $reply) use ($agentId, $id): void {
                $channel = ($this->agentAdmissions[$agentId] ?? null)?->channel($id);
                $line = $channel?->unwritten($id) ?? ($this->agentRecoveries[$agentId] ?? null)?->get($id);
                if ($line?->peerReply !== $reply) {
                    return;
                }
                if ($channel !== null) {
                    $this->withdrawUnwrittenAgentLine($line, $channel);
                }
                $this->removeRecoveryLine($line);
                $line->holdSlot?->finish();
                $this->wakeAgentRecovery($agentId);
            });
            $admissions = $this->agentAdmissions[$agentId] ?? null;
            if ($workerClient->isDeparting() || isset($this->agentRecoveries[$agentId])
                || $admissions?->precedes($id, $workerClient)) {
                $this->queueAgentRecovery($message);
            } elseif (($placement = $this->signalPlacement($parsedAgentType)) !== null
                || $boundChannel !== null || $message->writePermitted !== null || $workerClient->busy() !== null) {
                $recovery = $this->agentRecoveries[$agentId] = new WorkerAgentRecovery();
                $recovery->add($message);
                $recovery->admittedOrder = $placement?->confirmedLocalWorkerOrder($agentId);
                if (!$admissions?->precedes($id)
                    && ($placement === null || ($recovery->admittedOrder !== null && !$this->signalPlacementWaitsForStop($agentId)))) {
                    $this->sendRecoveryHead($message, $recovery, $workerClient);
                }
                $this->wakeAgentRecovery($agentId);
            } else {
                $writer = WeakReference::create($workerClient);
                try {
                    $workerClient->sendAgentDelivery(
                        $message, fn (): bool => $this->permitDirectSignalWrite($agentId, $id, $writer->get()), batchable: true,
                    );
                    if (($this->agentAdmissions[$agentId] ?? null)?->channel($id)?->unwritten($id) === $message) {
                        $this->directSignalTimers ??= new WeakMap();
                        $this->directSignalTimers[$message] = null;
                        $this->armDirectSignalDeadline($message);
                    }
                } catch (WorkerDeliveryPackingException $failure) {
                    Logger::error($failure->getMessage());
                    $this->finishUnwrittenAgentDelivery($message);
                }
            }
            return;
        }

        if ($messageDto->peerReply !== null) {
            $messageDto->peerReply->notDelivered();
            return;
        }
        $writePermitted = $messageDto->writePermitted;
        $permitted = ($signal->meta[PageHandoffIdentity::META_PROOF] ?? null) === PageHandoffIdentity::GRANTED
            ? static fn (): bool => $writePermitted?->__invoke() === true
                && DaemonManager::isCurrentPageHandoffGrant($agentId, $signal)
            : $writePermitted;
        $line = $messageDto->toJson();
        if ($isAction && $line === DaemonAgentMessageDTO::JSON_ENCODING_FAILURE) {
            Logger::error("Cannot encode action delivery to {$agentId} for worker IPC");
            $this->reportAgentSignalRefusal($messageDto, null);
            return;
        }
        $opening = PeerPageOpening::fromSource($signal->signalSource);
        $onStarted = $messageDto->onWriteStarted;
        $observe = $onStarted === null && $opening === null ? null : function () use (
            $agentId, $agentDaemon, $workerClient, $onStarted, $opening,
        ): void {
            if ($opening !== null) {
                $workerClient->rememberPeerPageOpening($opening);
                $opening->finishAdmission();
            }
            if ($onStarted !== null && $this->agentManager->getAgent($agentId) === $agentDaemon && $agentDaemon->hasWorkerClient()
                && $agentDaemon->getWorkerClient() === $workerClient) {
                $onStarted($agentDaemon, $workerClient);
            }
        };
        if ($messageDto->writeRevoked !== null && $permitted !== null) {
            $workerClient->sendWindowSubscribeInTurn(
                $line, $agentId, $permitted, $messageDto->writeRevoked, $messageDto->maintenanceSubscribe, $observe,
            );
            return;
        }
        if (ActionRequestSource::trackedAction($signal) === null) {
            $type = $signal->signalType->getType();
            if ($type === SignalTypeConstants::PAGE_UNSUBSCRIBE || $type === SignalTypeConstants::CONNECTION_CLOSE) {
                $workerClient->sendPageRetirementInTurn($messageDto, $line, $permitted);
                return;
            }
            if ($type === SignalTypeConstants::GROUP_SUBSCRIBE) {
                $workerClient->rememberBrowserGroupAdmission($signal, $agentDaemon);
                $previousPermission = $permitted;
                $permitted = static fn (): bool => $workerClient->mayWriteBrowserGroupAdmission($signal)
                    && ($previousPermission === null || $previousPermission());
            }
            $workerClient->sendInTurn($line, $agentId, $permitted, $observe);
            return;
        }

        $refuse = $this->undeliveredActionFactory?->__invoke($signal);
        $slot = $messageDto->holdSlot;
        if ($slot === null) {
            $holds = $this->agentSignalHolds();
            if ($holds->isFull($agentId)) {
                $this->reportAgentSignalRefusal($messageDto, DeliveryRefusalReason::HoldFull);
                return;
            }
            $slot = $holds->reserveSlot($agentId);
        } else {
            $slot->retain();
        }
        $workerClient->sendActionInTurn($line, $agentId, $permitted, static function (bool $unwritten) use ($slot, $refuse): void {
            if ($unwritten) {
                $slot->finish();
                $refuse?->__invoke();
            } else {
                $slot->release();
            }
        });
    }

    /** @return WorkerCircleWork Work retained by the server across exact IPC departures */
    public function circleWork(): WorkerCircleWork
    {
        return $this->circleWork ??= new WorkerCircleWork();
    }

    /** @param DeliveryCleanup $cleanup This master's existing scheduler of finite delivery work */
    public function setDeliveryCleanup(DeliveryCleanup $cleanup): void
    {
        $this->deliveryCleanup = $cleanup;
    }

    /**
     * @internal Schedules diagnostics from one detached window request ledger on the worker dispatch queue.
     * @param Generator<int, int> $walk One lost correlation per step
     * @throws SocketException When standalone window cleanup cannot report a lost outcome
     */
    public function finishLostWindowRequests(Generator $walk): void
    {
        ++$this->agentLossWalks;
        $this->deliveryCleanup ??= new DeliveryCleanup();
        $this->deliveryCleanup->schedule((function () use ($walk): Generator {
            try {
                yield from $walk;
            } finally {
                --$this->agentLossWalks;
            }
        })(), receivedAgentSends: true);
    }

    /**
     * @internal Moves application replies out of a departing IPC before the first cleanup step.
     * @param array<int, Closure(): void> $held Replies for confirmed sends awaiting ingress or actions awaiting the writer
     * @param ?Closure(): void $interrupted Confirmed send interrupted before ingress by the last read
     * @throws InvalidFormatException When standalone cleanup cannot form an outcome
     */
    public function finishLostIpcReplies(array &$held, ?Closure $interrupted = null): void
    {
        $walk = $this->walkLostIpcReplies($held, $interrupted);
        $held = [];
        ++$this->agentLossWalks;
        $this->deliveryCleanup ??= new DeliveryCleanup();
        $this->deliveryCleanup->schedule($walk, receivedAgentSends: true);
    }

    /**
     * @param array<int, Closure(): void> $held Detached correlations in receipt order
     * @param ?Closure(): void $interrupted Last interrupted send, removed from the hold on failure
     * @return Generator<int, void> One original reply per cleanup step
     * @throws Throwable First failed outcome after all independent sends have had their attempt
     */
    private function walkLostIpcReplies(array $held, ?Closure $interrupted): Generator
    {
        try {
            yield;
            $failure = null;
            while ($interrupted !== null || $held !== []) {
                if ($interrupted !== null) {
                    $finish = $interrupted;
                    $interrupted = null;
                } else {
                    $id = key($held);
                    $finish = $held[$id];
                    unset($held[$id]);
                }
                try {
                    $finish();
                } catch (Throwable $reportFailure) {
                    $failure ??= $reportFailure;
                }
                yield;
            }
            if ($failure !== null) {
                throw $failure;
            }
        } finally {
            --$this->agentLossWalks;
        }
    }

    /**
     * @internal Takes ownership at close, before the roster can reuse the worker index.
     * @param WorkerAgentDeliveries $lost Outstanding deliveries from the original connection
     * @return Closure(): void Start the bounded walk once the roster and its RT start barriers have observed the loss
     */
    public function takeLostAgentDeliveries(WorkerAgentDeliveries $lost): Closure
    {
        $lost->detached = true;
        ++$this->agentLossWalks;
        $this->deliveryCleanup ??= new DeliveryCleanup();
        return fn () => $this->deliveryCleanup->schedule($this->walkLostAgentDeliveries($lost), receivedAgentSends: true);
    }

    /**
     * @param WorkerAgentDeliveries $lost Detached obligations of one link
     * @return Generator<int, void> Effect-free admission, then one loss per dispatch step
     */
    private function walkLostAgentDeliveries(WorkerAgentDeliveries $lost): Generator
    {
        try {
            yield;
            $failure = null;
            foreach ($lost->takeLost() as [$delivery, $recoverable]) {
                try {
                    $this->settleLostAgentDelivery($lost, $delivery, $recoverable, $failure);
                } catch (Throwable $reportFailure) {
                    $failure ??= $reportFailure;
                }
                yield;
            }
            if ($failure !== null) {
                throw $failure;
            }
        } finally {
            --$this->agentLossWalks;
        }
    }

    /**
     * @param WorkerAgentDeliveries $lost Departed writer
     * @param WorkerAgentDelivery|DaemonAgentMessageDTO $delivery Started delivery or unwritten position
     * @param bool $recoverable Whether the departed writer allowed replay
     * @param ?Throwable $failure First failure in the loss walk, including detaching an unwritten line's timer
     */
    private function settleLostAgentDelivery(
        WorkerAgentDeliveries $lost, WorkerAgentDelivery|DaemonAgentMessageDTO $delivery, bool $recoverable, ?Throwable &$failure,
    ): void {
        if ($delivery instanceof WorkerAgentDelivery) {
            if (!$this->retiringDeliveries || $delivery->localSend?->hasOrigin()) {
                $this->finishAgentDelivery($delivery, DeliveryOutcome::Unknown);
            }
        } else {
            $agentId = $delivery->agentId;
            $id = $delivery->addressPosition;
            $admissions = $this->agentAdmissions[$agentId] ?? null;
            $allowed = !$this->retiringDeliveries && $recoverable && !$admissions->refuses($id);
            if ($admissions?->channel($id) === $lost) {
                try {
                    $this->releaseAgentLine($delivery);
                } catch (Throwable $detachFailure) {
                    $failure ??= $detachFailure;
                }
            }
            if ($allowed) {
                $this->recoverUnwrittenAgentDelivery($delivery);
            } else {
                $conditional = isset($this->agentRecoveries[$agentId]->directDecisions[$id]);
                $this->removeRecoveryLine($delivery);
                if ($conditional || ($this->retiringDeliveries && !$delivery->localSend?->hasOrigin())) {
                    $delivery->holdSlot?->release();
                } else {
                    $this->finishUnwrittenAgentDelivery($delivery);
                }
                if (!$this->retiringDeliveries) {
                    $this->wakeAgentRecovery($agentId);
                }
            }
        }
    }

    /** @internal End replay before the master attempts to detach its native listener and writers. */
    final public function beginDeliveryRetirement(): void
    {
        $this->retiringDeliveries = true;
    }

    /** The master closes its listener before retiring the worker connections. */
    public function closeListener(): void
    {
        $this->beginDeliveryRetirement();
        parent::closeListener();
    }

    /**
     * Finishes local delivery debt after the master's native detach and client closes.
     *
     * @throws Throwable First failed outcome after the remaining IPC work has been retired
     */
    public function finishAgentRecoveries(): void
    {
        $failure = null;
        foreach ($this->agentRecoveries as $recovery) {
            while (($message = $recovery->head()) !== null) {
                $recovery->remove($message->addressPosition);
                try {
                    if ($message->localSend?->hasOrigin()) {
                        $this->finishUnwrittenAgentDelivery($message);
                    } else {
                        $message->holdSlot?->release();
                    }
                } catch (Throwable $reportFailure) {
                    $failure ??= $reportFailure;
                }
            }
        }
        $this->agentRecoveries = [];
        // Departed IPCs can still have photograph diagnostics queued on the detached ready handle.
        while ($this->circleWork?->hasWork()) {
            try {
                $this->circleWork->advance(new RtWorkBudget(FreezeDispatchBudget::STEPS, FreezeDispatchBudget::BYTES));
            } catch (Throwable $reportFailure) {
                $failure ??= $reportFailure;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @internal Master-local terminal fact. Any follow-up depending on RT belongs behind
     * {@see AgentManagerDaemon::afterStreamedWrites()} once those writes have reached dispatch.
     * @param WorkerAgentDelivery $delivery Identity consumed before publishing the outcome
     * @param DeliveryOutcome $outcome Worker verdict or master verdict at link loss
     * @param ?DeliveryRefusal $refusal Worker refusal, absent for other outcomes
     */
    public function finishAgentDelivery(WorkerAgentDelivery $delivery, DeliveryOutcome $outcome, ?DeliveryRefusal $refusal = null): void
    {
        $reply = $delivery->peerReply;
        if ($reply !== null) {
            match ($outcome) {
                DeliveryOutcome::Done => $reply->done(),
                DeliveryOutcome::Refused => $reply->refuse($refusal?->reason ?? DeliveryRefusalReason::HandlerFailed, $refusal?->until),
                DeliveryOutcome::Expired => $reply->expired(),
                DeliveryOutcome::Unknown => $reply->unknown(),
                DeliveryOutcome::NotDelivered => $reply->notDelivered(),
            };
            return;
        }
        if ($this->agentSignalOutcomeSink !== null && $delivery->senderAgentId !== null && $delivery->localSend !== null) {
            ($this->agentSignalOutcomeSink)($outcome, $refusal, $delivery->agentId, $delivery->signalName, $delivery->senderAgentId,
                $delivery->localSend, null);
        } elseif ($outcome === DeliveryOutcome::Unknown) {
            Logger::warning("Worker died with an unknown agent signal outcome [deliveryId={$delivery->deliveryId}]"
                . " [signal={$delivery->signalName}] [agentId={$delivery->agentId}]");
        } elseif ($refusal !== null) {
            Logger::warning($refusal->describe($delivery->signalName, $delivery->agentId));
        }
    }

    /**
     * Transfers an original unwritten envelope to its address in the master recovery FIFO.
     * @param DaemonAgentMessageDTO $message Original address, envelope, delivery ID and deadline
     */
    protected function recoverUnwrittenAgentDelivery(DaemonAgentMessageDTO $message): void
    {
        $this->queueAgentRecovery($message);
    }

    /** @return int Current Unix epoch milliseconds for local delivery admission and recovery */
    protected function agentSignalTimeMs(): int
    {
        return TimeHelper::nowMs();
    }

    /**
     * @param DaemonAgentMessageDTO $message Line packed and admitted on the master
     * @param WorkerAgentDeliveries $channel Exact writer that can observe its first byte
     */
    public function trackUnwrittenAgentLine(DaemonAgentMessageDTO $message, WorkerAgentDeliveries $channel): void
    {
        ($this->agentAdmissions[$message->agentId] ??= new WorkerAgentAdmissions())->add($message->addressPosition, $channel);
        $message->localSend?->admit();
        $message->peerReply?->admitSignal();
    }

    /**
     * Independent waits and recovery all end at the same first byte. Preserve the first failure.
     *
     * @param DaemonAgentMessageDTO $message Line whose first transport byte was accepted
     * @throws HilosException When releasing the delivery's wait or resuming recovery fails
     */
    public function agentLineStarted(DaemonAgentMessageDTO $message): void
    {
        $failure = null;
        try {
            $message->peerReply?->finishSignalWait();
        } catch (Throwable $waitFailure) {
            $failure = $waitFailure;
        }
        try {
            $message->holdSlot?->finish();
        } catch (Throwable $slotFailure) {
            $failure ??= $slotFailure;
        }
        try {
            $this->releaseAgentLine($message);
        } catch (Throwable $lineFailure) {
            $failure ??= $lineFailure;
        }
        if (isset($this->agentRecoveries[$message->agentId])) {
            try {
                $this->removeRecoveryLine($message);
                $this->wakeAgentRecovery($message->agentId);
            } catch (Throwable $recoveryFailure) {
                $failure ??= $recoveryFailure;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** @param DaemonAgentMessageDTO $message Original line leaving the address FIFO */
    private function removeRecoveryLine(DaemonAgentMessageDTO $message): void
    {
        $agentId = $message->agentId;
        $recovery = $this->agentRecoveries[$agentId] ?? null;
        if ($recovery?->head() === $message) {
            $this->clearBusySignalWait($agentId, $recovery);
        }
        if ($message->boundChannel !== null) {
            unset($message->boundChannel->boundSignals[$message->addressPosition]);
        }
        $recovery?->remove($message->addressPosition);
        if ($recovery?->admittedOrder !== null && $recovery->head() === null && !isset($this->signalPlacementOrders[$agentId])) {
            Hilos::$cluster?->placement()?->retireSignalStartWait($agentId);
        }
    }

    /** @param DaemonAgentMessageDTO $message Line released by its first byte, cancellation or loss walk */
    private function releaseAgentLine(DaemonAgentMessageDTO $message): void
    {
        if ($this->agentAdmissions[$message->agentId]->remove($message->addressPosition)) {
            unset($this->agentAdmissions[$message->agentId]);
        }
        if ($this->directSignalTimers !== null) {
            $timer = $this->directSignalTimers[$message] ?? null;
            unset($this->directSignalTimers[$message]);
            // The loop still owns the native handle if close fails.
            $timer?->close();
        }
    }

    /** @param DaemonAgentMessageDTO $message Direct admission still owned by its IPC writer */
    private function armDirectSignalDeadline(DaemonAgentMessageDTO $message): void
    {
        if ($this->processLoop === null) {
            return;
        }
        $now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
        $deadline = $now + ($message->deadlineAtMs - $this->agentSignalTimeMs()) / TimeConstants::MS_PER_SECOND;
        try {
            $this->directSignalTimers[$message] ??= $this->processLoop->createTimer(function () use ($message): void {
                if ($this->agentSignalTimeMs() >= $message->deadlineAtMs) {
                    $this->expireDirectSignal($message);
                } else {
                    $this->armDirectSignalDeadline($message);
                }
            });
            $this->directSignalTimers[$message]->armAt($deadline);
        } catch (EventLoopException $failure) {
            Logger::error("Cannot wait for direct agent delivery: {$failure->getMessage()}");
            $this->expireDirectSignal($message);
        }
    }

    /** @param DaemonAgentMessageDTO $message Exact direct admission that never wrote a byte */
    private function expireDirectSignal(DaemonAgentMessageDTO $message): void
    {
        $agentId = $message->agentId;
        $channel = ($this->agentAdmissions[$agentId] ?? null)?->channel($message->addressPosition);
        if ($channel?->unwritten($message->addressPosition) !== $message) {
            return;
        }
        $this->settleDirectSignalWithdrawal($message, $channel);
    }

    /** @return bool Whether a closed channel or its recovery queue still owes local delivery outcomes */
    public function hasPendingAgentOutcomes(): bool
    {
        return $this->agentLossWalks !== 0 || $this->agentRecoveries !== [] || $this->circleWork?->hasWork() === true;
    }

    /**
     * @param string $agentId Confirmed worker address at the direct call
     * @param SignalDTO $signal Original direct envelope
     * @param DirectSignalDecision $decision Selects the startup hold or this zero-byte position
     * @throws InvalidFormatException When the reserved delivery pair cannot form a worker envelope
     * @throws FrameworkLogicException When a standalone reservation bypasses the address capacity check
     */
    public function reserveDirectSignal(string $agentId, SignalDTO $signal, DirectSignalDecision $decision): void
    {
        $this->queueDirectPosition($agentId, $signal, $decision, null);
    }

    /**
     * @param string $agentId Started address observed before checking its predecessors
     * @param SignalDTO $signal Original unconfirmed signal
     * @param DirectSignalDecision $decision Selects the hold or this link-bound position
     * @throws AgentNotFoundException When the started address is missing
     * @throws AgentNotLinkedToWorkerException When the agent has no worker
     * @throws InvalidFormatException When the worker envelope is malformed
     * @throws FrameworkLogicException When the address has no capacity
     */
    public function reserveUnconfirmedPosition(string $agentId, SignalDTO $signal, DirectSignalDecision $decision): void
    {
        $agent = $this->agentManager->getAgent($agentId) ?? throw new AgentNotFoundException($agentId);
        $this->queueDirectPosition($agentId, $signal, $decision, $agent->getWorkerClient()->agentDeliveryChannel());
    }

    /**
     * @param string $agentId Address whose predecessor observation is in progress
     * @param SignalDTO $signal Original direct envelope
     * @param DirectSignalDecision $decision Selects one owner of the capacity slot
     * @param ?WorkerAgentDeliveries $boundChannel Original IPC for an unconfirmed send
     * @throws InvalidFormatException When the worker envelope is malformed
     * @throws FrameworkLogicException When the address has no capacity
     */
    private function queueDirectPosition(
        string $agentId, SignalDTO $signal, DirectSignalDecision $decision, ?WorkerAgentDeliveries $boundChannel,
    ): void {
        $original = new DaemonAgentMessageDTO($agentId, $signal, holdSlot: $decision->holdSlot);
        $message = $this->orderedAgentMessage($original, $boundChannel);
        $decision->holdSlot = null;
        $this->queueAgentRecovery($message, $decision);
    }

    /**
     * @param DaemonAgentMessageDTO $original Signal entering the address order
     * @param ?WorkerAgentDeliveries $boundChannel IPC whose loss discards an unconfirmed position
     * @return DaemonAgentMessageDTO Ordered envelope retaining its place through the first byte
     * @throws InvalidFormatException When the worker envelope is malformed
     * @throws FrameworkLogicException When the address has no capacity
     */
    private function orderedAgentMessage(DaemonAgentMessageDTO $original, ?WorkerAgentDeliveries $boundChannel): DaemonAgentMessageDTO
    {
        $position = ++$this->agentAddressSequence;
        $message = new DaemonAgentMessageDTO(
            $original->agentId, $original->signal, writePermitted: $original->writePermitted,
            deliveryId: $boundChannel === null ? ++$this->agentDeliverySequence : null,
            deadlineAtMs: $boundChannel === null ? $this->agentSignalTimeMs() + self::AGENT_DELIVERY_TIMEOUT_MS : null,
            senderAgentId: $original->senderAgentId,
            holdSlot: $original->holdSlot ?? $this->agentSignalHolds()->reserveSlot($original->agentId),
            peerReply: $original->peerReply, localSend: $original->localSend, addressPosition: $position, boundChannel: $boundChannel,
        );
        $original->holdSlot?->retain();
        if ($boundChannel !== null) {
            $boundChannel->boundSignals[$position] = $message;
        }
        return $message;
    }

    /** @return AgentSignalHolds Fallback hold owner when no master dispatcher wired one */
    private function agentSignalHolds(): AgentSignalHolds
    {
        return $this->agentSignalHolds ??= new AgentSignalHolds(maxHeldPerAgent: $this->maxHeldSignalsPerAgent);
    }

    /**
     * @param DaemonAgentMessageDTO $message Original obligation following its earlier unwritten peers
     * @param ?DirectSignalDecision $decision Conditional position reserved at the direct call
     */
    private function queueAgentRecovery(DaemonAgentMessageDTO $message, ?DirectSignalDecision $decision = null): void
    {
        $agentId = $message->agentId;
        if (!isset($this->agentRecoveries[$agentId])) {
            $this->agentRecoveries[$agentId] = new WorkerAgentRecovery();
            $this->agentRecoveries[$agentId]->admittedOrder = $this->confirmedSignalOrder($agentId);
        }
        if ($decision !== null) {
            $this->agentRecoveries[$agentId]->directDecisions[$message->addressPosition] = $decision;
        }
        $this->agentRecoveries[$agentId]->add($message);
        $this->wakeAgentRecovery($agentId);
    }

    /**
     * @param string $agentId Address whose replacement failed or was intentionally stopped
     * @param ?Closure(): bool $current Authority of a placement verdict at the actual consumption step
     * @param ?SignalDispatch $origin Synchronous verdict whose captured prefix owns the wake
     */
    public function refuseAgentRecovery(string $agentId, ?Closure $current = null, ?SignalDispatch $origin = null): void
    {
        if (isset($this->agentAdmissions[$agentId])) {
            $this->agentAdmissions[$agentId]->refuseThrough($this->agentAddressSequence, $current);
        }
        if (isset($this->agentRecoveries[$agentId])) {
            $this->agentRecoveries[$agentId]->refuseThrough($this->agentAddressSequence, $current);
            $this->wakeAgentRecovery($agentId, $origin);
        }
    }

    /**
     * @param string $agentId Address whose predecessor, deadline or replacement start has settled
     * @param ?SignalDispatch $origin Exact origin of a synchronous placement refusal
     */
    public function wakeAgentRecovery(string $agentId, ?SignalDispatch $origin = null): void
    {
        $recovery = $this->agentRecoveries[$agentId] ?? null;
        if ($recovery === null || $recovery->scheduled) {
            return;
        }
        $recovery->scheduled = true;
        $this->deliveryCleanup ??= new DeliveryCleanup();
        $this->deliveryCleanup->schedule($this->walkAgentRecovery($agentId, $recovery), $origin);
    }

    /**
     * Records the notification order for recovery to check when it visits a live IPC wait.
     *
     * @param ?string $agentId Address affected by the placement fact, or null for all placement waits
     * @param ?int $fact Original notification order, absent when this is the first observer
     */
    public function wakePlacementWaits(?string $agentId = null, ?int $fact = null): void
    {
        $fact ??= Hilos::$cluster?->placement()?->captureOnDemandFact($agentId);
        if ($agentId === null || $agentId === HilosAgentType::HILOS_ANALYTICS_VISITS) {
            $this->wakeVisitSettlement();
        }
        if ($agentId !== null) {
            $recovery = $this->agentRecoveries[$agentId] ?? null;
            if ($recovery !== null) {
                if ($recovery->placementWakeSeen !== null) {
                    $recovery->addressedPlacementFact = max($recovery->addressedPlacementFact, $fact);
                }
                $this->wakeAgentRecovery($agentId);
            }
            return;
        }
        ++$this->placementWakeGeneration;
        if ($this->placementWaits !== []) {
            $waits = $this->placementWaits;
            $this->placementWaits = [];
            $this->deliveryCleanup->schedule($this->walkPlacementWaits($waits));
        }
    }

    /**
     * @param array<string, WorkerAgentRecovery> Detached wait set at the placement notification
     * @return Generator<int, void> One matching IPC wake per guarded step
     */
    private function walkPlacementWaits(array $waits): Generator
    {
        yield;
        while (($key = array_key_last($waits)) !== null) {
            $seen = $waits[$key]->placementWakeSeen;
            if (($this->agentRecoveries[$key] ?? null) === $waits[$key] && $seen !== null && $seen < $this->placementWakeGeneration) {
                $this->wakeAgentRecovery((string)$key);
            }
            unset($waits[$key]);
            yield;
        }
    }

    /**
     * @param string $agentId Local addressee
     * @param WorkerAgentRecovery $recovery FIFO of original admissions
     * @return Generator<int, void> One local outcome or transfer per step, stopping on a readiness fact
     */
    private function walkAgentRecovery(string $agentId, WorkerAgentRecovery $recovery): Generator
    {
        yield;
        try {
            while (($message = $recovery->head()) !== null) {
                unset($this->placementWaits[$agentId]);
                $this->clearBusySignalWait($agentId, $recovery);
                $id = $message->addressPosition;
                $decision = $recovery->directDecisions[$id] ?? null;
                if ($decision !== null) {
                    yield from $decision->resolve();
                    if ($recovery->get($id) !== $message) {
                        continue;
                    }
                    if ($decision->held) {
                        $this->removeRecoveryLine($message);
                        $message->holdSlot?->release();
                        yield;
                        continue;
                    }
                    unset($recovery->directDecisions[$id]);
                    if ($message !== $recovery->head()) {
                        continue;
                    }
                }
                $admissions = $this->agentAdmissions[$agentId] ?? null;
                $channel = $admissions?->channel($id);
                $allowed = $this->recoveryLineAllowed($message, $recovery, $channel);
                if ($allowed === false) {
                    $this->cancelAgentRecovery($message, $channel);
                    yield;
                    continue;
                }
                if ($allowed === null && $channel !== null) {
                    $this->withdrawUnwrittenAgentLine($message, $channel);
                    $channel = null;
                }

                // Leave the head in its FIFO until its first byte. Both a silent socket and
                // a stalled RT turn still owe the same deadline, even without another write.
                $fact = $recovery->addressedPlacementFact;
                if ($recovery->placementWakeSeen !== null && $recovery->placementWakeSeen < $this->placementWakeGeneration) {
                    $fact = max($fact, Hilos::$cluster?->placement()?->globalPlacementFact());
                }
                $recovery->placementWakeSeen = null;
                $recovery->addressedPlacementFact = null;
                if ($channel === null && !$admissions?->precedes($id)) {
                    $client = $this->agentRecoveryWorker($agentId, $recovery, $fact);
                    if ($client !== null) {
                        $this->sendRecoveryHead($message, $recovery, $client);
                    }
                    if ($recovery->head() !== $message || $recovery->refuses($id) || $recovery->rejectedWrite === $id) {
                        yield;
                        continue;
                    }
                }
                $deadlineAtMs = $message->deadlineAtMs;
                if ($deadlineAtMs === null) {
                    $next = $recovery->firstConfirmed();
                    if ($next === null) {
                        $recovery->timer?->close();
                        $recovery->timer = null;
                        return;
                    }
                    $deadlineAtMs = $next->deadlineAtMs;
                    $busy = $recovery->busyWorker?->busy();
                    if ($this->agentSignalTimeMs() >= $deadlineAtMs || $busy?->endsAtOrAfter($deadlineAtMs)) {
                        yield from $this->settleBlockedConfirmedSignal($next, $recovery, $busy);
                        yield;
                        continue;
                    }
                }
                $now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
                $deadline = $now + ($deadlineAtMs - $this->agentSignalTimeMs()) / TimeConstants::MS_PER_SECOND;
                $retry = Hilos::$cluster?->placement()?->onDemandRetryAt($agentId);
                try {
                    $recovery->timer ??= $this->processLoop?->createTimer(fn () => $this->wakeAgentRecovery($agentId));
                    $recovery->timer?->armAt($retry !== null && $retry > $now ? min($deadline, $retry) : $deadline);
                    return;
                } catch (EventLoopException $failure) {
                    Logger::error("Cannot wait for agent {$agentId} to recover: {$failure->getMessage()}");
                    $this->refuseAgentRecovery($agentId);
                }
                yield;
            }
            $recovery->timer?->close();
            unset($this->agentRecoveries[$agentId], $this->placementWaits[$agentId]);
        } finally {
            $recovery->scheduled = false;
        }
    }

    /**
     * @param DaemonAgentMessageDTO $message Oldest numbered follower of a waiting unconfirmed head
     * @param WorkerAgentRecovery $recovery FIFO retaining both positions
     * @param ?WorkerBusy $busy Declaration on the head's exact worker
     * @return Generator<int, void> Resolve a conditional hold in portions before consuming its IPC position
     */
    private function settleBlockedConfirmedSignal(
        DaemonAgentMessageDTO $message, WorkerAgentRecovery $recovery, ?WorkerBusy $busy,
    ): Generator {
        $id = $message->addressPosition;
        $decision = $recovery->directDecisions[$id] ?? null;
        if ($decision !== null && $decision->held === null) {
            yield from $decision->resolve();
            // The head, declaration or numbered position can change during that walk.
            return;
        }
        if ($decision?->held === true) {
            $this->removeRecoveryLine($message);
            $message->holdSlot?->release();
            return;
        }
        $channel = ($this->agentAdmissions[$message->agentId] ?? null)?->channel($id);
        if ($busy === null || $this->recoveryLineAllowed($message, $recovery, $channel) === false) {
            $this->cancelAgentRecovery($message, $channel);
            return;
        }
        if ($channel !== null) {
            $this->withdrawUnwrittenAgentLine($message, $channel);
        }
        $this->removeRecoveryLine($message);
        try {
            $this->refuseBusyAgentSignal($message, $busy);
        } catch (Throwable $failure) {
            Logger::error("Cannot report busy worker for delivery {$message->deliveryId} to agent {$message->agentId}: {$failure->getMessage()}");
        }
    }

    /**
     * @param DaemonAgentMessageDTO $message Original obligation at the head of the address
     * @param WorkerAgentRecovery $recovery FIFO that retains the head across RT and zero writes
     * @param WorkerClient $client Worker selected from the current roster
     */
    private function sendRecoveryHead(
        DaemonAgentMessageDTO $message, WorkerAgentRecovery $recovery, WorkerClient $client,
    ): void {
        $agentId = $message->agentId;
        $id = $message->addressPosition;
        try {
            $busy = $client->busy();
            if (($message->boundChannel !== null || $busy !== null) && $this->recoveryLineAllowed($message, $recovery, null) === false) {
                $this->cancelAgentRecovery($message, null);
                return;
            }
            if ($busy !== null && !$client->isDeparting()) {
                $this->holdRecoveryForBusyWorker($message, $recovery, $client, $busy);
                return;
            }
            $writer = WeakReference::create($client);
            $slot = ++$recovery->writeSlot;
            $client->sendAgentDelivery($message, fn (): bool => $this->permitRecoveryWrite($agentId, $id, $slot, $writer->get()));
        } catch (Throwable $failure) {
            Logger::error("Worker refused delivery {$id} for agent {$agentId}: {$failure->getMessage()}");
            if ($recovery->head() === $message) {
                $this->cancelAgentRecovery($message, ($this->agentAdmissions[$agentId] ?? null)?->channel($id));
            }
        }
    }

    /**
     * @param string $agentId Address admitted directly to a healthy IPC
     * @param int $id Identity of the original line
     * @param ?WorkerClient $writer Exact worker selected for the line
     * @return bool Whether the original physical line can take its first byte
     * @throws InvalidFormatException When a busy refusal cannot form its envelope
     */
    private function permitDirectSignalWrite(string $agentId, int $id, ?WorkerClient $writer): bool
    {
        $admissions = $this->agentAdmissions[$agentId] ?? null;
        $channel = $admissions?->channel($id);
        $message = $channel?->unwritten($id);
        if ($message === null || $writer?->ownsAgentDeliveries($channel) !== true || $message->peerReply?->withdrawSignalIfDue()) {
            return false;
        }
        $head = ($this->agentRecoveries[$agentId] ?? null)?->head();
        if ($head?->addressPosition === $id) {
            // A retry can reuse this writer while the old direct line still follows an earlier prefix.
            // Only the retry owns the first-byte position for this delivery.
            return false;
        }
        if ($writer->isDeparting()) {
            $channel->withdrawOffset($id);
            return false;
        }

        $busy = $writer->busy();
        $earlierRecovery = $head !== null && $head->addressPosition < $id;
        $expired = $this->agentSignalTimeMs() >= $message->deadlineAtMs;
        if (!$expired && !$earlierRecovery && $busy === null) {
            return true;
        }

        $refused = $this->queuesStopping || $this->preparingShutdown || $admissions->refuses($id) || !$channel->allowsRecovery($message);
        if ($expired || $refused) {
            $this->settleDirectSignalWithdrawal($message, $channel);
        } elseif (!$earlierRecovery && $busy !== null && $busy->endsAtOrAfter($message->deadlineAtMs)) {
            $this->settleDirectSignalWithdrawal($message, $channel, busy: $busy);
        } else {
            $this->settleDirectSignalWithdrawal($message, $channel, recover: true);
        }
        return false;
    }

    /**
     * @param DaemonAgentMessageDTO $message Exact direct admission and its original deadline
     * @param WorkerAgentDeliveries $channel Writer still owning the zero-byte line
     * @param bool $recover Whether the original position can wait in its address FIFO
     * @param ?WorkerBusy $busy Declaration already selected for a terminal busy refusal
     * @throws InvalidFormatException When a busy refusal cannot form its envelope
     */
    private function settleDirectSignalWithdrawal(
        DaemonAgentMessageDTO $message, WorkerAgentDeliveries $channel, bool $recover = false, ?WorkerBusy $busy = null,
    ): void {
        $failure = null;
        try {
            $this->withdrawUnwrittenAgentLine($message, $channel);
        } catch (Throwable $detachFailure) {
            // The line and its address index have already been removed before its deadline closes.
            $failure = $detachFailure;
        }
        try {
            if ($recover) {
                $this->queueAgentRecovery($message);
            } elseif ($busy !== null) {
                $this->refuseBusyAgentSignal($message, $busy);
            } else {
                $this->finishUnwrittenAgentDelivery($message);
            }
        } catch (Throwable $outcomeFailure) {
            $failure ??= $outcomeFailure;
        }
        try {
            if (!$recover) {
                $this->wakeAgentRecovery($message->agentId);
            }
        } finally {
            if ($failure !== null) {
                throw $failure;
            }
        }
    }

    /**
     * @param string $agentId Local address at the RT or socket write boundary
     * @param int $id Identity of the guarded line
     * @param int $slot Physical attempt within this FIFO
     * @param ?WorkerClient $writer Exact writer selected at admission
     * @return bool Whether this line can take its first byte now
     * @throws InvalidFormatException When a busy refusal cannot form its envelope
     */
    private function permitRecoveryWrite(string $agentId, int $id, int $slot, ?WorkerClient $writer): bool
    {
        $recovery = $this->agentRecoveries[$agentId] ?? null;
        $message = $recovery?->head();
        $channel = ($this->agentAdmissions[$agentId] ?? null)?->channel($id);
        if ($message?->addressPosition !== $id || $slot !== $recovery->writeSlot
            || $channel === null || $writer?->ownsAgentDeliveries($channel) !== true || $message->peerReply?->withdrawSignalIfDue()) {
            return false;
        }
        if ($writer->isDeparting()) {
            $channel->withdrawOffset($id);
            return false;
        }
        $allowed = $this->recoveryLineAllowed($message, $recovery, $channel);
        $busy = $allowed === true ? $writer->busy() : null;
        if ($allowed === true && $busy === null) {
            return true;
        }
        $this->withdrawUnwrittenAgentLine($message, $channel);
        if ($allowed === true) {
            $this->holdRecoveryForBusyWorker($message, $recovery, $writer, $busy);
        } elseif ($allowed === false && !$recovery->refuses($id)) {
            $recovery->rejectedWrite = $id;
        }
        $this->wakeAgentRecovery($agentId);
        return false;
    }

    /**
     * @param DaemonAgentMessageDTO $message Unwritten FIFO head with its original deadline
     * @param WorkerAgentRecovery $recovery Address waiting at this head
     * @param WorkerClient $client Live registered worker for the head
     * @param WorkerBusy $busy Current declaration on that link
     * @throws InvalidFormatException When a busy refusal cannot form its envelope
     */
    private function holdRecoveryForBusyWorker(
        DaemonAgentMessageDTO $message, WorkerAgentRecovery $recovery, WorkerClient $client, WorkerBusy $busy,
    ): void {
        if ($message->deadlineAtMs !== null && $busy->endsAtOrAfter($message->deadlineAtMs)) {
            $this->removeRecoveryLine($message);
            $this->refuseBusyAgentSignal($message, $busy);
            return;
        }
        $recovery->busyWorker = $client;
        $this->busySignalWaits[spl_object_id($client)][$message->agentId] = $message->addressPosition;
    }

    /**
     * @param string $agentId Address leaving its busy wait or rechecking its head
     * @param WorkerAgentRecovery $recovery FIFO holding the exact waiting link
     */
    private function clearBusySignalWait(string $agentId, WorkerAgentRecovery $recovery): void
    {
        $client = $recovery->busyWorker;
        $recovery->busyWorker = null;
        if ($client === null) {
            return;
        }
        $link = spl_object_id($client);
        unset($this->busySignalWaits[$link][$agentId]);
        if (($this->busySignalWaits[$link] ?? []) === []) {
            unset($this->busySignalWaits[$link]);
        }
    }

    /**
     * @param DaemonAgentMessageDTO $message Original obligation at the head of the address
     * @param WorkerAgentRecovery $recovery Current recovery cohort
     * @param ?WorkerAgentDeliveries $channel Channel already holding the retry, if any
     * @return ?bool True for an eligible head, false for a terminal fact, null to withdraw only this slot
     */
    private function recoveryLineAllowed(
        DaemonAgentMessageDTO $message, WorkerAgentRecovery $recovery, ?WorkerAgentDeliveries $channel,
    ): ?bool {
        if ($this->queuesStopping || $this->preparingShutdown || $recovery->rejectedWrite === $message->addressPosition
            || $recovery->refuses($message->addressPosition) || $message->writePermitted?->__invoke() === false
            || ($message->deadlineAtMs !== null && $this->agentSignalTimeMs() >= $message->deadlineAtMs)
            || $channel?->allowsRecovery($message) === false) {
            return false;
        }
        if ($message->boundChannel !== null) {
            $holder = $this->agentManager->getAgent($message->agentId);
            if ($message->boundChannel->detached || !$this->agentManager->isAgentStarted($message->agentId)
                || !$holder?->hasWorkerClient() || !$holder->getWorkerClient()->ownsAgentDeliveries($message->boundChannel)
                || $holder->getWorkerClient()->isDeparting()) {
                return false;
            }
        }
        if ($channel === null) {
            return true;
        }
        $agent = $this->parseAgentId($message->agentId);
        $placement = $this->signalPlacement($agent->type);
        if (!$this->allowsPlacementRecovery($agent->type, $agent->index)) {
            return false;
        }
        if (!$channel->detached && ($recovery->admittedOrder !== null || $placement !== null)) {
            $holder = $this->agentManager->getAgent($message->agentId);
            if ($holder?->hasWorkerClient() === true && $holder->getWorkerClient()->ownsAgentDeliveries($channel)
                && $recovery->admittedOrder?->equals($this->confirmedSignalOrder($message->agentId)) === true) {
                return true;
            }
        }
        try {
            $destination = Hilos::$sr?->placeAgentDestination(new AgentDestination($agent->type, $agent->index));
        } catch (EnvException) {
            Logger::error("Cannot confirm local placement for agent {$message->agentId} during signal recovery");
            return false;
        }
        if ($placement !== null || $recovery->admittedOrder !== null) {
            if ($destination instanceof RemoteAgentDestination && $this->confirmedRemoteSignalDestination($message->agentId, $destination) !== null) {
                return false;
            }
            return $channel->detached ? true : null;
        }
        // Removing the old POLICY placement wakes this FIFO before the detached cohort
        // hands its line back. Only the loss walk can release it to request placement again.
        return !$destination instanceof RemoteAgentDestination && !$destination instanceof UnknownAgentDestination;
    }

    /**
     * @param DaemonAgentMessageDTO $message Unwritten signal whose retry has ended
     * @param ?WorkerAgentDeliveries $channel Physical owner of the prepared or buffered line
     */
    private function cancelAgentRecovery(
        DaemonAgentMessageDTO $message, ?WorkerAgentDeliveries $channel,
    ): void {
        if ($channel !== null) {
            $this->withdrawUnwrittenAgentLine($message, $channel);
        }
        $this->removeRecoveryLine($message);
        $this->finishUnwrittenAgentDelivery($message);
    }

    /**
     * @param DaemonAgentMessageDTO $message Original obligation that no longer owns this physical attempt
     * @param WorkerAgentDeliveries $channel IPC holding the attempt
     */
    private function withdrawUnwrittenAgentLine(DaemonAgentMessageDTO $message, WorkerAgentDeliveries $channel): void
    {
        $channel->removeUnwritten($message);
        $this->releaseAgentLine($message);
    }

    /**
     * @param DaemonAgentMessageDTO $message Unwritten delivery whose worker cannot take it within its deadline
     * @param WorkerBusy $busy Declaration observed before the first byte
     * @throws InvalidFormatException When a busy refusal cannot form its envelope
     */
    private function refuseBusyAgentSignal(DaemonAgentMessageDTO $message, WorkerBusy $busy): void
    {
        $message->holdSlot?->finish();
        $this->reportAgentSignalRefusal($message, DeliveryRefusalReason::Busy, $busy->untilEpochMs);
    }

    /**
     * @param string $agentId Address whose earlier writes and lost admissions have settled
     * @param WorkerAgentRecovery $recovery Head that keeps its selected order until the first byte
     * @param ?int $fact Latest common or addressed fact since this FIFO began waiting
     * @return ?WorkerClient Confirmed replacement, absent during a start or after a local refusal
     */
    private function agentRecoveryWorker(string $agentId, WorkerAgentRecovery $recovery, ?int $fact): ?WorkerClient
    {
        $agent = $this->parseAgentId($agentId);
        try {
            $local = new AgentDestination($agent->type, $agent->index);
            if (!$this->allowsPlacementRecovery($agent->type, $agent->index)) {
                $this->refuseAgentRecovery($agentId);
                return null;
            }
            $placement = $this->signalPlacement($agent->type);
            if ($placement !== null) {
                if ($this->signalPlacementWaitsForStop($agentId)) {
                    return null;
                }
                $confirmed = $this->confirmedSignalOrder($agentId);
                if ($confirmed !== null) {
                    $recovery->admittedOrder = $confirmed;
                    $client = $this->agentManager->getAgent($agentId)->getWorkerClient();
                    return $client->isDeparting() ? null : $client;
                }
                $recovery->placementWakeSeen = $this->placementWakeGeneration;
                $this->placementWaits[$agentId] = $recovery;
                $order = $placement->localPlacementId($agentId);
                $destination = Hilos::$sr?->placeAgentDestination($local);
                $remote = $destination instanceof RemoteAgentDestination;
                if (($remote && $this->confirmedRemoteSignalDestination($agentId, $destination) !== null)
                    || (!$remote && $order === null && $this->agentManager->isAgentStarted($agentId))) {
                    $this->refuseAgentRecovery($agentId);
                    return null;
                }
                if ($order !== null || $this->agentManager->getAgent($agentId)?->hasWorkerClient() === true
                    || $this->signalPlacementAskWaits($agentId)) {
                    return null;
                }
                if ($fact !== null && $placement->onDemandRetryAt($agentId) !== null) {
                    $placement->invalidateOnDemandAsk($agentId, $fact);
                }
                $placement->requirePlacement($agent->type, $agent->index, admittedOrder: $recovery->admittedOrder);
                $destination = Hilos::$sr?->placeAgentDestination($local);
                if ($placement->localPlacementId($agentId) === null && $destination instanceof RemoteAgentDestination
                    && $this->confirmedRemoteSignalDestination($agentId, $destination) !== null) {
                    $this->refuseAgentRecovery($agentId);
                }
                return null;
            }
            $destination = Hilos::$sr?->placeAgentDestination($local);
            if ($destination instanceof RemoteAgentDestination || $destination instanceof UnknownAgentDestination) {
                $this->refuseAgentRecovery($agentId);
                return null;
            }
            if (!$this->agentManager->isAgentStarted($agentId)) {
                $this->ensureAgentUp($agent->type, $agent->index);
            }
            $holder = $this->agentManager->getAgent($agentId);
            if ($holder?->hasWorkerClient() === true) {
                $client = $holder->getWorkerClient();
                if ($client->isDeparting() && $this->agentManager->isAgentStarted($agentId)) {
                    return null;
                }
                if ($client->isRegistered() && !$client->isDeparting()) {
                    return $this->agentManager->isAgentStarted($agentId) ? $client : null;
                }
            } elseif ($this->isAgentAwaitingWorker($agentId) || $this->isAgentAwaitingStopReport($agentId)
                || $this->needsPlacementOrder($agent->type)) {
                return null;
            }
        } catch (HilosException) {
            Logger::debug("Local signal recovery could not start agent {$agentId}");
        }
        $this->refuseAgentRecovery($agentId);
        return null;
    }

    /** @param DaemonAgentMessageDTO $message Unwritten signal that can no longer reach its original local address */
    private function finishUnwrittenAgentDelivery(DaemonAgentMessageDTO $message): void
    {
        $message->holdSlot?->finish();
        if ($message->deliveryId === null) {
            Logger::debug("Signal {$message->signal->signalName->getName()} to {$message->agentId}: not_delivered");
            return;
        }
        $delivery = new WorkerAgentDelivery(
            $message->deliveryId, $message->signal->signalName->getName(), $message->agentId, $message->senderAgentId, $message->peerReply,
            $message->localSend,
        );
        $this->finishAgentDelivery($delivery, DeliveryOutcome::NotDelivered);
    }

    /**
     * @param DaemonAgentMessageDTO $message Original envelope refused before IPC admission
     * @param ?DeliveryRefusalReason $reason Terminal reason, absent when admission failed without a named refusal
     * @param ?int $until Exact UTC epoch milliseconds of a busy declaration
     * @throws InvalidFormatException When the refusal is inconsistent
     */
    private function reportAgentSignalRefusal(DaemonAgentMessageDTO $message, ?DeliveryRefusalReason $reason, ?int $until = null): void
    {
        $signal = $message->signal;
        $refusal = $reason === null ? null : new DeliveryRefusal($reason, $until);
        $signalName = $signal->signalName->getName();
        if (SignalDelivery::of($signal) === SignalDelivery::Unconfirmed) {
            Logger::debug($refusal?->describe($signalName, $message->agentId) ?? "Signal {$signalName} to {$message->agentId}: not_delivered");
            return;
        }
        if ($message->peerReply !== null) {
            if ($reason === null) {
                $message->peerReply->notDelivered();
            } else {
                $message->peerReply->refuse($reason, $until);
            }
            return;
        }
        if ($this->agentSignalOutcomeSink !== null) {
            if ($signal->signalType->getType() === SignalTypeConstants::ACTION) {
                $message->holdSlot?->finish();
            }
            ($this->agentSignalOutcomeSink)($reason === null ? DeliveryOutcome::NotDelivered : DeliveryOutcome::Refused,
                $refusal, $message->agentId, $signalName, $message->senderAgentId, $message->localSend, $signal);
            return;
        }

        if ($reason === DeliveryRefusalReason::StartRefused) {
            Logger::debug($refusal->describe($signalName, $message->agentId));
        } elseif ($refusal !== null) {
            Logger::warning($refusal->describe($signalName, $message->agentId));
        }
    }

    /**
     * Stop agent and remove from manager
     *
     * Sends agent_stop signal to worker and removes agent from agent manager.
     * No-op if agent is not running. An agent still waiting for a worker to connect has none to
     * be stopped on: the stop takes it out of the wait, and its record with it (HIL-998, HIL-1671).
     * An agent already linked to a worker is taken off the roster the same way, and the master
     * is told so frames held for its start are let go rather than left waiting (HIL-1041).
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index (optional)
     * @param ?AgentStartSink $immediateStartSink Synchronous reports for this call only; deferred reports use the registered sink
     * @param bool $keepPageMirrors Whether an in-place POLICY restart will settle their lifetime
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    protected function stopAgent(
        string $agentType, ?string $agentIndex = null, ?AgentStartSink $immediateStartSink = null, bool $keepPageMirrors = false,
    ): void {
        $agentId = $this->buildAgentId($agentType, $agentIndex);
        $this->refuseAgentRecovery($agentId);

        $awaiting = $this->agentsAwaitingStopReport[$agentId] ?? null;
        if ($awaiting !== null) {
            $awaiting->awaitedWorker->discardRestartPageMirrors($agentId);
            $this->removeStopReportWait($agentId);
            $this->reportWaitEndedWithoutStart($agentId, 'it was stopped while waiting for its earlier stop report', $immediateStartSink);

            return;
        }

        if (isset($this->agentsAwaitingWorker[$agentId])) {
            $this->removeWorkerWait($agentId);
            $this->reportWaitEndedWithoutStart($agentId, 'it was stopped while waiting for its worker to connect', $immediateStartSink);

            return;
        }

        $workerInfo = $this->agentManager->getAgentWorkerInfo($agentId);
        if ($workerInfo === null) {
            return;
        }

        $workerId = $this->agentManager->calculateWorkerId(
            $workerInfo->workerIndex,
            $workerInfo->isMonopolistic,
        );
        $workerClient = $this->findWorkerClientById($workerId);
        if ($workerClient === null) {
            return;
        }

        $workerClient->sendAgentStop($agentType, $agentIndex, $keepPageMirrors);
        $this->agentManager->removeAgent($agentId);
        $this->agentManager->reportAgentStopped($agentId, $immediateStartSink);
    }

    /**
     * Relays the aggregated re-hydrate verdict to the worker hosting the announcing agent (HIL-436).
     *
     * Resolves the worker for the composed agent id carried on the announcement.
     * Still a no-op when the agent is not (or no longer) hosted on this node: an agent that died
     * with its restore unfinished has no verdict to receive, and the run it left behind is the
     * supervisor's problem, not this relay's.
     *
     * Each of the three ways that happens now says so (HIL-694). They used to be silent returns,
     * which was affordable while the announcing agent kept a deadline of its own: an undelivered
     * verdict simply ran that timer out. It has none any more, so an undelivered verdict is a
     * restore that never finishes, and the only trace of why is written here. The three are told
     * apart on purpose - a verdict addressed to nobody, an agent nothing placed anywhere, and an
     * agent on a worker whose link is gone are three different faults with three different places
     * to look.
     *
     * @param DbReHydrateCompleteDTO $dto Verdict addressed to the agent that announced the swap
     */
    public function deliverDbReHydrateComplete(DbReHydrateCompleteDTO $dto): void
    {
        if ($dto->agentId === null) {
            Logger::error('DB re-hydrate verdict names no agent to deliver it to');

            return;
        }

        $workerInfo = $this->agentManager->getAgentWorkerInfo($dto->agentId);
        if ($workerInfo === null) {
            Logger::error("DB re-hydrate verdict undelivered: agent '{$dto->agentId}' is placed on no worker");

            return;
        }

        $workerClient = $this->findWorkerClientById($this->agentManager->calculateWorkerId(
            $workerInfo->workerIndex,
            $workerInfo->isMonopolistic,
        ));
        if ($workerClient === null) {
            Logger::error("DB re-hydrate verdict undelivered: the worker hosting '{$dto->agentId}' has no live link");

            return;
        }

        $workerClient->sendDbReHydrateComplete($dto);
    }

    /**
     * Asks for every agent this node hosts except the initiator to be stopped, for the
     * protected-mode freeze ({@see ProtectedModeAgentFreezer}).
     *
     * Snapshots this node's agent roster exactly like {@see onLostSingletonHost()} and queues it;
     * bounded preparation and then portions of up to PROTECTED_MODE_WALK_PER_PORTION stops run through
     * {@see advanceProtectedModeRoster()}, and the switch hears {@see ProtectedModeSwitch::onRosterStopped()} when the last one is.
     * Walking the whole roster inside this call used to hold the master's loop for as long as the
     * roster was long, and every client of the node waited on it (HIL-1012). The initiator agent is
     * left running so it can carry out the destructive operation the freeze protects, and so is
     * the mail pool and the public Status publisher. Bringing stopped agents back is the mirror seam,
     * landed in HIL-267 slice 7b.
     * A refreeze also snapshots replays already requested but still waiting for an old stop report;
     * their exact worker wait remains in place, and requesting a replay is not a new start.
     *
     * @param string $initiatorAgentType Initiator agent type left running
     * @param ?string $initiatorAgentIndex Initiator agent index, or null for a singleton initiator
     * @param ?VisitRestoreMark $recorded Visit check installed by the phase executor before this walk
     */
    public function stopAgentsForProtectedMode(string $initiatorAgentType, ?string $initiatorAgentIndex, ?VisitRestoreMark $recorded = null): void
    {
        ++$this->protectedModeRosterEpoch;
        $this->wakeVisitSettlement();
        $this->protectedModeRosterWork?->cancel();
        $this->captureVisitRestore($initiatorAgentType, $initiatorAgentIndex, $recorded);
        $this->protectedModeStoppedAgents = array_merge(
            $this->protectedModeStoppedAgents,
            $this->protectedModeResumeQueue ?? [],
            array_values($this->protectedModeWaitingReplays),
        );
        $this->protectedModeWalkWaitingReplays = count($this->protectedModeWaitingReplays);
        $this->protectedModeResumeQueue = null;
        $this->protectedModeStopQueue = [];
        $this->protectedModeStopInitiator = $this->buildAgentId($initiatorAgentType, $initiatorAgentIndex);
        // Capture once, before any external wait-removal hook can change the roster.
        $this->protectedModeStopPreparation = self::protectedModeStopCandidates(
            $this->agentsAwaitingWorker,
            $this->agentManager->getAgents(),
        );
        $this->protectedModeWalkPasses = 0;
        $this->protectedModeWalkAgents = 0;
        $this->protectedModeRosterWork?->markReady();
        $this->noteProtectedModeDiagnosticsChanged();
    }

    /**
     * The executor installs the full freeze before asking for the walk. Null means this process
     * holds no runtime state. An ordinary walk neither creates nor consumes a replacement.
     *
     * @param string $initiatorAgentType Agent kept alive by this walk
     * @param ?string $initiatorAgentIndex Its instance index
     * @param ?VisitRestoreMark $recorded Check derived from both sides of the RT transition
     */
    private function captureVisitRestore(string $initiatorAgentType, ?string $initiatorAgentIndex, ?VisitRestoreMark $recorded): void
    {
        $freeze = Hilos::$rt?->hilosProtectedModeRuntime;
        $this->stoppingForRestore = $freeze?->operation === BackupAgent::RESTORE_OPERATION
            || ($initiatorAgentType === HilosAgentType::HILOS_BACKUP && $freeze?->operation === null);
        if (!$this->stoppingForRestore) {
            return;
        }
        if ($freeze?->operation !== BackupAgent::RESTORE_OPERATION
            || $initiatorAgentType !== HilosAgentType::HILOS_BACKUP || $initiatorAgentIndex !== null
            || $freeze->initiatorAgentType !== $initiatorAgentType || $freeze->initiatorAgentIndex !== null
            || $freeze->entryMode !== StateProtectedModeRuntime::ENTRY_MODE_FREEZE || !$freeze->silencesUnstoppedWriters()) {
            $this->expectVisitRestore(new VisitRestoreMark(null));
            return;
        }
        // The phase executor saw the previous verification window and retained its settled or pending check.
        if ($recorded !== null && $recorded === $this->freezeStore?->visitRestore) {
            return;
        }
        $this->expectVisitRestore(VisitRestoreMark::forNode($freeze->freezeAttemptId, $freeze->freezeId));
    }

    /** @return bool Whether a roster portion can advance without a further report or process exit */
    private function protectedModeRosterRunnable(): bool
    {
        if ($this->protectedModeStopInitiator === null) {
            return $this->protectedModeResumeQueue !== null;
        }
        return $this->protectedModeStopPreparation !== null || $this->protectedModeStopQueue !== []
            || !$this->stoppingForRestore || $this->visitExecutions === [];
    }

    /** @param int $id Original process whose exit or ordered stop is established */
    private function endVisitExecution(int $id): void
    {
        if (!isset($this->visitExecutions[$id])) {
            return;
        }
        unset($this->visitExecutions[$id]);
        if ($this->stoppingForRestore && $this->visitExecutions === []) {
            $this->protectedModeRosterWork?->markReady();
        }
    }

    /**
     * @param array<string, AwaitingWorkerAgent> $waits Original waits, retaining exact incarnations
     * @param array<string, AgentDaemonInterface> $agents Original roster, excluding later arrivals
     * @return Generator<string, AwaitingWorkerAgent|AgentDaemonInterface> Finite request preparation
     */
    private static function protectedModeStopCandidates(array $waits, array $agents): Generator
    {
        yield from $waits;
        yield from $agents;
    }

    /**
     * Examines a bounded prefix before the first stop. Captured arrays retain their ordinary
     * PHP copy-on-write cost; this bounds filtering and external wait outcomes, not array copying.
     *
     * @param string $initiatorAgentId Agent spared by this request
     * @param int $epoch Exact request generation, checked after each external wait outcome
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    private function prepareProtectedModeStop(string $initiatorAgentId, int $epoch): void
    {
        $candidates = $this->protectedModeStopPreparation;
        for ($examined = 0; $examined < self::PROTECTED_MODE_PREPARATION_PER_PORTION && $candidates?->valid(); $examined++) {
            $agentId = $candidates->key();
            $candidate = $candidates->current();
            $candidates->next();
            if ($agentId === $initiatorAgentId
                || in_array($this->parseAgentId($agentId)->type, self::PROTECTED_MODE_PRESERVED_AGENT_TYPES, true)) {
                continue;
            }
            if ($candidate instanceof AwaitingWorkerAgent) {
                if (($this->agentsAwaitingWorker[$agentId] ?? null) === $candidate) {
                    $this->removeWorkerWait($agentId);
                    $this->reportWaitEndedWithoutStart(
                        $agentId,
                        'protected mode holds the node',
                        recovery: $this->refrozenPlacementRecovery($agentId, $candidate->placementId, remember: true),
                    );
                    Logger::info("Worker wait: agent {$agentId} left its wait for a worker, protected mode holds the node");
                }
            } elseif ($this->agentManager->hasAgent($agentId) && $this->agentManager->getAgent($agentId) === $candidate) {
                $this->protectedModeStopQueue[$agentId] = $candidate;
            }
            if ($this->protectedModeRosterEpoch !== $epoch) {
                return;
            }
        }
        if ($candidates !== null && !$candidates->valid()) {
            $this->protectedModeStopPreparation = null;
        }
    }

    /**
     * Names the agents this node has asked for and not yet heard back about
     * ({@see ProtectedModeAgentFreezer::agentsStillStarting()}).
     *
     * Read off the roster itself: an agent is here the moment it is registered, and started only
     * once its worker has reported it. Everything between those two moments is a start in flight,
     * and a freeze entered on top of one costs the node that agent.
     *
     * So is an agent WAITING FOR A WORKER to connect ({@see isAgentAwaitingWorker()}, HIL-998,
     * HIL-1671): its record is linked to no worker yet, but somebody asked for it and the wait ends
     * by a deadline, seated or refused.
     *
     * Any other agent linked to no worker is not a start in flight, and this is why the link is
     * asked about here. A start that found no free worker used to throw and leave its record
     * behind ({@see startAgentInternal()}); it rolls the record back now (HIL-999), and a waiting
     * agent's record is taken away when its wait ends, so the link check stays as the guard for
     * any path that can still leave an unlinked record: the node then holds an agent nobody was
     * ever asked to run, and no report about it will ever arrive. Counted as a start in flight,
     * such a record made every freeze from then on wait out the entry gate's whole deadline and
     * go in on top of it: measured in run 0232, nine holds of five seconds each, always on the
     * same three agents, and exactly the three whose start reports the run was short of.
     *
     * @return list<string> Ids of agents whose start was asked for and not reported yet
     */
    public function agentsStillStarting(): array
    {
        $starting = [];
        foreach ($this->agentManager->getAgents() as $agentId => $agentDaemon) {
            if ($this->isAgentAwaitingWorker($agentId)) {
                $starting[] = $agentId;
                continue;
            }

            if (!$agentDaemon->hasWorkerClient() || $this->agentManager->isAgentStarted($agentId)) {
                continue;
            }

            $starting[] = $agentId;
        }

        return $starting;
    }

    /**
     * Names the agents {@see stopAgentsForProtectedMode()} stopped for the freeze in flight.
     *
     * Read-only: this is what `protected-mode:inspect` reports as this node's own view of the
     * freeze ({@see ProtectedModeSnapshotSource}), next to the runtime row. The row alone
     * would not answer whether the freeze took hold here - it says the mode is on, while this
     * says the roster it took down on this node. Neither claim is a cluster-wide quiescence
     * verdict.
     *
     * Returns the ids rather than the parsed pairs so the reply speaks the same vocabulary as
     * the freeze log and the agent-start gate, and so the id spelling stays owned by the one
     * class that builds it.
     *
     * @return list<string> Agent ids stopped for the current freeze, empty outside one
     */
    public function getProtectedModeStoppedAgents(): array
    {
        return array_map(
            fn(FrozenAgentPlacement $stopped): string => $this->buildAgentId(
                $stopped->agent->type,
                $stopped->agent->index,
            ),
            $this->protectedModeStoppedAgents,
        );
    }

    /**
     * Current hold this node keeps for the freeze, read from this server's memory.
     *
     * The count is the distinct agents still held: remembered stops and the resume queue the walk
     * has not asked to start yet. A start already asked for has left that union, and the stop
     * queue is not in it — those agents are still running. The preserved types are the one policy
     * both gates already pass, in that policy's order. The gate flag is the same phase verdict
     * the inspect snapshot reports once the row is mounted, and false when the row is absent.
     * Unpublished null stays the row's own contract: publishing refuses to write until the row
     * is there.
     *
     * @return array{stoppedAgentCount: int, preservedAgentTypes: list<string>, agentStartGateClosed: bool} Hold this node would publish
     */
    public function getProtectedModeAgentDiagnostics(): array
    {
        $heldAgentIds = [];
        foreach ([...$this->protectedModeStoppedAgents, ...($this->protectedModeResumeQueue ?? [])] as $frozen) {
            $heldAgentIds[$this->buildAgentId($frozen->agent->type, $frozen->agent->index)] = true;
        }

        return [
            StateProtectedModeRuntime::stoppedAgentCount => count($heldAgentIds),
            StateProtectedModeRuntime::preservedAgentTypes => self::PROTECTED_MODE_PRESERVED_AGENT_TYPES,
            StateProtectedModeRuntime::agentStartGateClosed => Hilos::$rt?->hilosProtectedModeRuntime !== null
                && Hilos::$rt->hilosProtectedModeRuntime->phase !== StateProtectedModeRuntime::PHASE_INACTIVE
                && Hilos::$rt->hilosProtectedModeRuntime->phase !== StateProtectedModeRuntime::PHASE_VERIFYING,
        ];
    }

    /**
     * Whether the freeze in flight stopped this agent on this node and the lift has not asked for it back yet.
     *
     * Read off the remembered set and the replay queue, the two places such an agent stands between
     * its stop and its turn in the walk. A stop over an unfinished lift moves the queue back into the
     * set (stopAgentsForProtectedMode()), together with requested replays still awaiting an old stop
     * report. The initiator and preserved types are never stopped, so never here; once the walk has
     * asked for the agent it is an ordinary start under way until a refreeze inherits it. A request
     * does not prove the agent started. The master asks this to hold a connection's close for the
     * agent rather than drop it (HIL-1208).
     *
     * @param string $agentType Agent type to ask about
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @return bool Whether that agent still awaits the protected-mode lift
     */
    public function awaitsProtectedModeResume(string $agentType, ?string $agentIndex): bool
    {
        $agentId = $this->buildAgentId($agentType, $agentIndex);
        foreach ([...$this->protectedModeStoppedAgents, ...($this->protectedModeResumeQueue ?? [])] as $frozen) {
            if ($this->buildAgentId($frozen->agent->type, $frozen->agent->index) === $agentId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Asks for the agents {@see stopAgentsForProtectedMode()} stopped for this freeze to be brought
     * back, when it lifts ({@see ProtectedModeAgentFreezer}).
     *
     * Queues exactly the remembered set; {@see advanceProtectedModeRoster()} replays it in portions of up to
     * PROTECTED_MODE_WALK_PER_PORTION agents per master pass through the same local start bootstrap and placement use, so each agent
     * comes back on this node as it was, and the placement and worker gates silently drop any that
     * no longer belong here (e.g. a cluster-singleton whose node lost leadership during the
     * freeze). The replay carries the placement sanction, because the remembered set is itself the
     * record of one: every agent in it was running here, so it had already passed the gate. Without
     * the sanction a {@see AgentPlacement::POLICY} agent would be refused on the very node placement
     * chose for it, and nothing would ask for it again while its placement record stands. Clears
     * the remembered set up front so a second call adds nothing, and contains a per-agent start
     * failure so one bad restart never strands the rest. Nothing has to be un-set first: the
     * executor writes the phase before it calls this, and the freeze gate lets starts through on
     * both phases that resume - the verification window and inactive - so each replayed start
     * passes it on its own. The walk ends by firing {@see onProtectedModeLifted()} for whatever
     * else the application wants back, and then telling the switch
     * {@see ProtectedModeSwitch::onRosterResumed()}.
     * The set includes requested replays inherited by a refreeze while they awaited an old stop.
     * Replaying them merges with that wait; it never releases the old report or write barrier early.
     */
    public function resumeAgentsForProtectedMode(): void
    {
        ++$this->protectedModeRosterEpoch;
        $this->protectedModeRosterWork?->cancel();
        // Entries not reached by a superseded stop are still running.
        $this->protectedModeStopQueue = [];
        $this->protectedModeStopPreparation = null;
        $this->protectedModeStopInitiator = null;
        $this->stoppingForRestore = false;

        // A lift over an unfinished lift - the window opened and the mode lifted before the window's
        // replay was done - keeps what the first had not asked for yet, in front of anything new.
        $this->protectedModeResumeQueue = [...$this->protectedModeResumeQueue ?? [], ...$this->protectedModeStoppedAgents];
        $this->protectedModeStoppedAgents = [];
        $this->protectedModeWalkPasses = 0;
        $this->protectedModeWalkAgents = 0;
        $this->protectedModeWalkWaitingReplays = 0;
        $this->protectedModeRosterWork?->markReady();
        $this->noteProtectedModeDiagnosticsChanged();
    }

    /**
     * Writes this node's hold onto the freeze row when the tuple has changed.
     *
     * Called by the dirty native duty after a source or roster fact. The row has to be mounted;
     * without it the four diagnostic fields stay null. The comparison is the row itself, so an
     * unchanged tuple never calls the action. The node id is this master's local id, and the
     * standalone id when the cluster facade is absent — the same rule as the cluster-node roster.
     * The write does not move the phase or the gate, and it adds no peer frame of its own: the
     * row's existing sync is what this node's workers already receive. A write the full ordinary
     * FIFO refuses changes nothing and leaves the tuple dirty for the next fact.
     *
     * @throws InvalidFormatException When the preserved agent types are not a list of strings
     * @throws RtActionsCollectionNameNullException When the freeze row cannot name its collection
     * @throws RtTruthSourceWriteNotAllowedException When this master is not the truth source of the row
     * @throws EnvException When the cluster-enabled flag or a cluster env value cannot be read
     * @throws ClusterConfigurationException When cluster mode is on and the node config is missing or invalid
     * @throws ClusterDisabledException When the cluster reports itself on and then refuses its identity
     * @throws HilosException Whatever the row's read of the diagnostics or the preparation of its RT operation raises
     * @throws InvalidArgumentException When the queued RT-sync signal cannot be named
     */
    protected function publishProtectedModeAgentDiagnostics(): void
    {
        if (Hilos::$rt?->hilosProtectedModeRuntime === null) {
            return;
        }

        $diagnostics = $this->getProtectedModeAgentDiagnostics();
        $nodeId = Hilos::$cluster?->localNodeId() ?? StateHilosClusterNode::STANDALONE_NODE_ID;
        if (
            Hilos::$rt->hilosProtectedModeRuntime->diagnosticsNodeId === $nodeId
            && Hilos::$rt->hilosProtectedModeRuntime->stoppedAgentCount
                === $diagnostics[StateProtectedModeRuntime::stoppedAgentCount]
            && Hilos::$rt->hilosProtectedModeRuntime->preservedAgentTypes
                === $diagnostics[StateProtectedModeRuntime::preservedAgentTypes]
            && Hilos::$rt->hilosProtectedModeRuntime->agentStartGateClosed
                === $diagnostics[StateProtectedModeRuntime::agentStartGateClosed]
        ) {
            return;
        }

        try {
            Hilos::$rt->hilosProtectedModeRuntime->actions->updateAgentDiagnostics(
                $nodeId,
                $diagnostics[StateProtectedModeRuntime::stoppedAgentCount],
                $diagnostics[StateProtectedModeRuntime::preservedAgentTypes],
                $diagnostics[StateProtectedModeRuntime::agentStartGateClosed],
            );
        } catch (RtWriteBackpressureException) {
            // Refused before the row changed: the tuple stays unpublished, and the next fact that
            // dirties it publishes it again.
            $this->protectedModeDiagnosticsDirty = true;
        }
    }

    /**
     * Takes one step of the protected-mode roster walk in flight, if there is one.
     *
     * Preparation examines a finite bounded prefix, then each portion stops or replays up to
     * PROTECTED_MODE_WALK_PER_PORTION agents and checks the epoch before each next one.
     * A runnable tail joins the native FIFO again without waiting for another input or timer.
     * A stop and a lift are never both in flight. External hooks may replace the epoch; the old
     * portion must not finish or cancel its replacement.
     *
     * @throws RtActionsCollectionNameNullException When the switch a finished walk tells cannot name its row
     * @throws RtTruthSourceWriteNotAllowedException When that switch writes a row this master is not the truth source of
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws RtActionsStateCollectionNullException When reporting a failed replay cannot reach the cluster registry
     * @throws StatusComponentDeclarationException When the lift reads an invalid enabled Status catalog
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    protected function advanceProtectedModeRoster(): void
    {
        $this->protectedModeRosterWork?->cancel();
        if (!$this->protectedModeRosterRunnable()) {
            return;
        }
        $epoch = $this->protectedModeRosterEpoch;
        try {
            if ($this->protectedModeStopInitiator !== null) {
                $this->prepareProtectedModeStop($this->protectedModeStopInitiator, $epoch);
                if ($this->protectedModeRosterEpoch === $epoch && $this->protectedModeStopPreparation === null) {
                    $this->advanceProtectedModeStop($this->protectedModeStopInitiator);
                }
            } elseif ($this->protectedModeResumeQueue !== null) {
                $this->advanceProtectedModeResume();
            }
        } finally {
            if ($this->protectedModeRosterEpoch === $epoch) {
                $this->noteProtectedModeDiagnosticsChanged();
                if ($this->protectedModeRosterRunnable()) {
                    $this->protectedModeRosterWork?->markReady();
                }
            }
        }
    }

    /**
     * Stops the next portion of queued agents for the freeze being entered, and closes the walk after the last.
     *
     * An agent that left the roster before its turn is not remembered: it was not running when the
     * freeze reached it, which is what the snapshot would have said had it been taken a pass later.
     *
     * @param string $initiatorAgentId Initiator agent id the stop leaves running, for the log line
     * @throws RtActionsCollectionNameNullException When the switch told about the stopped roster cannot name its row
     * @throws RtTruthSourceWriteNotAllowedException When that switch writes a row this master is not the truth source of
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    private function advanceProtectedModeStop(string $initiatorAgentId): void
    {
        $epoch = $this->protectedModeRosterEpoch;
        $this->protectedModeWalkPasses++;

        for (
            $left = self::PROTECTED_MODE_WALK_PER_PORTION;
            $left > 0 && $this->protectedModeRosterEpoch === $epoch && $this->protectedModeStopQueue !== [];
            $left--
        ) {
            $agentId = array_key_first($this->protectedModeStopQueue);
            $candidate = $this->protectedModeStopQueue[$agentId];
            unset($this->protectedModeStopQueue[$agentId]);
            if ($this->agentManager->hasAgent($agentId) && $this->agentManager->getAgent($agentId) === $candidate) {
                $parsed = $this->parseAgentId($agentId);

                // Read before the stop, not after: stopAgent() takes the agent off the roster, and with
                // it the only record of the worker the lift should hand it back to.
                $workerInfo = $this->agentManager->getAgentWorkerInfo($agentId);
                $placement = Hilos::$cluster?->placement();
                $placementId = $placement?->localPlacementId($agentId);
                if ($placementId !== null) {
                    if ($this->isPolicyPlacement($parsed->type)) {
                        $placement->beginLocalPlacementRecovery($agentId, $placementId);
                    }
                    $placement->suspendLocalPlacement($agentId, $placementId);
                }
                $this->protectedModeStoppedAgents[] = new FrozenAgentPlacement(
                    $parsed,
                    $workerInfo === null
                        ? null
                        : $this->agentManager->calculateWorkerId($workerInfo->workerIndex, $workerInfo->isMonopolistic),
                    $placementId,
                );
                $this->protectedModeWalkAgents++;
                $this->stopAgent($parsed->type, $parsed->index);
            }
        }

        if ($this->protectedModeRosterEpoch !== $epoch || $this->protectedModeStopQueue !== []
            || ($this->stoppingForRestore && $this->visitExecutions !== [])) {
            return;
        }

        $this->stoppingForRestore = false;
        $this->protectedModeStopInitiator = null;
        $this->protectedModeRosterWork?->cancel();
        $this->noteProtectedModeDiagnosticsChanged();

        // Say the freeze took hold: a restore log otherwise shows the decision to freeze but
        // nothing about the roster it actually stopped on this node, nor how long that took.
        Logger::info(
            'Protected mode: froze this node for ' . $initiatorAgentId . ', stopped '
            . $this->protectedModeWalkAgents . ' agent(s) over ' . $this->protectedModeWalkPasses . ' pass(es)'
            . ', kept ' . $this->protectedModeWalkWaitingReplays . ' waiting replay(s) for the lift',
        );

        Hilos::$cluster?->protectedMode()?->onRosterStopped();
    }

    /**
     * Brings the next portion of queued agents back for the lift in flight, and closes the walk after the last.
     *
     * @throws StatusComponentDeclarationException When the lift reads an invalid enabled Status catalog
     */
    private function advanceProtectedModeResume(): void
    {
        $epoch = $this->protectedModeRosterEpoch;
        $this->protectedModeWalkPasses++;

        for (
            $left = self::PROTECTED_MODE_WALK_PER_PORTION;
            $left > 0 && $this->protectedModeRosterEpoch === $epoch && $this->protectedModeResumeQueue !== [];
            $left--
        ) {
            $key = array_key_first($this->protectedModeResumeQueue);
            $frozen = $this->protectedModeResumeQueue[$key];
            unset($this->protectedModeResumeQueue[$key]);
            $this->protectedModeWalkAgents++;
            $agentId = $this->buildAgentId($frozen->agent->type, $frozen->agent->index);
            if ($frozen->placementId !== null && $this->isPolicyPlacement($frozen->agent->type)
                && !$this->protectedModeRefusesStart($frozen->agent->type, $frozen->agent->index)
                && !$this->rtClaimRefusesStart($frozen->agent->type, $frozen->agent->index)) {
                Hilos::$cluster?->placement()?->beginLocalPlacementRecovery($agentId, $frozen->placementId);
            }
            try {
                $this->startAgentInternal(
                    $frozen->agent->type,
                    $frozen->agent->index,
                    true,
                    $frozen->workerId,
                    protectedModeReplay: true,
                    placementId: $frozen->placementId,
                );
            } catch (Throwable $e) {
                Logger::error("Protected mode: failed to resume agent {$agentId}: {$e->getMessage()}");
                $this->reportPlacementStartFailure($agentId, $frozen->placementId, $e->getMessage());
            } finally {
                Hilos::$cluster?->protectedModeEntryGate()?->noteRosterChanged();
                $this->agentHoldWake?->__invoke($agentId);
            }
        }

        if ($this->protectedModeRosterEpoch !== $epoch || $this->protectedModeResumeQueue !== []) {
            return;
        }

        $this->protectedModeResumeQueue = null;
        $this->protectedModeRosterWork?->cancel();
        $this->noteProtectedModeDiagnosticsChanged();
        Hilos::$cluster?->protectedModeEntryGate()?->noteRosterChanged();
        $passes = $this->protectedModeWalkPasses;
        $agents = $this->protectedModeWalkAgents;
        $this->agentHoldWake?->__invoke(null);
        if ($this->protectedModeRosterEpoch !== $epoch) {
            return;
        }

        Logger::info(
            'Protected mode: brought back ' . $agents . ' agent(s) over ' . $passes . ' pass(es)',
        );

        $this->onProtectedModeLifted();
        if ($this->protectedModeRosterEpoch === $epoch) {
            Hilos::$cluster?->protectedMode()?->onRosterResumed();
        }
    }

    /**
     * Called on this node whenever the protected-mode freeze gives the system back, after the
     * remembered roster has been replayed.
     *
     * That is twice per freeze that goes the whole way, not once: the verification window resumes
     * the agents while the freeze still stands, and the final lift resumes them again. An override
     * therefore has to be safe to run twice, and has to expect what it started to be stopped again -
     * an operator closing the window back re-freezes the node through
     * {@see stopAgentsForProtectedMode()}, which walks the whole roster, and there is no hook on
     * that side. It is the same bargain {@see onInitialWorkersReady()} already makes with the
     * freeze; what the window adds is that it now happens mid-operation rather than only at the end.
     *
     * The framework brings back only what it knows: the agents the freeze itself stopped, plus
     * the per-node registry list, enabled leader-hosted Change Log agents, Status components and delivery
     * channel owners this default starts.
     * Anything else this node was running is the application's call - a project that starts local agents by overriding
     * {@see onInitialWorkersReady()} has to override this hook too, or those agents stay down
     * until something else starts them. The default is not redundant with the replayed roster:
     * the roster is captured once on entry, so an agent whose start the gate refused during the
     * freeze (a worker re-registering after a crash, a cluster placement) is in no list at all.
     * {@see startAgent()} is idempotent, so replaying a still-running agent is a no-op.
     *
     * @throws StatusComponentDeclarationException When the enabled Status catalog is invalid
     */
    protected function onProtectedModeLifted(): void
    {
        $this->startPerNodeAgents();
        $this->startChangeLogAgent();
        $this->startStatusComponentAgents();
        $this->startDeliveryChannelOwners();
    }

    /**
     * Resolves the capability tags an agent type requires, for the leader's placement
     * hard-check ({@see PlacementExecutor}).
     *
     * Builds a throwaway agent daemon to read its type-level requirement without
     * registering it or touching a worker.
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index (optional)
     * @return list<string> Required capability tags; empty when the agent runs anywhere
     * @throws AgentDaemonCreationFailedException If the agent daemon cannot be built
     * @throws HilosException Whatever the project's agent-daemon factory raises
     */
    public function requiredCapabilities(string $agentType, ?string $agentIndex): array
    {
        return $this->agentManager->instantiateAgentDaemon($agentType, $agentIndex)->requiredCapabilities();
    }

    /**
     * @param string $agentType Agent type
     * @param ?string $agentIndex Exact address index, or null for a singleton
     * @return list<string> Immutable mandatory tags if the daemon supplies them
     */
    public function fixedRequiredCapabilities(string $agentType, ?string $agentIndex): array
    {
        try {
            $daemon = $this->agentManager->instantiateAgentDaemon($agentType, $agentIndex);
            return $daemon instanceof AbstractAgentDaemon ? $daemon->fixedRequiredCapabilities() : [];
        } catch (HilosException) {
            return [];
        }
    }

    /**
     * Resolves the resource cost an agent declares, for the leader's capacity accounting
     * ({@see PlacementExecutor}).
     *
     * Builds a throwaway agent daemon to read its cost without registering it or touching a
     * worker, mirroring {@see requiredCapabilities()}. This runs on the leader's master loop, which
     * is why the cost must come from the agent type, index and constants, without I/O.
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index (optional)
     * @return ResourceProfile Project cost; empty when the agent adds nothing to its slot
     * @throws LogicException When the agent declares a negative cost or the reserved slot
     * @throws AgentDaemonCreationFailedException If the agent daemon cannot be built
     * @throws HilosException Whatever the project's agent-daemon factory raises
     */
    public function placementProfile(string $agentType, ?string $agentIndex): ResourceProfile
    {
        return $this->agentManager->instantiateAgentDaemon($agentType, $agentIndex)->placementProfile();
    }

    /**
     * Launches a placed agent on this node and returns the worker it landed on
     * ({@see PlacementExecutor}).
     *
     * Reuses the ordinary local start — no new spawn logic — so a placed agent is hosted exactly
     * like a locally-started one, then reads back the worker id the agent manager recorded. This
     * is the one entry that carries the placement sanction, so it is also the only way a
     * {@see AgentPlacement::POLICY} agent comes up on a node that is not the leader.
     *
     * A start waiting for a worker to connect or for an earlier stop report is accepted and
     * answered with null; {@see placedWorkerId()} names its worker once it is seated.
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index (optional)
     * @param ?AgentStartSink $immediateStartSink Synchronous reports for this call only; deferred reports use the registered sink
     * @return ?int Worker id the agent was placed on (negative = monopolistic, positive = regular), or
     *     null while the agent waits for a worker or an earlier stop report
     * @throws AgentDaemonCreationFailedException If the agent daemon cannot be built
     * @throws NoSuitableWorkerException If no suitable worker is available to host it
     * @throws AgentNotLinkedToWorkerException If the agent is neither linked nor waiting for a start
     * @throws HilosException Whatever the project's agent-daemon factory raises
     */
    public function executePlacement(string $agentType, ?string $agentIndex, ?AgentStartSink $immediateStartSink = null): ?int
    {
        $agentId = $this->buildAgentId($agentType, $agentIndex);
        $this->startAgentInternal(
            $agentType, $agentIndex, true, immediateStartSink: $immediateStartSink,
            placementId: Hilos::$cluster?->placement()?->localPlacementId($agentId),
        );

        $workerId = $this->placedWorkerId($agentType, $agentIndex);
        if ($workerId === null && !$this->isAgentAwaitingWorker($agentId) && !$this->isAgentAwaitingStopReport($agentId)) {
            throw new AgentNotLinkedToWorkerException($agentId);
        }

        return $workerId;
    }

    /**
     * Returns the worker a placed agent was seated on ({@see PlacementExecutor}).
     *
     * Read off the link, not the roster's worker id: a waiting agent's record carries the
     * placeholder index until it is seated, and that is not a worker.
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index (optional)
     * @return ?int Worker id once the agent is seated, null while its start is still waiting
     */
    public function placedWorkerId(string $agentType, ?string $agentIndex): ?int
    {
        $agentId = $this->buildAgentId($agentType, $agentIndex);
        if ($this->agentManager->getAgent($agentId)?->hasWorkerClient() !== true) {
            return null;
        }

        return $this->agentManager->getAgentWorkerId($agentId);
    }

    /**
     * Reads the declaration off the link of the worker the agent sits on ({@see PlacementExecutor}).
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index (optional)
     * @return ?int Declared end (UTC, epoch ms), or null when nothing is declared or the agent has no worker
     */
    public function busyUntilMs(string $agentType, ?string $agentIndex): ?int
    {
        $workerId = $this->placedWorkerId($agentType, $agentIndex);

        return $workerId === null ? null : $this->findWorkerClientById($workerId)?->busy()?->untilEpochMs;
    }

    /**
     * Stops a local agent and asks the ordinary start to bring it back on its former worker.
     *
     * @param string $agentType Agent type to restart
     * @param ?string $agentIndex Agent index, or null for a singleton
     * @param bool $placedByLeader Whether the leader sanctioned this placement
     * @param ?AgentStartSink $immediateStartSink Synchronous reports for this call only; deferred reports use the registered sink
     * @throws LogicException When the old instance could not be taken off the roster
     * @throws AgentDaemonCreationFailedException If the new agent daemon cannot be built
     * @throws NoSuitableWorkerException If no worker can host the new instance
     * @throws HilosException Whatever the project's agent-daemon factory raises
     */
    public function restartAgentHere(string $agentType, ?string $agentIndex, bool $placedByLeader, ?AgentStartSink $immediateStartSink = null): void
    {
        $agentId = $this->buildAgentId($agentType, $agentIndex);
        $oldWorkerId = $this->placedWorkerId($agentType, $agentIndex);
        $oldLink = $oldWorkerId === null ? null : $this->agentManager->getAgent($agentId)?->getWorkerClient();
        $placementId = $placedByLeader ? Hilos::$cluster?->placement()?->localPlacementId($agentId) : null;
        $keepPageMirrors = $oldLink !== null && !$oldLink->shouldClose() && $this->isPolicyPlacement($agentType)
            && $this->findWorkerClientById($oldWorkerId) === $oldLink;
        try {
            $this->stopAgent($agentType, $agentIndex, $immediateStartSink, $keepPageMirrors);
            if ($this->agentManager->hasAgent($agentId)) {
                throw new LogicException("Agent {$agentId} could not be stopped");
            }

            $this->startAgentInternal(
                $agentType, $agentIndex, $placedByLeader, $oldWorkerId, immediateStartSink: $immediateStartSink,
                placementId: $placementId,
            );
        } finally {
            if ($keepPageMirrors && ($this->agentsAwaitingStopReport[$agentId]->awaitedWorker ?? null) !== $oldLink) {
                $oldLink->discardRestartPageMirrors($agentId);
            }
        }
    }

    /**
     * Puts an exact release on its old IPC during the restart's stop wait or pending start.
     *
     * @param DaemonAgentMessageDTO $release Historical page release already addressed to this node
     */
    public function releaseRestartPageMirror(DaemonAgentMessageDTO $release): void
    {
        $awaiting = $this->agentsAwaitingStopReport[$release->agentId] ?? null;
        if ($awaiting !== null) {
            $awaiting->awaitedWorker->releaseRestartPageMirror($release);
            return;
        }
        $agent = $this->agentManager->getAgent($release->agentId);
        if ($agent?->hasWorkerClient() === true) {
            $agent->getWorkerClient()->releaseRestartPageMirror($release);
        }
    }

    /**
     * @param ConnectionsOrder $order Exact opening named by the release
     * @param ConnectionsApplied $identity Publisher and process owning the order
     * @return ?WorkerClient Original IPC still holding the opening
     */
    public function pageReleaseWorker(ConnectionsOrder $order, ConnectionsApplied $identity): ?WorkerClient
    {
        foreach ($this->clients as $worker) {
            if ($worker instanceof WorkerClient && $worker->hasPeerPageOpening($order, $identity)) {
                return $worker;
            }
        }
        return null;
    }

    /**
     * @param string $agentType Agent type asking to start
     * @param ?string $agentIndex Agent index, or null for a singleton
     * @return bool Whether protected mode currently refuses its start
     */
    public function refusesStartUnderProtectedMode(string $agentType, ?string $agentIndex): bool
    {
        return $this->protectedModeRefusesStart($agentType, $agentIndex);
    }

    /**
     * Stops a placed agent on this node ({@see PlacementExecutor}); a no-op when it is not
     * running.
     *
     * $stopped waits on the connection the stopped instance is still awaited on - the one just sent its stop, or the
     * one whose earlier report a start waited for - until the report, or the connection's departure, is behind the
     * writes the workers streamed before it ({@see self::stoppedInstanceLink()}, {@see self::settleStopReport()}). With
     * no such connection - nothing ran, or the agent only waited for a worker - it runs at once. $stopped may raise: what
     * it raises reaches whoever ended the wait - this call, the report read or the connection's departure, or the
     * write that settled - and the other callers waiting on the connection for the same instance are told all the same.
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index (optional)
     * @param ?Closure(): void $stopped Told that the stopped instance is gone, or null when nobody waits for it
     * @param ?AgentStartSink $immediateStartSink Synchronous reports for this call only; deferred reports use the registered sink
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    public function revokePlacement(
        string $agentType,
        ?string $agentIndex,
        ?Closure $stopped = null,
        ?AgentStartSink $immediateStartSink = null,
    ): void
    {
        $agentId = $this->buildAgentId($agentType, $agentIndex);
        $worker = $this->agentManager->getAgent($agentId);
        $client = $worker?->hasWorkerClient() ? $worker->getWorkerClient() : null;
        $link = $client === null ? $this->stoppedInstanceLink($agentId) : spl_object_id($client);
        try {
            $this->stopAgent($agentType, $agentIndex, $immediateStartSink);
        } finally {
            if ($stopped !== null) {
                $stillWaiting = $client !== null ? $this->stopReportHolds($client, $agentId) : $link === $this->stoppedInstanceLink($agentId);
                $this->completeWorkerStopOnLink($agentId, $stillWaiting ? $link : null, $stopped);
            }
        }
    }

    /**
     * @param string $agentId Agent whose stop is outstanding
     * @param ?int $link Exact worker connection, or null if no worker owes the stop
     * @param Closure(): void $stopped Completion after the report and streamed writes
     */
    private function completeWorkerStopOnLink(string $agentId, ?int $link, Closure $stopped): void
    {
        if ($link === null) {
            $stopped();
            return;
        }
        $this->stopCompletions[$link][$agentId][] = $stopped;
    }

    /**
     * Prepare server for shutdown
     *
     * Stops accepting new connections and sends stop signal to all worker processes.
     */
    public function prepareShutdown(): void
    {
        parent::prepareShutdown();

        // Send stop signal to all worker processes
        $this->stop();
    }

    /**
     * Check if server is ready to shutdown
     *
     * Ready when every worker process has exited and every linked worker connection is closed.
     * The master reads a connection one buffer at a time, so an exited worker's last frames
     * may still be in its socket (HIL-1207); the second stop wave also waits on this fact.
     *
     * @return bool True if ready to shutdown
     */
    public function isReadyToShutdown(): bool
    {
        return $this->workers === [] && $this->retiredWorkerProcesses === [] && !$this->linkedWorkerConnectionOpen();
    }

    /**
     * Requests the enabled leader-hosted Change Log agents through the ordinary start gates, containing each failure.
     * NODE replicas and POLICY singletons keep their existing bootstrap and placement paths.
     * A refused first start under freeze is retried on lift even when no roster entry was remembered.
     */
    private function startChangeLogAgent(): void
    {
        if (!Hilos::hasFeature(HilosFeature::CHANGE_LOG) || !$this->amClusterLeader()) {
            return;
        }

        foreach ([HilosAgentType::HILOS_CHANGE_LOG, HilosAgentType::HILOS_CHANGE_LOG_ARCHIVER] as $agentType) {
            $registryEntry = Hilos::appClass()::AGENTS[$agentType] ?? null;
            if (
                AgentRegistry::scope($registryEntry) !== AgentScope::CLUSTER
                || AgentRegistry::placement($registryEntry) !== AgentPlacement::LEADER
            ) {
                continue;
            }

            try {
                $this->startAgent($agentType, null);
            } catch (Throwable $throwable) {
                Logger::error('Failed to start change-log agent ' . $agentType . ': ' . $throwable->getMessage());
                $this->reportContainedFailure(new ContainedFailure(
                    MasterFailureUnit::AGENT_START,
                    $this->buildAgentId($agentType, null),
                    $throwable,
                ));
            }
        }
    }

    /**
     * Starts each enabled Status leader component type once per pass, containing individual failures.
     * NODE replicas and POLICY singletons keep their existing bootstrap and placement paths.
     *
     * @throws StatusComponentDeclarationException When the enabled Status catalog is invalid
     */
    private function startStatusComponentAgents(): void
    {
        if (!Hilos::hasFeature(HilosFeature::STATUS) || !$this->amClusterLeader()) {
            return;
        }

        /** @var array<string, true> Types already requested in this synchronous catalog pass */
        $requestedTypes = [];
        foreach (Hilos::statusComponents() as $component) {
            if ($component->scope !== AgentScope::CLUSTER || $component->placement !== AgentPlacement::LEADER) {
                continue;
            }

            $agentType = $component->agentType;
            if (isset($requestedTypes[$agentType])) {
                continue;
            }
            $requestedTypes[$agentType] = true;

            try {
                $this->startAgent($agentType, null);
            } catch (Throwable $throwable) {
                Logger::error("Failed to start Status component agent {$agentType}: " . $throwable->getMessage());
                $this->reportContainedFailure(new ContainedFailure(
                    MasterFailureUnit::AGENT_START,
                    $this->buildAgentId($agentType, null),
                    $throwable,
                ));
            }
        }
    }

    /**
     * Requests every declared delivery owner without reading recipients or transport configuration.
     * Cluster POLICY demand goes through placement to preserve remote owners and wait for rebuild.
     * Channel description and individual start failures are contained separately so later owners still start.
     */
    private function startDeliveryChannelOwners(): void
    {
        if (!Hilos::hasFeature(HilosFeature::NOTIFICATION_DELIVERY) || !$this->amClusterLeader()) {
            return;
        }

        foreach (array_keys(Hilos::notificationChannelRegistryClass()::all()) as $channel) {
            try {
                $owners = DeliveryChannelOwners::of($channel);
            } catch (Throwable $throwable) {
                Logger::error("Failed to describe delivery channel {$channel} owners: " . $throwable->getMessage());
                $this->reportContainedFailure(new ContainedFailure(
                    MasterFailureUnit::AGENT_START,
                    self::DELIVERY_CHANNEL_FAILURE_ADDRESS . $channel,
                    $throwable,
                ));
                continue;
            }

            foreach ($owners->agentIndexes as $index) {
                try {
                    $placement = Hilos::$cluster?->placement();
                    $registryEntry = Hilos::appClass()::AGENTS[$owners->agentType] ?? null;
                    if ($placement !== null
                        && AgentRegistry::scope($registryEntry) === AgentScope::CLUSTER
                        && AgentRegistry::placement($registryEntry) === AgentPlacement::POLICY) {
                        $placement->requirePlacement($owners->agentType, $index);
                    } else {
                        $this->startAgent($owners->agentType, $index);
                    }
                } catch (Throwable $throwable) {
                    $agentId = $this->buildAgentId($owners->agentType, $index);
                    Logger::error("Failed to start delivery channel owner {$agentId}: " . $throwable->getMessage());
                    $this->reportContainedFailure(new ContainedFailure(
                        MasterFailureUnit::AGENT_START,
                        $agentId,
                        $throwable,
                    ));
                }
            }
        }
    }

    /**
     * @return bool Whether a linked worker still has an open connection
     */
    private function linkedWorkerConnectionOpen(): bool
    {
        foreach ($this->clients as $client) {
            if ($client instanceof WorkerClient && $client->getWorkerIndex() !== self::UNLINKED_WORKER_INDEX) {
                return true;
            }
        }

        return false;
    }
}
