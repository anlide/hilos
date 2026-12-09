<?php

declare(strict_types=1);

namespace Hilos\Socket\Client;

use Hilos\Cluster\Placement\PlacementId;
use Hilos\Core\Daemon\RtReplicaFreezeVisit;
use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Core\Daemon\MasterHeartbeat;
use Hilos\Socket\Worker\DTO\WorkerPingDTO;
use Hilos\Socket\Worker\DTO\WorkerPongDTO;
use Hilos\Socket\Worker\DTO\WorkerLongOperationDTO;
use Hilos\Socket\Worker\WorkerBusy;
use Hilos\Socket\Worker\WorkerSilenceWatch;
use Closure;
use Generator;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Socket\Exception\SocketTlsHandshakeException;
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
use Hilos\Database\Database;
use Hilos\ProtectedMode\ProtectedModeEntryGate;
use Hilos\ProtectedMode\ProtectedModeWorkerDispatch;
use Hilos\ProtectedMode\ProtectedModeRequestOutcome;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeReadyDTO;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Runtime\RtStaleness;
use Hilos\Runtime\Snapshot\RtSnapshotScope;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Runtime\Stream\RtSyncStreamFrame;
use Hilos\Runtime\Stream\RtSyncStreamOperation;
use Hilos\Runtime\Stream\RtWorkerThawCapture;
use Hilos\Socket\Client\Interface\WorkerClientInterface;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusal;
use Hilos\Socket\SocketException;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\WebSocket\DTO\HandshakeResponseSignalData;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupSubscribeSignalDTO;
use Hilos\Socket\Worker\DTO\AgentStartDTO;
use Hilos\Socket\Worker\DTO\AgentStopDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\ProtectedModeRequestOutcomeDTO;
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
use Hilos\Socket\Worker\DTO\WorkerDbSyncUpdatedMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerGroupJoinDTO;
use Hilos\Socket\Worker\DTO\WorkerGroupLeaveAllDTO;
use Hilos\Socket\Worker\DTO\WorkerLogWriteLevelDTO;
use Hilos\Socket\Worker\DTO\WorkerPageAccessReassessConnectionsMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerPageAccessReassessMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeDisableDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeEnableDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeCircleDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModePassDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeProgressDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeRefreezeDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeSettingsDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeVerifyDTO;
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

    /** @var array<int, string> Stop reports still due on this link after a failed start settled their orders */
    private array $stopsSettledByFailedStart = [];

    /** @var array<string, true> In-place restarts whose original mirrors may still be on this link */
    private array $restartPageMirrors = [];

    /** @var array<string, ?PlacementId> Outstanding starts sent on this exact connection */
    private array $startsAwaitingReport = [];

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

    /** @var ?SplQueue<WorkerWritePermission> Unstarted IPC lines that still need admission at write */
    private ?SplQueue $writePermissions = null;

    /** @var ?WeakMap<Closure, Closure(): void> First-byte outcomes keyed by the exact upload line's admission */
    private ?WeakMap $uploadStarts = null;

    /** Framework-first: only this master and this physical link observe the transport's first byte. */
    private ?WorkerAgentDeliveries $agentDeliveries = null;

    /** Logical offset of the buffered head, adjusted when an unstarted line is removed or replaced. */
    private int $writePosition = 0;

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
     */
    public function discardUploadBuffers(): void
    {
        $this->linkClosed = true;
        $this->readBuffer = '';
        $this->replayedBytes = 0;
        $this->heldForRtSyncStream = '';
        $this->heldOrderKeys = [];
        $this->writeBuffer = '';
        $this->writePermissions = null;
        $this->writePosition = 0;
        $this->retireIpcReplies();
    }

    /**
     * Ends this IPC's right to answer a decoded send, even when its native watch refused to detach.
     *
     * @throws InvalidFormatException When standalone cleanup cannot form an outcome
     */
    public function retireIncomingAgentSends(): void
    {
        $this->linkClosed = true;
        if ($this->heldAgentSends !== [] || $this->interruptedAgentSend !== null) {
            $interrupted = $this->interruptedAgentSend;
            $this->interruptedAgentSend = null;
            $this->workerServer->finishLostIpcReplies($this->heldAgentSends, $interrupted);
        }
    }

    /**
     * Transfers unwritten application replies in both directions after this IPC stops writing.
     * @throws InvalidFormatException When standalone cleanup cannot form an outcome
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
            $this->retireIpcReplies();
        } finally {
            $this->takeLostAgentDeliveries()?->__invoke();
        }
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
     * @throws InvalidFormatException When a frame does not decode, names no known type,
     *     or lacks a field its DTO needs
     * @throws AgentDaemonCreationFailedException When agent creation fails during message handling
     * @throws HilosException When buffered wire input refuses to become a DTO, or a re-queued
     *     frame carries an empty signal name
     */
    protected function processReadBuffer(): void
    {
        $this->finishInterruptedAgentSend();
        for ($processed = 0; $this->readBuffer !== ''; ++$processed) {
            $message = $this->extractReadBufferJsonMessage($processed);
            if ($message === null) {
                // Incomplete input waits for bytes; a complete remainder already owes a portion.
                break;
            }

            $this->processMessage($message);
        }
    }

    /**
     * Process message from worker. A frame that waits for the parts the RT stream took is set aside
     * unhandled ({@see self::waitsForRtSyncStream()}); the parsing goes on behind it.
     *
     * @param string $message Complete JSON message payload
     * @throws InvalidFormatException When a frame does not decode, names no known type,
     *     or lacks a field its DTO needs
     * @throws InvalidArgumentException When a frame the master re-queues carries an empty signal name
     * @throws AgentDaemonCreationFailedException When agent creation fails during message handling
     * @throws LogicException When the page restart entrance was not wired
     * @throws EnvException When a page restart cannot read the local cluster configuration
     * @throws ClusterConfigurationException When the local cluster identity is invalid
     * @throws ClusterDisabledException When an enabled cluster refuses its identity
     * @throws HilosException When the master upload owner cannot apply a control report
     */
    private function processMessage(string $message): void
    {
        // Parse JSON message and create appropriate DTO
        $workerDTO = WorkerDTO::factoryWorkerDTO($message);
        try {
            if (!$this->prepareWorkerMessage($workerDTO, $message)) {
                return;
            }
        } catch (Throwable $failure) {
            if ($workerDTO instanceof WorkerAgentMessageDTO && $workerDTO->sendId !== null) {
                $this->interruptedAgentSend = $this->heldAgentSends[$workerDTO->sendId] ?? $this->earlyAgentOutcome($workerDTO);
                unset($this->heldAgentSends[$workerDTO->sendId]);
                // A reader that keeps the link can resume the tail already read in this portion.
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
            $workerDTO instanceof WorkerGroupLeaveAllDTO => $this->handleGroupLeaveAllMessage($workerDTO),
            $workerDTO instanceof WorkerAgentRestartRequestDTO => $this->handleAgentRestartRequestMessage($workerDTO),
            $workerDTO instanceof WorkerProtectedModeEnableDTO => $this->handleProtectedModeEnableMessage($workerDTO),
            $workerDTO instanceof WorkerProtectedModeDisableDTO => $this->handleProtectedModeDisableMessage($workerDTO),
            $workerDTO instanceof WorkerProtectedModeVerifyDTO => $this->handleProtectedModeVerifyMessage($workerDTO),
            $workerDTO instanceof WorkerProtectedModeProgressDTO => $this->handleProtectedModeProgressMessage($workerDTO),
            $workerDTO instanceof WorkerProtectedModePassDTO => $this->handleProtectedModePassMessage($workerDTO),
            $workerDTO instanceof WorkerProtectedModeCircleDTO => $this->handleProtectedModeCircleMessage($workerDTO),
            $workerDTO instanceof WorkerProtectedModeRefreezeDTO => $this->handleProtectedModeRefreezeMessage($workerDTO),
            default => Logger::error("Unknown message type received from worker: " . get_class($workerDTO)),
        };
    }

    /**
     * @param WorkerDTO $workerDTO Decoded frame on this IPC
     * @param string $message Original bytes retained when the frame waits for RT
     * @return bool Whether the frame can now enter its handler
     * @throws EventLoopException When the worker pulse cannot be armed
     */
    private function prepareWorkerMessage(WorkerDTO $workerDTO, string $message): bool
    {
        if ($this->replayedBytes > 0) {
            $this->replayedBytes -= strlen($message) + 1;
        } elseif ($this->isRegistered && !$this->silenceWatch()->isStopping()) {
            $now = $this->pulseNow();
            $wasBusy = $this->busy() !== null;
            if ($workerDTO instanceof WorkerLongOperationDTO) {
                $this->silence->declared($now, $workerDTO->seconds, $workerDTO->agentId, $workerDTO->what, $this->pulseEpochUs());
            } else {
                $this->silence->frameReceived($now);
            }
            $this->armPulse($now);
            if ($wasBusy || $this->busy() !== null) {
                $this->workerServer->noteWorkerBusyChanged($this);
            }
        }
        if ($this->waitsForRtSyncStream($workerDTO)) {
            // With the newline that ends every frame, so it reads again from the head of the buffer.
            $this->heldForRtSyncStream .= $message . "\n";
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
     * of pages (by session as well), an agent's command reply and the outcome of a cron rule a console asked to fire,
     * the release of what a stopped agent owned in RT, the report of its stop - while the stream reads, and once one
     * waits, every such frame behind it and every part or skip of an operation written after it: that operation is not
     * the one the held frame waits for. The stop report is the fence the master starts
     * the agent elsewhere behind ({@see self::awaitsStopReport()}), so the old instance's writes are queued here ahead
     * of it; the release lets the master announce them to the peers as the agent's. A report of the
     * start or stop of an agent whose start or stop a held frame reports waits too, as the worker wrote it behind
     * that frame: an agent restarted on this worker is not read as started ahead of its old instance's stop. The
     * response to a browser's handshake waits as well: the browser acts on it with frames judged against the
     * connection row written right before it, and a group's worker reads who the socket is from its RT copy of the
     * row, so the master queues it behind the write. Every answer to the same socket behind it waits with it - the
     * rotation ticket, the answer to the sign-in - as the worker wrote it behind the response
     * ({@see self::orderKeyOf()}). HTTP replies, the other answers to browsers, DB sync, the other lifecycle reports,
     * the stream's answers and the other control frames are handled at once; none of them is read against what the
     * master has not read yet.
     *
     * @param WorkerDTO $workerDTO Frame just parsed
     * @return bool Whether it waits
     */
    private function waitsForRtSyncStream(WorkerDTO $workerDTO): bool
    {
        if ($workerDTO instanceof WorkerRtSyncStreamDTO) {
            return $this->heldForRtSyncStream !== '' && !$workerDTO->frame->isAnswer();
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
            || $workerDTO instanceof WorkerPageAccessReassessConnectionsMessageDTO || $workerDTO instanceof WorkerTestCronFiredDTO;

        return $inTurn && ($this->heldForRtSyncStream !== '' || $this->rtSyncStream?->isReading() === true);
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
        $agent = $this->agentManager->getAgent($agentId);
        $placementId = $this->startsAwaitingReport[$agentId] ?? null;
        if ($placementId !== null && ($agent?->hasWorkerClient() !== true || $agent->getWorkerClient() !== $this)) {
            unset($this->startsAwaitingReport[$agentId]);
            $this->workerServer->stopOrphanedPlacement($this, AgentId::fromId($agentId), $placementId);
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
        unset($this->startsAwaitingReport[$agentId], $this->restartPageMirrors[$agentId]);
        try {
            $this->agentManager->handleAgentStarted(
                $dto,
                $placementId === null ? null : fn(): bool => $this->workerServer->acceptsPlacementStartReport($agentId, $placementId),
            );
            if ($placementId !== null && $agent !== null && $this->agentManager->getAgent($agentId) === $agent) {
                if ($this->agentManager->isAgentStarted($agentId)) {
                    $this->workerServer->reportPlacementWorkerStarted($agentId, $placementId);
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
        unset($this->startsAwaitingReport[$agentId]);
        if ($pending) {
            unset($this->restartPageMirrors[$agentId]);
        }
        if ($pending && $this->awaitsStopReport($agentId)) {
            // A failed start already establishes the absence that the stop behind it reports.
            $this->stopsSettledByFailedStart[$this->stopsAwaitingReport[$agentId]] = $agentId;
            unset($this->stopsAwaitingReport[$agentId]);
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
        unset($this->stopsAwaitingReport[$agentId], $this->startsAwaitingReport[$agentId]);
        $this->agentDeliveries?->refuseRecovery($dto->agentId);
        if ($agent?->hasWorkerClient() === true && $agent->getWorkerClient() === $this) {
            $this->workerServer->refuseAgentRecovery($dto->agentId);
        }
        $this->workerServer->noteWorkerStopReport($this, $dto->agentId);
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
        $this->agentManager->handleWorkerDbReHydrate($dto->agentId);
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
                    if ($client === null || $client->heldForRtSyncStream === '') {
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
        $this->rtSyncStream()->sendSnapshot(
            $collectionKey,
            RtSnapshotScope::whole(),
            staleRows: RtStaleness::cut($collectionKey),
            announcement: $announcement,
            origin: $origin,
        );
    }

    /**
     * Records a group membership the worker admitted.
     *
     * The master keeps the registry every fan-out is resolved against, but it stopped writing
     * to it off the client frame: a join is judged in the worker that owns the group, and only
     * that side knows who is behind the socket and what full name their identity builds. So
     * this is the master doing as it is told, and the frame arrives only for a join that has
     * already passed the group's own admission.
     *
     * @param WorkerGroupJoinDTO $dto DTO with the full group name, the connection and the join params
     */
    private function handleGroupJoinMessage(WorkerGroupJoinDTO $dto): void
    {
        Hilos::$sr?->subscribeToGroup($dto->data->group, new WebSocketGroupSubscribeSignalDTO(
            acceptKey: $dto->data->acceptKey,
            group: $dto->data->group,
            params: $dto->data->params,
        ));
    }

    /**
     * Drops every group membership of connections whose person changed, then has it fanned out (HIL-1284).
     *
     * Applied to the master's registry at receipt, as {@see handleGroupJoinMessage()} records a
     * join, so the two take effect in the order the worker sent them. Queued instead, the leave
     * would be overtaken by the join the same worker sends right after it - the block notice's
     * export group - and would then erase that join on its way through. Only the fan-out to the
     * other workers and the other nodes is queued, naming this worker as the one to skip.
     *
     * @param WorkerGroupLeaveAllDTO $dto Connections leaving every group
     * @throws InvalidArgumentException When the queued fan-out carries an empty name
     */
    private function handleGroupLeaveAllMessage(WorkerGroupLeaveAllDTO $dto): void
    {
        foreach ($dto->data->acceptKeys as $acceptKey) {
            Hilos::$sr?->unsubscribeFromAllGroups($acceptKey);
        }

        $this->agentManager->handleWorkerGroupLeaveAll($dto, $this->getWorkerIndex());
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
     * Handle protected-mode verify request from an initiator worker.
     *
     * The frame an initiator sends when its destructive operation ends: the freeze moves to its
     * verification window rather than lifting, so the system opens to pass holders only. Routed
     * and authorized exactly like the disable above.
     *
     * @param WorkerProtectedModeVerifyDTO $dto DTO with the identity of the agent asking for the window
     */
    private function handleProtectedModeVerifyMessage(WorkerProtectedModeVerifyDTO $dto): void
    {
        Hilos::$cluster?->protectedMode()?->requestVerify($dto->data);
    }

    /**
     * Handle a protected-mode progress mark from an initiator worker.
     *
     * The one frame of the set that asks for nothing: it stamps the freeze row so a watchdog can
     * tell an operation that is legitimately long from one that hung. Routed and authorized
     * exactly like the requests around it, and dropped just as quietly when this node holds no
     * freeze - a mark under no freeze is a report to nobody, not an error.
     *
     * @param WorkerProtectedModeProgressDTO $dto DTO with the identity of the agent reporting the progress
     */
    private function handleProtectedModeProgressMessage(WorkerProtectedModeProgressDTO $dto): void
    {
        Hilos::$cluster?->protectedMode()?->requestProgress($dto->data);
    }

    /**
     * Handle protected-mode pass request from an initiator worker.
     *
     * Records one more minted pass on the freeze row. Only its hash travels here; the clear key
     * never leaves the operator's terminal.
     *
     * @param WorkerProtectedModePassDTO $dto DTO with the minting agent identity and the pass hash
     */
    private function handleProtectedModePassMessage(WorkerProtectedModePassDTO $dto): void
    {
        Hilos::$cluster?->protectedMode()?->requestPass($dto->data);
    }

    /**
     * Handle the verifier circle an initiator worker photographed under the freeze.
     *
     * Writes the photograph on the freeze row, whole: the circle is read once, in the worker that
     * may reach the database, and the row that decides admission belongs to this master. What
     * arrives is already hashes and a count - no address of anybody named ever reaches this side.
     *
     * @param WorkerProtectedModeCircleDTO $dto DTO with the photographing agent identity and the circle it saw
     * @throws HilosException When the photograph cannot be committed to local runtime
     */
    private function handleProtectedModeCircleMessage(WorkerProtectedModeCircleDTO $dto): void
    {
        Hilos::$cluster?->protectedMode()?->requestCircle($dto->data);
    }

    /**
     * Handle protected-mode refreeze request from an initiator worker.
     *
     * The other exit from the verification window: the system closes back to a full freeze, every
     * pass is void, and another destructive operation may run.
     *
     * @param WorkerProtectedModeRefreezeDTO $dto DTO with the identity of the agent asking to close back
     */
    private function handleProtectedModeRefreezeMessage(WorkerProtectedModeRefreezeDTO $dto): void
    {
        Hilos::$cluster?->protectedMode()?->requestRefreeze($dto->data);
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
     * @param string $message Serialized IPC line without its delimiter
     * @param ?Closure(): bool $permitted Admission at the stream turn and before its first transport byte
     * @param bool $batchable Whether adjacent direct signal permissions can share one write
     * @param ?string $revokedMessage Replacement IPC line without its delimiter, or null to discard
     * @param ?Closure(): void $onStarted Observation of the first accepted byte of the admitted line
     */
    private function queueInTurnWrite(
        string $message, ?Closure $permitted, bool $batchable = false, ?string $revokedMessage = null, ?Closure $onStarted = null,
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
                $this->writePosition + strlen($this->writeBuffer), strlen($bytes), $permitted, $batchable,
                $revokedMessage === null ? '' : $revokedMessage . "\n", $onStarted,
            ));
            $this->queueWrite($bytes);
        } elseif ($revokedMessage !== null) {
            $this->send($revokedMessage);
        }
    }

    /**
     * The upload's first-byte check can raise {@see RtActionsStateCollectionNullException} for a missing collection
     * or {@see RtCollectionNotReadableException} for an unreadable declaration. Both reach the caller of {@see AbstractClient::write()}.
     *
     * @return string Runnable IPC prefix ending before the next independently guarded line
     */
    protected function bytesToWrite(): string
    {
        if ($this->writePermissions === null) {
            return parent::bytesToWrite();
        }

        $line = $this->writePermissions->bottom();
        if (($line->permitted)()) {
            foreach ($this->writePermissions as $next) {
                if ($next !== $line && (!$line->batchable || !$next->batchable || !($next->permitted)())) {
                    return substr($this->writeBuffer, 0, $next->offset - $this->writePosition);
                }
            }
            return parent::bytesToWrite();
        }
        $prefix = $line->offset - $this->writePosition;
        if ($prefix > 0) {
            return substr($this->writeBuffer, 0, $prefix);
        }

        $this->writeBuffer = $line->replacement . substr($this->writeBuffer, $line->length);
        // Keep the logical offsets of every subsequent line across a removal or replacement.
        $this->writePosition = $this->writeBuffer === '' ? 0 : $line->offset + $line->length - strlen($line->replacement);
        $this->forgetWritePermission();
        if ($this->writePermissions !== null) {
            // Resolve at most one revoked line per ready portion.
            $this->markReady();
            return '';
        }

        return parent::bytesToWrite();
    }

    /**
     * @param int $written Bytes acknowledged by the transport
     * @param int $retained Bytes accepted by native TLS and still owed unchanged
     * @throws HilosException When a started worker delivery cannot release its wait
     */
    protected function onTransportWrite(int $written, int $retained): void
    {
        $end = $this->writePosition + $written;
        try {
            if ($written > 0) {
                $this->agentDeliveries?->startBefore($end);
            }
        } finally {
            $startedThrough = $this->writePosition + max($written, $retained);
            $this->writePosition = $written === strlen($this->writeBuffer) ? 0 : $end;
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
            $line = $client->agentDeliveries?->lineAt($id, $client->writePosition + strlen($client->writeBuffer));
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
     */
    public function sendInTurn(string $message, ?string $agentId = null, ?Closure $permitted = null): void
    {
        $this->writeInAgentTurn($agentId, static fn (self $client) => $client->queueInTurnWrite($message, $permitted));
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
     */
    private function writeInAgentTurn(?string $agentId, Closure $write, ?Closure $finishActionTurn = null): void
    {
        if ($this->shouldClose || $this->linkClosed) {
            $finishActionTurn?->__invoke(true);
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
        });
    }

    /**
     * Send a frame naming an agent - its stop, the answer to its protected-mode entry, the verdict on
     * its re-hydrate announcement: at once, unless a frame naming the same agent waits for its turn behind this link's stream
     * ({@see self::sendInTurn()}); then it goes behind that frame, so the worker handles a stop after
     * a signal sent to the agent before it, or after its start, and not with no agent left for the signal.
     *
     * @param string $agentId Agent the frame names
     * @param string $message Message to send
     */
    private function sendNamingAgent(string $agentId, string $message): void
    {
        if (isset($this->waitingInTurn[$agentId])) {
            $this->sendInTurn($message, $agentId);

            return;
        }
        $this->send($message);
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
     */
    public function sendAgentStart(
        string $agentType,
        ?string $agentIndex = null,
        array $liveAcceptKeys = [],
        ?PlacementId $placementId = null,
    ): void {
        // external-boundary: the neutral element of the agent id — a singleton is the bare type
        $agentId = $agentType . ($agentIndex !== null ? ":{$agentIndex}" : '');
        Logger::debug("Sending agent_start signal to worker [agentId={$agentId}] [agentType={$agentType}]"
            . ' [agentIndex=' . ($agentIndex ?? 'null') . "] [workerIndex={$this->workerIndex}]");

        $dto = new AgentStartDTO(
            agentId: $agentId,
            liveAcceptKeys: $liveAcceptKeys,
        );

        $this->startsAwaitingReport[$agentId] = $placementId;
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
        $this->agentDeliveries?->refuseRecovery($agentId);
        $stopId = $this->stopsAwaitingReport[$agentId] ??= ++$this->stopSequence;
        if ($keepPageMirrors) {
            $this->restartPageMirrors[$agentId] = true;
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
        if (!isset($this->restartPageMirrors[$agentId])) {
            return;
        }
        unset($this->restartPageMirrors[$agentId]);
        if (!$this->linkClosed && !$this->shouldClose()) {
            $this->sendNamingAgent($agentId, new AgentStopDTO($agentId, AgentStopDTO::DISCARD_RESTART_MIRRORS)->toJson());
        }
    }

    /**
     * @param DaemonAgentMessageDTO $release Exact historical release for a page that may still be held on this link
     */
    public function releaseRestartPageMirror(DaemonAgentMessageDTO $release): void
    {
        if (isset($this->restartPageMirrors[$release->agentId]) && !$this->linkClosed && !$this->shouldClose()) {
            $this->sendInTurn($release->toJson(), $release->agentId);
        }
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
     * A registered link consumes its due pulse after the same read portion.
     *
     * @throws HilosException When the pulse cannot be armed or the process cannot be observed or signaled
     */
    public function onTick(): void
    {
        if ($this->shouldClose) {
            return;
        }
        if ($this->isRegistered) {
            if ($this->pulseDue || $this->pulseTimer === null) {
                $this->advancePulse();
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
     */
    private function releaseWorkerDeliveriesAndRoster(): void
    {
        if ($this->rosterClosed) {
            return;
        }
        $this->rosterClosed = true;
        $this->linkClosed = true;
        $this->rtSyncStream?->retireWorkerOutgoing();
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
        return $this->workerServer->takeLostAgentDeliveries($lost);
    }

    /**
     * @throws InvalidArgumentException When a refusal owed to a frame held for a lost agent cannot be named
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws LogicException When an internal reader-union comparison precedes complete preparation
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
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
