<?php

declare(strict_types=1);

namespace Hilos\Socket\Client;

use Hilos\Constants\HilosAgentType;
use Hilos\Socket\Worker\DTO\VisitClaimOutcomeDTO;
use Hilos\Socket\Worker\DTO\WorkerVisitClaimDTO;
use Hilos\Socket\Worker\DTO\WorkerVisitSettledDTO;
use Hilos\Core\Analytics\VisitRestore;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Peer\Session\PeerAfterHold;
use Hilos\Core\Daemon\MaintenanceSubscribeHold;
use Hilos\Core\Daemon\RtReplicaFreezeVisit;
use Hilos\Core\Daemon\ConnectionOrderWrite;
use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Core\Daemon\SignalHoldIndex;
use Hilos\Core\Daemon\WorkerGroupAttempt;
use Hilos\Core\Daemon\WorkerGroupSnapshotTurn;
use Hilos\Core\Daemon\MasterHeartbeat;
use Hilos\Socket\Worker\DTO\WorkerPingDTO;
use Hilos\Socket\Worker\DTO\WorkerPongDTO;
use Hilos\Socket\Worker\DTO\WorkerLongOperationDTO;
use Hilos\Socket\Worker\WorkerBusy;
use Hilos\Socket\Worker\WorkerSilenceWatch;
use Hilos\Cluster\Peer\Topic\FreezePayloadRetirement;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Cluster\Peer\Topic\ConnectionsApplied;
use Hilos\Cluster\Peer\Topic\ConnectionsGroupOperation;
use Hilos\Cluster\Peer\Topic\ConnectionsGroupRequest;
use Hilos\Cluster\Peer\Topic\ConnectionsOrder;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Daemon\PeerGroupRequestSource;
use Hilos\Core\Daemon\PeerPageOpening;
use Hilos\Cluster\Peer\Topic\ConnectionsOrderKind;
use Hilos\Cluster\Peer\Topic\FreezeCircle;
use Hilos\Cluster\Peer\Topic\FreezeJsonScan;
use Hilos\ProtectedMode\FreezeWindowReassessment;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\RtPreparedDraft;
use Hilos\Runtime\RtRowValues;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeCircleDTO;
use Hilos\Socket\Worker\WorkerCircleInput;
use Closure;
use Generator;
use Hilos\Constants\AgentConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Socket\Exception\SocketTlsHandshakeException;
use Hilos\Socket\Exception\Base\MessageTooLongException;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;
use Hilos\Constants\WorkerConstants;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Core\Agent\AgentId;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Agent\Exception\AgentDaemonCreationFailedException;
use Hilos\Core\Agent\Exception\AgentDaemonNotRegisteredException;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\RtCopyConfirmation;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\LocalAgentSignalSend;
use Hilos\Core\Router\SignalDelivery;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Cluster\Exception\ClusterConfigurationException;
use Hilos\Cluster\Exception\ClusterDisabledException;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Core\Source\SourceChange;
use Hilos\Database\ReHydrateRound;
use Hilos\Environment\Exception\EnvException;
use Hilos\Files\Upload\UploadMemoryPoolSink;
use Hilos\Files\Upload\UploadMemoryDeliverySink;
use Hilos\Files\Upload\UploadWorkerWrite;
use Hilos\Log\LogWriteLevelApplier;
use Hilos\ProtectedMode\DTO\ProtectedModePassSignalData;
use Hilos\Database\Database;
use Hilos\ProtectedMode\ProtectedModeWorkerDispatch;
use Hilos\ProtectedMode\ProtectedModeRequestOutcome;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeReadyDTO;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Runtime\RtStaleness;
use Hilos\Runtime\Snapshot\RtSnapshotScope;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Runtime\Stream\RtSyncStreamFrame;
use Hilos\Runtime\Stream\RtSyncStreamOperation;
use Hilos\Runtime\Stream\RtWorkerThawCapture;
use Hilos\Socket\Client\Interface\WorkerClientInterface;
use Hilos\ProtectedMode\ClusterProtectedMode;
use Hilos\ProtectedMode\StandaloneProtectedMode;
use Hilos\ProtectedMode\StandaloneWindowAccess;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusal;
use Hilos\Socket\SocketException;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\WebSocket\DTO\HandshakeResponseSignalData;
use Hilos\Socket\WebSocket\DTO\WebSocketCloseSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUnsubscribeSignalDTO;
use Hilos\Socket\Worker\DTO\AgentStartDTO;
use Hilos\Socket\Worker\DTO\AgentStopDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\ProtectedModeRequestOutcomeDTO;
use Hilos\Socket\Worker\DTO\ProtectedModeWindowOutcomeDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentSignalOutcomeDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStartedDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStartFailedDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStoppedDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentRestartRequestDTO;
use Hilos\Socket\Worker\DTO\DbReHydrateCompleteDTO;
use Hilos\Socket\Worker\DTO\WorkerDbReHydratedDTO;
use Hilos\Socket\Worker\DTO\WorkerDbReHydrateMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbInterestReadyMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncClearedMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncCreatedMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncDeletedMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncMessageInterface;
use Hilos\Socket\Worker\DTO\WorkerDbSyncUpdatedMessageDTO;
use Hilos\Socket\Worker\DTO\GroupOperationResultDTO;
use Hilos\Socket\Worker\DTO\DaemonGroupAdmissionCanceledDTO;
use Hilos\Socket\Worker\DTO\WorkerGroupJoinDTO;
use Hilos\Socket\Worker\DTO\WorkerGroupLeaveAllDTO;
use Hilos\Socket\Worker\DTO\WorkerGroupOperationDTO;
use Hilos\Socket\Worker\DTO\WorkerLogWriteLevelDTO;
use Hilos\Socket\Worker\DTO\WorkerPageAccessReassessConnectionsMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerPageAccessReassessMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeDisableDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeEnableDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeRequestDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeSettingsDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeWindowRequestDTO;
use Hilos\Socket\Worker\DTO\WorkerRegisterDTO;
use Hilos\Socket\Worker\DTO\WorkerRegisteredDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSnapshotRequestDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSourceRegisteredDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSourceReleasedDTO;
use Hilos\Socket\Worker\DTO\WorkerRtStalenessMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSyncStreamDTO;
use Hilos\Socket\Worker\DTO\WorkerSourceInterestDTO;
use Hilos\Socket\Worker\DTO\WorkerUploadConsumedDTO;
use Hilos\Socket\Worker\DTO\WorkerUploadSettingsDTO;
use Hilos\Socket\Worker\DTO\WorkerDeliverySettingsDTO;
use Hilos\Socket\Worker\WorkerCircleWork;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Socket\WebSocket\Delivery\DeliverySettingsSink;
use Hilos\Utils\LogLevel;
use Hilos\Utils\Logger;
use Hilos\Socket\Worker\DTO\WorkerTestCronFiredDTO;
use Hilos\Socket\Worker\DTO\WorkerTestAccountOperationProbedDTO;
use Hilos\Socket\Worker\DTO\WorkerTestCronScheduleResultDTO;
use Hilos\Socket\Worker\DTO\WorkerTestOrmForgottenDTO;
use LogicException as NativeLogicException;
use SplQueue;
use SplStack;
use Random\RandomException;
use Throwable;
use WeakMap;
use WeakReference;

/**
 * WorkerClient - Represents a single worker connection.
 *
 * Handles reading messages from workers and writing responses.
 * Created by WorkerServer when accepting new worker connections.
 */
class WorkerClient extends AbstractClient implements WorkerClientInterface
{
    /** Rows carried by one prepared ordinary freeze notice. */
    private const int RT_FREEZE_ROWS_PER_PORTION = 32;

    /** Typical encoded identity bytes held by one prepared notice. */
    private const int RT_FREEZE_BYTES_PER_PORTION = 4096;

    /** Worst-case JSON escaping cost per byte of an identity. */
    private const int RT_FREEZE_ESCAPED_BYTES_PER_ID_BYTE = 6;

    private const string CIRCLE_SENDER_PENDING = 'an unread circle initiator';

    /** Prefix of an agent among the names held frames keep their order under ({@see self::orderKeyOf()}). */
    private const string ORDER_OF_AGENT = 'agent ';

    /** Prefix of a socket among the names held frames keep their order under ({@see self::orderKeyOf()}). */
    private const string ORDER_OF_SOCKET = 'socket ';

    /** @var int Worker index */
    private int $workerIndex = 0;

    /** @var bool Whether worker is monopolistic */
    private bool $isMonopolistic = false;

    /** @var bool Whether worker is registered */
    private bool $isRegistered = false;

    /** Framework-first: the accepted launch identifies this socket's process only on its own master. */
    private int $registrationLaunch;

    /** Last announcement actually queued on this connection, whether by registration or the physical delivery visit. */
    private ?int $lastReHydrateRoundSent = null;

    /** A late registration's admission waits for this channel's positive answer to the latest announcement it received. */
    private ?int $registrationDbReHydrateRound = null;

    /**
     * Number of the last interest report the worker sent on this link, zero before its first: a snapshot this
     * master sends the worker of a collection it reads is marked with the report it answers
     * ({@see self::handleWorkerRtSnapshotRequestMessage()}). Framework-first: process-local state of this link
     * instance, as the worker's own count is of its connection; nothing else reads it, and it ends with the link.
     */
    private int $sourceInterestNumber = 0;
    /** @var array<string, int> First report of each uninterrupted RT subscription on this link */
    private array $rtInterestSince = [];

    /** Framework-first: the pulse and allowance belong to this connection in its master's process. */
    private WorkerSilenceWatch $silence;
    private ?EventLoopTimer $pulseTimer = null;
    private ?float $pulseArmedAt = null;
    private bool $pulseDue = false;

    /** Bytes prepended from the RT hold whose frames have already been counted as received. */
    private int $replayedBytes = 0;
    /** @var ?array{string, ?WorkerProtectedModeCircleDTO} Fresh part ordered behind the returned RT prefix */
    private ?array $deferredCirclePart = null;

    /**
     * Whether this link has closed: from then on its stream hands the dispatch nothing, and an operation whose parts it
     * took and had not read through by then is refused ({@see self::rtSyncStream()}). Framework-first: process-local
     * state of this link instance; nothing else reads it, and it ends with the link.
     */
    private bool $linkClosed = false;

    /** The original roster and delivery cohort have already been handed off, possibly before native detach. */
    private bool $rosterClosed = false;

    /** The pool retires this child once its connection has delivered the accepted IPC prefix. */
    public private(set) bool $processFailed = false;

    /** @var AgentManagerDaemon Agent manager daemon instance */
    private AgentManagerDaemon $agentManager;

    /** @var float Connection acceptance in monotonic seconds */
    private float $connectTime;

    /** @var float Registration timeout in seconds */
    private float $registrationTimeout = 10.0;

    private ?EventLoopTimer $registrationTimer = null;

    private bool $registrationDue = false;

    private int $stopSequence = 0;

    /** @var array<string, int> Current stop order by agent address on this link */
    private array $stopsAwaitingReport = [];

    /** @var array<int, AgentDaemonInterface> Exact execution kept until its numbered stop report */
    private array $groupOwnersAwaitingStop = [];

    /** @var array<int, string> Stop reports still due on this link after a failed start settled their orders */
    private array $stopsSettledByFailedStart = [];

    /** @var array<string, WorkerRestartPageMirrors> In-place restarts on this link */
    private array $restartPageMirrors = [];

    /** @var array<string, array<int, WorkerRestartPageMirrors>> Discards awaiting their IPC delimiter by agent and stop */
    private array $discardingRestartPageMirrors = [];

    /** @var array<string, array<string, array<string, PeerPageOpening>>> Openings by agent, socket and publisher/page/token tuple */
    private array $peerPageOpenings = [];

    /** @var array<string, ?PlacementId> Outstanding starts sent on this exact connection */
    private array $startsAwaitingReport = [];

    private ?WorkerVisitDispatch $visitDispatch = null;
    private ?EventLoopTimer $visitTimer = null;
    private int $lastVisitRequest = 0;

    /** @var ?Closure(): void Physical stop proof survives settlement and sending the stop order */
    private ?Closure $visitStopped = null;

    /** The production master supplies the same pool sink to both transport servers. */
    private ?UploadMemoryPoolSink $uploadMemoryPoolSink = null;

    /** Master-owned receiver for delivery window reports. */
    private ?DeliverySettingsSink $deliverySettingsSink = null;
    /** The ordinary RT stream of this link instance */
    private ?RtSyncStreamChannel $rtSyncStream = null;
    /** @var ?Closure(RtSyncStreamChannel, ?SignalDispatch): void The master's pass this link's stream is pumped on; null pumps at once */
    private ?Closure $rtSyncStreamWake = null;
    /** @var ?Closure(int, string, list<string>, ?float, ?SignalDispatch): void The master's mark of rows this link's stream holds */
    private ?Closure $rtSyncStreamHold = null;
    /**
     * Frames waiting for the stream to read the parts it took, in arrival order, each with the newline that ends it:
     * the signals to agents, the access re-decisions of pages, the agents' command replies, releases of RT sources and
     * stop reports, the responses to browsers' handshakes, and the reports of an agent's start or stop and the answers
     * to a socket behind them ({@see self::waitsForRtSyncStream()})
     */
    private string $heldForRtSyncStream = '';

    /**
     * @var array<int, Closure(): void> Confirmed sends in the RT hold or its replay prefix, until ingress.
     *      Only this IPC can finish them. Retain the correlation without another copy of their payloads.
     */
    private array $heldAgentSends = [];

    /**
     * Revocations reserved for browser admissions still on this IPC.
     * @var array<string, array{ConnectionsGroupRequest, AgentDaemonInterface, ?PeerGroupRequestSource}>
     */
    private array $browserGroupAdmissions = [];

    /** @var array<int, ConnectionsGroupRequest|WorkerGroupAttempt> Live group work in original IPC admission order */
    private array $groupAttemptSlots = [];

    /** @var array<string, int> Position of the original browser admission */
    private array $browserGroupSlots = [];

    private ?SignalHoldIndex $groupAttemptIndex = null;

    private int $lastGroupAttemptSlot = 0;

    /** Largest window request number admitted on this connection, including requests waiting for RT. */
    private int $lastWindowRequestId = 0;

    /** Last enable or disable admitted on this connection. */
    private int $lastProtectedModeRequestId = 0;

    /** @var array<int, string> Pending window request numbers and sender identities */
    private array $activeWindowRequests = [];

    /** @var array<int, Closure(): void> Wakeups and deadline handles owned by local pass requests */
    private array $standalonePassDepartures = [];

    /** @var array<int, WorkerCircleInput> Accepted photographs, including those still behind RT */
    private array $circleInputs = [];

    private ?EventLoop $circleLoop = null;
    private bool $circlePartPending = false;


    /** @var array<int, array{ProtectedModeWindowOutcomeDTO, string}> Outcomes and senders by the byte ending each line */
    private array $windowOutcomeWrites = [];

    /** @var ?Closure(): void A decoded send interrupted by a read failure, until the reader closes or resumes this IPC. */
    private ?Closure $interruptedAgentSend = null;

    /**
     * @var array<string, true> The agents whose start or stop a held frame reports and the sockets a held answer is
     *      addressed to ({@see self::orderKeyOf()}), until the held frames are parsed again. Framework-first:
     *      process-local bookkeeping of this link instance, as the held frames it names are; nothing else reads it,
     *      and it ends with the link.
     */
    private array $heldOrderKeys = [];
    /**
     * @var array<string, int> Frames naming each agent that wait for their turn behind this link's stream, until
     *      written ({@see self::sendInTurn()}); the stream is this link instance's, so the count ends with it
     */
    private array $waitingInTurn = [];

    /** @var array<int, Closure(): void> Browser replies for actions this link has yet to hand to its byte writer */
    private array $unwrittenActionTurns = [];

    /**
     * @var array<int, array{string, Closure(): bool, Closure(): void, ?MaintenanceSubscribeHold, ?Closure(): void}>
     *      Charged Maintenance lines behind RT.
     */
    private array $windowSubscribeTurns = [];
    private int $windowSubscribeBytes = 0;
    private int $lastWindowSubscribe = 0;

    /** @var ?SplQueue<WorkerWritePermission> Unstarted IPC lines that still need admission at write */
    private ?SplQueue $writePermissions = null;

    /** @var ?WeakMap<Closure, Closure(): void> First-byte outcomes keyed by the exact upload line's admission */
    private ?WeakMap $uploadStarts = null;

    /** Framework-first: only this master and this physical link observe the transport's first byte. */
    private ?WorkerAgentDeliveries $agentDeliveries = null;

    /** Original output fragments after the first native window line enters the writer. */
    private ?WorkerWindowOutput $windowOutput = null;

    /** This IPC used the live master allowance, including when it later detaches. */
    private bool $nativeWindowIpc = false;

    private ?WorkerWindowInput $windowInput = null;
    /** @var ?SplQueue<array{string, WorkerDTO, ?StandaloneWindowAccess}> Decoded frames and their original window, if any */
    private ?SplQueue $nativeRtHold = null;
    /** @var ?SplStack<SplQueue<array{string, WorkerDTO, ?StandaloneWindowAccess}>> Original cohorts released by the RT reader */
    private ?SplStack $nativeRtReleases = null;
    /** Window frames still retained across the incoming RT hold and its released cohorts. */
    private int $nativeRtWindowFrames = 0;

    /** Bytes written or logically discarded since the buffer last emptied. */
    private int $writePosition = 0;

    /** @var ?SplQueue<ConnectionOrderWrite> Connection order lines awaiting their last acknowledged byte */
    private ?SplQueue $connectionOrderWrites = null;

    /** @var ?Closure(RtSyncStreamChannel): void Original worker slot's outstanding replica loss preparations */
    private ?Closure $rtReplicaFreezePreparation = null;

    /**
     * Create worker client with socket and agent manager.
     *
     * @param resource $socket Client socket
     * @param AgentManagerDaemon $agentManager Agent manager daemon instance
     * @param WorkerServer $workerServer Owning worker server
     * @throws EnvException When socket read buffer env value is missing or invalid
     */
    public function __construct(
        $socket,
        AgentManagerDaemon $agentManager,
        private readonly WorkerServer $workerServer,
    ) {
        parent::__construct($socket);
        $this->agentManager = $agentManager;
        $this->connectTime = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
    }

    /**
     * Binds the original acceptance deadline; rebinding never grants a new registration window.
     *
     * @param EventLoop $loop Owning master's loop
     * @param Closure(): void $wake Existing guarded read/tick/write/drop portion
     * @throws SocketTlsHandshakeException When the transport refuses a native base change
     * @throws EventLoopException When the registration deadline cannot be armed
     */
    public function attachEventLoop(EventLoop $loop, Closure $wake): void
    {
        parent::attachEventLoop($loop, $wake);
        if ($this->socket === null || $this->shouldClose) {
            return;
        }

        $this->circleLoop = $loop;
        if ($this->visitDispatch?->settleBy !== null) {
            $this->armVisitTimer($this->visitDispatch);
        } elseif ($this->visitDispatch?->placementReady) {
            $this->markReady();
        }
        $this->nativeWindowIpc = $this->nativeWindowIpc || $this->workerServer->circleWork()->transportLoop() === $loop;
        if ($this->nativeWindowIpc && $this->windowInput === null) {
            $this->windowInput = new WorkerWindowInput($this->workerServer->circleWork());
            if ($this->readBuffer !== '') {
                $this->windowInput->append($this->readBuffer);
                $this->readBuffer = '';
            }
        }
        $this->pulseTimer = $loop->createTimer(function (): void {
            $this->pulseDue = true;
            $this->markReady();
        });
        if ($this->isRegistered) {
            $this->armPulse($this->pulseNow());
            return;
        }

        $this->registrationTimer = $loop->createTimer(function (): void {
            $this->registrationDue = true;
            $this->markReady();
        });
        $this->registrationTimer->armAt($this->connectTime + $this->registrationTimeout);
    }

    /** Cancels native and already queued expiry before releasing the client binding. */
    public function detachEventLoop(): void
    {
        $this->circleLoop = null;
        $this->visitTimer?->close();
        $this->visitTimer = null;
        $this->registrationTimer?->close();
        $this->registrationTimer = null;
        $this->registrationDue = false;
        $this->pulseTimer?->close();
        $this->pulseTimer = null;
        $this->pulseDue = false;
        parent::detachEventLoop();
    }

    /**
     * Set worker index
     *
     * @param int $workerIndex Worker index
     */
    public function setWorkerIndex(int $workerIndex): void
    {
        $this->workerIndex = $workerIndex;
    }

    /**
     * Get worker index
     *
     * @return int Worker index
     */
    public function getWorkerIndex(): int
    {
        return $this->workerIndex;
    }

    /**
     * Get worker ID
     *
     * Worker ID is calculated as: negative = monopolistic, positive = regular
     *
     * @return int Worker ID (negative = monopolistic, positive = regular)
     */
    public function getWorkerId(): int
    {
        return $this->isMonopolistic ? -$this->workerIndex : $this->workerIndex;
    }

    /**
     * Set whether worker is monopolistic
     *
     * @param bool $isMonopolistic True if monopolistic
     */
    public function setIsMonopolistic(bool $isMonopolistic): void
    {
        $this->isMonopolistic = $isMonopolistic;
    }

    /**
     * Check if worker is monopolistic
     *
     * @return bool True if monopolistic
     */
    public function isMonopolistic(): bool
    {
        return $this->isMonopolistic;
    }

    /**
     * Check if worker is registered
     *
     * @return bool True if registered
     */
    public function isRegistered(): bool
    {
        return $this->isRegistered && !$this->rosterClosed;
    }

    /**
     * @param UploadMemoryPoolSink $sink Master-owned receiver for this channel's upload reports
     */
    public function setUploadMemoryPoolSink(UploadMemoryPoolSink $sink): void
    {
        $this->uploadMemoryPoolSink = $sink;
    }

    /**
     * @param DeliverySettingsSink $sink Master-owned receiver for this channel's delivery settings
     */
    public function setDeliverySettingsSink(DeliverySettingsSink $sink): void
    {
        $this->deliverySettingsSink = $sink;
    }

    /**
     * Release this channel's raw IPC buffers and transfer its decoded sends to the master's loss walk.
     *
     * @throws InvalidFormatException When an interrupted send cannot form its outcome
     * @throws SocketException When standalone window cleanup cannot report a lost outcome
     */
    public function discardUploadBuffers(): void
    {
        $this->linkClosed = true;
        $this->restartPageMirrors = [];
        $this->discardingRestartPageMirrors = [];
        $this->readBuffer = '';
        $this->replayedBytes = 0;
        if ($this->nativeWindowIpc && $this->deferredCirclePart !== null) {
            $this->workerServer->circleWork()->enqueue(self::retireDeferredCirclePart($this->deferredCirclePart));
        }
        $this->deferredCirclePart = null;
        $this->heldForRtSyncStream = '';
        $this->heldOrderKeys = [];
        $this->writeBuffer = '';
        if ($this->windowInput !== null) {
            if ($this->windowInput->hasBytes()) {
                $this->workerServer->circleWork()->enqueue($this->windowInput->retire());
            }
            $this->windowInput = null;
        }
        if ($this->nativeRtHold !== null) {
            $this->nativeRtReleases ??= new SplStack();
            $this->nativeRtReleases->push($this->nativeRtHold);
            $this->nativeRtHold = null;
        }
        if ($this->nativeRtReleases !== null) {
            if ($this->nativeRtWindowFrames > 0) {
                $this->workerServer->circleWork()->enqueue(self::retireRtPrefix($this->nativeRtReleases));
            }
            $this->nativeRtReleases = null;
            $this->nativeRtWindowFrames = 0;
        }
        if ($this->windowOutput !== null) {
            $this->workerServer->circleWork()->enqueue($this->windowOutput->retire());
            $this->windowOutput = null;
        }
        if ($this->writePermissions !== null && $this->nativeWindowIpc) {
            $this->workerServer->circleWork()->enqueue(self::retireWritePermissions($this->writePermissions));
        }
        $this->writePermissions = null;
        $this->writePosition = 0;
        $this->connectionOrderWrites = null;
        $this->retireIpcReplies();
    }

    /**
     * Ends this IPC's right to answer a decoded send, even when its native watch refused to detach.
     *
     * @throws InvalidFormatException When standalone cleanup cannot form an outcome
     * @throws SocketException When standalone window cleanup cannot report a lost outcome
     */
    public function retireIncomingAgentSends(): void
    {
        $this->linkClosed = true;
        $this->retireVisitDispatch();
        try {
            $this->retireWindowRequests();
        } finally {
            if ($this->heldAgentSends !== [] || $this->interruptedAgentSend !== null) {
                $interrupted = $this->interruptedAgentSend;
                $this->interruptedAgentSend = null;
                $this->workerServer->finishLostIpcReplies($this->heldAgentSends, $interrupted);
            }
        }
    }

    /**
     * Transfers window outcomes and ordinary replies in both directions after this IPC stops writing.
     *
     * @throws InvalidFormatException When standalone cleanup cannot form an outcome
     * @throws SocketException When standalone window cleanup cannot report a lost outcome
     */
    private function retireIpcReplies(): void
    {
        try {
            $this->retireIncomingAgentSends();
        } finally {
            if ($this->unwrittenActionTurns !== []) {
                $this->workerServer->finishLostIpcReplies($this->unwrittenActionTurns);
            }
        }
    }

    /**
     * @internal Retire both directions while a failed detach leaves the descriptor open.
     * @param bool $recover Whether another worker can receive the unwritten positions after the roster's RT barrier
     * @throws Throwable When the roster or a standalone outcome walk fails to finish
     */
    public function retireAgentSendsAfterFailedDrop(bool $recover = false): void
    {
        $this->markShouldClose();
        if ($recover) {
            $this->releaseWorkerDeliveriesAndRoster();
            return;
        }
        try {
            $this->rtSyncStream?->retireWorkerOutgoing(
                $this->nativeWindowIpc ? $this->workerServer->circleWork()->deferRelease : null,
            );
            $this->retireIpcReplies();
        } finally {
            $this->takeLostAgentDeliveries()?->__invoke();
        }
    }

    /**
     * @throws SocketException When the transport refuses input
     * @throws HilosException When buffered wire input refuses to become a DTO
     * @throws RandomException When the transport cannot obtain a handshake secret
     */
    public function read(): void
    {
        if (!$this->circlePartPending) {
            parent::read();
        }
    }

    /** @return bool Whether every native read keeps its original storage */
    protected function keepsReadChunks(): bool
    {
        return $this->windowInput !== null;
    }

    /** @param string $bytes Bytes read from this original worker socket */
    protected function appendReadBytes(string $bytes): void
    {
        if ($this->windowInput === null) {
            parent::appendReadBytes($bytes);
        } else {
            $this->windowInput->append($bytes);
        }
    }

    /** @return bool Whether a returned prefix, detached part or unread tail can be inspected */
    protected function hasBufferedInput(): bool
    {
        return $this->deferredCirclePart !== null || $this->nativeRtReleases?->isEmpty() === false
            || $this->windowInput?->hasBytes() === true || parent::hasBufferedInput();
    }

    /**
     * Dispatch a bounded portion of complete worker messages, retaining the FIFO remainder.
     *
     * A signal to an agent, an access re-decision of pages, an agent's command reply, the release of
     * what a stopped agent owned in RT, the report of its stop or the response to a browser's handshake
     * behind a streamed RT part waits until
     * the master has read that part: the write the part closes then joins the router FIFO ahead of it,
     * as a whole write frame did before, and a busy master's effect queue cannot let it overtake the
     * write. It waits aside, unhandled, and the stream
     * tells this link when it has read everything it took ({@see self::waitsForRtSyncStream()}). Every
     * other frame behind the part is handled at once, as on the worker's own sending side
     * ({@see WorkerManager::sendToDaemon()}).
     *
     * @throws SocketException When read buffer or JSON depth exceeds limits
     * @throws EnvException When socket JSON frame limit env value is missing or invalid
     * @throws InvalidFormatException When a frame does not decode, names no known type,
     *     or lacks a field its DTO needs
     * @throws AgentDaemonCreationFailedException When agent creation fails during message handling
     * @throws HilosException When buffered wire input refuses to become a DTO, or a re-queued
     *     frame carries an empty signal name
     * @throws RandomException When an upload report triggers an owner check that cannot obtain entropy
     */
    protected function processReadBuffer(): void
    {
        $this->finishInterruptedAgentSend();
        if ($this->windowInput !== null) {
            $this->processWindowRead($this->windowInput);
            return;
        }
        for ($processed = 0; !$this->circlePartPending && $this->hasBufferedInput(); ++$processed) {
            if ($this->replayedBytes === 0 && $this->deferredCirclePart !== null) {
                if ($processed >= self::MAX_MESSAGES_PER_READ) {
                    $this->continueReadBuffer();
                    break;
                }
                [$message, $frame] = $this->deferredCirclePart;
                $this->deferredCirclePart = null;
                $this->queueCirclePart($message, false, $frame);
                break;
            }
            $message = $this->extractReadBufferJsonMessage($processed);
            if ($message === null) {
                // Incomplete input waits for bytes; a complete remainder already owes a portion.
                break;
            }

            $this->processMessage($message);
        }
    }

    /**
     * @param WorkerWindowInput $input Original native parser and input fragments
     * @throws MessageTooLongException When IPC framing exceeds its limits
     * @throws EnvException When socket JSON frame limit env value is missing or invalid
     * @throws HilosException When an accepted frame cannot be decoded or dispatched
     * @throws RandomException When an upload report triggers an owner check that cannot obtain entropy
     */
    private function processWindowRead(WorkerWindowInput $input): void
    {
        for ($processed = 0; !$this->circlePartPending && !$this->shouldClose && $this->hasBufferedInput(); ++$processed) {
            if ($processed >= self::MAX_MESSAGES_PER_READ) {
                $this->continueReadBuffer();
                return;
            }
            if ($this->nativeRtReleases?->isEmpty() === false) {
                $prefix = $this->nativeRtReleases->top();
                [$message, $frame, $window] = $prefix->bottom();
                if (!$this->workerServer->circleWork()->reserveTransport(self::windowInputCost(strlen($message)))) {
                    $this->continueReadBuffer();
                    return;
                }
                $prefix->dequeue();
                if ($frame instanceof WorkerProtectedModeWindowRequestDTO || $frame instanceof WorkerProtectedModeCircleDTO) {
                    --$this->nativeRtWindowFrames;
                }
                if ($prefix->isEmpty()) {
                    $this->nativeRtReleases->pop();
                }
                $this->processMessage($message, $frame, true, $window);
            } elseif ($this->deferredCirclePart !== null) {
                [$message, $frame] = $this->deferredCirclePart;
                $this->deferredCirclePart = null;
                $this->queueCirclePart($message, false, $frame);
            } else {
                try {
                    $message = $input->next($this->jsonFrameMaxBytes());
                } catch (MessageTooLongException $failure) {
                    $this->markShouldClose();
                    throw $failure;
                }
                if ($message === null) {
                    if ($input->deferred) {
                        $this->continueReadBuffer();
                    }
                    return;
                }
                $this->processMessage($message, WorkerDTO::factoryWorkerDTO($message), false);
            }
        }
    }

    /**
     * @param int $bytes Complete envelope width
     * @return int Additional processing cost for short frames; larger ordinary frames paid during framing
     */
    private static function windowInputCost(int $bytes): int
    {
        return $bytes <= WorkerProtectedModeCircleDTO::MAX_ENVELOPE_BYTES ? $bytes : 0;
    }

    /**
     * Process message from worker. A frame that waits for the parts the RT stream took is set aside
     * unhandled ({@see self::waitsForRtSyncStream()}); the parsing goes on behind it.
     *
     * @param string $message Complete JSON message payload
     * @param ?WorkerDTO $decoded Prepared native DTO, when already decoded on the shared allowance
     * @param ?bool $fromRt Exact native RT-prefix membership, or null for the synchronous reader
     * @param ?StandaloneWindowAccess $passWindow Local pass basis retained by the released RT prefix
     * @throws InvalidFormatException When a frame does not decode, names no known type,
     *     or lacks a field its DTO needs
     * @throws InvalidArgumentException When a frame the master re-queues carries an empty signal name
     * @throws AgentDaemonCreationFailedException When agent creation fails during message handling
     * @throws LogicException When the page restart entrance was not wired
     * @throws EnvException When a page restart cannot read the local cluster configuration
     * @throws ClusterConfigurationException When the local cluster identity is invalid
     * @throws ClusterDisabledException When an enabled cluster refuses its identity
     * @throws HilosException When the master upload owner cannot apply a control report
     * @throws RandomException When an upload report triggers an owner check that cannot obtain entropy
     */
    private function processMessage(
        string $message, ?WorkerDTO $decoded = null, ?bool $fromRt = null, ?StandaloneWindowAccess $passWindow = null,
    ): void {
        $replayed = $fromRt ?? $this->replayedBytes > 0;
        if ($replayed && $fromRt === null) {
            $this->replayedBytes -= strlen($message) + 1;
        }
        if ($decoded === null && str_starts_with($message, '{"' . WorkerDTO::TYPE . '":"' . WorkerProtectedModeCircleDTO::MESSAGE_TYPE . '"')) {
            $this->queueCirclePart($message, $replayed);
            return;
        }

        $workerDTO = $decoded ?? WorkerDTO::factoryWorkerDTO($message);
        if ($workerDTO instanceof WorkerProtectedModeCircleDTO) {
            $this->queueCirclePart($message, $replayed, $workerDTO);
            return;
        }

        $windowRequestId = $workerDTO instanceof WorkerProtectedModeWindowRequestDTO ? $workerDTO->requestId : null;
        try {
            if ($workerDTO instanceof WorkerProtectedModeRequestDTO && !$replayed) {
                if ($workerDTO->requestId <= $this->lastProtectedModeRequestId) {
                    return;
                }
                $this->lastProtectedModeRequestId = $workerDTO->requestId;
            }
            if ($windowRequestId !== null && !$replayed) {
                if ($windowRequestId <= $this->lastWindowRequestId) {
                    return;
                }
                $this->lastWindowRequestId = $windowRequestId;
                $payload = $workerDTO->payload();
                $this->activeWindowRequests[$windowRequestId] = $payload->initiatorAgentIndex === null
                    ? $payload->initiatorAgentType
                    : $payload->initiatorAgentType . AgentConstants::ID_SEPARATOR . $payload->initiatorAgentIndex;

                if ($this->nativeWindowIpc && $payload instanceof ProtectedModePassSignalData
                    && $this->ownsStandaloneWindowPass($windowRequestId) && $workerDTO->deadlineAtMs > $this->protectedModeWindowNowMs()) {
                    $mode = Hilos::$cluster?->protectedMode();
                    if ($mode instanceof StandaloneProtectedMode) {
                        $passWindow = $mode->captureWindowPass($payload, $this->workerServer->circleWork());
                    }
                }
            }
            if (!$this->prepareWorkerMessage($workerDTO, $message, $replayed, $passWindow)) {
                return;
            }
        } catch (Throwable $failure) {
            if ($workerDTO instanceof WorkerAgentMessageDTO && $workerDTO->sendId !== null) {
                $this->interruptedAgentSend = $this->heldAgentSends[$workerDTO->sendId] ?? $this->earlyAgentOutcome($workerDTO);
                unset($this->heldAgentSends[$workerDTO->sendId]);
                // A reader that keeps the link can resume the tail already read in this portion.
                $this->continueReadBuffer();
            }
            if ($windowRequestId !== null) {
                $sender = $this->takeWindowRequestSender($windowRequestId);
                if ($sender !== null) {
                    $this->finishWindowRequest($windowRequestId, $sender, DeliveryOutcome::NotDelivered);
                }
                $this->continueReadBuffer();
            }
            throw $failure;
        }

        // Handle different message types using match with instanceof
        match (true) {
            $workerDTO instanceof WorkerPongDTO, $workerDTO instanceof WorkerLongOperationDTO => null,
            $workerDTO instanceof WorkerRegisterDTO => $this->handleWorkerRegisterMessage($workerDTO),
            $workerDTO instanceof WorkerLogWriteLevelDTO => $this->handleWorkerLogWriteLevelMessage($workerDTO),
            $workerDTO instanceof WorkerProtectedModeSettingsDTO => $this->handleWorkerProtectedModeSettingsMessage($workerDTO),
            $workerDTO instanceof WorkerUploadSettingsDTO => $this->handleWorkerUploadSettingsMessage($workerDTO),
            $workerDTO instanceof WorkerDeliverySettingsDTO => $this->handleWorkerDeliverySettingsMessage($workerDTO),
            $workerDTO instanceof WorkerUploadConsumedDTO => $this->handleWorkerUploadConsumedMessage($workerDTO),
            $workerDTO instanceof WorkerAgentStartedDTO => $this->handleAgentStartedMessage($workerDTO),
            $workerDTO instanceof WorkerVisitClaimDTO => $this->handleVisitClaim($workerDTO),
            $workerDTO instanceof WorkerVisitSettledDTO => $this->handleVisitSettled($workerDTO),
            $workerDTO instanceof WorkerAgentStartFailedDTO => $this->handleAgentStartFailedMessage($workerDTO),
            $workerDTO instanceof WorkerAgentStoppedDTO => $this->handleAgentStoppedMessage($workerDTO),
            $workerDTO instanceof WorkerAgentMessageDTO => $this->handleAgentMessageMessage($workerDTO),
            $workerDTO instanceof WorkerAgentSignalOutcomeDTO && $this->isRegistered => $this->acceptAgentDeliveryReport($workerDTO),
            $workerDTO instanceof WorkerDbSyncCreatedMessageDTO => $this->handleWorkerDbSyncCreatedMessage($workerDTO),
            $workerDTO instanceof WorkerDbSyncUpdatedMessageDTO => $this->handleWorkerDbSyncUpdatedMessage($workerDTO),
            $workerDTO instanceof WorkerDbSyncDeletedMessageDTO => $this->handleWorkerDbSyncDeletedMessage($workerDTO),
            $workerDTO instanceof WorkerDbSyncClearedMessageDTO => $this->handleWorkerDbSyncClearedMessage($workerDTO),
            $workerDTO instanceof WorkerDbReHydrateMessageDTO => $this->handleWorkerDbReHydrateMessage($workerDTO),
            $workerDTO instanceof WorkerPageAccessReassessMessageDTO
                => $this->handleWorkerPageAccessReassessMessage($workerDTO),
            $workerDTO instanceof WorkerPageAccessReassessConnectionsMessageDTO
                => $this->handleWorkerPageAccessReassessConnectionsMessage($workerDTO),
            $workerDTO instanceof WorkerTestOrmForgottenDTO && $this->isRegistered
                => $this->workerServer->testOrmForgetDoor()?->acceptOrmForgotten($this, $workerDTO),
            $workerDTO instanceof WorkerTestCronFiredDTO && $this->isRegistered
                => $this->workerServer->cronFireTestDoor()?->acceptCronFired($this, $workerDTO),
            $workerDTO instanceof WorkerTestAccountOperationProbedDTO && $this->isRegistered
                => $this->workerServer->accountOperationProbeTestDoor()?->acceptAccountOperationProbed($this, $workerDTO),
            $workerDTO instanceof WorkerTestCronScheduleResultDTO && $this->isRegistered
                => $this->workerServer->cronFireTestDoor()?->acceptCronScheduleResult($this, $workerDTO),
            $workerDTO instanceof WorkerDbReHydratedDTO => $this->handleWorkerDbReHydratedMessage($workerDTO),
            $workerDTO instanceof WorkerRtSyncStreamDTO => $this->rtSyncStream()->receive($workerDTO->frame),
            $workerDTO instanceof WorkerRtSourceRegisteredDTO => $this->handleWorkerRtSourceRegisteredMessage($workerDTO),
            $workerDTO instanceof WorkerRtSourceReleasedDTO => $this->handleWorkerRtSourceReleasedMessage($workerDTO),
            $workerDTO instanceof WorkerSourceInterestDTO => $this->handleWorkerSourceInterestMessage($workerDTO),
            $workerDTO instanceof WorkerRtSnapshotRequestDTO => $this->handleWorkerRtSnapshotRequestMessage($workerDTO),
            $workerDTO instanceof WorkerGroupJoinDTO => $this->handleGroupJoinMessage($workerDTO),
            $workerDTO instanceof WorkerGroupOperationDTO => $this->submitGroupAttempt(
                $workerDTO->requestId, $workerDTO->acceptKey, $workerDTO->operation,
            ),
            $workerDTO instanceof WorkerGroupLeaveAllDTO => $this->handleGroupLeaveAllMessage($workerDTO),
            $workerDTO instanceof WorkerAgentRestartRequestDTO => $this->handleAgentRestartRequestMessage($workerDTO),
            $workerDTO instanceof WorkerProtectedModeEnableDTO => $this->handleProtectedModeEnableMessage($workerDTO),
            $workerDTO instanceof WorkerProtectedModeDisableDTO => $this->handleProtectedModeDisableMessage($workerDTO),
            $workerDTO instanceof WorkerProtectedModeWindowRequestDTO => $this->handleProtectedModeWindowRequest($workerDTO, $passWindow),
            default => Logger::error("Unknown message type received from worker: " . get_class($workerDTO)),
        };
    }

    /**
     * @param WorkerDTO $workerDTO Decoded frame on this IPC
     * @param string $message Original bytes retained when the frame waits for RT
     * @param bool $replayed Whether this frame came from the released RT prefix
     * @param ?StandaloneWindowAccess $passWindow Original local window captured at pass ingress
     * @return bool Whether the frame can now enter its handler
     * @throws EventLoopException When the worker pulse cannot be armed
     */
    private function prepareWorkerMessage(
        WorkerDTO $workerDTO, string $message, bool $replayed, ?StandaloneWindowAccess $passWindow = null,
    ): bool {
        if (!$replayed && $this->isRegistered && !$this->silenceWatch()->isStopping()) {
            $now = $this->pulseNow();
            $wasBusy = $this->busy() !== null;
            if ($workerDTO instanceof WorkerLongOperationDTO) {
                $this->silence->declared($now, $workerDTO->seconds, $workerDTO->agentId, $workerDTO->what, $this->pulseEpochUs());
                if ($this->agentDeliveries !== null && !$this->isDeparting()) {
                    $this->agentDeliveries->queueWorking($this->silence->busy()->untilEpochMs);
                    if ($this->agentDeliveries->hasWorkingNotices()) {
                        $this->markReady();
                    }
                }
            } else {
                $this->silence->frameReceived($now);
            }
            $this->armPulse($now);
            if ($wasBusy || $this->busy() !== null) {
                $this->workerServer->noteWorkerBusyChanged($this);
            }
        }
        if ($this->waitsForRtSyncStream($workerDTO)) {
            if ($this->windowInput === null) {
                $this->heldForRtSyncStream .= $message . "\n";
            } else {
                $this->nativeRtHold ??= new SplQueue();
                $this->nativeRtHold->enqueue([$message, $workerDTO, $passWindow]);
                if ($workerDTO instanceof WorkerProtectedModeWindowRequestDTO || $workerDTO instanceof WorkerProtectedModeCircleDTO) {
                    ++$this->nativeRtWindowFrames;
                }
            }
            if ($workerDTO instanceof WorkerAgentMessageDTO && $workerDTO->sendId !== null) {
                $finish = $this->heldAgentSends[$workerDTO->sendId] ?? $this->earlyAgentOutcome($workerDTO);
                if ($finish !== null) {
                    $this->heldAgentSends[$workerDTO->sendId] = $finish;
                }
            }
            $orderKey = self::orderKeyOf($workerDTO);
            if ($orderKey !== null) {
                $this->heldOrderKeys[$orderKey] = true;
            }

            return false;
        }

        Logger::debug('Received message from worker [type=' . $workerDTO->getType() . '] [bytes=' . strlen($message) . ']');
        return true;
    }

    /**
     * @param WorkerAgentMessageDTO $frame Decoded send still owned by this connection
     * @return ?Closure(): void Completion to run if ingress never takes the send
     */
    private function earlyAgentOutcome(WorkerAgentMessageDTO $frame): ?Closure
    {
        if ($frame->sendId === null || !SignalDelivery::confirms($frame->signal)) {
            return null;
        }
        $source = $frame->signal->signalSource;
        $agentId = $frame->agentId ?? $this->agentManager->buildAgentId($source->getType(), $source->getIndex());
        if ($agentId === null) {
            return null;
        }
        $send = new LocalAgentSignalSend($frame->sendId, $frame->reportDone, $this);
        $name = $frame->signal->signalName->getName();
        return static fn () => $send->finish($agentId, $name, null, DeliveryOutcome::NotDelivered);
    }

    /** @throws InvalidFormatException When the interrupted send cannot form its outcome */
    private function finishInterruptedAgentSend(): void
    {
        $finish = $this->interruptedAgentSend;
        $this->interruptedAgentSend = null;
        $finish?->__invoke();
    }

    /**
     * A reader recovering from a failed read can flush its outcome on the original connection.
     *
     * @throws InvalidFormatException When the interrupted send cannot form its outcome
     * @throws SocketException When the transport cannot write
     * @throws HilosException When buffered input cannot be processed or a started delivery cannot release its wait
     */
    public function write(): void
    {
        $this->finishInterruptedAgentSend();
        parent::write();
    }

    /**
     * Whether a frame of this worker waits for the parts its RT stream took. What waits is what the worker writes in
     * its turn behind its writes ({@see WorkerManager::sendToDaemon()}) - a signal to an agent, an access re-decision
     * of pages (by session as well), DB sync frames, an agent's command reply and the outcome of a cron rule a console
     * asked to fire, the release of what a stopped agent owned in RT, the report of its stop - while the stream reads,
     * and once one waits, every such frame behind it and every part or skip of an operation written after it: that
     * operation is not the one the held frame waits for. The stop report is the fence the master starts
     * the agent elsewhere behind ({@see self::awaitsStopReport()}), so the old instance's writes are queued here ahead
     * of it; the release lets the master announce them to the peers as the agent's. A report of the
     * start or stop of an agent whose start or stop a held frame reports waits too, as the worker wrote it behind
     * that frame: an agent restarted on this worker is not read as started ahead of its old instance's stop. The
     * response to a browser's handshake waits as well: the browser acts on it with frames judged against the
     * connection row written right before it, and a group's worker reads who the socket is from its RT copy of the
     * row, so the master queues it behind the write. Every answer to the same socket behind it waits with it - the
     * rotation ticket, the answer to the sign-in - as the worker wrote it behind the response
     * ({@see self::orderKeyOf()}). HTTP replies, the other answers to browsers, the other lifecycle reports,
     * the stream's answers and the other control frames are handled at once; none of them is read against what the
     * master has not read yet.
     *
     * @param WorkerDTO $workerDTO Frame just parsed
     * @return bool Whether it waits
     */
    private function waitsForRtSyncStream(WorkerDTO $workerDTO): bool
    {
        if ($workerDTO instanceof WorkerRtSyncStreamDTO) {
            return $this->hasRtHeldInput() && !$workerDTO->frame->isAnswer();
        }
        $orderKey = self::orderKeyOf($workerDTO);
        if ($orderKey !== null && isset($this->heldOrderKeys[$orderKey])) {
            return true;
        }
        $signal = $workerDTO instanceof WorkerAgentMessageDTO ? $workerDTO->signal : null;
        $signalType = $signal?->signalType->getType();
        $answer = $signal?->data;
        $inTurn = $signalType === SignalTypeConstants::AGENT_SIGNAL || $signalType === SignalTypeConstants::COMMAND_REPLY
            || $signalType === SignalTypeConstants::PAGE_ACCESS_REASSESS_SESSION
            || ($signalType === SignalTypeConstants::WS_USER && $answer instanceof WebSocketSignalData
                && $answer->data instanceof HandshakeResponseSignalData)
            || $workerDTO instanceof WorkerAgentStoppedDTO || $workerDTO instanceof WorkerRtSourceReleasedDTO
            || $workerDTO instanceof WorkerPageAccessReassessMessageDTO
            || $workerDTO instanceof WorkerPageAccessReassessConnectionsMessageDTO || $workerDTO instanceof WorkerTestCronFiredDTO
            || $workerDTO instanceof WorkerDbSyncMessageInterface || $workerDTO instanceof WorkerDbSyncClearedMessageDTO
            || $workerDTO instanceof WorkerVisitClaimDTO
            || $workerDTO instanceof WorkerProtectedModeWindowRequestDTO || $workerDTO instanceof WorkerProtectedModeRequestDTO
            || $workerDTO instanceof WorkerGroupLeaveAllDTO || $workerDTO instanceof WorkerGroupOperationDTO
            || ($workerDTO instanceof WorkerGroupJoinDTO && $workerDTO->data->requestId !== null)
            || ($workerDTO instanceof WorkerProtectedModeCircleDTO && $workerDTO->last);

        return $inTurn && ($this->hasRtHeldInput() || $this->rtSyncStream?->isReading() === true);
    }

    /** @return bool Whether an earlier frame is being held behind the incoming RT stream */
    private function hasRtHeldInput(): bool
    {
        return $this->nativeRtHold !== null || $this->heldForRtSyncStream !== '';
    }

    /**
     * Names what a frame of this worker keeps its order with while a held frame names the same
     * ({@see self::waitsForRtSyncStream()}): the agent whose start or stop it reports
     * ({@see self::lifecycleAgentIdOf()}), or the socket an answer to one browser is addressed to. An agent and a
     * socket are named apart, so neither stands for the other.
     *
     * @param WorkerDTO $workerDTO Frame just parsed
     * @return ?string What the frame keeps its order with, or null when it names no agent's start or stop and no socket
     */
    private static function orderKeyOf(WorkerDTO $workerDTO): ?string
    {
        $agentId = self::lifecycleAgentIdOf($workerDTO);
        if ($agentId !== null) {
            return self::ORDER_OF_AGENT . $agentId;
        }
        if (!$workerDTO instanceof WorkerAgentMessageDTO || $workerDTO->signal->signalType->getType() !== SignalTypeConstants::WS_USER) {
            return null;
        }
        $answer = $workerDTO->signal->data;
        if (!$answer instanceof WebSocketSignalData || $answer->targetAcceptKey === null) {
            return null;
        }

        return self::ORDER_OF_SOCKET . $answer->targetAcceptKey;
    }

    /**
     * Names the agent whose start or stop a frame of this worker reports: the report of its start, of a start that
     * did not finish, or of its stop.
     *
     * @param WorkerDTO $workerDTO Frame just parsed
     * @return ?string Id of the agent, or null when the frame reports no agent's start or stop
     */
    private static function lifecycleAgentIdOf(WorkerDTO $workerDTO): ?string
    {
        if ($workerDTO instanceof WorkerVisitClaimDTO) {
            return $workerDTO->claim->agentId;
        }
        if ($workerDTO instanceof WorkerVisitSettledDTO) {
            return $workerDTO->agentId;
        }
        if ($workerDTO instanceof WorkerAgentStartedDTO || $workerDTO instanceof WorkerAgentStartFailedDTO
            || $workerDTO instanceof WorkerAgentStoppedDTO) {
            return $workerDTO->agentId;
        }

        return null;
    }

    /**
     * Handle worker register message
     *
     * @param WorkerRegisterDTO $dto Signal data
     * @throws LogicException When the active upload ledger cannot bind this process incarnation
     */
    private function handleWorkerRegisterMessage(WorkerRegisterDTO $dto): void
    {
        if ($this->isRegistered) {
            return;
        }
        $workerType = $dto->monopolistic ? WorkerConstants::TYPE_MONOPOLISTIC : WorkerConstants::TYPE_REGULAR;
        if (!$this->workerServer->acceptsRegistration($dto)) {
            Logger::warning("Worker registration refused: #{$dto->workerIndex} [type={$workerType}]"
                . " launch {$dto->launch} is not the launch in that slot");
            $this->readBuffer = '';
            $this->markShouldClose();
            return;
        }
        $this->setWorkerIndex($dto->workerIndex);
        $this->setIsMonopolistic($dto->monopolistic);
        $this->registrationLaunch = $dto->launch;
        $this->isRegistered = true;
        $this->registrationTimer?->close();
        $this->registrationTimer = null;
        $this->registrationDue = false;
        if ($this->uploadMemoryPoolSink instanceof UploadMemoryDeliverySink) {
            $this->workerServer->registerUploadWorker($this);
        }

        // Log worker registration on daemon side
        Logger::debug("Worker #{$dto->workerIndex} registered [type={$workerType}]");

        // Send registration confirmation to worker using DTO
        $responseDto = new WorkerRegisteredDTO(
            workerIndex: $dto->workerIndex,
            monopolistic: $dto->monopolistic,
        );
        $this->send($responseDto->toJson());
        $now = $this->pulseNow();
        $this->silenceWatch()->frameReceived($now);
        $this->workerServer->sendRegistrationDbReHydrate($this, $dto->launch);
        $this->workerServer->noteWorkerRegistered($this);
        $this->armPulse($now);
    }

    /**
     * Handle the write level a worker reports.
     *
     * The master cannot read the setting behind this itself - it is forbidden the database - so
     * what a worker tells it is the only word it gets. The applier writes a line only when the
     * value differs from the one in force, which is what keeps a node with several workers from
     * saying the same thing once per worker.
     *
     * A name that is not a level changes nothing: it can only mean the frame was built wrong, and
     * silencing daemon.log on the strength of a malformed frame is worse than ignoring it.
     *
     * @param WorkerLogWriteLevelDTO $dto Level the worker writes from
     */
    private function handleWorkerLogWriteLevelMessage(WorkerLogWriteLevelDTO $dto): void
    {
        $level = LogLevel::fromName($dto->level);
        if ($level === null) {
            Logger::error("Worker reported an unknown log write level: {$dto->level}");

            return;
        }

        LogWriteLevelApplier::applyReported($level, $this->getWorkerIndex());
    }

    /**
     * @param WorkerProtectedModeSettingsDTO $dto Setting reported by this worker
     */
    private function handleWorkerProtectedModeSettingsMessage(WorkerProtectedModeSettingsDTO $dto): void
    {
        Hilos::$cluster?->protectedModeSettingsSink()?->onProtectedModeSettings($dto->manualRestartIsNormal);
    }

    /**
     * @param WorkerDeliverySettingsDTO $dto Effective window reported by this channel
     * @throws InvalidFormatException When the channel is unregistered or the window is invalid
     */
    private function handleWorkerDeliverySettingsMessage(WorkerDeliverySettingsDTO $dto): void
    {
        if (!$this->isRegistered) {
            throw new InvalidFormatException('Delivery settings require a registered worker');
        }

        $this->deliverySettingsSink?->onDeliverySettings($this, $dto->windowMs);
    }

    /**
     * @param WorkerUploadSettingsDTO $dto Effective budget reported by this channel
     * @throws HilosException When the master upload owner cannot apply the report
     * @throws InvalidFormatException When an unregistered connection presents the control frame
     * @throws RandomException When sending an upload owner check encounters an entropy refusal
     */
    private function handleWorkerUploadSettingsMessage(WorkerUploadSettingsDTO $dto): void
    {
        if (!$this->isRegistered) {
            throw new InvalidFormatException('Upload settings require a registered worker');
        }

        $this->uploadMemoryPoolSink?->onUploadSettings($this, $dto->memoryPoolBytes);
    }

    /**
     * @param WorkerUploadConsumedDTO $dto Terminal receipts reported by this channel
     * @throws HilosException When the master upload owner cannot apply the report
     * @throws InvalidFormatException When an unregistered connection presents the control frame
     * @throws RandomException When sending an upload owner check encounters an entropy refusal
     */
    private function handleWorkerUploadConsumedMessage(WorkerUploadConsumedDTO $dto): void
    {
        if (!$this->isRegistered) {
            throw new InvalidFormatException('Upload consumption requires a registered worker');
        }

        $this->uploadMemoryPoolSink?->onUploadConsumed($this, $dto->receiptIds);
    }

    /**
     * Handle agent started message
     *
     * A report naming an agent the roster does not have is answered here rather than allowed
     * out, because the guard above this one is the wrong size for it: an exception leaving this
     * method reaches {@see DaemonManager::onClientRead()}, which discards the client - and the
     * client is the whole worker. One stale line about one agent would cost the process and
     * every other agent on it, which is how a freeze came to kill healthy workers.
     *
     * It is a race and not only a bug. A freeze deregisters an agent while its start report is
     * already on the wire, so the report lands in a roster that no longer names it; the stop
     * the freeze sent is on its way down the same link. The stop below is for the other case,
     * where nothing was sent: an agent the master does not know must not go on running,
     * ticking and holding truth sources where nothing will ever address or stop it. Sending it
     * twice is harmless, and saying nothing at all is not.
     *
     * @param WorkerAgentStartedDTO $dto DTO with agent started data
     * @throws AgentDaemonCreationFailedException If agent creation fails
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws InvalidFormatException When the stop completion address is invalid
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    private function handleAgentStartedMessage(WorkerAgentStartedDTO $dto): void
    {
        $agentId = $dto->agentId;
        $mirrors = $this->restartPageMirrors[$agentId] ?? null;
        $keptGeneration = $mirrors?->keeping === true ? $mirrors->generation : null;
        if ($mirrors !== null) {
            if (!array_key_exists($agentId, $this->startsAwaitingReport)) {
                // KEEP is between executions. A repeat from the stopped execution cannot settle it.
                return;
            }
            unset($this->restartPageMirrors[$agentId]);
            if ($mirrors->omittedOpenings !== null && $mirrors->omittedOpenings !== []) {
                $this->forgetStoppedPeerPageOpenings($mirrors->omittedOpenings);
                $this->workerServer->noteWorkerCapacityChanged();
            }
        }
        $agent = $this->agentManager->getAgent($agentId);
        $placementId = $this->startsAwaitingReport[$agentId] ?? null;
        if ($placementId !== null && ($agent?->hasWorkerClient() !== true || $agent->getWorkerClient() !== $this)) {
            unset($this->startsAwaitingReport[$agentId]);
            $this->workerServer->stopOrphanedPlacement($this, AgentId::fromId($agentId), $placementId);
            return;
        }
        if ($agent === null && $this->awaitsStopReport($agentId)) {
            unset($this->startsAwaitingReport[$agentId]);
            return;
        }
        if ($agent?->hasWorkerClient() === true) {
            if ($agent->getWorkerClient() !== $this) {
                return;
            }
            if ($this->agentManager->isAgentStarted($agentId)) {
                unset($this->startsAwaitingReport[$agentId]);
                return;
            }
        }
        unset($this->startsAwaitingReport[$agentId]);
        try {
            $this->agentManager->handleAgentStarted(
                $dto,
                $placementId === null ? null : fn(): bool => $this->workerServer->acceptsPlacementStartReport($agentId, $placementId),
            );
            if ($placementId !== null && $this->agentManager->getAgent($agentId) === $agent
                && $agent?->hasWorkerClient() === true && $agent->getWorkerClient() === $this) {
                if ($this->agentManager->isAgentStarted($agentId)) {
                    $this->workerServer->reportPlacementWorkerStarted(
                        $agentId, $placementId, $agent,
                        !$this->linkClosed && !$this->shouldClose() ? $keptGeneration : null,
                    );
                } else {
                    $this->workerServer->rejectPlacementStartReport($agentId, $placementId);
                }
            }
        } catch (AgentDaemonNotRegisteredException $notRegistered) {
            // Kept loud: the roster missing an agent a worker just started is worth a line
            // whichever of the two cases produced it.
            Logger::error(
                "Worker #{$this->workerIndex} reported a start of '{$dto->agentId}', which this"
                . ' roster does not have; stopping it there: ' . $notRegistered->getMessage(),
            );

            $orphan = AgentId::fromId($dto->agentId);
            $this->sendAgentStop($orphan->type, $orphan->index);
        }

        if ($this->agentManager->isAgentStarted($agentId)) {
            if ($agentId === HilosAgentType::HILOS_ANALYTICS_VISITS && $agent !== null && $this->visitDispatch?->execution === $agent) {
                $this->visitDispatch->reported = true;
            }
            $this->workerServer->wakeAgentRecovery($agentId);
        }

        // Consume this actual roster fact inside the client guard, before the next frame of
        // a burst. Waiting for an outer pass once stretched a five-second hold to sixteen.
        Hilos::$cluster?->protectedModeEntryGate()?->dispatchReady();
    }

    /**
     * Handle agent start failed message
     *
     * @param WorkerAgentStartFailedDTO $dto DTO naming the agent whose start did not finish, and why
     * @throws InvalidArgumentException When the master cannot name an answer it owes a held frame
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    private function handleAgentStartFailedMessage(WorkerAgentStartFailedDTO $dto): void
    {
        $agentId = $dto->agentId;
        $agent = $this->agentManager->getAgent($agentId);
        $pending = array_key_exists($agentId, $this->startsAwaitingReport);
        $placementId = $this->startsAwaitingReport[$agentId] ?? null;
        if ($pending && $agentId === HilosAgentType::HILOS_ANALYTICS_VISITS) {
            // A refused start created no writer.
            $this->confirmVisitStopped();
            $this->retireVisitDispatch();
        }
        unset($this->startsAwaitingReport[$agentId]);
        $mirrors = $this->restartPageMirrors[$agentId] ?? null;
        if ($pending && $mirrors !== null) {
            // The worker clears the retained mirrors before reporting the failure.
            unset($this->restartPageMirrors[$agentId]);
            $this->forgetStoppedPeerPageOpenings($mirrors->stoppedOpenings ?? []);
            $this->workerServer->noteWorkerCapacityChanged();
        }
        if ($pending && $this->awaitsStopReport($agentId)) {
            // A failed start already establishes the absence that the stop behind it reports.
            $this->stopsSettledByFailedStart[$this->stopsAwaitingReport[$agentId]] = $agentId;
            unset($this->groupOwnersAwaitingStop[$this->stopsAwaitingReport[$agentId]], $this->stopsAwaitingReport[$agentId]);
            $this->workerServer->noteWorkerStopReport($this, $agentId);
        }
        if ($agent?->hasWorkerClient() !== true || $agent->getWorkerClient() !== $this
            || $this->agentManager->getAgent($agentId) !== $agent || $this->agentManager->isAgentStarted($agentId)) {
            return;
        }

        $this->workerServer->refuseAgentRecovery($agentId);
        $settlePlacement = null;
        try {
            $recovery = $this->workerServer->reportPlacementStartFailure($agentId, $placementId, $dto->reason,
                static function (Closure $settle) use (&$settlePlacement): void {
                    $settlePlacement = $settle;
                },
            );
            if ($this->agentManager->getAgent($agentId) === $agent) {
                $this->agentManager->handleAgentStartFailed($dto, $recovery);
            }
        } finally {
            if ($settlePlacement !== null) {
                $this->agentManager->afterStreamedWrites($settlePlacement);
            }
        }
        Hilos::$cluster?->protectedModeEntryGate()?->dispatchReady();
    }

    /**
     * Confirm an awaited stop even when its roster entry was already removed.
     * Reports still on the roster are logged by the manager; a consumed wait cannot log twice.
     * A stop nobody asked for - the agent stopped itself or went idle - holds the next start
     * behind the writes read before its report all the same ({@see WorkerServer::noteWorkerStopReport()}).
     *
     * @param WorkerAgentStoppedDTO $dto Stop reported by this worker connection
     * @throws InvalidFormatException When the start sink cannot resolve a pending page recovery
     * @throws EventLoopException When the held freeze's settle deadline cannot be canceled
     */
    private function handleAgentStoppedMessage(WorkerAgentStoppedDTO $dto): void
    {
        $agentId = $dto->agentId;
        $stopId = $dto->stopId();
        if ($stopId !== null && ($this->stopsAwaitingReport[$agentId] ?? null) !== $stopId) {
            if (($this->stopsSettledByFailedStart[$stopId] ?? null) === $agentId) {
                unset($this->stopsSettledByFailedStart[$stopId]);
            }
            return;
        }
        $agent = $this->agentManager->getAgent($agentId);
        $awaited = $this->awaitsStopReport($agentId);
        $expectedStop = $this->stopsAwaitingReport[$agentId] ?? null;
        if ($agentId === HilosAgentType::HILOS_ANALYTICS_VISITS && $stopId === null
            && ($awaited || $agent?->hasWorkerClient() !== true || $agent->getWorkerClient() !== $this)) {
            // A spontaneous stop can name the linked instance, never an outstanding numbered order.
            return;
        }
        $discarding = $expectedStop === null ? null : ($this->discardingRestartPageMirrors[$agentId][$expectedStop] ?? null);
        $mirrors = $this->restartPageMirrors[$agentId] ?? $discarding;
        $retired = false;
        if ($mirrors !== null && $stopId === $mirrors->stopId && $mirrors->keeping) {
            // Take the stop's openings before its report can seat a later execution.
            $mirrors->stoppedOpenings ??= $this->identityPeerPageOpenings($agentId);
        } else {
            if ($discarding !== null) {
                // A discard still in flight has nothing left to retire from this execution.
                $discarding->stoppedOpenings ??= [];
            }
            $identityOpenings = $this->identityPeerPageOpenings($agentId);
            $retired = $identityOpenings !== [];
            $this->forgetStoppedPeerPageOpenings($identityOpenings);
            unset($this->restartPageMirrors[$agentId]);
        }
        $stopping = $expectedStop === null
            ? ($agent?->hasWorkerClient() === true && $agent->getWorkerClient() === $this ? $agent : null)
            : ($this->groupOwnersAwaitingStop[$expectedStop] ?? null);
        if ($agentId === HilosAgentType::HILOS_ANALYTICS_VISITS) {
            $this->confirmVisitStopped();
            $this->retireVisitDispatch();
        }
        unset($this->stopsAwaitingReport[$agentId], $this->startsAwaitingReport[$agentId]);
        if ($expectedStop !== null) {
            unset($this->groupOwnersAwaitingStop[$expectedStop]);
        }
        if ($stopping !== null) {
            $this->forgetBrowserGroupAdmissions(agent: $stopping);
            $this->workerServer->groupAttempts?->forgetWorkerGroupAttempts($this, $stopping);
        }
        $this->agentDeliveries?->refuseRecovery($dto->agentId);
        if ($agent?->hasWorkerClient() === true && $agent->getWorkerClient() === $this) {
            $this->workerServer->refuseAgentRecovery($dto->agentId);
        }
        $this->workerServer->noteWorkerStopReport($this, $dto->agentId);
        if ($retired) {
            $this->workerServer->noteWorkerCapacityChanged();
        }
        // A completion may seat the replacement synchronously, even on this connection.
        if ($this->agentManager->getAgent($dto->agentId) !== $agent
            || ($agent?->hasWorkerClient() === true && $agent->getWorkerClient() !== $this)) {
            return;
        }
        if ($awaited && !$this->agentManager->hasAgent($dto->agentId)) {
            Logger::info("Agent '{$dto->agentId}' stopped on worker #{$this->workerIndex}");
        }
        $this->agentManager->handleAgentStopped($dto);
        Hilos::$cluster?->protectedModeEntryGate()?->dispatchReady();
    }

    /**
     * Handle agent_message (worker signal) message from worker
     *
     * Forwards to AgentManagerDaemon which queues the signal in daemon's SignalRouter.
     *
     * @param WorkerAgentMessageDTO $dto DTO with agent message data
     */
    private function handleAgentMessageMessage(WorkerAgentMessageDTO $dto): void
    {
        if ($dto->sendId !== null) {
            unset($this->heldAgentSends[$dto->sendId]);
        }
        if ($dto->signal->signalName->getName() === SignalConstants::SUBSCRIPTION_GROUP_ERROR) {
            $id = $dto->signal->meta[SignalDTO::GROUP_JOIN_ATTEMPT_ID] ?? null;
            if (is_string($id)) {
                $this->forgetBrowserGroupAdmission($id);
            }
        }
        $this->agentManager->handleAgentMessage($dto, $this);
    }

    /**
     * Handle DB sync created message from worker (worker-level broadcast).
     *
     * @param WorkerDbSyncCreatedMessageDTO $dto DTO with sync created data
     */
    private function handleWorkerDbSyncCreatedMessage(WorkerDbSyncCreatedMessageDTO $dto): void
    {
        $this->agentManager->handleWorkerDbSyncCreated($dto);
    }

    /**
     * Handle DB sync updated message from worker (worker-level broadcast).
     *
     * @param WorkerDbSyncUpdatedMessageDTO $dto DTO with sync updated data
     */
    private function handleWorkerDbSyncUpdatedMessage(WorkerDbSyncUpdatedMessageDTO $dto): void
    {
        $this->agentManager->handleWorkerDbSyncUpdated($dto);
    }

    /**
     * Handle DB sync deleted message from worker (worker-level broadcast).
     *
     * @param WorkerDbSyncDeletedMessageDTO $dto DTO with sync deleted data
     */
    private function handleWorkerDbSyncDeletedMessage(WorkerDbSyncDeletedMessageDTO $dto): void
    {
        $this->agentManager->handleWorkerDbSyncDeleted($dto);
    }

    /**
     * Handle DB sync cleared message from worker (worker-level broadcast).
     *
     * @param WorkerDbSyncClearedMessageDTO $dto DTO with cleared collection data
     */
    private function handleWorkerDbSyncClearedMessage(WorkerDbSyncClearedMessageDTO $dto): void
    {
        $this->agentManager->handleWorkerDbSyncCleared($dto);
    }

    /**
     * Handle the whole-database re-hydrate announcement from a worker (HIL-479).
     *
     * The frame carries nothing but its announcer, so nothing is unwrapped here beyond that: the
     * daemon has to learn that the database was replaced, pass the fact on, and remember who to
     * report back to once every process has re-read (HIL-436).
     *
     * @param WorkerDbReHydrateMessageDTO $dto Announcement naming the agent that replaced the database, if any
     */
    private function handleWorkerDbReHydrateMessage(WorkerDbReHydrateMessageDTO $dto): void
    {
        $this->agentManager->handleWorkerDbReHydrate($dto->agentId, $dto->rehydrateId);
    }

    /**
     * Handle the access re-decision announcement from a worker (HIL-644).
     *
     * The frame names a person and no page, because the announcing worker holds neither the
     * other workers' subscriptions nor an answer to who is behind a connection. Nothing is
     * decided here: the master queues the fact and fans it back out to every worker of the
     * node, each of which sweeps its own mirror.
     *
     * @param WorkerPageAccessReassessMessageDTO $dto Announcement naming the user whose rights changed
     * @throws InvalidArgumentException When the queued announcement carries an empty name
     */
    private function handleWorkerPageAccessReassessMessage(WorkerPageAccessReassessMessageDTO $dto): void
    {
        $this->agentManager->handleWorkerPageAccessReassess($dto);
    }

    /**
     * Handle the by-connection re-decision announcement from a worker (HIL-652).
     *
     * The frame names sockets and no page, and unlike its twin it names nobody at all - that is
     * what lets it outlive the write it follows. Nothing is decided here: the master queues the
     * fact and fans it back out to every worker of the node.
     *
     * @param WorkerPageAccessReassessConnectionsMessageDTO $dto Announcement naming the connections that lost their person
     * @throws InvalidArgumentException When the queued announcement carries an empty name
     */
    private function handleWorkerPageAccessReassessConnectionsMessage(
        WorkerPageAccessReassessConnectionsMessageDTO $dto,
    ): void {
        $this->agentManager->handleWorkerPageAccessReassessConnections($dto);
    }

    /**
     * Handle one worker's answer to the re-hydrate announcement (HIL-436).
     *
     * The answering worker is identified by the link the frame arrived on, not by the frame, so
     * a worker cannot answer on somebody else's behalf.
     *
     * @param WorkerDbReHydratedDTO $dto That worker's verdict on re-reading its collections
     */
    private function handleWorkerDbReHydratedMessage(WorkerDbReHydratedDTO $dto): void
    {
        if (!$this->isRegistered) {
            return;
        }
        $this->agentManager->handleWorkerDbReHydrated($this, $dto);
        if ($dto->round !== $this->registrationDbReHydrateRound) {
            return;
        }
        if (!$dto->ok) {
            Logger::warning('Worker could not confirm the database replacement after registration', [
                'worker' => $this->workerIndex,
                'round' => $dto->round,
                'error' => $dto->error,
            ]);
            return;
        }
        $latest = $this->workerServer->registrationDbReHydrateFor($this, $this->registrationLaunch);
        if ($latest !== null && $latest->round > $dto->round) {
            return;
        }
        $this->registrationDbReHydrateRound = null;
        $this->workerServer->noteWorkerReadyForWork();
    }

    /** @return bool Whether agent starts must wait for this registration's catalog confirmation */
    public function awaitingRegistrationDbReHydrate(): bool
    {
        return $this->registrationDbReHydrateRound !== null;
    }

    /** @return bool Whether this connection finished registration and can still take a database replacement */
    public function canReceiveDbReHydrate(): bool
    {
        return $this->isRegistered() && !$this->linkClosed && !$this->shouldClose();
    }

    /**
     * Delivers the original connection's database replacement after its registration acknowledgement.
     *
     * @param int $round Round carried by the frame
     * @param string $frame Encoded WorkerDbReHydrateMessageDTO shared by the announcement's delivery cohort
     * @param bool $registration Whether this link registered outside the round's original participant cohort
     */
    public function sendDbReHydrate(int $round, string $frame, bool $registration = false): void
    {
        if (!$this->canReceiveDbReHydrate()
            || ($this->lastReHydrateRoundSent !== null && $this->lastReHydrateRoundSent >= $round)) {
            return;
        }

        if ($registration || $this->awaitingRegistrationDbReHydrate()) {
            $this->registrationDbReHydrateRound = $round;
        }
        $this->send($frame);
        $this->lastReHydrateRoundSent = $round;
        $this->noteOrderSent(WorkerDbReHydrateMessageDTO::MESSAGE_TYPE);
    }

    /**
     * Send the aggregated re-hydrate verdict to the worker hosting the announcing agent (HIL-436), as a
     * frame naming that agent: behind a signal to it still waiting for its turn, as it stood before.
     *
     * @param DbReHydrateCompleteDTO $dto Verdict addressed to the agent that announced the swap
     */
    public function sendDbReHydrateComplete(DbReHydrateCompleteDTO $dto): void
    {
        Logger::debug(
            "Sending db_rehydrate_complete signal to worker [agentId={$dto->agentId}]"
            . " [complete=" . ($dto->complete ? 'true' : 'false') . "] [workerIndex={$this->workerIndex}]",
        );

        if ($dto->agentId === null) {
            $this->send($dto->toJson());

            return;
        }
        $this->sendNamingAgent($dto->agentId, $dto->toJson());
    }

    /**
     * The ordinary RT stream of this worker link, both directions: the worker's own writes in,
     * and this node's writes out to it. Opened on first use, so the link instance is its epoch.
     * Once it has read every part it took, the frames set aside behind them go back to the head of the
     * buffer and are parsed again, in their order, ahead of what arrived after them. A row it holds
     * after refusing the worker's write is marked by the master, which tells the other workers that
     * read the row; without a master's mark it is marked in this process alone. Once the link has closed, an
     * operation the stream had not read through is refused instead of handed to the dispatch ({@see self::onClose()}).
     *
     * @return RtSyncStreamChannel Stream of this link
     */
    public function rtSyncStream(): RtSyncStreamChannel
    {
        if ($this->rtSyncStream === null) {
            $link = WeakReference::create($this);
            $hold = $this->rtSyncStreamHold;
            $this->rtSyncStream = new RtSyncStreamChannel(
                static function (RtSyncStreamFrame $frame) use ($link): void {
                    $link->get()?->send((new WorkerRtSyncStreamDTO($frame))->toJson());
                },
                static function (
                    RtSyncStreamOperation $operation, Closure $settled, ?object $receipt = null, ?SignalDispatch $origin = null,
                ) use ($link): void {
                    $client = $link->get();
                    if ($client === null || $client->linkClosed) {
                        $settled(false, $origin);

                        return;
                    }
                    $client->agentManager->handleWorkerRtSyncStream($operation, $settled, $origin);
                },
                $this->rtSyncStreamWake,
                static function () use ($link): void {
                    $client = $link->get();
                    if ($client === null || !$client->hasRtHeldInput() || $client->linkClosed) {
                        return;
                    }
                    if ($client->nativeRtHold !== null) {
                        $client->nativeRtReleases ??= new SplStack();
                        $client->nativeRtReleases->push($client->nativeRtHold);
                        $client->nativeRtHold = null;
                        $client->heldOrderKeys = [];
                        $client->continueReadBuffer();
                        return;
                    }
                    // A real release is one new parsing opportunity, even without another worker write.
                    $client->replayedBytes += strlen($client->heldForRtSyncStream);
                    $client->readBuffer = $client->heldForRtSyncStream . $client->readBuffer;
                    $client->heldForRtSyncStream = '';
                    $client->heldOrderKeys = [];
                    $client->continueReadBuffer();
                },
                staleness: $hold === null ? null : static function (
                    string $collectionKey,
                    array $stateIds,
                    ?float $since,
                    ?SignalDispatch $origin = null,
                ) use ($link, $hold): void {
                    $client = $link->get();
                    if ($client !== null) {
                        $hold($client->workerIndex, $collectionKey, $stateIds, $since, $origin);
                    }
                },
            );
            $this->rtSyncStream->setReplicaFreezePreparation($this->rtReplicaFreezePreparation);
        }

        return $this->rtSyncStream;
    }

    /** @param Closure(RtSyncStreamChannel): void $prepare Prepares fences for this worker's original slot */
    public function setRtReplicaFreezePreparation(Closure $prepare): void
    {
        $this->rtReplicaFreezePreparation = $prepare;
        $this->rtSyncStream?->setReplicaFreezePreparation($prepare);
    }

    /**
     * @param ?Closure(RtSyncStreamChannel, ?SignalDispatch): void $wake The master's pass this link's stream is pumped on
     */
    public function setRtSyncStreamWake(?Closure $wake): void
    {
        $this->rtSyncStreamWake = $wake;
    }

    /**
     * @param ?Closure(int, string, list<string>, ?float, ?SignalDispatch): void $hold The master's mark of rows this link's stream holds,
     *        given this link's worker
     */
    public function setRtSyncStreamHold(?Closure $hold): void
    {
        $this->rtSyncStreamHold = $hold;
    }

    /**
     * Handle the RT collections a started agent owns, reported by its worker.
     *
     * @param WorkerRtSourceRegisteredDTO $dto DTO with the agent and the collections it took
     */
    private function handleWorkerRtSourceRegisteredMessage(WorkerRtSourceRegisteredDTO $dto): void
    {
        $this->agentManager->handleRtSourceRegistered($dto);
    }

    /**
     * Handle the release of the RT collections a stopped agent owned.
     *
     * @param WorkerRtSourceReleasedDTO $dto DTO with the agent that stopped
     */
    private function handleWorkerRtSourceReleasedMessage(WorkerRtSourceReleasedDTO $dto): void
    {
        $this->agentManager->handleRtSourceReleased($dto);
    }

    /**
     * Handle everything one worker reads, and answer the collections it has just taken up.
     *
     * The map entry is what starts addressing deltas here. A collection whose copy is confirmed is
     * answered in the same step, so every delta after it reaches the worker behind the state it
     * applies to. One whose copy is still awaited is not: the worker is sent its deltas meanwhile,
     * ahead of its first snapshot, and takes them onto a copy it holds nothing of - the rows they miss
     * are held there until that snapshot gives them a base. The worker publishes nothing for the
     * collection before that snapshot, so no reader is answered out of what those deltas left.
     *
     * What the answer carries is where the two kinds part (HIL-750). An RT collection is sent
     * its rows, because the master's replica is the only copy the worker can be given: a snapshot
     * the link's RT stream cuts as it takes it ({@see self::streamRtSnapshot()}), so it reaches the
     * worker behind every write the stream took before it and ahead of every write after it. The
     * snapshot is cut once the master's copy is confirmed: a collection this node starts reading
     * waits for every node its announcement reached to answer, and the worker waits with it
     * ({@see RtCopyConfirmation}, {@see self::sendConfirmedRtSnapshot()}). A DB
     * collection is sent a bare confirmation: its rows are in the database the worker reads for
     * itself, so the only thing it is missing is the word that it is in the map.
     *
     * The snapshot is marked with the number of the report, now or once the copy is confirmed: the
     * worker publishes a snapshot of a collection only for the report that added it or a later one.
     *
     * @param WorkerSourceInterestDTO $dto DTO with every RT and DB collection that worker reads
     * @throws InvalidFormatException When a standalone row's set field is malformed
     * @throws NativeLogicException When a collection's version pages have closed
     * @throws InvalidArgumentException Never: a fresh allowance is valid
     */
    private function handleWorkerSourceInterestMessage(WorkerSourceInterestDTO $dto): void
    {
        if (!$this->isRegistered() || $this->linkClosed || $this->shouldClose()) {
            return;
        }
        $added = $this->agentManager->handleSourceInterest($dto, $this->workerIndex, $this);
        $this->sourceInterestNumber = $dto->announcement;
        $this->rtInterestSince = array_intersect_key($this->rtInterestSince, array_fill_keys($dto->rtCollections, true));

        foreach ($added[SourceChange::KIND_RT] as $collectionKey) {
            $this->rtInterestSince[$collectionKey] = $dto->announcement;
            if ($this->agentManager->rtCopyConfirmation()->admits($collectionKey, $this->workerIndex, $dto->announcement, $this)) {
                $this->streamRtSnapshot($collectionKey, $dto->announcement);
            }
        }

        foreach ($added[SourceChange::KIND_DB] as $collectionKey) {
            $this->send((new WorkerDbInterestReadyMessageDTO(collectionKey: $collectionKey))->toJson());
        }
    }

    /**
     * Answer a worker's request for one more snapshot of an RT collection it reads: its copy lost
     * its base - its stream held a row, or a snapshot it staged was canceled. A collection the worker
     * no longer reads is not sent: frames of it stopped being addressed there, and the snapshot of
     * its next interest is cut then. A copy still awaited here is sent once it is confirmed. The
     * snapshot is marked with the number of the last interest report of the worker: the request
     * comes after the report that added the collection, so the number is never older than that one.
     *
     * @param WorkerRtSnapshotRequestDTO $dto DTO naming the collection
     * @throws InvalidFormatException When a standalone row's set field is malformed
     * @throws NativeLogicException When the collection's version pages have closed
     * @throws InvalidArgumentException Never: a fresh allowance is valid
     */
    private function handleWorkerRtSnapshotRequestMessage(WorkerRtSnapshotRequestDTO $dto): void
    {
        if (!$this->isRegistered() || !$this->agentManager->isCurrentReaderWorker($this) || !$this->agentManager->workerReaderMap()->holds(
            AgentManagerDaemon::workerHolderId($this->workerIndex),
            SourceChange::KIND_RT,
            $dto->collectionKey,
        )) {
            return;
        }
        if ($this->agentManager->rtCopyConfirmation()->admits($dto->collectionKey, $this->workerIndex, $this->sourceInterestNumber, $this)) {
            $this->streamRtSnapshot($dto->collectionKey, $this->sourceInterestNumber);
        }
    }

    /** @return array<string, int> RT interests currently reported by this exact link */
    public function rtReadInterests(): array
    {
        return $this->rtInterestSince;
    }

    /**
     * @param string $collectionKey Collection of the original request
     * @param int $announcement Report the snapshot would answer
     * @return bool Whether that report still belongs to this subscription on this link
     */
    public function awaitsRtSnapshotFor(string $collectionKey, int $announcement): bool
    {
        $since = $this->rtInterestSince[$collectionKey] ?? null;
        return !$this->linkClosed && !$this->shouldClose() && $since !== null && $announcement >= $since
            && $this->agentManager->isCurrentReaderWorker($this);
    }

    /**
     * Sends the worker the snapshot of an RT collection it waited for while this node's copy of it
     * was awaited ({@see RtCopyConfirmation::admits()}), now that the copy is confirmed. A worker
     * that stopped reading the collection meanwhile is sent nothing.
     *
     * @param string $collectionKey Collection whose copy was confirmed
     * @param int $announcement Number of the interest report the worker waited with ({@see RtCopyConfirmation::admits()})
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @throws InvalidFormatException When a standalone row's set field is malformed
     * @throws NativeLogicException When the collection's version pages have closed
     * @throws InvalidArgumentException Never: a fresh allowance is valid
     */
    public function sendConfirmedRtSnapshot(string $collectionKey, int $announcement, ?SignalDispatch $origin = null): void
    {
        if ($this->isRegistered() && $this->agentManager->workerReaderMap()->holds(
            AgentManagerDaemon::workerHolderId($this->workerIndex),
            SourceChange::KIND_RT,
            $collectionKey,
        )) {
            $this->streamRtSnapshot($collectionKey, $announcement, $origin);
        }
    }

    /**
     * Puts a snapshot of one RT collection of this node into the worker's stream, cut now, with the
     * moments this node's copy of its rows froze.
     *
     * @param string $collectionKey Collection to cut
     * @param int $announcement Number of the worker's interest report the snapshot answers
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @throws InvalidFormatException When a standalone row's set field is malformed
     * @throws NativeLogicException When the collection's version pages have closed
     * @throws InvalidArgumentException Never: a fresh allowance is valid
     */
    private function streamRtSnapshot(string $collectionKey, int $announcement, ?SignalDispatch $origin = null): void
    {
        $scope = RtSnapshotScope::whole();
        $marks = RtStaleness::cut($collectionKey);
        $tail = $this->groupAttemptIndex?->lastIdentity();
        $master = $tail === null ? null : $this->workerServer->groupAttempts;
        $read = $master?->captureWorkerGroupSnapshot($collectionKey, $scope);
        $stream = $this->rtSyncStream();
        $snapshot = $stream->sendSnapshot($collectionKey, $scope, staleRows: $marks, announcement: $announcement, origin: $origin);
        if ($read !== null && $snapshot !== null && $read->export->revision() === $snapshot->cutRevision
            && $stream->outgoingRevision() === $snapshot->revision) {
            $turn = new WorkerGroupSnapshotTurn();
            $current = fn (): bool => $this->rtSyncStream === $stream && $this->canReturnGroupResult()
                && $this->awaitsRtSnapshotFor($collectionKey, $announcement)
                && $this->agentManager->workerReaderMap()->holds(
                    AgentManagerDaemon::workerHolderId($this->workerIndex), SourceChange::KIND_RT, $collectionKey,
                );
            $work = $master->retireGroupAttemptsAtWorkerSnapshot($this, $read, $snapshot, $tail, $current, $turn);
            $work->current();
            $stream->reserveFreezeTurn(
                static fn (): bool => true,
                function () use ($snapshot, $work, $turn): bool {
                    if ($snapshot->isLost()) {
                        return true;
                    }
                    if (!$turn->complete) {
                        $work->next();
                        return false;
                    }
                    if (!$turn->outputs->isEmpty()) {
                        $frame = $turn->outputs->dequeue();
                        $this->queueInTurnWrite($frame->toJson(), $this->canReturnGroupResult(...));
                    }
                    return $turn->outputs->isEmpty();
                },
            );
            $master->wakeRtSyncStream($stream, $origin);
        }
    }

    /**
     * @param WorkerGroupJoinDTO $dto Admitted membership on the original connection generation
     */
    private function handleGroupJoinMessage(WorkerGroupJoinDTO $dto): void
    {
        $join = $dto->data;
        if ($join->requestId === null) {
            return;
        }
        try {
            $operation = new ConnectionsGroupOperation(
                ConnectionsOrderKind::JoinGroup, $join->membershipGeneration, $join->group, $join->params, $join->family,
                groupJoinAttemptId: $join->groupJoinAttemptId,
            );
        } catch (PeerTransportException) {
            $this->sendGroupOperationResult(new GroupOperationResultDTO($join->requestId, null));
            return;
        }
        $this->submitGroupAttempt($join->requestId, $join->acceptKey, $operation);
    }

    /**
     * @param string $requestId Attempt on the originating link
     * @param string $acceptKey Connection named by the request
     * @param ConnectionsGroupOperation $operation Requested effect on the socket master
     */
    private function submitGroupAttempt(string $requestId, string $acceptKey, ConnectionsGroupOperation $operation): void
    {
        if (!$this->canReturnGroupResult()) {
            return;
        }

        $master = $this->workerServer->groupAttempts;
        if ($master === null || $acceptKey === '') {
            $this->sendGroupOperationResult(new GroupOperationResultDTO($requestId, null));
            return;
        }
        $agent = null;
        $source = null;
        $admission = null;
        $slot = null;
        if ($operation->groupJoinAttemptId !== null) {
            [$admission, $agent, $source] = $this->browserGroupAdmissions[$operation->groupJoinAttemptId] ?? [null, null, null];
            if ($admission?->acceptKey !== $acceptKey
                || $admission->operation->membershipGeneration !== $operation->membershipGeneration) {
                $this->sendGroupOperationResult(new GroupOperationResultDTO($requestId, ConnectionOrderResult::Stale));
                return;
            }
            $slot = $this->forgetBrowserGroupAdmission($operation->groupJoinAttemptId);
        }
        $master->submitWorkerGroupAttempt($this, $requestId, $acceptKey, $operation, $agent, $source, $admission, $slot);
    }

    /**
     * @param SignalDTO $signal Original browser subscription bound to this IPC
     * @param AgentDaemonInterface $agent Exact owner selected for the handoff
     * @throws PeerTransportException When the addressed revocation is incomplete
     */
    public function rememberBrowserGroupAdmission(SignalDTO $signal, AgentDaemonInterface $agent): void
    {
        $data = $signal->data;
        $id = $signal->meta[SignalDTO::GROUP_JOIN_ATTEMPT_ID] ?? null;
        $generation = $signal->meta[SignalDTO::GROUP_MEMBERSHIP_GENERATION] ?? null;
        if (!$data instanceof WebSocketGroupSubscribeSignalDTO || !is_string($id) || !is_int($generation)) {
            return;
        }
        $revocation = new ConnectionsGroupRequest(
            $data->acceptKey,
            new ConnectionsGroupOperation(
                ConnectionsOrderKind::RevokeGroupJoin, $generation, $data->group ?? $signal->signalName->getName(), groupJoinAttemptId: $id,
            ),
            generationWitnessed: $this->workerServer->groupAttempts?->confirmedGroupGeneration($data->acceptKey) === $generation,
        );
        $source = $signal->signalSource instanceof PeerGroupRequestSource ? $signal->signalSource : null;
        if (!$this->canReturnGroupResult()) {
            $this->workerServer->groupAttempts?->revokeWorkerBrowserJoin($revocation, $source?->session);
            return;
        }
        if (isset($this->browserGroupAdmissions[$id])) {
            return;
        }
        $this->browserGroupAdmissions[$id] = [$revocation, $agent, $source];
        $slot = ++$this->lastGroupAttemptSlot;
        $this->browserGroupSlots[$id] = $slot;
        $this->retainGroupAttemptSlot($slot, $revocation);
        $this->workerServer->groupAttempts?->noteLocalGroupJoinHandoff($signal, $this);
    }

    /** @param SignalDTO $signal Browser admission queued for delivery on this link */
    public function mayWriteBrowserGroupAdmission(SignalDTO $signal): bool
    {
        $id = $signal->meta[SignalDTO::GROUP_JOIN_ATTEMPT_ID] ?? null;
        return !is_string($id) || isset($this->browserGroupAdmissions[$id]);
    }

    /**
     * @param DaemonGroupAdmissionCanceledDTO $fact Pending admission withdrawn by its socket master
     * @param ?ConnectionsApplied $source Authenticated coordinates for a remote cancellation
     * @return ConnectionOrderResult Whether this IPC still held the admission
     */
    public function cancelBrowserGroupAdmission(
        DaemonGroupAdmissionCanceledDTO $fact, ?ConnectionsApplied $source,
    ): ConnectionOrderResult {
        [$request, , $from] = $this->browserGroupAdmissions[$fact->groupJoinAttemptId] ?? [null, null, null];
        if ($request?->acceptKey !== $fact->acceptKey || $request->operation->membershipGeneration !== $fact->membershipGeneration
            || $from?->session->nodeId !== $source?->originNodeId || $from?->session->remoteStart !== $source?->originStart) {
            return ConnectionOrderResult::Stale;
        }
        $this->forgetBrowserGroupAdmission($fact->groupJoinAttemptId);
        $this->sendBrowserGroupAdmissionCanceled($fact);
        return ConnectionOrderResult::Applied;
    }

    /**
     * @param ?string $acceptKey Connection covered by the fact, or null for a whole owner or link
     * @param ?int $throughGeneration Largest retired generation, or null for every generation in scope
     * @param ?AgentDaemonInterface $agent Exact stopped execution, when only its attempts are affected
     * @param bool $closed Whether the worker needs a physical closure fact independently of RT
     * @param ?string $socketNode Original source of a remote closure fact
     * @throws InvalidFormatException Never: the original browser join supplies the cancellation fields
     */
    public function forgetBrowserGroupAdmissions(
        ?string $acceptKey = null, ?int $throughGeneration = null, ?AgentDaemonInterface $agent = null, bool $closed = false,
        ?string $socketNode = null,
    ): void {
        foreach ($this->browserGroupAdmissions as $id => [$request, $owner, $source]) {
            if (($acceptKey !== null && $request->acceptKey !== $acceptKey) || ($agent !== null && $owner !== $agent)
                || ($throughGeneration !== null && $request->operation->membershipGeneration > $throughGeneration)
                || ($closed && $source?->session->nodeId !== $socketNode)) {
                continue;
            }
            $this->forgetBrowserGroupAdmission((string)$id);
            if ($closed) {
                $this->sendBrowserGroupAdmissionCanceled(
                    new DaemonGroupAdmissionCanceledDTO($request->acceptKey, $request->operation->membershipGeneration, $id),
                );
            } else {
                $this->workerServer->groupAttempts?->revokeWorkerBrowserJoin($request, $source?->session);
            }
        }
    }

    /**
     * @param string $acceptKey Connection covered by an ordinary RT announcement
     * @param int $generation Confirmed generation from that announcement
     * @param int $snapshot Last direct snapshot taken by the master
     * @throws InvalidFormatException Never: an ordinary generation announcement creates no cancellation DTO
     */
    public function reconcileBrowserGroupAdmissions(string $acceptKey, int $generation, int $snapshot): void
    {
        foreach ($this->browserGroupAdmissions as [$request]) {
            if ($request->acceptKey === $acceptKey) {
                if ($request->operation->membershipGeneration < $generation) {
                    $this->reconcileBrowserGroupAdmission($request, absent: false);
                } else {
                    $request->witnessGeneration($generation, $snapshot);
                }
            }
        }
    }

    /**
     * @param ConnectionsGroupRequest $request Exact original pre-number admission visited at this IPC
     * @param bool $absent Whether the confirmed cut omitted the connection
     * @return ?DaemonGroupAdmissionCanceledDTO Cancellation to write at the cut when one is owed
     * @throws InvalidFormatException Never: the original browser join supplies the cancellation fields
     */
    public function reconcileBrowserGroupAdmission(ConnectionsGroupRequest $request, bool $absent): ?DaemonGroupAdmissionCanceledDTO
    {
        $id = $request->operation->groupJoinAttemptId;
        if ($id === null || ($this->browserGroupAdmissions[$id][0] ?? null) !== $request) {
            return null;
        }
        $source = $this->browserGroupAdmissions[$id][2];
        $this->forgetBrowserGroupAdmission($id);
        $this->workerServer->groupAttempts?->revokeWorkerBrowserJoin($request, $source?->session);
        return $absent ? new DaemonGroupAdmissionCanceledDTO($request->acceptKey, $request->operation->membershipGeneration, $id) : null;
    }

    /** @param DaemonGroupAdmissionCanceledDTO $fact Released authority on this IPC */
    public function sendBrowserGroupAdmissionCanceled(DaemonGroupAdmissionCanceledDTO $fact): void
    {
        if ($this->canReturnGroupResult()) {
            $this->writeInAgentTurn(null, fn () => $this->queueInTurnWrite($fact->toJson(), $this->canReturnGroupResult(...)), budgeted: true);
        }
    }

    /**
     * @param ?int $tail Last position admitted before a captured RT cut
     * @return iterable<int> Original live slots, in IPC admission order
     */
    public function groupAttemptCandidates(?int $tail = null): iterable
    {
        return $this->groupAttemptIndex?->candidates($tail) ?? [];
    }

    /**
     * @param int $slot Original admission position
     * @return ConnectionsGroupRequest|WorkerGroupAttempt|null Original live admission or subsequent numbered request
     */
    public function groupAttemptAt(int $slot): ConnectionsGroupRequest|WorkerGroupAttempt|null
    {
        return $this->groupAttemptSlots[$slot] ?? null;
    }

    /**
     * @param WorkerGroupAttempt $attempt Issued request on this IPC
     * @param ?int $admissionSlot Original pre-number position, when this was a browser handoff
     */
    public function trackGroupAttempt(WorkerGroupAttempt $attempt, ?int $admissionSlot): void
    {
        $slot = $admissionSlot ?? ++$this->lastGroupAttemptSlot;
        $attempt->slot = $slot;
        $this->retainGroupAttemptSlot($slot, $attempt);
    }

    /** @param WorkerGroupAttempt $attempt Exact issued request leaving this IPC's ordering index */
    public function untrackGroupAttempt(WorkerGroupAttempt $attempt): void
    {
        if (($this->groupAttemptSlots[$attempt->slot] ?? null) === $attempt) {
            $this->releaseGroupAttemptSlot($attempt->slot);
        }
    }

    /**
     * @param string $id Exact browser handoff id
     * @return ?int Original admission position, when it still waited
     */
    private function forgetBrowserGroupAdmission(string $id): ?int
    {
        $slot = $this->browserGroupSlots[$id] ?? null;
        if ($slot !== null) {
            unset($this->browserGroupSlots[$id]);
            $this->releaseGroupAttemptSlot($slot);
        }
        unset($this->browserGroupAdmissions[$id]);
        return $slot;
    }

    /**
     * @param int $slot Original IPC admission position
     * @param ConnectionsGroupRequest|WorkerGroupAttempt $entry Unnumbered or numbered group debt
     */
    private function retainGroupAttemptSlot(int $slot, ConnectionsGroupRequest|WorkerGroupAttempt $entry): void
    {
        if ($this->groupAttemptSlots === []) {
            $this->workerServer->noteGroupAttemptDebt($this, true);
        }
        $this->groupAttemptSlots[$slot] = $entry;
        ($this->groupAttemptIndex ??= new SignalHoldIndex())->add($slot);
    }

    /** @param int $slot Original IPC position whose debt ended */
    private function releaseGroupAttemptSlot(int $slot): void
    {
        unset($this->groupAttemptSlots[$slot]);
        $this->groupAttemptIndex?->remove($slot);
        if ($this->groupAttemptSlots === []) {
            $this->workerServer->noteGroupAttemptDebt($this, false);
        }
    }

    /** @return bool Whether this exact registered IPC still has its return path */
    public function canReturnGroupResult(): bool
    {
        return $this->isRegistered && !$this->shouldClose && !$this->linkClosed;
    }

    /**
     * @param GroupOperationResultDTO $result Terminal outcome for this IPC
     * @param ?Closure(): bool $current Authority of the original connection at the result's write turn
     * @param ?Closure(): void $retire Ends the master wait once the line starts or its authority is withdrawn
     */
    public function sendGroupOperationResult(GroupOperationResultDTO $result, ?Closure $current = null, ?Closure $retire = null): void
    {
        if (!$this->canReturnGroupResult()) {
            $retire?->__invoke();
            return;
        }
        $this->writeInAgentTurn(null, static fn (self $client) => $client->queueInTurnWrite(
            $result->toJson(), $current, onStarted: $retire, onRevoked: $retire,
        ), budgeted: true, unwritten: $retire);
    }

    /**
     * @param WorkerGroupLeaveAllDTO $dto Exact cutoff received behind the worker's preceding RT writes
     * @throws HilosException When an addressed leave cannot be formed or published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function handleGroupLeaveAllMessage(WorkerGroupLeaveAllDTO $dto): void
    {
        foreach ($dto->data->acceptKeys as $acceptKey) {
            $this->workerServer->groupAttempts?->requestSocketGroupLeave($acceptKey, $dto->data->throughMembershipGeneration);
        }
    }

    /**
     * @param WorkerAgentRestartRequestDTO $dto Page-admitted restart request
     * @throws InvalidFormatException When an unregistered connection presents this control frame
     * @throws LogicException When its server has no page restart door
     * @throws EnvException When the master cannot read the local cluster configuration
     * @throws ClusterConfigurationException When the local cluster identity is invalid
     * @throws ClusterDisabledException When an enabled cluster refuses its identity
     */
    private function handleAgentRestartRequestMessage(WorkerAgentRestartRequestDTO $dto): void
    {
        if (!$this->isRegistered) {
            throw new InvalidFormatException('Agent restart request requires a registered worker');
        }
        $this->workerServer->getPageAgentRestartDoor()->requestPageAgentRestart($dto->data);
    }

    /**
     * @param WorkerVisitDispatch $dispatch Original instance on this link
     * @return bool Whether the local execution still owns this claim
     */
    private function currentVisitDispatch(WorkerVisitDispatch $dispatch): bool
    {
        $agentId = HilosAgentType::HILOS_ANALYTICS_VISITS;
        if ($this->visitDispatch !== $dispatch || !$dispatch->reported || !$this->isRegistered() || $this->isDeparting()
            || !$this->agentManager->isAgentStarted($agentId) || $this->agentManager->getAgent($agentId) !== $dispatch->execution
            || !$dispatch->execution->hasWorkerClient() || $this->awaitsStopReport($agentId)) {
            return false;
        }
        try {
            return $dispatch->execution->getWorkerClient() === $this && $this->workerServer->retainsVisitExecution($this, $dispatch);
        } catch (HilosException $failure) {
            Logger::warning("Visit start unavailable: {$failure->getMessage()}");
            return false;
        }
    }

    /**
     * @param WorkerVisitDispatch $dispatch Locally current execution
     * @return bool Whether the order is confirmed now or the master runs standalone
     */
    private function confirmedVisitDispatch(WorkerVisitDispatch $dispatch): bool
    {
        return $dispatch->placementId === null
            || $dispatch->placementId->equals(Hilos::$cluster->placement()?->confirmedLocalWorkerOrder(HilosAgentType::HILOS_ANALYTICS_VISITS));
    }

    /**
     * @param WorkerVisitClaimDTO $request Numbered observation on this link
     * @throws InvalidFormatException When the outcome cannot be addressed
     */
    private function handleVisitClaim(WorkerVisitClaimDTO $request): void
    {
        $dispatch = $this->visitDispatch;
        $claim = $request->claim;
        $now = TimeHelper::nowMs();
        if ($request->requestId <= $this->lastVisitRequest || $dispatch?->hasGrant()) {
            return;
        }
        $this->lastVisitRequest = $request->requestId;
        if ($now >= $request->deadlineAtMs || $dispatch === null
            || $dispatch->masterStart !== $claim->masterStart || $dispatch->startSequence !== $claim->startSequence
            || !($dispatch->placementId?->equals($claim->placementId) ?? $claim->placementId === null)
            || ($dispatch->request !== null && $now < $dispatch->request->deadlineAtMs)) {
            $this->sendInTurn(new VisitClaimOutcomeDTO(
                $claim->agentId, $claim->claimId, $request->requestId,
                $now >= $request->deadlineAtMs ? DeliveryOutcome::Expired : DeliveryOutcome::Refused,
            )->toJson(), $claim->agentId);
            return;
        }

        $dispatch->request = $request;
        $dispatch->claimEpoch = $this->workerServer->visitClaimEpoch();
        $current = fn (): bool => $dispatch->request === $request && !$dispatch->hasGrant()
            && $this->currentVisitDispatch($dispatch) && $this->confirmedVisitDispatch($dispatch);
        $reply = new PeerRequestReply(function (PeerRequestOutcome $outcome, ?Closure $mayAdmit = null) use ($dispatch, $request, $current): void {
            if ($dispatch->request !== $request || $this->visitDispatch !== $dispatch) {
                return;
            }
            $this->sendVisitOutcome($dispatch, $request, $outcome->outcome, $current, $mayAdmit);
        }, deadlineAtMs: $request->deadlineAtMs);
        $reply->handle(function (PeerRequestReply $reply) use ($claim, $current): void {
            if ($reply->nowMs() >= $reply->deadlineAtMs) {
                $reply->expired();
            } elseif (!$current()) {
                $reply->refuse(DeliveryRefusalReason::StartRefused);
            } elseif ($claim->placementId === null) {
                $reply->done();
            } else {
                Hilos::$cluster->placement()->requestVisitClaim($claim, $reply, $current);
            }
        });
    }

    /**
     * @param WorkerVisitDispatch $dispatch Host execution
     * @param WorkerVisitClaimDTO $request Claim behind the answer
     * @param DeliveryOutcome $outcome Terminal answer
     * @param Closure(): bool $current Exact live worker and request
     * @param ?Closure(): bool $mayAdmit Original placement and authority
     * @throws InvalidFormatException When the outcome cannot be addressed
     */
    private function sendVisitOutcome(
        WorkerVisitDispatch $dispatch, WorkerVisitClaimDTO $request, DeliveryOutcome $outcome, Closure $current, ?Closure $mayAdmit,
    ): void {
        $claim = $request->claim;
        $line = static fn (DeliveryOutcome $answer): string =>
            new VisitClaimOutcomeDTO($claim->agentId, $claim->claimId, $request->requestId, $answer)->toJson();
        if ($outcome !== DeliveryOutcome::Done || TimeHelper::nowMs() >= $request->deadlineAtMs) {
            $dispatch->request = null;
            $this->sendInTurn($line(TimeHelper::nowMs() >= $request->deadlineAtMs ? DeliveryOutcome::Expired : $outcome), $claim->agentId);
            return;
        }

        $permit = static function () use ($request, $current, $mayAdmit): bool {
            try {
                return TimeHelper::nowMs() < $request->deadlineAtMs && $current() && ($mayAdmit === null || $mayAdmit());
            } catch (Throwable $failure) {
                Logger::warning("Visit confirmation lost: {$failure->getMessage()}");
                return false;
            }
        };
        $this->writeInAgentTurn($claim->agentId, function () use ($line, $permit, $request, $dispatch): void {
            $this->queueInTurnWrite(
                $line(DeliveryOutcome::Done), $permit,
                revokedMessage: $line(DeliveryOutcome::Unknown),
                onStarted: function () use ($dispatch, $request): void {
                    if ($this->visitDispatch === $dispatch && $dispatch->request === $request && !$dispatch->hasGrant()) {
                        $dispatch->settleBy = $this->pulseNow() + WorkerVisitDispatch::INSTALL_SECONDS;
                        $this->armVisitTimer($dispatch);
                    }
                },
                onRevoked: static function () use ($dispatch, $request): void {
                    if ($dispatch->request === $request) {
                        $dispatch->request = null;
                    }
                },
            );
        });
    }

    /**
     * @param WorkerVisitDispatch $dispatch Admission whose first byte left the IPC writer
     * @throws EventLoopException When the settlement deadline cannot be armed
     */
    private function armVisitTimer(WorkerVisitDispatch $dispatch): void
    {
        $this->visitTimer ??= $this->circleLoop?->createTimer(fn () => $this->markReady());
        $this->visitTimer?->armAt($dispatch->settleBy);
    }

    /**
     * @param WorkerVisitSettledDTO $report Result of one installation
     * @throws HilosException When replacing the worker execution fails
     */
    private function handleVisitSettled(WorkerVisitSettledDTO $report): void
    {
        $dispatch = $this->visitDispatch;
        if ($dispatch?->settleBy !== null && $dispatch->request?->claim->claimId === $report->claimId) {
            $this->finishVisitDispatch($dispatch, $report->installed && $this->pulseNow() < $dispatch->settleBy);
        }
    }

    /**
     * @param WorkerVisitDispatch $dispatch Execution whose settlement wait ended
     * @param bool $installed Timely confirmation of the write
     * @throws HilosException When replacing the worker execution fails
     */
    private function finishVisitDispatch(WorkerVisitDispatch $dispatch, bool $installed): void
    {
        $dispatch->settleBy = null;
        $dispatch->installed = $installed;
        $this->visitTimer?->close();
        $this->visitTimer = null;
        $this->applyVisitSettlement($dispatch);
    }

    /**
     * @param WorkerVisitDispatch $dispatch Original claim with a fixed result
     * @throws HilosException When replacing the worker execution fails
     */
    private function applyVisitSettlement(WorkerVisitDispatch $dispatch): void
    {
        $dispatch->placementReady = false;
        if (!$this->currentVisitDispatch($dispatch)) {
            $this->retireVisitDispatch();
            return;
        }
        if (!$this->confirmedVisitDispatch($dispatch)) {
            return;
        }
        $this->retireVisitDispatch();
        if ($dispatch->installed) {
            $this->workerServer->settleVisitRestore($dispatch);
        } else {
            $type = HilosAgentType::HILOS_ANALYTICS_VISITS;
            if ($dispatch->placementId !== null) {
                Hilos::$cluster->placement()->suspendLocalPlacement($type, $dispatch->placementId);
            }
            try {
                $this->workerServer->restartAgentHere($type, null, $dispatch->placementId !== null);
            } catch (NativeLogicException $failure) {
                // A roster which failed to stop this execution must lose the worker before another start.
                Logger::error("Visit replacement failed: {$failure->getMessage()}");
                $this->markShouldClose();
            }
        }
    }

    /** Only an actual report crosses this barrier. The ordinary lost-link completion cannot do it. */
    private function confirmVisitStopped(): void
    {
        $stopped = $this->visitStopped;
        $this->visitStopped = null;
        if ($stopped !== null) {
            $this->agentManager->afterStreamedWrites($stopped);
        }
    }

    /** Invalidate queued replies before any stop, replacement or loss can act on the roster. */
    private function retireVisitDispatch(): void
    {
        $this->visitDispatch = null;
        $this->visitTimer?->close();
        $this->visitTimer = null;
    }

    /** @param WorkerProtectedModeEnableDTO $dto Request from this exact worker connection */
    private function handleProtectedModeEnableMessage(WorkerProtectedModeEnableDTO $dto): void
    {
        $this->handleProtectedModeRequest($dto);
    }

    /** @param WorkerProtectedModeDisableDTO $dto Request from this exact worker connection */
    private function handleProtectedModeDisableMessage(WorkerProtectedModeDisableDTO $dto): void
    {
        $this->handleProtectedModeRequest($dto);
    }

    /**
     * @param WorkerProtectedModeEnableDTO|WorkerProtectedModeDisableDTO $dto Numbered request from this worker
     * @throws InvalidFormatException When the worker identity cannot form a valid outcome address
     */
    private function handleProtectedModeRequest(WorkerProtectedModeEnableDTO|WorkerProtectedModeDisableDTO $dto): void
    {
        $index = $dto->data->initiatorAgentIndex;
        $agentId = $this->agentManager->buildAgentId($dto->data->initiatorAgentType, $index === null ? null : (string)$index);
        if ($agentId === null) {
            throw new InvalidFormatException('Missing initiator address on a protected-mode request');
        }
        $reply = $this->protectedModeReply($agentId, $dto);
        $reply->handle(function (PeerRequestReply $reply) use ($dto): void {
            if ($dto->deadlineAtMs <= TimeHelper::nowMs()) {
                $reply->expired();
                return;
            }
            $switch = Hilos::$cluster?->protectedMode();
            if ($switch === null) {
                $reply->refuse(DeliveryRefusalReason::FreezeUnavailable);
                return;
            }
            $reply->defer();
            if ($dto instanceof WorkerProtectedModeDisableDTO) {
                $switch->requestDisable($dto->data, $dto->deadlineAtMs, $reply);
                return;
            }
            $gate = Hilos::$cluster?->protectedModeEntryGate();
            if ($gate !== null) {
                $gate->requestEnter($dto->data, reply: $reply);
            } else {
                $switch->requestEnable($dto->data, $dto->deadlineAtMs, $reply);
            }
        });
    }

    /**
     * @param string $agentId Original sender address
     * @param WorkerProtectedModeEnableDTO|WorkerProtectedModeDisableDTO $request Numbered request received on this connection
     * @return PeerRequestReply Single reply that follows the action through local or peer processing
     */
    private function protectedModeReply(
        string $agentId,
        WorkerProtectedModeEnableDTO|WorkerProtectedModeDisableDTO $request,
    ): PeerRequestReply {
        $link = WeakReference::create($this);
        return new PeerRequestReply(
            static function (PeerRequestOutcome $outcome, ?Closure $mayAdmit) use ($link, $agentId, $request): void {
                $freezeId = $outcome->reply instanceof PeerProtectedModeReadyDTO ? $outcome->reply->freezeId : null;
                $refusal = $outcome->reason === null ? null : new DeliveryRefusal($outcome->reason, $outcome->until);
                $frame = new ProtectedModeRequestOutcomeDTO(
                    $agentId,
                    $request->requestId,
                    new ProtectedModeRequestOutcome($outcome->outcome, $refusal, $freezeId),
                );
                $send = static function () use ($link, $frame, $mayAdmit): void {
                    $link->get()?->sendProtectedModeOutcomeInTurn($frame, $mayAdmit);
                };
                if ($outcome->outcome !== DeliveryOutcome::Done || Hilos::$sr === null) {
                    $send();
                    return;
                }
                // The RT changes were queued first. Take a position behind them before asking
                // the originating client's stream for its own write turn.
                Database::afterCommit(static function () use ($request, $send): void {
                    Hilos::$sr?->queueSignalEnvelope(new ProtectedModeWorkerDispatch($request->data, $send));
                });
            },
            deadlineAtMs: $request->deadlineAtMs,
        );
    }

    /**
     * Takes the outcome's position on the originating link after earlier RT publications.
     *
     * @param ProtectedModeRequestOutcomeDTO $frame Prepared answer for the original request
     * @param ?Closure(): bool $mayAdmit Authority to deliver ready at the RT turn and through its first transport byte
     */
    private function sendProtectedModeOutcomeInTurn(ProtectedModeRequestOutcomeDTO $frame, ?Closure $mayAdmit): void
    {
        $this->writeInAgentTurn($frame->agentId, static function (self $client) use ($frame, $mayAdmit): void {
            if ($mayAdmit === null) {
                $client->send($frame->toJson());
                return;
            }

            $client->queueInTurnWrite($frame->toJson(), static function () use ($mayAdmit): bool {
                try {
                    return $mayAdmit();
                } catch (Throwable $failure) {
                    Logger::warning("Protected-mode IPC reply admission failed: {$failure->getMessage()}");
                    return false;
                }
            }, revokedMessage: new ProtectedModeRequestOutcomeDTO(
                $frame->agentId, $frame->requestId, new ProtectedModeRequestOutcome(DeliveryOutcome::Unknown),
            )->toJson());
        });
    }

    /**
     * @param string $message Original envelope, retained for RT replay when necessary
     * @param bool $replayed Whether this exact line was taken from the released RT prefix
     * @param ?WorkerProtectedModeCircleDTO $frame Part already read by the generic factory, if any
     */
    private function queueCirclePart(string $message, bool $replayed, ?WorkerProtectedModeCircleDTO $frame = null): void
    {
        $this->circlePartPending = true;
        $this->continueReadBuffer(pendingFrame: true);
        $this->workerServer->circleWork()->enqueue($this->consumeCirclePart($message, $replayed, $frame));
    }

    /**
     * @param string $message Original bounded envelope
     * @param bool $replayed Whether this exact line was taken from the released RT prefix
     * @param ?WorkerProtectedModeCircleDTO $frame Part already read by the generic factory, if any
     * @return Generator<int, FreezeJsonScan|int, int> Work before touching the envelope, receiving the part or starting application
     * @throws InvalidFormatException When an internally produced outcome is inconsistent
     */
    private function consumeCirclePart(string $message, bool $replayed, ?WorkerProtectedModeCircleDTO $frame): Generator
    {
        yield min(strlen($message), WorkerProtectedModeCircleDTO::MAX_ENVELOPE_BYTES);
        $request = null;
        try {
            if ($this->linkClosed || $this->shouldClose || $this->readEnded) {
                return;
            }
            if (strlen($message) > WorkerProtectedModeCircleDTO::MAX_ENVELOPE_BYTES) {
                $this->markShouldClose();
                return;
            }
            if (!$replayed && ($this->replayedBytes > 0 || $this->nativeRtReleases?->isEmpty() === false)) {
                // The RT release prepended older frames while this fresh part waited for its turn.
                $this->deferredCirclePart = [$message, $frame];
                return;
            }
            $frame ??= WorkerProtectedModeCircleDTO::fromJson($message);
            $id = $frame->requestId;
            $request = $this->circleInputs[$id] ?? null;
            if ($replayed) {
                if ($request === null || $request->photo === null || $frame->part !== $request->nextPart - 1
                    || $frame->deadlineAtMs !== $request->deadlineAtMs) {
                    return;
                }
                if (!$this->prepareWorkerMessage($frame, $message, true)) {
                    return;
                }
            } else {
                if ($request === null) {
                    if ($id <= $this->lastWindowRequestId) {
                        return;
                    }
                    $this->lastWindowRequestId = $id;
                    $work = $this->workerServer->circleWork();
                    $switch = Hilos::$cluster?->protectedMode();
                    $request = $this->circleInputs[$id] = new WorkerCircleInput(
                        $frame->deadlineAtMs, $work->deferRelease,
                        $switch instanceof StandaloneProtectedMode ? $switch->workerCircleGeneration() : null,
                    );
                    if ($request->deadlineAtMs > $this->protectedModeWindowNowMs()) {
                        $this->armCircleDeadline($id, $request);
                    }
                }
                if ($frame->part < $request->nextPart) {
                    return;
                }
                if ($request->deadlineAtMs <= $this->protectedModeWindowNowMs()) {
                    $this->finishCircle($id, DeliveryOutcome::Expired);
                    return;
                }
                if ($frame->part !== $request->nextPart || $frame->deadlineAtMs !== $request->deadlineAtMs || $request->photo !== null) {
                    $this->finishCircle($id, DeliveryOutcome::Refused);
                    return;
                }
                $runnable = $this->prepareWorkerMessage($frame, $message, false);
                $receive = $request->receive($frame);
                while ($receive->valid()) {
                    $granted = yield $receive->current();
                    if (!$this->ownsCircle($id, $request)) {
                        return;
                    }
                    $receive->send($granted);
                }
                if (!$runnable || $request->photo === null) {
                    return;
                }
            }

            yield from $this->applyCirclePhoto($id, $request);
        } catch (PeerTransportException) {
            if ($request !== null && $this->ownsCircle($frame->requestId, $request)) {
                $this->finishCircle($frame->requestId, DeliveryOutcome::Refused);
            }
        } catch (Throwable $failure) {
            if ($request !== null && $this->ownsCircle($frame->requestId, $request)) {
                $this->finishCircle($frame->requestId, DeliveryOutcome::NotDelivered);
            } else {
                $this->markShouldClose();
            }
            Logger::warning('Worker circle could not advance: ' . get_class($failure));
        } finally {
            $this->circlePartPending = false;
            $this->resumeRetainedRead();
        }
    }

    /**
     * @param int $id Number claimed by this photograph
     * @param WorkerCircleInput $request Exact IPC assembly
     * @return bool Whether a retained request still owns this position
     */
    private function ownsCircle(int $id, WorkerCircleInput $request): bool
    {
        return !$this->linkClosed && !$this->shouldClose && !$this->readEnded && ($this->circleInputs[$id] ?? null) === $request;
    }

    /**
     * @param int $id Number on the original connection
     * @param WorkerCircleInput $request Exact photo whose deadline is armed
     * @throws EventLoopException When the original deadline cannot be armed
     */
    private function armCircleDeadline(int $id, WorkerCircleInput $request): void
    {
        $request->timer = $this->circleLoop?->createTimer(function () use ($id, $request): void {
            $this->workerServer->circleWork()->enqueue($this->expireCircle($id, $request));
        });
        $remaining = max(0, $request->deadlineAtMs - $this->protectedModeWindowNowMs());
        $request->timer?->armAt($this->pulseNow() + $remaining / TimeConstants::MS_PER_SECOND);
    }

    /**
     * @param int $id Number on the original connection
     * @param WorkerCircleInput $request Exact photograph waiting for data or RT release
     * @return Generator<int, int> Paid deadline outcome on that connection
     * @throws InvalidFormatException When an internally produced outcome is inconsistent
     */
    private function expireCircle(int $id, WorkerCircleInput $request): Generator
    {
        yield 0;
        if (!$this->ownsCircle($id, $request)) {
            return;
        }
        if ($request->deadlineAtMs <= $this->protectedModeWindowNowMs()) {
            $this->finishCircle($id, DeliveryOutcome::Expired);
            return;
        }
        try {
            $request->timer?->armAt($this->pulseNow()
                + ($request->deadlineAtMs - $this->protectedModeWindowNowMs()) / TimeConstants::MS_PER_SECOND);
        } catch (EventLoopException $failure) {
            $this->finishCircle($id, DeliveryOutcome::NotDelivered);
            Logger::warning('Cannot rearm worker circle deadline: ' . $failure->getMessage());
        }
    }

    /**
     * @param int $id Number on the original connection
     * @param WorkerCircleInput $request Completed photograph ready in its RT turn
     * @return Generator<int, int> Preparation followed by the start of local application
     * @throws InvalidFormatException When an internally produced outcome is inconsistent
     * @throws Throwable When validated RT values cannot be prepared
     */
    private function applyCirclePhoto(int $id, WorkerCircleInput $request): Generator
    {
        $photo = $request->photo;
        $switch = Hilos::$cluster?->protectedMode();
        $previous = null;
        $equal = false;
        if ($switch instanceof StandaloneProtectedMode) {
            $hashes = null;
            if ($photo->circle->namedCount > 0) {
                $packing = WorkerCircleWork::paidRtSteps(RtRowWriter::encode($photo->circle->sessionTokenHashes, RtRowArena::process()));
                foreach ($packing as $bytes) {
                    yield $bytes;
                    if (!$this->ownsCircle($id, $request)) {
                        return;
                    }
                }
                $hashes = $packing->getReturn();
            }
            yield from $this->publishStandaloneCircle($id, $request, $switch, $hashes);
            return;
        }
        if ($switch instanceof ClusterProtectedMode && $photo->freezeId !== null) {
            do {
                yield 0;
                if (!$this->ownsCircle($id, $request)) {
                    return;
                }
                $previous = $switch->localWindowInputFor($photo->freezeId)?->initiator?->circle;
                $equal = $previous === null ? false : yield from $this->compareCircle($id, $request, $photo->circle, $previous);
                yield 0;
            } while ($this->ownsCircle($id, $request) && $previous !== $switch->localWindowInputFor($photo->freezeId)?->initiator?->circle);
        } else {
            yield 0;
        }

        if (!$this->ownsCircle($id, $request)) {
            return;
        }
        if ($request->deadlineAtMs <= $this->protectedModeWindowNowMs()) {
            $this->finishCircle($id, DeliveryOutcome::Expired);
            return;
        }
        $outcome = DeliveryOutcome::Refused;
        if ($switch !== Hilos::$cluster?->protectedMode()) {
            $this->finishCircle($id, $outcome);
            return;
        }
        try {
            if ($switch instanceof ClusterProtectedMode) {
                $outcome = $switch->acceptWorkerCircle($photo, $previous, $equal);
            }
        } catch (Throwable $failure) {
            Logger::warning('Worker circle application failed: ' . get_class($failure));
        }
        $this->finishCircle($id, $outcome);
    }

    /**
     * @param int $id Number on the original connection
     * @param WorkerCircleInput $request Exact IPC assembly and original deadline
     * @param StandaloneProtectedMode $switch Local freeze owner at preparation
     * @param ?RtRowValues $hashes Packed photograph, absent for an empty circle
     * @param ?RtPreparedDraft $draft Prepared write retained across a pre-publication refusal
     * @return Generator<int, int> Paid work until publication, refusal or a capacity wait
     * @throws InvalidFormatException When an internally produced outcome is inconsistent
     */
    private function publishStandaloneCircle(
        int $id, WorkerCircleInput $request, StandaloneProtectedMode $switch, ?RtRowValues $hashes, ?RtPreparedDraft $draft = null,
    ): Generator {
        do {
            yield 0;
            if (!$this->ownsCircle($id, $request)) {
                return;
            }
            if ($request->deadlineAtMs <= $this->protectedModeWindowNowMs()) {
                $this->finishCircle($id, DeliveryOutcome::Expired);
                return;
            }
            if ($switch !== Hilos::$cluster?->protectedMode() || $switch->workerCircleGeneration() !== $request->standaloneFreeze) {
                $this->finishCircle($id, DeliveryOutcome::Refused);
                return;
            }
            try {
                if ($hashes !== null && ($draft === null || !$draft->isCurrent())) {
                    $preparing = WorkerCircleWork::paidRtSteps(
                        $switch->prepareWorkerCircle($request->photo, $hashes, $request->standaloneFreeze),
                    );
                    foreach ($preparing as $bytes) {
                        yield $bytes;
                        if (!$this->ownsCircle($id, $request)) {
                            return;
                        }
                    }
                    $draft = $preparing->getReturn();
                    if ($draft !== null) {
                        continue;
                    }
                    $outcome = DeliveryOutcome::Refused;
                } else {
                    $outcome = $switch->acceptWorkerCircle($request->photo, $draft, $request->standaloneFreeze);
                }
            } catch (Throwable $failure) {
                Logger::warning('Worker circle application failed: ' . get_class($failure));
                $outcome = DeliveryOutcome::Refused;
            }
            if ($outcome === null && $this->workerServer->circleWork()->transportLoop() !== null) {
                $this->workerServer->circleWork()->waitForRt($request, $this->publishStandaloneCircle($id, $request, $switch, $hashes, $draft));
                return;
            }
            $this->finishCircle($id, $outcome ?? DeliveryOutcome::Refused);
            return;
        } while (true);
    }

    /**
     * @param int $id Number on the original connection
     * @param WorkerCircleInput $request Completed photograph ready in its RT turn
     * @param FreezeCircle $photo New photograph
     * @param FreezeCircle $previous Existing photograph from that generation
     * @return Generator<int, int, mixed, bool> Work before comparing each fragment, then whether both photographs match
     */
    private function compareCircle(int $id, WorkerCircleInput $request, FreezeCircle $photo, FreezeCircle $previous): Generator
    {
        if ($photo->namedCount !== $previous->namedCount || count($photo->sessionTokenHashes) !== count($previous->sessionTokenHashes)) {
            return false;
        }
        foreach ($photo->sessionTokenHashes as $position => $hash) {
            yield 0;
            if (!$this->ownsCircle($id, $request)) {
                return false;
            }
            $before = $previous->sessionTokenHashes[$position];
            $size = strlen($hash);
            if ($size !== strlen($before)) {
                return false;
            }
            for ($offset = 0; $offset < $size; $offset += $bytes) {
                $bytes = min($size - $offset, FreezePayloadRetirement::BYTES_PER_STEP);
                yield $bytes;
                if (!$this->ownsCircle($id, $request) || substr_compare($before, substr($hash, $offset, $bytes), $offset, $bytes) !== 0) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * @param int $id Number on the original connection
     * @param DeliveryOutcome $outcome Logical request's sole outcome
     * @throws InvalidFormatException When an internally produced outcome is inconsistent
     */
    private function finishCircle(int $id, DeliveryOutcome $outcome): void
    {
        $request = $this->circleInputs[$id];
        unset($this->circleInputs[$id]);
        $request->timer?->close();
        $work = $this->workerServer->circleWork();
        $work->cancelRtWait($request);
        $work->enqueue($request->retire());
        $this->finishWindowRequest(
            $id, $request->sender() ?? self::CIRCLE_SENDER_PENDING,
            $outcome, $outcome === DeliveryOutcome::Refused ? new DeliveryRefusal(DeliveryRefusalReason::HandlerFailed) : null,
        );
    }

    /**
     * @param int $workerIndex Address of the departed worker
     * @param array<int, WorkerCircleInput> $inputs Closed connection's incomplete or RT-held photographs
     * @param WorkerCircleWork $work Owner of the queued RT publication attempts
     * @return Generator<int, int> Diagnostics and release after the IPC loses permission to apply
     */
    private static function retireCircleInputs(int $workerIndex, array $inputs, WorkerCircleWork $work): Generator
    {
        while ($inputs !== []) {
            yield 0;
            $id = array_key_last($inputs);
            $input = array_pop($inputs);
            $work->cancelRtWait($input);
            try {
                self::logLostWindowOutcome(
                    $workerIndex, $input->sender() ?? self::CIRCLE_SENDER_PENDING,
                    new ProtectedModeWindowOutcomeDTO($id, DeliveryOutcome::NotDelivered),
                );
            } catch (Throwable $failure) {
                Logger::error('Cannot report lost circle outcome: ' . get_class($failure));
            }
            yield from $input->retire();
        }
    }

    /**
     * Runs the request once, after any RT hold, and returns its outcome on this connection.
     *
     * @param WorkerProtectedModeWindowRequestDTO $request Window request decoded on this IPC
     * @param ?StandaloneWindowAccess $passWindow Original local window held by this request
     * @throws InvalidFormatException When an internally produced outcome is inconsistent
     */
    private function handleProtectedModeWindowRequest(WorkerProtectedModeWindowRequestDTO $request, ?StandaloneWindowAccess $passWindow): void
    {
        $id = $request->requestId;
        if (!isset($this->activeWindowRequests[$id])) {
            return;
        }

        $outcome = DeliveryOutcome::Refused;
        try {
            if ($request->deadlineAtMs <= $this->protectedModeWindowNowMs()) {
                $outcome = DeliveryOutcome::Expired;
            } else {
                $switch = Hilos::$cluster?->protectedMode();
                $payload = $request->payload();
                if ($switch instanceof ClusterProtectedMode) {
                    $outcome = $switch->acceptWindowContribution($payload);
                } elseif ($switch instanceof StandaloneProtectedMode) {
                    if ($this->nativeWindowIpc && $payload instanceof ProtectedModePassSignalData) {
                        $this->queueStandaloneWindowPass($switch, $request, $payload, $passWindow);
                        return;
                    }
                    if ($switch->acceptWindowContribution($payload)) {
                        $outcome = DeliveryOutcome::Done;
                    }
                }
            }
        } catch (Throwable $failure) {
            Logger::error("Protected-mode window request {$id} failed on worker {$this->workerIndex}: " . get_class($failure));
        }

        $this->finishActiveWindowRequest($id, $outcome);
    }

    /**
     * @param StandaloneProtectedMode $mode Original local coordinator
     * @param WorkerProtectedModeWindowRequestDTO $request Exact IPC request and expiry
     * @param ProtectedModePassSignalData $payload Validated local contribution
     * @param ?StandaloneWindowAccess $passWindow Original local window held by this request
     * @throws EventLoopException When the original request deadline cannot be armed
     */
    private function queueStandaloneWindowPass(
        StandaloneProtectedMode $mode,
        WorkerProtectedModeWindowRequestDTO $request,
        ProtectedModePassSignalData $payload,
        ?StandaloneWindowAccess $passWindow,
    ): void {
        $id = $request->requestId;
        if (!$this->ownsStandaloneWindowPass($id)) {
            return;
        }
        $owner = WeakReference::create($this);
        $deadline = $request->deadlineAtMs;
        $work = $this->workerServer->circleWork();
        $wake = $mode->queueWindowPass(
            $passWindow,
            $payload,
            $work,
            static function () use ($owner, $mode, $deadline, $id): bool {
                $worker = $owner->get();
                return $worker?->ownsStandaloneWindowPass($id) === true
                    && Hilos::$cluster?->protectedMode() === $mode && $deadline > $worker->protectedModeWindowNowMs();
            },
            static function (DeliveryOutcome $outcome) use ($owner, $deadline, $id): void {
                $worker = $owner->get();
                if ($worker !== null && ($outcome === DeliveryOutcome::Done || $worker->ownsStandaloneWindowPass($id))) {
                    if ($outcome !== DeliveryOutcome::Done && $deadline <= $worker->protectedModeWindowNowMs()) {
                        $outcome = DeliveryOutcome::Expired;
                    }
                    $worker->finishActiveWindowRequest($id, $outcome);
                }
            },
        );
        $timer = $work->transportLoop()?->createTimer(static function () use ($owner, $wake, $deadline, &$timer): void {
            $worker = $owner->get();
            if ($worker !== null) {
                $remaining = $deadline - $worker->protectedModeWindowNowMs();
                if ($remaining <= 0) {
                    $wake();
                } else {
                    $timer->armAt($worker->pulseNow() + $remaining / TimeConstants::MS_PER_SECOND);
                }
            }
        });
        $this->standalonePassDepartures[$id] = static function () use ($timer, $wake): void {
            $timer?->close();
            $wake();
        };
        $timer?->armAt($this->pulseNow() + max(0, $deadline - $this->protectedModeWindowNowMs()) / TimeConstants::MS_PER_SECOND);
    }

    /**
     * @param int $id Correlation retained on the original IPC
     * @return bool Whether the original worker can still contribute a pass
     */
    private function ownsStandaloneWindowPass(int $id): bool
    {
        return !$this->linkClosed && !$this->shouldClose && !$this->readEnded && isset($this->activeWindowRequests[$id]);
    }

    /**
     * @param int $id Correlation retained on this worker until publication or refusal
     * @param DeliveryOutcome $outcome Sole terminal outcome of the request
     * @throws InvalidFormatException When an internally produced outcome is inconsistent
     */
    private function finishActiveWindowRequest(int $id, DeliveryOutcome $outcome): void
    {
        $sender = $this->takeWindowRequestSender($id);
        if ($sender !== null) {
            $this->finishWindowRequest($id, $sender, $outcome,
                $outcome === DeliveryOutcome::Refused ? new DeliveryRefusal(DeliveryRefusalReason::HandlerFailed) : null);
        }
    }

    /** @return int Current epoch milliseconds for the deadline checked at window dispatch */
    protected function protectedModeWindowNowMs(): int
    {
        return TimeHelper::nowMs();
    }

    /**
     * @param int $requestId Number owned by this connection
     * @return ?string Sender of the request taken for handling, or null when already settled
     */
    private function takeWindowRequestSender(int $requestId): ?string
    {
        $sender = $this->activeWindowRequests[$requestId] ?? null;
        unset($this->activeWindowRequests[$requestId]);
        $depart = $this->standalonePassDepartures[$requestId] ?? null;
        unset($this->standalonePassDepartures[$requestId]);
        $depart?->__invoke();

        return $sender;
    }

    /**
     * @param int $requestId Number owned by this connection
     * @param string $sender Initiator identity from the request
     * @param DeliveryOutcome $outcome Terminal outcome
     * @param ?DeliveryRefusal $refusal Details when the handler refused
     * @throws InvalidFormatException When the outcome is inconsistent
     */
    private function finishWindowRequest(int $requestId, string $sender, DeliveryOutcome $outcome, ?DeliveryRefusal $refusal = null): void
    {
        $frame = new ProtectedModeWindowOutcomeDTO($requestId, $outcome, $refusal);
        if ($this->shouldClose || $this->linkClosed) {
            self::logLostWindowOutcome($this->workerIndex, $sender, $frame);
            return;
        }

        $this->queueWindowWrite($frame->toJson() . "\n");
        $this->windowOutcomeWrites[$this->writePosition + $this->pendingTransportBytes()] = [$frame, $sender];
    }

    /**
     * @param int $workerIndex Address of the departed worker
     * @param string $sender Initiator identity from the request
     * @param ProtectedModeWindowOutcomeDTO $outcome Result the departed worker cannot receive
     */
    private static function logLostWindowOutcome(int $workerIndex, string $sender, ProtectedModeWindowOutcomeDTO $outcome): void
    {
        Logger::warning("Worker {$workerIndex} disconnected before receiving the outcome for {$sender}. " . $outcome->describe());
    }

    /**
     * Detaches held requests and unfinished outcomes from this connection before any diagnostic runs.
     *
     * @throws SocketException When standalone window cleanup cannot report a lost outcome
     */
    private function retireWindowRequests(): void
    {
        if ($this->circleInputs !== []) {
            $work = $this->workerServer->circleWork();
            $work->enqueue(self::retireCircleInputs($this->workerIndex, $this->circleInputs, $work));
            $this->circleInputs = [];
        }
        if ($this->activeWindowRequests === [] && $this->windowOutcomeWrites === []) {
            return;
        }
        $walk = self::walkLostWindowRequests(
            $this->workerIndex, $this->activeWindowRequests, $this->windowOutcomeWrites, $this->standalonePassDepartures,
        );
        $this->activeWindowRequests = [];
        $this->windowOutcomeWrites = [];
        $this->standalonePassDepartures = [];
        if ($this->nativeWindowIpc) {
            $this->workerServer->circleWork()->enqueue($walk);
        } else {
            $this->workerServer->finishLostWindowRequests($walk);
        }
    }

    /**
     * @param int $workerIndex Address of the departed worker
     * @param array<int, string> $waiting Detached request numbers and sender identities
     * @param array<int, array{ProtectedModeWindowOutcomeDTO, string}> $writes Outcomes whose lines were not fully written
     * @param array<int, Closure(): void> $departures Cancellation wakes and deadlines owned by pending local passes
     * @return Generator<int, int> One lost correlation and its sender identity per turn
     * @throws SocketException When any diagnostic failed after all detached correlations had their turn
     */
    private static function walkLostWindowRequests(int $workerIndex, array $waiting, array $writes, array $departures): Generator
    {
        $failure = null;
        while ($waiting !== [] || $writes !== []) {
            try {
                if ($waiting !== []) {
                    $requestId = array_key_first($waiting);
                    $sender = $waiting[$requestId];
                    yield from FreezePayloadRetirement::portions(strlen($sender));
                    unset($waiting[$requestId]);
                    ($departures[$requestId] ?? null)?->__invoke();
                    unset($departures[$requestId]);
                    $outcome = new ProtectedModeWindowOutcomeDTO($requestId, DeliveryOutcome::NotDelivered);
                } else {
                    $offset = array_key_first($writes);
                    [$outcome, $sender] = $writes[$offset];
                    yield from FreezePayloadRetirement::portions(strlen($sender));
                    unset($writes[$offset]);
                }
                self::logLostWindowOutcome($workerIndex, $sender, $outcome);
            } catch (Throwable $reportFailure) {
                $failure ??= $reportFailure;
            }
        }
        if ($failure !== null) {
            throw new SocketException("Worker {$workerIndex}: cannot report lost protected-mode window outcomes", previous: $failure);
        }
    }

    /**
     * Send message to worker, at once: the stream's own parts and answers, the agents' lifecycle,
     * readiness of a DB source interest, sync relays and control frames alike. Only what the
     * worker hands to an agent or to its pages to read against the RT copy waits for the writes
     * streamed before it ({@see self::sendInTurn()}), and so does a frame naming an agent such a
     * frame still waits for ({@see self::sendNamingAgent()}).
     *
     * @param string $message Message to send
     */
    public function send(string $message): void
    {
        if ($this->shouldClose || $this->linkClosed) {
            return;
        }
        $this->queueWrite($message . "\n");
    }

    /**
     * @param string $message Serialized connection order effect without its delimiter
     * @param ?Closure(): bool $inTurn Current reassessment authority at the RT turn and at first write
     * @return ?ConnectionOrderWrite Receipt on this exact link, absent if it cannot take the effect
     */
    public function sendConnectionOrder(string $message, ?Closure $inTurn = null): ?ConnectionOrderWrite
    {
        return $this->sendConnectionOrderInTurn($message, $inTurn);
    }

    /**
     * @param string $message Serialized exact page release without its delimiter
     * @param ConnectionsOrder $order Exact socket, agent, page and token of the release
     * @param ConnectionsApplied $identity Original publisher and start
     * @param Closure(): bool $isCurrent Authority at the RT turn and at the first IPC byte
     * @return ?ConnectionOrderWrite Receipt on this exact link, absent if it cannot take the effect
     */
    public function sendPageReleaseOrder(
        string $message, ConnectionsOrder $order, ConnectionsApplied $identity, Closure $isCurrent,
    ): ?ConnectionOrderWrite {
        $opening = $this->peerPageOpening($order, $identity);
        if ($opening === null || ($opening->identityRouted && isset($this->discardingRestartPageMirrors[$opening->agentId]))) {
            // Identity releases already in the stream keep their turn ahead of the discard.
            return null;
        }
        return $this->sendExactPeerPageRelease($opening, $message, $isCurrent);
    }

    /**
     * @param PeerPageOpening $opening Opening accepted by this IPC
     * @param string $message Serialized exact unsubscribe without its delimiter
     */
    public function releaseClosedPeerPageOpening(PeerPageOpening $opening, string $message): void
    {
        $opening->socketClosed = true;
        $this->sendExactPeerPageRelease($opening, $message);
    }

    /**
     * @param PeerPageOpening $opening Exact opening on this IPC
     * @param string $message Serialized exact unsubscribe without its delimiter
     * @param ?Closure(): bool $isCurrent Authority of the initiating topic order or addressed signal
     * @return ?ConnectionOrderWrite Original line's receipt, absent when this IPC cannot take it
     */
    private function sendExactPeerPageRelease(
        PeerPageOpening $opening, string $message, ?Closure $isCurrent = null,
    ): ?ConnectionOrderWrite {
        if ($opening->releaseWrite !== null && !$opening->releaseWrite->refused) {
            return $opening->releaseWrite;
        }
        $original = WeakReference::create($opening);
        $opening->releaseWrite = $this->sendConnectionOrderInTurn(
            $message,
            fn (): bool => $this->hasRecordedPeerPageOpening($opening) && ($opening->socketClosed || $isCurrent?->__invoke() === true),
            $opening->agentId,
            function () use ($original): void {
                $opening = $original->get();
                if ($opening !== null) {
                    $this->forgetExactPeerPageOpening($opening);
                }
            },
        );
        return $opening->releaseWrite;
    }

    /**
     * @param string $message Serialized IPC line without its delimiter
     * @param ?Closure(): bool $inTurn Current order authority at the RT turn and first write
     * @param ?string $agentId Agent whose IPC turn this order takes
     * @param ?Closure(): void $afterWrite Retirement due on completion of the line
     * @return ?ConnectionOrderWrite Receipt on this exact link, absent if it cannot take the effect
     */
    private function sendConnectionOrderInTurn(
        string $message, ?Closure $inTurn, ?string $agentId = null, ?Closure $afterWrite = null,
    ): ?ConnectionOrderWrite {
        if ($this->shouldClose || $this->linkClosed || $this->getSocket() === null) {
            return null;
        }
        $receipt = new ConnectionOrderWrite($afterWrite);
        if ($inTurn === null && $agentId === null) {
            $this->queueConnectionOrderWrite($receipt, $message);
        } else {
            $this->writeInAgentTurn($agentId, static function (self $client) use ($receipt, $message, $inTurn): void {
                $client->queueConnectionOrderWrite($receipt, $message, $inTurn);
            });
        }
        return $receipt;
    }

    /**
     * @param ConnectionOrderWrite $receipt Completion of this specific line
     * @param string|WorkerWindowFrame $message Serialized ordinary line or fully prepared freeze line
     * @param ?Closure(): bool $permitted Authority before the first byte
     * @param ?Closure(): bool $meter Whether a received reassessment needs freeze accounting now
     */
    private function queueConnectionOrderWrite(
        ConnectionOrderWrite $receipt, string|WorkerWindowFrame $message, ?Closure $permitted = null, ?Closure $meter = null,
    ): void {
        if ($this->shouldClose || $this->linkClosed || ($permitted !== null && !$permitted())) {
            $receipt->refuse();
            $this->workerServer->noteWorkerCapacityChanged();
            return;
        }

        $offset = $this->writePosition + $this->pendingTransportBytes();
        $length = $message instanceof WorkerWindowFrame ? $message->bytes : strlen($message) + strlen("\n");
        $receipt->admit($offset + $length);
        ($this->connectionOrderWrites ??= new SplQueue())->enqueue($receipt);
        if ($permitted === null && is_string($message)) {
            $this->send($message);
            return;
        }
        $admit = function () use ($permitted, $receipt): bool {
            if ($permitted !== null && !$permitted()) {
                if (!$receipt->refused) {
                    $receipt->refuse();
                    $this->workerServer->noteWorkerCapacityChanged();
                }
                return false;
            }
            return true;
        };
        if ($message instanceof WorkerWindowFrame) {
            ($this->writePermissions ??= new SplQueue())->enqueue(new WorkerWritePermission(
                $offset, $length, $admit, false, true, null, $receipt->start(...), null,
            ));
            $this->openWindowOutput()->appendFrame($message, $meter);
            $this->markReady();
        } else {
            $this->queueInTurnWrite($message, $admit, onStarted: $receipt->start(...));
        }
    }

    /**
     * @param string $message Serialized IPC line without its delimiter
     * @param ?Closure(): bool $permitted Admission at the stream turn and before its first transport byte
     * @param bool $batchable Whether adjacent direct signal permissions can share one write
     * @param bool $checkAtOffset Whether to check permission at the first transport byte
     * @param ?string $revokedMessage Replacement IPC line without its delimiter, or null to discard
     * @param ?Closure(): void $onStarted Observation of the first accepted byte
     * @param ?Closure(): void $onRevoked Outcome of an unwritten line that lost its permission
     */
    private function queueInTurnWrite(
        string $message, ?Closure $permitted, bool $batchable = false, bool $checkAtOffset = false,
        ?string $revokedMessage = null, ?Closure $onStarted = null, ?Closure $onRevoked = null,
    ): void {
        if ($this->shouldClose || $this->linkClosed) {
            return;
        }
        if ($permitted === null) {
            $this->send($message);
        } elseif ($permitted()) {
            $bytes = $message . "\n";
            $this->writePermissions ??= new SplQueue();
            $this->writePermissions->enqueue(new WorkerWritePermission(
                $this->writePosition + $this->pendingTransportBytes(), strlen($bytes), $permitted, $batchable,
                $checkAtOffset || $revokedMessage !== null, $revokedMessage === null ? null : $revokedMessage . "\n",
                $onStarted, $onRevoked,
            ));
            if ($checkAtOffset) {
                $this->queueWindowWrite($bytes);
            } else {
                $this->queueWrite($bytes);
            }
        } else {
            if ($revokedMessage !== null) {
                $this->send($revokedMessage);
            }
            $onRevoked?->__invoke();
        }
    }

    /** @param string $bytes Complete, serialized freeze IPC line */
    private function queueWindowWrite(string $bytes): void
    {
        if ($this->windowOutput === null && $this->nativeWindowIpc) {
            $this->openWindowOutput();
        }
        if ($this->windowOutput === null) {
            $this->queueWrite($bytes);
            return;
        }
        $this->windowOutput->append($bytes, true);
        $this->markReady();
    }

    /** @return WorkerWindowOutput Existing fragment queue, or the ordinary writer handed over without a copy */
    private function openWindowOutput(): WorkerWindowOutput
    {
        if ($this->windowOutput === null) {
            $this->windowOutput = new WorkerWindowOutput($this->writeBuffer);
            $this->writeBuffer = '';
        }
        return $this->windowOutput;
    }

    /**
     * @param string $bytes Newly serialized output
     * @param bool $replace Whether to replace the buffer, used only by the generic HTTP writer
     */
    protected function queueWrite(string $bytes, bool $replace = false): void
    {
        if ($this->windowOutput === null) {
            parent::queueWrite($bytes, $replace);
            return;
        }
        $this->windowOutput->append($bytes, false);
        $this->markReady();
    }

    /** @return int Bytes still owned by this physical writer */
    protected function pendingTransportBytes(): int
    {
        return $this->windowOutput?->bytes() ?? parent::pendingTransportBytes();
    }

    /** @return int Bytes limited by the worker IPC's ordinary outbound cap */
    protected function outboundBackpressureBytes(): int
    {
        return $this->pendingTransportBytes() + $this->windowSubscribeBytes;
    }

    /** @param int $written Bytes accepted from the original output head */
    protected function consumeWrittenBytes(int $written): void
    {
        if ($this->windowOutput === null) {
            parent::consumeWrittenBytes($written);
            return;
        }
        $this->windowOutput->consume($written);
        if ($this->windowOutput->bytes() === 0) {
            $this->windowOutput = null;
        }
    }

    /**
     * The upload's first-byte check can raise {@see RtActionsStateCollectionNullException} for a missing collection
     * or {@see RtCollectionNotReadableException} for an unreadable declaration. Both reach the caller of {@see AbstractClient::write()}.
     *
     * @return string Runnable IPC prefix ending before the next independently guarded line
     * @throws InvalidArgumentException Never: the window writer uses nonnegative lengths
     */
    protected function bytesToWrite(): string
    {
        if ($this->windowOutput !== null) {
            return $this->windowBytesToWrite($this->windowOutput);
        }
        if ($this->writePermissions === null) {
            return parent::bytesToWrite();
        }

        $line = $this->writePermissions->bottom();
        $prefix = $line->offset - $this->writePosition;
        if ($line->checkAtOffset && $prefix > 0) {
            return substr($this->writeBuffer, 0, $prefix);
        }
        if ($line->checkAtOffset && !$this->workerServer->circleWork()->reserveTransport($line->length)) {
            $this->markReady();
            return '';
        }
        if (($line->permitted)()) {
            foreach ($this->writePermissions as $next) {
                if ($next !== $line && ($next->checkAtOffset || !$line->batchable || !$next->batchable || !($next->permitted)())) {
                    return substr($this->writeBuffer, 0, $next->offset - $this->writePosition);
                }
            }
            return parent::bytesToWrite();
        }
        if ($prefix > 0) {
            return substr($this->writeBuffer, 0, $prefix);
        }

        // The empty string is the byte-buffer identity for a discarded line.
        $replacement = (string)$line->replacement;
        $this->writeBuffer = $replacement . substr($this->writeBuffer, $line->length);
        // Keep the logical offsets of every subsequent line across a removal or replacement.
        $this->writePosition = $this->writeBuffer === '' ? 0 : $line->offset + $line->length - strlen($replacement);
        $this->forgetWritePermission();
        $line->onRevoked?->__invoke();
        if ($this->writePermissions !== null) {
            // Resolve at most one revoked line per ready portion.
            $this->markReady();
            return '';
        }

        return parent::bytesToWrite();
    }

    /**
     * @param WorkerWindowOutput $output Original fragments of the physical writer
     * @return string A paid freeze prefix, or the ordinary prefix ahead of the first guard
     * @throws InvalidArgumentException Never: the byte request is a positive head length
     */
    private function windowBytesToWrite(WorkerWindowOutput $output): string
    {
        $line = $this->writePermissions?->isEmpty() === false ? $this->writePermissions->bottom() : null;
        $maximum = $output->headBytes();
        $work = $this->workerServer->circleWork();
        $budget = $output->isWindow() ? $work->transportBudget() : null;
        if ($budget !== null) {
            // Reserve the first-byte decision separately. A short write keeps its original head.
            if ($line?->checkAtOffset === true && $line->offset === $this->writePosition && $budget->takeExact() === null) {
                $this->markReady();
                return '';
            }
            if ($line?->checkAtOffset === true && $line->offset === $this->writePosition && !($line->permitted)()) {
                $output->accountForHeadRetirement($work);
                $this->writePosition += $line->length;
                $this->forgetWritePermission();
                $work->enqueue($output->detachHead($line->length));
                if ($output->bytes() === 0) {
                    $this->windowOutput = null;
                    $this->writePosition = 0;
                } else {
                    $this->markReady();
                }
                $line->onRevoked?->__invoke();
                return '';
            }
            $granted = $this->reserveWindowOffer($output, $budget, $maximum);
            if ($granted === 0) {
                $this->markReady();
                return '';
            }
            $output->accountForHeadRetirement($work);
            return $output->prefix($granted);
        }

        if ($line === null || $line->offset >= $this->writePosition + $maximum) {
            return $output->prefix($maximum);
        }
        $prefix = $line->offset - $this->writePosition;
        if ($prefix > 0 && $line->checkAtOffset) {
            return $output->prefix($prefix);
        }
        if (!($line->permitted)()) {
            if ($prefix > 0) {
                return $output->prefix($prefix);
            }
            $this->writePosition += $line->length;
            $this->forgetWritePermission();
            $output->discardUnwrittenLine($line->length);
            if ($output->bytes() === 0) {
                $this->windowOutput = null;
            }
            if ($line->replacement !== null) {
                if ($this->windowOutput === null) {
                    $this->queueWrite($line->replacement);
                } else {
                    $output->prepend($line->replacement);
                    $this->writePosition -= strlen($line->replacement);
                }
            }
            $line->onRevoked?->__invoke();
            $this->markReady();
            return '';
        }
        foreach ($this->writePermissions as $next) {
            if ($next !== $line && $next->offset < $this->writePosition + $maximum
                && ($next->checkAtOffset || !$line->batchable || !$next->batchable || !($next->permitted)())) {
                return $output->prefix($next->offset - $this->writePosition);
            }
        }
        return $output->prefix($maximum);
    }

    /**
     * @param WorkerWindowOutput $output Original fragments of the physical writer
     * @param RtWorkBudget $budget Shared copy and socket allowance
     * @param int $headBytes Remaining bytes of the original fragment
     * @return int Bytes reserved for the socket, including a separate reservation before any slice is copied
     * @throws InvalidArgumentException Never: the byte requests are nonnegative
     */
    private function reserveWindowOffer(WorkerWindowOutput $output, RtWorkBudget $budget, int $headBytes): int
    {
        $retirement = isset($this->windowOutcomeWrites[$this->writePosition + $headBytes]) ? 1 : 0;
        $operations = $output->hasWholeHead() ? 1 : 2;
        if ($budget->availableSteps() >= $operations + $retirement
            && $budget->availableBytes() >= $operations * $headBytes) {
            $size = $headBytes;
        } elseif ($budget->availableSteps() >= 2) {
            // A shorter offer needs a copy and leaves the correlation on the writer.
            $size = min($headBytes - 1, intdiv($budget->availableBytes(), 2));
            $operations = 2;
            $retirement = 0;
        } else {
            return 0;
        }
        if ($size === 0) {
            return 0;
        }
        if ($retirement !== 0) {
            // The final offer may consume the byte allowance, so reserve the callback first.
            $budget->takeExact();
        }
        $budget->takeExact($size);
        if ($operations === 2) {
            $budget->takeExact($size);
        }
        return $size;
    }

    /**
     * @param int $written Bytes acknowledged by the transport
     * @param int $retained Bytes accepted by native TLS and still owed unchanged
     * @throws HilosException When a started worker delivery cannot release its wait
     */
    protected function onTransportWrite(int $written, int $retained): void
    {
        $end = $this->writePosition + $written;
        $connectionOrderCompleted = false;
        $retirements = [];
        try {
            if ($written > 0) {
                while ($this->connectionOrderWrites !== null && !$this->connectionOrderWrites->isEmpty()) {
                    $receipt = $this->connectionOrderWrites->bottom();
                    if ($receipt->refused) {
                        $this->connectionOrderWrites->dequeue();
                        continue;
                    }
                    if ($receipt->end > $end) {
                        break;
                    }
                    $this->connectionOrderWrites->dequeue();
                    $receipt->complete();
                    if ($receipt->afterWrite !== null) {
                        $retirements[] = $receipt->afterWrite;
                    }
                    $connectionOrderCompleted = true;
                }
                $this->agentDeliveries?->startBefore($end);
            }
        } finally {
            while (($offset = array_key_first($this->windowOutcomeWrites)) !== null && $offset <= $end) {
                unset($this->windowOutcomeWrites[$offset]);
            }
            $startedThrough = $this->writePosition + max($written, $retained);
            $this->writePosition = $written === $this->pendingTransportBytes() ? 0 : $end;
            while ($this->writePermissions !== null && $this->writePermissions->bottom()->offset < $startedThrough) {
                $line = $this->writePermissions->bottom();
                $started = $this->uploadStarts[$line->permitted] ?? null;
                if ($started !== null && $line->offset >= $end) {
                    break;
                }
                $this->forgetWritePermission();
                $started?->__invoke();
                $line->onStarted?->__invoke();
            }
            foreach ($retirements as $retire) {
                $retire();
            }
            if ($connectionOrderCompleted) {
                $this->workerServer->noteWorkerCapacityChanged();
            }
        }
    }

    /** Retires admission once the line is discarded or its first byte is accepted. */
    private function forgetWritePermission(): void
    {
        $this->writePermissions->dequeue();
        if ($this->writePermissions->isEmpty()) {
            $this->writePermissions = null;
        }
    }

    /**
     * @param array{string, ?WorkerProtectedModeCircleDTO} $part Exact part set aside for an earlier RT cohort
     * @return Generator<int, int> Paid release of the original envelope and DTO
     */
    private static function retireDeferredCirclePart(array $part): Generator
    {
        yield from FreezePayloadRetirement::portions(strlen($part[0]));
    }

    /**
     * @param SplStack<SplQueue<array{string, WorkerDTO, ?StandaloneWindowAccess}>> $prefixes Decoded RT hold and release cohorts
     * @return Generator<int, int> Work before each retained frame is freed
     */
    private static function retireRtPrefix(SplStack $prefixes): Generator
    {
        while (!$prefixes->isEmpty()) {
            $prefix = $prefixes->top();
            yield from FreezePayloadRetirement::portions(strlen($prefix->bottom()[0]));
            $prefix->dequeue();
            if ($prefix->isEmpty()) {
                $prefixes->pop();
            }
        }
    }

    /**
     * @param SplQueue<WorkerWritePermission> $permissions Detached first-byte admissions
     * @return Generator<int, int> One independent admission retired per paid step
     */
    private static function retireWritePermissions(SplQueue $permissions): Generator
    {
        while (!$permissions->isEmpty()) {
            yield 0;
            $permissions->dequeue()->onRevoked?->__invoke();
        }
    }

    /**
     * @param WorkerAgentDeliveries $cohort Writer of an earlier signal at this address
     * @return bool Whether this live IPC already orders later lines behind it
     */
    public function ownsAgentDeliveries(WorkerAgentDeliveries $cohort): bool
    {
        return $this->agentDeliveries === $cohort;
    }

    /** @return WorkerAgentDeliveries The exact lifetime lost when this IPC closes */
    public function agentDeliveryChannel(): WorkerAgentDeliveries
    {
        return $this->agentDeliveries ??= new WorkerAgentDeliveries($this->workerServer);
    }

    /**
     * @internal The master supplies the original pair when confirmed delivery is activated at worker selection.
     * @param DaemonAgentMessageDTO $message Ordered local signal with optional delivery ID and deadline
     * @param ?Closure(): bool $permitted Recovery admission through the first transport byte
     * @param bool $batchable Whether ordinary direct lines can share one transport write
     * @throws LogicException When the link is unavailable, the delivery pair or its required write guard is missing, or the ID is in use
     * @throws WorkerDeliveryPackingException When the frame could not be packed before admission
     */
    public function sendAgentDelivery(DaemonAgentMessageDTO $message, ?Closure $permitted = null, bool $batchable = false): void
    {
        if (!$this->isRegistered || $this->isDeparting()) {
            throw new LogicException('A tracked agent signal needs a live registered worker connection.');
        }
        if ($message->writePermitted !== null && $permitted === null) {
            throw new LogicException('A guarded agent signal needs its recovery write admission.');
        }
        $id = $this->agentDeliveryChannel()->admit($message);
        $this->writeInAgentTurn($message->agentId, static function (self $client) use ($id, $permitted, $batchable): void {
            if ($permitted !== null && !$permitted()) {
                return;
            }
            $line = $client->agentDeliveries?->lineAt($id, $client->writePosition + $client->pendingTransportBytes());
            if ($line !== null) {
                $client->queueInTurnWrite($line, $permitted, $batchable);
            }
        });
    }

    /**
     * @param WorkerAgentSignalOutcomeDTO $report Complete transport fact, accepted even while this link's RT reader is busy
     * @throws InvalidFormatException When a refusal would require a time the worker report cannot carry
     */
    private function acceptAgentDeliveryReport(WorkerAgentSignalOutcomeDTO $report): void
    {
        $delivery = $this->agentDeliveries?->takeReported($report->deliveryId);
        if ($delivery !== null) {
            $this->workerServer->finishAgentDelivery(
                $delivery, $report->outcome, $report->reason === null ? null : new DeliveryRefusal($report->reason),
            );
        }
    }

    /**
     * Send a message the worker hands to an agent or to its pages to read against its RT copy - a
     * signal to an agent ({@see WorkerServer::sendSignalToAgent()}), an access re-decision of pages
     * ({@see DaemonManager::walkWorkerFrame()}). Once this link's RT stream is open, it goes in its
     * turn among the stream's operations ({@see RtSyncStreamChannel::writeInTurn()}): a write streamed
     * to the worker before it is out whole first, so the worker reads, say, the signal an agent sent
     * right after its RT write only behind that write - and holds it until the write is applied. Its
     * turn come, it joins the existing byte writer; as on a peer link ({@see PeerLink::sendFrame()}),
     * nothing else waits but a frame naming an agent a waiting frame names: a stop written right after
     * a signal to the same agent goes behind it ({@see self::sendNamingAgent()}), as the worker holds
     * it on receipt ({@see WorkerManager::nextDaemonMessage()}). The agent counts as waited for until
     * the frame naming it is written; the stream writes every frame waiting in it in the end, behind an
     * operation dropped or refused as well.
     *
     * @param string $message Message to send
     * @param ?string $agentId Agent the message names, or null when it names none
     * @param ?Closure(): bool $permitted Authority retained until writing the first byte of the line
     * @param ?Closure(): void $onStarted Observation of the first accepted IPC byte
     */
    public function sendInTurn(string $message, ?string $agentId = null, ?Closure $permitted = null, ?Closure $onStarted = null): void
    {
        if ($onStarted !== null) {
            $permitted ??= static fn (): bool => true;
        }
        $this->writeInAgentTurn($agentId, static fn (self $client) => $client->queueInTurnWrite($message, $permitted, onStarted: $onStarted));
    }

    /**
     * @internal
     * @param string $message Original Maintenance subscribe line
     * @param string $agentId Address whose subsequent frames follow this turn
     * @param Closure(): bool $permitted Original socket registration and window authority
     * @param Closure(): void $revoked Refusal owned by the unstarted line
     * @param ?MaintenanceSubscribeHold $hold Exact original registration that can release this turn
     * @param ?Closure(): void $onStarted Observes the first physical byte after the prefix
     */
    public function sendWindowSubscribeInTurn(
        string $message, string $agentId, Closure $permitted, Closure $revoked, ?MaintenanceSubscribeHold $hold = null,
        ?Closure $onStarted = null,
    ): void {
        if ($hold?->isActive() === false) {
            return;
        }
        $bytes = strlen($message) + strlen("\n");
        if ($this->shouldClose || $this->linkClosed || $message === DaemonAgentMessageDTO::JSON_ENCODING_FAILURE
            || count($this->unwrittenActionTurns) >= PeerAfterHold::FRAME_LIMIT
            || $bytes > PeerAfterHold::LIMIT_BYTES - $this->outboundBackpressureBytes()) {
            $hold?->finish();
            $revoked();
            return;
        }
        $this->nativeWindowIpc = $this->nativeWindowIpc || $this->workerServer->circleWork()->transportLoop() !== null;
        $id = ++$this->lastWindowSubscribe;
        $this->windowSubscribeTurns[$id] = [$message, $permitted, $revoked, $hold, $onStarted];
        $this->windowSubscribeBytes += $bytes;
        $link = WeakReference::create($this);
        $hold?->watchWorkerTurn(static fn () => $link->get()?->takeWindowSubscribe($id));
        $this->writeInAgentTurn($agentId, static function (self $client) use ($id): void {
            $turn = $client->takeWindowSubscribe($id);
            if ($turn === null) {
                return;
            }
            [$line, $permitted, $revoked, $hold, $onStarted] = $turn;
            $hold?->finish();
            if (strlen($line) + strlen("\n") > PeerAfterHold::LIMIT_BYTES - $client->outboundBackpressureBytes()) {
                $revoked();
                return;
            }
            $client->queueInTurnWrite($line, $permitted, checkAtOffset: true, onStarted: $onStarted, onRevoked: $revoked);
        }, static function (bool $unwritten) use ($link, $id): void {
            if (!$unwritten) {
                return;
            }
            $turn = $link->get()?->takeWindowSubscribe($id);
            if ($turn !== null) {
                $turn[3]?->finish();
                $turn[2]();
            }
        });
    }

    /**
     * @param int $id Addressed pre-IPC turn
     * @return ?array{string, Closure(): bool, Closure(): void, ?MaintenanceSubscribeHold, ?Closure(): void} Original line and terminal, once
     */
    private function takeWindowSubscribe(int $id): ?array
    {
        $turn = $this->windowSubscribeTurns[$id] ?? null;
        if ($turn !== null) {
            unset($this->windowSubscribeTurns[$id]);
            $this->windowSubscribeBytes -= strlen($turn[0]) + strlen("\n");
        }

        return $turn;
    }

    /**
     * @param string $message Serialized window reassessment for one original tab
     * @param FreezeWindowReassessment $permission Authority checked in the RT turn and at the first byte
     */
    public function sendWindowReassessmentInTurn(string $message, FreezeWindowReassessment $permission): void
    {
        if ($this->shouldClose || $this->linkClosed) {
            return;
        }
        $this->nativeWindowIpc = $this->nativeWindowIpc || $this->workerServer->circleWork()->transportLoop() !== null;
        $link = WeakReference::create($this);
        $resume = static fn () => $link->get()?->sendWindowReassessmentInTurn($message, $permission);
        $bytes = strlen($message) + strlen("\n");
        $admit = static fn (): bool => $permission->allows($resume, $bytes);
        $write = static function () use ($link, $message, $admit): void {
            $client = $link->get();
            if ($client !== null && !$client->shouldClose && !$client->linkClosed) {
                $client->queueInTurnWrite($message, $admit, checkAtOffset: true);
            }
        };
        $work = $this->workerServer->circleWork();
        $loop = $work->transportLoop();
        if ($loop !== null) {
            $this->rtSyncStream()->writeWindowInTurn($write, $loop, static fn (): bool => $work->reserveTransport($bytes), $bytes);
        } else {
            $this->writeInAgentTurn(null, $write);
        }
    }

    /**
     * @param WorkerWindowFrame $line Prepared reassessment in the original worker wire format
     * @param Closure(): bool $inTurn Authority of the receiving copy at the RT turn and first byte
     * @param Closure(): bool $meter Current local phase at the RT turn and at physical writes
     * @return ?ConnectionOrderWrite Receipt on this exact link, absent if it cannot take the effect
     */
    public function sendReceivedReassessmentInTurn(WorkerWindowFrame $line, Closure $inTurn, Closure $meter): ?ConnectionOrderWrite
    {
        $work = $this->workerServer->circleWork();
        $loop = $work->transportLoop();
        if ($loop === null || $this->shouldClose || $this->linkClosed || $this->getSocket() === null) {
            return null;
        }
        $receipt = new ConnectionOrderWrite();
        $this->nativeWindowIpc = true;
        $link = WeakReference::create($this);
        $this->rtSyncStream()->writeWindowInTurn(
            static fn () => $link->get()?->queueConnectionOrderWrite($receipt, $line, $inTurn, $meter),
            $loop,
            static function () use ($meter, $work, $line): bool {
                if (!$meter()) {
                    return true;
                }
                if (!$work->reserveTransport(0)) {
                    return false;
                }
                $line->accountForRetirement($work);
                return true;
            },
            0,
        );
        return $receipt;
    }

    /**
     * @internal
     * @param string $message Serialized ordinary browser action
     * @param string $agentId Address whose subsequent named frames must follow this action
     * @param ?Closure(): bool $permitted Authority retained until writing the first byte of the line
     * @param Closure(bool): void $finishActionTurn Releases the slot and takes true if the byte writer never received the action
     */
    public function sendActionInTurn(string $message, string $agentId, ?Closure $permitted, Closure $finishActionTurn): void
    {
        $this->writeInAgentTurn($agentId, static fn (self $client) => $client->queueInTurnWrite($message, $permitted), $finishActionTurn);
    }

    /**
     * @param string $message Serialized upload IPC line without its delimiter
     * @param string $agentId Actual destination
     * @param UploadWorkerWrite $upload Admission shared by the RT turn and the byte writer
     */
    public function sendUploadInTurn(string $message, string $agentId, UploadWorkerWrite $upload): void
    {
        $this->uploadStarts ??= new WeakMap();
        $this->uploadStarts[$upload->permitted] = $upload->started;
        $this->sendInTurn($message, $agentId, $upload->permitted);
    }

    /**
     * @param ?string $agentId Address whose subsequent named frames must follow this one
     * @param Closure(self): void $write Append the line to this exact link at its RT turn
     * @param ?Closure(bool): void $finishActionTurn Finishes the action's position with whether it was unwritten
     * @param bool $budgeted Whether this position spends one outgoing RT step
     * @param ?Closure(): void $unwritten Releases a result if the outgoing stream retires
     */
    private function writeInAgentTurn(
        ?string $agentId, Closure $write, ?Closure $finishActionTurn = null, bool $budgeted = false, ?Closure $unwritten = null,
    ): void {
        if ($this->shouldClose || $this->linkClosed) {
            $finishActionTurn?->__invoke(true);
            $unwritten?->__invoke();
            return;
        }
        if ($this->rtSyncStream === null) {
            $finishActionTurn?->__invoke(false);
            $write($this);
            return;
        }
        if ($agentId !== null) {
            $this->waitingInTurn[$agentId] = ($this->waitingInTurn[$agentId] ?? 0) + 1;
        }
        $link = WeakReference::create($this);
        $actionTurn = null;
        if ($finishActionTurn !== null) {
            $actionTurn = spl_object_id($finishActionTurn);
            $this->unwrittenActionTurns[$actionTurn] = static fn () => $finishActionTurn(true);
        }
        $this->rtSyncStream->writeInTurn(static function () use ($link, $agentId, $write, $actionTurn, $finishActionTurn): void {
            $client = $link->get();
            if ($client === null) {
                return;
            }
            if ($agentId !== null && --$client->waitingInTurn[$agentId] === 0) {
                unset($client->waitingInTurn[$agentId]);
            }
            if (!$client->shouldClose && !$client->linkClosed) {
                if ($actionTurn !== null) {
                    unset($client->unwrittenActionTurns[$actionTurn]);
                    $finishActionTurn(false);
                }
                $write($client);
            }
        }, budgeted: $budgeted, unwritten: $unwritten);
        if ($budgeted) {
            $this->workerServer->groupAttempts?->wakeRtSyncStream($this->rtSyncStream);
        }
    }

    /**
     * Send a frame naming an agent - its stop, the answer to its protected-mode entry, the verdict on
     * its re-hydrate announcement: at once, unless a frame naming the same agent waits for its turn behind this link's stream
     * ({@see self::sendInTurn()}); then it goes behind that frame, so the worker handles a stop after
     * a signal sent to the agent before it, or after its start, and not with no agent left for the signal.
     *
     * @param string $agentId Agent the frame names
     * @param string $message Message to send
     * @param ?Closure(): void $afterWrite Observation of the complete frame and delimiter
     */
    private function sendNamingAgent(string $agentId, string $message, ?Closure $afterWrite = null): void
    {
        $waits = isset($this->waitingInTurn[$agentId]);
        if ($afterWrite !== null) {
            $this->sendConnectionOrderInTurn($message, null, $waits ? $agentId : null, $afterWrite);
        } elseif ($waits) {
            $this->sendInTurn($message, $agentId);
        } else {
            $this->send($message);
        }
    }

    /** @param RtReplicaFreezeVisit $visit Refused notice that can be retired by a later physical thaw */
    public function watchRefusedFreezeTurn(RtReplicaFreezeVisit $visit): void
    {
        $turns = $visit->channel->workerThawTurns();
        foreach ($visit->mark->stateIds as $row) {
            $visit->refusedThaws[$row] = $turns->watchWrite($visit->mark->collectionKey, $row);
        }
    }

    /** @param RtReplicaFreezeVisit $visit Original notice delivered or superseded on this physical link */
    public function forgetRefusedFreezeTurn(RtReplicaFreezeVisit $visit): void
    {
        $turns = $visit->channel->workerThawTurns();
        foreach ($visit->mark->stateIds as $row) {
            $turns->forgetWrite($visit->mark->collectionKey, $row, $visit->refusedThaws[$row]);
        }
        $visit->refusedThaws = [];
    }

    /**
     * Send a change of rows' freshness on the master's copy ({@see WorkerRtStalenessMessageDTO}). A thaw
     * goes in its turn behind the writes streamed to the worker before it ({@see self::sendInTurn()}): the
     * write that lifted the mark is out whole first, so the worker never reads a row as current ahead of
     * the write that made it so, and the worker holds the thaw until its stream applied what it read
     * ({@see WorkerManager::nextDaemonMessage()}). A freeze goes at once, and the rows it freezes leave a
     * thaw still waiting here: written after the freeze, that thaw would undo it on the worker's copy.
     * Receipt loss and stream holds preserve a preceding confirmation's thaw and follow it. An exact
     * replica departure separately prepares the cut metadata and places its notice.
     * The protected-mode thaw still needs the same freshness revision at its first transport byte.
     *
     * @param WorkerRtStalenessMessageDTO $staleness Rows that froze, or thawed
     * @param string $message The same frame packed
     * @param bool $replicaDeparture Whether the caller has prepared the cut and placed the notice
     * @param bool $preserveThaws Whether this freeze follows any confirming writes already queued
     * @throws NativeLogicException When a queued snapshot has no sending cut
     * @throws InvalidFormatException When an ordinary notice cannot be packed
     * @throws InvalidArgumentException Never: the ordinary notice needs no negative allowance
     */
    public function sendRtStaleness(
        WorkerRtStalenessMessageDTO $staleness, string $message, bool $replicaDeparture = false, bool $preserveThaws = false,
    ): void {
        $collectionKey = $staleness->collectionKey;
        $permitted = null;
        if ($staleness->since === null && $collectionKey === StateProtectedModeRuntime::RT_ITEM) {
            // This confirmation can be revoked while the IPC still owes the thaw.
            $revision = RtStaleness::revision($collectionKey);
            $permitted = static fn (): bool => RtStaleness::revision($collectionKey) === $revision;
        }
        if (!$replicaDeparture) {
            $this->rtSyncStream?->observeReplicaFreezePreparation();
        }
        if ($preserveThaws && $staleness->since !== null && $this->rtSyncStream !== null) {
            $this->sendRtFreezeAfterThaws($staleness, $message);
            return;
        }
        if ($staleness->since !== null || $this->rtSyncStream === null) {
            if ($replicaDeparture) {
                $this->send($message);

                return;
            }
            $this->rtSyncStream?->workerThawTurns()->cancel($collectionKey, $staleness->stateIds);
            if ($staleness->since !== null && $this->rtSyncStream !== null) {
                $staleRows = [];
                foreach ($staleness->stateIds as $stateId) {
                    $staleRows[$stateId] = RtStaleness::staleSince($collectionKey, $stateId) ?? $staleness->since;
                }
                $this->rtSyncStream->includeStalenessInUnstartedSnapshots($collectionKey, $staleRows);
            }
            $this->queueInTurnWrite($message, $permitted);

            return;
        }
        $turns = $this->rtSyncStream->workerThawTurns();
        $thaw = $turns->enqueue($collectionKey, $staleness->stateIds, $this->rtSyncStream->outgoingRevision());
        $link = WeakReference::create($this);
        $this->rtSyncStream->writeInTurn(static function () use ($link, $staleness, $message, $thaw, $turns, $permitted): void {
            $client = $link->get();
            if ($client === null) {
                return;
            }
            $thawed = $turns->take($staleness->collectionKey, $staleness->stateIds, $thaw);
            if ($thawed === []) {
                return;
            }
            $frame = $thawed === $staleness->stateIds
                ? $message : new WorkerRtStalenessMessageDTO($staleness->collectionKey, $thawed, null)->toJson();
            if ($permitted !== null) {
                $client->queueInTurnWrite($frame, $permitted, onStarted: static function () use ($turns, $thaw): void {
                    $turns->noteWritten(StateProtectedModeRuntime::RT_ITEM, StateProtectedModeRuntime::ID, $thaw);
                });
                return;
            }
            $client->send($frame);
            foreach ($thawed as $stateId) {
                $turns->noteWritten($staleness->collectionKey, $stateId, $thaw);
            }
        });
    }

    /**
     * @param WorkerRtStalenessMessageDTO $freeze Late receipt or stream hold naming frozen rows
     * @param string $message Packed notice, shared when it applies in one turn
     * @throws NativeLogicException When a queued snapshot has no sending cut
     * @throws InvalidFormatException When a subset cannot be packed
     */
    private function sendRtFreezeAfterThaws(WorkerRtStalenessMessageDTO $freeze, string $message): void
    {
        $link = WeakReference::create($this);
        $ordered = new SplQueue();
        $preparation = $this->prepareRtFreezeAfterThaws(
            $freeze, $message, $ordered, $this->rtSyncStream->outgoingRevision(), RtStaleness::capture($freeze->collectionKey),
            $this->rtSyncStream->workerThawTurns()->capture(),
        );
        $this->rtSyncStream->prepareFreezeTurn(
            $preparation,
            static function () use ($link, $ordered): bool {
                $client = $link->get();
                if ($client === null || $client->linkClosed || $client->shouldClose()) {
                    return true;
                }
                if (!$ordered->isEmpty()) {
                    $client->send($ordered->dequeue());
                }
                return $ordered->isEmpty();
            },
        );
    }

    /**
     * @param WorkerRtStalenessMessageDTO $freeze Original ordinary notice
     * @param string $message Packed notice when an entire group can share it
     * @param SplQueue<string> $ordered Prepared frames to write after the original stream position
     * @param int $position Last stream position at notice admission
     * @param Closure(string): ?float $markAtAdmission Original mark read, retained by this preparation
     * @param RtWorkerThawCapture $thaws Original queued thaw positions on this worker stream
     * @return Generator<int, void> One identity, cut, or bounded frame per step
     * @throws NativeLogicException When a queued snapshot has no sending cut
     * @throws InvalidFormatException When a subset cannot be packed
     */
    private function prepareRtFreezeAfterThaws(
        WorkerRtStalenessMessageDTO $freeze, string $message, SplQueue $ordered, int $position, Closure $markAtAdmission, RtWorkerThawCapture $thaws,
    ): Generator {
        yield;
        $ids = [];
        $marks = [];
        $afterThaw = [];
        $bytes = 0;
        foreach ($freeze->stateIds as $id) {
            if ($this->linkClosed || $this->shouldClose()) {
                return;
            }
            $revision = $thaws->queuedRevision($freeze->collectionKey, $id);
            if ($revision !== null) {
                $afterThaw[$id] = $revision;
            }
            $ids[] = $id;
            $marks[$id] = $markAtAdmission($id) ?? $freeze->since;
            $bytes += self::RT_FREEZE_ESCAPED_BYTES_PER_ID_BYTE * strlen($id);
            if (count($ids) >= self::RT_FREEZE_ROWS_PER_PORTION || $bytes >= self::RT_FREEZE_BYTES_PER_PORTION) {
                yield from $this->prepareRtFreezePortion($freeze, $message, $ordered, $position, $ids, $marks, $afterThaw);
                $ids = [];
                $marks = [];
                $afterThaw = [];
                $bytes = 0;
            }
            yield;
        }
        if ($ids !== []) {
            yield from $this->prepareRtFreezePortion($freeze, $message, $ordered, $position, $ids, $marks, $afterThaw);
        }
    }

    /**
     * @param WorkerRtStalenessMessageDTO $freeze Original ordinary notice
     * @param string $message Packed notice to reuse for an unchanged group
     * @param SplQueue<string> $ordered Prepared frames still owed after the stream position
     * @param int $position Last stream position at notice admission
     * @param list<string> $ids Bounded notice group
     * @param array<string, float> $marks Effective loss time by id for the original cuts
     * @param array<string, int> $afterThaw First eligible cut must follow this row's thaw
     * @return Generator<int, void> One original cut or prepared frame per step
     * @throws NativeLogicException When a queued snapshot has no sending cut
     * @throws InvalidFormatException When a subset cannot be packed
     */
    private function prepareRtFreezePortion(
        WorkerRtStalenessMessageDTO $freeze, string $message, SplQueue $ordered, int $position, array $ids, array $marks, array $afterThaw,
    ): Generator {
        yield from $this->rtSyncStream->prepareFreezeMetadata($freeze->collectionKey, $position, $marks, $afterThaw);
        if ($this->linkClosed || $this->shouldClose()) {
            return;
        }
        $groups = [[], []];
        foreach ($ids as $id) {
            $groups[(int)isset($afterThaw[$id])][] = $id;
        }
        foreach ($groups as $inTurn => $group) {
            if ($this->linkClosed || $this->shouldClose()) {
                return;
            }
            if ($group === []) {
                continue;
            }
            $frame = $group === $freeze->stateIds ? $message
                : new WorkerRtStalenessMessageDTO($freeze->collectionKey, $group, $freeze->since)->toJson();
            if ($inTurn === 0) {
                $this->send($frame);
            } else {
                $ordered->enqueue($frame);
            }
            yield;
        }
    }

    /**
     * Send agent_start signal to worker, in its turn behind the writes streamed to the worker before it
     * ({@see self::sendInTurn()}): the new instance reads and writes the rows an old one wrote, and the
     * worker applies a streamed write to a row whoever holds it, so the old instance's write must not
     * reach the worker after the start - the new one would read the row without it, and its own write
     * would be overwritten on the worker's copy. The worker holds the start the same way until its
     * stream applied what it read ({@see WorkerManager::nextDaemonMessage()}), and a frame naming the
     * agent goes behind the start ({@see self::sendNamingAgent()}).
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index (optional)
     * @param list<string> $liveAcceptKeys Accept keys of the node's live sockets, for the roster reconcile (HIL-664)
     * @param ?PlacementId $placementId Managed order tied to the resulting report on this link
     * @param ?int $startSequence Positive dispatch number assigned by the master
     * @param ?string $masterStart Launch label for visits
     * @param ?VisitRestore $visitRestore Pending restore round
     * @throws InvalidFormatException When a dispatch or restore coordinate is invalid
     */
    public function sendAgentStart(
        string $agentType,
        ?string $agentIndex = null,
        array $liveAcceptKeys = [],
        ?PlacementId $placementId = null,
        ?int $startSequence = null,
        ?string $masterStart = null,
        ?VisitRestore $visitRestore = null,
    ): void {
        // external-boundary: the neutral element of the agent id — a singleton is the bare type
        $agentId = $agentType . ($agentIndex !== null ? ":{$agentIndex}" : '');
        Logger::debug("Sending agent_start signal to worker [agentId={$agentId}] [agentType={$agentType}]"
            . ' [agentIndex=' . ($agentIndex ?? 'null') . "] [workerIndex={$this->workerIndex}]");

        $dto = new AgentStartDTO(
            agentId: $agentId,
            liveAcceptKeys: $liveAcceptKeys,
            placementId: $placementId,
            startSequence: $startSequence,
            masterStart: $masterStart,
            visitRestore: $visitRestore,
        );

        $mirrors = $this->restartPageMirrors[$agentId] ?? null;
        if ($mirrors !== null && $mirrors->omittedOpenings === null) {
            $mirrors->omittedOpenings = array_diff_key($mirrors->stoppedOpenings ?? [], array_fill_keys($dto->liveAcceptKeys, true));
        }
        $this->startsAwaitingReport[$agentId] = $placementId;
        if ($agentId === HilosAgentType::HILOS_ANALYTICS_VISITS) {
            $this->retireVisitDispatch();
            $execution = $this->agentManager->getAgent($agentId);
            if ($execution !== null && $masterStart !== null && $startSequence !== null) {
                $this->visitDispatch = new WorkerVisitDispatch($execution, $masterStart, $startSequence, $placementId, $visitRestore);
                $this->visitStopped = $this->workerServer->trackVisitExecution($this, $startSequence);
            }
        }
        $this->sendInTurn($dto->toJson(), $agentId);
    }

    /**
     * Send agent_stop signal to worker
     * The link remembers the stop until the worker reports it ({@see self::awaitsStopReport()}).
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index (optional)
     * @param bool $keepPageMirrors Whether this is the stop of an in-place restart
     */
    public function sendAgentStop(string $agentType, ?string $agentIndex = null, bool $keepPageMirrors = false): void
    {
        // external-boundary: the neutral element of the agent id — a singleton is the bare type
        $agentId = $agentType . ($agentIndex !== null ? ":{$agentIndex}" : '');
        if ($agentId === HilosAgentType::HILOS_ANALYTICS_VISITS) {
            $this->retireVisitDispatch();
        }
        $this->agentDeliveries?->refuseRecovery($agentId);
        $stopId = $this->stopsAwaitingReport[$agentId] ??= ++$this->stopSequence;
        $execution = $this->agentManager->getAgent($agentId);
        if ($execution?->hasWorkerClient() === true && $execution->getWorkerClient() === $this) {
            $this->groupOwnersAwaitingStop[$stopId] ??= $execution;
        }
        if ($keepPageMirrors) {
            $generation = $this->agentManager->isAgentStarted($agentId)
                && $execution?->hasWorkerClient() === true && $execution->getWorkerClient() === $this
                && !$this->linkClosed && !$this->shouldClose()
                ? Hilos::$cluster?->placement()?->pageMirrorGenerationForRestart($agentId, $execution) : null;
            $this->restartPageMirrors[$agentId] = $this->discardingRestartPageMirrors[$agentId][$stopId]
                ?? new WorkerRestartPageMirrors($stopId, $generation);
        } elseif (($this->restartPageMirrors[$agentId]->omittedOpenings ?? null) !== null) {
            $this->restartPageMirrors[$agentId]->keeping = false;
        } else {
            unset($this->restartPageMirrors[$agentId]);
        }
        Logger::debug("Sending agent_stop signal to worker [agentId={$agentId}] [workerIndex={$this->workerIndex}]");

        $dto = new AgentStopDTO($agentId, $keepPageMirrors ? AgentStopDTO::KEEP_RESTART_MIRRORS : null, $stopId);
        $this->sendNamingAgent($agentId, $dto->toJson());
    }

    /**
     * Clears the mirrors on their original link when the restart will not start there.
     * The original stop already has its own report.
     *
     * @param string $agentId Agent whose restart was canceled or seated elsewhere
     */
    public function discardRestartPageMirrors(string $agentId): void
    {
        $mirrors = $this->restartPageMirrors[$agentId] ?? null;
        if ($mirrors?->keeping !== true) {
            return;
        }
        unset($this->restartPageMirrors[$agentId]);
        if (!$this->linkClosed && !$this->shouldClose() && !isset($this->discardingRestartPageMirrors[$agentId][$mirrors->stopId])) {
            $this->discardingRestartPageMirrors[$agentId][$mirrors->stopId] = $mirrors;
            $discard = new AgentStopDTO($agentId, AgentStopDTO::DISCARD_RESTART_MIRRORS);
            $this->sendNamingAgent($agentId, $discard->toJson(), function () use ($agentId, $mirrors): void {
                // If DISCARD beats the stop report, the next start has not been sent yet.
                $this->forgetStoppedPeerPageOpenings($mirrors->stoppedOpenings ?? $this->identityPeerPageOpenings($agentId));
                if (($this->restartPageMirrors[$agentId] ?? null) === $mirrors) {
                    unset($this->restartPageMirrors[$agentId]);
                }
                unset($this->discardingRestartPageMirrors[$agentId][$mirrors->stopId]);
                if ($this->discardingRestartPageMirrors[$agentId] === []) {
                    unset($this->discardingRestartPageMirrors[$agentId]);
                }
            });
        }
    }

    /**
     * Worker STOP, START settlement and DISCARD act on the identity delivery token.
     * An ordinary subscription keeps its socket token across those paths.
     *
     * @param string $agentId Agent addressed by the lifecycle message
     * @return array<string, array<string, PeerPageOpening>> Identity openings by socket and token
     */
    private function identityPeerPageOpenings(string $agentId): array
    {
        $identityOpenings = [];
        foreach ($this->peerPageOpenings[$agentId] ?? [] as $acceptKey => $openings) {
            foreach ($openings as $key => $opening) {
                if ($opening->identityRouted) {
                    $identityOpenings[$acceptKey][$key] = $opening;
                }
            }
        }
        return $identityOpenings;
    }

    /** @param array<string, array<string, PeerPageOpening>> $stoppedOpenings Exact openings retired from a stopped execution */
    private function forgetStoppedPeerPageOpenings(array $stoppedOpenings): void
    {
        foreach ($stoppedOpenings as $openings) {
            foreach ($openings as $opening) {
                $this->forgetExactPeerPageOpening($opening);
            }
        }
    }

    /**
     * @param string $agentId Agent that stopped with retained mirrors
     * @return bool Whether this IPC kept the agent's mirrors for restart
     */
    public function keepsRestartPageMirrors(string $agentId): bool
    {
        return ($this->restartPageMirrors[$agentId]->keeping ?? false);
    }

    /**
     * @param DaemonAgentMessageDTO $release Exact historical release for a page that may still be held on this link
     */
    public function releaseRestartPageMirror(DaemonAgentMessageDTO $release): void
    {
        if ($this->keepsRestartPageMirrors($release->agentId) && !$this->linkClosed && !$this->shouldClose()) {
            $this->sendPageRetirementInTurn($release, $release->toJson(), null);
        }
    }

    /** @param PeerPageOpening $opening Authenticated opening whose first byte this exact IPC accepted */
    public function rememberPeerPageOpening(PeerPageOpening $opening): void
    {
        $this->peerPageOpenings[$opening->agentId][$opening->acceptKey][$this->recordedOpeningKey($opening)] = $opening;
    }

    /**
     * @param array<string, true> $keys Confirmed closed sockets by accept key
     * @param Closure(PeerPageOpening): void $visit Visitor of a recorded opening on this IPC
     * @return Generator<int, void> One matching opening or one agent boundary per step
     */
    public function visitPeerPageOpenings(array $keys, Closure $visit): Generator
    {
        foreach ($this->peerPageOpenings as $bySocket) {
            foreach (array_intersect_key($bySocket, $keys) as $openings) {
                foreach ($openings as $opening) {
                    if ($this->hasRecordedPeerPageOpening($opening)) {
                        $visit($opening);
                    }
                    yield;
                }
            }
            yield;
        }
    }

    /**
     * @param ConnectionsOrder $order Exact socket, agent, page and token of the release
     * @param ConnectionsApplied $identity Original publisher and start
     * @return bool Whether this IPC accepted the opening and may still hold its mirror
     */
    public function hasPeerPageOpening(ConnectionsOrder $order, ConnectionsApplied $identity): bool
    {
        return $this->peerPageOpening($order, $identity) !== null;
    }

    /**
     * @param ConnectionsOrder $order Exact socket, agent, page and token of the release
     * @param ConnectionsApplied $identity Original publisher and start
     * @return ?PeerPageOpening Opening on this IPC matching the release
     */
    private function peerPageOpening(ConnectionsOrder $order, ConnectionsApplied $identity): ?PeerPageOpening
    {
        $release = $order->pageRelease;
        $key = serialize([$identity->originNodeId, $identity->originStart, $release->page, $release->deliveryId]);
        return $this->peerPageOpenings[$release->agentId][$order->acceptKey][$key] ?? null;
    }

    /**
     * @param PeerPageOpening $opening Opening inside its agent and socket bucket
     * @return string Exact publisher, start, page and token of the opening
     */
    private function recordedOpeningKey(PeerPageOpening $opening): string
    {
        return serialize([$opening->originNode, $opening->originStart, $opening->page, $opening->deliveryId]);
    }

    /**
     * @param PeerPageOpening $opening Opening recorded on this IPC
     * @return bool Whether the same opening still stands
     */
    private function hasRecordedPeerPageOpening(PeerPageOpening $opening): bool
    {
        return ($this->peerPageOpenings[$opening->agentId][$opening->acceptKey][$this->recordedOpeningKey($opening)] ?? null) === $opening;
    }

    /** @param PeerPageOpening $opening Exact opening retired by a lifecycle report or a complete IPC line */
    private function forgetExactPeerPageOpening(PeerPageOpening $opening): void
    {
        $agentId = $opening->agentId;
        $acceptKey = $opening->acceptKey;
        $key = $this->recordedOpeningKey($opening);
        if (($this->peerPageOpenings[$agentId][$acceptKey][$key] ?? null) !== $opening) {
            return;
        }
        unset($this->peerPageOpenings[$agentId][$acceptKey][$key]);
        if ($this->peerPageOpenings[$agentId][$acceptKey] === []) {
            unset($this->peerPageOpenings[$agentId][$acceptKey]);
        }
        if ($this->peerPageOpenings[$agentId] === []) {
            unset($this->peerPageOpenings[$agentId]);
        }
    }

    /**
     * @param DaemonAgentMessageDTO $message Ordinary close or unsubscribe addressed to this IPC
     * @param string $line Serialized message without the delimiter
     * @param ?Closure(): bool $permitted Existing authority to write the message
     */
    public function sendPageRetirementInTurn(DaemonAgentMessageDTO $message, string $line, ?Closure $permitted): void
    {
        $retire = $this->pageRetirementObserver($message->agentId, $message->signal);
        if ($retire === null) {
            $this->sendInTurn($line, $message->agentId, $permitted);
            return;
        }
        $this->sendConnectionOrderInTurn($line, $permitted, $message->agentId, $retire);
    }

    /**
     * @param string $agentId Agent addressed by the ordinary close or unsubscribe
     * @param SignalDTO $signal Original signal handed to this IPC
     * @return ?Closure(): void Retirement of a recorded opening after the complete IPC line
     */
    private function pageRetirementObserver(string $agentId, SignalDTO $signal): ?Closure
    {
        $type = $signal->signalType->getType();
        $data = $signal->data;
        if ($type === SignalTypeConstants::CONNECTION_CLOSE && $data instanceof WebSocketCloseSignalDTO) {
            return function () use ($agentId, $data): void {
                unset($this->peerPageOpenings[$agentId][$data->acceptKey]);
                if (($this->peerPageOpenings[$agentId] ?? null) === []) {
                    unset($this->peerPageOpenings[$agentId]);
                }
            };
        }
        if ($type !== SignalTypeConstants::PAGE_UNSUBSCRIBE || !$data instanceof WebSocketPageUnsubscribeSignalDTO) {
            return null;
        }
        $deliveryId = $signal->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID] ?? null;
        if (!is_string($deliveryId)) {
            return null;
        }
        $page = $data->page ?? $signal->signalName->getName();
        return function () use ($agentId, $data, $deliveryId, $page): void {
            foreach ($this->peerPageOpenings[$agentId][$data->acceptKey] ?? [] as $opening) {
                if ($opening->page === $page && $opening->deliveryId === $deliveryId) {
                    $this->forgetExactPeerPageOpening($opening);
                }
            }
        };
    }

    /**
     * Whether this link was sent agent_stop for the agent and has not heard the worker report it stopped yet.
     * A worker handles its frames in order, so the report also means everything sent to that agent
     * before the stop has been handled (HIL-1314).
     *
     * @param string $agentId Agent whose stop report is awaited
     * @return bool True while the worker has not reported the requested stop
     */
    public function awaitsStopReport(string $agentId): bool
    {
        return isset($this->stopsAwaitingReport[$agentId]);
    }

    /** @param string $type Database re-read order sent by the master on this connection */
    public function noteOrderSent(string $type): void
    {
        $this->silenceWatch()->orderSent($type);
    }

    /** @return ?WorkerBusy Current declaration on this worker link */
    public function busy(): ?WorkerBusy
    {
        return $this->silenceWatch()->busy();
    }

    /** @internal Clock of this exact process connection, also used during its termination grace. */
    public function silenceWatch(): WorkerSilenceWatch
    {
        return $this->silence ??= new WorkerSilenceWatch();
    }

    /** Stop seating agents and finish the existing input portions after a child pipe failure. */
    public function endInputAfterProcessFailure(): void
    {
        $this->processFailed = true;
        $this->closeAfterBufferedInput();
    }

    /** @return bool Whether input has ended or the link is closing or under a stop decision */
    public function isDeparting(): bool
    {
        return $this->readEnded || $this->shouldClose() || $this->linkClosed || $this->silenceWatch()->isStopping();
    }

    /** @return bool Whether this link is departing, busy or awaiting registration confirmation */
    public function unavailableForStart(): bool
    {
        return $this->isDeparting() || $this->busy() !== null || $this->awaitingRegistrationDbReHydrate();
    }

    /** @return list<string> Starts sent on this link for which no report has arrived */
    public function unansweredStarts(): array
    {
        return array_keys($this->startsAwaitingReport);
    }

    /**
     * @internal The process owner samples the same clock after it sends TERM.
     * @return float Monotonic time of receipt, signal or timer observation on the master
     */
    public function pulseNow(): float
    {
        return hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
    }

    /** @internal Retire a superseded grant immediately. Leave the effect to this link's guarded turn. */
    public function noteVisitPlacementChanged(): void
    {
        $dispatch = $this->visitDispatch;
        if (!$dispatch?->hasGrant()) {
            return;
        }
        if (!$this->currentVisitDispatch($dispatch)) {
            $this->retireVisitDispatch();
        } elseif ($dispatch->installed !== null && $this->confirmedVisitDispatch($dispatch)) {
            $dispatch->placementReady = true;
            $this->markReady();
        }
    }

    /** @return int Wall clock at first receipt of a declaration, in Unix microseconds */
    protected function pulseEpochUs(): int
    {
        $clock = gettimeofday();
        return $clock['sec'] * TimeConstants::US_PER_SECOND + $clock['usec'];
    }

    /**
     * @param float $now Monotonic time at arming
     * @throws EventLoopException When the native deadline cannot be installed
     */
    private function armPulse(float $now): void
    {
        $this->pulseArmedAt = $this->silenceWatch()->nextWakeAt($now);
        $this->pulseDue = false;
        $this->pulseTimer?->armAt($this->pulseArmedAt);
    }

    /**
     * The process owner takes the remaining grace when EOF removes the socket and its timer.
     *
     * @param EventLoop $loop Master's process loop
     * @param Closure(): void $wake Guarded observation of the captured process
     * @throws EventLoopException When the remaining grace cannot be armed
     */
    public function watchStopAfterClose(EventLoop $loop, Closure $wake): void
    {
        $this->pulseTimer?->close();
        $this->pulseTimer = $loop->createTimer(function () use ($wake): void {
            if ($this->killDue()) {
                $wake();
            } else {
                $this->pulseTimer?->armAt($this->silence->killAt());
            }
        });
        $this->pulseTimer->armAt($this->silence->killAt());
    }

    /** @return bool Whether the grace of this connection has expired */
    public function killDue(): bool
    {
        $deadline = $this->silenceWatch()->killAt();
        return $deadline !== null && $this->pulseNow() >= $deadline;
    }

    /**
     * Executes a due deadline after the owner has read the socket.
     *
     * @throws HilosException When the timer, transport or process refuses the operation
     */
    private function advancePulse(): void
    {
        $now = $this->pulseNow();
        if ($this->pulseArmedAt === null) {
            return;
        }
        if ($now < $this->pulseArmedAt) {
            if ($this->pulseDue) {
                $this->pulseDue = false;
                $this->pulseTimer?->armAt($this->pulseArmedAt);
            }
            return;
        }
        if ($this->silence->isStopping()) {
            $this->workerServer->killSilentWorker($this);
        } elseif ($now - $this->pulseArmedAt > MasterHeartbeat::STOP_GRACE_SECONDS) {
            $this->silence->restartSilence($now);
        } elseif ($now >= $this->silence->staleAt()) {
            if (!$this->workerServer->replaceSilentWorker($this)) {
                $this->pulseArmedAt = null;
                $this->pulseTimer?->armAt(null);
                return;
            }
        } elseif ($this->silence->pingAt() !== null && $now >= $this->silence->pingAt()) {
            $this->send((new WorkerPingDTO())->toJson());
            $this->silence->pingSent($now);
        }
        $this->armPulse($now);
    }

    /**
     * Consumes a due registration fact under the client's existing owner guard.
     * A registered link consumes its due pulse and one working-notice portion after the same read.
     *
     * @throws HilosException When the pulse cannot be armed or the process cannot be observed or signaled
     */
    public function onTick(): void
    {
        if ($this->shouldClose) {
            return;
        }
        if ($this->isRegistered) {
            $dispatch = $this->visitDispatch;
            if ($dispatch?->settleBy !== null && $this->pulseNow() >= $dispatch->settleBy) {
                $this->finishVisitDispatch($dispatch, false);
            } elseif ($dispatch?->placementReady) {
                $this->applyVisitSettlement($dispatch);
            }
            if ($this->pulseDue || $this->pulseTimer === null) {
                $this->advancePulse();
            }
            $this->agentDeliveries?->sendWorkingPortion($this);
            if ($this->agentDeliveries?->hasWorkingNotices() && !$this->isDeparting()) {
                $this->markReady();
            }
            return;
        }

        if ($this->registrationTimer !== null && !$this->registrationDue) {
            return;
        }

        $this->registrationDue = false;
        $currentTime = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
        if (($currentTime - $this->connectTime) >= $this->registrationTimeout) {
            Logger::error("Worker client registration timeout exceeded, disconnecting");
            $this->markShouldClose();
        }
    }

    /**
     * Called when socket connection is successfully closed.
     *
     * A worker that leaves mid-round is taken off the re-hydrate barrier rather than waited for
     * (HIL-436): it cannot answer with a fiction, and whatever starts in its place opens the
     * database that is already in place. Waiting would cost the initiator the full deadline and
     * then close the node over a process that no longer exists.
     *
     * What its agents owned in RT is given back here for the same reason (HIL-586): the release
     * a stopping agent sends never comes from a process that died, and an ownership claim left
     * behind would have this node refusing replicas for a collection nobody here writes.
     *
     * The agents themselves are forgotten last, for the third time that same reason: no stop
     * report is coming, so without it the roster keeps them alive on a client that is gone, and
     * an agent the roster claims is one the master will not restart when it is next addressed.
     * Last, because the two releases above find their work by walking the roster for this
     * worker - emptying it first would leave them nothing to hand back. The guard is the one the
     * log line uses: an index of zero is a client that never registered, and every real worker
     * counts from one, so an unregistered client must not match agents by a zero it shares
     * with nobody.
     *
     * The release and the placement's word of the stop both go behind the writes this link has
     * already handed the dispatch ({@see AgentManagerDaemon::afterStreamedWrites()}), while the
     * roster lets the agents go at once. The master read those writes before the close: dropped
     * at once, the claim would be gone when the dispatch asks whether they are this node's to
     * announce, so this node would apply them and the others never get them, and the leader
     * would place an agent anew ahead of its old instance's last write. The link is marked
     * closed first, so what waits is exactly what was handed over: an operation the stream took
     * and had not read through by then is refused rather than handed on behind the release.
     * The next start of an agent lost with this worker waits behind those same writes, as a start
     * that waited for the report of a stop does ({@see WorkerServer::holdStartsOfLostAgents()}).
     * Held here and not where the client is removed: the roster is empty by then, and the
     * per-node start pass there is the first start the hold has to find in place.
     *
     * Forgetting them also answers whoever was waiting on one of them mid-start, which is what
     * the raise below is about: a page or a command owed a refusal that cannot be named.
     *
     * @throws InvalidArgumentException When a refusal owed to a frame held for a lost agent cannot be named
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws LogicException When an internal reader-union comparison precedes complete preparation
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws SocketException When standalone window cleanup cannot report a lost outcome
     */
    protected function onClose(): void
    {
        $this->releaseWorkerDeliveriesAndRoster();
    }

    /**
     * The old roster must hold starts behind its RT writes before an unwritten line can be retried.
     * @throws InvalidArgumentException When a refusal owed to a frame held for a lost agent cannot be named
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws LogicException When an internal reader-union comparison precedes complete preparation
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws SocketException When standalone window cleanup cannot report a lost outcome
     */
    private function releaseWorkerDeliveriesAndRoster(): void
    {
        if ($this->rosterClosed) {
            return;
        }
        $this->rosterClosed = true;
        $this->linkClosed = true;
        // The ordinary loss report re-arms POLICY placement behind this link's streamed writes.
        $this->retireVisitDispatch();
        $this->visitStopped = null;
        $this->peerPageOpenings = [];
        if ($this->groupAttemptSlots !== []) {
            $this->workerServer->noteGroupAttemptDebt($this, false);
        }
        $this->workerServer->groupAttempts?->forgetWorkerGroupAttempts($this);
        $this->forgetBrowserGroupAdmissions();
        $this->groupOwnersAwaitingStop = [];
        $this->rtSyncStream?->retireWorkerOutgoing(
            $this->nativeWindowIpc ? $this->workerServer->circleWork()->deferRelease : null,
        );
        $releaseLosses = $this->takeLostAgentDeliveries();
        try {
            $this->closeWorkerRoster();
        } finally {
            $this->stopsSettledByFailedStart = [];
            $this->stopsAwaitingReport = [];
            $releaseLosses?->__invoke();
        }
    }

    /** @return ?Closure(): void Release this writer's detached positions when the caller has finished its bookkeeping */
    private function takeLostAgentDeliveries(): ?Closure
    {
        $lost = $this->agentDeliveries;
        if ($lost === null) {
            return null;
        }
        $this->agentDeliveries = null;
        $lost->cancelWorkingNotices();
        return $this->workerServer->takeLostAgentDeliveries($lost);
    }

    /**
     * @throws InvalidArgumentException When a refusal owed to a frame held for a lost agent cannot be named
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws LogicException When an internal reader-union comparison precedes complete preparation
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws SocketException When standalone window cleanup cannot report a lost outcome
     */
    private function closeWorkerRoster(): void
    {
        $wasBusy = $this->busy() !== null;
        $this->silence->closed();
        // A started upload still needs process exit. A retired RT turn keeps its unwritten copy until cleanup.
        $this->discardUploadBuffers();
        if ($wasBusy) {
            $this->workerServer->noteWorkerBusyChanged($this);
        }
        $this->workerServer->testOrmForgetDoor()?->ormForgetWorkerGone($this);
        $this->workerServer->cronFireTestDoor()?->cronFireWorkerGone($this);
        $this->workerServer->accountOperationProbeTestDoor()?->accountOperationProbeWorkerGone($this);
        $this->workerServer->daemonNodeReportTestDoor()?->nodeReportWorkerGone($this);

        if (!$this->isRegistered) {
            return;
        }

        // Log worker disconnection on daemon side
        if ($this->workerIndex > 0) {
            $workerType = $this->isMonopolistic ? WorkerConstants::TYPE_MONOPOLISTIC : WorkerConstants::TYPE_REGULAR;
            Logger::debug("Worker #{$this->workerIndex} disconnected [type={$workerType}]");
        }

        $this->agentManager->dropReHydrateParticipant(ReHydrateRound::workerParticipant($this->workerIndex), $this);
        $this->agentManager->releaseRtSourcesOfWorker($this->workerIndex, $this->isMonopolistic);
        $this->agentManager->releaseReaderInterestOfWorker($this->workerIndex, $this);

        if ($this->workerIndex > 0) {
            foreach ($this->unansweredStarts() as $agentId) {
                $agent = $this->agentManager->getAgent((string)$agentId);
                if ($agent?->hasWorkerClient() === true && $agent->getWorkerClient() === $this) {
                    $this->workerServer->refuseAgentRecovery((string)$agentId);
                }
            }
            // A loss callback can raise after removal, before forgetAgentsOfWorker returns the lost ids.
            $workerId = $this->agentManager->calculateWorkerId($this->workerIndex, $this->isMonopolistic);
            $hosted = [];
            foreach ($this->agentManager->getAgents() as $agentId => $agent) {
                if ($this->agentManager->getAgentWorkerId((string)$agentId) === $workerId) {
                    $hosted[$agentId] = $agent;
                }
            }
            try {
                $lost = $this->agentManager->forgetAgentsOfWorker($this->workerIndex, $this->isMonopolistic);
            } catch (Throwable $failure) {
                try {
                    foreach ($hosted as $agentId => $agent) {
                        if ($this->agentManager->getAgent((string)$agentId) !== $agent) {
                            $this->workerServer->holdStartsOfLostAgents($this, [(string)$agentId]);
                        }
                    }
                } finally {
                    throw $failure;
                }
            }
            if ($lost !== []) {
                $this->workerServer->holdStartsOfLostAgents($this, $lost);
                Logger::info(
                    "Worker #{$this->workerIndex} died hosting " . count($lost) . ' agent(s): '
                    . implode(', ', $lost),
                );
            }
        }
    }
}
