<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Hilos\Core\Analytics\AnalyticsVisitsAgent;
use Hilos\Core\Analytics\VisitClaimData;
use Hilos\Socket\Worker\DTO\VisitClaimOutcomeDTO;
use Hilos\Socket\Worker\DTO\WorkerVisitClaimDTO;
use Hilos\Socket\Worker\DTO\WorkerVisitSettledDTO;
use Closure;
use ErrorException;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Cluster\Peer\Topic\ConnectionsGroupOperation;
use Hilos\Cluster\Peer\Topic\ConnectionsOrderKind;
use Hilos\Socket\Worker\DTO\GroupOperationResultDTO;
use Hilos\Socket\Worker\DTO\DaemonGroupAdmissionCanceledDTO;
use Hilos\Socket\Worker\DTO\WorkerGroupOperationDTO;
use Hilos\Socket\Worker\WorkerGroupWait;
use Hilos\Runtime\State\Item\HilosConnection as StateHilosConnection;
use Generator;
use Hilos\Auth\AccountOperation\AccountOperationAsks;
use Hilos\Auth\Impersonation\Takeover;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsCommandConstants;
use Hilos\Constants\AgentConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\SocketConstants;
use Hilos\Constants\WorkerConstants;
use Hilos\Core\Agent\AgentIdleTracker;
use Hilos\Core\Agent\AgentId;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\Exception\AgentException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Agent\Exception\InvalidCommandPayloadException;
use Hilos\Core\Agent\Hilos\AbstractHilosChangeLogAgent;
use Hilos\Core\Table\Exception\TableRowKeyMissingException;
use Hilos\Database\ChangeLog\CustomTriggerFiredSignalData;
use Hilos\Database\ChangeLog\CustomTriggerRowsReread;
use Hilos\Database\ChangeLog\CustomTriggerRowsSignalData;
use Hilos\Database\ChangeLog\CustomTriggerWriteColumnSource;
use Hilos\Database\Context\DbContext;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\ChangeLog\JournalReceiptData;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Database\DbSyncApplicator;
use Hilos\Database\DTO\DbReHydrateOutcome;
use Hilos\Runtime\ConnectionRosterReconciler;
use Hilos\Runtime\Ordinary\RtOrdinaryAdmission;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Runtime\Snapshot\RtSnapshotImport;
use Hilos\Runtime\Snapshot\RtSnapshotScope;
use Hilos\Runtime\Snapshot\RtSnapshotStatus;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\Snapshot\RtWorkDriver;
use Hilos\Runtime\Snapshot\RtWorkLane;
use Hilos\Runtime\Snapshot\RtWorkScheduler;
use Hilos\Runtime\State\Item\HilosModerationCheck;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\RtRowValues;
use Hilos\Runtime\RtSnapshot;
use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Runtime\Stream\RtSyncStreamFrame;
use Hilos\Runtime\Stream\RtSyncStreamOperation;
use Hilos\Runtime\Stream\RtSyncStreamSnapshot;
use Hilos\Runtime\View\Collection\RtCollection;
use Hilos\Runtime\View\Item\ProtectedModeRuntime;
use Hilos\Runtime\RtStaleness;
use Hilos\Runtime\DTO\RtStalenessSignalData;
use Hilos\Runtime\Exception\TruthSource\RtTruthSourceWriteNotAllowedException;
use Hilos\Runtime\RtSyncApplicator;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Agent\PlacementAware;
use Hilos\Core\Agent\SentSignalOutcome;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalDelivery;
use Hilos\Core\Action\HandoverAskInterface;
use Hilos\Core\Agent\Exception\AgentCreationFailedException;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\Context\BrowserSourceOwner;
use Hilos\Core\Browser\Context\BrowserSourceOwnerLocator;
use Hilos\Core\Daemon\Worker\WorkerTickUnit;
use Hilos\Core\Daemon\Exception\HttpPostHandlerException;
use Hilos\Core\Daemon\Exception\InvalidWorkerIdException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Exception\MissingRequiredParameterException;
use Hilos\Core\Exception\ProcessException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Execution\Exception\FramePopOrderException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Agent\AgentRegistry;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Group\DTO\GroupJoinSignalData;
use Hilos\Core\Group\DTO\GroupLeaveAllSignalData;
use Hilos\Core\Group\GroupMembership;
use Hilos\Core\Group\GroupOperationDispatch;
use Hilos\Core\Group\GroupSubscriptionDispatcher;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\DTO\PageAccessReassessConnectionsSignalData;
use Hilos\Core\Page\DTO\PageAccessReassessUserSignalData;
use Hilos\Core\Page\Exception\PageSignalRouterNotFoundException;
use Hilos\Core\Page\PageAccessReassessment;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageDeliveryReleaser;
use Hilos\Core\Page\PageResendOutcome;
use Hilos\Core\Page\PageResender;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\PageSubscription;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\SignalName;
use Hilos\Core\TruthSource\Exception\ClaimedRowKeysMissingException;
use Hilos\Core\TruthSource\Exception\ClaimedSetKeyMissingException;
use Hilos\Core\TruthSource\Exception\ClaimWidthConflictException;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\DaemonSection\DTO\DaemonAgentRestartRequestSignalData;
use Hilos\Hilos;
use Hilos\HilosException;
use LogicException as NativeLogicException;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusal;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\SocketException;
use Hilos\Socket\WebSocket\DTO\HandshakeResponseSignalData;
use Hilos\Socket\WebSocket\DTO\WebSocketAcceptKeySignalDTO;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketCloseSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketFrameBinarySignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupUnsubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupUpdateSubscriptionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketHandshakeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketLivenessSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUnsubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUpdateSubscriptionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketTableFacetsSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketTableRenderedSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketTableRowFocusSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketTableViewportSignalDTO;
use Hilos\Socket\Worker\DTO\AgentStartDTO;
use Hilos\Socket\Worker\DTO\AgentStopDTO;
use Hilos\Socket\Worker\DTO\CronSignalDTO;
use Hilos\Socket\Worker\DTO\ProtectedModeRequestOutcomeDTO;
use Hilos\Socket\Worker\DTO\ProtectedModeWindowOutcomeDTO;
use Hilos\Core\Sync\DTO\DbReHydrateSignalData;
use Hilos\Core\Sync\DTO\DbSyncClearedSignalData;
use Hilos\Core\Sync\DTO\DbSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\DbSyncDeletedSignalData;
use Hilos\Core\Sync\DTO\DbSyncSignalDataInterface;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncDeletedSignalData;
use Hilos\Core\Sync\DTO\RtSyncSignalDataInterface;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Core\Sync\DTO\SyncSignalDataInterface;
use Hilos\Socket\Worker\DTO\SystemSignalDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentSignalOutcomeDTO;
use Hilos\Socket\Worker\DTO\DaemonWorkerSignalDTO;
use Hilos\Socket\Worker\DTO\DbReHydrateCompleteDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentSignalOutcomeDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStartFailedDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStoppedDTO;
use Hilos\Socket\Worker\DTO\WorkerDbReHydratedDTO;
use Hilos\Socket\Worker\DTO\WorkerDbReHydrateMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbReReadMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSnapshotRequestDTO;
use Hilos\Socket\Worker\DTO\WorkerRtStalenessMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbInterestReadyMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerSourceInterestDTO;
use Hilos\Socket\Worker\DTO\WorkerUploadConsumedDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncClearedMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncCreatedMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncDeletedMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncMessageInterface;
use Hilos\Socket\Worker\DTO\WorkerDbSyncUpdatedMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerPageAccessReassessConnectionsMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerPageAccessReassessMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerRegisterDTO;
use Hilos\Socket\Worker\DTO\WorkerRegisteredDTO;
use Hilos\Socket\Worker\DTO\WorkerPongDTO;
use Hilos\Socket\Worker\DTO\WorkerLongOperationDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeDisableDTO;
use Hilos\Socket\Worker\DTO\WorkerGroupJoinDTO;
use Hilos\Socket\Worker\DTO\WorkerGroupLeaveAllDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentRestartRequestDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeEnableDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeWindowRequestDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSourceRegisteredDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSourceReleasedDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSyncStreamDTO;
use Hilos\Log\LogWriteLevelApplier;
use Hilos\Mcp\DTO\McpOperationRequestSignalData;
use Hilos\Mcp\McpOperationDelivery;
use Hilos\Mcp\McpOperationErrorMask;
use Hilos\ProtectedMode\DTO\ProtectedModeCircleSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeDisableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeEnableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModePassSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeProgressSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeRefreezeSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeVerifySignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeWindowSignalData;
use Hilos\ProtectedMode\VerifierCircleSnapshot;
use Hilos\ProtectedMode\ProtectedModeAgentRequest;
use Hilos\ProtectedMode\ProtectedModeRequestOutcome;
use WeakReference;
use Hilos\ProtectedMode\ProtectedModeSettingsReporter;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Files\Upload\UploadMemorySettingsReporter;
use Hilos\Socket\WebSocket\Delivery\DeliverySettingsReporter;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Socket\Worker\WorkerReadWake;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Environment\Exception\EnvException;
use Hilos\Utils\Helpers\ArgumentHelper;
use Hilos\Utils\Helpers\HttpHeaderHelper;
use Hilos\Utils\Helpers\RandomHelper;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Utils\Logger;
use Hilos\WiringRefusal;
use Hilos\Utils\WorkerTickFailureLog;
use Random\RandomException;
use SplQueue;
use Throwable;
use WeakMap;
use Hilos\Database\OrmTestConstants;
use Hilos\Environment\NonProductionGate;
use Hilos\Core\CLI\Exception\TestOnlyCommandOnProductionException;
use Hilos\Socket\Worker\DTO\WorkerTestOrmForgetDTO;
use Hilos\Socket\Worker\DTO\WorkerTestOrmForgottenDTO;
use Hilos\Socket\Worker\DTO\WorkerTestCronFireDTO;
use Hilos\Socket\Worker\DTO\WorkerTestAccountOperationProbeDTO;
use Hilos\Socket\Worker\DTO\WorkerTestAccountOperationProbedDTO;
use Hilos\Auth\AccountOperation\Testing\AccountOperationProbe;
use Hilos\Auth\AccountOperation\Testing\AccountOperationProbeAction;
use Hilos\Auth\AccountOperation\Testing\AccountOperationProbeRequest;
use Hilos\Socket\Worker\DTO\WorkerTestCronFiredDTO;
use Hilos\Socket\Worker\DTO\WorkerTestCronScheduleDTO;
use Hilos\Socket\Worker\DTO\WorkerTestCronScheduleResultDTO;
use Hilos\Core\Daemon\Cron\CronRule;
use Hilos\Core\Daemon\Cron\CronScheduleTestOperation;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Constants\CliCommands;

/**
 * Base process manager for worker processes.
 *
 * Owns the daemon connection, worker-local agents, page signal routers,
 * subscription mirrors, and browser flushing.
 */
abstract class WorkerManager extends BaseManager implements PageResender, PageDeliveryReleaser, BrowserSourceOwnerLocator
{
    /** The worker receives POSIX signals exclusively through its socket's event base. */
    protected const array SIGNAL_FUNCTIONS = ['pcntl_sigprocmask'];

    /** Seconds between parent-process checks; a busy loop turns every 10 ms, an idle one waits on its socket. */
    /** Bytes of entropy separating group attempts across worker incarnations. */
    private const int GROUP_REQUEST_ID_BYTES = 16;

    private const float PARENT_CHECK_INTERVAL_SECONDS = 1.0;

    /** Maximum pass duration while worker-owned maintenance needs ticks. */
    private const float IDLE_WAIT_SECONDS = 0.1;

    /** Active work retains the existing 10 ms pass duration. */
    private const int ACTIVE_PASS_MICROSECONDS = 10000;

    /** What a wait with no consumer of its own is parked under: the daemon link, waiting for the framework's own rows. */
    private const string PARKED_LINK_KEY = 'link';

    /** Prefix of an agent among the names frames keep their order under ({@see self::orderKeyOf()}). */
    private const string ORDER_OF_AGENT = 'agent ';

    /** Prefix of a socket among the names frames keep their order under ({@see self::orderKeyOf()}). */
    private const string ORDER_OF_SOCKET = 'socket ';

    /** Address of the project's tick hook in a contained failure, in the unit's own terms. */
    private const string ADDRESS_ON_TICK = 'onTick';

    /** Address of the signal drain in a contained failure, in the unit's own terms. */
    private const string ADDRESS_DISPATCH_SIGNALS = 'dispatchSignals';

    /** Address of the analytics tick in a contained failure, in the unit's own terms. */
    private const string ADDRESS_ANALYTICS_TICK = 'analytics tick';

    /** Address of the terminal upload receipt batch in a contained failure. */
    private const string ADDRESS_UPLOAD_RECEIPTS = 'upload receipts';

    /** Address of the RT pass, its stream portions and retirement, in a contained failure. */
    private const string ADDRESS_RT_PASS = 'rt pass';

    /** Longest run of RT rounds one pass of this worker spends before the loop moves on. */
    private const int RT_PASS_BUDGET_NS = 2 * TimeConstants::NS_PER_MILLISECOND;

    /** Steps a staged snapshot generation takes for each unit of work it asks of the stream's share */
    private const int RT_SNAPSHOT_STEPS_PER_WORK = 8;

    /** Logical bytes a staged snapshot generation asks of the stream's share for each unit of work */
    private const int RT_SNAPSHOT_BYTES_PER_WORK = 4096;

    /** @var int Freshness ids recorded for browser notification in one visit */
    private const int RT_SNAPSHOT_STALENESS_NOTICE_ROWS = 64;

    /** Worker index assigned by the daemon supervisor. */
    protected int $workerIndex;

    /** Launch identity supplied by the master, absent for a manager constructed off the worker command line. */
    private readonly ?int $launch;

    /** Whether this worker handles monopolistic agents only. */
    protected bool $isMonopolistic;

    /** Daemon client and POSIX receiver, or null before process setup/after cleanup. */
    protected ?WorkerDaemonClient $daemonClient = null;
    /** The ordinary RT stream of the current daemon connection; a new connection is a new epoch */
    private ?RtSyncStreamChannel $rtSyncStream = null;
    /** Daemon client write offset right after the last longOperation() declaration on this connection */
    private ?int $declaredLongOperationWriteOffset = null;

    /** Shares of this worker's RT pass: the stream with the ordinary one, the arena's retirement with its own */
    private ?RtWorkScheduler $rtWork = null;
    /** Whether an RT pass is running now, so a wake from inside it asks for one more round instead of nesting */
    private bool $rtPassRunning = false;
    /** Whether a wake arrived while the pass ran */
    private bool $rtPassAgain = false;
    /** Whether the stream still had work when its last round's share ran out */
    private bool $rtStreamOwed = false;
    /** Whether the last RT pass left the arena's shared queue beyond its bounds ({@see RtRowArena::exceedsSharedBacklog()}) */
    private bool $rtRetireOwed = false;
    /**
     * @var array<string, RtSnapshotImport> Copies of RT collections nobody here reads any more, each emptied by a
     *      generation staged on the snapshot share of the RT passes until it is published, by collection
     *      ({@see self::releaseSourceInterest()}). Process-local copy machinery, as the generations themselves are: a
     *      snapshot of the collection arriving meanwhile supersedes the drop.
     */
    private array $rtCopyDrops = [];
    /**
     * @var array<string, true> RT collections this worker asked its master for one more snapshot of, until the
     *      head of a snapshot of the collection that answers the interest read here reaches the stream's host
     *      ({@see self::requestRtSnapshot()}) or the interest ends ({@see self::endRtInterest()}). Process-local like
     *      the stream: gone with the connection, whose new interest asks again.
     */
    private array $rtSnapshotsAsked = [];
    /**
     * @var int Number of the last interest report this worker sent its master on this connection, zero before the
     *      first ({@see self::notifySourceInterest()}). Process-local like the stream: the count of this connection.
     */
    private int $rtInterestNumber = 0;
    /**
     * @var array<string, int> RT collections the interest this worker reported last names, each with the number of the
     *      report that added it - anew, after its interest here ended: a snapshot of the collection whose head carries
     *      a lower number was cut for an interest that ended before it came, and is not published
     *      ({@see self::stageStreamedRtSnapshot()}). Process-local like the stream: what this connection told its
     *      master, gone with it.
     */
    private array $rtInterestAddedAt = [];
    /**
     * @var array<string, true> RT collections of {@see $rtInterestAddedAt} a snapshot answering the report that added
     *      them has reached the stream's host for: until it does, a row held of the collection asks for nothing, as
     *      that snapshot is its base ({@see self::markRtSyncStreamHold()}). Process-local like the stream.
     */
    private array $rtInterestAnswered = [];
    /**
     * @var array<string, true> RT collections whose last snapshot a live change here canceled, until one of them is
     *      published or one is canceled for another cause ({@see self::stageStreamedRtSnapshot()}). Process-local like
     *      the stream: gone with the connection.
     */
    private array $rtSnapshotsContested = [];
    /**
     * @var list<WorkerDTO> Daemon frames taken while the stream still read or applied a part, handled first once it is
     *      through, in arrival order ({@see self::waitsForRtSyncStream()}). Process-local like the parked frames: gone
     *      with the connection.
     */
    private array $heldForRtSyncStream = [];

    private int $heldRtHead = 0;

    /** @var ?WeakMap<DaemonAgentMessageDTO, true> Withdrawn subscribes that still occupy their original RT turn */
    private ?WeakMap $canceledHeldSubscribes = null;

    /** @var array<string, DaemonAgentMessageDTO> Browser subscribes parked on this daemon link, by attempt id */
    private array $heldGroupSubscribes = [];

    /** @var ?SplQueue<RtWorkDriver> Reply envelopes detached by exact cancellations */
    private ?SplQueue $groupReplyRetirements = null;

    /**
     * @var array<string, int> Frames that wait for their turn behind the stream's operations and keep their order -
     *      reports of an agent's start or stop, answers to a socket, and journal row deliveries -
     *      counted by order key ({@see self::orderKeyOf()}) until each enters the IPC buffer. Process-local
     *      like the stream: gone with the connection.
     */
    private array $waitingInTurn = [];
    /**
     * @var array<int, DeferredPageAnswer> Page answer attempts held behind the RT stream for a socket,
     *      indexed by spl_object_id($attempt), until their single outgoing turn decides or rejects them.
     *      Process-local like the stream: gone with the connection.
     */
    private array $deferredPageAnswers = [];

    /** @var ?SplQueue<SignalDTO> Eligible replies reenter the FIFO in their original order */
    private ?SplQueue $releasedGroupSocketReplies = null;

    /** @var array<string, list<array{WorkerDaemonClient, AgentInterface, DaemonAgentMessageDTO}>> Admissions waiting for confirmed RT */
    private array $deferredGroupAdmissions = [];

    /** @var array<string, SignalHoldIndex> Deferred slots by connection, in original frame order */
    private array $deferredGroupSlots = [];

    /** @var array<string, int> Deferred subscribe position by exact attempt id */
    private array $deferredGroupSubscribes = [];

    private int $lastDeferredGroupSlot = 0;

    /** Whether {@see self::cleanup()} is tearing this worker down, so queued page answers are rejected rather than written */
    private bool $cleaningUp = false;
    /**
     * @var array<string, array{stopIds: array<int, int>, unnumbered: bool, lateKeep: bool}> Stop reports waiting for
     *      the agent's RT cleanup ({@see RtOrdinaryAdmission::owes()}). Numbered orders are keyed by ID in arrival order.
     *      A KEEP received after removal can require the unnumbered report ahead of them ({@see self::sendDeferredStop()}).
     *      Process-local like the stream: a worker leaving lets them go with the debt unpaid ({@see self::cleanup()}).
     */
    private array $stopsBehindDebt = [];
    /** @var ?Closure(): void This worker's RT pass as the process arena knows it, while the loop runs */
    private ?Closure $rtPassWake = null;

    /** @var ?ProtectedModeSettingsReporter Subscriber registered once for this worker process */
    private ?ProtectedModeSettingsReporter $protectedModeSettingsReporter = null;

    /** Channel-local reporting state, subscribed once and rebound on each registration. */
    private ?UploadMemorySettingsReporter $uploadMemorySettingsReporter = null;

    /** One subscriber per worker, rebound to the current registered master link. */
    private ?DeliverySettingsReporter $deliverySettingsReporter = null;

    /** @var array<int|string, string> Deduplicated terminal ids, private to this worker's current daemon channel */
    private array $pendingUploadReceiptIds = [];

    /**
     * @var array<string, array<string, CronRule>> Rules armed for test:cron:fire and not fired yet, by agent id and
     *     then by console correlation; a correlation of digits only is stored under an int key
     */
    private array $cronFireWaits = [];

    /** @var list<WorkerTestCronFiredDTO> Outcomes of rules fired in this pass, sent after its signals */
    private array $cronFiredAcks = [];

    /** @var array<int, WorkerAgentSignalOutcomeDTO> Reports by delivery ID for this IPC connection awaiting both dispatch phases */
    private array $agentSignalOutcomes = [];

    /** @var list<array{string, SentSignalOutcome}> Local send failures to deliver after this dispatch pass */
    private array $localSignalFailures = [];

    /** @var array<int, array{WeakReference<AbstractAgent>, ProtectedModeAgentRequest, WorkerDaemonClient, ?string}> */
    private array $protectedModeRequests = [];

    private int $visitRequestSequence = 0;

    /** Generation queued in the signal router before the IPC takes its numbered turn. */
    private ?string $circleAwaitingDispatch = null;

    /** Test probe for this worker's bounded capture and local profile subscription observations. */
    private readonly AccountOperationProbe $accountOperationProbe;

    /** Pid of the daemon that forked this worker, or null before the loop starts. */
    protected ?int $daemonPid = null;

    /** Loop timestamp of the last parent-process check. */
    private float $lastParentCheckAt = 0.0;

    /** Cached comparison of this worker's hook with the empty framework hook. */
    private ?bool $hasOwnTick = null;

    /** @var array<string, true> Failed agent units in this pass; their stale cron snapshots must not drive the wait */
    private array $failedAgentTicks = [];

    /** @var array<string, true> Expired idle stops blocked by work or freeze in this pass, without a second lifetime clock */
    private array $blockedIdleStops = [];

    /**
     * Last Database::returnsAfterLoss() this worker saw.
     *
     * A worker is a process of its own (proc_open): the count in it starts from zero, and so does this mark.
     */
    private int $databaseReturnsSeen = 0;

    /** Worker leaves because the master requested SIGTERM or SIGINT. */
    private bool $leavingOnStopSignal = false;

    /** Agent manager for worker-local agent instances. */
    protected AgentManager $agentManager;

    /** When each worker-local agent was last needed, for the agents that declare an idle window. */
    private AgentIdleTracker $agentIdleTracker;

    /**
     * @var WeakMap<AgentInterface, true> Instances whose start completed on this worker.
     *     The mark belongs to the instance, for its local lifetime. The master learns the fact by report.
     */
    private WeakMap $agentsWithCompletedStart;

    /** @var array<string, PageSignalRouter> Page routers by agent id */
    private array $pageSignalRouters = [];

    /** @var array<string, DaemonAgentMessageDTO> Page handoffs waiting for the connection row in this worker */
    private array $pageHandoffWaits = [];

    /** @var array<string, array<string, AgentInterface>> Each waiting accept key and the exact serving instance */
    private array $pageHandoffWaitsByAgent = [];

    /** @var array<string, float> Age of the exact pending frame, also bounding its challenge */
    private array $pageHandoffSince = [];

    /** @var array<string, DaemonAgentMessageDTO> Handoffs woken by the corresponding RT fact */
    private array $readyPageHandoffs = [];

    /** @var array<string, string|false> Current challenge or spent refusal, by accept key */
    private array $pageHandoffChallenges = [];

    /**
     * @var array<string, list<WorkerDTO>> Frames held behind each consumer that waits for its state,
     *     in arrival order, keyed by the consumer's name ({@see SourceConsumer}) (HIL-1012).
     *
     * The first frame under a key is the one that could not be answered yet - an agent start, a
     * page subscription - and everything after it is addressed to that same consumer. Nothing
     * addressed to anyone else is held: that is the difference between this and the blocking wait
     * it replaced, which put every frame of the link by.
     */
    private array $parkedFrames = [];

    /** @var array<string, array<string, list<string>>> What each waiting consumer waits for, by source kind */
    private array $parkedSources = [];

    /** @var array<string, float> Microtime each consumer began waiting, for its deadline and its one log line */
    private array $parkedSince = [];

    /**
     * @var ?string Consumer whose parking frame is being handled right now, or null otherwise.
     *
     * That frame's wait is over whatever the state says - it was released either because the state
     * landed or because the deadline passed - so it must now be answered and not parked again. The
     * frames held behind it are not covered: each may need a wait of its own.
     */
    private ?string $releasingParkedKey = null;

    /**
     * Creates the worker manager and initializes worker-local framework services.
     *
     * The concrete worker supplies the signal router and agent manager factory.
     *
     * @param int $workerIndex Worker index
     * @param list<string> $argv Command line arguments
     * @throws InvalidWorkerIdException When supplied arguments omit a valid launch number
     */
    public function __construct(int $workerIndex, array $argv = [])
    {
        $this->workerIndex = $workerIndex;
        $this->isMonopolistic = ArgumentHelper::isMonopolistic($argv);
        $this->launch = $argv === [] ? null : ArgumentHelper::getWorkerLaunch($argv);
        Hilos::initSignalRouter($this->createSignalRouter());
        $this->agentManager = $this->createAgentManager();
        Hilos::$sr->bindSendingAgents($this->agentManager);
        $this->agentIdleTracker = new AgentIdleTracker();
        $this->agentsWithCompletedStart = new WeakMap();
        $this->accountOperationProbe = new AccountOperationProbe();
    }

    /**
     * Sets DB and RT truth-source context for the current agent callback.
     *
     * @param ?string $agentId Current agent id, or null outside an agent callback
     */
    private function setCurrentAgentId(?string $agentId): void
    {
        ExecutionContext::setCurrentAgentId($agentId);
    }

    /**
     * Creates the signal router used by this worker.
     *
     * The constructor registers the returned router globally through Hilos::$sr.
     *
     * @return SignalRouter Signal router instance
     */
    abstract protected function createSignalRouter(): SignalRouter;

    /**
     * Runs the worker event loop.
     *
     * Sets up process handlers, opens the daemon connection, handles daemon
     * messages, ticks worker-local agents, and drains queued signals until a
     * shutdown condition requests exit. Pumps POSIX events before connecting and
     * once before each work pass, including passes following a short active pause.
     *
     * A tick is made of units of work - one daemon message, one agent, the project's
     * hook, the signal dispatch, the analytics tick - and a failure that belongs to one
     * of them is contained by {@see self::containFailure()}: written, handed to
     * {@see self::onTickFailure()}, and the unit skipped, so the units around it keep
     * ticking. The worker still leaves for the two things that mean it has nothing left
     * to serve - a lost daemon connection and being orphaned - and for nothing else. The
     * master answers the same question by leaving, and a worker deliberately does not:
     * {@see WorkerServer::ensureMinWorkers()} raises a replacement on the next tick, so a
     * cause that stays put is a crash loop rather than a failover, and every restart
     * stops this worker's agents along the way.
     *
     * @throws MissingRequiredParameterException When required signal functions are unavailable
     * @throws InvalidFormatException Never for the worker's size refusal, which always omits the busy deadline
     */
    public function run(): void
    {
        // The one process whose runtime collections are copies of somebody else's, and therefore
        // the one where reading before the copy arrives is possible at all. Said here rather than
        // at construction because that is what makes it a statement about the process: nothing
        // else in this tree reaches this line.
        SourceInterestRegistry::readsWhatIsDelivered();
        // The browser fan-out finds out when a page is owed whole, and only this process can
        // answer it: the page lives on the agent serving the subscription, here (HIL-1236).
        Hilos::$browser?->bindPageResender($this);
        // The same process knows which agent serves a live subscription, and so whose rows it may hand over.
        Hilos::$browser?->bindSourceOwnerLocator($this);

        // Check the availability of required functions
        $this->checkRequiredFunctions(['posix_getppid']);

        // Setup error handling and signal handlers
        $this->setupErrorHandling();
        $this->setupSignalHandlers();
        Hilos::$ac?->openWorkerSession($this->workerIndex, $this->isMonopolistic);

        Logger::info("Worker #{$this->workerIndex} started");

        // Remember the supervisor before the connection exists: an orphaned worker
        // whose EOF never arrives is recognised by this pid changing.
        $this->daemonPid = $this->currentParentPid();

        // Start connection to daemon (non-blocking)
        try {
            $this->dispatchProcessSignals();
            if (!$this->shouldExit) {
                $this->connectToDaemon();
            }
        } catch (Throwable $e) {
            $this->logError("Failed to start daemon connection: " . $e->getMessage());
            $this->cleanup();
            return;
        }

        // The arena's shared retirement is this loop's RT pass from now on. The loop asks the arena
        // after every iteration (hasRtPassWork()) and waits no longer than IDLE_WAIT_SECONDS while
        // it holds work, so the wake has nothing to schedule.
        $this->rtPassWake = static function (): void {
        };
        RtRowArena::process()->bindPassWake($this->rtPassWake);

        // Main loop
        while (!$this->shouldExit) {
            $this->dispatchProcessSignals();
            if ($this->shouldExit) {
                break;
            }
            $loopStartTime = $this->waitTime();
            $handledMessage = false;

            // Check connection status if not yet connected
            if ($this->daemonClient !== null && !$this->daemonClient->isConnected()) {
                try {
                    $this->daemonClient->checkConnection();
                } catch (SocketException $e) {
                    $this->logError("Connection check failed: " . $e->getMessage());
                    $this->shouldExit = true;
                    break;
                }
            }

            // Only tick when connected to daemon
            if ($this->daemonClient !== null && $this->daemonClient->isConnected()) {
                // Process daemon connection
                try {
                    $this->daemonClient->read();
                    $this->daemonClient->write();
                } catch (SocketException $e) {
                    // Connection error - check if connection is lost
                    if (!$this->daemonClient->isConnected()) {
                        $this->logError("Connection to daemon lost: " . $e->getMessage());
                        $this->shouldExit = true;
                        $this->retireDaemonRtStream();
                        break;
                    }
                    $this->logError("Daemon client error: " . $e->getMessage());
                } catch (Throwable $failure) {
                    // A frame that never became a message. The socket itself is fine, so
                    // this belongs to the message and not to the transport: contained like
                    // any other unit, with the frames behind it still queued.
                    $this->containFailure(WorkerTickUnit::DAEMON_MESSAGE, 'unparsed frame', $failure);
                }

                // Frames held behind a consumer whose state has landed, or whose wait ran out,
                // before anything read just now: they arrived earlier, and within one consumer the
                // order of arrival is the order of handling (HIL-1012).
                $this->releaseParkedFrames(microtime(true));

                // Process messages from daemon queue. Every unit below ends through endUnit(),
                // whether it returned or raised: a transaction lives inside the unit that opened
                // it, and one left standing would take in every later write of this worker. And
                // every unit starts with Database::handlerStart(), so a commit inside it holds a
                // failed announcement for the unit's card. A frame behind a streamed write the RT
                // pass has not applied yet waits for it (nextDaemonMessage()).
                while (!$this->shouldExit && ($message = $this->nextDaemonMessage()) !== null) {
                    $handledMessage = true;
                    Database::handlerStart();
                    try {
                        $this->handleDaemonMessage($message);
                        $this->endUnit(WorkerTickUnit::DAEMON_MESSAGE, $message->getType());
                    } catch (Throwable $failure) {
                        $this->endUnit(WorkerTickUnit::DAEMON_MESSAGE, $message->getType(), $failure);
                    } finally {
                        ExecutionContext::clear();
                    }
                }
                if ($this->shouldExit) {
                    break;
                }

                // The queue and released frames have finished their units; reading or parking
                // them alone never completes a raw-byte delivery.
                try {
                    $this->flushUploadReceipts();
                } catch (Throwable $failure) {
                    $this->containFailure(WorkerTickUnit::SIGNAL_DISPATCH, self::ADDRESS_UPLOAD_RECEIPTS, $failure);
                }

                $this->publishChangeLogWindows();

                // What the RT pass still owes after the wakes of this iteration: the portions of a
                // streamed operation or of a part to send, and the arena's shared retirement.
                if ($this->hasRtPassWork()) {
                    Database::handlerStart();
                    try {
                        $this->runRtPass();
                        $this->endUnit(WorkerTickUnit::DAEMON_MESSAGE, self::ADDRESS_RT_PASS);
                    } catch (Throwable $failure) {
                        $this->endUnit(WorkerTickUnit::DAEMON_MESSAGE, self::ADDRESS_RT_PASS, $failure);
                    }
                }

                // Call tick method (only when connected)
                $this->setCurrentAgentId(null);
                Database::handlerStart();
                try {
                    $this->onTick();
                    $this->endUnit(WorkerTickUnit::WORKER_TICK, self::ADDRESS_ON_TICK);
                } catch (Throwable $failure) {
                    $this->endUnit(WorkerTickUnit::WORKER_TICK, self::ADDRESS_ON_TICK, $failure);
                }

                // Tick all agents
                $this->tickAgents();

                // Dispatch accumulated signals (send to daemon)
                $this->setCurrentAgentId(null);
                Database::handlerStart();
                try {
                    $this->dispatchSignals();
                    $this->endUnit(WorkerTickUnit::SIGNAL_DISPATCH, self::ADDRESS_DISPATCH_SIGNALS);
                } catch (Throwable $failure) {
                    $this->endUnit(WorkerTickUnit::SIGNAL_DISPATCH, self::ADDRESS_DISPATCH_SIGNALS, $failure);
                }

                // Behind the signals, and in turn behind the writes as they wait (readsBehindRtWrites), so the cron
                // report of the tick that fired an armed rule reaches the master ahead of the outcome the console gets.
                $this->sendCronFiredAcks();

                Database::handlerStart();
                try {
                    Hilos::$ac?->tick();
                    $this->endUnit(WorkerTickUnit::ANALYTICS, self::ADDRESS_ANALYTICS_TICK);
                } catch (Throwable $failure) {
                    $this->endUnit(WorkerTickUnit::ANALYTICS, self::ADDRESS_ANALYTICS_TICK, $failure);
                }

                $this->clearIdleLongOperation();
            }

            // Close the windows the contained-failure limiter has been counting in, so a
            // stream of failures that stopped still reports how much it held back.
            WorkerTickFailureLog::flushClosedWindows($this->workerIndex, $loopStartTime);

            // Outside the connected branch on purpose: a worker whose connect() is
            // still queued in an inherited listen backlog never gets here otherwise.
            $this->checkDaemonLiveness($loopStartTime);
            if ($this->shouldExit) {
                break;
            }

            try {
                $this->waitForWork($loopStartTime, $handledMessage);
            } catch (SocketException|AgentException $e) {
                $this->logError('Worker wait failed: ' . $e->getMessage());
                $this->shouldExit = true;
            }
        }

        // Cleanup
        $this->cleanup();

        Logger::info("Worker #{$this->workerIndex} stopped");
    }

    /**
     * Bounds the socket wait by current agents, maintenance and prepared deadlines.
     * All pass allowances start before work; elapsed work spends that budget. An already due
     * healthy cron takes precedence over short-work guards. Failed units retry shortly without
     * consulting their stale calendar or report snapshots. The pass already pumped
     * POSIX events; a socket wait dispatches new callbacks on the same event base.
     *
     * @param float $loopStartTime Timestamp of the current loop iteration
     * @param bool $handledMessage Whether this pass handled a message from the daemon
     * @throws SocketException When the daemon socket wait fails
     * @throws AgentException When a live agent has an invalid idle allowance
     */
    private function waitForWork(float $loopStartTime, bool $handledMessage): void
    {
        if ($this->shouldExit) {
            return;
        }
        $now = $this->waitTime();
        $deadline = $this->idleWaitDeadline($loopStartTime, $now);
        if ($deadline <= $now) {
            return;
        }

        $client = $this->daemonClient;
        if ($client === null || !$client->isConnected() || $client->getSocket() === null || $handledMessage
            || $client->hasPendingWrite() || TickDrivenIoRegistry::anyInFlight() || $this->rtPassOwes()
            || $this->heldForRtSyncStream !== []) {
            $this->sleepWithPreciseTiming($loopStartTime, min(
                self::ACTIVE_PASS_MICROSECONDS,
                (int)floor(($deadline - $loopStartTime) * TimeConstants::US_PER_SECOND),
            ));
            return;
        }

        if ($this->waitTime() < $deadline) {
            $this->awaitDaemonWork($deadline);
        }
    }

    /**
     * Reads only existing owners: no router creation, calendar search, queue drain or freeze copy.
     * Prepared agent deadlines are always read; maintenance predicates are needed
     * only while they can still shorten the result to the ordinary 100 ms cap.
     *
     * @param float $loopStartTime Work pass start in epoch seconds
     * @param float $now Current epoch seconds after the pass
     * @return float Final epoch deadline, possibly already due
     * @throws AgentException When a live agent has an invalid idle allowance
     */
    private function idleWaitDeadline(float $loopStartTime, float $now): float
    {
        $agents = $this->agentManager->getAgents();
        $deadline = $agents === [] ? $loopStartTime + AbstractAgent::DEFAULT_IDLE_SLEEP_SECONDS : INF;
        $shortDeadline = $loopStartTime + self::IDLE_WAIT_SECONDS;
        foreach ($agents as $agentId => $agent) {
            $deadline = min($deadline, $loopStartTime + ($agent instanceof AbstractAgent
                ? $agent->getMaxIdleSleepSeconds()
                : AbstractAgent::DEFAULT_IDLE_SLEEP_SECONDS));
            if ($agent instanceof AbstractHilosChangeLogAgent && $agent->hasPendingLivePublication()) {
                $deadline = min($deadline, $shortDeadline);
            }
            if (isset($this->failedAgentTicks[$agentId])) {
                $deadline = min($deadline, $shortDeadline);
            } elseif ($agent instanceof AbstractAgent) {
                foreach ([$agent->getCronDeadline(), $agent->getCronReportDeadline()] as $cronDeadline) {
                    if ($cronDeadline !== null) {
                        $deadline = min($deadline, $cronDeadline);
                    }
                }
            }

            $timeout = AgentRegistry::idleTimeout(Hilos::appClass()::AGENTS[$agent->getType()] ?? null);
            $idleDeadline = $timeout === null ? null : $this->agentIdleTracker->getIdleDeadline($agentId, $timeout);
            // Ignore a past candidate only when this pass could not stop it. A window that
            // expires after its unit was checked still owes an immediate pass for the stop.
            if ($idleDeadline !== null && ($idleDeadline > $now
                || (!isset($this->blockedIdleStops[$agentId]) && !isset($this->failedAgentTicks[$agentId])))) {
                $deadline = min($deadline, $idleDeadline);
            }
        }

        if ($deadline <= $shortDeadline || $deadline <= $now) {
            return $deadline;
        }
        if ($this->hasOwnTick()
            || $this->parkedFrames !== []
            || $this->pendingUploadReceiptIds !== []
            || $this->cronFireWaits !== []
            || $this->cronFiredAcks !== []
            || $this->agentSignalOutcomes !== []
            || $this->localSignalFailures !== []
            || (Hilos::$sr?->hasQueuedSignals() ?? false)
            || (Hilos::$ac?->hasPendingData() ?? false)
            || WorkerTickFailureLog::hasPendingWindows()
            || RtNativeRetirement::processHasPending()) {
            return $shortDeadline;
        }
        foreach ($this->pageSignalRouters as $router) {
            if ($router->hasDeferredWork()) {
                return $shortDeadline;
            }
        }
        foreach ($agents as $agentId => $agent) {
            if (Hilos::$browser?->hasHeldFacetCounts($agentId) ?? false) {
                return $shortDeadline;
            }
        }
        return $deadline;
    }

    /**
     * Waits within one caller budget, servicing only process signals and the
     * existing parent check. Service timeouts never enter worker or agent units.
     * Native waits dispatch callbacks themselves; drain their marks without
     * another nonblocking poll, including when READ and a signal arrive together.
     *
     * @param float $deadline Final caller deadline in epoch seconds
     * @throws SocketException When the daemon socket wait fails
     */
    protected function awaitDaemonWork(float $deadline): void
    {
        while (!$this->shouldExit) {
            $now = $this->waitTime();
            if ($now >= $deadline) {
                return;
            }
            $this->checkDaemonLiveness($now);
            $now = $this->waitTime();
            if ($this->shouldExit || $this->daemonClient === null || $now >= $deadline) {
                return;
            }
            $remaining = min($deadline, $this->lastParentCheckAt + self::PARENT_CHECK_INTERVAL_SECONDS) - $now;
            $wake = $this->daemonClient->awaitReadable($remaining);
            $this->dispatchProcessSignals(poll: false);
            if ($wake !== WorkerReadWake::TIMEOUT) {
                return;
            }
        }
    }

    /** @return float Epoch seconds on the same clock as lastParentCheckAt */
    protected function waitTime(): float
    {
        return microtime(true);
    }

    /**
     * Installs one receiver before connect(), retaining the same client and base.
     * A failed installation requests exit before connecting. The base manager's
     * PCNTL receiver is deliberately not installed for workers.
     */
    protected function setupSignalHandlers(): void
    {
        $this->daemonClient ??= new WorkerDaemonClient();
        try {
            $this->daemonClient->installProcessSignalHandlers();
        } catch (ProcessException $failure) {
            $this->logError($failure->getMessage());
            $this->shouldExit = true;
        }
    }

    /**
     * Applies POSIX marks outside callbacks. The ordinary pass pumps once before
     * work; connection and cleanup paths pump explicitly while no native read wait runs.
     *
     * @param bool $poll Pump ready OS events, or only drain callbacks a native wait already ran
     */
    private function dispatchProcessSignals(bool $poll = true): void
    {
        try {
            if ($poll) {
                $this->daemonClient?->pollProcessSignals();
            }
            $signals = $this->daemonClient?->consumeProcessSignals() ?? [];
        } catch (ProcessException $failure) {
            $this->logError($failure->getMessage());
            $this->shouldExit = true;
            return;
        }
        foreach ($signals as $signal) {
            if ($signal === SIGHUP) {
                $this->handleRestart();
            } else {
                $this->handleShutdown();
            }
        }
    }

    /**
     * Requests exit once this worker is orphaned.
     *
     * Two independent detectors feed one exit: the daemon connection reaching its
     * terminal lost state, and the supervisor pid changing. The second one covers
     * the case where no EOF arrives at all, so it is checked on its own interval
     * rather than per loop iteration.
     *
     * @param float $loopStartTime Timestamp of the current loop iteration
     */
    protected function checkDaemonLiveness(float $loopStartTime): void
    {
        if ($this->daemonClient !== null && $this->daemonClient->isConnectionLost()) {
            Logger::info("Worker #{$this->workerIndex}: daemon connection closed, worker exits");
            $this->shouldExit = true;
            $this->settleProtectedModeConnectionLoss();
            $this->retireDaemonRtStream();
            return;
        }

        if ($loopStartTime - $this->lastParentCheckAt < self::PARENT_CHECK_INTERVAL_SECONDS) {
            return;
        }
        $this->lastParentCheckAt = $loopStartTime;

        if ($this->daemonPid !== null && $this->currentParentPid() !== $this->daemonPid) {
            Logger::info("Worker #{$this->workerIndex}: daemon parent gone, worker exits");
            $this->shouldExit = true;
        }
    }

    /**
     * Reads the pid of the process supervising this worker.
     *
     * @return int Parent process id
     */
    protected function currentParentPid(): int
    {
        return posix_getppid();
    }

    /**
     * Starts the non-blocking daemon connection and queues worker registration.
     *
     * Connection progress is polled by the main worker loop.
     *
     * Protected because this is the seam a test overrides: it is the one step of
     * {@see self::run()} that needs a real socket, and the containment the loop is built
     * around cannot be exercised at all without putting a scripted client in its place.
     *
     * @throws InvalidWorkerIdException When this manager has no launch to register
     * @throws InvalidFormatException When the registration has an invalid launch
     * @throws SocketException When connection setup fails
     * @throws EnvException When daemon connection environment values are missing or invalid
     */
    protected function connectToDaemon(): void
    {
        if ($this->launch === null) {
            throw new InvalidWorkerIdException('worker registration requires a launch number');
        }
        $this->pendingUploadReceiptIds = [];
        $this->daemonClient ??= new WorkerDaemonClient();
        $this->daemonClient->connect();
        $this->rtSyncStream = null;
        $this->declaredLongOperationWriteOffset = null;
        $this->rtStreamOwed = false;
        $this->rtSnapshotsAsked = [];
        $this->rtInterestNumber = 0;
        $this->rtInterestAddedAt = [];
        $this->rtInterestAnswered = [];
        $this->rtSnapshotsContested = [];
        $this->heldForRtSyncStream = [];
        $this->heldRtHead = 0;
        $this->canceledHeldSubscribes = null;
        $this->heldGroupSubscribes = [];
        $this->waitingInTurn = [];
        $this->deferredPageAnswers = [];
        $this->agentSignalOutcomes = [];

        // Send worker registration message (will be sent when connection is established)
        $this->sendToDaemon(new WorkerRegisterDTO(
            workerIndex: $this->workerIndex,
            monopolistic: $this->isMonopolistic,
            launch: $this->launch,
        ));
    }

    /**
     * Routes one daemon message to the worker handler that owns its type.
     *
     * @param WorkerDTO $data Daemon message DTO
     * @throws AgentCreationFailedException When agent creation fails
     * @throws PageSignalRouterNotFoundException When page routing is requested for an unsupported agent
     * @throws TableRowKeyMissingException When a windowed table row is a placeholder and carries no key
     * @throws InvalidArgumentException When a command handler cannot name its reply, a re-decision
     *     its page, or a frozen-replica verdict its signal
     * @throws RtTruthSourceWriteNotAllowedException When a connection liveness transition reaches an
     *     agent that does not own the connection row it names
     * @throws HilosException When a collection refuses to be re-read - after the database was
     *     replaced, or when this worker is first told it may read that collection
     * @throws RandomException When the worker cannot mint a handoff challenge
     * @throws Throwable When an agent delivery raises a failure contained by the worker unit
     */
    public function handleDaemonMessage(WorkerDTO $data): void
    {
        $this->setCurrentAgentId(null);

        // A frame addressed to a consumer still waiting for its state goes behind that wait:
        // handled now, it would run against an agent not created yet, which reads as `agent not
        // found` and is dropped (HIL-750). Only such a frame is held - everything else on the
        // link goes straight through, a command for an agent already up on this worker among it,
        // and that is what the wait used to cost (HIL-1012).
        $parkedKey = $this->parkedKeyOf($data);
        if ($parkedKey !== null) {
            $this->parkBehind($data, $parkedKey);

            return;
        }

        $type = $data->getType();

        switch ($type) {
            case WorkerConstants::MESSAGE_WORKER_PING:
                $this->daemonClient->send(new WorkerPongDTO());
                break;

            case WorkerConstants::MESSAGE_WORKER_REGISTERED:
                if (!$data instanceof WorkerRegisteredDTO) {
                    Logger::error("handleWorkerRegistered - unexpected type: " . get_class($data));
                    break;
                }
                $this->handleWorkerRegistered($data);
                break;

            case WorkerConstants::MESSAGE_AGENT_START:
                if (!$data instanceof AgentStartDTO) {
                    Logger::error("handleAgentStart - unexpected type: " . get_class($data));
                    break;
                }
                $this->setCurrentAgentId($data->agentId);
                $this->handleAgentStart($data);
                break;

            case WorkerConstants::MESSAGE_AGENT_STOP:
                if (!$data instanceof AgentStopDTO) {
                    Logger::error("handleAgentStop - unexpected type: " . get_class($data));
                    break;
                }
                $this->setCurrentAgentId($data->agentId);
                $this->handleAgentStop($data);
                break;

            case WorkerConstants::MESSAGE_VISIT_CLAIM_OUTCOME:
                if ($data instanceof VisitClaimOutcomeDTO) {
                    $agent = $this->agentManager->getAgent($data->agentId);
                    if ($agent instanceof AnalyticsVisitsAgent && isset($this->agentsWithCompletedStart[$agent])) {
                        ExecutionContext::run(new ExecutionFrame(agentId: $data->agentId), fn () => $agent->receiveClaimOutcome($data));
                    }
                }
                break;

            case WorkerConstants::MESSAGE_PROTECTED_MODE_REQUEST_OUTCOME:
                if (!$data instanceof ProtectedModeRequestOutcomeDTO) {
                    Logger::error("handleProtectedModeOutcome - unexpected type: " . get_class($data));
                    break;
                }
                $this->handleProtectedModeOutcome($data);
                break;

            case WorkerConstants::MESSAGE_PROTECTED_MODE_WINDOW_OUTCOME:
                if ($data instanceof ProtectedModeWindowOutcomeDTO) {
                    WorkerDaemonClient::reportWindowOutcome($data);
                }
                break;

            case WorkerConstants::MESSAGE_DAEMON_AGENT_MESSAGE:
                if (!$data instanceof DaemonAgentMessageDTO) {
                    Logger::error("handleAgentMessage - unexpected type: " . get_class($data));
                    break;
                }
                $this->handleAgentDelivery($data);
                break;

            case WorkerConstants::MESSAGE_DAEMON_AGENT_SIGNAL_OUTCOME:
                if (!$data instanceof DaemonAgentSignalOutcomeDTO) {
                    Logger::error("handleAgentSignalOutcome - unexpected type: " . get_class($data));
                    break;
                }
                $this->handleAgentSignalOutcome($data);
                break;

            case WorkerConstants::MESSAGE_DAEMON_WORKER_SIGNAL:
                if (!$data instanceof DaemonWorkerSignalDTO) {
                    Logger::error("onDaemonSignal - unexpected type: " . get_class($data));
                    break;
                }
                $this->onDaemonSignal($data->signalName, $data->data);
                break;

            case WorkerConstants::MESSAGE_PAGE_ACCESS_REASSESS_USER:
                if (!$data instanceof WorkerPageAccessReassessMessageDTO) {
                    Logger::error("sweepThisWorker - unexpected type: " . get_class($data));
                    break;
                }
                PageAccessReassessment::sweepThisWorker($data->userId);
                break;

            case WorkerConstants::MESSAGE_PAGE_ACCESS_REASSESS_CONNECTIONS:
                if (!$data instanceof WorkerPageAccessReassessConnectionsMessageDTO) {
                    Logger::error("sweepThisWorkerConnections - unexpected type: " . get_class($data));
                    break;
                }
                PageAccessReassessment::sweepThisWorkerConnections($data->acceptKeys);
                break;

            case WorkerConstants::MESSAGE_GROUP_OPERATION_RESULT:
                if ($data instanceof GroupOperationResultDTO) {
                    $this->daemonClient?->acceptGroupResult($data);
                }
                break;

            case WorkerConstants::MESSAGE_GROUP_ADMISSION_CANCELED:
                if ($data instanceof DaemonGroupAdmissionCanceledDTO) {
                    $this->cancelBrowserGroupAdmission($data);
                }
                break;

            case WorkerConstants::MESSAGE_DB_SYNC_CREATED:
                if (!$data instanceof WorkerDbSyncCreatedMessageDTO) {
                    Logger::error("handleDbSyncMessage - unexpected type: " . get_class($data));
                    break;
                }
                $this->handleDbSyncMessage($data);
                break;

            case WorkerConstants::MESSAGE_DB_SYNC_UPDATED:
                if (!$data instanceof WorkerDbSyncUpdatedMessageDTO) {
                    Logger::error("handleDbSyncMessage - unexpected type: " . get_class($data));
                    break;
                }
                $this->handleDbSyncMessage($data);
                break;

            case WorkerConstants::MESSAGE_DB_SYNC_DELETED:
                if (!$data instanceof WorkerDbSyncDeletedMessageDTO) {
                    Logger::error("handleDbSyncMessage - unexpected type: " . get_class($data));
                    break;
                }
                $this->handleDbSyncMessage($data);
                break;

            case WorkerConstants::MESSAGE_DB_SYNC_CLEARED:
                if (!$data instanceof WorkerDbSyncClearedMessageDTO) {
                    Logger::error("handleDbSyncClearedMessage - unexpected type: " . get_class($data));
                    break;
                }
                $this->handleDbSyncClearedMessage($data);
                break;

            case WorkerConstants::MESSAGE_TEST_ORM_FORGET:
                if (!$data instanceof WorkerTestOrmForgetDTO) {
                    Logger::error('handleTestOrmForget - unexpected type: ' . get_class($data));
                    break;
                }
                $this->handleTestOrmForget($data);
                break;

            case WorkerConstants::MESSAGE_TEST_ACCOUNT_OPERATION_PROBE:
                if (!$data instanceof WorkerTestAccountOperationProbeDTO) {
                    Logger::error('handleTestAccountOperationProbe - unexpected type: ' . get_class($data));
                    break;
                }
                $this->handleTestAccountOperationProbe($data);
                break;

            case WorkerConstants::MESSAGE_TEST_CRON_FIRE:
                if (!$data instanceof WorkerTestCronFireDTO) {
                    Logger::error('handleTestCronFire - unexpected type: ' . get_class($data));
                    break;
                }
                $this->handleTestCronFire($data);
                break;

            case WorkerConstants::MESSAGE_TEST_CRON_SCHEDULE:
                if (!$data instanceof WorkerTestCronScheduleDTO) {
                    Logger::error('handleTestCronSchedule - unexpected type: ' . get_class($data));
                    break;
                }
                $this->handleTestCronSchedule($data);
                break;

            case WorkerConstants::MESSAGE_DB_REHYDRATE:
                if (!$data instanceof WorkerDbReHydrateMessageDTO) {
                    Logger::error("handleDbReHydrateMessage - unexpected type: " . get_class($data));
                    break;
                }
                $this->handleDbReHydrateMessage($data);
                break;

            case WorkerConstants::MESSAGE_DB_RE_READ:
                if (!$data instanceof WorkerDbReReadMessageDTO) {
                    Logger::error("handleDbReReadMessage - unexpected type: " . get_class($data));
                    break;
                }
                $this->handleDbReReadMessage();
                break;

            case WorkerConstants::MESSAGE_DB_REHYDRATE_COMPLETE:
                if (!$data instanceof DbReHydrateCompleteDTO) {
                    Logger::error("handleDbReHydrateComplete - unexpected type: " . get_class($data));
                    break;
                }
                $this->handleDbReHydrateComplete($data);
                break;

            case WorkerConstants::MESSAGE_DB_INTEREST_READY:
                if (!$data instanceof WorkerDbInterestReadyMessageDTO) {
                    Logger::error("handleDbInterestReadyMessage - unexpected type: " . get_class($data));
                    break;
                }
                $this->handleDbInterestReadyMessage($data);
                break;

            case WorkerConstants::MESSAGE_RT_STALENESS:
                if (!$data instanceof WorkerRtStalenessMessageDTO) {
                    Logger::error("handleRtStalenessMessage - unexpected type: " . get_class($data));
                    break;
                }
                $this->handleRtStalenessMessage($data);
                break;

            case WorkerConstants::MESSAGE_RT_SYNC_STREAM:
                if (!$data instanceof WorkerRtSyncStreamDTO) {
                    Logger::error("rtSyncStream - unexpected type: " . get_class($data));
                    break;
                }
                $this->rtSyncStream()->receive($data->frame);
                RtOrdinaryAdmission::handOnCommitted();
                break;

            default:
                // Unknown message type
                Logger::info("Unknown message type received from daemon: {$type}");
                break;
        }
    }

    /**
     * Answers one subscription again, whole, through the page of the agent serving it (HIL-1236).
     *
     * The agent is the one the subscription mirror names - recorded when a subscribe or a
     * re-decision of rights reached that agent here. A subscription the browser fan-out of this
     * worker delivers was served by an agent of this worker, so the re-send is synchronous and
     * stays inside the flush that found it owed, before the second drain of the queue: the frames
     * leave in the order they leave today. It runs under that agent and that connection, as a
     * message to the agent does - the agent's truth sources and the connection the page reads on
     * behalf of.
     *
     * @param string $page Page the subscription stands on
     * @param string $acceptKey Connection the page is owed to
     * @param array<string, mixed> $params Route params of the subscription, as the subscription mirror holds them
     * @param bool $reportRefusal Whether this deletion attempt may report its current domain refusal
     * @return PageResendOutcome What went out to the connection; Unserved when no agent of this worker serves it
     * @throws InvalidArgumentException When the subscription-error signal cannot be named
     * @throws FramePopOrderException When the page leaves the execution stack imbalanced
     */
    public function resendPage(string $page, string $acceptKey, array $params, bool $reportRefusal = false): PageResendOutcome
    {
        $router = Hilos::$sr;
        $subscription = $router?->pageSubscription($acceptKey);
        if ($subscription === null || $subscription->page !== $page || $subscription->agentType === null
            || !$subscription->admitsPageAnswer($acceptKey)) {
            return PageResendOutcome::Unserved;
        }

        $agentId = $this->agentManager->buildAgentId($subscription->agentType, $subscription->agentIndex);
        $agent = $agentId === null ? null : $this->agentManager->getAgent($agentId);
        if ($agentId === null || $agent === null) {
            return PageResendOutcome::Unserved;
        }

        $context = new PageSubscriptionContext($router, $acceptKey, $subscription);
        $fanOut = Hilos::$browser?->activePageFanOut($acceptKey);
        if ($fanOut !== null && ($fanOut->router !== $router || $fanOut->subscription !== $subscription)) {
            return PageResendOutcome::Unserved;
        }
        $answer = fn (): PageResendOutcome => $this->getPageSignalRouter($agentId, $agent)->resendPage($page, $acceptKey, $params, $reportRefusal);
        try {
            return ExecutionContext::run(
                new ExecutionFrame(agentId: $agentId, acceptKey: $acceptKey),
                $fanOut === null
                    ? fn (): PageResendOutcome => $router->withPageAnswerAuthority($context, $answer, $subscription->admittedIdentity)
                    : fn (): PageResendOutcome => $router->withPageFanOutAnswer($fanOut, $answer, $subscription->admittedIdentity),
            );
        } catch (PageSignalRouterNotFoundException) {
            return PageResendOutcome::Unserved;
        }
    }

    /**
     * Finds the agent of this worker serving one subscription, when it answers for source rows of its own.
     *
     * The walk is the re-send's: the subscription mirror names the agent. No agent is started for
     * it and no other worker is asked, so an agent that is not running here answers for nothing.
     *
     * @param PageSubscription $subscription Subscription whose rows are being built
     * @return ?BrowserSourceOwner Serving agent; null when none is bound, it is not running here, or it owns no source rows
     */
    public function sourceOwnerServing(PageSubscription $subscription): ?BrowserSourceOwner
    {
        $agentId = $this->agentManager->buildAgentId($subscription->agentType, $subscription->agentIndex);
        $agent = $agentId === null ? null : $this->agentManager->getAgent($agentId);

        return $agent instanceof BrowserSourceOwner ? $agent : null;
    }

    /**
     * @param string $page Page whose publication failed
     * @param string $acceptKey Connection that was shown the error
     * @throws FramePopOrderException When the page leaves the execution stack imbalanced
     */
    public function releaseFailedPageDelivery(string $page, string $acceptKey): void
    {
        $this->runForServingPage(
            $page,
            $acceptKey,
            static function (PageSignalRouter $router) use ($page, $acceptKey): void {
                $router->releaseFailedPageDelivery($page, $acceptKey);
            },
        );
    }

    /**
     * Refuses one live subscription because the row it was about has just been deleted.
     *
     * The walk is the re-send's. The subscription mirror names the agent, that agent is
     * already running in this worker, and the refusal runs under it and under the
     * connection, synchronously. No agent is started for it and no other worker's registry
     * is scanned. Unserved means this worker has no such owner. A failure to name the
     * error frame is not reported as the deletion.
     *
     * @param string $page Page the subscription stands on
     * @param string $acceptKey Connection the refusal is addressed to
     * @return PageResendOutcome Refused when the frame was formed; Unserved when no agent of this worker serves it
     * @throws InvalidArgumentException When the subscription-error signal cannot be named
     * @throws FramePopOrderException When the page leaves the execution stack imbalanced
     * @throws HilosException When the access gate cannot read standing or the administrator lookup
     */
    public function refuseDeletedResource(string $page, string $acceptKey): PageResendOutcome
    {
        $router = Hilos::$sr;
        $subscription = $router?->pageSubscription($acceptKey);
        if ($subscription === null || $subscription->page !== $page || $subscription->agentType === null) {
            return PageResendOutcome::Unserved;
        }

        $agentId = $this->agentManager->buildAgentId($subscription->agentType, $subscription->agentIndex);
        $agent = $agentId === null ? null : $this->agentManager->getAgent($agentId);
        if ($agentId === null || $agent === null) {
            return PageResendOutcome::Unserved;
        }

        $fanOut = Hilos::$browser?->activePageFanOut($acceptKey);
        if ($fanOut !== null && ($fanOut->router !== $router || $fanOut->subscription !== $subscription)) {
            return PageResendOutcome::Unserved;
        }
        $refuse = fn (): PageResendOutcome => $this->getPageSignalRouter($agentId, $agent)->refuseDeletedResource($page, $acceptKey);
        try {
            return ExecutionContext::run(
                new ExecutionFrame(agentId: $agentId, acceptKey: $acceptKey),
                $fanOut === null
                    ? fn (): PageResendOutcome => $router->withPageAnswerAuthority(
                        new PageSubscriptionContext($router, $acceptKey, $subscription),
                        $refuse,
                        $subscription->admittedIdentity,
                    )
                    : fn (): PageResendOutcome => $router->withPageFanOutAnswer($fanOut, $refuse, $subscription->admittedIdentity),
            );
        } catch (PageSignalRouterNotFoundException) {
            return PageResendOutcome::Unserved;
        }
    }

    /**
     * Moves one live subscription to the new address of the row it is about.
     *
     * The walk is the refusal's. The subscription mirror names the agent, that agent is
     * already running in this worker, and the move runs under it and under the connection,
     * synchronously. No agent is started for it and no other worker's registry is scanned.
     * Unserved means this worker has no such owner.
     *
     * @param string $page Page the subscription stands on
     * @param string $acceptKey Connection the move is addressed to
     * @param array<string, string> $targetParams Every route param of the new address
     * @return PageResendOutcome Refused when the frame was formed; Unserved when no agent of this worker serves it
     * @throws InvalidArgumentException When the page-moved signal cannot be named
     * @throws FramePopOrderException When the page leaves the execution stack imbalanced
     */
    public function moveRenamedResource(string $page, string $acceptKey, array $targetParams): PageResendOutcome
    {
        return $this->runForServingPage(
            $page,
            $acceptKey,
            static fn (PageSignalRouter $router): PageResendOutcome => $router->moveRenamedResource($page, $acceptKey, $targetParams),
        ) ?? PageResendOutcome::Unserved;
    }

    /**
     * @template T
     * @param string $page Page currently served
     * @param string $acceptKey Connection named by the worker mirror
     * @param Closure(PageSignalRouter): T $run Work performed in the serving agent's frame
     * @return T|null The result, or null if the subscription is not served here
     * @throws FramePopOrderException When the page leaves the execution stack imbalanced
     */
    private function runForServingPage(string $page, string $acceptKey, Closure $run): mixed
    {
        $router = Hilos::$sr;
        $subscription = $router?->pageSubscription($acceptKey);
        if ($subscription === null || $subscription->page !== $page || $subscription->agentType === null
            || !$subscription->admitsPageAnswer($acceptKey)) {
            return null;
        }

        $agentId = $this->agentManager->buildAgentId($subscription->agentType, $subscription->agentIndex);
        $agent = $agentId === null ? null : $this->agentManager->getAgent($agentId);
        if ($agentId === null || $agent === null) {
            return null;
        }

        $context = new PageSubscriptionContext($router, $acceptKey, $subscription);
        $fanOut = Hilos::$browser?->activePageFanOut($acceptKey);
        if ($fanOut !== null && ($fanOut->router !== $router || $fanOut->subscription !== $subscription)) {
            return null;
        }

        try {
            return ExecutionContext::run(
                new ExecutionFrame(agentId: $agentId, acceptKey: $acceptKey),
                fn () => $router->withPageAnswerAuthority(
                    $context,
                    fn () => $run($this->getPageSignalRouter($agentId, $agent)),
                    $subscription->admittedIdentity,
                ),
            );
        } catch (PageSignalRouterNotFoundException) {
            return null;
        }
    }

    /**
     * Marks the daemon connection as registered and logs the worker session.
     *
     * @param WorkerRegisteredDTO $data Worker registration acknowledgement
     */
    private function handleWorkerRegistered(WorkerRegisteredDTO $data): void
    {
        // Connection confirmed by daemon
        Logger::info("Connected to daemon");
        Hilos::$ac?->logWorkerSystemSignal('worker_registered', [
            'workerIndex' => $this->workerIndex,
            'isMonopolistic' => $this->isMonopolistic,
        ]);

        // Here and not at connectToDaemon(): the channel is a channel from this moment on, and
        // the master would drop a frame that arrived before it wrote this worker down. The level
        // in force is sent at once because the reporter only ever hears about CHANGES, and by now
        // the settings have already been read.
        if ($this->daemonClient !== null) {
            $reporter = new WorkerLogWriteLevelReporter($this->daemonClient);
            LogWriteLevelApplier::setListener($reporter);
            $reporter->onWriteLevelChanged(Logger::writeLevel());

            // The master's channel is ready only after registration. Subscribe once, then try
            // the current value. A cataloged setting waits for DB interest ready below, because
            // this acknowledgement precedes the master's source-readiness frame.
            if ($this->protectedModeSettingsReporter === null) {
                $this->protectedModeSettingsReporter = new ProtectedModeSettingsReporter($this->daemonClient);
                SourceChangeBus::subscribe($this->protectedModeSettingsReporter);
            }
            $this->protectedModeSettingsReporter->report();

            if ($this->deliverySettingsReporter === null) {
                $this->deliverySettingsReporter = new DeliverySettingsReporter();
                SourceChangeBus::subscribe($this->deliverySettingsReporter);
            }
            $this->deliverySettingsReporter->onRegistered($this->daemonClient);

            if (Hilos::hasFeature(HilosFeature::UPLOADS)) {
                if ($this->uploadMemorySettingsReporter === null) {
                    $this->uploadMemorySettingsReporter = new UploadMemorySettingsReporter();
                    SourceChangeBus::subscribe($this->uploadMemorySettingsReporter);
                }
                $this->uploadMemorySettingsReporter->onRegistered($this->daemonClient);
            }
        }

        // The framework declared its own readers while mounting, long before there was a link to
        // say so on. This is the first moment there is one, and the wait is here rather than at
        // the first read because these rows are the framework's own - the handshake, the
        // throttle, the waiters - and a worker that starts serving without them refuses work it
        // is perfectly able to do.
        $mounted = [
            SourceChange::KIND_RT => SourceInterestRegistry::collections(SourceChange::KIND_RT),
            SourceChange::KIND_DB => SourceInterestRegistry::collections(SourceChange::KIND_DB),
        ];
        $this->notifySourceInterest();
        // Held as a wait of the link's own and not in this call. Agent starts and their addressed
        // frames wait behind it; the stream's parts still pass, so the loop can receive the
        // snapshots that release them.
        if ($this->waitsForSources(self::PARKED_LINK_KEY, $mounted)) {
            $this->waitForSources(self::PARKED_LINK_KEY, $mounted);
        }
    }

    /**
     * Starts one worker-local agent requested by the daemon.
     *
     * @param AgentStartDTO $data Agent start request
     * @throws AgentCreationFailedException When agent creation fails
     * @throws ClaimWidthConflictException When the agent declares one collection in more than one width of a half
     * @throws ClaimedRowKeysMissingException When the agent declares a collection by rows and names none of them
     * @throws ClaimedSetKeyMissingException When the agent declares a collection by a set and names no set key
     * @throws HilosException Whatever the roster reconcile after the start hook raises
     */
    private function handleAgentStart(AgentStartDTO $data): void
    {
        $agentId = $data->agentId;

        if ($agentId === '') {
            return;
        }

        $existingAgent = $this->agentManager->getAgent($agentId);
        if ($existingAgent !== null) {
            if (isset($this->agentsWithCompletedStart[$existingAgent])) {
                $this->notifyAgentStarted($agentId, $existingAgent->getType(), $existingAgent->getIndex());
            }

            return;
        }

        // Parse agentId to extract agentType and agentIndex
        $parsed = $this->agentManager->parseAgentId($agentId);
        $agentType = $parsed->type;
        $agentIndex = $parsed->index;

        // A start that refuses up to and including placement binding leaves nothing on this worker, and
        // the master is told so before the failure travels on to the loop's containment: it wrote
        // its own record of the agent before this worker did anything, and holds every frame
        // addressed to the agent until one of the two reports arrives (HIL-629). The start hook
        // below stays outside, because an agent whose onStart() throws is one this worker keeps -
        // a master that forgot it would start a second one elsewhere. Its throw does not leave
        // this method at all: see the hook's own catch, and HIL-1040 for why.
        try {
            // Before the instance exists, because an agent is handed its data rather than asked to
            // run without it: what the class says it reads is taken up here, and waited for, so
            // onStart() opens on a collection and not on the emptiness before one. A claim that may
            // not add is waited for beside the reads: its holder never wrote those rows, so their
            // copy is on its way here exactly as a read's is. Moderation set claims wait here too,
            // before the local claim can exclude a previous holder's checks from the import.
            $reads = [
                SourceChange::KIND_RT => [...$this->agentReadsRt($agentType), ...$this->agentClaimsWaitingForRt($agentType)],
                SourceChange::KIND_DB => [...$this->agentReadsDb($agentType), ...$this->agentBorrowsDb($agentType)],
            ];
            $this->raiseSourceInterest(SourceConsumer::agent($agentId), $reads);
            if ($this->waitsForSources(SourceConsumer::agent($agentId), $reads)) {
                // Parked, and nothing created: the start is handled again, from the top, once the
                // state lands or the wait runs out ({@see releaseParkedFrames()}).
                $this->waitForSources(SourceConsumer::agent($agentId), $reads);
                $this->parkBehind($data, SourceConsumer::agent($agentId));

                return;
            }
            if (!$this->sourcesReady($reads)) {
                throw new AgentCreationFailedException($agentType, $agentIndex);
            }

            // Create agent using factory method
            $agent = $this->agentManager->createAndAddAgent($agentType, $agentIndex);
            if ($agent instanceof AbstractAgent) {
                $agent->resetSentSignals(Hilos::$sr->firstAvailableAgentSendId());
                $agent->bindLongOperation(fn (string $what, float $seconds) => $this->declareLongOperation($agentId, $what, $seconds));
            }
            Logger::logAgentStart($agent->getId(), $agent->getType());
            // Before the start hook rather than after it: an agent whose onStart() throws is still an
            // agent this worker holds, and one the tracker has never heard of is never idle.
            $now = microtime(true);
            $this->agentIdleTracker->noteStarted($agentId, $now);
            // Before the start hook and not inside it: an agent writes its first row within onStart(),
            // so the claim has to stand by then. The hook stays outside the try because the catch
            // below takes back the start of an agent that never ran, which is why it may skip
            // onStop(); a hook that throws has run, so it is not undone here, and the agent stays one
            // this worker holds, as the idle-tracker note above says. The runtime half of the claim
            // reaches the node not from this line but from notifyRtSourcesRegistered() below, once
            // the hook has returned.
            try {
                OwnershipDeclaration::claimAll($agent);
                if ($agent instanceof PlacementAware) {
                    $agent->bindPlacement($data->placementId, $data->startSequence, $data->masterStart, $data->visitRestore);
                }
            } catch (Throwable $refusal) {
                // Half the claims may already stand, and the agent is in the manager since
                // createAndAddAgent() above: without this the worker would hold an agent nobody ever
                // started, with some of its rights. Taken back the way runAgentStopHook() takes them,
                // minus onStop() - a hook that opened nothing has nothing to close.
                if ($agent instanceof AbstractAgent) {
                    $agent->resetSentSignals(null);
                }
                TruthSourceRegistry::unregisterAgent($agentId);
                RtTruthSourceRegistry::unregisterAgent($agentId);
                $this->agentManager->removeAgent($agentId);
                $this->agentIdleTracker->forget($agentId);

                throw $refusal;
            }
        } catch (Throwable $failure) {
            $this->settleRestartPageMirrors($agentId);
            // Includes factory and pre-registration declaration failures: their read interest
            // already stands even though no instance, claim or idle window has been registered.
            try {
                $this->releaseSourceInterest(SourceConsumer::agent($agentId));
            } finally {
                $this->notifyAgentStartFailed($agentId, $agentType, $agentIndex, $failure->getMessage());
            }

            throw $failure;
        }
        try {
            foreach ($this->settleRestartPageMirrors($agentId, $data->liveAcceptKeys) as $acceptKey) {
                $this->agentIdleTracker->noteSubscriber($agentId, $acceptKey, $now);
            }
            $this->setCurrentAgentId($agentId);
            // Contained here and reported as a start that happened (HIL-1040). The agent is one this
            // worker keeps - its claims stand, the idle tracker knows it, and it takes messages as it
            // did before HIL-629 - so a master told "the start failed" would be told something untrue
            // and would answer every frame held for it with a refusal. It would also never hear what
            // the agent owns in RT, which only the tail below carries. Written loudly instead: a
            // project whose hook throws has a defect, and this is the whole of what says so. Whether
            // a throwing onStart() ought to take the agent down is a question about the framework at
            // large, and it has no answer here.
            try {
                $agent->onStart();
            } catch (Throwable $hookFailure) {
                Logger::logAgentError($agentId, "Start hook failed: {$hookFailure->getMessage()}");
                Logger::error(sprintf(
                    "Agent '%s' start hook failed: %s in %s:%d - %s",
                    $agentId,
                    get_class($hookFailure),
                    $hookFailure->getFile(),
                    $hookFailure->getLine(),
                    $hookFailure->getMessage(),
                ));
            }
            // The duties this owner is owed are taken up here, in the frame onStart() ran in: its
            // claims stand, and the master holds every frame addressed to it until the started report
            // below, so a live assignment frame arrives after the resume and not inside it. A start
            // hook that threw does not cancel the resume - the agent is one this worker keeps. The
            // address is the one the master routes the assignment frame by (HIL-1951).
            if ($agent instanceof AbstractAgent) {
                AccountOperationAsks::resume($agent, $agentType, $agentIndex);
            }
            Hilos::$ac?->openAgentSession($agentType, $agentIndex);

            // Now that the agent has claimed its collections, and before it can be addressed: the rows
            // of sockets that died while it was down are struck against the roster the frame carried
            // (HIL-664). Earlier than onStart() is impossible - the write-guard has no owner to accept
            // yet - and later would mean serving presence that names people who are gone.
            $struck = ConnectionRosterReconciler::reconcile($data->liveAcceptKeys);
            if ($struck > 0) {
                Logger::info("Connection roster: dropped {$struck} connection(s) with no live socket on {$agentId} start");
            }

            // Tell the daemon what this agent took ownership of before reporting that it started:
            // the master replicates RT by that map, and the agent is addressable from the moment
            // the started notification lands.
            $this->notifyRtSourcesRegistered($agentId);
            $this->notifyAgentStarted($agentId, $agentType, $agentIndex);
        } catch (Throwable $failure) {
            // The instance still holds its claims and may have made writes. The ordinary worker
            // exit retires it, then loss of this link settles the master's unanswered start.
            $this->shouldExit = true;
            throw $failure;
        }

        $this->agentsWithCompletedStart[$agent] = true;
        if ($agent instanceof AnalyticsVisitsAgent && $agentId === AnalyticsVisitsAgent::AGENT_TYPE && $this->daemonClient !== null) {
            $client = $this->daemonClient;
            $current = fn (): bool => !$this->shouldExit && $this->daemonClient === $client && $client->isConnected()
                && $this->agentManager->getAgent($agentId) === $agent;
            $agent->afterStartReport(
                $current,
                fn (VisitClaimData $claim, int $deadline): WorkerVisitClaimDTO =>
                    new WorkerVisitClaimDTO($claim, ++$this->visitRequestSequence, $deadline),
                function (WorkerVisitClaimDTO|WorkerVisitSettledDTO $frame) use ($current, $agent): void {
                    $this->sendToDaemon($frame, static fn (): bool => $current()
                        && (!$frame instanceof WorkerVisitClaimDTO || $agent->awaitsClaim($frame)));
                },
            );
        }
        Logger::info("Agent '{$agentId}' started");
        Logger::logAgentInfo($agentId, "Agent started on worker [workerIndex={$this->workerIndex}]");
    }

    /**
     * Stops one worker-local agent requested by the daemon.
     *
     * @param AgentStopDTO $data Agent stop request
     */
    private function handleAgentStop(AgentStopDTO $data): void
    {
        $agentId = $data->agentId;

        if ($agentId === '') {
            return;
        }

        if ($data->pageMirrors === AgentStopDTO::DISCARD_RESTART_MIRRORS) {
            $this->settleRestartPageMirrors($agentId);
            return;
        }

        $agent = $this->agentManager->getAgent($agentId);
        if ($agent === null) {
            if (isset($this->stopsBehindDebt[$agentId])) {
                if ($data->stopId !== null) {
                    $this->stopsBehindDebt[$agentId]['stopIds'][$data->stopId] = $data->stopId;
                }
                if ($data->pageMirrors === AgentStopDTO::KEEP_RESTART_MIRRORS) {
                    $this->stopsBehindDebt[$agentId]['lateKeep'] = true;
                }
            } elseif ($this->daemonClient?->isConnected() === true) {
                $this->sendStop($agentId, [$data->stopId], releaseRtSources: false);
            }

            return;
        }

        try {
            $this->runAgentStopHook($agent, $data->pageMirrors === AgentStopDTO::KEEP_RESTART_MIRRORS);
        } catch (Throwable $e) {
            // A failing stop hook must not crash the worker on a daemon stop request;
            // truth sources are already unregistered in the hook's finally.
            Logger::logAgentError($agent->getId(), "Stop hook failed on agent stop request: {$e->getMessage()}");
        }
        Logger::logAgentStop($agent->getId(), $agent->getType());
        Hilos::$ac?->closeAgentSession($agent->getType(), $agent->getIndex());
        $this->agentManager->removeAgent($agentId);
        unset($this->pageSignalRouters[$agentId]);
        $this->agentIdleTracker->forget($agentId);
        Logger::info("Agent {$agentId} stopped");
        // Additional agent log from worker side
        Logger::logAgentInfo($agentId, "Agent stopped on worker [workerIndex={$this->workerIndex}]");

        // Notify daemon that agent stopped
        $this->notifyAgentStopped($agentId, $data->stopId);
    }

    /** @param DaemonAgentSignalOutcomeDTO $data Outcome of a signal sent from this worker */
    private function handleAgentSignalOutcome(DaemonAgentSignalOutcomeDTO $data): void
    {
        $this->deliverSentSignalOutcome($data->agentId, $data->sentSignal);
    }

    /**
     * @param string $senderId Sending agent as named when the signal was queued
     * @param SentSignalOutcome $outcome Terminal outcome from the master or local admission
     */
    private function deliverSentSignalOutcome(string $senderId, SentSignalOutcome $outcome): void
    {
        $agent = $this->agentManager->getAgent($senderId);
        if ($agent instanceof AbstractAgent) {
            try {
                if (ExecutionContext::run(new ExecutionFrame(agentId: $senderId), fn (): bool => $agent->handleSentSignalOutcome($outcome))) {
                    return;
                }
            } catch (Throwable $failure) {
                Logger::logAgentError($senderId, "Signal outcome hook failed for {$outcome->signalName}: {$failure->getMessage()}");
                return;
            }
        }
        if ($outcome->outcome !== DeliveryOutcome::Done) {
            Logger::logAgentWarning($senderId, $outcome->describe());
        }
    }

    /**
     * Takes the master's word that one database collection is addressed here, and opens it for
     * reading (HIL-750).
     *
     * The database twin of the RT snapshot's publication ({@see self::publishRtSnapshotMarks()}), and it
     * carries no rows for the reason it needs none: the rows are in the database this worker reads
     * for itself. What it does need is a copy that is not older than the map entry, and that is
     * what the drop is for -
     * everything read into the cache before this frame was read while nothing was being
     * addressed here, so none of it can be trusted to still be true.
     *
     * The drop comes before the mark, and the order is the whole of the guarantee: between the
     * two this worker must not answer a read, and a mark set first would let it answer one out
     * of exactly the cache that is about to be thrown away.
     * The settings reporters make their first DB read only after this mark. Their
     * registration-time calls may have deferred while the settings source was not ready.
     *
     * @param WorkerDbInterestReadyMessageDTO $data Confirmation naming the collection
     * @throws LogicException When the collection entity class is not configured (eager reload)
     * @throws DatabaseException If re-reading an eager collection from the database fails
     */
    private function handleDbInterestReadyMessage(WorkerDbInterestReadyMessageDTO $data): void
    {
        Hilos::$db?->reHydrateCollection($data->collectionKey);
        SourceInterestRegistry::markReady(SourceChange::KIND_DB, $data->collectionKey);
        if ($data->collectionKey === HilosDbContext::settings) {
            $this->protectedModeSettingsReporter?->report();
            $this->uploadMemorySettingsReporter?->report();
            $this->deliverySettingsReporter?->report();
        }
    }

    /**
     * Records which rows of one RT collection froze, or thawed, on this worker's copy.
     *
     * Only the master sees a peer link open or close, and every worker holds its own copy of what
     * that link was keeping up to date — so the verdict travels rather than being recomputed here
     * (HIL-711). A frame with no moment is the mark being lifted.
     *
     * @param WorkerRtStalenessMessageDTO $data Rows whose source became unreachable, or reachable again
     * @throws InvalidArgumentException When the staleness signal cannot be named
     */
    private function handleRtStalenessMessage(WorkerRtStalenessMessageDTO $data): void
    {
        if ($data->since === null) {
            // The master speaks of its own copy. A row this worker's stream holds missed one of its
            // operations here, and stays frozen until a snapshot gives it a base again.
            $held = $this->rtSyncStream?->heldRows($data->collectionKey) ?? [];
            if ($data->collectionKey === StateProtectedModeRuntime::RT_ITEM && $this->pendingProtectedModeFreeze() !== null) {
                $held[] = StateProtectedModeRuntime::ID;
            }
            $thawed = array_values(array_diff($data->stateIds, $held));
            RtStaleness::clear($data->collectionKey, $thawed);
            if ($data->collectionKey === StateProtectedModeRuntime::RT_ITEM && in_array(StateProtectedModeRuntime::ID, $thawed, true)) {
                $this->notifyProtectedModeRuntimeObservation();
            }
            foreach ($data->stateIds as $stateId) {
                $this->wakePageHandoff($data->collectionKey, $stateId);
            }
        } else {
            $this->rtSyncStream?->noteReceivedFreeze($data->collectionKey, $data->stateIds, $data->since);
            RtStaleness::mark($data->collectionKey, $data->stateIds, $data->since);
            $this->markUnconfirmedPageDeliveries($data->collectionKey, $data->stateIds);
        }

        $this->notifyStalenessToPages($data->collectionKey);
        // The page-wide snowflake says THAT something a page reads is frozen; this says WHICH
        // rows of which table, which is what a cell can be marked from (HIL-800). Buffered
        // rather than sent: the browser fan-out owns the addressing and runs later this tick.
        Hilos::$browser?->recordSourceStaleness($data->collectionKey, $data->stateIds);
    }

    /**
     * Wakes the existing local RT readers after a singleton snapshot or thaw. There is no delta
     * to apply or forward. The readers re-read the installed view and its mark in this turn.
     */
    private function notifyProtectedModeRuntimeObservation(): void
    {
        $this->dispatchRtSyncToAgents(new RtSyncUpdatedSignalData(StateProtectedModeRuntime::RT_ITEM, StateProtectedModeRuntime::ID, []));
    }

    /**
     * @param ProtectedModeRequestOutcomeDTO $data Outcome parsed from this worker's master connection
     * @param bool $inRtOrder Whether the frame passed the daemon RT stream's receive order
     */
    private function handleProtectedModeOutcome(ProtectedModeRequestOutcomeDTO $data, bool $inRtOrder = true): void
    {
        $pending = $this->protectedModeRequests[$data->requestId] ?? null;
        if ($pending === null || $pending[2] !== $this->daemonClient) {
            return;
        }
        [$origin, $request, $client, $expectedFreezeId] = $pending;
        $agent = $origin->get();
        if ($agent !== null && $agent->getId() !== $data->agentId) {
            return;
        }

        unset($this->protectedModeRequests[$data->requestId]);
        $client->retireProtectedModeRequest($data->requestId);
        if ($agent !== null && $this->agentManager->getAgent($data->agentId) === $agent) {
            $this->deliverProtectedModeOutcome($agent, $request, $data->result, $inRtOrder, $expectedFreezeId);
        }
    }

    /**
     * @param AbstractAgent $agent Original live initiator
     * @param ProtectedModeAgentRequest $request Original continuation
     * @param ProtectedModeRequestOutcome $outcome Terminal outcome of this request
     * @param bool $inRtOrder Whether a received success followed local RT application
     * @param ?string $expectedFreezeId Closed generation named by this repeat
     */
    private function deliverProtectedModeOutcome(
        AbstractAgent $agent,
        ProtectedModeAgentRequest $request,
        ProtectedModeRequestOutcome $outcome,
        bool $inRtOrder = true,
        ?string $expectedFreezeId = null,
    ): void {
        $agentId = $agent->getId();
        try {
            ExecutionContext::run(new ExecutionFrame(agentId: $agentId), function () use (
                $agent, $request, $outcome, $inRtOrder, $expectedFreezeId,
            ): void {
                if ($outcome->outcome === DeliveryOutcome::Done && $request->entryMode !== null) {
                    $view = $inRtOrder ? $this->readProtectedModeReadyTarget($agent, $request, $outcome->freezeId, $expectedFreezeId) : null;
                    $legacyRepeat = $this->usesLegacyFullReadyHook($request)
                        && ($expectedFreezeId !== null || $outcome->freezeId === null);
                    $matchingAttempt = $expectedFreezeId === null && $view?->freezeAttemptId === $request->freezeAttemptId;
                    if ($view === null || (!$matchingAttempt && !$legacyRepeat)) {
                        $outcome = new ProtectedModeRequestOutcome(DeliveryOutcome::Unknown);
                    } elseif ($outcome->freezeId !== null && $request->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE
                        ? !$view->circlePhotographed && $this->circleAwaitingDispatch !== $outcome->freezeId
                            && !$this->daemonClient?->hasCircleEvidence($outcome->freezeId)
                        : $matchingAttempt) {
                        $this->photographVerifierCircle($agent, $outcome->freezeId);
                    }
                }
                $agent->deliverProtectedModeOutcome($request, $outcome);
            });
        } catch (Throwable $failure) {
            Logger::logAgentError($agentId, "Protected-mode outcome hook failed: {$failure->getMessage()}");
        }
    }

    /**
     * @param AbstractAgent $agent Original initiator
     * @param ProtectedModeAgentRequest $request Original enable
     * @param ?string $freezeId Generation from the outcome, absent on a standalone node
     * @param ?string $expectedFreezeId Generation named by a conditional enable
     * @return ?ProtectedModeRuntime The locally installed ready freeze, including a standing legacy round
     */
    private function readProtectedModeReadyTarget(
        AbstractAgent $agent,
        ProtectedModeAgentRequest $request,
        ?string $freezeId,
        ?string $expectedFreezeId,
    ): ?ProtectedModeRuntime {
        if ($this->daemonClient?->isConnected() !== true || ($expectedFreezeId !== null && $expectedFreezeId !== $freezeId)) {
            return null;
        }
        $view = Hilos::$rt?->hilosProtectedModeRuntime;
        $phase = $request->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW
            ? StateProtectedModeRuntime::PHASE_VERIFYING : StateProtectedModeRuntime::PHASE_ACTIVE;
        return $view?->phase === $phase && $view->entryMode === $request->entryMode
            && $view->initiatorAgentType === $agent->getType()
            && ($view->initiatorAgentIndex === null ? null : (string)$view->initiatorAgentIndex) === $agent->getIndex()
            && $view->freezeId === $freezeId && RtStaleness::staleSince(StateProtectedModeRuntime::RT_ITEM, $view->getId()) === null
            ? $view : null;
    }

    /**
     * Settles this connection's waits before stopping its agents. Parsed definite results win.
     * An unhandled enable success still needs its ordered RT application and photograph.
     */
    private function settleProtectedModeConnectionLoss(): void
    {
        $this->circleAwaitingDispatch = null;
        foreach ($this->heldForRtSyncStream as $frame) {
            if ($frame instanceof ProtectedModeRequestOutcomeDTO) {
                $this->handleProtectedModeOutcome($frame, inRtOrder: false);
            } elseif ($frame instanceof ProtectedModeWindowOutcomeDTO) {
                WorkerDaemonClient::reportWindowOutcome($frame);
            }
        }
        while ($this->protectedModeRequests !== [] && ($frame = $this->daemonClient?->getNextMessage()) !== null) {
            if ($frame instanceof ProtectedModeRequestOutcomeDTO) {
                $this->handleProtectedModeOutcome($frame, inRtOrder: false);
            } elseif ($frame instanceof ProtectedModeWindowOutcomeDTO) {
                WorkerDaemonClient::reportWindowOutcome($frame);
            }
        }
        foreach ($this->protectedModeRequests as $requestId => [$origin, $request, $client]) {
            unset($this->protectedModeRequests[$requestId]);
            $started = $client->retireProtectedModeRequest($requestId);
            $agent = $origin->get();
            if ($agent !== null && $this->agentManager->getAgent($agent->getId()) === $agent) {
                $this->deliverProtectedModeOutcome($agent, $request, new ProtectedModeRequestOutcome(
                    $started ? DeliveryOutcome::Unknown : DeliveryOutcome::NotDelivered,
                ));
            }
        }
        foreach ($this->agentManager->getAgents() as $agent) {
            if ($agent instanceof AbstractAgent) {
                foreach ($agent->takeQueuedProtectedModeRequests() as $request) {
                    $this->deliverProtectedModeOutcome($agent, $request, new ProtectedModeRequestOutcome(DeliveryOutcome::NotDelivered));
                }
            }
        }
    }

    /**
     * Photographs the verifier circle for the initiator and hands it to the master.
     *
     * Read here and written there: the circle is three database queries, which the master is
     * forbidden, and the mode row is the master's to write, so only hashes and a count travel -
     * under the initiator's name, which is what the master checks the frame against. A photograph
     * is sent even when nobody was named: the direct window must receive one before it can finish
     * opening. The count distinguishes that from a named circle with nobody online.
     *
     * Queued rather than sent, for the order it keeps: whatever the hook queues next - the test
     * drive's answer to its enter - leaves after the circle, so a caller told the mode is ready
     * already reads the circle admitted.
     *
     * A failed read is logged on the initiator and sent as an empty photograph, so a direct window
     * still completes. The row then carries a named count of zero; the log distinguishes an empty
     * circle from a read that failed.
     *
     * @param AgentInterface $initiator Agent the ready is addressed to
     * @param ?string $freezeId Generation whose circle is photographed
     * @throws InvalidArgumentException When the circle frame to this node's master cannot be named
     */
    private function photographVerifierCircle(AgentInterface $initiator, ?string $freezeId): void
    {
        try {
            $snapshot = VerifierCircleSnapshot::capture();
        } catch (WiringRefusal $refusal) {
            Logger::logAgentError(
                $initiator->getId(),
                'Protected mode cannot photograph the verifier circle here: ' . $refusal->getMessage(),
            );

            $snapshot = new VerifierCircleSnapshot(0, []);
        } catch (Throwable $e) {
            Logger::logAgentError(
                $initiator->getId(),
                'Protected mode could not photograph the verifier circle: ' . $e->getMessage(),
            );

            $snapshot = new VerifierCircleSnapshot(0, []);
        }

        $index = $initiator->getIndex();
        Hilos::$sr->queueSignal(
            signalSource: new SignalSource(source: SignalSource::AGENT, type: $initiator->getType(), index: $index),
            signalType: new SignalType(SignalTypeConstants::PROTECTED_MODE_CIRCLE),
            signalName: new SignalName(SignalTypeConstants::PROTECTED_MODE_CIRCLE),
            signalData: new ProtectedModeCircleSignalData(
                initiatorAgentType: $initiator->getType(),
                initiatorAgentIndex: $index === null ? null : (int)$index,
                namedCount: $snapshot->namedCount,
                sessionTokenHashes: $snapshot->sessionTokenHashes,
                freezeId: $freezeId,
            ),
        );
        $this->circleAwaitingDispatch = $freezeId;

        if ($snapshot->sessionTokenHashes === []) {
            Logger::logAgentWarning(
                $initiator->getId(),
                "Verifier circle admitted 0 of {$snapshot->namedCount} named member(s)",
            );
        }
    }

    /**
     * Applies and forwards a row-scoped DB sync received from the daemon.
     *
     * The step order is part of the contract: the self-echo is dropped before the
     * applicator runs, the browser invalidation is recorded after it, and agents
     * are notified last.
     *
     * The frame's origin is passed to the applicator rather than dropped here: this worker's
     * copy of a collection is its own, so whether it takes a row created elsewhere in the
     * cluster is its own question to answer (HIL-670). Everything after the apply is unchanged
     * by it - a browser looking at a row and an agent listening for it care that the fact
     * happened, not which node it happened on.
     *
     * @param WorkerDbSyncMessageInterface $data Worker-level DB sync message (create, update or delete)
     */
    private function handleDbSyncMessage(WorkerDbSyncMessageInterface $data): void
    {
        if ($this->isOwnDbSyncEcho($data->signalData)) {
            return;
        }
        $result = match (true) {
            $data->signalData instanceof DbSyncCreatedSignalData => DbSyncApplicator::applyCreated(
                $data->signalData,
                skipSelfBroadcastCheck: false,
                originNodeId: $data->originNodeId,
            ),
            $data->signalData instanceof DbSyncUpdatedSignalData => DbSyncApplicator::applyUpdated(
                $data->signalData,
                skipSelfBroadcastCheck: false,
                originNodeId: $data->originNodeId,
            ),
            $data->signalData instanceof DbSyncDeletedSignalData => DbSyncApplicator::applyDeleted(
                $data->signalData,
                skipSelfBroadcastCheck: false,
                originNodeId: $data->originNodeId,
            ),
            default => Logger::error(
                'handleDbSyncMessage - unexpected payload: ' . get_class($data->signalData),
            ),
        };
        if ($result === null || !$result->accepted) {
            return;
        }
        $this->recordBrowserSourceChange($data->signalData, $result->sourceChange);
        $this->dispatchDbSyncToAgents($data->signalData);
    }

    /**
     * Applies and fans out a DB clear (collection truncate) received from the daemon.
     *
     * A clear is browser-only fan-out: it drops the local in-memory rows and
     * records a browser source change. It is not dispatched to agents — agents
     * that care about a truncate observe the per-collection delete/create events.
     *
     * @param WorkerDbSyncClearedMessageDTO $data Worker-level DB clear sync message
     */
    private function handleDbSyncClearedMessage(WorkerDbSyncClearedMessageDTO $data): void
    {
        if ($this->isOwnDbSyncClearEcho($data->signalData)) {
            return;
        }
        DbSyncApplicator::applyCleared(
            $data->signalData,
            skipSelfBroadcastCheck: false,
            originNodeId: $data->originNodeId,
        );
        $this->recordBrowserSourceChange($data->signalData);
    }

    /**
     * Re-reads every DB-backed collection after the database was replaced under the node (HIL-479).
     *
     * The whole-context sibling of {@see handleDbSyncClearedMessage()}: no browser source change
     * and no agent fan-out, because the event names no collection and no row - the worker simply
     * stops trusting everything it cached. A failed re-read is logged rather than thrown: the
     * alternative is a worker that dies while the node is still finishing a restore, and the
     * generation fallback in {@see DbContext::reHydrateIfDbChanged()} still catches the stale
     * rows at their first collision.
     *
     * Either way the worker answers (HIL-436). The failure used to end at the log line above,
     * where nobody restoring a database would ever see it; now it also travels back as a negative
     * answer, and it is what keeps the node closed to the verifiers who would otherwise read this
     * worker's stale caches.
     *
     * The answer echoes the announcement's round number back and nothing more (HIL-694): the
     * worker neither stores it nor reads any meaning into it, because it is answering the frame
     * in front of it. Two announcements in a row therefore get two answers, each carrying its
     * own number, and it is the daemon that decides which of them still counts.
     *
     * The analytics collector forgets the replaced database first, outside the try, because the
     * database was replaced whether or not the re-read succeeds (HIL-910); the barrier then admits
     * verifiers only once every collector of the node has let go of the old ids.
     *
     * The trigger snapshot is discarded before the collection re-read. Both the re-read and
     * confirmation of the replacement's trigger catalog must succeed before the positive answer.
     *
     * @param WorkerDbReHydrateMessageDTO $dto Announcement carrying the round to answer under
     */
    private function handleDbReHydrateMessage(WorkerDbReHydrateMessageDTO $dto): void
    {
        CustomTriggerWriteColumnSource::invalidate();
        Hilos::$ac?->forgetReplacedDatabase();

        try {
            DbSyncApplicator::applyReHydrate();
            CustomTriggerWriteColumnSource::verifyAndPublish();
            $this->sendToDaemon(new WorkerDbReHydratedDTO(round: $dto->round, ok: true));
        } catch (HilosException | LogicException $e) {
            Logger::error('handleDbReHydrateMessage - could not confirm the database replacement: ' . $e->getMessage());
            $this->sendToDaemon(
                new WorkerDbReHydratedDTO(round: $dto->round, ok: false, error: $e->getMessage()),
            );
        }
    }

    /**
     * Stops trusting the database rows this worker holds when its node starts a session with a peer.
     *
     * Shares the collection re-read with {@see handleDbReHydrateMessage()} (HIL-670).
     * Nothing is answered, because nothing is waiting: the database was
     * not replaced, no freeze is being held open, and there is no barrier to close. And the
     * failure is only logged for the same reason it is there — a worker that dies because one
     * query failed costs its node the agents and connections it was holding, while the rows it
     * kept are caught at their first collision by the generation fallback.
     *
     * The analytics collector is not told to forget here (HIL-910): its ids still name rows of
     * the same database, and forgetting them would open a second row for every live session.
     */
    private function handleDbReReadMessage(): void
    {
        try {
            DbSyncApplicator::applyReHydrate();
        } catch (DatabaseException | LogicException $e) {
            Logger::error('handleDbReReadMessage - could not re-read the database: ' . $e->getMessage());
        }
    }

    /**
     * Relays the aggregated re-hydrate verdict to the agent that announced the swap (HIL-436).
     *
     * A no-op when the agent is not (or no longer) hosted here, mirroring
     * {@see handleProtectedModeOutcome()} - but a loud one, the last of the four steps of the
     * delivery that used to end in silence (HIL-694). The announcing agent has no deadline of its
     * own any more, so a verdict that stops here stops a restore, and this line is what says
     * where it stopped.
     *
     * @param DbReHydrateCompleteDTO $data Verdict naming the announcing agent
     */
    private function handleDbReHydrateComplete(DbReHydrateCompleteDTO $data): void
    {
        if ($data->agentId === null) {
            return;
        }

        $agent = $this->agentManager->getAgent($data->agentId);
        if ($agent === null) {
            Logger::error("handleDbReHydrateComplete - agent '{$data->agentId}' is not hosted on this worker");

            return;
        }

        $agent->onDbReHydrateComplete(new DbReHydrateOutcome($data->complete, $data->problems, $data->rehydrateId));
    }

    /**
     * Dispatches a DB sync signal to every agent on this worker.
     *
     * Each agent can filter by collectionKey/idString in its onSignal* handler.
     *
     * @param DbSyncSignalDataInterface $data DB sync payload
     */
    private function dispatchDbSyncToAgents(DbSyncSignalDataInterface $data): void
    {
        $source = SignalSource::DB;

        foreach ($this->agentManager->getAgents() as $agentId => $agent) {
            if (!$agent instanceof AgentInterface) {
                continue;
            }
            $this->setCurrentAgentId($agent->getId());
            match (true) {
                $data instanceof DbSyncCreatedSignalData => $agent->onSignalDbSyncCreated(
                    $data,
                    $source,
                    SignalConstants::DB_SYNC_CREATED,
                ),
                $data instanceof DbSyncUpdatedSignalData => $agent->onSignalDbSyncUpdated(
                    $data,
                    $source,
                    SignalConstants::DB_SYNC_UPDATED,
                ),
                $data instanceof DbSyncDeletedSignalData => $agent->onSignalDbSyncDeleted(
                    $data,
                    $source,
                    SignalConstants::DB_SYNC_DELETED,
                ),
                default => Logger::error('dispatchDbSyncToAgents - unexpected payload: ' . get_class($data)),
            };
        }

        $this->setCurrentAgentId(null);
    }

    /**
     * Dispatches an RT sync signal to every agent on this worker.
     *
     * Each agent can filter by collectionKey/stateId in its onSignal* handler.
     *
     * @param RtSyncSignalDataInterface $data RT sync payload
     */
    private function dispatchRtSyncToAgents(RtSyncSignalDataInterface $data): void
    {
        $source = SignalSource::RT;

        foreach ($this->agentManager->getAgents() as $agentId => $agent) {
            if (!$agent instanceof AgentInterface) {
                continue;
            }
            $this->setCurrentAgentId($agent->getId());
            match (true) {
                $data instanceof RtSyncCreatedSignalData => $agent->onSignalRtSyncCreated(
                    $data,
                    $source,
                    SignalConstants::RT_SYNC_CREATED,
                ),
                $data instanceof RtSyncUpdatedSignalData => $agent->onSignalRtSyncUpdated(
                    $data,
                    $source,
                    SignalConstants::RT_SYNC_UPDATED,
                ),
                $data instanceof RtSyncDeletedSignalData => $agent->onSignalRtSyncDeleted(
                    $data,
                    $source,
                    SignalConstants::RT_SYNC_DELETED,
                ),
                default => Logger::error('dispatchRtSyncToAgents - unexpected payload: ' . get_class($data)),
            };
        }

        $this->setCurrentAgentId(null);
    }

    /**
     * Applies and forwards a state-scoped RT sync received from the daemon.
     *
     * The step order is part of the contract: the self-echo is dropped before the
     * applicator runs, the browser invalidation is recorded after it, and agents
     * are notified last.
     *
     * An update is applied in portions on the shares of this worker's RT passes: a row whose
     * codec refuses the patch publishes nothing, and the refusal leaves here before anyone is told.
     *
     * @param RtSyncSignalDataInterface $data RT sync carrier the daemon streamed (create, update or delete)
     * @return Generator<int, RtWork, int, void> Bounded apply, then the browser fact and the agents
     * @throws HilosException Whatever the applied write raises
     * @throws Throwable Whatever the row's codec refuses in a portioned update, before any field is published
     */
    private function handleRtSyncMessage(RtSyncSignalDataInterface $data): Generator
    {
        if ($this->isOwnRtSyncEcho($data)) {
            return;
        }
        if ($data instanceof RtSyncUpdatedSignalData) {
            yield from RtSyncApplicator::applyUpdatedInPortions($data, skipSelfBroadcastCheck: false);
        } elseif ($data instanceof RtSyncDeletedSignalData) {
            yield new RtWork();
            // Snapshot deletes can arrive without values. Keep the worker's previous row for fan-out.
            $data = RtSyncApplicator::applyDeleted($data, skipSelfBroadcastCheck: false);
        } else {
            yield new RtWork();
            match (true) {
                $data instanceof RtSyncCreatedSignalData => RtSyncApplicator::applyCreated($data, skipSelfBroadcastCheck: false),
                default => Logger::error('handleRtSyncMessage - unexpected payload: ' . get_class($data)),
            };
        }
        $this->recordBrowserSourceChange($data);
        $this->dispatchRtSyncToAgents($data);
    }

    /**
     * The ordinary RT stream of the current daemon connection, opened on first use. Its sender
     * consumes this process's ordinary FIFOs ({@see RtOrdinaryAdmission::consumeBy()}): committed
     * cells are handed on while it has room. Its receiver applies the master's writes and stages its
     * snapshots ({@see self::applyStreamedRtSync()}); a row it holds after refusing a write is marked
     * here and asks for a snapshot that gives it a base again ({@see self::markRtSyncStreamHold()}).
     *
     * @return RtSyncStreamChannel Both directions of the stream on this connection
     */
    private function rtSyncStream(): RtSyncStreamChannel
    {
        if ($this->rtSyncStream === null) {
            $client = $this->daemonClient;
            $stream = new RtSyncStreamChannel(
                static function (RtSyncStreamFrame $frame) use ($client): void {
                    $client?->send(new WorkerRtSyncStreamDTO($frame));
                },
                $this->applyStreamedRtSync(...),
                $this->wakeRtSyncStream(...),
                staleness: $this->markRtSyncStreamHold(...),
            );
            RtOrdinaryAdmission::consumeBy(static fn (): bool => $stream->hasRoom());
            $this->rtSyncStream = $stream;
        }

        return $this->rtSyncStream;
    }

    /**
     * @param string $acceptKey Connection named by the admitted operation
     * @param ConnectionsGroupOperation $operation Original arguments and generation
     * @param Closure(): bool $isCurrent Whether the initiating instance still owns the attempt
     * @param Closure(GroupOperationResultDTO): void $complete Receives the terminal outcome once
     * @param ?Closure(): mixed $retire Drops local reply envelopes when the original attempt loses its place
     * @param ?AgentInterface $agent Exact local admission owner
     * @return ?string Attempt id for cancellation, or null when the local IPC cannot accept the request
     * @throws InvalidFormatException When the operation cannot be encoded for IPC
     * @throws RandomException When an attempt id cannot be minted
     */
    public function requestSocketGroupOperation(
        string $acceptKey, ConnectionsGroupOperation $operation, Closure $isCurrent, Closure $complete, ?Closure $retire = null,
        ?AgentInterface $agent = null,
    ): ?string {
        $client = $this->daemonClient;
        if ($client?->isConnected() !== true || $this->cleaningUp) {
            return null;
        }
        if ($acceptKey === '') {
            throw new InvalidFormatException('Missing group operation connection address');
        }

        $requestId = RandomHelper::secureHex(self::GROUP_REQUEST_ID_BYTES);
        $frame = $operation->kind === ConnectionsOrderKind::JoinGroup
            ? new WorkerGroupJoinDTO(new GroupJoinSignalData(
                $operation->group, $acceptKey, $operation->params, $operation->membershipGeneration, $requestId, $operation->family,
                $operation->groupJoinAttemptId,
            ))
            : new WorkerGroupOperationDTO($requestId, $acceptKey, $operation);
        $wait = new WorkerGroupWait(
            $acceptKey, $operation,
            function () use ($client, $acceptKey, $operation, $isCurrent): bool {
                $generation = GroupMembership::generation($acceptKey);
                return $this->daemonClient === $client && $isCurrent()
                    && ($generation === null || $generation <= $operation->membershipGeneration);
            },
            $complete,
            $retire,
            $agent,
        );
        if (!$client->awaitGroupAttempt($requestId, $wait)) {
            return null;
        }
        $this->sendToDaemon($frame);
        return $requestId;
    }

    /** @param string $requestId Exact attempt owned by the initiating instance */
    public function cancelSocketGroupOperation(string $requestId): void
    {
        $this->daemonClient?->cancelGroupAttempt($requestId);
    }

    /**
     * @param string $acceptKey Connection named by an applied RT fact
     * @param bool $deleted Whether this fact confirms the end of the row
     */
    private function retireGroupAttemptsOnRtFact(string $acceptKey, bool $deleted): void
    {
        $generation = GroupMembership::generation($acceptKey);
        if ($generation !== null && $generation > 0) {
            $this->daemonClient?->cancelConnectionGroupAttempts($acceptKey, $generation - 1);
        } elseif ($deleted && $generation === null) {
            $this->daemonClient?->cancelConnectionGroupAttempts($acceptKey);
        }
    }

    /**
     * Writes one frame of this worker to the daemon. A frame the master reads against the writes this
     * worker streamed before it ({@see self::readsBehindRtWrites()}) goes, once the connection's RT
     * stream is open, in its turn among the stream's operations ({@see RtSyncStreamChannel::writeInTurn()}):
     * a write streamed before it is out whole first - all its parts, also when the pass that took it
     * had no time to cut it - so the master reads the signal an agent sent right after its RT write,
     * or the release of what a stopped agent owned and the report of its stop, only behind that write,
     * and holds it until the write is read. A report of an agent's start or stop naming an agent whose frame waits goes behind it as
     * well, so the master never reads an agent restarted here as started ahead of its old instance's
     * stop; and an answer to a socket whose handshake response waits goes behind that response, so the
     * browser never reads the rotation ticket or the answer to its sign-in ahead of who it is
     * ({@see self::orderKeyOf()}). An answer whose producer asked for a turn of its own
     * ({@see SignalRouter::leavesInRtTurn()}) waits also when its socket is free, and the next answers to
     * that socket wait behind it ({@see self::deferSocketSignal()}).
     * Every other frame is written at once, as on a peer link ({@see PeerLink::sendFrame()}):
     * the other lifecycle reports, HTTP replies, the other answers to browsers and the control frames.
     * Behind a tail of one agent's writes they waited for seconds, and a node's protected-mode entry
     * with them (HIL-2056). The stream's own frames do not come here. A worker leaving writes the
     * frames still waiting behind a stream operation before it writes its buffer out
     * ({@see self::cleanup()}). Handler outcomes and window requests require the preceding writes to have actually left.
     *
     * @param WorkerDTO|array<string, mixed> $message Frame to write, as a DTO or a message array
     * @param ?Closure(): bool $current Original reply's authority at its after-write turn
     * @throws InvalidFormatException Never: a numbered local failure has a reason only for TooLarge
     */
    private function sendToDaemon(WorkerDTO|array $message, ?Closure $current = null): void
    {
        if ($message instanceof WorkerAgentMessageDTO && $message->signal->signalType->getType() === SignalTypeConstants::AGENT_SIGNAL) {
            try {
                $line = WorkerDaemonClient::encodeLine($message);
            } catch (Throwable) {
                $line = null;
            }
            $packingFailed = $line === null || $line === WorkerAgentMessageDTO::JSON_ENCODING_FAILURE . "\n";
            if ($packingFailed || strlen($line) > SocketConstants::MAX_AGENT_SIGNAL_BYTES) {
                $refusal = $packingFailed ? null : new DeliveryRefusal(DeliveryRefusalReason::TooLarge);
                $outcome = $packingFailed ? DeliveryOutcome::NotDelivered : DeliveryOutcome::Refused;
                $name = $message->signal->signalName->getName();
                if ($message->agentId === null || $message->sendId === null) {
                    Logger::warning($refusal?->describe($name, null) ?? "Signal {$name}: JSON encoding failed");
                } elseif (SignalDelivery::confirms($message->signal)) {
                    $this->localSignalFailures[] = [$message->agentId, new SentSignalOutcome($message->sendId, $name, null, $outcome, $refusal)];
                }
                return;
            }
            $write = static fn (WorkerDaemonClient $client) => $client->sendEncodedLine($line);
        } elseif ($message instanceof WorkerGroupOperationDTO || ($message instanceof WorkerGroupJoinDTO && $message->data->requestId !== null)) {
            $id = $message instanceof WorkerGroupOperationDTO ? $message->requestId : $message->data->requestId;
            $line = WorkerDaemonClient::encodeLine($message);
            $write = static fn (WorkerDaemonClient $client) => $client->writeGroupAttempt($id, $line);
        } elseif ($message instanceof WorkerProtectedModeWindowRequestDTO) {
            $write = $this->daemonClient?->prepareWindowRequest($message);
            if ($write === null) {
                return;
            }
        } else {
            $write = static fn (WorkerDaemonClient $client) => $client->send($message);
        }
        $orderKey = self::orderKeyOf($message);
        $inTurn = self::readsBehindRtWrites($message) || ($orderKey !== null && isset($this->waitingInTurn[$orderKey]));
        if ($this->rtSyncStream === null || !$inTurn) {
            $write($this->daemonClient);

            return;
        }
        if ($orderKey !== null) {
            $this->waitingInTurn[$orderKey] = ($this->waitingInTurn[$orderKey] ?? 0) + 1;
        }
        $client = $this->daemonClient;
        $requiresStream = $message instanceof WorkerAgentSignalOutcomeDTO || $message instanceof WorkerProtectedModeWindowRequestDTO;
        $this->rtSyncStream->writeInTurn(function () use ($client, $write, $requiresStream, $orderKey, $current): void {
            if ($requiresStream && $this->rtSyncStream === null) {
                return; // Cleanup detached the stream with unwritten parts ahead of this frame.
            }
            if ($orderKey !== null && isset($this->waitingInTurn[$orderKey]) && --$this->waitingInTurn[$orderKey] === 0) {
                unset($this->waitingInTurn[$orderKey]);
            }
            if ($client !== null && ($current === null || $current())) {
                $write($client);
            }
        });
    }

    /**
     * Whether the master reads a frame of this worker against the RT writes the worker streamed before
     * it. A signal to an agent and an access re-decision of pages - by user, by connection, or by session,
     * which the master turns into the connections that carry the session - are handed on to what reads
     * the master's RT copy. An agent's answer to a command and the report of its stop say that the agent's
     * work is done: the command's caller acts on the outcome, and the master on the stop - it starts the
     * agent on another worker, or lets the cluster's placement start it on another node, once it reads
     * the report ({@see WorkerServer::startAgent()}), and a write of the old instance read after the
     * report would land over the new instance's. The release of what a stopped agent owned in RT says
     * it too: the master announces a write to the peers only while an agent of its node owns the
     * collection ({@see DaemonManager::broadcastRtSyncToPeers()}), so a release read ahead of the agent's
     * last writes would keep them from the other nodes. The outcome of a cron rule a console asked to
     * fire is a command's answer as well, written behind the cron report of the tick that fired it
     * ({@see self::sendCronFiredAcks()}), which waits as a signal: at once, it would overtake the report.
     * The one answer to a browser among them is the response to its handshake ({@see AbstractAgent::sendHandshakeResponse()}),
     * the one place it is sent from: it tells the browser who it is, and the browser acts on it with frames
     * judged against the connection row the agent wrote right before it - it joins its groups, and the
     * worker of a group reads who the socket is from its RT copy of that row - so the master must not
     * hand it on ahead of the row. Every other answer to a browser reads no RT. DB sync frames wait behind
     * preceding RT writes as well, because a receiver reacting to a DB change may read RT rows written right
     * before it in the same turn.
     *
     * @param WorkerDTO|array<string, mixed> $message Frame to write, as a DTO or a message array
     * @return bool Whether it goes in its turn behind the writes streamed before it
     */
    private static function readsBehindRtWrites(WorkerDTO|array $message): bool
    {
        if (is_array($message)) {
            return ($message[WorkerDTO::TYPE] ?? null) === WorkerConstants::MESSAGE_AGENT_STOPPED;
        }
        if ($message instanceof WorkerAgentMessageDTO) {
            $signalType = $message->signal->signalType->getType();
            $answer = $message->signal->data;

            return $signalType === SignalTypeConstants::AGENT_SIGNAL || $signalType === SignalTypeConstants::COMMAND_REPLY
                || $signalType === SignalTypeConstants::PAGE_ACCESS_REASSESS_SESSION
                || ($signalType === SignalTypeConstants::WS_USER && $answer instanceof WebSocketSignalData
                    && $answer->data instanceof HandshakeResponseSignalData);
        }

        return $message instanceof WorkerRtSourceReleasedDTO || $message instanceof WorkerPageAccessReassessMessageDTO
            || $message instanceof WorkerPageAccessReassessConnectionsMessageDTO || $message instanceof WorkerTestCronFiredDTO
            || $message instanceof WorkerAgentSignalOutcomeDTO || $message instanceof WorkerGroupOperationDTO
            || $message instanceof WorkerGroupLeaveAllDTO
            || ($message instanceof WorkerGroupJoinDTO && $message->data->requestId !== null)
            || $message instanceof WorkerDbSyncMessageInterface || $message instanceof WorkerDbSyncClearedMessageDTO
            || $message instanceof WorkerVisitClaimDTO
            || $message instanceof WorkerProtectedModeWindowRequestDTO;
    }

    /**
     * Names what a frame of this worker keeps its order with while a frame naming the same waits for its
     * turn ({@see self::sendToDaemon()}): the agent whose start or stop it reports
     * ({@see self::lifecycleAgentIdOf()}), or the socket an answer to one browser is addressed to - the
     * response to its handshake or an answer that asked for a turn of its own
     * ({@see SignalRouter::leavesInRtTurn()}), and whatever else is sent to that socket behind it.
     *
     * @param WorkerDTO|array<string, mixed> $message Frame to write, as a DTO or a message array
     * @return ?string What the frame keeps its order with, or null when no order key applies
     */
    private static function orderKeyOf(WorkerDTO|array $message): ?string
    {
        $agentId = self::lifecycleAgentIdOf($message);
        if ($agentId !== null) {
            return self::ORDER_OF_AGENT . $agentId;
        }
        if (!$message instanceof WorkerAgentMessageDTO) {
            return null;
        }
        if ($message->signal->signalType->getType() !== SignalTypeConstants::WS_USER) {
            return null;
        }
        $answer = $message->signal->data;
        if (!$answer instanceof WebSocketSignalData || $answer->targetAcceptKey === null) {
            return null;
        }

        return self::ORDER_OF_SOCKET . $answer->targetAcceptKey;
    }

    /**
     * Names the agent whose start or stop a frame of this worker reports: the report of its start, of a
     * start that did not finish, or of its stop.
     *
     * @param WorkerDTO|array<string, mixed> $message Frame to write, as a DTO or a message array
     * @return ?string Id of the agent, or null when the frame reports no agent's start or stop
     */
    private static function lifecycleAgentIdOf(WorkerDTO|array $message): ?string
    {
        if ($message instanceof WorkerVisitClaimDTO) {
            return $message->claim->agentId;
        }
        if ($message instanceof WorkerAgentStartFailedDTO || $message instanceof WorkerVisitSettledDTO) {
            return $message->agentId;
        }
        if (!is_array($message)) {
            return null;
        }
        $type = $message[WorkerDTO::TYPE] ?? null;
        if ($type !== WorkerConstants::MESSAGE_AGENT_STARTED && $type !== WorkerConstants::MESSAGE_AGENT_STOPPED) {
            return null;
        }
        $agentId = $message[AgentConstants::FIELD_AGENT_ID] ?? null;

        return is_string($agentId) ? $agentId : null;
    }

    /**
     * The stream's wake: runs this worker's RT pass now, or asks the running one for another
     * round. Work the pass's time leaves over is owed to the next iteration of the loop.
     *
     * @param RtSyncStreamChannel $channel Stream with work to do
     * @throws Throwable Whatever a round of the pass raises past the stream's own answers
     */
    private function wakeRtSyncStream(RtSyncStreamChannel $channel): void
    {
        $this->runRtPass();
    }

    /**
     * One RT pass of this worker: rounds, each on a fresh share, while work is left and the pass
     * has time. A round pumps the daemon link's stream - reading, applying in portions and sending -
     * on the ordinary share, and advances the process arena's shared retirement on its own share.
     * A wake from inside a round asks for one more instead of nesting.
     *
     * The pass first retires a bounded portion of what the arena's shared queue holds beyond its
     * bounds, as the master's dispatch does ({@see RtRowArena::retireExcess()}): agents coming back
     * from a freeze by the dozen release far more between two passes than the share retires, and
     * the backlog took monopolistic workers past their memory limit (HIL-2056). While the queue stays
     * beyond a bound when the pass ends, the loop does not wait on its socket for a frame: it runs the
     * next pass after its short active sleep, with or without one ({@see self::rtPassOwes()}).
     * Retirement within the bounds is not owed, whether the pass ran out of time with it or the ticks
     * behind the pass released it: it waits for the next iteration, whose socket wait it caps at
     * {@see self::IDLE_WAIT_SECONDS}. Owed, it kept a worker whose agent released rows on every tick on
     * its short sleep for good, and the agents of that worker ticking ten times as often (HIL-2056); a
     * remainder the pass had no time for did the same on a slow core (HIL-2627).
     *
     * @throws Throwable Whatever a round raises past the stream's own answers
     */
    private function runRtPass(): void
    {
        if ($this->rtPassRunning) {
            $this->rtPassAgain = true;

            return;
        }
        $this->rtPassRunning = true;
        $this->rtWork ??= new RtWorkScheduler();
        try {
            RtRowArena::process()->retireExcess();
            $deadline = hrtime(true) + self::RT_PASS_BUDGET_NS;
            do {
                $this->rtPassAgain = false;
                $this->rtWork->beginPass();
                $ordinary = $this->rtWork->budget(RtWorkLane::Ordinary);
                $this->advanceGroupReplyRetirements($ordinary);
                $this->rtStreamOwed = $this->rtSyncStream?->pump($ordinary) ?? false;
                $this->advanceCanceledHeldGroupSubscribes($ordinary);
                $this->advanceRtCopyDrops($this->rtWork->budget(RtWorkLane::Snapshot));
                RtNativeRetirement::advanceProcessShare($this->rtWork->budget(RtWorkLane::Retire));
            } while (($this->rtPassAgain || $this->hasRtPassWork()) && hrtime(true) < $deadline);
            $this->rtRetireOwed = RtRowArena::process()->exceedsSharedBacklog();
        } finally {
            $this->rtPassRunning = false;
        }
    }

    /**
     * @return bool Whether the RT pass owes more: a stream portion its share left, a copy nobody reads still to drop, or
     *     the arena's shared retirement
     */
    private function hasRtPassWork(): bool
    {
        return $this->rtPassAgain || $this->rtStreamOwed || $this->rtCopyDrops !== []
            || $this->hasCanceledHeldGroupHead() || $this->groupReplyRetirements?->isEmpty() === false || RtNativeRetirement::processHasPending();
    }

    /**
     * @return bool Whether the last RT pass left work the loop hurries for: a wake that came while it ran, a stream
     *     portion its share left, a copy nobody reads still to drop, or an arena queue beyond its bounds. Retirement
     *     within them is work for the next pass ({@see self::hasRtPassWork()}), not a debt of this one.
     */
    private function rtPassOwes(): bool
    {
        return $this->rtPassAgain || $this->rtStreamOwed || $this->rtCopyDrops !== []
            || $this->hasCanceledHeldGroupHead() || $this->groupReplyRetirements?->isEmpty() === false || $this->rtRetireOwed;
    }

    /**
     * Advances the drops of copies nobody here reads any more on the snapshot share of the pass, each
     * published once it is ready; one the share leaves unfinished goes on in the next pass.
     *
     * @param RtWorkBudget $share Snapshot share of the current pass
     * @throws NativeLogicException When a page lease or the selector broke under a drop
     * @throws LogicException When a drop is published inside a transaction
     * @throws InvalidArgumentException Never: the allowances are not negative
     * @throws HilosException Whatever a subscriber raises on an announcement of a dropped row
     */
    private function advanceRtCopyDrops(RtWorkBudget $share): void
    {
        foreach ($this->rtCopyDrops as $collectionKey => $drop) {
            do {
                $granted = $share->take(self::RT_SNAPSHOT_BYTES_PER_WORK);
                if ($granted === null) {
                    return;
                }
                $budget = new RtWorkBudget(self::RT_SNAPSHOT_STEPS_PER_WORK, $granted);
                $status = $drop->advance($budget);
                if ($status === RtSnapshotStatus::Ready) {
                    $drop->publish();
                }
            } while ($status === RtSnapshotStatus::Ready || $status === RtSnapshotStatus::Building
                || ($status === RtSnapshotStatus::Published && self::isRtWorkSpent($budget)));
            unset($this->rtCopyDrops[$collectionKey]);
        }
    }

    /**
     * @param RtWorkBudget $budget Allowance a staged generation was advanced on alone
     * @return bool Whether it ran out on either axis, so the generation may have work left it could not take
     * @throws InvalidArgumentException Never: the probe asks for one byte
     */
    private static function isRtWorkSpent(RtWorkBudget $budget): bool
    {
        return $budget->take(1) === null;
    }

    /**
     * The next daemon frame to handle. An agent signal or refusal, an access re-decision of pages,
     * a DB sync frame, an agent's start or a row's thaw, taken while the stream
     * still reads or applies a part it took, waits here unhandled ({@see self::waitsForRtSyncStream()}): the pass
     * applies the part's operation in portions ({@see self::runRtPass()}), and a signal to an agent the master wrote
     * after a streamed write must not reach the agent before that write is applied. The master writes such a frame
     * only behind every part of a write it streamed to this worker earlier, however many parts the write takes
     * ({@see WorkerClient::sendInTurn()}), so it is taken while the write's final part is read; and its link from the
     * worker that wrote holds its parsing the same way, so the write was queued on ahead of the signal. Every other
     * frame is handled as it comes, ahead of the waiting ones. The stream ends its reading on the passes alone, out
     * of parts it already took, so the wait never needs a frame taken after the ones it holds.
     *
     * @return ?WorkerDTO Frame to handle, or null when the queue is empty and nothing waiting is through
     */
    private function nextDaemonMessage(): ?WorkerDTO
    {
        while (true) {
            $held = $this->heldForRtSyncStream[$this->heldRtHead] ?? null;
            // A parked freeze goes through once the parts and thaws ahead of it have been handed
            // on. An open snapshot can still need that notice before the master sends more parts.
            if ($held !== null && ($this->rtSyncStream?->isReading() !== true
                || ($held instanceof WorkerRtStalenessMessageDTO && $held->since !== null))) {
                if (isset($this->canceledHeldSubscribes[$held])) {
                    return null;
                }
                $this->forgetHeldRtHead($held);
                return $held;
            }
            $message = $this->daemonClient?->getNextMessage();
            if ($message === null || !$this->waitsForRtSyncStream($message)) {
                return $message;
            }
            $this->heldForRtSyncStream[] = $message;
            $id = self::browserGroupSubscribeId($message);
            if ($id !== null) {
                $this->heldGroupSubscribes[$id] = $message;
            }
            if ($message instanceof WorkerRtStalenessMessageDTO && $message->collectionKey === StateProtectedModeRuntime::RT_ITEM
                && $message->since !== null) {
                // Remember revocation even when the stream still owes a turn for this notice.
                RtStaleness::mark($message->collectionKey, $message->stateIds, $message->since);
            }
        }
    }

    /** @param WorkerDTO $held Exact head being handled or discarded at its old position */
    private function forgetHeldRtHead(WorkerDTO $held): void
    {
        unset($this->heldForRtSyncStream[$this->heldRtHead]);
        ++$this->heldRtHead;
        if ($this->heldForRtSyncStream === []) {
            $this->heldForRtSyncStream = [];
            $this->heldRtHead = 0;
        }
        $id = self::browserGroupSubscribeId($held);
        if ($id !== null && ($this->heldGroupSubscribes[$id] ?? null) === $held) {
            unset($this->heldGroupSubscribes[$id]);
        }
    }

    /** @return bool Whether a canceled slot has reached the release position of its RT turn */
    private function hasCanceledHeldGroupHead(): bool
    {
        $held = $this->heldForRtSyncStream[$this->heldRtHead] ?? null;
        return $held !== null && isset($this->canceledHeldSubscribes[$held]) && $this->rtSyncStream?->isReading() !== true;
    }

    /**
     * @param RtWorkBudget $budget Ordinary share for canceled FIFO positions
     * @throws InvalidArgumentException Never: each position uses one structural step
     */
    private function advanceCanceledHeldGroupSubscribes(RtWorkBudget $budget): void
    {
        while ($this->hasCanceledHeldGroupHead() && $budget->take() !== null) {
            $held = $this->heldForRtSyncStream[$this->heldRtHead];
            unset($this->canceledHeldSubscribes[$held]);
            $this->forgetHeldRtHead($held);
        }
    }

    /**
     * Whether a daemon frame waits for the parts the RT stream took. What waits is what the master writes in its turn
     * behind its writes ({@see WorkerClient::sendInTurn()}) - a signal to an agent, an access re-decision of pages, a
     * DB sync frame, an agent's start, a row's thaw ({@see WorkerClient::sendRtStaleness()}) -
     * while the stream reads, and once one waits, every such frame behind it and every part or skip of an operation
     * written after it: that operation is not the one the held frame waits for. A frame naming an agent a waiting frame names
     * waits too, so within one agent the order of arrival stays the order of handling (HIL-1012): a stop handled
     * ahead of a signal sent before it would leave the signal no agent to reach. A row's freeze waits behind a
     * waiting thaw of its collection and behind any parked part, so a snapshot receives its notice at the
     * position the master sent it. The other
     * frames - source readiness, control frames, the stream's answers - are handled at once.
     *
     * @param WorkerDTO $message Frame just taken from the daemon queue
     * @return bool Whether it waits
     */
    private function waitsForRtSyncStream(WorkerDTO $message): bool
    {
        if ($message instanceof WorkerRtSyncStreamDTO) {
            return $this->heldForRtSyncStream !== [] && !$message->frame->isAnswer();
        }
        if ($message instanceof DaemonAgentMessageDTO || $message instanceof DaemonAgentSignalOutcomeDTO
            || $message instanceof ProtectedModeRequestOutcomeDTO || $message instanceof VisitClaimOutcomeDTO
            || $message instanceof GroupOperationResultDTO
            || $message instanceof WorkerPageAccessReassessMessageDTO
            || $message instanceof WorkerPageAccessReassessConnectionsMessageDTO || $message instanceof AgentStartDTO
            || $message instanceof WorkerDbSyncMessageInterface || $message instanceof WorkerDbSyncClearedMessageDTO
            || ($message instanceof WorkerRtStalenessMessageDTO && $message->since === null)) {
            return $this->heldForRtSyncStream !== [] || $this->rtSyncStream?->isReading() === true;
        }
        if ($message instanceof WorkerRtStalenessMessageDTO) {
            foreach ($this->heldForRtSyncStream as $held) {
                if ($held instanceof WorkerRtSyncStreamDTO
                    || ($held instanceof WorkerRtStalenessMessageDTO && $held->collectionKey === $message->collectionKey)) {
                    return true;
                }
            }

            return false;
        }
        $agentId = self::agentIdOf($message);
        if ($agentId === null) {
            return false;
        }
        foreach ($this->heldForRtSyncStream as $held) {
            if (self::agentIdOf($held) === $agentId) {
                return true;
            }
        }

        return false;
    }

    /** @return ?float Earliest authority revocation already received behind the worker's RT turn */
    private function pendingProtectedModeFreeze(): ?float
    {
        foreach ($this->heldForRtSyncStream as $frame) {
            if ($frame instanceof WorkerRtStalenessMessageDTO && $frame->collectionKey === StateProtectedModeRuntime::RT_ITEM
                && $frame->since !== null && in_array(StateProtectedModeRuntime::ID, $frame->stateIds, true)) {
                return $frame->since;
            }
        }

        return null;
    }

    /**
     * Applies one operation the daemon streamed, and answers it: applied once this worker holds
     * it and its agents and pages were told, refused when the apply refused. A refusal is logged
     * here, because the stream answer is the one thing the sender learns of it.
     *
     * The apply is handed back to the stream as work in portions: the stream advances it on the
     * shares of this worker's RT passes and reads the next operation only after it. A snapshot of
     * a collection is handed over at its head and staged as its rows arrive
     * ({@see self::stageStreamedRtSnapshot()}).
     *
     * A write of a collection nobody here reads any more is taken and not applied: the master
     * addressed it here before it read that the last reader went, and the copy it would land on is
     * being dropped ({@see self::releaseSourceInterest()}). It is answered applied - nothing of it is
     * lost, the snapshot of the next reader carries it.
     *
     * @param RtSyncStreamOperation|RtSyncStreamSnapshot $operation Operation read from its parts, or a snapshot at its head
     * @param Closure(bool): void $settled The stream's answer
     * @return ?Generator<int, RtWork, int, void> The apply or the staging and its answer, or null when answered at once
     */
    private function applyStreamedRtSync(RtSyncStreamOperation|RtSyncStreamSnapshot $operation, Closure $settled): ?Generator
    {
        if ($operation->originNodeId !== null) {
            Logger::error("Refusing a streamed RT write that names a node on a worker link [node={$operation->originNodeId}]");
            $settled(false);

            return null;
        }
        if ($operation instanceof RtSyncStreamSnapshot) {
            return $this->stageStreamedRtSnapshot($operation, $settled);
        }
        if (!SourceInterestRegistry::isDeclared(SourceChange::KIND_RT, $operation->collectionKey)) {
            $settled(true);

            return null;
        }

        return $this->appliedStreamedRtSync($operation, $settled);
    }

    /**
     * Stages one snapshot the daemon streamed into this worker's copy of its collection, then
     * publishes it: the first answer a reader of the collection gets here, or the base again of a
     * copy that lost it. The rows are taken as their parts are read and prepared on the stream's
     * share before the next are taken, so the snapshot is never held whole; until the publication
     * every reader of a ready copy sees it as it was.
     *
     * Rows this worker's own agents hold are left out ({@see self::rtRowsOwnedHere()}): the copy here
     * is the one they write, and the master's may lag behind it. Nothing else writes the rest while
     * the stream reads the snapshot - the master's later writes are read behind it, and a copy
     * nobody reads takes none - so a live change there is a writer the cut did not see: it cancels
     * the generation, and another snapshot is asked for. A live change that cancels the second
     * snapshot in a row is a writer here every cut of the master misses - a second owner of the rows
     * - and asking again would only be canceled again: that one is not asked again, and the next
     * event asks (a new interest, a new hold), as after a refusal; a publication ends the run, and so
     * does a cancellation for another cause. A generation one row of which failed its validator is not
     * asked for again either, as the same cut would fail again. A collection this process does not
     * hold has nothing to stage into: only its marks and readiness are published.
     *
     * The snapshot answers the interest here it was cut for, and is published only for that one: its
     * head carries the number of the worker's interest report it answers, and the interest read here
     * now is answered by the report that added the collection or a later one
     * ({@see self::$rtInterestAddedAt}). A head with an older number was cut for an interest that
     * ended before it arrived ({@see self::endRtInterest()}); it is read out and passed over, as a
     * reader that came since would otherwise be handed the rows of a copy its master stopped keeping
     * when the interest ended - and nothing is asked for, as the answer to the report that added the
     * collection is on its way. So is the head of a collection nobody here reads. A snapshot whose
     * interest ends while it stages is not published, read again or not: the interest that came since
     * is answered by a snapshot of its own. Neither cancels the drop of the copy nobody reads.
     *
     * @param RtSyncStreamSnapshot $snapshot Snapshot handed over at its head
     * @param Closure(bool): void $settled The stream's answer
     * @return Generator<int, RtWork, int, void> The staging on the stream's share, answered at its end
     * @throws LogicException When a portion arrives beyond the generation's reserve, or the generation is
     *     published inside a transaction
     * @throws NativeLogicException When a page lease or the selector broke under the generation
     * @throws InvalidArgumentException Never: the allowances are not negative
     * @throws InvalidFormatException When a swept connection cannot supply its previous fields
     * @throws HilosException Whatever a subscriber raises on an announcement of the published rows
     */
    private function stageStreamedRtSnapshot(RtSyncStreamSnapshot $snapshot, Closure $settled): Generator
    {
        $collectionKey = $snapshot->collectionKey;
        $announcement = $snapshot->announcement;
        if (!$this->answersRtInterest($collectionKey, $announcement)) {
            $read = yield from self::readOutRtSnapshot($snapshot);
            if ($read) {
                $settled(true);
            }
            if (SourceInterestRegistry::isDeclared(SourceChange::KIND_RT, $collectionKey)) {
                Logger::info("An RT snapshot of {$collectionKey} answers an interest here that ended before it came; it is passed over");
            }

            return;
        }
        unset($this->rtSnapshotsAsked[$collectionKey]);
        $this->rtInterestAnswered[$collectionKey] = true;
        if (isset($this->rtCopyDrops[$collectionKey])) {
            $this->rtCopyDrops[$collectionKey]->cancel();
            unset($this->rtCopyDrops[$collectionKey]);
        }
        // The original marks are retained without taking a native copy of their id map.
        $wereFrozen = RtStaleness::cut($collectionKey);
        $stream = $this->rtSyncStream;
        $import = RtSnapshot::stage(
            $collectionKey,
            $snapshot->scope,
            $snapshot->cutRevision,
            leavesOut: $this->rtRowsOwnedHere($collectionKey),
            liveChangeCancels: true,
        );
        try {
            // A generation for a source this process does not hold is canceled from its start.
            $held = $import->advance(new RtWorkBudget(0, 0)) !== RtSnapshotStatus::Canceled;
            while (!$snapshot->isWhole() || $snapshot->hasRows()) {
                if ($snapshot->isLost()) {
                    $import->cancel();
                    Logger::warning("An RT snapshot of {$collectionKey} was lost before its end; the next event asks for another");

                    return;
                }
                $rows = $snapshot->takeRows(RtSnapshotImport::DEFAULT_RESERVE_BYTES);
                if ($rows === null) {
                    yield new RtWork();
                    continue;
                }
                if ($held) {
                    $import->append($rows);
                    yield from self::prepareStagedRtSnapshot($import);
                }
            }
            if (!$held) {
                if ($collectionKey === StateProtectedModeRuntime::RT_ITEM) {
                    $settled(false);

                    return;
                }
                if ($this->answersRtInterest($collectionKey, $announcement)) {
                    $marks = yield from $this->prepareRtSnapshotMarks($snapshot, $stream);
                    if ($this->answersRtInterest($collectionKey, $announcement)) {
                        RtStaleness::install($collectionKey, $marks);
                        yield from $this->finishRtSnapshotPublication($collectionKey, $stream, $wereFrozen, $marks);
                    }
                }
                $settled(true);

                return;
            }
            $import->finishInput();
            $runtime = Hilos::$rt;
            $connections = $runtime?->connectionsRegistry();
            $ipc = $this->daemonClient;
            $groupFacts = new SplQueue();
            $current = fn (): bool => Hilos::$rt === $runtime && $runtime?->connectionsRegistry() === $connections
                && $this->daemonClient === $ipc && $ipc?->isConnected() === true && $this->rtSyncStream === $stream
                && $this->answersRtInterest($collectionKey, $announcement);
            if ($collectionKey === $connections?->getCollectionName()) {
                $import->afterRowPublication(static function (string $acceptKey, bool $arrived, RtRowValues $values) use (
                    $groupFacts, $current, $collectionKey,
                ): void {
                    if ($current() && RtStaleness::staleSince($collectionKey, $acceptKey) === null) {
                        $generation = $values->field(StateHilosConnection::membershipGeneration)?->toNative()
                            ?? StateHilosConnection::INITIAL_MEMBERSHIP_GENERATION;
                        if (is_int($generation)) {
                            $groupFacts->enqueue([$acceptKey, $arrived, $generation]);
                        }
                    }
                });
            }
            while (true) {
                $granted = yield new RtWork(self::RT_SNAPSHOT_BYTES_PER_WORK);
                $budget = new RtWorkBudget(self::RT_SNAPSHOT_STEPS_PER_WORK, $granted);
                $status = $import->advance($budget);
                while (!$groupFacts->isEmpty() && $current()) {
                    [$acceptKey, $arrived, $generation] = $groupFacts->dequeue();
                    yield from $ipc->reconcileSnapshotGroupWaits($acceptKey, $arrived ? $generation - 1 : $generation, $current);
                    yield from $this->reconcileDeferredGroupAdmissions($acceptKey, $generation, !$arrived, $current);
                }
                if ($status === RtSnapshotStatus::Ready && $this->answersRtInterest($collectionKey, $announcement)) {
                    $marks = yield from $this->prepareRtSnapshotMarks($snapshot, $stream);
                    if (!$this->answersRtInterest($collectionKey, $announcement)) {
                        break;
                    }
                    if ($import->advance(new RtWorkBudget(0, 0)) === RtSnapshotStatus::Ready) {
                        $import->publish($marks);
                        if ($import->advance(new RtWorkBudget(0, 0)) === RtSnapshotStatus::Published) {
                            yield from $this->finishRtSnapshotPublication($collectionKey, $stream, $wereFrozen, $marks, $snapshot->scope);
                        }
                    }
                } elseif ($status !== RtSnapshotStatus::Building
                    && ($status !== RtSnapshotStatus::Published || !self::isRtWorkSpent($budget))) {
                    break;
                }
            }
            if ($status === RtSnapshotStatus::Published) {
                $settled(true);

                return;
            }
            $import->cancel();
            if (!$this->answersRtInterest($collectionKey, $announcement)) {
                $settled(true);

                return;
            }
            $settled(false);
            if ($status === RtSnapshotStatus::Refused) {
                Logger::error("A row of the RT snapshot of {$collectionKey} failed its validator; another is asked for on the next event only");

                return;
            }
            if (!$import->wasCanceledByLiveChange()) {
                unset($this->rtSnapshotsContested[$collectionKey]);
            } elseif (isset($this->rtSnapshotsContested[$collectionKey])) {
                Logger::warning("A write here canceled the RT snapshot of {$collectionKey} twice in a row: two owners of its rows;"
                    . ' another is asked for on the next event only');

                return;
            } else {
                $this->rtSnapshotsContested[$collectionKey] = true;
            }
            Logger::warning("The RT snapshot of {$collectionKey} was canceled before its publication; another is asked for");
            $this->requestRtSnapshot($collectionKey);
        } finally {
            $import->retire();
        }
    }

    /**
     * Reads the parts of a snapshot out without staging them, for a snapshot that is not published here.
     *
     * @param RtSyncStreamSnapshot $snapshot Snapshot handed over at its head
     * @return Generator<int, RtWork, int, bool> The reading on the stream's share: true once read to its end, false
     *     when it was lost before
     */
    private static function readOutRtSnapshot(RtSyncStreamSnapshot $snapshot): Generator
    {
        while (!$snapshot->isWhole() || $snapshot->hasRows()) {
            if ($snapshot->isLost()) {
                return false;
            }
            if ($snapshot->takeRows(RtSnapshotImport::DEFAULT_RESERVE_BYTES) === null) {
                yield new RtWork();
            }
        }

        return true;
    }

    /**
     * @param string $collectionKey RT collection a snapshot is of
     * @param ?int $announcement Number of the interest report the snapshot answers, as its head carries it
     * @return bool Whether the snapshot answers the interest read here now: the collection is read, and the report
     *     that added it is the one the snapshot answers or an earlier one
     */
    private function answersRtInterest(string $collectionKey, ?int $announcement): bool
    {
        $addedAt = $this->rtInterestAddedAt[$collectionKey] ?? null;

        return $announcement !== null && $addedAt !== null && $announcement >= $addedAt
            && SourceInterestRegistry::isDeclared(SourceChange::KIND_RT, $collectionKey);
    }

    /**
     * Advances a generation over the portion just appended, on the stream's share, until its reserve
     * is free for the next portion.
     *
     * @param RtSnapshotImport $import Generation staging a snapshot
     * @return Generator<int, RtWork, int, void> Its preparation, one unit of work per request
     * @throws NativeLogicException When a page lease or the selector broke under the generation
     * @throws InvalidArgumentException Never: the allowances are not negative
     * @throws HilosException Whatever the generation's preparation raises past its own refusals
     */
    private static function prepareStagedRtSnapshot(RtSnapshotImport $import): Generator
    {
        do {
            $granted = yield new RtWork(self::RT_SNAPSHOT_BYTES_PER_WORK);
            $budget = new RtWorkBudget(self::RT_SNAPSHOT_STEPS_PER_WORK, $granted);
            $import->advance($budget);
        } while (self::isRtWorkSpent($budget));
    }

    /**
     * @param RtSyncStreamSnapshot $snapshot Whole original cut
     * @param ?RtSyncStreamChannel $stream Incoming worker channel that owns the post-cut notices
     * @return Generator<int, RtWork, int, RtStalenessBacking<float>> Prepared replacement with all notices through publication
     */
    private function prepareRtSnapshotMarks(RtSyncStreamSnapshot $snapshot, ?RtSyncStreamChannel $stream): Generator
    {
        $marks = new RtStalenessBacking();
        yield from $snapshot->encodeStaleRows($snapshot->staleRowsRevision(), $marks->write(...));
        do {
            $later = $stream?->receivedFreezesAfterCut($snapshot);
            $revision = $later?->revision();
            $reader = $later?->capture();
            foreach ($reader?->entries() ?? [] as $entry) {
                yield new RtWork();
                if ($entry !== null) {
                    [$id, $since] = $entry;
                    $marks->write($id, min($marks->current($id) ?? $since, $since));
                }
            }
            unset($reader);
            $current = $stream?->receivedFreezesAfterCut($snapshot);
        } while ($current !== $later || $current?->revision() !== $revision);

        if ($snapshot->collectionKey === StateProtectedModeRuntime::RT_ITEM) {
            $pending = $this->pendingProtectedModeFreeze();
            if ($pending !== null) {
                $id = StateProtectedModeRuntime::ID;
                $marks->write($id, min($marks->current($id) ?? $pending, $pending));
            }
        }
        return $marks;
    }

    /**
     * @param string $collectionKey Collection whose rows and marks were switched together
     * @param ?RtSyncStreamChannel $stream Original worker IPC channel
     * @param RtStalenessRead $wereFrozen Marks before the snapshot replaced them
     * @param RtStalenessBacking<float> $marks Published replacement marks
     * @param ?RtSnapshotScope $publishedScope Rows actually replaced, absent for a publication of marks alone
     * @return Generator<int, RtWork, int, void> Bounded notification of the old and new marks after atomic publication
     */
    private function finishRtSnapshotPublication(
        string $collectionKey,
        ?RtSyncStreamChannel $stream,
        RtStalenessRead $wereFrozen,
        RtStalenessBacking $marks,
        ?RtSnapshotScope $publishedScope = null,
    ): Generator {
        $published = new RtStalenessRead($marks->capture(), null, 0);
        $stream?->releaseSnapshotHold($collectionKey);
        unset($this->rtSnapshotsContested[$collectionKey]);
        SourceInterestRegistry::markReady(SourceChange::KIND_RT, $collectionKey);
        if ($collectionKey === StateProtectedModeRuntime::RT_ITEM) {
            $this->notifyProtectedModeRuntimeObservation();
        }
        foreach ($this->pageHandoffWaits as $acceptKey => $frame) {
            $this->wakePendingPageHandoff($collectionKey, $acceptKey, deleted: false);
        }
        if ($publishedScope !== null && $collectionKey === Hilos::$rt?->connectionsRegistry()?->getCollectionName()) {
            foreach (Hilos::$sr?->pageSubscriptionRecords() ?? [] as $acceptKey => $subscription) {
                if ($subscription->admittedIdentity !== null && $publishedScope->admits((string)$acceptKey, null)) {
                    $this->settleAdmittedPageMirrorOnRtFact($collectionKey, (string)$acceptKey, deletedIfAbsent: true);
                }
            }
        }
        // Both halves of the replacement are named to the tables: the rows this snapshot thawed
        // and the rows it froze. A window shows the mark per row, so it has to be told about a
        // row leaving the frozen set exactly as loudly as about one joining it (HIL-800).
        $changed = [];
        $record = static function (string $id) use ($collectionKey, &$changed): void {
            $changed[] = $id;
            if (count($changed) === self::RT_SNAPSHOT_STALENESS_NOTICE_ROWS) {
                Hilos::$browser?->recordSourceStaleness($collectionKey, $changed);
                $changed = [];
            }
        };
        yield from $wereFrozen->visit($record);
        yield from $published->visit($record);
        if ($changed !== []) {
            Hilos::$browser?->recordSourceStaleness($collectionKey, $changed);
        }
    }

    /**
     * Tells the rows of one RT collection this worker's own agents hold: named by a claim over rows,
     * whatever it may do - such a claim is ready at once, its holder keeps the copy of what it writes
     * ({@see OwnershipDeclaration::claimRtRows()}) - or covered by a claim over a set or the whole
     * collection that may add rows. A borrowed claim, which may not add, edits rows somebody else
     * brought into being and waits for their copy like a reader does, so its rows are not held here.
     *
     * @param string $collectionKey Collection to ask about
     * @return ?Closure(string, ?string): bool Whether a row, by id and set, is held here; null when none is
     */
    private function rtRowsOwnedHere(string $collectionKey): ?Closure
    {
        $whole = false;
        $rowKeys = [];
        $setKeys = [];
        foreach (array_keys($this->agentManager->getAgents()) as $agentId) {
            $agentId = (string)$agentId;
            $adds = RtTruthSourceRegistry::allowsOperation($collectionKey, $agentId, TruthSourceOperation::Add);
            $setKey = RtTruthSourceRegistry::setKeyByCollectionOf($agentId)[$collectionKey] ?? null;
            $listed = RtTruthSourceRegistry::keysByCollectionOf($agentId)[$collectionKey] ?? null;
            if ($setKey !== null) {
                if ($adds) {
                    $setKeys[$setKey] = true;
                }
            } elseif ($listed !== null) {
                foreach ($listed as $rowKey) {
                    $rowKeys[$rowKey] = true;
                }
            } elseif ($adds) {
                $whole = true;
            }
        }
        if ($whole) {
            return static fn (): bool => true;
        }
        if ($rowKeys === [] && $setKeys === []) {
            return null;
        }

        return static fn (string $id, ?string $setKey): bool => isset($rowKeys[$id]) || ($setKey !== null && isset($setKeys[$setKey]));
    }

    /**
     * Marks this worker's copy of rows its stream holds after refusing their operation, or lifts the
     * mark once a snapshot gave them a base again. The first row held of a collection asks the master
     * for that snapshot - unless the snapshot answering the report that added the collection is still
     * to come ({@see self::$rtInterestAnswered}): the master cuts it after the write the hold refused,
     * so it is that base, and a request beside it would put a second answer to the same interest in
     * flight.
     *
     * @param string $collectionKey Collection of the rows
     * @param list<string> $stateIds Rows the hold froze, or let go of
     * @param ?float $since Microtime the hold began, or null when the rows have a base again
     */
    private function markRtSyncStreamHold(string $collectionKey, array $stateIds, ?float $since): void
    {
        if ($since === null) {
            RtStaleness::clear($collectionKey, $stateIds);

            return;
        }
        RtStaleness::mark($collectionKey, $stateIds, $since);
        $this->markUnconfirmedPageDeliveries($collectionKey, $stateIds);
        if (!isset($this->rtInterestAddedAt[$collectionKey]) || isset($this->rtInterestAnswered[$collectionKey])) {
            $this->requestRtSnapshot($collectionKey);
        }
    }

    /**
     * Asks the master for one more snapshot of an RT collection this worker reads, its copy having lost
     * its base; one request waits at a time, until a snapshot of the collection that answers the
     * interest read here reaches the stream's host - the master marks its answer with the last
     * report it read, never older than the one that added the collection. A collection nobody here
     * reads is not asked for: its copy is being dropped.
     *
     * @param string $collectionKey Collection to ask a snapshot of
     */
    private function requestRtSnapshot(string $collectionKey): void
    {
        if (isset($this->rtSnapshotsAsked[$collectionKey])
            || !SourceInterestRegistry::isDeclared(SourceChange::KIND_RT, $collectionKey)
            || $this->daemonClient === null || !$this->daemonClient->isConnected()) {
            return;
        }
        $this->rtSnapshotsAsked[$collectionKey] = true;
        $this->sendToDaemon(new WorkerRtSnapshotRequestDTO($collectionKey));
    }

    /**
     * @param RtSyncStreamOperation $operation Operation read from its parts
     * @param Closure(bool): void $settled The stream's answer
     * @return Generator<int, RtWork, int, void> The apply in portions, answered at its end
     */
    private function appliedStreamedRtSync(RtSyncStreamOperation $operation, Closure $settled): Generator
    {
        try {
            yield from $this->handleRtSyncMessage($operation->signalData());
        } catch (Throwable $refused) {
            Logger::error(sprintf(
                'Streamed RT %s of %s/%s was refused: %s',
                $operation->signalType,
                $operation->collectionKey,
                $operation->stateId,
                $refused->getMessage(),
            ));
            $settled(false);

            return;
        }
        $settled(true);
        $deleted = $operation->signalType === SignalTypeConstants::RT_SYNC_DELETED;
        // A snapshot removes old copies with an empty delete before streaming their replacement.
        $copyRemoved = $deleted && $operation->row->isEmptyMap();
        $generation = $deleted && !$copyRemoved && $operation->collectionKey === Hilos::$rt?->connectionsRegistry()?->getCollectionName()
            ? ($operation->row->field(StateHilosConnection::membershipGeneration)?->toNative()
                ?? StateHilosConnection::INITIAL_MEMBERSHIP_GENERATION)
            : null;
        $this->wakePageHandoff($operation->collectionKey, $operation->stateId, $deleted, $copyRemoved, $generation);
    }

    /**
     * Recognize this worker's own DB row echo before applying a daemon echo.
     *
     * The originating worker already recorded the local DB change for browser
     * state when it sent the sync to the daemon. The echoed worker message
     * must therefore neither re-apply nor re-emit the same fact.
     *
     * Whose fact this is comes from the emitter stamp alone: another worker writing
     * the same row must not be mistaken for this one's echo.
     *
     * HIL-532 ruled that fromArray() refuses a payload missing the key, not one
     * carrying it empty, so the emptiness check stays: this side reads a payload
     * off the pipe, and an empty key here is broken input, not a sentinel this
     * code minted.
     *
     * @param DbSyncSignalDataInterface $signalData DB sync payload
     * @return bool True when this worker should ignore the daemon echo
     */
    private function isOwnDbSyncEcho(DbSyncSignalDataInterface $signalData): bool
    {
        if ($signalData->collectionKey === '' || $signalData->idString === '') {
            return false;
        }

        return Hilos::$sr?->shouldSkipDbSyncApply($signalData->emitter) ?? false;
    }

    /**
     * Recognize this worker's own DB clear before applying a daemon echo.
     *
     * The originating worker already cleared its in-memory rows and recorded the
     * browser fact when it queued the clear. Re-recording it on the echo would
     * wipe rows created in the same truncate (for example a follow-up marker
     * event), so the originating worker must ignore its own clear echo. The payload
     * carries the emitter identity and the check is a comparison with this process's
     * own.
     *
     * HIL-532 ruled that fromArray() refuses a payload missing the key, not one
     * carrying it empty, so the emptiness check stays: this side reads a payload
     * off the pipe, and an empty key here is broken input, not a sentinel this
     * code minted.
     *
     * @param DbSyncClearedSignalData $signalData DB clear sync payload
     * @return bool True when this worker should ignore the daemon echo
     */
    private function isOwnDbSyncClearEcho(DbSyncClearedSignalData $signalData): bool
    {
        if ($signalData->collectionKey === '') {
            return false;
        }

        return Hilos::$sr?->shouldSkipDbSyncApply($signalData->emitter) ?? false;
    }

    /**
     * Recognize this worker's own RT echo before applying a daemon echo.
     *
     * Whose fact this is comes from the emitter stamp alone; nothing is spent.
     *
     * HIL-532 ruled that fromArray() refuses a payload missing the key, not one
     * carrying it empty, so the emptiness check stays: this side reads a payload
     * off the pipe, and an empty key here is broken input, not a sentinel this
     * code minted.
     *
     * @param RtSyncSignalDataInterface $signalData RT sync payload
     * @return bool True when this worker should ignore the daemon echo
     */
    private function isOwnRtSyncEcho(RtSyncSignalDataInterface $signalData): bool
    {
        if ($signalData->collectionKey === '' || $signalData->stateId === '') {
            return false;
        }

        return Hilos::$sr?->shouldSkipRtSyncApply($signalData->emitter) ?? false;
    }

    /**
     * Records a DB/RT sync fact in worker-local browser source buffers.
     *
     * Local writes are recorded when the worker first drains its queued sync
     * signal. Remote writes are recorded after the daemon sync message is
     * accepted. Incoming own echoes are recognized by their emitter stamp and dropped before
     * this method, so one backend fact becomes one browser invalidation per worker.
     *
     * A runtime row is handed on in the form the payload holds it - segmented from a local
     * writer, an array off the wire - so forwarding it converts and materializes nothing.
     *
     * @param SyncSignalDataInterface $signalData Sync payload
     * @param ?SourceChange $change Normalized admitted snapshot fact, or null to use the original write
     */
    private function recordBrowserSourceChange(SyncSignalDataInterface $signalData, ?SourceChange $change = null): void
    {
        if (Hilos::$browser === null) {
            return;
        }

        $change ??= match (true) {
            $signalData instanceof DbSyncCreatedSignalData => SourceChange::dbCreated(
                $signalData->collectionKey,
                $signalData->idString,
                $signalData->row,
                $signalData->origin,
                $signalData->originRequestId,
            ),
            $signalData instanceof DbSyncUpdatedSignalData => SourceChange::dbUpdated(
                $signalData->collectionKey,
                $signalData->idString,
                $signalData->row,
                $signalData->origin,
                $signalData->originRequestId,
                previous: $signalData->previous,
            ),
            $signalData instanceof DbSyncDeletedSignalData => SourceChange::dbDeleted(
                $signalData->collectionKey,
                $signalData->idString,
                $signalData->row,
                $signalData->origin,
                $signalData->originRequestId,
            ),
            $signalData instanceof DbSyncClearedSignalData => SourceChange::dbCleared(
                $signalData->collectionKey,
                $signalData->origin,
                $signalData->originRequestId,
            ),
            $signalData instanceof RtSyncCreatedSignalData => SourceChange::rtCreated(
                $signalData->collectionKey,
                $signalData->stateId,
                $signalData->carriedRow(),
                $signalData->origin,
                $signalData->originRequestId,
            ),
            $signalData instanceof RtSyncUpdatedSignalData => SourceChange::rtUpdated(
                $signalData->collectionKey,
                $signalData->stateId,
                $signalData->carriedRow(),
                $signalData->origin,
                $signalData->originRequestId,
                previous: $signalData->carriedPrevious(),
            ),
            $signalData instanceof RtSyncDeletedSignalData => SourceChange::rtDeleted(
                $signalData->collectionKey,
                $signalData->stateId,
                $signalData->carriedRow(),
                $signalData->origin,
                $signalData->originRequestId,
            ),
            default => null,
        };

        if ($change !== null) {
            Hilos::$browser?->record($change);
        }
    }

    /**
     * Dispatches a locally-originated DB/RT sync fact to agents in this worker.
     *
     * The daemon echo is intentionally recognized and dropped as a self-broadcast, so
     * local agents must see the sync when the worker first drains the queued signal.
     *
     * @param SyncSignalDataInterface $signalData Sync payload
     */
    private function dispatchSyncToLocalAgents(SyncSignalDataInterface $signalData): void
    {
        match (true) {
            $signalData instanceof DbSyncSignalDataInterface => $this->dispatchDbSyncToAgents($signalData),
            $signalData instanceof RtSyncSignalDataInterface => $this->dispatchRtSyncToAgents($signalData),
            // A collection truncate is browser-only fan-out: agents that care observe
            // the per-row delete/create events, so this no-op is the contract.
            $signalData instanceof DbSyncClearedSignalData => null,
            default => Logger::error('dispatchSyncToLocalAgents - unexpected payload: ' . get_class($signalData)),
        };
    }

    /**
     * Handles a delivery after the RT and source waits, retaining its report until the handler's writes are dispatched.
     *
     * @param DaemonAgentMessageDTO $data Released or immediately runnable envelope
     * @throws Throwable When the handler failure must also reach the worker unit's containment
     */
    private function handleAgentDelivery(DaemonAgentMessageDTO $data): void
    {
        $outcome = DeliveryOutcome::Done;
        $reason = null;
        try {
            $this->setCurrentAgentId($data->agentId);
            if ($data->signal->data instanceof WebSocketAcceptKeySignalDTO) {
                ExecutionContext::setCurrentAcceptKey($data->signal->data->getAcceptKey());
            }
            if ($data->deadlineAtMs !== null && $this->agentSignalTimeMs() >= $data->deadlineAtMs) {
                $outcome = DeliveryOutcome::Expired;
                return;
            }
            $reason = $this->handleAgentMessage($data);
        } catch (Throwable $failure) {
            $reason = DeliveryRefusalReason::HandlerFailed;
            throw $failure;
        } finally {
            $this->collectUploadReceipt($data);
            if ($data->deliveryId !== null) {
                $this->agentSignalOutcomes[$data->deliveryId] = new WorkerAgentSignalOutcomeDTO(
                    $data->deliveryId, $reason === null ? $outcome : DeliveryOutcome::Refused, $reason,
                );
            }
        }
    }

    /** @return int Current Unix epoch milliseconds at the handler's deadline check */
    protected function agentSignalTimeMs(): int
    {
        return TimeHelper::nowMs();
    }

    /**
     * Routes one daemon-delivered agent signal to agent and page handlers.
     *
     * @param DaemonAgentMessageDTO $data Daemon-to-worker agent signal
     * @return ?DeliveryRefusalReason Transport refusal reason, or null when the route returned normally
     * @throws PageSignalRouterNotFoundException When page routing is requested for an unsupported agent
     * @throws TableRowKeyMissingException When a windowed table row is a placeholder and carries no key
     * @throws InvalidArgumentException When a command handler cannot name its reply
     * @throws RtTruthSourceWriteNotAllowedException When a connection liveness transition reaches an
     *     agent that does not own the connection row it names
     * @throws HilosException When framework read-back or the write emptying a dropped collection fails
     * @throws RandomException When the worker cannot mint a handoff challenge
     * @throws HttpPostHandlerException When a POST handler fails outside the ordinary 500 reply path
     */
    private function handleAgentMessage(DaemonAgentMessageDTO $data): ?DeliveryRefusalReason
    {
        $agentId = $data->agentId;
        $signalType = $data->signal->signalType->getType();
        $source = $data->signal->signalSource->getSource();
        $name = $data->signal->signalName->getName();
        $signalData = $data->signal->data;
        $releaseId = $data->signal->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID] ?? null;
        if ($signalType === SignalTypeConstants::PAGE_UNSUBSCRIBE
            && $signalData instanceof WebSocketPageUnsubscribeSignalDTO && is_string($releaseId)) {
            $page = $signalData->page ?? $name;
            $this->dropParkedPageDelivery($agentId, $signalData->acceptKey, $page, $releaseId);
            $this->releasePageHandoffMirror($agentId, $signalData, $source, $page, $releaseId);
            return null;
        }
        if ($signalType === SignalTypeConstants::CONNECTION_CLOSE && $signalData instanceof WebSocketCloseSignalDTO) {
            $this->daemonClient?->cancelConnectionGroupAttempts($signalData->acceptKey);
            $this->wakeGroupAdmissions($signalData->acceptKey, deleted: true);
            $this->releaseDisconnectedRestartPageMirror($signalData->acceptKey);
        }

        if (!$this->agentManager->hasAgent($agentId)) {
            Logger::error("handleAgentMessage - agent not found: {$agentId}");
            return DeliveryRefusalReason::AgentStopped;
        }

        $agent = $this->agentManager->getAgent($agentId);
        if ($agent === null) {
            Logger::error("handleAgentMessage - agent is null: {$agentId}");
            return DeliveryRefusalReason::AgentStopped;
        }

        // The one door every addressed frame comes through - action, page subscribe, handshake,
        // connection close, agent signal, cron - so being needed is decided in a single place.
        // The db_sync and rt_sync broadcasts the daemon fans out to every agent arrive by their
        // own methods and are deliberately not marked: counted as being addressed, they would
        // mean no installation with traffic ever reaches an idle moment.
        $this->agentIdleTracker->noteAddressed($agentId, microtime(true));

        $apiRequestKey = Hilos::$ac?->getSignalMetaKey($data->signal, AnalyticsCollector::META_API_REQUEST_KEY);
        $userActionKey = Hilos::$ac?->getSignalMetaKey($data->signal, AnalyticsCollector::META_USER_ACTION_KEY);

        // Route to appropriate handler in agent based on signal type
        switch ($signalType) {
            case SignalTypeConstants::SYSTEM:
                if ($signalData instanceof SystemSignalDTO) {
                    Hilos::$ac?->logAgentSystemSignal($agent->getType(), $agent->getIndex(), $name, $signalData->toArray());
                    if ($apiRequestKey !== null) {
                        Hilos::$ac?->logApiAgentAction($apiRequestKey, $agent->getType(), $agent->getIndex(), $name, $signalData->toArray());
                    }
                    $agent->onSignalSystem($signalData, $source, $name);
                } else {
                    Logger::error("onSignalSystem - invalid signal data type: " . get_class($signalData));
                }
                break;

            case SignalTypeConstants::CRON:
                if ($signalData instanceof CronSignalDTO) {
                    Hilos::$ac?->logAgentCronSignal($agent->getType(), $agent->getIndex(), $name, $signalData->toArray());
                    if ($apiRequestKey !== null) {
                        Hilos::$ac?->logApiAgentAction($apiRequestKey, $agent->getType(), $agent->getIndex(), $name, $signalData->toArray());
                    }
                    JournalReceiptScope::run(
                        JournalReceiptData::cron($signalData->cronName, $signalData->cronExpression, $agent->getId()),
                        function () use ($agentId, $agent, $signalData, $source, $name): void {
                            $this->onCronHandled($name, $signalData);
                            $agent->onSignalCron($signalData, $source, $name);
                            $this->getPageSignalRouter($agentId, $agent)->dispatchCron($signalData, $source, $name);
                        },
                    );
                } else {
                    Logger::error("onSignalCron - invalid signal data type: " . get_class($signalData));
                }
                break;

            case SignalTypeConstants::HANDSHAKE:
                if ($signalData instanceof WebSocketHandshakeSignalDTO) {
                    // The master opened the connection row without an owner because reading a
                    // browser session on the accept loop is forbidden; the join happens here,
                    // and before the hook, so a user identified in it lands on a live session.
                    Hilos::$ac?->attachWsConnectionToBrowserSession(
                        $signalData->acceptKey,
                        $signalData->sessionToken,
                        HttpHeaderHelper::get($signalData->headers, HttpConstants::HEADER_USER_AGENT),
                        HttpHeaderHelper::get($signalData->headers, HttpConstants::HEADER_ACCEPT_LANGUAGE),
                    );
                    try {
                        $agent->onSignalHandshake($signalData, $source, $name);
                    } catch (ValidationException $e) {
                        Logger::info("Handshake rejected: acceptKey={$signalData->acceptKey}, reason={$e->getMessage()}");
                    }
                } else {
                    Logger::error("onSignalHandshake - invalid signal data type: " . get_class($signalData));
                }
                break;

            case SignalTypeConstants::CONNECTION_CLOSE:
                if ($signalData instanceof WebSocketCloseSignalDTO) {
                    $this->dispatchPageUnsubscribeIfTrackedOnConnectionClose($agentId, $agent, $signalData, $source);
                    if ($signalData->acceptKey !== '') {
                        $this->forgetPageHandoff($signalData->acceptKey);
                        Hilos::$sr?->unsubscribeFromAll($signalData->acceptKey);
                        // Anything this connection was waiting to have judged dies with it:
                        // held frames would otherwise sit out their deadline and then be
                        // dispatched at a socket nobody is listening on.
                        ($this->pageSignalRouters[$agentId] ?? null)?->dropPendingFrames($signalData->acceptKey);
                        Hilos::$browser?->dropHeldFacetCounts($signalData->acceptKey);
                        $this->dropParkedFrames(SourceConsumer::page($signalData->acceptKey));
                        // Release what the page read, as an explicit unsubscribe does. Interest
                        // precedes the subscription record; a release after dropping parked
                        // frames is harmless when that path already released it.
                        $this->releaseSourceInterest(SourceConsumer::page($signalData->acceptKey));
                        $this->agentIdleTracker->dropSubscriber($agentId, $signalData->acceptKey, microtime(true));
                    }
                    $agent->onSignalConnectionClose($signalData, $source, $name);
                } else {
                    Logger::error("onSignalConnectionClose - invalid signal data type: " . get_class($signalData));
                }
                break;

            case SignalTypeConstants::CONNECTION_LIVENESS:
                if ($signalData instanceof WebSocketLivenessSignalDTO) {
                    // Written as the addressed agent, so the row's own write checks that agent's
                    // claim. A connection already gone - or a project that keeps none - is nothing
                    // to do: a late transition never brings a row back (HIL-1566).
                    $connections = Hilos::$rt?->connectionsRegistry();
                    if (isset($connections[$signalData->acceptKey])) {
                        $connections[$signalData->acceptKey]->actions->setProbablyOffline($signalData->probablyOffline);
                    }
                } else {
                    Logger::error("connectionLiveness - invalid signal data type: " . get_class($signalData));
                }
                break;

            case SignalTypeConstants::ACTION:
                if ($signalData instanceof WebSocketActionSignalDTO) {
                    if ($userActionKey !== null) {
                        try {
                            $context = Hilos::$ac?->getSignalActionContext($data->signal);
                            if ($context !== null) {
                                $actor = Takeover::resolveActionActor($userActionKey, $context);
                                if ($actor !== null) {
                                    Hilos::$ac?->logActionActor($actor);
                                }
                            }
                        } catch (Throwable $failure) {
                            Logger::logAgentError($agentId, 'Could not record action actor evidence: ' . $failure::class);
                        }
                    }
                    Hilos::$ac?->logAgentUserAction($agent->getType(), $agent->getIndex(), $userActionKey, $name, $signalData->toArray());
                    if ($apiRequestKey !== null) {
                        Hilos::$ac?->logApiAgentAction($apiRequestKey, $agent->getType(), $agent->getIndex(), $name, $signalData->toArray());
                    }
                    $this->onActionHandled($name, $signalData);
                    $agent->onSignalAction($signalData, $source, $name);
                    // Both owners of an action go through the one dispatcher, page-owned and
                    // agent-owned alike: it is where the identity wait, the throttle park, the
                    // auth guard and the tracked reply live, and an agent that was called
                    // straight from here reached none of them (HIL-622).
                    $this->getPageSignalRouter($agentId, $agent)->dispatchAction($signalData, $source, $userActionKey);
                } else {
                    Logger::error("onSignalAction - invalid signal data type: " . get_class($signalData));
                }
                break;

            case SignalTypeConstants::FRAME_BINARY:
                if ($signalData instanceof WebSocketFrameBinarySignalDTO) {
                    $this->onFrameBinaryHandled($signalData, $source, $name);
                    $agent->onSignalFrameBinary($signalData, $source, $name);
                    $this->getPageSignalRouter($agentId, $agent)->dispatchFrameBinary($signalData, $source, $name);
                } else {
                    Logger::error("onSignalFrameBinary - invalid signal data type: " . get_class($signalData));
                }
                break;

            case SignalTypeConstants::PAGE_SUBSCRIBE:
            case SignalTypeConstants::PAGE_ACCESS_REASSESS:
                if ($signalData instanceof WebSocketPageSubscribeSignalDTO) {
                    $page = $signalData->page ?? $name;
                    $acceptKey = $signalData->acceptKey;
                    $reassess = $signalType === SignalTypeConstants::PAGE_ACCESS_REASSESS;
                    $identityRouted = Hilos::$sr?->pageAgentIndexRoute($page)?->source?->followsConnectionIdentity() === true;
                    $expected = PageHandoffIdentity::fromMeta($data->signal->meta);
                    $proof = isset($data->signal->meta[PageHandoffIdentity::META_PROOF]);
                    $trackedHandoff = $identityRouted && $signalData->deliveryId !== null;
                    $subscription = Hilos::$sr?->pageSubscription($acceptKey);
                    if ($reassess && (!$identityRouted || (!$proof && $source !== SignalSource::DAEMON))) {
                        $reassessRouter = Hilos::$sr;
                        $reassessAuthority = $reassessRouter !== null && $subscription !== null && $subscription->page === $page
                            ? new PageSubscriptionContext($reassessRouter, $acceptKey, $subscription)
                            : $signalData;
                        $reassessAnswer = function () use ($agentId, $agent, $signalData, $source, $name): void {
                            $this->getPageSignalRouter($agentId, $agent)->dispatchPageAccessReassess($signalData, $source, $name);
                        };
                        if (!$identityRouted) {
                            if ($reassessRouter !== null) {
                                $reassessRouter->withPageAnswerAuthority($reassessAuthority, $reassessAnswer);
                            } else {
                                $reassessAnswer();
                            }
                            Hilos::$sr?->bindPageAgent($acceptKey, $page, $agent->getType(), $agent->getIndex());
                        } elseif ($subscription?->page === $page && $subscription->agentType === $agent->getType()
                            && $subscription->agentIndex === $agent->getIndex()) {
                            if ($reassessRouter !== null) {
                                $reassessRouter->withPageAnswerAuthority($reassessAuthority, $reassessAnswer);
                            } else {
                                $reassessAnswer();
                            }
                        }
                        break;
                    }

                    $pageConsumer = SourceConsumer::page($acceptKey);
                    $pageReads = $this->pageSourceReads($page);
                    if ($trackedHandoff) {
                        if ($expected === null || ($subscription?->deliveryId !== null
                            && !PageHandoffIdentity::follows($acceptKey, $signalData->deliveryId, $subscription->deliveryId))) {
                            break;
                        }
                        if ($proof) {
                            $admitted = $this->acceptPageHandoffProof($data, $signalData, $agent);
                            if ($admitted === null) {
                                break;
                            }
                            $reassess = $admitted->signal->signalType->getType() === SignalTypeConstants::PAGE_ACCESS_REASSESS;
                            $source = $admitted->signal->signalSource->getSource();
                        } else {
                            $admitted = $this->rememberPageHandoff($data, $signalData, $agent);
                            if ($admitted === null) {
                                break;
                            }
                        }

                        $reads = $pageReads;
                        $reads[SourceChange::KIND_RT][] = $expected->collectionKey;
                        if ($expected != PageHandoffIdentity::current($acceptKey)
                            || $this->waitsForSources($pageConsumer, $reads)) {
                            if ($proof) {
                                unset($this->pageHandoffChallenges[$acceptKey]);
                            }
                            break;
                        }
                        if (!$proof) {
                            $this->requestPageHandoffProof($admitted, $signalData);
                            break;
                        }
                    } elseif ($reassess && $identityRouted) {
                        if ($proof || $expected === null || $subscription !== null) {
                            break;
                        }
                        if ($expected != PageHandoffIdentity::current($acceptKey)) {
                            $this->rememberPageHandoff($data, $signalData, $agent);
                            break;
                        }
                    } elseif ($proof) {
                        break;
                    }

                    $waiting = $this->pageHandoffWaits[$acceptKey]->signal->data ?? null;
                    if (!$trackedHandoff && $waiting instanceof WebSocketPageSubscribeSignalDTO && $waiting->deliveryId !== null
                        && $signalData->deliveryId !== null
                        && PageHandoffIdentity::follows($acceptKey, $signalData->deliveryId, $waiting->deliveryId)) {
                        $this->forgetPageHandoff($acceptKey);
                    }
                    $previousAgent = $this->agentManager->buildAgentId($subscription?->agentType, $subscription?->agentIndex);
                    $previousDeliveryId = $subscription?->deliveryId ?? $subscription?->socketDeliveryId;
                    if ($previousAgent !== null && ($trackedHandoff
                        || ($previousDeliveryId !== null && $previousAgent !== $agentId))) {
                        $this->releasePageHandoffMirror(
                            $previousAgent, new WebSocketPageUnsubscribeSignalDTO($acceptKey),
                            $source, $subscription->page, $previousDeliveryId,
                        );
                    } elseif (!$trackedHandoff && !$reassess) {
                        $this->dispatchPreviousPageUnsubscribeIfReplaced($agentId, $agent, $signalData, $name, $source);
                    }
                    // The old holder's hook may have changed the mirror, the wait or the connection.
                    if ($trackedHandoff) {
                        if (($this->pageHandoffWaits[$acceptKey] ?? null) !== $admitted
                            || $this->agentManager->getAgent($agentId) !== $agent) {
                            break;
                        }
                        if (Hilos::$sr?->pageSubscription($acceptKey) !== null || $expected != PageHandoffIdentity::current($acceptKey)) {
                            $this->expirePageHandoff($acceptKey, $admitted);
                            break;
                        }
                    }
                    $this->takeUpPageSources($page, $acceptKey, $trackedHandoff ? $expected->collectionKey : null);
                    if (!$trackedHandoff && $this->waitsForSources($pageConsumer, $pageReads)) {
                        $this->waitForSources($pageConsumer, $pageReads);
                        $this->parkBehind($data, $pageConsumer);
                        break;
                    }
                    if ($trackedHandoff) {
                        // Consume the grant, keeping its exact wait through the project hook.
                        $this->pageHandoffChallenges[$acceptKey] = false;
                    } elseif ($reassess) {
                        $this->forgetPageHandoff($acceptKey);
                    }
                    // A real subscribe starts a new answer, including a same-page reconnect and a
                    // parked frame admitted here. Registration follows that answer and must preserve
                    // any debt it sets, and the row the answer binds. A silent resend is not this path.
                    Hilos::$sr?->clearPageDeliveryFailure($signalData->acceptKey);
                    Hilos::$sr?->clearPageResource($signalData->acceptKey);
                    $before = Hilos::$sr?->pageSubscription($acceptKey);
                    try {
                        $agent->onSignalPageSubscribe($signalData, $source, $name);
                        $pageRouter = $this->getPageSignalRouter($agentId, $agent);
                    } catch (Throwable $failure) {
                        if ($trackedHandoff) {
                            $this->expireAdmittedPageHandoff($acceptKey, $admitted, $before);
                        }
                        throw $failure;
                    }
                    if ($trackedHandoff) {
                        if (($this->pageHandoffWaits[$acceptKey] ?? null) !== $admitted) {
                            break;
                        }
                        if (Hilos::$sr?->pageSubscription($acceptKey) !== $before
                            || $this->agentManager->getAgent($agentId) !== $agent
                            || $expected != PageHandoffIdentity::current($acceptKey)) {
                            $this->expireAdmittedPageHandoff($acceptKey, $admitted, $before);
                            break;
                        }
                        $this->forgetPageHandoff($acceptKey);
                    }
                    $answer = static function () use ($reassess, $pageRouter, $signalData, $source, $name): void {
                        if ($reassess) {
                            $pageRouter->dispatchPageAccessReassess($signalData, $source, $name);
                        } else {
                            $pageRouter->dispatchPageSubscribe($signalData, $source, $name);
                        }
                    };
                    // The answer is built before rememberPageSubscriptionAfterSubscribe replaces the worker mirror.
                    Hilos::$sr->withPageAnswerAuthority($signalData, $answer, $trackedHandoff ? $expected : null);
                    if ($trackedHandoff && (Hilos::$sr?->pageSubscription($acceptKey) !== $before
                        || $this->agentManager->getAgent($agentId) !== $agent
                        || $expected != PageHandoffIdentity::current($acceptKey))) {
                        break;
                    }
                    $this->rememberPageSubscriptionAfterSubscribe($signalData, $name, $agent, $trackedHandoff ? $expected : null);
                    if (!$reassess) {
                        $pageRouter->bindPendingPageSubscribe($signalData);
                    }
                    $this->agentIdleTracker->noteSubscriber($agentId, $signalData->acceptKey, microtime(true));
                } else {
                    Logger::error("{$signalType} - invalid signal data type: " . get_class($signalData));
                }
                break;

            case SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION:
                if ($signalData instanceof WebSocketPageUpdateSubscriptionSignalDTO) {
                    $agent->onSignalPageUpdateSubscription($signalData, $source, $name);
                    $this->getPageSignalRouter($agentId, $agent)->dispatchPageUpdateSubscription($signalData, $source, $name);
                } else {
                    Logger::error("onSignalPageUpdateSubscription - invalid signal data type: " . get_class($signalData));
                }
                break;

            case SignalTypeConstants::PAGE_UNSUBSCRIBE:
                if ($signalData instanceof WebSocketPageUnsubscribeSignalDTO) {
                    $this->releasePageHandoffMirror($agentId, $signalData, $source, $name, null);
                } else {
                    Logger::error("onSignalPageUnsubscribe - invalid signal data type: " . get_class($signalData));
                }
                break;

            case SignalTypeConstants::TABLE_VIEWPORT:
                if ($signalData instanceof WebSocketTableViewportSignalDTO) {
                    $this->getPageSignalRouter($agentId, $agent)->dispatchTableViewport($signalData, $source, $name);
                } else {
                    Logger::error("dispatchTableViewport - invalid signal data type: " . get_class($signalData));
                }
                break;

            case SignalTypeConstants::TABLE_FACETS:
                if ($signalData instanceof WebSocketTableFacetsSignalDTO) {
                    $this->getPageSignalRouter($agentId, $agent)->dispatchTableFacets($signalData, $source, $name);
                } else {
                    Logger::error("dispatchTableFacets - invalid signal data type: " . get_class($signalData));
                }
                break;

            case SignalTypeConstants::TABLE_RENDERED:
                if ($signalData instanceof WebSocketTableRenderedSignalDTO) {
                    $this->getPageSignalRouter($agentId, $agent)->dispatchTableRendered($signalData, $source, $name);
                } else {
                    Logger::error("dispatchTableRendered - invalid signal data type: " . get_class($signalData));
                }
                break;

            case SignalTypeConstants::TABLE_ROW_FOCUS:
                if ($signalData instanceof WebSocketTableRowFocusSignalDTO) {
                    $this->getPageSignalRouter($agentId, $agent)->dispatchTableRowFocus($signalData, $source, $name);
                } else {
                    Logger::error("dispatchTableRowFocus - invalid signal data type: " . get_class($signalData));
                }
                break;

            case SignalTypeConstants::COMMAND_REQUEST:
                if ($signalData instanceof CommandRequestDTO) {
                    // The hop the master cannot see, and the one that says whether a mute command
                    // was late getting here or late being answered (HIL-1000). Written to the
                    // agent's own journal, beside the reply it leaves through.
                    Logger::logAgentInfo(
                        $agentId,
                        "Command channel: took {$signalData->command} #{$signalData->correlationId}",
                    );
                    $signalData = $signalData->forAttempt($data->signal->meta[SignalDTO::COMMAND_ATTEMPT_ID] ?? null);
                    $previous = $agent instanceof AbstractAgent ? $agent->exchangeActiveCommand($signalData) : null;
                    try {
                        $parsedCommandData = Hilos::$sr?->createCommandPayloadDTO($name, $signalData) ?? $signalData;
                        $dispatch = static fn () => $agent->onSignalCommand($parsedCommandData, $source, $name);
                        if (
                            $agentId === HilosAgentType::HILOS_ANALYTICS
                            && in_array($signalData->command, [
                                CliCommands::ANALYTICS_TEST_BROWSER_ENTRY,
                                CliCommands::ANALYTICS_TEST_SETTING_CHANGES,
                                AnalyticsCommandConstants::TEST_VISIT,
                            ], true)
                        ) {
                            $dispatch();
                        } else {
                            JournalReceiptScope::run(
                                JournalReceiptData::cli(
                                    $signalData->command,
                                    $agent->getId(),
                                    Hilos::$sr?->commandReceiptAddress($name, $signalData) ?? [],
                                ),
                                $dispatch,
                            );
                        }
                    } catch (InvalidCommandPayloadException $e) {
                        Logger::logAgentError($agent->getId(), "Command payload validation failed: {$e->getMessage()}");
                        $agent->replyToCommand(CommandReplyDTO::error($signalData->correlationId, $e->getMessage()));
                    } catch (AgentException $e) {
                        Logger::logAgentError($agent->getId(), "Command handler failed: {$e->getMessage()}");
                        $agent->replyToCommand(CommandReplyDTO::error(
                            $signalData->correlationId,
                            "{$name} failed: {$e->getMessage()}",
                        ));
                    } finally {
                        if ($agent instanceof AbstractAgent) {
                            $agent->exchangeActiveCommand($previous);
                        }
                    }
                } else {
                    Logger::error("onSignalCommand - invalid signal data type: " . get_class($signalData));
                }
                break;

            case SignalTypeConstants::HTTP_REQUEST:
                if ($signalData instanceof HttpRequestDTO) {
                    // The hop the master cannot see, as for a command: whether a request that
                    // looked mute from the browser was late getting here or late being answered.
                    Logger::logAgentInfo($agentId, "HTTP: took {$name} #{$signalData->correlationId}");
                    $post = $signalData->method === HttpConstants::METHOD_POST;
                    $address = "{$signalData->method} {$signalData->path} #{$signalData->correlationId}";
                    if ($post) {
                        // The PHP handler logs before throwing, so give it the safe message at entry.
                        set_error_handler(fn (int $severity, string $message, string $file, int $line): bool => $this->errorHandler(
                            $severity,
                            "HTTP handler failed: {$address} (" . ErrorException::class . ')',
                            $file,
                            $line,
                        ));
                    }
                    try {
                        try {
                            $agent->onSignalHttpRequest($signalData, $source, $name);
                        } finally {
                            if ($post) {
                                restore_error_handler();
                            }
                        }
                    } catch (Throwable $failure) {
                        if (!$post && !$failure instanceof AgentException) {
                            throw $failure;
                        }
                        $detail = $post
                            ? "{$address} (" . $failure::class . ')'
                            : $failure->getMessage();
                        $message = "HTTP handler failed: {$detail}";
                        if (!$failure instanceof AgentException) {
                            // The contained failure and its hook receive only the safe message.
                            throw new HttpPostHandlerException($message);
                        }

                        // A parked browser has no window of its own on the server side: left
                        // unanswered, it waits for its own timeout. The worker answers instead.
                        Logger::logAgentError($agent->getId(), $message);
                        $agent->replyToHttpRequest(HttpReplyDTO::refusal($signalData, HttpConstants::HTTP_INTERNAL_ERROR));
                    }
                } else {
                    Logger::error("onSignalHttpRequest - invalid signal data type: " . get_class($signalData));
                }
                break;

            case SignalTypeConstants::GROUP_SUBSCRIBE:
            case SignalTypeConstants::GROUP_UNSUBSCRIBE:
            case SignalTypeConstants::GROUP_UPDATE_SUBSCRIPTION:
                $this->handleGroupSubscription($agent, $data);
                break;

            case SignalTypeConstants::AGENT_SIGNAL:
                if ($signalData instanceof AgentSignalData) {
                    // Only this branch names the sender in full: the nine others hand out the
                    // kind of source, and the top-level $source they share has to stay that.
                    if (isset($data->signal->meta[SignalDTO::COMMAND_ATTEMPT_ID])) {
                        $signalData = $signalData->forAttempt($data->signal->meta[SignalDTO::COMMAND_ATTEMPT_ID]);
                    }
                    $sender = SignalSource::describe($data->signal->signalSource);
                    if ($apiRequestKey !== null) {
                        Hilos::$ac?->logApiAgentAction($apiRequestKey, $agent->getType(), $agent->getIndex(), $name, $signalData->toArray());
                    }
                    $this->onAgentSignalHandled($name, $signalData);
                    if ($name === HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_ROWS) {
                        $payload = (Hilos::$sr?->createAgentSignalPayloadDTO($name, $signalData) ?? $signalData)->data;
                        if (!$payload instanceof CustomTriggerRowsSignalData) {
                            throw new InvalidAgentSignalPayloadException($name, CustomTriggerRowsSignalData::class, $payload);
                        }
                        CustomTriggerRowsReread::apply($agent, $payload);
                        return null;
                    }
                    $dispatch = function () use ($data, $signalData, $name, $agent, $sender, $agentId): ?Throwable {
                        // Only the executor's own method takes an admitted call, neither onSignalAgent() nor a page (HIL-2728).
                        if ($name === HilosSignalConstants::HILOS_MCP_OPERATION) {
                            try {
                                $call = (Hilos::$sr?->createAgentSignalPayloadDTO($name, $signalData) ?? $signalData)->data;
                                if (!$call instanceof McpOperationRequestSignalData) {
                                    throw new InvalidAgentSignalPayloadException($name, McpOperationRequestSignalData::class, $call);
                                }
                                McpOperationErrorMask::run(
                                    $call->correlationId,
                                    static fn () => McpOperationDelivery::deliver($call, $data->signal->signalSource, $agent),
                                );
                                return null;
                            } catch (AgentException $e) {
                                Logger::logAgentError($agent->getId(), "MCP operation was not taken: {$e->getMessage()}");
                                return $e;
                            }
                        }
                        $agentFailure = null;
                        $parsedAgentSignalData = $signalData;
                        try {
                            $pageRouter = $this->getPageSignalRouter($agentId, $agent);
                        } catch (PageSignalRouterNotFoundException $missingRouter) {
                            $pageRouter = null;
                        }
                        // A page-declared name is its own answer; the agent merely serves that page
                        // and cannot know the name, so its handler is not asked (HIL-1541).
                        if (!$pageRouter?->ownsAgentSignal($name)) {
                            try {
                                $parsedAgentSignalData = Hilos::$sr?->createAgentSignalPayloadDTO($name, $signalData) ?? $signalData;
                                $ask = $parsedAgentSignalData->data;
                                if ($ask instanceof HandoverAskInterface) {
                                    // The receipt of an ask is where the write it asks for gets its author:
                                    // the handler runs where no connection is served, and the asker travels
                                    // in the frame (HIL-1001). Only the agent's handler - the page dispatch
                                    // below answers a client and writes on nobody's behalf.
                                    ExecutionContext::withOrigin(
                                        $ask->acceptKey,
                                        $ask->requestId,
                                        static fn () => $agent->onSignalAgent($parsedAgentSignalData, $sender, $name),
                                    );
                                } else {
                                    $agent->onSignalAgent($parsedAgentSignalData, $sender, $name);
                                }
                            } catch (InvalidAgentSignalPayloadException $e) {
                                Logger::logAgentError($agent->getId(), "Agent signal payload validation failed: {$e->getMessage()}");
                                $agentFailure = $e;
                            } catch (AgentException $e) {
                                Logger::logAgentError($agent->getId(), "Agent signal handler failed: {$e->getMessage()}");
                                $agentFailure = $e;
                            }
                        }
                        if ($pageRouter === null) {
                            // Ordinary frames retain their existing missing-router diagnostic at the worker unit.
                            if ($data->deliveryId === null) {
                                throw $missingRouter;
                            }
                            return $agentFailure;
                        }
                        try {
                            $pageFailure = $pageRouter->dispatchAgentSignal($parsedAgentSignalData, $sender, $name);
                            return $pageFailure ?? $agentFailure;
                        } catch (ValidationException $e) {
                            Logger::logAgentError($agent->getId(), "Page signal validation failed: {$e->getMessage()}");
                            return $e;
                        } catch (AgentException $e) {
                            Logger::logAgentError($agent->getId(), "Page signal handler failed: {$e->getMessage()}");
                            return $e;
                        }
                    };
                    $failure = $signalData->receiptId !== null
                        ? JournalReceiptScope::join($signalData->receiptId, $agent->getId(), $dispatch)
                        : $dispatch();
                    return $failure === null ? null : DeliveryRefusalReason::HandlerFailed;
                }
                Logger::error("onSignalAgent - invalid signal data type: " . get_class($signalData));
                return DeliveryRefusalReason::HandlerFailed;

            case SignalTypeConstants::DB_SYNC_CREATED:
                if ($signalData instanceof DbSyncCreatedSignalData) {
                    $agent->onSignalDbSyncCreated($signalData, $source, $name);
                } else {
                    Logger::error("onSignalDbSyncCreated - invalid signal data type: " . get_class($signalData));
                }
                break;

            case SignalTypeConstants::DB_SYNC_UPDATED:
                if ($signalData instanceof DbSyncUpdatedSignalData) {
                    $agent->onSignalDbSyncUpdated($signalData, $source, $name);
                } else {
                    Logger::error("onSignalDbSyncUpdated - invalid signal data type: " . get_class($signalData));
                }
                break;

            case SignalTypeConstants::DB_SYNC_DELETED:
                if ($signalData instanceof DbSyncDeletedSignalData) {
                    $agent->onSignalDbSyncDeleted($signalData, $source, $name);
                } else {
                    Logger::error("onSignalDbSyncDeleted - invalid signal data type: " . get_class($signalData));
                }
                break;

            case SignalTypeConstants::RT_SYNC_CREATED:
                if ($signalData instanceof RtSyncCreatedSignalData) {
                    $agent->onSignalRtSyncCreated($signalData, $source, $name);
                } else {
                    Logger::error("onSignalRtSyncCreated - invalid signal data type: " . get_class($signalData));
                }
                break;

            case SignalTypeConstants::RT_SYNC_UPDATED:
                if ($signalData instanceof RtSyncUpdatedSignalData) {
                    $agent->onSignalRtSyncUpdated($signalData, $source, $name);
                } else {
                    Logger::error("onSignalRtSyncUpdated - invalid signal data type: " . get_class($signalData));
                }
                break;

            case SignalTypeConstants::RT_SYNC_DELETED:
                if ($signalData instanceof RtSyncDeletedSignalData) {
                    $agent->onSignalRtSyncDeleted($signalData, $source, $name);
                } else {
                    Logger::error("onSignalRtSyncDeleted - invalid signal data type: " . get_class($signalData));
                }
                break;

            default:
                // Unknown signal type - ignore
                break;
        }
        return null;
    }

    /**
     * @param AgentInterface $agent Exact owner instance that received the subscription
     * @param DaemonAgentMessageDTO $frame Request resolved at the socket master
     * @throws InvalidArgumentException When the response or update cannot be named
     * @throws HilosException When an admitted operation cannot be addressed
     */
    private function handleGroupSubscription(AgentInterface $agent, DaemonAgentMessageDTO $frame): void
    {
        $signal = $frame->signal;
        $data = $signal->data;
        $generation = $signal->meta[SignalDTO::GROUP_MEMBERSHIP_GENERATION] ?? null;
        if ((!$data instanceof WebSocketGroupSubscribeSignalDTO && !$data instanceof WebSocketGroupUnsubscribeSignalDTO
                && !$data instanceof WebSocketGroupUpdateSubscriptionSignalDTO) || !is_int($generation)) {
            return;
        }
        $name = $signal->signalName->getName();
        $source = $signal->signalSource->getSource();
        $ipc = $this->daemonClient;
        if ($ipc?->isConnected() !== true || $this->agentManager->getAgent($frame->agentId) !== $agent) {
            return;
        }
        $localGeneration = GroupMembership::generation($data->acceptKey);
        if ($localGeneration === null || $localGeneration < $generation) {
            $slot = ++$this->lastDeferredGroupSlot;
            $this->deferredGroupAdmissions[$data->acceptKey][$slot] = [$ipc, $agent, $frame];
            ($this->deferredGroupSlots[$data->acceptKey] ??= new SignalHoldIndex())->add($slot);
            $id = self::browserGroupSubscribeId($frame);
            if ($id !== null) {
                $this->deferredGroupSubscribes[$id] = $slot;
            }
            return;
        }
        $current = fn (): bool => $this->daemonClient === $ipc && $ipc->isConnected()
            && $this->agentManager->getAgent($frame->agentId) === $agent
            && GroupMembership::generation($data->acceptKey) === $generation;
        if (!$current()) {
            return;
        }

        $resolved = $signal->meta[SignalDTO::RESOLVED_GROUP] ?? null;
        $operationId = $signal->meta[SignalDTO::GROUP_OPERATION_ID] ?? null;
        if (!$data instanceof WebSocketGroupSubscribeSignalDTO && (!is_string($operationId) || $operationId === '')) {
            return;
        }
        if ($data instanceof WebSocketGroupUnsubscribeSignalDTO) {
            $agent->onSignalGroupUnsubscribe($data, $source, is_string($resolved) ? $resolved : $name);
            return;
        }
        if (!$agent instanceof PageAgentInterface) {
            return;
        }
        $dispatcher = new GroupSubscriptionDispatcher($agent);
        if ($data instanceof WebSocketGroupSubscribeSignalDTO) {
            $groupJoinAttemptId = $signal->meta[SignalDTO::GROUP_JOIN_ATTEMPT_ID] ?? null;
            $dispatcher->dispatchSubscribe(
                $data, $data->group ?? $name, $generation, $current, static fn () => $agent->onSignalGroupSubscribe($data, $source, $name),
                is_string($groupJoinAttemptId) ? $groupJoinAttemptId : null,
            );
            return;
        }

        $agent->onSignalGroupUpdateSubscription($data, $source, is_string($resolved) ? $resolved : $name);
        $group = $dispatcher->dispatchUpdateSubscription(
            $data, $data->group ?? $name, is_string($resolved) ? $resolved : null, $generation, is_string($operationId) ? $operationId : null,
        );
        if ($group !== null && is_string($operationId)) {
            GroupMembership::request(
                $data->acceptKey, $agent->getAgentSignalSource(),
                new ConnectionsGroupOperation(ConnectionsOrderKind::UpdateGroup, $generation, $group, $data->params, groupOperationId: $operationId),
                current: $current,
            );
        }
    }

    /** @param DaemonGroupAdmissionCanceledDTO $fact Cancellation on our original daemon link */
    private function cancelBrowserGroupAdmission(DaemonGroupAdmissionCanceledDTO $fact): void
    {
        $held = $this->heldGroupSubscribes[$fact->groupJoinAttemptId] ?? null;
        if ($held !== null && self::matchesCanceledGroupAdmission($held, $fact)) {
            $this->canceledHeldSubscribes ??= new WeakMap();
            $this->canceledHeldSubscribes[$held] = true;
        }
        $slot = $this->deferredGroupSubscribes[$fact->groupJoinAttemptId] ?? null;
        if ($slot !== null) {
            [$ipc, , $frame] = $this->deferredGroupAdmissions[$fact->acceptKey][$slot] ?? [null, null, null];
            if ($frame !== null && $this->daemonClient === $ipc && self::matchesCanceledGroupAdmission($frame, $fact)) {
                $this->forgetDeferredGroupAdmission($fact->acceptKey, $slot);
            }
        }
        $release = $this->daemonClient?->cancelBrowserGroupAdmission($fact);
        if ($release !== null) {
            ($this->groupReplyRetirements ??= new SplQueue())->enqueue(new RtWorkDriver($release));
        }
    }

    /**
     * @param RtWorkBudget $budget Ordinary share for detached reply envelopes
     * @throws Throwable When a queued release violates the RT work protocol
     */
    private function advanceGroupReplyRetirements(RtWorkBudget $budget): void
    {
        while ($this->groupReplyRetirements?->isEmpty() === false) {
            $work = $this->groupReplyRetirements->bottom();
            try {
                $work->advance($budget);
            } catch (Throwable $failure) {
                $this->groupReplyRetirements->dequeue();
                throw $failure;
            }
            if (!$work->isFinished() || $budget->take() === null) {
                return;
            }
            $this->groupReplyRetirements->dequeue();
        }
    }

    /**
     * @param WorkerDTO $frame Frame taken from the daemon link
     * @return ?string Exact attempt id of a browser subscribe
     */
    private static function browserGroupSubscribeId(WorkerDTO $frame): ?string
    {
        if (!$frame instanceof DaemonAgentMessageDTO || !$frame->signal->data instanceof WebSocketGroupSubscribeSignalDTO) {
            return null;
        }
        $id = $frame->signal->meta[SignalDTO::GROUP_JOIN_ATTEMPT_ID] ?? null;
        return is_string($id) ? $id : null;
    }

    /**
     * @param DaemonAgentMessageDTO $frame Original subscribe on this IPC
     * @param DaemonGroupAdmissionCanceledDTO $fact Withdrawal of one admission
     * @return bool Whether both frames name the same browser attempt
     */
    private static function matchesCanceledGroupAdmission(DaemonAgentMessageDTO $frame, DaemonGroupAdmissionCanceledDTO $fact): bool
    {
        $signal = $frame->signal;
        return $signal->data instanceof WebSocketGroupSubscribeSignalDTO && $signal->data->acceptKey === $fact->acceptKey
            && self::browserGroupSubscribeId($frame) === $fact->groupJoinAttemptId
            && ($signal->meta[SignalDTO::GROUP_MEMBERSHIP_GENERATION] ?? null) === $fact->membershipGeneration;
    }

    /**
     * @param string $acceptKey Original connection
     * @param int $slot Exact deferred position
     */
    private function forgetDeferredGroupAdmission(string $acceptKey, int $slot): void
    {
        $id = self::browserGroupSubscribeId($this->deferredGroupAdmissions[$acceptKey][$slot][2]);
        unset($this->deferredGroupAdmissions[$acceptKey][$slot]);
        $this->deferredGroupSlots[$acceptKey]->remove($slot);
        if ($id !== null && ($this->deferredGroupSubscribes[$id] ?? null) === $slot) {
            unset($this->deferredGroupSubscribes[$id]);
        }
        if ($this->deferredGroupAdmissions[$acceptKey] === []) {
            unset($this->deferredGroupAdmissions[$acceptKey], $this->deferredGroupSlots[$acceptKey]);
        }
    }

    /**
     * @param string $acceptKey Connection named by the RT fact
     * @param bool $deleted Whether the fact retires the original connection
     * @param ?int $throughGeneration Generation covered by a final deletion carrying its previous row
     */
    private function wakeGroupAdmissions(string $acceptKey, bool $deleted, ?int $throughGeneration = null): void
    {
        $generation = $deleted ? ($throughGeneration ?? PHP_INT_MAX) : GroupMembership::generation($acceptKey);
        if ($generation !== null) {
            foreach ($this->reconcileDeferredGroupAdmissions($acceptKey, $generation, $deleted, static fn (): bool => true) as $_) {
            }
        }
    }

    /**
     * @param string $acceptKey Connection named by the publication
     * @param int $generation Generation installed or swept
     * @param bool $deleted Whether this is the final sweep of the previous row
     * @param Closure(): bool $isCurrent Authority of the publication on this IPC
     * @return Generator<int, RtWork, int, void> One deferred visit or admission effect per step
     */
    private function reconcileDeferredGroupAdmissions(string $acceptKey, int $generation, bool $deleted, Closure $isCurrent): Generator
    {
        foreach (($this->deferredGroupSlots[$acceptKey] ?? null)?->candidates() ?? [] as $slot) {
            yield new RtWork();
            if (!$isCurrent()) {
                return;
            }
            [$ipc, $agent, $frame] = $this->deferredGroupAdmissions[$acceptKey][$slot] ?? [null, null, null];
            if ($frame === null) {
                continue;
            }
            $requested = $frame->signal->meta[SignalDTO::GROUP_MEMBERSHIP_GENERATION];
            if ($requested > $generation) {
                continue;
            }
            yield new RtWork();
            if (!$isCurrent()) {
                return;
            }
            if (($this->deferredGroupAdmissions[$acceptKey][$slot][2] ?? null) !== $frame) {
                continue;
            }
            if (!$deleted && $requested === $generation) {
                $installed = GroupMembership::generation($acceptKey);
                if ($installed === null || $installed < $generation) {
                    continue;
                }
            }
            $this->forgetDeferredGroupAdmission($acceptKey, $slot);
            if (!$deleted && $requested === $generation && $this->daemonClient === $ipc && $ipc->isConnected()
                && $this->agentManager->getAgent($frame->agentId) === $agent) {
                ExecutionContext::run(
                    new ExecutionFrame($frame->agentId, $acceptKey), fn () => $this->handleGroupSubscription($agent, $frame),
                );
            }
        }
    }

    /**
     * @param GroupOperationDispatch $dispatch Pending operation following its producer's earlier writes
     * @throws InvalidFormatException When the admitted operation cannot be encoded
     * @throws RandomException When its IPC id cannot be minted
     */
    private function dispatchGroupOperation(GroupOperationDispatch $dispatch): void
    {
        $source = $dispatch->signalSource;
        $agentId = $this->agentManager->buildAgentId($source->getType(), $source->getIndex());
        $agent = $agentId === null ? null : $this->agentManager->getAgent($agentId);
        $current = fn (): bool => !$this->cleaningUp
            && ($agentId === null || ($agent !== null && $this->agentManager->getAgent($agentId) === $agent))
            && ($dispatch->current === null || ($dispatch->current)());
        $complete = function (?ConnectionOrderResult $result, ?string $groupOperationId) use ($dispatch, $agentId): void {
            try {
                if ($dispatch->complete !== null) {
                    ExecutionContext::run(
                        new ExecutionFrame($agentId, $dispatch->acceptKey), static fn () => ($dispatch->complete)($result, $groupOperationId),
                    );
                }
            } finally {
                foreach ($dispatch->socketReplies?->takeReplies() ?? [] as $reply) {
                    ($this->releasedGroupSocketReplies ??= new SplQueue())->enqueue($reply);
                }
            }
        };
        $replies = $dispatch->socketReplies;
        try {
            $requestId = $this->requestSocketGroupOperation(
                $dispatch->acceptKey, $dispatch->operation, $current,
                static fn (GroupOperationResultDTO $result) => $complete($result->groupResult, $result->groupOperationId),
                $replies === null ? null : $replies->retireInPortions(...),
                $agent,
            );
        } catch (InvalidFormatException | RandomException $failure) {
            $replies?->retire();
            throw $failure;
        }
        if ($requestId === null) {
            if ($current()) {
                $complete(null, null);
            } else {
                $replies?->retire();
            }
        }
    }

    /**
     * Hook called before a WebSocket action reaches agent and page handlers.
     *
     * @param string $action Action name
     * @param WebSocketActionSignalDTO $signalData Action signal (acceptKey, payload)
     */
    protected function onActionHandled(string $action, WebSocketActionSignalDTO $signalData): void
    {
    }

    /**
     * Hook called before a cron signal reaches agent and page handlers.
     *
     * @param string $cron Cron job name
     * @param CronSignalDTO $signalData Cron signal payload
     */
    protected function onCronHandled(string $cron, CronSignalDTO $signalData): void
    {
    }

    /**
     * Hook called before a binary frame signal reaches agent and page handlers.
     *
     * @param WebSocketFrameBinarySignalDTO $signalData Binary frame payload
     * @param string $source Signal source identifier
     * @param string $name Signal name
     */
    protected function onFrameBinaryHandled(WebSocketFrameBinarySignalDTO $signalData, string $source, string $name): void
    {
    }

    /**
     * Hook called before an agent-to-agent signal reaches agent and page handlers.
     *
     * @param string $name Signal name
     * @param AgentSignalData $signalData Wrapped agent signal payload
     */
    protected function onAgentSignalHandled(string $name, AgentSignalData $signalData): void
    {
    }

    /**
     * Creates the page router for an agent that supports page routing.
     *
     * @param AgentInterface $agent Agent to create router for
     * @return PageSignalRouter Page router instance
     * @throws PageSignalRouterNotFoundException When the agent does not support page routing
     */
    protected function createPageSignalRouter(AgentInterface $agent): PageSignalRouter
    {
        throw new PageSignalRouterNotFoundException($agent::class);
    }

    /**
     * Builds a deterministic signature for comparing route parameter sets.
     *
     * Two arrays with the same keys and values compare equal after sorting.
     *
     * @param array<string, mixed> $params Route parameters, from a page subscribe DTO or from the registry record
     * @return string Serialized representation after sorting keys
     */
    private function pageParamsSignature(array $params): string
    {
        ksort($params);

        return serialize($params);
    }

    /**
     * Dispatches a synthetic unsubscribe before a replacement page subscribe.
     *
     * This matches SPA navigation where the client sends the next page subscribe
     * without an explicit unsubscribe for the previous page. No-op when there is
     * no prior subscription or when page id and params are unchanged.
     *
     * The previous subscription comes from the subscription registry ({@see SignalRouter::pageSubscription()}),
     * which is also where this worker put it. A process with no registry mounted reads null
     * and returns, exactly as it did when it had no record of its own (HIL-689).
     *
     * @param string $agentId Agent instance id in this worker process
     * @param AgentInterface $agent Agent receiving the signal
     * @param WebSocketPageSubscribeSignalDTO $dto Incoming subscribe payload
     * @param string $name Signal name used as page id when the DTO page is empty
     * @param string $source Signal source identifier
     * @throws HilosException Whatever the applied write emptying a dropped collection raises
     */
    private function dispatchPreviousPageUnsubscribeIfReplaced(
        string $agentId,
        AgentInterface $agent,
        WebSocketPageSubscribeSignalDTO $dto,
        string $name,
        string $source,
    ): void {
        $acceptKey = $dto->acceptKey;
        if ($acceptKey === '') {
            return;
        }

        $prev = Hilos::$sr?->pageSubscription($acceptKey);
        if ($prev === null) {
            return;
        }

        $samePage = $prev->page === ($dto->page ?? $name);
        $sameParams = $this->pageParamsSignature($prev->params) === $this->pageParamsSignature($dto->params);
        if ($samePage && $sameParams) {
            return;
        }

        try {
            $router = $this->getPageSignalRouter($agentId, $agent);
            $unsubDto = new WebSocketPageUnsubscribeSignalDTO(acceptKey: $acceptKey);
            $router->dispatchPageUnsubscribe($unsubDto, $source, $prev->page);
            Hilos::$sr?->unsubscribeFromPage($prev->page, $unsubDto);
            // The page that leaves takes its interest with it, exactly as an explicit
            // unsubscribe does: this connection is one consumer, and what it reads is what the
            // page it is on reads. Nothing here is torn down when the page is unchanged - the
            // early return above already left - so a reconnect onto the same page keeps the
            // copies it had rather than paying for them again.
            $this->releaseSourceInterest(SourceConsumer::page($acceptKey));
        } catch (PageSignalRouterNotFoundException $e) {
            Logger::error(
                'WorkerManager: cannot dispatch synthetic page_unsubscribe before new subscribe (no page router): '
                . "agentId={$agentId} acceptKey={$acceptKey} previousPage={$prev->page}, {$e->getMessage()}",
            );
        }
    }

    /**
     * Records the current page id and params after page subscribe dispatch.
     *
     * Writes the one subscription registry there is ({@see SignalRouter::pageSubscription()}),
     * which is also what {@see self::dispatchPreviousPageUnsubscribeIfReplaced()} reads on
     * subsequent subscribe signals. The worker kept a private copy of the same value until
     * HIL-689: one quantity, born and buried at the same points, and a second holder of it
     * only made the page router reach for somebody else's private field.
     *
     * The write is unconditional, unlike the update's: a refused subscribe stays alive and
     * gets promoted into the real page the moment its guard starts passing, so the params
     * it was refused on are exactly the ones the next fan-out has to be judged by.
     * Registration preserves any page or window debt set by the answer just dispatched,
     * and the DB row that answer bound. subscribeToPage() does not drop either.
     *
     * The agent that served the subscribe is written beside it - until HIL-1236 only the
     * master wrote it, into its own registry - because a page re-sent after a failed delivery
     * is answered by that agent's page ({@see self::resendPage()}).
     *
     * @param WebSocketPageSubscribeSignalDTO $dto Subscribe payload
     * @param string $name Signal name used as page id when the DTO page is empty
     * @param AgentInterface $agent Agent that served the subscribe
     * @param ?PageHandoffIdentity $admittedIdentity Identity confirmed by the completed worker admission
     */
    private function rememberPageSubscriptionAfterSubscribe(
        WebSocketPageSubscribeSignalDTO $dto, string $name, AgentInterface $agent, ?PageHandoffIdentity $admittedIdentity,
    ): void {
        $acceptKey = $dto->acceptKey;
        if ($acceptKey === '') {
            return;
        }

        $router = Hilos::$sr;
        $router?->subscribeToPage($dto->page ?? $name, $dto);
        $router?->bindPageAgent($acceptKey, $dto->page ?? $name, $agent->getType(), $agent->getIndex());
        $subscription = $router?->pageSubscription($acceptKey);
        if ($subscription !== null) {
            $subscription->admittedIdentity = $admittedIdentity;
        }
    }

    /**
     * @param string $agentId Agent that owned the original mirror
     * @param WebSocketPageUnsubscribeSignalDTO $data Addressed release
     * @param string $source Signal source
     * @param string $page Page held by the original mirror
     * @param ?string $deliveryId Original opening token for an exact release
     * @param bool $runHooks Whether the original instance may still run its unsubscribe hooks
     * @throws LogicException When ending source interest reads an unconfigured DB collection
     * @throws DatabaseException When ending source interest cannot re-read a DB collection
     */
    private function releasePageHandoffMirror(
        string $agentId,
        WebSocketPageUnsubscribeSignalDTO $data,
        string $source,
        string $page,
        ?string $deliveryId,
        bool $runHooks = true,
    ): void {
        $acceptKey = $data->acceptKey;
        $consumer = SourceConsumer::page($acceptKey);
        $waiting = $this->pageHandoffWaits[$acceptKey] ?? null;
        if ($deliveryId !== null && $waiting?->agentId === $agentId && $waiting->signal->data instanceof WebSocketPageSubscribeSignalDTO
            && $waiting->signal->data->page === $page && $waiting->signal->data->deliveryId === $deliveryId) {
            $this->forgetPageHandoff($acceptKey);
        }
        $router = Hilos::$sr;
        $subscription = $router?->pageSubscription($acceptKey);
        $heldId = $deliveryId === null ? $subscription?->deliveryId : ($subscription?->deliveryId ?? $subscription?->socketDeliveryId);
        if ($subscription?->page !== $page || $heldId !== $deliveryId
            || $this->agentManager->buildAgentId($subscription->agentType, $subscription->agentIndex) !== $agentId) {
            return;
        }

        $original = new PageSubscriptionContext($router, $acceptKey, $subscription);
        $agent = $runHooks && !$subscription->retainedForRestart ? $this->agentManager->getAgent($agentId) : null;
        try {
            if ($agent !== null) {
                ExecutionContext::run(new ExecutionFrame(agentId: $agentId, acceptKey: $acceptKey),
                    function () use ($original, $agent, $agentId, $data, $source, $page): void {
                        try {
                            $agent->onSignalPageUnsubscribe($data, $source, $page);
                        } finally {
                            if ($original->isCurrent()) {
                                $this->getPageSignalRouter($agentId, $agent)->dispatchPageUnsubscribe($data, $source, $page);
                            }
                        }
                    });
            }
        } catch (Throwable $failure) {
            Logger::error("Page handoff release on {$agentId} failed with " . $failure::class);
        } finally {
            if ($original->isCurrent()) {
                $router->unsubscribeFromPage($page, $data);
                $this->agentIdleTracker->dropSubscriber($agentId, $acceptKey, microtime(true));
                if (!isset($this->parkedFrames[$consumer]) || ($this->parkedSources[$consumer] ?? null) === []) {
                    $this->releaseSourceInterest($consumer);
                }
            }
        }
    }

    /**
     * @param DaemonAgentMessageDTO $frame Original handoff headed for this worker
     * @param WebSocketPageSubscribeSignalDTO $request One authenticated delivery attempt
     * @param AgentInterface $agent Exact local instance that owns the attempt
     * @return ?DaemonAgentMessageDTO Exact frame held here, or null when superseded
     * @throws LogicException When ending source interest reads an unconfigured DB collection
     * @throws DatabaseException When ending source interest cannot re-read a DB collection
     */
    private function rememberPageHandoff(
        DaemonAgentMessageDTO $frame, WebSocketPageSubscribeSignalDTO $request, AgentInterface $agent,
    ): ?DaemonAgentMessageDTO {
        $acceptKey = $request->acceptKey;
        $held = $this->pageHandoffWaits[$acceptKey] ?? null;
        $waiting = $held?->signal->data;
        $identity = PageHandoffIdentity::fromMeta($frame->signal->meta);
        if ($waiting instanceof WebSocketPageSubscribeSignalDTO) {
            if ($waiting == $request && $held->agentId === $frame->agentId
                && ($this->pageHandoffWaitsByAgent[$frame->agentId][$acceptKey] ?? null) === $agent
                && $identity == PageHandoffIdentity::fromMeta($held->signal->meta)) {
                return $held;
            }
            if ($waiting->deliveryId !== null && ($request->deliveryId === null
                || !PageHandoffIdentity::follows($acceptKey, $request->deliveryId, $waiting->deliveryId))) {
                return null;
            }
        }
        $reads = $this->pageSourceReads($request->page ?? $frame->signal->signalName->getName());
        $reads[SourceChange::KIND_RT][] = $identity->collectionKey;
        $consumer = SourceConsumer::pageHandoff($request->deliveryId ?? $acceptKey);
        // Take the new interest before dropping a predecessor's only copy.
        $this->raiseSourceInterest($consumer, $reads);
        if ($waiting instanceof WebSocketPageSubscribeSignalDTO
            && $consumer !== SourceConsumer::pageHandoff($waiting->deliveryId ?? $acceptKey)) {
            $this->forgetPageHandoff($acceptKey);
        } elseif ($held !== null && $held->agentId !== $frame->agentId) {
            $this->forgetPageHandoffAgentIndex($held->agentId, $acceptKey);
        }
        unset($this->readyPageHandoffs[$acceptKey], $this->pageHandoffChallenges[$acceptKey]);
        $this->pageHandoffWaits[$acceptKey] = $frame;
        $this->pageHandoffWaitsByAgent[$frame->agentId][$acceptKey] = $agent;
        $this->pageHandoffSince[$acceptKey] = microtime(true);
        $this->readyPageHandoffs[$acceptKey] = $frame;

        return $frame;
    }

    /**
     * @param DaemonAgentMessageDTO $frame Placement and RT-ready handoff
     * @param WebSocketPageSubscribeSignalDTO $request Exact attempt to check at the socket
     * @throws InvalidArgumentException When the proof signal cannot be named
     * @throws RandomException When the worker cannot mint a handoff challenge
     */
    private function requestPageHandoffProof(DaemonAgentMessageDTO $frame, WebSocketPageSubscribeSignalDTO $request): void
    {
        if (isset($this->pageHandoffChallenges[$request->acceptKey])) {
            return;
        }
        $challenge = RandomHelper::secureHex(PageHandoffIdentity::CHALLENGE_BYTES);
        $this->pageHandoffChallenges[$request->acceptKey] = $challenge;
        $this->queuePageHandoffProbe($frame, $request, $challenge);
    }

    /**
     * Uses the same authenticated route for a proof and for the concrete worker's terminal expiry.
     *
     * @param DaemonAgentMessageDTO $frame The original handoff addressed to this worker
     * @param WebSocketPageSubscribeSignalDTO $request Exact socket request
     * @param ?string $challenge Fresh challenge for a grant, or null to report expiry
     * @throws InvalidArgumentException When the proof signal cannot be named
     */
    private function queuePageHandoffProbe(
        DaemonAgentMessageDTO $frame, WebSocketPageSubscribeSignalDTO $request, ?string $challenge,
    ): void {
        $agent = AgentId::fromId($frame->agentId);
        Hilos::$sr->queueSignalEnvelope(new SignalDTO(
            new SignalSource(SignalSource::AGENT, $agent->type, $agent->index),
            new SignalType(SignalTypeConstants::WS_USER),
            new SignalName(SignalTypeConstants::PAGE_ACCESS_REASSESS),
            new WebSocketSignalData($request, targetAcceptKey: $request->acceptKey),
            [
                ...$frame->signal->meta,
                PageHandoffIdentity::META_PROOF => PageHandoffIdentity::PROBE,
                ...($challenge !== null
                    ? [PageHandoffIdentity::META_CHALLENGE => $challenge]
                    : [PageHandoffIdentity::META_TERMINAL_REFUSAL => $request->deliveryId]),
            ],
        ));
    }

    /**
     * @param DaemonAgentMessageDTO $frame Proof addressed to this worker's agent
     * @param WebSocketPageSubscribeSignalDTO $request Attempt named by the proof
     * @param AgentInterface $agent Current instance on the addressed worker
     * @return ?DaemonAgentMessageDTO The exact original request admitted by the socket master
     * @throws InvalidArgumentException When the terminal handoff signal cannot be named
     * @throws LogicException When ending source interest reads an unconfigured DB collection
     * @throws DatabaseException When ending source interest cannot re-read a DB collection
     */
    private function acceptPageHandoffProof(
        DaemonAgentMessageDTO $frame, WebSocketPageSubscribeSignalDTO $request, AgentInterface $agent,
    ): ?DaemonAgentMessageDTO {
        $acceptKey = $request->acceptKey;
        $waiting = $this->pageHandoffWaits[$acceptKey] ?? null;
        $challenge = $this->pageHandoffChallenges[$acceptKey] ?? null;
        if (!PageHandoffIdentity::isReply($frame->signal, $request) || $waiting?->agentId !== $frame->agentId
            || ($this->pageHandoffWaitsByAgent[$frame->agentId][$acceptKey] ?? null) !== $agent
            || $waiting->signal->data != $request || $challenge === null
            || ($frame->signal->meta[PageHandoffIdentity::META_CHALLENGE] ?? null) !== $challenge
            || PageHandoffIdentity::fromMeta($waiting->signal->meta) != PageHandoffIdentity::fromMeta($frame->signal->meta)) {
            return null;
        }
        if (microtime(true) >= $this->pageHandoffSince[$acceptKey] + AgentConstants::START_DEADLINE_SECONDS) {
            $this->expirePageHandoff($acceptKey, $waiting);
            return null;
        }
        if ($frame->signal->meta[PageHandoffIdentity::META_PROOF] === PageHandoffIdentity::GRANTED) {
            return PageHandoffIdentity::workerOrder($waiting->signal->meta) == PageHandoffIdentity::workerOrder($frame->signal->meta)
                ? $waiting : null;
        }

        // Keep the original deadline so this attempt can report expiry. A refusal consumes
        // the challenge and prevents both an immediate retry and a delayed conflicting grant.
        $this->pageHandoffChallenges[$acceptKey] = false;

        return null;
    }

    /**
     * @param string $acceptKey Connection whose handoff is settled or superseded here
     * @throws LogicException When ending source interest reads an unconfigured DB collection
     * @throws DatabaseException When ending source interest cannot re-read a DB collection
     */
    private function forgetPageHandoff(string $acceptKey): void
    {
        $frame = $this->pageHandoffWaits[$acceptKey] ?? null;
        $request = $frame?->signal->data;
        if (!$request instanceof WebSocketPageSubscribeSignalDTO) {
            return;
        }
        unset(
            $this->pageHandoffWaits[$acceptKey], $this->pageHandoffSince[$acceptKey],
            $this->readyPageHandoffs[$acceptKey], $this->pageHandoffChallenges[$acceptKey],
        );
        $this->forgetPageHandoffAgentIndex($frame->agentId, $acceptKey);
        $this->releaseSourceInterest(SourceConsumer::pageHandoff($request->deliveryId ?? $acceptKey));
    }

    /**
     * @param string $agentId Agent that owned the previous wait
     * @param string $acceptKey Connection no longer waiting on that agent
     */
    private function forgetPageHandoffAgentIndex(string $agentId, string $acceptKey): void
    {
        unset($this->pageHandoffWaitsByAgent[$agentId][$acceptKey]);
        if ($this->pageHandoffWaitsByAgent[$agentId] === []) {
            unset($this->pageHandoffWaitsByAgent[$agentId]);
        }
    }

    /**
     * Runs page unsubscribe for the last tracked page on WebSocket disconnect.
     *
     * Invoked before the agent connection-close hook so page cleanup runs even
     * when the client closes the tab without sending a page unsubscribe signal.
     * Reads the page from the subscription registry and drops every subscription
     * this accept key held once the dispatch is done.
     *
     * @param string $agentId Agent instance id in this worker process
     * @param AgentInterface $agent Agent receiving the signal
     * @param WebSocketCloseSignalDTO $dto Close payload (acceptKey)
     * @param string $source Signal source identifier
     */
    private function dispatchPageUnsubscribeIfTrackedOnConnectionClose(
        string $agentId,
        AgentInterface $agent,
        WebSocketCloseSignalDTO $dto,
        string $source,
    ): void {
        $acceptKey = $dto->acceptKey;
        $prev = $acceptKey === '' ? null : Hilos::$sr?->pageSubscription($acceptKey);
        if ($prev === null) {
            return;
        }

        $prevPage = $prev->page;
        try {
            $router = $this->getPageSignalRouter($agentId, $agent);
            $unsubDto = new WebSocketPageUnsubscribeSignalDTO(acceptKey: $acceptKey);
            $router->dispatchPageUnsubscribe($unsubDto, $source, $prevPage);
        } catch (PageSignalRouterNotFoundException $e) {
            Logger::error(
                'WorkerManager: cannot dispatch page_unsubscribe on connection close (no page router): '
                . "agentId={$agentId} acceptKey={$acceptKey} page={$prevPage}, {$e->getMessage()}",
            );
        }

        Hilos::$sr?->unsubscribeFromAll($acceptKey);
    }

    /**
     * Returns the cached page router for an agent, creating it when needed.
     *
     * @param string $agentId Agent id
     * @param AgentInterface $agent Agent instance
     * @return PageSignalRouter Page router instance
     * @throws PageSignalRouterNotFoundException When the agent does not support page routing
     */
    private function getPageSignalRouter(string $agentId, AgentInterface $agent): PageSignalRouter
    {
        if (array_key_exists($agentId, $this->pageSignalRouters)) {
            return $this->pageSignalRouters[$agentId];
        }

        $this->pageSignalRouters[$agentId] = $this->createPageSignalRouter($agent);
        return $this->pageSignalRouters[$agentId];
    }

    /**
     * Sweeps everything one agent's page router is holding until something else happens.
     *
     * Four pools, one visit: actions that never got their throttle verdict, frames waiting to
     * learn who is behind their connection, mass operations being walked a handful of rows
     * at a time, and facet counts the test-only table lag is holding back (HIL-1020). The first
     * three are driven on the tick because they wait on an answer from another process, the
     * fourth because it waits on time, and this worker must keep serving every other connection
     * while they do.
     *
     * Only a router that already exists is asked. A router is built the first time its agent
     * routes something, so building one here - on every tick, for every agent - would stand
     * up a page factory for agents that route nothing at all, to sweep pools that cannot
     * have anything in them. The held counts live in the browser context rather than in the
     * router, because every count leaves through it; they are released under this agent because
     * this is the agent they were asked from.
     *
     * @param string $agentId Agent whose page router and held facet counts to sweep
     * @throws FramePopOrderException When a resumed frame leaves the execution stack imbalanced
     * @throws InvalidArgumentException When a released facet-counts signal cannot be named
     */
    private function releaseDeferredWork(string $agentId): void
    {
        $router = $this->pageSignalRouters[$agentId] ?? null;
        $router?->releaseExpiredDeferredActions();
        $router?->releasePendingFrames();
        $router?->advanceBulkRuns();
        Hilos::$browser?->releaseHeldFacetCounts($agentId);
    }

    /**
     * Notifies the daemon that a worker-local agent has started.
     *
     * @param string $agentId Agent id
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index, or null for singleton agents
     */
    private function notifyAgentStarted(string $agentId, string $agentType, ?string $agentIndex): void
    {
        if ($this->daemonClient === null || !$this->daemonClient->isConnected()) {
            return;
        }

        $message = [
            WorkerDTO::TYPE => WorkerConstants::MESSAGE_AGENT_STARTED,
            AgentConstants::FIELD_AGENT_ID => $agentId,
            AgentConstants::FIELD_AGENT_TYPE => $agentType,
        ];

        if ($agentIndex !== null) {
            $message[AgentConstants::FIELD_AGENT_INDEX] = $agentIndex;
        }

        $this->sendToDaemon($message);
    }

    /**
     * Notifies the daemon that a worker-local agent's start did not finish and left nothing behind.
     *
     * The counterpart of {@see notifyAgentStarted()}, sent in its place (HIL-629).
     *
     * @param string $agentId Agent id
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index, or null for singleton agents
     * @param string $reason Why the start did not finish, as the failure said it
     */
    private function notifyAgentStartFailed(string $agentId, string $agentType, ?string $agentIndex, string $reason): void
    {
        if ($this->daemonClient === null || !$this->daemonClient->isConnected()) {
            return;
        }

        $this->sendToDaemon(new WorkerAgentStartFailedDTO($agentId, $agentType, $agentIndex, $reason));
    }

    /**
     * Reports to the daemon what an agent of this worker claimed: the RT collections it owns,
     * and - through the interest report - everything the claims made this worker a reader of.
     *
     * The truth-source registry is worker-local, and the master is where cross-node replication
     * is decided, so what the agent registered in its own process has to be told rather than
     * read. An agent that registered no RT collection is left out of the OWNERSHIP map: it
     * answers "does this node own the collection", and an empty answer is the same as no entry.
     * The interest report is sent either way, for the reason spelled out below.
     *
     * @param string $agentId Agent whose registrations are being reported
     */
    private function notifyRtSourcesRegistered(string $agentId): void
    {
        if ($this->daemonClient === null || !$this->daemonClient->isConnected()) {
            return;
        }

        // A writer is a reader of what it writes, and needs no declaration of its own: the claim
        // already registered the interest, of whichever kind it was over, so what is left here is
        // telling the master about it. The claim does it rather than this line because an agent
        // that publishes its first row inside onStart() reads the collection before this line is
        // reached at all ({@see OwnershipDeclaration::claimRt()}).
        $collectionKeys = RtTruthSourceRegistry::collectionsOf($agentId);
        foreach ($collectionKeys as $collectionKey) {
            SourceInterestRegistry::register(
                SourceChange::KIND_RT,
                $collectionKey,
                SourceConsumer::agent($agentId),
            );
        }

        // Reported whatever was claimed, and that includes nothing (HIL-750). An agent claiming
        // only database collections adds no entry to the ownership map below, so this is the one
        // moment its interest in them can leave this worker - and without it the master would go
        // on addressing those frames past a worker that holds the rows.
        $this->notifySourceInterest();

        if ($collectionKeys === []) {
            return;
        }

        $this->sendToDaemon(new WorkerRtSourceRegisteredDTO(
            $agentId,
            $collectionKeys,
            RtTruthSourceRegistry::partialCollectionsOf($agentId),
            RtTruthSourceRegistry::keysByCollectionOf($agentId),
            RtTruthSourceRegistry::setKeyByCollectionOf($agentId),
        ));
    }

    /**
     * Takes up what one page reads on behalf of its connection.
     *
     * The page names its collections in topology and on its own class, and not by reading them,
     * so the interest can be raised before the page instance is touched - which is the only order
     * that works, since the reading is exactly what has to wait. The wait itself is not here: a
     * subscription whose state has not landed is parked by its caller and handled again once it
     * has, so this worker goes on serving every other connection meanwhile (HIL-1012).
     *
     * No verdict is returned or logged here. Whether the state made it in time is asked again,
     * of the state itself, where the subscription is judged
     * ({@see BrowserContext::assertSubscriptionAccess()}); a refusal decided here would have to
     * be carried to that same place to be turned into an answer the client understands.
     *
     * @param string $page Page being subscribed to
     * @param string $acceptKey Subscribing WebSocket accept key, which is the consumer
     * @param ?string $identitySource Connection collection the admitted handoff continues to read
     * @throws InvalidArgumentException When the staleness signal cannot be named
     */
    private function takeUpPageSources(string $page, string $acceptKey, ?string $identitySource = null): void
    {
        $reads = $this->pageSourceReads($page);
        if ($identitySource !== null) {
            $reads[SourceChange::KIND_RT][] = $identitySource;
        }
        $this->raiseSourceInterest(SourceConsumer::page($acceptKey), $reads);
        // And where this page stands on frozen replicas, which nothing else would ever tell it:
        // the frame that froze them went out before this subscription existed, and the next one
        // only comes when a link moves (HIL-711). A connection has one page, so the answer is
        // re-made on every subscription and the change of page needs no machinery of its own.
        $this->notifyStalenessToPage($acceptKey);
    }

    /**
     * @param string $page Page being subscribed to
     * @return array<string, list<string>> Collections it reads, keyed by the kind constants of {@see SourceChange}
     */
    private function pageSourceReads(string $page): array
    {
        return [
            SourceChange::KIND_RT => $this->pageReadsRt($page),
            SourceChange::KIND_DB => $this->pageReadsDb($page),
        ];
    }

    /**
     * Tells every page reading one RT collection where it now stands on frozen replicas.
     *
     * Called when the verdict about that collection has just moved, and it addresses pages
     * rather than broadcasting: the mark is about what a reader is being shown, and one burning
     * on a screen where everything is in order is one readers stop noticing (Design D7). Agents
     * and features reading the same collection are passed over here — they ask
     * {@see RtCollection::staleSince()} where they need it, and have no connection to address.
     *
     * @param string $collectionKey RT collection whose frozen rows have just changed
     * @throws InvalidArgumentException When the staleness signal cannot be named
     */
    private function notifyStalenessToPages(string $collectionKey): void
    {
        foreach (SourceInterestRegistry::consumersOf(SourceChange::KIND_RT, $collectionKey) as $consumerId) {
            $acceptKey = SourceConsumer::acceptKeyOf($consumerId);
            if ($acceptKey !== null) {
                $this->notifyStalenessToPage($acceptKey);
            }
        }
    }

    /**
     * Tells one page where it stands on frozen replicas, over everything it reads.
     *
     * The verdict is assembled over the WHOLE page and not over the collection that moved: a
     * page reading two collections stays affected while either one of them is frozen, so a
     * per-collection answer would clear the mark on the first thaw and leave the reader looking
     * at a screen that is still partly out of date.
     *
     * @param string $acceptKey Accept key of the connection to answer
     * @throws InvalidArgumentException When the staleness signal cannot be named
     */
    private function notifyStalenessToPage(string $acceptKey): void
    {
        $frozenSince = null;
        $collectionKeys = SourceInterestRegistry::collectionsOfConsumer(
            SourceConsumer::page($acceptKey),
            SourceChange::KIND_RT,
        );
        foreach ($collectionKeys as $collectionKey) {
            $since = RtStaleness::staleSince($collectionKey);
            if ($since !== null && ($frozenSince === null || $since < $frozenSince)) {
                $frozenSince = $since;
            }
        }

        Hilos::$sr?->queueSignal(
            signalSource: new SignalSource(SignalSource::WORKER),
            signalType: new SignalType(SignalTypeConstants::WS_USER),
            signalName: new SignalName(SignalTypeConstants::RT_STALENESS),
            signalData: new WebSocketSignalData(
                data: new RtStalenessSignalData(
                    stale: $frozenSince !== null,
                    since: $frozenSince === null
                        ? null
                        : (int)round($frozenSince * TimeConstants::MS_PER_SECOND),
                ),
                targetAcceptKey: $acceptKey,
            ),
        );
    }

    /**
     * Takes up an interest in RT collections on behalf of one consumer, and tells the daemon.
     *
     * The report is the whole of what this worker reads and not the collections named here: a
     * consumer joining a collection somebody else already reads changes nothing the master has
     * to know, and sending the list unconditionally is what keeps the two sides from having to
     * agree on which changes were worth a frame.
     *
     * Both kinds are taken up in one call and reported in one frame, because a consumer takes
     * them up in one breath: an agent starting reads runtime state and database rows together,
     * and two reports would put the master's map of this worker half a step behind itself.
     *
     * @param string $consumerId Consumer taking up the interest, named by {@see SourceConsumer}
     * @param array<string, list<string>> $collectionKeysByKind Collections it reads, keyed by
     *     the kind constants of {@see SourceChange}
     */
    private function raiseSourceInterest(string $consumerId, array $collectionKeysByKind): void
    {
        $raised = false;
        foreach ($collectionKeysByKind as $kind => $collectionKeys) {
            foreach ($collectionKeys as $collectionKey) {
                SourceInterestRegistry::register($kind, $collectionKey, $consumerId);
                $raised = true;
            }
        }

        if ($raised) {
            $this->notifySourceInterest();
        }
    }

    /**
     * Whether a consumer has to wait for its state rather than be answered now (HIL-1012).
     *
     * No when the state is here. No when this worker has no daemon link, because nothing would
     * ever deliver it - the answer then is the one a wait that ran out gives. And no for the
     * consumer whose held frames are being released: its wait is over whatever the state says.
     *
     * @param string $consumerId Consumer asking, named by {@see SourceConsumer}, or the link's own key
     * @param array<string, list<string>> $collectionKeysByKind Collections it cannot be answered
     *     without, keyed by the kind constants of {@see SourceChange}
     * @return bool True when its frame has to be parked
     */
    private function waitsForSources(string $consumerId, array $collectionKeysByKind): bool
    {
        return $this->daemonClient !== null
            && $consumerId !== $this->releasingParkedKey
            && !$this->sourcesReady($collectionKeysByKind);
    }

    /**
     * Opens a wait for a consumer's state, which the loop ends from {@see releaseParkedFrames()}.
     *
     * The wait replaced a blocking one that polled the daemon link inside the handler for up to its
     * whole deadline: every frame of the link was put by for that long and no agent of the worker
     * ticked, while the owner of the state could be stopped on purpose - a protected-mode freeze -
     * and never going to answer. What such a wait costs now is the waiting consumer alone.
     *
     * One wait covers both kinds and one deadline bounds it, because the consumer cannot be
     * answered without either: two waits in a row would give the same start two different
     * budgets and answer "how long may this take" twice.
     *
     * @param string $consumerId Consumer that waits, named by {@see SourceConsumer}, or the link's own key
     * @param array<string, list<string>> $collectionKeysByKind Collections it waits for, keyed by
     *     the kind constants of {@see SourceChange}
     */
    private function waitForSources(string $consumerId, array $collectionKeysByKind): void
    {
        $this->parkedSources[$consumerId] = $collectionKeysByKind;
        $this->parkedSince[$consumerId] = microtime(true);
        $this->parkedFrames[$consumerId] ??= [];
    }

    /**
     * Holds one frame behind the wait of the consumer it is addressed to.
     *
     * The whole frame is kept, not a closure over it, so a released frame walks the very same path
     * as one that never waited ({@see handleDaemonMessage()}).
     *
     * @param WorkerDTO $message Frame as it arrived
     * @param string $consumerId Waiting consumer the frame is addressed to
     */
    private function parkBehind(WorkerDTO $message, string $consumerId): void
    {
        if ($message instanceof AgentStartDTO) {
            // A parked start owes its own report. A stop for this agent ends that start's turn.
            foreach (array_reverse($this->parkedFrames[$consumerId] ?? []) as $earlier) {
                if ($earlier instanceof AgentStopDTO && $earlier->agentId === $message->agentId
                    && $earlier->pageMirrors !== AgentStopDTO::DISCARD_RESTART_MIRRORS) {
                    break;
                }
                if ($earlier instanceof AgentStartDTO && $earlier->agentId === $message->agentId) {
                    return;
                }
            }
        }
        $this->parkedFrames[$consumerId][] = $message;
    }

    /**
     * Names the waiting consumer a frame has to stand behind, if any.
     *
     * Initial worker sources come first: starting an owner before that snapshot arrives would
     * let the snapshot overwrite the index its start hook just built. After that wait a frame
     * has at most two consumers: the agent it is addressed to, and the connection behind
     * it when its signal carries one. Either is enough to hold it. A connection's close can
     * drop its page wait ({@see dropParkedFrames()}). An exact unsubscribe skips all source
     * waits so it can remove its own subscribe from the queue.
     *
     * @param WorkerDTO $data Frame that just arrived
     * @return ?string Consumer it waits behind, or null when it is handled now
     */
    private function parkedKeyOf(WorkerDTO $data): ?string
    {
        if ($this->parkedSources === []) {
            return null;
        }
        if ($data instanceof DaemonAgentMessageDTO && $data->signal->signalType->getType() === SignalTypeConstants::PAGE_UNSUBSCRIBE
            && isset($data->signal->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID])) {
            return null;
        }

        $agentId = self::agentIdOf($data);
        if ($agentId !== null && isset($this->parkedSources[self::PARKED_LINK_KEY])) {
            return self::PARKED_LINK_KEY;
        }
        if ($agentId !== null && isset($this->parkedSources[SourceConsumer::agent($agentId)])) {
            return SourceConsumer::agent($agentId);
        }

        if (
            !$data instanceof DaemonAgentMessageDTO
            || !$data->signal->data instanceof WebSocketAcceptKeySignalDTO
            || $data->signal->signalType->getType() === SignalTypeConstants::CONNECTION_CLOSE
        ) {
            return null;
        }

        // The interface lets a signal carry no connection at all - an agent's own signal such as
        // the OAuth handoff does not - and such a signal has no page to wait behind (HIL-998: it
        // used to die here with a TypeError on a worker whose sources were still arriving)
        $acceptKey = $data->signal->data->getAcceptKey();
        if ($acceptKey === null) {
            return null;
        }

        $pageConsumer = SourceConsumer::page($acceptKey);

        return isset($this->parkedSources[$pageConsumer]) ? $pageConsumer : null;
    }

    /**
     * Names the agent a daemon frame is addressed to - its start, its stop, a signal to it, the answer to its
     * protected-mode entry, the verdict on its re-hydrate announcement - the one consumer of the frame within
     * this worker ({@see self::parkedKeyOf()}).
     *
     * @param WorkerDTO $data Daemon frame
     * @return ?string Id of the agent, or null when the frame names none
     */
    private static function agentIdOf(WorkerDTO $data): ?string
    {
        if ($data instanceof AgentStartDTO || $data instanceof AgentStopDTO || $data instanceof DaemonAgentMessageDTO
            || $data instanceof DaemonAgentSignalOutcomeDTO
            || $data instanceof ProtectedModeRequestOutcomeDTO || $data instanceof VisitClaimOutcomeDTO
            || $data instanceof DbReHydrateCompleteDTO) {
            return $data->agentId;
        }

        return null;
    }

    /**
     * @param string $collectionKey RT source that applied or recovered its copy
     * @param string $acceptKey Row that may now satisfy the waiting handoff
     * @param bool $deleted Whether the applied fact removed this connection row
     * @param bool $copyRemoved Whether a snapshot removed a local copy
     * @param ?int $throughGeneration Generation retired by a final delete carrying its previous row
     * @throws InvalidArgumentException When the terminal handoff signal cannot be named
     * @throws LogicException When ending source interest reads an unconfigured DB collection
     * @throws DatabaseException When ending source interest cannot re-read a DB collection
     */
    private function wakePageHandoff(
        string $collectionKey, string $acceptKey, bool $deleted = false, bool $copyRemoved = false, ?int $throughGeneration = null,
    ): void {
        if ($collectionKey === Hilos::$rt?->connectionsRegistry()?->getCollectionName()) {
            if ($copyRemoved) {
                $this->daemonClient?->cancelConnectionGroupAttempts($acceptKey, withRepliesOnly: true);
            } else {
                if ($throughGeneration !== null) {
                    $this->daemonClient?->cancelConnectionGroupAttempts($acceptKey, $throughGeneration);
                } else {
                    $this->retireGroupAttemptsOnRtFact($acceptKey, $deleted);
                }
                $this->wakeGroupAdmissions($acceptKey, $deleted, $throughGeneration);
            }
        }
        $this->settleAdmittedPageMirrorOnRtFact($collectionKey, $acceptKey, $deleted);
        $this->wakePendingPageHandoff($collectionKey, $acceptKey, $deleted);
    }

    /**
     * @param string $collectionKey RT source that applied or recovered its copy
     * @param string $acceptKey Row that may now satisfy the waiting handoff
     * @param bool $deleted Whether the applied fact removed this connection
     * @throws InvalidArgumentException When the terminal handoff signal cannot be named
     * @throws LogicException When ending source interest reads an unconfigured DB collection
     * @throws DatabaseException When ending source interest cannot re-read a DB collection
     */
    private function wakePendingPageHandoff(string $collectionKey, string $acceptKey, bool $deleted): void
    {
        $frame = $this->pageHandoffWaits[$acceptKey] ?? null;
        if ($frame === null || ($frame->signal->meta[PageHandoffIdentity::META_COLLECTION] ?? null) !== $collectionKey) {
            return;
        }
        if ($deleted && Hilos::$rt?->connectionsSource()?->get($acceptKey) === null) {
            $this->expirePageHandoff($acceptKey, $frame);
            return;
        }
        if (PageHandoffIdentity::fromMeta($frame->signal->meta) == PageHandoffIdentity::current($acceptKey)) {
            $this->readyPageHandoffs[$acceptKey] = $frame;
        }
    }

    /**
     * @param string $acceptKey Connection whose grant already took up page sources
     * @param DaemonAgentMessageDTO $frame Its original granted request
     * @param ?PageSubscription $before Mirror that preceded the page hook
     * @throws InvalidArgumentException When the terminal handoff signal cannot be named
     * @throws LogicException When ending source interest reads an unconfigured DB collection
     * @throws DatabaseException When ending source interest cannot re-read a DB collection
     */
    private function expireAdmittedPageHandoff(string $acceptKey, DaemonAgentMessageDTO $frame, ?PageSubscription $before): void
    {
        if (($this->pageHandoffWaits[$acceptKey] ?? null) !== $frame) {
            return;
        }

        try {
            $this->expirePageHandoff($acceptKey, $frame);
        } finally {
            $consumer = SourceConsumer::page($acceptKey);
            if (Hilos::$sr?->pageSubscription($acceptKey) === $before && !isset($this->parkedFrames[$consumer])) {
                $this->releaseSourceInterest($consumer);
            }
        }
    }

    /**
     * @param string $acceptKey Connection whose wait ended
     * @param DaemonAgentMessageDTO $frame Exact worker request with no remaining path to its hook
     * @throws InvalidArgumentException When the terminal handoff signal cannot be named
     * @throws LogicException When ending source interest reads an unconfigured DB collection
     * @throws DatabaseException When ending source interest cannot re-read a DB collection
     */
    private function expirePageHandoff(string $acceptKey, DaemonAgentMessageDTO $frame): void
    {
        if (($this->pageHandoffWaits[$acceptKey] ?? null) !== $frame) {
            return;
        }
        $request = $frame->signal->data;
        try {
            if ($request instanceof WebSocketPageSubscribeSignalDTO && $request->deliveryId !== null) {
                $this->queuePageHandoffProbe($frame, $request, null);
            }
        } finally {
            $this->forgetPageHandoff($acceptKey);
        }
    }

    /**
     * Ends every wait whose state has landed or whose deadline has passed, and handles what it held.
     *
     * Called once per loop pass, before the frames read in that pass: a held frame arrived earlier,
     * and within one consumer the order of arrival is the order of handling. The frames are handled
     * through {@see handleDaemonMessage()} one at a time, each contained the way the loop contains
     * any frame, and the first of them is handled again from the top - which is what turns a wait
     * that ran out into today's answers: a start is refused, and a subscription is judged of the
     * state where it is always judged.
     *
     * The key leaves the pool before its frames are handled, so a frame for that consumer arriving
     * among them goes straight through, and the consumer is marked released for the first frame
     * alone, so the frame that parked it is answered and not parked again.
     *
     * Protected rather than private so a pass can be taken without the rest of the loop, whose
     * other half needs a live daemon link.
     *
     * @param float $now Microtime of this pass
     */
    protected function releaseParkedFrames(float $now): void
    {
        foreach ($this->pageHandoffSince as $acceptKey => $since) {
            if ($now >= $since + AgentConstants::START_DEADLINE_SECONDS) {
                try {
                    $this->expirePageHandoff($acceptKey, $this->pageHandoffWaits[$acceptKey]);
                } catch (Throwable $failure) {
                    $this->containFailure(WorkerTickUnit::DAEMON_MESSAGE, SignalTypeConstants::PAGE_ACCESS_REASSESS, $failure);
                }
            }
        }
        foreach ($this->readyPageHandoffs as $acceptKey => $frame) {
            if (($this->pageHandoffWaits[$acceptKey] ?? null) !== $frame
                || isset($this->pageHandoffChallenges[$acceptKey])
                || PageHandoffIdentity::fromMeta($frame->signal->meta) != PageHandoffIdentity::current($acceptKey)) {
                unset($this->readyPageHandoffs[$acceptKey]);
                continue;
            }
            $this->handleReleasedFrame($frame);
        }
        foreach (array_keys($this->parkedSources) as $consumerId) {
            $sources = $this->parkedSources[$consumerId] ?? null;
            if ($sources === null) {
                // Dropped by a frame released ahead of it in this same pass.
                continue;
            }

            $since = $this->parkedSince[$consumerId];
            $ready = $this->sourcesReady($sources);
            if (!$ready && $now < $since + AgentConstants::START_DEADLINE_SECONDS) {
                continue;
            }

            $frames = $this->parkedFrames[$consumerId];
            unset($this->parkedSources[$consumerId], $this->parkedSince[$consumerId], $this->parkedFrames[$consumerId]);
            if ($sources === []) {
                // The old head was released explicitly. The next frame must take up its own sources.
                foreach ($frames as $message) {
                    $this->handleReleasedFrame($message);
                }
                continue;
            }
            $reportedSources = self::describeSources($ready ? $sources : $this->missingSources($sources));
            $this->reportSourceInterestWait($reportedSources, $ready, $now - $since);
            if (!$ready && $consumerId === self::PARKED_LINK_KEY) {
                Logger::error('Worker started without the sources it reads: ' . $reportedSources);
            }

            // Only the frame that parked the consumer is past its wait. A later frame of the same
            // consumer - a second subscription of the connection, to another page - may need a
            // wait of its own, and parks under the same key again; the frames after it then pass
            // the entry check into that new wait, in order.
            $head = array_shift($frames);
            if ($head !== null) {
                $this->releasingParkedKey = $consumerId;
                try {
                    $this->handleReleasedFrame($head);
                } finally {
                    $this->releasingParkedKey = null;
                }
            }
            foreach ($frames as $message) {
                $this->handleReleasedFrame($message);
            }
        }
    }

    /**
     * Handles one frame a wait held, contained the way the loop contains any frame.
     *
     * @param WorkerDTO $message Frame as it arrived
     */
    private function handleReleasedFrame(WorkerDTO $message): void
    {
        if ($this->shouldExit) {
            return;
        }
        Database::handlerStart();
        try {
            $this->handleDaemonMessage($message);
            $this->endUnit(WorkerTickUnit::DAEMON_MESSAGE, $message->getType());
        } catch (Throwable $failure) {
            $this->endUnit(WorkerTickUnit::DAEMON_MESSAGE, $message->getType(), $failure);
        } finally {
            ExecutionContext::clear();
        }
    }

    /**
     * Removes the matching subscribe from worker source waits, even before a mirror exists.
     *
     * @param string $agentId Agent addressed by the original subscribe
     * @param string $acceptKey Original socket
     * @param string $page Original page
     * @param string $deliveryId Opening token carried by the subscribe DTO
     * @throws LogicException When ending source interest reads an unconfigured DB collection
     * @throws DatabaseException When ending source interest cannot re-read a DB collection
     */
    private function dropParkedPageDelivery(string $agentId, string $acceptKey, string $page, string $deliveryId): void
    {
        $pageConsumer = SourceConsumer::page($acceptKey);
        foreach ([$pageConsumer, SourceConsumer::agent($agentId), self::PARKED_LINK_KEY] as $consumer) {
            if (!isset($this->parkedFrames[$consumer])) {
                continue;
            }
            $head = array_key_first($this->parkedFrames[$consumer]);
            foreach ($this->parkedFrames[$consumer] as $position => $frame) {
                if (!$frame instanceof DaemonAgentMessageDTO || $frame->agentId !== $agentId
                    || $frame->signal->signalType->getType() !== SignalTypeConstants::PAGE_SUBSCRIBE) {
                    continue;
                }
                $request = $frame->signal->data;
                if ($request instanceof WebSocketPageSubscribeSignalDTO && $request->acceptKey === $acceptKey
                    && $request->deliveryId === $deliveryId && ($request->page ?? $frame->signal->signalName->getName()) === $page) {
                    unset($this->parkedFrames[$consumer][$position]);
                }
            }
            if ($consumer === $pageConsumer && $head !== null && !isset($this->parkedFrames[$consumer][$head])) {
                if ($this->parkedFrames[$consumer] === []) {
                    unset($this->parkedFrames[$consumer], $this->parkedSince[$consumer], $this->parkedSources[$consumer]);
                } else {
                    $this->parkedSources[$consumer] = [];
                }
                if (Hilos::$sr?->pageSubscription($acceptKey) === null) {
                    $this->releaseSourceInterest($consumer);
                }
            }
        }
    }

    /**
     * Forgets a wait whose consumer has gone, with every frame held behind it.
     *
     * Held frames would otherwise sit out their deadline and then be handled for a socket nobody is
     * listening on. The interest the wait raised goes with them: nothing will read the state it
     * asked for.
     *
     * @param string $consumerId Consumer that has gone, named by {@see SourceConsumer}
     * @throws InvalidFormatException When a removed delivery cannot be reported
     */
    private function dropParkedFrames(string $consumerId): void
    {
        if (!isset($this->parkedSources[$consumerId])) {
            return;
        }

        $frames = $this->parkedFrames[$consumerId];
        unset($this->parkedSources[$consumerId], $this->parkedSince[$consumerId], $this->parkedFrames[$consumerId]);
        foreach ($frames as $message) {
            if ($message instanceof DaemonAgentMessageDTO) {
                $this->collectUploadReceipt($message);
                if ($message->deliveryId !== null && $message->signal->signalType->getType() === SignalTypeConstants::AGENT_SIGNAL) {
                    $expired = $this->agentSignalTimeMs() >= $message->deadlineAtMs;
                    $this->agentSignalOutcomes[$message->deliveryId] = new WorkerAgentSignalOutcomeDTO(
                        $message->deliveryId,
                        $expired ? DeliveryOutcome::Expired : DeliveryOutcome::Refused,
                        $expired ? null : DeliveryRefusalReason::PageConnectionClosed,
                    );
                }
            }
        }
        $this->releaseSourceInterest($consumerId);
    }

    /**
     * Called only after binary dispatch has ended or the retained frame was finally dropped.
     * The ids need no replicated state: only this worker/channel's next batch reads them.
     *
     * @param DaemonAgentMessageDTO $message Terminal delivery, including missing-agent and failure drops
     */
    private function collectUploadReceipt(DaemonAgentMessageDTO $message): void
    {
        if ($message->uploadReceiptId !== null && $message->signal->signalType->getType() === SignalTypeConstants::FRAME_BINARY) {
            $this->pendingUploadReceiptIds[$message->uploadReceiptId] = $message->uploadReceiptId;
        }
    }

    /** Flushes one metadata-only batch after the daemon queue, retaining ids if enqueueing fails. */
    private function flushUploadReceipts(): void
    {
        if ($this->pendingUploadReceiptIds === [] || $this->daemonClient === null) {
            return;
        }

        $this->sendToDaemon(new WorkerUploadConsumedDTO(array_values($this->pendingUploadReceiptIds)));
        $this->pendingUploadReceiptIds = [];
    }

    /**
     * Says how long a consumer waited for its state, once the wait is over.
     *
     * The wait costs the waiting consumer alone: nothing else on the link stood behind it
     * (HIL-1012). Written down because it is invisible from both ends otherwise - the asker sees a
     * late answer, the owner of the state sees nothing at all - and every wait here spans at least
     * one loop pass, so every one of them is worth its line.
     *
     * @param string $sources Description of the sources waited for on success or still missing on timeout
     * @param bool $ready Whether the state landed, rather than the deadline passing
     * @param float $waitedSeconds How long the wait lasted
     */
    private function reportSourceInterestWait(string $sources, bool $ready, float $waitedSeconds): void
    {
        $waitedMs = (int)round($waitedSeconds * TimeConstants::MS_PER_SECOND);
        if (!$ready) {
            Logger::warning("Source interest: gave up after {$waitedMs}ms without {$sources}");

            return;
        }

        Logger::info("Source interest: waited {$waitedMs}ms for {$sources}");
    }

    /**
     * @param array<string, list<string>> $collectionKeysByKind Collections to ask about, keyed by
     *     the kind constants of {@see SourceChange}
     * @return bool True when every one of them may be read in this process
     */
    private function sourcesReady(array $collectionKeysByKind): bool
    {
        foreach ($collectionKeysByKind as $kind => $collectionKeys) {
            foreach ($collectionKeys as $collectionKey) {
                if (!SourceInterestRegistry::isReady($kind, $collectionKey)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param array<string, list<string>> $collectionKeysByKind Collections the wait was for, by kind
     * @return array<string, list<string>> Collections still missing at the deadline, in input order
     */
    private function missingSources(array $collectionKeysByKind): array
    {
        $missing = [];
        foreach ($collectionKeysByKind as $kind => $collectionKeys) {
            foreach ($collectionKeys as $collectionKey) {
                if (!SourceInterestRegistry::isReady($kind, $collectionKey)) {
                    $missing[$kind][] = $collectionKey;
                }
            }
        }

        return $missing;
    }

    /**
     * Reads what one agent type declares it reads, off the class and not off an instance.
     *
     * An unregistered type reads nothing rather than raising: what a start does with a type the
     * topology does not know is decided by the factory a moment later, and answering that
     * question twice would put the refusal in the wrong place.
     *
     * @param string $agentType Agent type about to start here
     * @return list<string> RT collections its class declares, or none when the type is unknown
     */
    private function agentReadsRt(string $agentType): array
    {
        $workerClass = AgentRegistry::workerClass(Hilos::appClass()::AGENTS[$agentType] ?? null);
        return $workerClass === null ? [] : $workerClass::READS_RT;
    }

    /**
     * Reads what one agent type declares it reads out of the database, off the class (HIL-750).
     *
     * @param string $agentType Agent type about to start here
     * @return list<string> DB collections its class declares, or none when the type is unknown
     */
    private function agentReadsDb(string $agentType): array
    {
        $workerClass = AgentRegistry::workerClass(Hilos::appClass()::AGENTS[$agentType] ?? null);

        return $workerClass === null ? [] : $workerClass::readDbCollections();
    }

    /**
     * Names the RT claims that need a replica before their holder is created.
     *
     * Borrowed claims wait for rows somebody else wrote. Moderation set owners also wait for
     * their predecessor's checks and, when they own connections, for the corresponding composers.
     *
     * @param string $agentType Agent type about to start here
     * @return list<string> RT claims that wait, or none when the type is unknown
     */
    private function agentClaimsWaitingForRt(string $agentType): array
    {
        $workerClass = AgentRegistry::workerClass(Hilos::appClass()::AGENTS[$agentType] ?? null);
        if ($workerClass === null) {
            return [];
        }

        $borrowed = OwnershipDeclaration::borrowedRtCollectionsOf($workerClass);
        if (Hilos::hasFeature(HilosFeature::MODERATION)
            && (OwnershipDeclaration::rtSetCollectionsOf($workerClass)[HilosModerationCheck::RT_COLLECTION] ?? null)
                ?->allows(TruthSourceOperation::Add)
        ) {
            $borrowed[] = HilosModerationCheck::RT_COLLECTION;
            $connections = Hilos::$rt?->connectionsRegistry()?->getCollectionName();
            if ($connections !== null && (OwnershipDeclaration::rtCollectionsOf($workerClass)[$connections] ?? null)
                ?->allows(TruthSourceOperation::Add)
            ) {
                $borrowed[] = $connections;
            }
        }

        return $borrowed;
    }

    /**
     * Reads what one agent type claims of the database without the right to add, off the class (HIL-989).
     *
     * @param string $agentType Agent type about to start here
     * @return list<string> DB collections its class borrows, or none when the type is unknown
     */
    private function agentBorrowsDb(string $agentType): array
    {
        $workerClass = AgentRegistry::workerClass(Hilos::appClass()::AGENTS[$agentType] ?? null);

        return $workerClass === null ? [] : OwnershipDeclaration::borrowedDbCollectionsOf($workerClass);
    }

    /**
     * Names everything one page reads out of the database: its tables, and its actions.
     *
     * Two lists added up, because they answer two different questions and neither one covers the
     * other. Topology says what the page SHOWS, and is written already. The class constant says
     * what its actions reach for - a lookup behind a submit, a row a verdict is decided against -
     * which no table names and which would otherwise be refused at the moment the user acted.
     *
     * An unregistered page reads nothing rather than raising, for the reason
     * {@see self::agentReadsRt()} gives: a page the topology does not know is refused where
     * subscriptions are judged, and answering that here would put the refusal in the wrong place.
     *
     * @param string $page Page being subscribed to
     * @return list<string> DB collections it reads, each named once
     */
    private function pageReadsDb(string $page): array
    {
        $pageClass = Hilos::appClass()::PAGES[$page] ?? null;
        $collectionKeys = Hilos::$browser?->dbSourceKeysOfPage($page) ?? [];
        foreach (is_string($pageClass) && is_subclass_of($pageClass, AbstractPage::class)
            ? $pageClass::READS_DB
            : [] as $collectionKey) {
            if (!in_array($collectionKey, $collectionKeys, true)) {
                $collectionKeys[] = $collectionKey;
            }
        }

        return $collectionKeys;
    }

    /**
     * Names everything one page reads out of the runtime: its tables, and what stands behind them.
     *
     * The runtime twin of {@see self::pageReadsDb()}, added up the same way and for the same
     * reason: topology says what the page SHOWS, and the class constant says what it depends on
     * without showing - a collection a mirror is kept from, a verdict its picture is only true
     * while somebody answers for. The second half is what the frozen-replica mark is addressed
     * by ({@see self::notifyStalenessToPages()}), so a page leaving it out is never told its
     * picture stopped moving.
     *
     * An unregistered page reads nothing rather than raising, for the reason
     * {@see self::agentReadsRt()} gives: a page the topology does not know is refused where
     * subscriptions are judged, and answering that here would put the refusal in the wrong place.
     *
     * @param string $page Page being subscribed to
     * @return list<string> RT collections it reads, each named once
     */
    private function pageReadsRt(string $page): array
    {
        $pageClass = Hilos::appClass()::PAGES[$page] ?? null;
        $collectionKeys = Hilos::$browser?->rtSourceKeysOfPage($page) ?? [];
        foreach (is_string($pageClass) && is_subclass_of($pageClass, AbstractPage::class)
            ? $pageClass::READS_RT
            : [] as $collectionKey) {
            if (!in_array($collectionKey, $collectionKeys, true)) {
                $collectionKeys[] = $collectionKey;
            }
        }

        return $collectionKeys;
    }

    /**
     * @param array<string, list<string>> $collectionKeysByKind Collections to report, by kind
     * @return string Collections named by kind, for a log line
     */
    private static function describeSources(array $collectionKeysByKind): string
    {
        $described = [];
        foreach ($collectionKeysByKind as $kind => $collectionKeys) {
            if ($collectionKeys !== []) {
                $described[] = $kind . ' [' . implode(', ', $collectionKeys) . ']';
            }
        }

        return $described === [] ? 'none' : implode(', ', $described);
    }

    /**
     * Lets go of everything one consumer read, and drops the copies nobody is left reading.
     *
     * A copy does not outlive the interest that brought it here. It would go stale the moment
     * the master stops addressing frames to this worker, and a stale copy is worse than none:
     * the next reader of the collection would be handed rows that stopped being true at a moment
     * nothing recorded, instead of waiting the one round trip a fresh snapshot costs.
     *
     * An RT copy is dropped by an empty generation staged into it and published on the RT passes
     * ({@see self::advanceRtCopyDrops()}), not by one write of the whole: the readiness goes at
     * once, with the last reader, and a write of it the master addressed here before it learned of
     * that is taken and not applied ({@see self::applyStreamedRtSync()}).
     *
     * @param string $consumerId Consumer that ended, named by {@see SourceConsumer}
     * @throws LogicException When an eager DB collection's entity class is not configured
     * @throws DatabaseException If re-reading an eager DB collection from the database fails
     */
    private function releaseSourceInterest(string $consumerId): void
    {
        $heldRt = SourceInterestRegistry::collections(SourceChange::KIND_RT);
        $heldDb = SourceInterestRegistry::collections(SourceChange::KIND_DB);
        SourceInterestRegistry::releaseConsumer($consumerId);

        $dropped = false;
        foreach ($heldRt as $collectionKey) {
            if (SourceInterestRegistry::hasConsumers(SourceChange::KIND_RT, $collectionKey)) {
                continue;
            }
            $this->endRtInterest($collectionKey);
            ($this->rtCopyDrops[$collectionKey] ?? null)?->cancel();
            $this->rtCopyDrops[$collectionKey] = RtSnapshot::stage($collectionKey, RtSnapshotScope::whole(), 0);
            $this->rtCopyDrops[$collectionKey]->finishInput();
            $dropped = true;
        }

        // What "drop the copy" means differs by kind and by strategy, and all three answers are
        // already written: an eager database collection re-reads itself, a lazy one loses the
        // rows it accumulated, and either way the cached view goes with them
        // ({@see DbContext::reHydrateCollection()}). The rows themselves are not lost - they are
        // in the database - so this is a cache being let go rather than state being thrown away.
        $failure = null;
        foreach ($heldDb as $collectionKey) {
            if (SourceInterestRegistry::hasConsumers(SourceChange::KIND_DB, $collectionKey)) {
                continue;
            }
            $dropped = true;
            try {
                Hilos::$db?->reHydrateCollection($collectionKey);
            } catch (Throwable $reloadFailure) {
                $failure ??= $reloadFailure;
            }
        }

        if ($dropped) {
            $this->notifySourceInterest();
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Ends the interest here in an RT collection its last reader let go of. A snapshot of it staged
     * now is no longer published ({@see self::stageStreamedRtSnapshot()}), and the answers the master
     * may still be putting into the stream for it are passed over when their heads arrive: the
     * snapshot answering the report that added the collection when none came yet, and the one a
     * request still waits for. The master cut them while this worker read the collection; once it
     * reads the report that the reader went, it may stop keeping its copy, and puts nothing of the
     * collection into this stream until a report adds it again - so whatever of it comes before
     * that answer may be older than what the next reader here must be handed first. They are told
     * apart by the number their heads carry, which is older than that of the report adding the
     * collection anew ({@see self::notifySourceInterest()}).
     *
     * @param string $collectionKey RT collection nobody here reads any more
     */
    private function endRtInterest(string $collectionKey): void
    {
        unset($this->rtInterestAddedAt[$collectionKey], $this->rtInterestAnswered[$collectionKey], $this->rtSnapshotsAsked[$collectionKey]);
    }

    /**
     * Reports to the daemon every collection this worker reads, of both kinds.
     *
     * Whole and not as a delta, for the reason {@see WorkerSourceInterestDTO} spells out. An
     * empty list is sent like any other: it is how the last reader of this worker announces
     * that frames may stop coming. An RT collection the report adds is answered by the master
     * with a snapshot, now or once its copy is confirmed, marked with the number of the report; the
     * number of the report that added each collection is kept ({@see self::$rtInterestAddedAt}), and
     * the answer is noted as still to come until its head arrives ({@see self::$rtInterestAnswered}).
     * One number for the whole report: a later report that adds another collection while the answer
     * to this one is on its way leaves the collection this one added to that answer.
     *
     * Both kinds go in the one report because both are read off the same registry at the same
     * moment, and a report carrying one of them would leave the master's map of this worker
     * half as old as the other half.
     */
    private function notifySourceInterest(): void
    {
        if ($this->daemonClient === null || !$this->daemonClient->isConnected()) {
            return;
        }

        $readsRt = SourceInterestRegistry::collections(SourceChange::KIND_RT);
        $number = ++$this->rtInterestNumber;
        $addedAt = [];
        foreach ($readsRt as $collectionKey) {
            $addedAt[$collectionKey] = $this->rtInterestAddedAt[$collectionKey] ?? $number;
        }
        $this->rtInterestAddedAt = $addedAt;
        $this->rtInterestAnswered = array_intersect_key($this->rtInterestAnswered, $addedAt);
        $this->sendToDaemon(new WorkerSourceInterestDTO(
            $readsRt,
            SourceInterestRegistry::collections(SourceChange::KIND_DB),
            $number,
        ));
    }

    /**
     * Reports to the daemon that a stopped agent of this worker owns nothing any more.
     *
     * Sent for every stopped agent, including one that never registered anything: the worker
     * would otherwise have to remember what it once reported, and the master drops an agent it
     * does not know about anyway. Sent behind every write the agent made - those of its onStop()
     * and a cleanup its FIFO owed among them - in its turn behind the stream's operations
     * ({@see self::sendToDaemon()}), right ahead of the report of its stop where one is written: the
     * master announces those writes to the peers only while the agent still owns their collection there.
     *
     * @param string $agentId Agent that stopped
     */
    private function notifyRtSourcesReleased(string $agentId): void
    {
        if ($this->daemonClient === null || !$this->daemonClient->isConnected()) {
            return;
        }

        $this->sendToDaemon(new WorkerRtSourceReleasedDTO($agentId));
    }

    /**
     * Notifies the daemon that a worker-local agent has stopped, behind every write the agent made.
     * What the stop hooks queued - the writes of the agent's onStop() - is handed to the RT stream
     * first, and the release of what the agent owned in RT and the report of its stop then go in
     * their turn behind the stream's operations ({@see self::sendStop()}): the master starts the agent
     * elsewhere once it reads the report, and a write of the old instance read after it would land
     * over the new instance's. A dispatch that fails is contained as the tick's is, and the report
     * goes all the same: the master waits for it before it starts the agent again.
     *
     * A cleanup the agent's FIFO still owes - one its service reserve could not take - is such a
     * write too, made later, as the FIFO frees ({@see RtOrdinaryAdmission::owes()}). The stop of an
     * agent left owing one is kept with its RT claim ({@see self::runAgentStopHook()}), and its release
     * and report wait until the debt is paid or no longer owed ({@see self::reportStopsPaidUp()}).
     *
     * @param string $agentId Agent id
     * @param ?int $stopId Identity of the master order that stopped it, if any
     */
    private function notifyAgentStopped(string $agentId, ?int $stopId = null): void
    {
        if ($this->daemonClient === null || !$this->daemonClient->isConnected()) {
            return;
        }

        $behindDebt = isset($this->stopsBehindDebt[$agentId]);
        if ($behindDebt) {
            if ($stopId === null) {
                $this->stopsBehindDebt[$agentId]['unnumbered'] = true;
            } else {
                $this->stopsBehindDebt[$agentId]['stopIds'][$stopId] = $stopId;
            }
        }
        $this->setCurrentAgentId(null);
        try {
            $this->dispatchQueuedSignalsToDaemon();
        } catch (Throwable $failure) {
            $this->containFailure(WorkerTickUnit::SIGNAL_DISPATCH, self::ADDRESS_DISPATCH_SIGNALS, $failure);
        }
        if ($behindDebt) {
            return;
        }

        $this->sendStop($agentId, [$stopId]);
    }

    /**
     * Lets go of the stops whose agents' FIFOs owe nothing any more: each agent's RT claim, kept for
     * the debt, is taken back, and its release and stop report go in their turn ({@see self::sendStop()}).
     * Called with the router queue just drained into the RT stream: a debt is paid when its FIFO
     * frees ({@see RtOrdinaryAdmission::handOnCommitted()}), its write queued there, so by now that
     * write is on the stream ahead of the report. A debt dropped as no longer owed - its row gone or
     * replaced - lets the report go as well: nothing of the old instance comes after it.
     */
    private function reportStopsPaidUp(): void
    {
        foreach (array_keys($this->stopsBehindDebt) as $agentId) {
            $agentId = (string)$agentId;
            if (RtOrdinaryAdmission::owes($agentId)) {
                continue;
            }
            $stop = $this->stopsBehindDebt[$agentId];
            unset($this->stopsBehindDebt[$agentId]);
            RtTruthSourceRegistry::unregisterAgent($agentId);
            $this->sendDeferredStop($agentId, $stop);
        }
    }

    /**
     * Reports a stop that was held for RT cleanup. A numbered ordinary stop can
     * carry the same fact as the unnumbered report. A late KEEP needs that report
     * first to tell the master that the worker already removed the mirrors.
     *
     * @param string $agentId Agent that stopped
     * @param array{stopIds: array<int, int>, unnumbered: bool, lateKeep: bool} $stop Reports held for this stop
     */
    private function sendDeferredStop(string $agentId, array $stop): void
    {
        $stopIds = $stop['stopIds'];
        if ($stop['unnumbered'] && ($stopIds === [] || $stop['lateKeep'])) {
            array_unshift($stopIds, null);
        }
        $this->sendStop($agentId, $stopIds);
    }

    /**
     * Writes a stop report in its turn behind the RT stream ({@see self::sendToDaemon()}).
     * A completed stop first releases its RT sources in the same turn, after any final writes.
     * An already absent instance owes only the report. An RT release would refer to the agent
     * id alone, which may now identify an owner on another worker.
     *
     * @param string $agentId Agent that stopped
     * @param array<int, ?int> $stopIds Ordered reports, with null for a stop without an order number
     * @param bool $releaseRtSources Whether this stop also hands back the instance's RT sources
     */
    private function sendStop(string $agentId, array $stopIds, bool $releaseRtSources = true): void
    {
        if ($releaseRtSources) {
            $this->notifyRtSourcesReleased($agentId);
        }
        foreach ($stopIds as $stopId) {
            $report = $stopId === null ? new WorkerAgentStoppedDTO($agentId) : WorkerAgentStoppedDTO::forOrder($agentId, $stopId);
            $this->sendToDaemon($report->toArray());
        }
    }

    /**
     * Stops local agents, sends what their stop hooks queued, closes daemon transport, and shuts down analytics.
     * After those frames, a worker leaving on a stop signal reports each agent stopped so the
     * master does not mistake an orderly exit for a worker death.
     *
     * A failing agent stop hook is contained per agent, so the remaining agents,
     * the daemon transport, and analytics are always released.
     *
     * Sending is an attempt: the wait for the write ends on facts only - the buffer
     * is empty, the socket broke, the master killed the worker, or the worker is an
     * orphan. A failed send is contained like the tick's, and a master that went
     * first costs one warning line. Pump POSIX events at cleanup boundaries: the
     * native read wait no longer runs here, including after daemon EOF.
     *
     * @throws InvalidFormatException Never for the worker's size refusal, which always omits the busy deadline
     */
    protected function cleanup(): void
    {
        $this->cleaningUp = true;
        try {
            if ($this->rtPassWake !== null) {
                RtRowArena::process()->unbindPassWake($this->rtPassWake);
                $this->rtPassWake = null;
            }
            $this->dispatchProcessSignals();
            $this->settleProtectedModeConnectionLoss();
            $stoppedAgentIds = [];
            // Stop all agents
            foreach ($this->agentManager->getAgents() as $agentId => $agent) {
                try {
                    $this->runAgentStopHook($agent);
                } catch (Throwable $e) {
                    // A failing stop hook must not abort the cleanup of the remaining agents,
                    // the daemon transport, and analytics.
                    Logger::logAgentError($agent->getId(), "Stop hook failed during worker cleanup: {$e->getMessage()}");
                }
                Hilos::$ac?->closeAgentSession($agent->getType(), $agent->getIndex());
                Logger::info("Agent {$agentId} stopped during cleanup");
                Logger::logAgentInfo($agentId, "Agent stopped during worker cleanup [workerIndex={$this->workerIndex}]");
                $stoppedAgentIds[] = $agentId;
            }
            // Clear all agents
            foreach ($this->agentManager->getAgents() as $agentId => $agent) {
                $this->agentManager->removeAgent($agentId);
            }
            // Reject deferred page answers before flushing stop reports so releaseWaiting()
            // never writes them or runs staged page consequences after agents are gone.
            $this->rejectDeferredPageAnswers();

            // The last analytics batch goes out with the same dispatch as the stop hooks' frames
            // (HIL-1154): closed after the transport, it would have nowhere to go.
            Hilos::$ac?->closeWorkerSession();
            Hilos::$ac?->shutdown();

            // What the stop hooks queued goes out before the transport does (HIL-1136): an attempt,
            // not a guarantee - worker-lifecycle.md, "Graceful shutdown".
            if ($this->daemonClient !== null) {
                $this->setCurrentAgentId(null);
                try {
                    $this->dispatchSignals();
                } catch (Throwable $failure) {
                    $this->containFailure(WorkerTickUnit::SIGNAL_DISPATCH, self::ADDRESS_DISPATCH_SIGNALS, $failure);
                }
                $this->dispatchProcessSignals();
                // Each agent's release goes behind the writes its stop hook made, the report of its stop
                // with it when the worker leaves on a stop signal.
                foreach ($stoppedAgentIds as $agentId) {
                    if ($this->leavingOnStopSignal) {
                        $this->notifyAgentStopped($agentId);
                    } elseif (!isset($this->stopsBehindDebt[$agentId])) {
                        $this->notifyRtSourcesReleased($agentId);
                    }
                }
                // Nor does a FIFO free from here, so a cleanup an agent still owes stays unpaid, as the
                // unwritten parts below stay unwritten: the RT claims kept for such debts go, and their
                // releases and stop reports with them.
                foreach ($this->stopsBehindDebt as $agentId => $stop) {
                    RtTruthSourceRegistry::unregisterAgent((string)$agentId);
                    if ($this->leavingOnStopSignal) {
                        $this->sendDeferredStop((string)$agentId, $stop);
                    } else {
                        $this->notifyRtSourcesReleased((string)$agentId);
                    }
                }
                $this->stopsBehindDebt = [];
                // No RT pass and no answer of the master runs from here, so a frame still waiting behind
                // a streamed write would never get its turn: it goes into the buffer now, in the order it
                // was written, and the part of the write that is not out stays unwritten - so a stop
                // report let go here still has no write of its agent behind it on the link.
                $stream = $this->rtSyncStream;
                $this->rtSyncStream = null;
                $stream?->releaseWaiting();
                $stream?->retireWorkerInput();
                $stream?->retireWorkerOutgoing();
                try {
                    $this->flushDaemonClient();
                } catch (SocketException $e) {
                    Logger::warning(
                        "Worker #{$this->workerIndex}: the daemon went before the stop hooks' frames were written: "
                        . get_class($e) . ' ' . $e->getMessage()
                    );
                }
            }

            // Close daemon connection
            $this->retireDaemonRtStream();
            $this->dispatchProcessSignals();
            if ($this->daemonClient !== null) {
                try {
                    $this->retireQueuedWindowRequests($this->daemonClient);
                } catch (EnvException | InvalidFormatException $failure) {
                    $this->containFailure(WorkerTickUnit::SIGNAL_DISPATCH, self::ADDRESS_DISPATCH_SIGNALS, $failure);
                }
                try {
                    $this->daemonClient->close();
                } catch (SocketException $e) {
                    // Ignore errors during cleanup
                }
                $this->daemonClient = null;
            }
            $this->pendingUploadReceiptIds = [];
            $this->agentSignalOutcomes = [];
            $this->localSignalFailures = [];
        } finally {
            $this->declaredLongOperationWriteOffset = null;
            $this->cleaningUp = false;
        }
    }

    /** Retires the exact IPC direction once the process no longer uses its physical stream. */
    private function retireDaemonRtStream(): void
    {
        $this->deferredGroupAdmissions = [];
        $this->deferredGroupSlots = [];
        $this->deferredGroupSubscribes = [];
        $this->heldGroupSubscribes = [];
        $this->releasedGroupSocketReplies = null;
        $stream = $this->rtSyncStream;
        $this->rtSyncStream = null;
        $this->rtStreamOwed = false;
        $this->declaredLongOperationWriteOffset = null;
        $this->rejectDeferredPageAnswers();
        $this->waitingInTurn = [];
        RtOrdinaryAdmission::consumeBy(null);
        $stream?->retireWorkerInput();
        $stream?->retireWorkerOutgoing();
    }

    /**
     * Synchronously rejects every page answer attempt still waiting behind the RT stream.
     *
     * Marks each held record settled before invoking the router so later retirement or
     * release callbacks on the detached stream become no-ops.
     */
    private function rejectDeferredPageAnswers(): void
    {
        if ($this->deferredPageAnswers === []) {
            return;
        }
        $deferred = $this->deferredPageAnswers;
        $this->deferredPageAnswers = [];
        foreach ($deferred as $entry) {
            $entry->settled = true;
            if ($entry->mainSignal !== null) {
                $entry->router->rejectPageAnswerExit($entry->mainSignal);
            }
        }
    }

    /**
     * Close exact page deliveries while their old instance can run its unsubscribe hooks.
     * An in-place restart may retain an admitted mirror with a confirmed connection identity.
     *
     * @param AgentInterface $agent Instance whose tracked mirrors are being retired
     * @param bool $keepForRestart Whether this stop is the first half of an in-place restart
     */
    private function releaseStoppingAgentPageHandoffs(AgentInterface $agent, bool $keepForRestart): void
    {
        $router = Hilos::$sr;
        if ($router === null) {
            return;
        }

        $agentId = $agent->getId();
        foreach ($router->acceptKeysServedBy($agent->getType(), $agent->getIndex()) as $acceptKey) {
            $subscription = $router->pageSubscription($acceptKey);
            if ($subscription?->deliveryId === null) {
                continue;
            }
            if ($keepForRestart && $subscription->admittedIdentity !== null) {
                $identity = $this->readPageHandoffIdentity($agentId, $acceptKey);
                if ($router->pageSubscription($acceptKey) !== $subscription) {
                    continue;
                }
                if ($identity === null || $identity == $subscription->admittedIdentity) {
                    $subscription->retainedForRestart = true;
                    if ($identity === null) {
                        $this->waitForPageIdentity($router, $acceptKey, $subscription);
                    }
                    continue;
                }
            }
            $this->releaseStoppedPageMirror($agentId, $acceptKey, $subscription->page, $subscription->deliveryId);
        }
    }

    /**
     * Keeps a live retained subscription while its worker copy is unconfirmed. The roster holds its
     * idle slot at start and RT confirmation controls publication. Refusal or discard uses an empty roster.
     *
     * @param string $agentId Agent whose in-place restart has settled
     * @param list<string> $liveAcceptKeys Live sockets from the successful start request
     * @return list<string> Subscribers still bound to this agent after settlement
     */
    private function settleRestartPageMirrors(string $agentId, array $liveAcceptKeys = []): array
    {
        $router = Hilos::$sr;
        if ($router === null) {
            return [];
        }

        $agent = AgentId::fromId($agentId);
        $subscribers = $router->acceptKeysServedBy($agent->type, $agent->index);
        $live = null;
        foreach ($subscribers as $index => $acceptKey) {
            $subscription = $router->pageSubscription($acceptKey);
            if ($subscription?->deliveryId === null || !$subscription->retainedForRestart) {
                continue;
            }
            $live ??= array_fill_keys($liveAcceptKeys, true);
            $identity = isset($live[$acceptKey]) ? $this->readPageHandoffIdentity($agentId, $acceptKey) : null;
            if ($router->pageSubscription($acceptKey) !== $subscription) {
                unset($subscribers[$index]);
                continue;
            }
            if (!isset($live[$acceptKey]) || ($identity !== null && $identity != $subscription->admittedIdentity)) {
                unset($subscribers[$index]);
                $this->releaseStoppedPageMirror($agentId, $acceptKey, $subscription->page, $subscription->deliveryId, runHooks: false);
            } elseif ($identity === null) {
                $this->waitForPageIdentity($router, $acceptKey, $subscription);
            } else {
                $this->resumeAdmittedPageDelivery($router, $acceptKey, $subscription);
            }
        }

        return array_values($subscribers);
    }

    /**
     * Loss of the identity source can hide live facts from the page. Owe the current whole
     * until a fresh publication can prove that the exact subscription may resume.
     *
     * @param string $collectionKey RT source that lost freshness
     * @param list<string> $stateIds Rows whose freshness was lost
     */
    private function markUnconfirmedPageDeliveries(string $collectionKey, array $stateIds): void
    {
        $router = Hilos::$sr;
        if ($router === null || $collectionKey !== Hilos::$rt?->connectionsRegistry()?->getCollectionName()) {
            return;
        }
        foreach ($stateIds as $acceptKey) {
            $subscription = $router->pageSubscription($acceptKey);
            if ($subscription?->admittedIdentity?->collectionKey === $collectionKey) {
                $this->waitForPageIdentity($router, $acceptKey, $subscription);
            }
        }
    }

    /**
     * @param SignalRouter $router This worker's subscription registry
     * @param string $acceptKey Connection whose identity became unconfirmed
     * @param PageSubscription $subscription Exact mirror that may miss its live changes while waiting
     */
    private function waitForPageIdentity(SignalRouter $router, string $acceptKey, PageSubscription $subscription): void
    {
        $subscription->awaitingIdentityConfirmation = true;
        $router->markPageDeliveryFailure($acceptKey);
    }

    /**
     * @param string $collectionKey RT source that published the fact
     * @param string $acceptKey Connection named by that fact
     * @param bool $deletedIfAbsent Whether this fact certifies absence when the row is missing
     */
    private function settleAdmittedPageMirrorOnRtFact(string $collectionKey, string $acceptKey, bool $deletedIfAbsent): void
    {
        $router = Hilos::$sr;
        $subscription = $router?->pageSubscription($acceptKey);
        if ($subscription?->deliveryId === null || $subscription->admittedIdentity?->collectionKey !== $collectionKey) {
            return;
        }
        $agentId = $this->agentManager->buildAgentId($subscription->agentType, $subscription->agentIndex);
        if ($agentId === null) {
            return;
        }

        $identity = $this->readPageHandoffIdentity($agentId, $acceptKey);
        if ($router->pageSubscription($acceptKey) !== $subscription) {
            return;
        }
        if ($identity === null) {
            $connections = Hilos::$rt?->connectionsRegistry();
            if (!$deletedIfAbsent || RtStaleness::staleSince($collectionKey, $acceptKey) !== null || isset($connections[$acceptKey])) {
                $this->waitForPageIdentity($router, $acceptKey, $subscription);
                return;
            }
        } elseif ($identity == $subscription->admittedIdentity) {
            if ($this->agentManager->hasAgent($agentId)) {
                $this->resumeAdmittedPageDelivery($router, $acceptKey, $subscription);
            }
            return;
        }
        $this->releaseStoppedPageMirror($agentId, $acceptKey, $subscription->page, $subscription->deliveryId);
    }

    /**
     * Opens delivery after both the serving instance and the admitted identity are available.
     *
     * @param SignalRouter $router This worker's subscription registry
     * @param string $acceptKey Connection whose identity was just confirmed
     * @param PageSubscription $subscription Admitted mirror served by a live agent
     */
    private function resumeAdmittedPageDelivery(SignalRouter $router, string $acceptKey, PageSubscription $subscription): void
    {
        $wasPaused = $subscription->retainedForRestart || $subscription->awaitingIdentityConfirmation;
        $subscription->retainedForRestart = false;
        $subscription->awaitingIdentityConfirmation = false;
        if ($wasPaused && $router->hasPageDeliveryFailure($acceptKey)) {
            Hilos::$browser?->recordPageDeliveryRecovery(new PageSubscriptionContext($router, $acceptKey, $subscription));
        }
    }

    /**
     * @param string $acceptKey Socket that closed, including while its original agent is absent
     * @throws InvalidFormatException When a parked delivery removed on close cannot be reported
     */
    private function releaseDisconnectedRestartPageMirror(string $acceptKey): void
    {
        $subscription = Hilos::$sr?->pageSubscription($acceptKey);
        if ($subscription?->deliveryId === null || !$subscription->retainedForRestart) {
            return;
        }
        $agentId = $this->agentManager->buildAgentId($subscription->agentType, $subscription->agentIndex);
        if ($agentId !== null) {
            $this->releaseStoppedPageMirror($agentId, $acceptKey, $subscription->page, $subscription->deliveryId, runHooks: false);
        }
    }

    /**
     * @param string $agentId Agent whose admitted mirror is being checked
     * @param string $acceptKey Socket the mirror belongs to
     * @return ?PageHandoffIdentity Confirmed identity if the worker can still read it
     */
    private function readPageHandoffIdentity(string $agentId, string $acceptKey): ?PageHandoffIdentity
    {
        try {
            return PageHandoffIdentity::current($acceptKey);
        } catch (Throwable $failure) {
            $this->containFailure(WorkerTickUnit::AGENT, $agentId, $failure);
            return null;
        }
    }

    /**
     * Contains a failed release so the remaining pages and the stop or start hook still run.
     *
     * @param string $agentId Holder of the original subscription
     * @param string $acceptKey Connection whose mirror is being released
     * @param string $page Original page
     * @param ?string $deliveryId Original delivery token, absent for an ordinary mirror
     * @param bool $runHooks Whether the original instance can still run its unsubscribe hooks
     */
    private function releaseStoppedPageMirror(
        string $agentId, string $acceptKey, string $page, ?string $deliveryId, bool $runHooks = true,
    ): void {
        try {
            $this->releasePageHandoffMirror(
                $agentId, new WebSocketPageUnsubscribeSignalDTO($acceptKey), SignalSource::DAEMON, $page, $deliveryId, $runHooks,
            );
        } catch (Throwable $failure) {
            $this->containFailure(WorkerTickUnit::AGENT, $agentId, $failure);
        }
    }

    /**
     * Run the agent stop hook while preserving truth-source write rights during cleanup.
     *
     * The agent may still write to owned DB/RT collections inside {@see AgentInterface::onStop()}.
     * Truth-source registrations are removed immediately after the hook, even when it fails - all
     * but the RT claim of an agent whose FIFO is left owing a cleanup ({@see RtOrdinaryAdmission::owes()}):
     * the debt is paid as the FIFO frees, under that claim, and the claim goes with the stop report
     * behind it ({@see self::reportStopsPaidUp()}). The master hears of the release with the report,
     * behind the writes of the hook ({@see self::notifyRtSourcesReleased()}), not here.
     *
     * @param AgentInterface $agent Agent being stopped
     * @param bool $keepPageMirrors Whether a local restart may reuse confirmed mirrors on this link
     * @throws Throwable When the agent stop hook fails
     */
    private function runAgentStopHook(AgentInterface $agent, bool $keepPageMirrors = false): void
    {
        $this->setCurrentAgentId($agent->getId());
        foreach ($this->pageHandoffWaitsByAgent[$agent->getId()] ?? [] as $acceptKey => $waitingAgent) {
            if ($waitingAgent !== $agent) {
                continue;
            }
            try {
                $this->forgetPageHandoff($acceptKey);
            } catch (Throwable $failure) {
                $this->containFailure(WorkerTickUnit::AGENT, $agent->getId(), $failure);
            }
        }
        foreach ($this->deferredGroupAdmissions as $key => $frames) {
            foreach ($frames as $index => [, $owner]) {
                if ($owner === $agent) {
                    $this->forgetDeferredGroupAdmission((string)$key, $index);
                }
            }
        }
        $this->daemonClient?->cancelAgentGroupAdmissions($agent);
        $this->releaseStoppingAgentPageHandoffs($agent, $keepPageMirrors);
        // Containment clears the context of the failed cleanup unit. The hook still owns its grants.
        $this->setCurrentAgentId($agent->getId());
        try {
            $agent->onStop();
        } finally {
            if ($agent instanceof AbstractAgent) {
                $agent->resetSentSignals(null);
            }
            TruthSourceRegistry::unregisterAgent($agent->getId());
            if (RtOrdinaryAdmission::owes($agent->getId())) {
                $this->stopsBehindDebt[$agent->getId()] = ['stopIds' => [], 'unnumbered' => false, 'lateKeep' => false];
                ExecutionContext::clearCurrentAgentIdIf($agent->getId());
            } else {
                RtTruthSourceRegistry::unregisterAgent($agent->getId());
            }
            $this->releaseSourceInterest(SourceConsumer::agent($agent->getId()));
            $this->refuseCronFireWaits($agent->getId());
        }
    }

    /**
     * @param string $agentId Agent about to hold this worker
     * @param string $what Operator-facing label
     * @param float $seconds Declared silence budget
     * @throws AgentException When the declaration cannot be completed on this live link
     */
    private function declareLongOperation(string $agentId, string $what, float $seconds): void
    {
        $client = $this->daemonClient;
        if ($client === null || $client->getSocket() === null) {
            throw new AgentException('Cannot declare a long operation without a daemon connection');
        }
        $socket = $client->getSocket();
        $mayWrite = fn (): bool => !$this->shouldExit && $this->daemonClient === $client
            && $client->isConnected() && $client->getSocket() === $socket
            && ($this->daemonPid === null || $this->currentParentPid() === $this->daemonPid);
        if ($mayWrite()) {
            try {
                $client->send(new WorkerLongOperationDTO($agentId, $what, $seconds));
                $this->flushDaemonClient($mayWrite);
            } catch (SocketException $failure) {
                throw new AgentException('Cannot send long operation declaration: ' . $failure->getMessage(), previous: $failure);
            }
            $this->dispatchProcessSignals();
            if ($mayWrite() && !$client->hasPendingWrite()) {
                $this->declaredLongOperationWriteOffset = $client->queuedWriteOffset();
                return;
            }
        }
        throw new AgentException('Cannot enter a long operation after losing the daemon or starting shutdown');
    }

    /**
     * Releases a silent long-operation declaration before the worker waits for work.
     *
     * The master clears busy only on a fresh frame or EOF, so an operation that queued no
     * outgoing bytes must emit a pong frame once any deferred write turns finish.
     */
    private function clearIdleLongOperation(): void
    {
        $client = $this->daemonClient;
        if ($this->declaredLongOperationWriteOffset === null || $this->shouldExit || $client === null || !$client->isConnected()) {
            $this->declaredLongOperationWriteOffset = null;
            return;
        }
        if ($client->queuedWriteOffset() !== $this->declaredLongOperationWriteOffset) {
            $this->declaredLongOperationWriteOffset = null;
            return;
        }
        if ($client->hasPendingWrite()) {
            return;
        }

        $this->declaredLongOperationWriteOffset = null;
        $client->send(new WorkerPongDTO());
        try {
            $client->write();
        } catch (SocketException $e) {
            if (!$client->isConnected()) {
                $this->logError('Connection to daemon lost: ' . $e->getMessage());
                $this->shouldExit = true;
                $this->retireDaemonRtStream();
                return;
            }
            $this->logError('Daemon client error: ' . $e->getMessage());
        }
    }

    /**
     * Writes queued bytes before a long operation or on the way out of the worker.
     *
     * Keeps no clock of its own: the wait slice is how often the orphan fact is
     * polled, not a deadline. A master that died without EOF (HIL-520) would
     * otherwise hold the worker forever on a full buffer, with nobody left to
     * kill it; an orphan writes nothing and leaves. The writable select does not
     * dispatch EventBase callbacks, so pump and drain signals on both sides of it.
     *
     * @param ?Closure(): bool $mayWrite Whether this declaration can still be written to its original link
     * @throws SocketException When the socket fails while the buffer is written
     */
    private function flushDaemonClient(?Closure $mayWrite = null): void
    {
        while ($this->daemonClient !== null && $this->daemonClient->isConnected() && $this->daemonClient->hasPendingWrite()) {
            $this->dispatchProcessSignals();
            if ($mayWrite !== null && !$mayWrite()) {
                return;
            }
            if ($mayWrite === null && $this->daemonPid !== null && $this->currentParentPid() !== $this->daemonPid) {
                Logger::info("Worker #{$this->workerIndex}: daemon parent gone, the stop hooks' frames are dropped");
                return;
            }
            $this->daemonClient->awaitWritable(self::PARENT_CHECK_INTERVAL_SECONDS);
            $this->dispatchProcessSignals();
            if ($mayWrite !== null && !$mayWrite()) {
                return;
            }
            $this->daemonClient->write();
        }
    }

    /**
     * Releases live journal reads after this pass has handled its incoming continuations and delivery outcomes.
     *
     * A continuation already accepted behind an RT or source wait can still add rows to the same receipt.
     * Leave just those receipts pending until their frames have run.
     */
    private function publishChangeLogWindows(): void
    {
        $agent = $this->agentManager->getAgent(HilosAgentType::HILOS_CHANGE_LOG);
        if (!$agent instanceof AbstractHilosChangeLogAgent || !$agent->hasPendingLivePublication()
            || $this->daemonClient?->isConnected() !== true) {
            return;
        }

        $deferredReceipts = [];
        foreach ([
            ...$this->heldForRtSyncStream,
            ...($this->parkedFrames[self::PARKED_LINK_KEY] ?? []),
            ...($this->parkedFrames[SourceConsumer::agent($agent->getId())] ?? []),
        ] as $frame) {
            if ($frame instanceof DaemonAgentMessageDTO && $frame->agentId === $agent->getId()
                && $frame->signal->data instanceof AgentSignalData && $frame->signal->data->data instanceof CustomTriggerFiredSignalData) {
                $deferredReceipts[$frame->signal->data->data->receiptId] = true;
            }
        }

        $this->setCurrentAgentId($agent->getId());
        Database::handlerStart();
        try {
            $agent->publishLiveWindows($deferredReceipts);
            $this->endUnit(WorkerTickUnit::AGENT, $agent->getId());
        } catch (Throwable $failure) {
            $this->endUnit(WorkerTickUnit::AGENT, $agent->getId(), $failure);
        } finally {
            ExecutionContext::clear();
        }
    }

    /**
     * Runs one tick pass over every worker-local agent and takes the stop decision for each.
     *
     * Two ways an agent leaves here and no third: it asked, or it has sat unaddressed past the
     * window its type declared. Both go out through {@see self::stopAgentLocally()}. The agent's
     * unit covers a stop taken here too, so a transaction a stop hook leaves open is closed and
     * charged to the agent like one its tick left.
     *
     * Default hooks with no maintenance duty need no unit. Custom stop and schedule hooks keep
     * the unit even with a default tick, so project callbacks never run outside its boundary.
     */
    private function tickAgents(): void
    {
        $this->failedAgentTicks = [];
        $this->blockedIdleStops = [];
        foreach ($this->agentManager->getAgents() as $agentId => $agent) {
            $hasOwnTick = !($agent instanceof AbstractAgent) || $agent->hasOwnTick();
            if ($agent instanceof AbstractAgent
                && !$hasOwnTick
                && !$agent->hasOwnStopCheck()
                && !$agent->hasCronRulesHook()
                && !$agent->shouldStop()
                && !isset($this->pageSignalRouters[$agentId])
                && !isset($this->cronFireWaits[$agentId])
                && AgentRegistry::idleTimeout(Hilos::appClass()::AGENTS[$agent->getType()] ?? null) === null
                && !(Hilos::$browser?->hasHeldFacetCounts($agentId) ?? false)) {
                continue;
            }

            $this->setCurrentAgentId($agent->getId());

            Database::handlerStart();
            try {
                $tickStartedAt = $this->waitTime();
                if ($hasOwnTick) {
                    $agent->onTick();
                }
                if ($agent instanceof AbstractAgent) {
                    $agent->completeCronTick($tickStartedAt, $this->waitTime());
                }
                $this->collectFiredCronRules($agentId);
                $this->releaseDeferredWork($agentId);

                // Check if agent requested stop
                if ($agent->shouldStop()) {
                    $this->stopAgentLocally($agentId, $agent, 'self-requested');
                } else {
                    $expiredWindow = $this->expiredIdleWindow($agentId, $agent);
                    if ($expiredWindow !== null) {
                        $this->stopAgentLocally($agentId, $agent, "idle for {$expiredWindow}s");
                    }
                }
                $this->endUnit(WorkerTickUnit::AGENT, $agent->getId());
            } catch (Throwable $failure) {
                // The agent stays in the manager: it is not a connection, dropping it
                // would lose the truth sources it owns and the work it had started, and
                // the decision to stop belongs to the agent and its owner, not here.
                $this->failedAgentTicks[$agentId] = true;
                $this->endUnit(WorkerTickUnit::AGENT, $agent->getId(), $failure);
            }
        }
    }

    /**
     * Removes one worker-local agent that has asked to go, or whose idle window has expired.
     *
     * The one death an agent dies on this side, shared by both reasons on purpose: an idle stop
     * that took its own path would hand back truth sources, close the analytics session and tell
     * the daemon in its own words, and the two spellings would drift.
     *
     * @param string $agentId Agent id as the manager keys it
     * @param AgentInterface $agent Agent being stopped
     * @param string $reason Why it is being stopped, for the log line
     */
    private function stopAgentLocally(string $agentId, AgentInterface $agent, string $reason): void
    {
        try {
            $this->runAgentStopHook($agent);
        } catch (Throwable $failure) {
            // Contained one level in, not by the guard around the agent: the stop was decided
            // here, and the steps below are what grant it. Letting the guard take them would
            // leave an agent that must be gone in the manager, asked to leave again every tick.
            $this->containFailure(WorkerTickUnit::AGENT, $agent->getId(), $failure);
        }
        Logger::logAgentStop($agent->getId(), $agent->getType());
        Hilos::$ac?->closeAgentSession($agent->getType(), $agent->getIndex());
        $this->agentManager->removeAgent($agentId);
        unset($this->pageSignalRouters[$agentId]);
        $this->agentIdleTracker->forget($agentId);
        Logger::info("Agent {$agentId} stopped ({$reason})");
        Logger::logAgentInfo($agentId, "Agent stopped ({$reason}) on worker [workerIndex={$this->workerIndex}]");
        $this->notifyAgentStopped($agentId);
    }

    /**
     * The declared idle window this agent has outlived, or null when it must stay up.
     *
     * Four things have to agree before an agent is stopped for idleness, and each answers a
     * different way of being needed: the type declares a window at all, nothing has addressed or
     * subscribed to the agent for that long, the agent itself claims no work in flight, and the
     * node is not frozen. The freeze is last and load-bearing — it has already refused starts
     * ({@see WorkerServer}), so stopping under it would take down what nothing can bring back.
     *
     * @param string $agentId Agent id as the manager keys it
     * @param AgentInterface $agent Agent being judged
     * @return ?int The declared window in seconds when the agent is to be stopped, else null
     */
    private function expiredIdleWindow(string $agentId, AgentInterface $agent): ?int
    {
        $idleTimeout = AgentRegistry::idleTimeout(Hilos::appClass()::AGENTS[$agent->getType()] ?? null);
        if ($idleTimeout === null) {
            return null;
        }

        if (!$this->agentIdleTracker->isIdle($agentId, $idleTimeout, $this->waitTime())) {
            return null;
        }

        if ($agent->hasWorkInFlight() || $this->protectedModeHoldsNode()) {
            $this->blockedIdleStops[$agentId] = true;
            return null;
        }

        return $idleTimeout;
    }

    /**
     * Whether the freeze is holding this node, so nothing may be stopped for idleness.
     *
     * Read from the same phases as {@see WorkerServer::protectedModeRefusesStart()}, and with no
     * per-agent exception beside it: the mail pool is let through a freeze because an alert must
     * still leave the node, which is a reason to start an agent and not a reason to end one.
     *
     * @return bool True while a freeze is in progress on this node
     */
    private function protectedModeHoldsNode(): bool
    {
        $freeze = Hilos::$rt?->hilosProtectedModeRuntime;

        return $freeze !== null
            && $freeze->phase !== StateProtectedModeRuntime::PHASE_INACTIVE
            && $freeze->phase !== StateProtectedModeRuntime::PHASE_VERIFYING;
    }

    /**
     * @internal Worker hook detection; inherited overrides count as own implementations.
     * @return bool True when onTick() differs from the empty framework hook
     */
    final protected function hasOwnTick(): bool
    {
        // Whether this worker overrides onTick(): the receiver's implementation
        // compared with the empty framework hook. The comparison does not call it.
        return $this->hasOwnTick ??= ($this->onTick(...) != self::onTick(...));
    }

    /**
     * Worker-level periodic hook called from the main loop.
     *
     * Child classes can override this for lightweight periodic tasks. The hook
     * runs only while the worker is connected to the daemon.
     */
    protected function onTick(): void
    {
    }

    /**
     * Worker-level hook called after the tick contained a failure of one of its units.
     *
     * The project's place to answer a failure the worker swallowed - raise a counter,
     * tell an operator, stop offering a feature that keeps breaking. Empty by default,
     * because the framework's own answer is the journal line, and that line is written
     * before this hook runs and whatever this hook decides.
     *
     * Must not throw. A failure raised here is caught and written as a failure of the
     * hook itself, so it cannot take down the tick - but it costs the project the very
     * reaction it came here for.
     *
     * Named apart from {@see BaseManager::onException()} on purpose: that one answers a
     * failure PHP could not place at all, and in a worker it asks the process to leave.
     * This one is the opposite report - the failure was caught and life goes on.
     *
     * @param ContainedFailure $failure Failure the tick contained, the unit it belongs
     *     to and where in that unit it happened
     */
    protected function onTickFailure(ContainedFailure $failure): void
    {
    }

    /**
     * Worker-level hook called when the master addressed a signal to every worker of this node.
     *
     * The receiving half of {@see MasterSignalSender::sendToWorkers()}: project code on the
     * master loop is not allowed to do the work it discovers, so it says what happened here,
     * where the database and the project's own state are at hand.
     *
     * Off the master's loop is not off every loop: this runs on the worker's tick, so it is
     * bound by the same bar as {@see onTick()} and every other signal handler - a blocking
     * call here stalls this worker's agents and its WebSocket deliveries
     * (docs/agents/antipatterns/blocking-in-ontick.md). Work that cannot finish promptly goes
     * on a queue this worker drains an item per tick, or into a monopolistic agent.
     *
     * Every worker of the node gets the call, including the monopolistic ones, and the agents
     * living inside them do not: an agent is addressed by name through
     * {@see MasterSignalSender::sendToAgent()} and arrives at its own onSignalAgent().
     *
     * May throw. The call arrives inside the tick's guard, so a failure raised here is written
     * as a contained failure of the DAEMON_MESSAGE unit and reaches {@see onTickFailure()} -
     * the same treatment {@see onTick()} gets, and the reason there is no try/catch of its own
     * around this call.
     *
     * @param string $signalName Signal name the master addressed the workers under
     * @param SignalDataInterface $data Signal payload, rebuilt as the class the master sent
     *     when this process knows it and as SignalData when it does not
     */
    protected function onDaemonSignal(string $signalName, SignalDataInterface $data): void
    {
    }

    /**
     * Drains queued worker signals and flushes browser deliveries.
     *
     * Processes all queued signals from SignalRouter and forwards them to daemon.
     * Signals are processed one by one in while-do loop.
     * Called at the end of each loop iteration when connected to daemon.
     *
     * DB/RT sync signals are broadcast at worker level. Other signals are sent
     * as agent messages. Browser flushes run between two queue drains so
     * addressed WS_USER deliveries are sent in the same tick.
     *
     * Before the flush the worker hands its browser context the fact that the database came back
     * when a connection of this process returned after a loss since the last flush; the fact
     * reaches no other process (owner's decision, 2026-10-04, HIL-1352).
     *
     * @throws LogicException When a restart control payload or its server return address is invalid
     * @throws InvalidArgumentException When a local notification carries an empty signal name
     * @throws Throwable When a local notification's candidate source or admission callback fails
     */
    private function dispatchSignals(): void
    {
        if ($this->daemonClient === null || !$this->daemonClient->isConnected()) {
            $this->deliverLocalSignalFailures();
            return;
        }

        // Phase 1 sends backend state changes and records them for this worker's
        // browser state. Phase 2 sends the WS_USER signals produced by flushes
        // in the same tick, instead of waiting for the next loop.
        $this->dispatchQueuedSignalsToDaemon();
        $databaseReturns = Database::returnsAfterLoss();
        if ($databaseReturns !== $this->databaseReturnsSeen) {
            $this->databaseReturnsSeen = $databaseReturns;
            Hilos::$browser?->recordDatabaseBack();
        }
        $containedByFanout = Hilos::$browser?->flushToSignalRouter() ?? [];
        $this->dispatchQueuedSignalsToDaemon();

        foreach ($this->agentSignalOutcomes as $deliveryId => $report) {
            $this->sendToDaemon($report);
            unset($this->agentSignalOutcomes[$deliveryId]);
        }

        $this->deliverLocalSignalFailures();

        // Written after both phases, not between them: a subscription that failed must
        // not delay what the subscriptions around it collected for this same tick.
        foreach ($containedByFanout as $contained) {
            $this->containFailure($contained->unit, $contained->address, $contained->failure);
        }
    }

    /** Local packing and size failures are terminal even when the daemon connection has since closed. */
    private function deliverLocalSignalFailures(): void
    {
        // The hook can send again. Dispatch its sends in the next pass, after it returns.
        foreach ($this->localSignalFailures as $index => [$agentId, $outcome]) {
            unset($this->localSignalFailures[$index]);
            $this->deliverSentSignalOutcome($agentId, $outcome);
        }
    }

    /**
     * Contains a failure that belongs to one unit of the tick.
     *
     * Writes it, hands it to the project, and returns: the unit is skipped and the units
     * around it keep ticking. The order is not an implementation detail. The line is
     * written first and always, so a project that overrides the hook adds a reaction to
     * the record rather than replacing it - an overridable record is how a guard becomes
     * the silent place it was built to prevent.
     *
     * The hook runs under a guard of its own, because it is the project's code and can
     * fail like any other; unguarded, its failure would take down the very tick this
     * guard exists to keep alive. It is written as a failure of the hook and not of the
     * unit, so the journal cannot be read as if the original failure happened twice.
     *
     * The unit is typed as the shared {@see FailureUnit} rather than as
     * {@see WorkerTickUnit}, because one caller does not name a unit at all: the browser
     * fan-out already contained its own failures and hands over the cards it built
     * ({@see BrowserContext::flushToSignalRouter()}). Every unit that reaches here is
     * still one of the worker's - the callers below name them literally - and widening
     * the parameter is what keeps that pass-through from restating a unit it was told.
     *
     * @param FailureUnit $unit Unit of work whose failure is being contained
     * @param string $address Which one of that unit failed, in the unit's own terms
     * @param Throwable $failure Failure the unit ended with
     */
    private function containFailure(FailureUnit $unit, string $address, Throwable $failure): void
    {
        $contained = new ContainedFailure($unit, $address, $failure);
        WorkerTickFailureLog::write($this->workerIndex, $contained, microtime(true));

        try {
            $this->onTickFailure($contained);
        } catch (Throwable $hookFailure) {
            WorkerTickFailureLog::write(
                $this->workerIndex,
                new ContainedFailure(WorkerTickUnit::FAILURE_HOOK, 'onTickFailure', $hookFailure),
                microtime(true)
            );
        }

        // Whatever agent this unit was running under is not running any more. Left set,
        // its id would sign the journal lines of every unit that follows in this tick.
        $this->setCurrentAgentId(null);
    }

    /**
     * Ends one unit of the tick: ends its handler - the transaction it left open is rolled back,
     * the failed announcements of its commits are taken - then contains the unit's own failure
     * and what the handler owed, in that order.
     *
     * A transaction lives inside the handler that opened it: left standing on the worker's
     * connection, it would take in every later write this worker makes and be committed by an
     * unrelated BEGIN. So the end of every unit rolls it back, drops what it held and writes the
     * failure as the unit's own - the same card, the same journal line and the same project hook
     * as a failure the unit raised itself, after that failure when there is one. A commit whose
     * released announcement failed is charged the same way, one card per commit, in the order of
     * the commits and before the transaction left open.
     *
     * The rollback comes first, before the project is told anything: told inside the leaked
     * transaction, whatever the project's hook wrote about the failure would be rolled back with
     * it a moment later.
     *
     * @param WorkerTickUnit $unit Unit of work that just ended
     * @param string $address Which one of that unit ended, in the unit's own terms
     * @param ?Throwable $failure Failure the unit ended with, or null when it returned
     */
    private function endUnit(WorkerTickUnit $unit, string $address, ?Throwable $failure = null): void
    {
        $owed = Database::handlerEnd();
        if ($failure !== null) {
            $this->containFailure($unit, $address, $failure);
        }
        foreach ($owed as $owedFailure) {
            $this->containFailure($unit, $address, $owedFailure);
        }
    }

    /**
     * Settles window requests and page answers that never reached the connection's write path before shutdown.
     *
     * @param WorkerDaemonClient $client The daemon connection this worker is leaving
     * @throws InvalidFormatException Never: locally assigned request numbers are positive
     */
    private function retireQueuedWindowRequests(WorkerDaemonClient $client): void
    {
        $router = Hilos::$sr;
        if ($router === null) {
            return;
        }
        while (($entry = $router->consumeDispatchEntry()) !== null) {
            if ($entry instanceof SignalDTO && $entry->data instanceof ProtectedModeWindowSignalData) {
                WorkerDaemonClient::reportWindowOutcome(new ProtectedModeWindowOutcomeDTO(
                    $client->nextWindowRequestId(),
                    DeliveryOutcome::NotDelivered,
                ));
            } elseif ($entry instanceof SignalDTO && $router->pageAnswerExitAttempt($entry) !== null) {
                $router->rejectPageAnswerExit($entry);
            }
        }
    }

    /**
     * @param ProtectedModeWindowSignalData $data Contribution with its original placement deadline
     * @throws InvalidFormatException When an internal request cannot form its envelope
     * @throws InvalidArgumentException Never: the part capacity is positive
     */
    private function sendWindowRequest(ProtectedModeWindowSignalData $data): void
    {
        $client = $this->daemonClient;
        if ($client === null) {
            return;
        }
        $requestId = $client->nextWindowRequestId();
        if (!$data instanceof ProtectedModeCircleSignalData) {
            $this->sendToDaemon(WorkerProtectedModeWindowRequestDTO::forSignal($data, $requestId));
            return;
        }

        $write = $client->prepareCircle($data, $requestId);
        if ($this->circleAwaitingDispatch === $data->freezeId) {
            $this->circleAwaitingDispatch = null;
        }
        if ($this->rtSyncStream === null) {
            $write($client);
        } else {
            $this->rtSyncStream->writeInTurn(function () use ($client, $write): void {
                if ($this->rtSyncStream !== null) {
                    $write($client);
                }
            });
        }
    }

    /**
     * @param ProtectedModeEnableSignalData|ProtectedModeDisableSignalData $data Exact queued payload
     * @throws InvalidFormatException When the worker builds an invalid request address
     */
    private function dispatchProtectedModeRequest(ProtectedModeEnableSignalData|ProtectedModeDisableSignalData $data): void
    {
        $client = $this->daemonClient;
        $id = $this->agentManager->buildAgentId(
            $data->initiatorAgentType,
            $data->initiatorAgentIndex === null ? null : (string)$data->initiatorAgentIndex,
        );
        $agent = $id === null ? null : $this->agentManager->getAgent($id);
        if (!$agent instanceof AbstractAgent || $client === null) {
            return;
        }
        $request = $agent->takeProtectedModeRequest($data);
        if ($request === null) {
            return;
        }
        if ($request->deadlineAtMs <= TimeHelper::nowMs() || !$client->isConnected()) {
            $this->deliverProtectedModeOutcome($agent, $request, new ProtectedModeRequestOutcome(DeliveryOutcome::NotDelivered));
            return;
        }
        $expectedFreezeId = $data instanceof ProtectedModeEnableSignalData ? $data->expectedFreezeId : null;
        $requestId = $client->nextProtectedModeRequestId();
        $frame = $data instanceof ProtectedModeEnableSignalData
            ? new WorkerProtectedModeEnableDTO($data, $requestId, $request->deadlineAtMs)
            : new WorkerProtectedModeDisableDTO($data, $requestId, $request->deadlineAtMs);
        $origin = WeakReference::create($agent);
        $this->protectedModeRequests[$requestId] = [$origin, $request, $client, $expectedFreezeId];
        $send = function () use ($client, $frame, $requestId, $origin, $request): void {
            if ($this->daemonClient !== $client || ($this->protectedModeRequests[$requestId][2] ?? null) !== $client) {
                return;
            }
            try {
                $client->sendProtectedModeRequest($frame);
            } catch (InvalidFormatException $failure) {
                unset($this->protectedModeRequests[$requestId]);
                $agent = $origin->get();
                if ($agent !== null && $this->agentManager->getAgent($agent->getId()) === $agent) {
                    Logger::logAgentWarning($agent->getId(), $failure->getMessage());
                    $this->deliverProtectedModeOutcome($agent, $request, new ProtectedModeRequestOutcome(DeliveryOutcome::NotDelivered));
                }
            }
        };
        if ($this->rtSyncStream === null) {
            $send();
        } else {
            $this->rtSyncStream->writeInTurn($send);
        }
    }

    /**
     * @param ProtectedModeAgentRequest $request Original continuation
     * @return bool Whether a standing full freeze can answer this hook
     */
    private function usesLegacyFullReadyHook(ProtectedModeAgentRequest $request): bool
    {
        return $request->onOutcome === null && $request->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE;
    }

    /**
     * @param SignalRouter $router Current worker signal queue
     * @return ?SignalDTO Oldest released socket reply or the next ordinary queued signal
     */
    private function nextWorkerSignal(SignalRouter $router): ?SignalDTO
    {
        return $this->releasedGroupSocketReplies?->isEmpty() === false
            ? $this->releasedGroupSocketReplies->dequeue() : $router->takeNextQueuedSignal();
    }

    /**
     * Drains the current worker signal queue and forwards it to the daemon.
     *
     * Called before and after browser flush because flushes
     * queue ordinary worker signals into the same router queue.
     *
     * @throws LogicException When a restart control payload or its server return address is invalid
     * @throws InvalidArgumentException When a local notification or page refusal carries an empty signal name
     * @throws InvalidFormatException When a probed envelope has invalid assignment fields
     * @throws Throwable When a local notification's candidate source or admission callback, or a consequence of a page answer, fails
     */
    private function dispatchQueuedSignalsToDaemon(): void
    {
        $client = $this->daemonClient;
        if ($client === null || !$client->isConnected()) {
            return;
        }

        /** @var WeakMap<SignalDTO, string|PageAnswerEncodingFailure|null> $pageAnswerEncodings */
        $pageAnswerEncodings = new WeakMap();

        // A page answer's main frame leaves either immediately (direct path) or behind the socket's
        // waiting RT turn (deferred path); during cleanup any queued page answer is rejected.
        while (($router = Hilos::$sr) !== null && ($signal = $this->nextWorkerSignal($router)) !== null) {
            $groupReceipt = $router->groupReplyReceipt($signal);
            if ($groupReceipt !== null && $groupReceipt->isPending()) {
                if ($groupReceipt->isCurrent()) {
                    $groupReceipt->hold($signal);
                }
                continue;
            }
            if ($this->cleaningUp) {
                $isPageResponse = $signal->signalType->getType() === SignalTypeConstants::WS_USER
                    && $signal->signalName->getName() === SignalTypeConstants::PAGE_RESPONSE
                    && $signal->data instanceof WebSocketSignalData;
                if ($router->pageAnswerExitAttempt($signal) !== null || $isPageResponse) {
                    $router->rejectPageAnswerExit($signal);
                    continue;
                }
                $companion = $router->pageAnswerCompanionAttempt($signal);
                if ($companion !== null && !$companion->hasLeft()) {
                    continue;
                }
            }

            $companion = $router->pageAnswerCompanionAttempt($signal);
            if ($companion !== null && $companion->isDecided() && !$companion->hasLeft()) {
                continue;
            }

            $orderKey = null;
            $deferredTurn = false;
            if (
                $signal->signalType->getType() === SignalTypeConstants::WS_USER
                && $signal->data instanceof WebSocketSignalData
                && $signal->data->targetAcceptKey !== null
            ) {
                $orderKey = self::ORDER_OF_SOCKET . $signal->data->targetAcceptKey;
                $deferredTurn = $this->rtSyncStream !== null
                    && (isset($this->waitingInTurn[$orderKey]) || $router->leavesInRtTurn($signal))
                    && !($signal->data->data instanceof HandshakeResponseSignalData);
            }
            if ($deferredTurn) {
                $this->deferSocketSignal($router, $signal, $orderKey);
                continue;
            }

            if ($companion !== null && !$companion->isDecided()) {
                $buffered = $this->deferredPageAnswers[spl_object_id($companion)] ?? null;
                if ($buffered !== null && !$buffered->scheduled) {
                    if (!$companion->hasAcceptedResponse()) {
                        $router->isSignalApplicable($signal);
                        continue;
                    }
                    $frame = $this->buildWorkerAgentMessage($signal);
                    if ($frame !== null) {
                        $buffered->frames[] = [$signal, $frame];
                    }
                    continue;
                }
            }

            $directAttempt = $router->pageAnswerExitAttempt($signal);
            $bufferedEarly = $directAttempt === null ? null : ($this->deferredPageAnswers[spl_object_id($directAttempt)] ?? null);
            if ($bufferedEarly !== null) {
                $bufferedEarly->settled = true;
                unset($this->deferredPageAnswers[spl_object_id($directAttempt)]);
            }

            $encodedAnswer = null;
            if ($router->isFullPageResponse($signal)) {
                $encodedAnswer = $pageAnswerEncodings[$signal] ??= $this->encodePageAnswer($signal);
                if ($encodedAnswer === null || $client !== $this->daemonClient || !$client->isConnected() || $this->cleaningUp
                    || !$router->matchesPageResponseDelivery($signal)) {
                    $router->rejectPageAnswerExit($signal);
                    continue;
                }
                if ($encodedAnswer instanceof PageAnswerEncodingFailure) {
                    $this->writePageAnswerEncodingRefusal($client, $router, $signal, $encodedAnswer);
                    continue;
                }
            }

            if ($companion !== null && !$companion->isDecided()) {
                $answer = $companion->queuedResponse();
                if ($answer !== null) {
                    $encoding = $pageAnswerEncodings[$answer] ??= $this->encodePageAnswer($answer);
                    if (!is_string($encoding) || $client !== $this->daemonClient || !$client->isConnected() || $this->cleaningUp
                        || !$router->matchesPageResponseDelivery($answer)) {
                        continue;
                    }
                }
            }
            $router->decidePageAnswerExit($signal);
            if (!$router->isSignalApplicable($signal)) {
                continue;
            }
            if ($bufferedEarly !== null) {
                foreach ($bufferedEarly->frames as [$queuedSignal, $queuedFrame]) {
                    if ($router->isSignalApplicable($queuedSignal)) {
                        $this->sendToDaemon($queuedFrame);
                    }
                }
            }
            if ($encodedAnswer !== null) {
                $client->sendEncodedLine($encodedAnswer);
                continue;
            }
            $signalType = $signal->signalType->getType();

            $syncSignalData = match ($signalType) {
                SignalTypeConstants::DB_SYNC_CREATED => self::syncSignalData($signal->data, DbSyncCreatedSignalData::class),
                SignalTypeConstants::DB_SYNC_UPDATED => self::syncSignalData($signal->data, DbSyncUpdatedSignalData::class),
                SignalTypeConstants::DB_SYNC_DELETED => self::syncSignalData($signal->data, DbSyncDeletedSignalData::class),
                SignalTypeConstants::DB_SYNC_CLEARED => self::syncSignalData($signal->data, DbSyncClearedSignalData::class),
                SignalTypeConstants::RT_SYNC_CREATED => self::syncSignalData($signal->data, RtSyncCreatedSignalData::class),
                SignalTypeConstants::RT_SYNC_UPDATED => self::syncSignalData($signal->data, RtSyncUpdatedSignalData::class),
                SignalTypeConstants::RT_SYNC_DELETED => self::syncSignalData($signal->data, RtSyncDeletedSignalData::class),
                default => null,
            };

            if ($syncSignalData !== null) {
                $syncDto = match ($signalType) {
                    SignalTypeConstants::DB_SYNC_CREATED => new WorkerDbSyncCreatedMessageDTO($syncSignalData),
                    SignalTypeConstants::DB_SYNC_UPDATED => new WorkerDbSyncUpdatedMessageDTO($syncSignalData),
                    SignalTypeConstants::DB_SYNC_DELETED => new WorkerDbSyncDeletedMessageDTO($syncSignalData),
                    SignalTypeConstants::DB_SYNC_CLEARED => new WorkerDbSyncClearedMessageDTO($syncSignalData),
                    default => null,
                };
                $this->recordBrowserSourceChange($syncSignalData);
                $this->dispatchSyncToLocalAgents($syncSignalData);
                if ($syncDto !== null) {
                    $this->sendToDaemon($syncDto);
                } elseif ($syncSignalData instanceof RtSyncSignalDataInterface) {
                    // The ordinary RT stream takes the write; the daemon answers it once applied.
                    $this->rtSyncStream()->send($syncSignalData);
                    $this->settleAdmittedPageMirrorOnRtFact(
                        $syncSignalData->collectionKey, $syncSignalData->stateId, $syncSignalData instanceof RtSyncDeletedSignalData,
                    );
                }
                continue;
            }

            // The master opens the round and includes the announcing worker in the reread.
            // Keep Backup's announcement id on this first leg so the verdict can identify its wait.
            if ($signalType === SignalTypeConstants::DB_REHYDRATE) {
                if ($signal->data instanceof DbReHydrateSignalData) {
                    $this->sendToDaemon(new WorkerDbReHydrateMessageDTO($signal->data->agentId, rehydrateId: $signal->data->rehydrateId));
                } else {
                    Logger::error('dispatchQueuedSignalsToDaemon - re-hydrate carries invalid data: ' . get_class($signal->data));
                }
                continue;
            }

            // The access re-decision announcement is addressed to "every worker of this node",
            // which only the master can address - so it is a control frame and deliberately not
            // the WorkerAgentMessageDTO fallback below, which needs an agent to address (HIL-644).
            if ($signalType === SignalTypeConstants::PAGE_ACCESS_REASSESS_USER) {
                if ($signal->data instanceof PageAccessReassessUserSignalData) {
                    $this->sendToDaemon(new WorkerPageAccessReassessMessageDTO($signal->data->userId));
                } else {
                    Logger::error('dispatchQueuedSignalsToDaemon - access re-decision carries invalid data: ' . get_class($signal->data));
                }
                continue;
            }

            // The by-connection announcement takes the same road for the same reason (HIL-652);
            // it is a frame of its own rather than a criterion field, so that a worker holding
            // it never has to establish which of the two questions it was asked.
            if ($signalType === SignalTypeConstants::PAGE_ACCESS_REASSESS_CONNECTIONS) {
                if ($signal->data instanceof PageAccessReassessConnectionsSignalData) {
                    $this->sendToDaemon(
                        new WorkerPageAccessReassessConnectionsMessageDTO($signal->data->acceptKeys),
                    );
                } else {
                    Logger::error('dispatchQueuedSignalsToDaemon - by-connection re-decision carries invalid data: ' . get_class($signal->data));
                }
                continue;
            }

            if ($signal instanceof GroupOperationDispatch) {
                $this->dispatchGroupOperation($signal);
                continue;
            }

            // A group leave-all takes the same road, and its place in this queue is the point:
            // it leaves ahead of the handshake answer and of the joins queued after it, and the
            // master applies it at receipt, so no join that follows can be erased by it (HIL-1284).
            if ($signalType === SignalTypeConstants::GROUP_LEAVE_ALL) {
                if ($signal->data instanceof GroupLeaveAllSignalData) {
                    foreach ($signal->data->acceptKeys as $acceptKey) {
                        $this->daemonClient?->cancelConnectionGroupAttempts($acceptKey, $signal->data->throughMembershipGeneration);
                    }
                    $this->sendToDaemon(new WorkerGroupLeaveAllDTO($signal->data));
                } else {
                    Logger::error('dispatchQueuedSignalsToDaemon - group leave-all carries invalid data: ' . get_class($signal->data));
                }
                continue;
            }

            if ($signalType === SignalTypeConstants::DAEMON_AGENT_RESTART_REQUEST) {
                if (!$signal->data instanceof DaemonAgentRestartRequestSignalData) {
                    throw new LogicException('Agent restart control signal carries an invalid payload');
                }
                if ($signal->signalSource->getSource() !== SignalSource::AGENT
                    || $signal->signalSource->getType() !== $signal->data->replyAgentType
                    || $signal->signalSource->getIndex() !== $signal->data->replyAgentIndex
                ) {
                    throw new LogicException('Agent restart return address differs from its server signal source');
                }
                $this->sendToDaemon(new WorkerAgentRestartRequestDTO($signal->data));
                continue;
            }

            // Protected-mode requests are worker->own-daemon control frames, not agent messages:
            // the initiator agent cannot emit the peer frame itself, so the daemon does it (slice 5d).
            if ($signalType === SignalTypeConstants::PROTECTED_MODE_ENABLE) {
                if ($signal->data instanceof ProtectedModeEnableSignalData) {
                    $this->dispatchProtectedModeRequest($signal->data);
                } else {
                    Logger::error('dispatchQueuedSignalsToDaemon - protected-mode enable carries invalid data: ' . get_class($signal->data));
                }
                continue;
            }
            if ($signalType === SignalTypeConstants::PROTECTED_MODE_DISABLE) {
                if ($signal->data instanceof ProtectedModeDisableSignalData) {
                    $this->dispatchProtectedModeRequest($signal->data);
                } else {
                    Logger::error('dispatchQueuedSignalsToDaemon - protected-mode disable carries invalid data: ' . get_class($signal->data));
                }
                continue;
            }
            if ($signalType === SignalTypeConstants::PROTECTED_MODE_VERIFY) {
                if ($signal->data instanceof ProtectedModeVerifySignalData) {
                    $this->sendWindowRequest($signal->data);
                } else {
                    Logger::error('dispatchQueuedSignalsToDaemon - protected-mode verify carries invalid data: ' . get_class($signal->data));
                }
                continue;
            }
            if ($signalType === SignalTypeConstants::PROTECTED_MODE_PROGRESS) {
                if ($signal->data instanceof ProtectedModeProgressSignalData) {
                    $this->sendWindowRequest($signal->data);
                } else {
                    Logger::error('dispatchQueuedSignalsToDaemon - protected-mode progress carries invalid data: ' . get_class($signal->data));
                }
                continue;
            }
            if ($signalType === SignalTypeConstants::PROTECTED_MODE_PASS) {
                if ($signal->data instanceof ProtectedModePassSignalData) {
                    $this->sendWindowRequest($signal->data);
                } else {
                    Logger::error('dispatchQueuedSignalsToDaemon - protected-mode pass carries invalid data: ' . get_class($signal->data));
                }
                continue;
            }
            if ($signalType === SignalTypeConstants::PROTECTED_MODE_CIRCLE) {
                if ($signal->data instanceof ProtectedModeCircleSignalData) {
                    $this->sendWindowRequest($signal->data);
                } else {
                    Logger::error('dispatchQueuedSignalsToDaemon - protected-mode circle carries invalid data: ' . get_class($signal->data));
                }
                continue;
            }
            if ($signalType === SignalTypeConstants::PROTECTED_MODE_REFREEZE) {
                if ($signal->data instanceof ProtectedModeRefreezeSignalData) {
                    $this->sendWindowRequest($signal->data);
                } else {
                    Logger::error('dispatchQueuedSignalsToDaemon - protected-mode refreeze carries invalid data: ' . get_class($signal->data));
                }
                continue;
            }

            // Worker browser flush signals may be already-addressed WebSocket deliveries.
            // The daemon ignores agentId for WorkerAgentMessageDTO and routes the inner
            // SignalDTO by its signal type and WebSocket target metadata.
            $frame = $this->buildWorkerAgentMessage($signal);
            if ($frame !== null) {
                $this->sendToDaemon($frame, $groupReceipt === null ? null : $groupReceipt->permitsReply(...));
            }
        }
        // The queue is empty, so every write made so far is on the stream: a stop that waited for a
        // debt of its agent's FIFO, paid by now, reports behind it.
        $this->reportStopsPaidUp();
        // The stream took what was queued; committed cells the room now covers are handed on.
        RtOrdinaryAdmission::handOnCommitted();
    }

    /**
     * @param SignalDTO $answer Queued full page answer
     * @return string|PageAnswerEncodingFailure|null IPC bytes or encoding diagnostic, or null if the envelope was held by the probe
     * @throws InvalidFormatException When a probed envelope has invalid assignment fields
     */
    private function encodePageAnswer(SignalDTO $answer): string|PageAnswerEncodingFailure|null
    {
        $frame = $this->buildWorkerAgentMessage($answer);
        if ($frame === null) {
            return null;
        }

        return self::encodePageAnswerFrame($frame);
    }

    /**
     * @param WorkerAgentMessageDTO $frame Final envelope after applying the worker probe
     * @return string|PageAnswerEncodingFailure IPC bytes or the saved diagnostic
     */
    private static function encodePageAnswerFrame(WorkerAgentMessageDTO $frame): string|PageAnswerEncodingFailure
    {
        try {
            $line = WorkerDaemonClient::encodeLine($frame);
        } catch (Throwable) {
            return new PageAnswerEncodingFailure('exception during JSON encoding');
        }

        return $line === WorkerAgentMessageDTO::JSON_ENCODING_FAILURE . "\n" ? new PageAnswerEncodingFailure(json_last_error_msg()) : $line;
    }

    /**
     * @param WorkerDaemonClient $client Current IPC writer at the failed frame's turn
     * @param SignalRouter $router Router holding the original answer
     * @param SignalDTO $signal Original answer and its admission
     * @param PageAnswerEncodingFailure $failure Diagnostic saved when the answer was packed
     * @throws InvalidArgumentException When the subscription error signal cannot be named
     * @throws InvalidFormatException When a probed envelope has invalid assignment fields
     * @throws Throwable When the original signal's admission callback fails
     */
    private function writePageAnswerEncodingRefusal(
        WorkerDaemonClient $client,
        SignalRouter $router,
        SignalDTO $signal,
        PageAnswerEncodingFailure $failure,
    ): void {
        $refusal = $router->refusePageAnswerEncoding($signal, $failure->reason);
        if ($refusal !== null) {
            $frame = $this->buildWorkerAgentMessage($refusal);
            if ($frame !== null) {
                $client->send($frame);
            }
        }
    }

    /**
     * Gives a socket-addressed browser signal its turn in the RT stream: behind the turn already holding
     * that socket, or, when its producer asked for one ({@see SignalRouter::leavesInRtTurn()}), behind the
     * writes streamed before it. The socket's next answers wait behind it. With nothing ahead, the frame
     * is written at once.
     *
     * A page answer attempt takes one outgoing turn for its entire frame sequence so its
     * decision, consequences, and FIFO frames run atomically when the turn arrives.
     *
     * @param SignalRouter $router Router that owns the signal and its page answer state
     * @param SignalDTO $signal Dequeued WS_USER signal whose socket waits in turn, or which asked for a turn itself
     * @param string $orderKey Socket order key this signal waits under
     * @throws InvalidFormatException When a probed envelope has invalid assignment fields
     */
    private function deferSocketSignal(SignalRouter $router, SignalDTO $signal, string $orderKey): void
    {
        $stream = $this->rtSyncStream;
        if ($stream === null) {
            return;
        }
        $frame = $this->buildWorkerAgentMessage($signal);
        if ($frame === null) {
            return;
        }

        // (a) Companion frame of an undecided page answer attempt.
        $companion = $router->pageAnswerCompanionAttempt($signal);
        if ($companion !== null && !$companion->isDecided()) {
            if (!$companion->hasAcceptedResponse()) {
                $router->isSignalApplicable($signal);

                return;
            }
            $attemptId = spl_object_id($companion);
            $deferred = $this->deferredPageAnswers[$attemptId] ??= new DeferredPageAnswer($router, $companion, $orderKey);
            $deferred->frames[] = [$signal, $frame];

            return;
        }

        // (b) Main frame of a page answer attempt: schedule one turn for the whole attempt.
        $attempt = $router->pageAnswerExitAttempt($signal);
        if ($attempt !== null) {
            $attemptId = spl_object_id($attempt);
            $deferred = $this->deferredPageAnswers[$attemptId] ??= new DeferredPageAnswer($router, $attempt, $orderKey);
            $deferred->mainSignal = $signal;
            $deferred->frames[] = [$signal, $frame];
            $deferred->scheduled = true;
            $this->waitingInTurn[$orderKey] = ($this->waitingInTurn[$orderKey] ?? 0) + 1;
            $client = $this->daemonClient;
            $stream->writeInTurn(
                function () use ($router, $deferred, $attemptId, $orderKey, $signal, $frame, $client, $stream): void {
                    $this->decrementWaitingInTurn($orderKey);
                    if ($deferred->settled) {
                        return;
                    }
                    $deferred->settled = true;
                    unset($this->deferredPageAnswers[$attemptId]);
                    if ($client === null || !$this->isDeferredSocketTurnCurrent($router, $client, $stream)) {
                        $router->rejectPageAnswerExit($signal);

                        return;
                    }
                    if ($router->isFullPageResponse($signal)) {
                        $this->writeDeferredPageResponse($router, $client, $stream, $signal, $frame, $deferred->frames);

                        return;
                    }
                    $router->decidePageAnswerExit($signal);
                    if (!$router->isSignalApplicable($signal)) {
                        return;
                    }
                    foreach ($deferred->frames as [$queuedSignal, $queuedFrame]) {
                        if ($queuedSignal === $signal || $router->isSignalApplicable($queuedSignal)) {
                            $client->send($queuedFrame);
                        }
                    }
                },
                unwritten: function () use ($router, $deferred, $attemptId, $orderKey, $signal, $stream): void {
                    if ($deferred->settled) {
                        return;
                    }
                    $deferred->settled = true;
                    unset($this->deferredPageAnswers[$attemptId]);
                    if ($this->rtSyncStream === $stream) {
                        $this->decrementWaitingInTurn($orderKey);
                    }
                    $router->rejectPageAnswerExit($signal);
                },
            );

            return;
        }

        // (c) Any other deferred WS_USER frame for this socket (independent, behind-guarded, or bare page_response).
        $this->waitingInTurn[$orderKey] = ($this->waitingInTurn[$orderKey] ?? 0) + 1;
        $client = $this->daemonClient;
        $stream->writeInTurn(
            function () use ($router, $orderKey, $signal, $frame, $client, $stream): void {
                $this->decrementWaitingInTurn($orderKey);
                $fullResponse = $router->isFullPageResponse($signal);
                if ($client === null || !$this->isDeferredSocketTurnCurrent($router, $client, $stream)) {
                    if ($fullResponse) {
                        $router->rejectPageAnswerExit($signal);
                    }
                    return;
                }
                if ($fullResponse) {
                    $this->writeDeferredPageResponse($router, $client, $stream, $signal, $frame, [[$signal, $frame]]);

                    return;
                }
                $router->decidePageAnswerExit($signal);
                if ($router->isSignalApplicable($signal)) {
                    $client->send($frame);
                }
            },
            unwritten: function () use ($router, $orderKey, $signal, $stream): void {
                if ($this->rtSyncStream === $stream) {
                    $this->decrementWaitingInTurn($orderKey);
                }
                if ($router->isFullPageResponse($signal)) {
                    $router->rejectPageAnswerExit($signal);
                }
            },
        );
    }

    /**
     * @param SignalRouter $router Router holding the original socket signal
     * @param WorkerDaemonClient $client Client that scheduled the write
     * @param RtSyncStreamChannel $stream Stream that scheduled the write
     * @return bool Whether the original worker link still owns the turn
     */
    private function isDeferredSocketTurnCurrent(SignalRouter $router, WorkerDaemonClient $client, RtSyncStreamChannel $stream): bool
    {
        return !$this->cleaningUp && $this->rtSyncStream === $stream && Hilos::$sr === $router
            && $this->daemonClient === $client && $client->isConnected();
    }

    /**
     * Packs the whole page before any frame of its attempt or consequence leaves. Each companion
     * is packed only when admitted at its position in the FIFO. If packing throws, the turn skips
     * that companion and continues writing the remaining frames.
     * A refusal takes this same turn, ahead of any already queued delivery completion.
     *
     * @param SignalRouter $router Router holding the original admission and page debt
     * @param WorkerDaemonClient $client Client that scheduled the write
     * @param RtSyncStreamChannel $stream Stream that scheduled the write
     * @param SignalDTO $answer Main frame of the attempt or a standalone full response
     * @param WorkerAgentMessageDTO $answerFrame Final IPC envelope of the full response
     * @param list<array{SignalDTO, WorkerAgentMessageDTO}> $frames Original sequence of probed envelopes
     * @throws InvalidArgumentException When the subscription error signal cannot be named
     * @throws InvalidFormatException When a probed refusal has invalid assignment fields
     * @throws Throwable When the original admission callback or a consequence of the page answer fails
     */
    private function writeDeferredPageResponse(
        SignalRouter $router,
        WorkerDaemonClient $client,
        RtSyncStreamChannel $stream,
        SignalDTO $answer,
        WorkerAgentMessageDTO $answerFrame,
        array $frames,
    ): void {
        if (!$router->matchesPageResponseDelivery($answer) || !$router->isSignalApplicable($answer)) {
            $router->rejectPageAnswerExit($answer);

            return;
        }

        $line = self::encodePageAnswerFrame($answerFrame);

        // Serialization may call application code. The original turn and address still have to hold.
        if (!$this->isDeferredSocketTurnCurrent($router, $client, $stream) || !$router->matchesPageResponseDelivery($answer)) {
            $router->rejectPageAnswerExit($answer);

            return;
        }
        if ($line instanceof PageAnswerEncodingFailure) {
            $this->writePageAnswerEncodingRefusal($client, $router, $answer, $line);

            return;
        }

        $router->decidePageAnswerExit($answer);
        if (!$router->isSignalApplicable($answer)) {
            return;
        }
        foreach ($frames as [$signal, $frame]) {
            if ($signal === $answer) {
                $client->sendEncodedLine($line);
                continue;
            }
            if (!$router->isSignalApplicable($signal)) {
                continue;
            }
            try {
                $companionLine = WorkerDaemonClient::encodeLine($frame);
            } catch (Throwable) {
                continue;
            }
            $client->sendEncodedLine($companionLine);
        }
    }

    /**
     * Builds the worker-to-daemon agent message frame for a queued signal, applying the test probe.
     *
     * @param SignalDTO $signal Queued signal to wrap for the daemon
     * @return ?WorkerAgentMessageDTO Outgoing frame, or null while held by the account-operation probe
     * @throws InvalidFormatException When a probed account-operation envelope has invalid assignment fields
     */
    private function buildWorkerAgentMessage(SignalDTO $signal): ?WorkerAgentMessageDTO
    {
        $agentType = $signal->signalSource->getType();
        $agentIndex = $signal->signalSource->getIndex();
        // An unaddressed message is the normal case here, not a missing value:
        // BrowserContext flushes carry SignalSource::WORKER with no agent type,
        // so the message carries no agent id at all rather than an empty one.
        $agentId = $this->agentManager->buildAgentId($agentType, $agentIndex);

        return $this->accountOperationProbe->intercept(
            new WorkerAgentMessageDTO($agentId, $signal, $signal->localSend?->sendId, $signal->localSend?->reportDone ?? false),
            $agentId === null ? null : $this->agentManager->getAgent($agentId),
        );
    }

    /**
     * Decrements the pending turn counter for one order key, removing the key at zero.
     *
     * @param string $orderKey Agent or socket order key ({@see self::orderKeyOf()})
     */
    private function decrementWaitingInTurn(string $orderKey): void
    {
        if (isset($this->waitingInTurn[$orderKey]) && --$this->waitingInTurn[$orderKey] === 0) {
            unset($this->waitingInTurn[$orderKey]);
        }
    }

    /**
     * Creates the agent manager used by this worker.
     *
     * @return AgentManager Agent manager instance
     */
    abstract protected function createAgentManager(): AgentManager;

    /**
     * Returns this worker's manager name for shared logging.
     *
     * @return string Worker manager name
     */
    protected function getManagerName(): string
    {
        return "Worker #{$this->workerIndex}";
    }

    /**
     * Logs a stamped worker error to its stdout and stderr pipes, as the master does.
     *
     * @param string $message Error message
     */
    protected function logError(string $message): void
    {
        Logger::error($message);
    }

    /**
     * Logs a stamped worker exception to its stdout and stderr pipes, as the master does.
     *
     * @param string $message Exception message
     */
    protected function logException(string $message): void
    {
        Logger::error($message);
    }

    /**
     * Logs a stamped worker shutdown line to its stdout and stderr pipes, as the master does.
     *
     * @param string $message Shutdown message
     */
    protected function logShutdown(string $message): void
    {
        Logger::error($message);
    }

    /**
     * Requests worker-loop exit after a PHP error.
     *
     * The main loop performs normal cleanup after the flag is set.
     */
    protected function onError(): void
    {
        $this->shouldExit = true;
    }

    /**
     * Requests worker-loop exit after an uncaught exception.
     *
     * The main loop performs normal cleanup after the flag is set.
     */
    protected function onException(): void
    {
        $this->shouldExit = true;
    }

    /**
     * Requests worker-loop exit after a fatal shutdown.
     *
     * The main loop performs normal cleanup after the flag is set.
     */
    protected function onShutdown(): void
    {
        $this->shouldExit = true;
    }

    /**
     * Handles a shutdown signal after the base manager sets the exit flag.
     *
     * Only this hook means the master requested an orderly exit. Error, restart, lost-link and
     * orphan exits leave their agents for the master's worker-loss path.
     */
    protected function onShutdownSignal(): void
    {
        $this->leavingOnStopSignal = true;
    }

    /**
     * Handles a restart signal after the base manager sets the exit flag.
     *
     * The base worker does not need extra signal-specific work.
     */
    protected function onRestartSignal(): void
    {
        // Worker-specific restart logic (none needed)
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
     * Control only: released envelopes use the ordinary sender, outside the capture drain.
     *
     * @param WorkerTestAccountOperationProbeDTO $message Independently gated local probe request
     * @throws InvalidFormatException When the acknowledgement cannot represent its correlation or outcome
     */
    private function handleTestAccountOperationProbe(WorkerTestAccountOperationProbeDTO $message): void
    {
        $state = null;
        $error = null;
        $profileSubscribed = null;
        try {
            if (!NonProductionGate::admitted()) {
                throw new InvalidFormatException(TestOnlyCommandOnProductionException::message(CliCommands::ACCOUNT_TEST_OPERATION_PROBE));
            }
            $request = $message->request;
            $source = $this->agentManager->getAgent($request->agentId);
            // release must see absence itself: it discards a held envelope whose original source died.
            if ($request->action !== AccountOperationProbeAction::Release && $source === null) {
                throw new InvalidFormatException("No agent {$request->agentId} runs on this worker.");
            }
            switch ($request->action) {
                case AccountOperationProbeAction::Arm:
                    $this->accountOperationProbe->arm($request, $source);
                    break;
                case AccountOperationProbeAction::Release:
                    $this->sendToDaemon($this->accountOperationProbe->release($request->agentId, $source));
                    break;
                case AccountOperationProbeAction::Replay:
                    foreach ($this->accountOperationProbe->replay($request, $source) as $frame) {
                        $send = Hilos::$sr->numberAgentSend($frame->signal, $source);
                        $this->sendToDaemon(new WorkerAgentMessageDTO($frame->agentId, $frame->signal, $send->sendId, $send->reportDone));
                    }
                    break;
                case AccountOperationProbeAction::Discard:
                    $this->accountOperationProbe->discard();
                    break;
                case AccountOperationProbeAction::Clear:
                    $this->accountOperationProbe->clear();
                    break;
                case AccountOperationProbeAction::ExpireIdle:
                    $this->expireAccountOperationProbeIdle($request, $source);
                    break;
                case AccountOperationProbeAction::Inspect:
                    if ($source->getType() === HilosAgentType::HILOS_USER && Hilos::$sr !== null) {
                        $profileSubscribed = $this->accountOperationProbe->profileSubscribed(Hilos::$sr, $source);
                    }
                    break;
            }
            $state = $this->accountOperationProbe->inspect($profileSubscribed);
        } catch (InvalidFormatException $failure) {
            $error = $failure->getMessage();
        } catch (Throwable) {
            $error = 'The local account operation probe could not complete the request.';
        }
        $this->sendToDaemon(new WorkerTestAccountOperationProbedDTO($message->correlationId, $error === null, $state, $error));
    }

    /**
     * Ages only the existing personal source; the next ordinary tick decides whether it may stop.
     *
     * @param AccountOperationProbeRequest $request Source to age
     * @param AgentInterface $source Current local incarnation
     * @throws InvalidFormatException When the source is not a personal instance with declared idle expiry
     */
    private function expireAccountOperationProbeIdle(AccountOperationProbeRequest $request, AgentInterface $source): void
    {
        $id = AgentId::fromId($request->agentId);
        $timeout = AgentRegistry::idleTimeout(Hilos::appClass()::AGENTS[$source->getType()] ?? null);
        if ($id->type !== HilosAgentType::HILOS_USER || $source->getType() !== HilosAgentType::HILOS_USER
            || $id->index === null || !ctype_digit($id->index) || (int)$id->index <= 0 || $timeout === null) {
            throw new InvalidFormatException('expire-idle requires an existing local personal agent with a declared idle timeout');
        }
        $this->agentIdleTracker->noteAddressed($request->agentId, $this->waitTime() - $timeout);
    }

    /**
     * This control frame does no agent work and enters no receipt or restore barrier.
     *
     * @param WorkerTestOrmForgetDTO $request Master request to answer once
     * @throws HilosException When the acknowledgement refuses its correlation or outcome
     */
    private function handleTestOrmForget(WorkerTestOrmForgetDTO $request): void
    {
        $error = null;
        try {
            if (!NonProductionGate::admitted()) {
                $error = TestOnlyCommandOnProductionException::message(CliCommands::ORM_TEST_FORGET);
            } elseif (Hilos::$db === null) {
                $error = OrmTestConstants::NO_CONTEXT;
            } elseif (Database::hasOpenTransactions()) {
                $error = OrmTestConstants::OPEN_TRANSACTIONS;
            } else {
                Hilos::$db->forgetLoadedDataForTest();
            }
        } catch (Throwable $failure) {
            $error = $failure->getMessage();
            if ($error === '') {
                $error = 'ORM forget failed';
            }
        }
        $this->sendToDaemon(new WorkerTestOrmForgottenDTO($request->correlationId, $error === null, $error));
    }

    /**
     * Arms the named cron rule of an agent on this worker for test:cron:fire, or answers why it cannot.
     *
     * The gate is asked again here, on the process that holds the agent. An armed rule is answered
     * for after the agent's tick in which it fired ({@see collectFiredCronRules()}), or once the
     * agent stops first ({@see refuseCronFireWaits()}).
     *
     * @param WorkerTestCronFireDTO $request Master request to answer once
     * @throws HilosException When the acknowledgement refuses its correlation or outcome
     */
    private function handleTestCronFire(WorkerTestCronFireDTO $request): void
    {
        try {
            $agent = $this->agentManager->getAgent($request->agentId);
            if (!NonProductionGate::admitted()) {
                $error = TestOnlyCommandOnProductionException::message(CliCommands::CRON_TEST_FIRE);
            } elseif ($agent === null) {
                $error = "No agent {$request->agentId} runs on this worker.";
            } else {
                $rule = $agent instanceof AbstractAgent ? $agent->armCronRuleForTest($request->ruleName) : null;
                if ($rule !== null) {
                    $this->cronFireWaits[$request->agentId][$request->correlationId] = $rule;
                    return;
                }
                $error = "Agent {$request->agentId} holds no cron rule {$request->ruleName}.";
            }
        } catch (Throwable $failure) {
            $error = $failure->getMessage();
            if ($error === '') {
                $error = "Agent {$request->agentId} could not arm cron rule {$request->ruleName}.";
            }
        }
        $this->sendCronFired(new WorkerTestCronFiredDTO($request->correlationId, false, null, $error));
    }

    /**
     * Takes every armed rule of this agent that its tick has fired, to be answered after this pass's signals.
     *
     * Called after the agent's cron report, which is queued as a signal: the outcome waits for
     * {@see sendCronFiredAcks()}, so the report leaves first.
     *
     * @param string $agentId Agent whose tick has just run
     * @throws InvalidFormatException When a fired rule carries no moment of its run
     */
    private function collectFiredCronRules(string $agentId): void
    {
        foreach ($this->cronFireWaits[$agentId] ?? [] as $correlationId => $rule) {
            if ($rule->isArmedForNextCheck()) {
                continue;
            }
            unset($this->cronFireWaits[$agentId][$correlationId]);
            $this->cronFiredAcks[] = new WorkerTestCronFiredDTO(
                (string)$correlationId,
                true,
                $rule->lastFiredAt === null ? null : $rule->lastFiredAt * TimeConstants::MS_PER_SECOND,
                null,
            );
        }
        if (($this->cronFireWaits[$agentId] ?? null) === []) {
            unset($this->cronFireWaits[$agentId]);
        }
    }

    /** Sends the outcomes of the rules fired in this pass, behind the signals the pass dispatched. */
    private function sendCronFiredAcks(): void
    {
        $acks = $this->cronFiredAcks;
        $this->cronFiredAcks = [];
        foreach ($acks as $ack) {
            $this->sendCronFired($ack);
        }
    }

    /**
     * Answers every armed rule of a stopping agent that has not fired yet.
     *
     * @param string $agentId Agent being stopped
     * @throws InvalidFormatException When a refusal cannot be built for a pending correlation
     */
    private function refuseCronFireWaits(string $agentId): void
    {
        $waits = $this->cronFireWaits[$agentId] ?? [];
        unset($this->cronFireWaits[$agentId]);
        foreach (array_keys($waits) as $correlationId) {
            $this->sendCronFired(
                new WorkerTestCronFiredDTO((string)$correlationId, false, null, "Agent {$agentId} stopped before the rule fired."),
            );
        }
    }

    /**
     * Applies a pause mutation and answers immediately, without ticking or reporting cron.
     *
     * @param WorkerTestCronScheduleDTO $request Master's schedule request
     * @throws InvalidFormatException When the acknowledgement cannot represent the outcome
     */
    private function handleTestCronSchedule(WorkerTestCronScheduleDTO $request): void
    {
        $error = null;
        try {
            $agent = $this->agentManager->getAgent($request->agentId);
            if (!NonProductionGate::admitted()) {
                $error = TestOnlyCommandOnProductionException::message(
                    $request->operation === CronScheduleTestOperation::Pause ? CliCommands::CRON_TEST_PAUSE : CliCommands::CRON_TEST_CANCEL_PAUSE,
                );
            } elseif ($agent === null) {
                $error = "No agent {$request->agentId} runs on this worker.";
            } elseif (!$agent instanceof AbstractAgent) {
                $error = "Agent {$request->agentId} holds no cron rule {$request->ruleName}.";
            } else {
                $agent->changeCronScheduleForTest($request->ruleName, $request->operation, $request->pauseId);
            }
        } catch (Throwable $failure) {
            $error = $failure->getMessage();
            if ($error === '') {
                $error = "Agent {$request->agentId} could not change cron schedule {$request->ruleName}.";
            }
        }
        if ($this->daemonClient !== null && $this->daemonClient->isConnected()) {
            $this->sendToDaemon(new WorkerTestCronScheduleResultDTO($request->correlationId, $error === null, $error));
        }
    }

    /** @param WorkerTestCronFiredDTO $ack Outcome to send, dropped when the master link is gone */
    private function sendCronFired(WorkerTestCronFiredDTO $ack): void
    {
        if ($this->daemonClient === null || !$this->daemonClient->isConnected()) {
            return;
        }
        $this->sendToDaemon($ack);
    }
}
