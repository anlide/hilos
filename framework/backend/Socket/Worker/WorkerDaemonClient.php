<?php

declare(strict_types=1);

namespace Hilos\Socket\Worker;

use Closure;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Socket\Worker\DTO\GroupOperationResultDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeRequestDTO;
use Event;
use EventBase;
use Generator;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Core\Daemon\SignalHoldIndex;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Socket\Worker\DTO\DaemonGroupAdmissionCanceledDTO;
use Hilos\Cluster\Peer\Topic\ConnectionsOrderKind;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\ProcessException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\ProtectedMode\DTO\ProtectedModeCircleSignalData;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Socket\AbstractSocket;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\SocketException;
use Hilos\Socket\SocketOperation;
use Hilos\Socket\Worker\DTO\ProtectedModeWindowOutcomeDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeWindowRequestDTO;
use Hilos\Utils\Logger;
use SplQueue;
use Throwable;

/**
 * WorkerDaemonClient - Client for worker to connect to daemon.
 *
 * Handles socket connection from worker process to daemon WorkerServer.
 * Manages reading/writing messages using JSON protocol (ready for DTO wrapping).
 *
 * This is framework-level functionality as it's needed by any worker process
 * to establish communication with daemon.
 */
class WorkerDaemonClient extends AbstractSocket
{
    /** @var list<int> Signals received only by this worker's event base */
    private const array PROCESS_SIGNALS = [SIGTERM, SIGINT, SIGHUP];

    /** Bytes requested per socket read while draining the daemon connection. */
    private const int READ_CHUNK_BYTES = 65536;

    /** Connection lifecycle state; LOST is terminal until close() resets it. */
    protected DaemonConnectionState $state = DaemonConnectionState::IDLE;

    /** @var string Read buffer */
    private string $readBuffer = '';

    /** @var string Write buffer */
    private string $writeBuffer = '';

    /** @var ?SplQueue<string|Closure(): void|WorkerCircleOutput> Writes behind the first active photograph */
    private ?SplQueue $writeTurns = null;

    /** Numbering and byte positions belong to this daemon connection. */
    private int $windowRequestSequence = 0;
    private int $writePosition = 0;

    /** @var array<int, ?int> Outstanding requests by first byte offset, null while waiting for their write turn */
    private array $windowRequestOffsets = [];

    /** @var ?array{int, string} Latest queued photograph until its contribution can be read in local RT */
    private ?array $circleEvidence = null;

    private int $protectedModeRequestSequence = 0;

    /** @var array<int, ?int> Byte offset of each pending protected-mode request's first byte */
    private array $protectedModeRequestOffsets = [];

    /** @var array<string, WorkerGroupWait> Original continuations by IPC request id */
    private array $groupWaits = [];

    /** @var array<string, SignalHoldIndex> Group waits that end on connection or generation loss */
    private array $groupWaitsByConnection = [];

    /** @var array<int, string> Original request id by slot */
    private array $groupWaitRequests = [];

    /** @var array<string, int> Slot by request id */
    private array $groupWaitSlots = [];

    /** @var array<string, string> Browser attempt id to the original request id on this link */
    private array $browserGroupWaits = [];

    private int $lastGroupWaitSlot = 0;

    /** @var array<WorkerDTO> Message queue for received messages */
    private array $messageQueue = [];

    /** One base for socket waits and process signals, available before connect(). */
    private ?EventBase $waitBase = null;

    /** Read watch on the daemon socket for the idle wait; off the watch before the socket closes. */
    private ?Event $waitEvent = null;

    /** Reusable timer armed only for the current idle wait. */
    private ?Event $waitTimer = null;

    /** Whether the persistent read watch fired during the current wait. */
    private bool $waitReadable = false;

    /** @var list<Event> Process signal watches, kept through connection loss and final sending */
    private array $processSignalEvents = [];

    /** @var array<int, true> Process signals awaiting ordinary manager code */
    private array $pendingProcessSignals = [];

    /**
     * Installs the worker's only POSIX receiver before connecting. Callbacks only
     * remember signals; the same base wakes a socket wait without lifecycle work.
     *
     * @throws ProcessException When a signal watch or its installation mask fails
     */
    public function installProcessSignalHandlers(): void
    {
        if ($this->processSignalEvents !== []) {
            return;
        }
        if (!pcntl_sigprocmask(SIG_BLOCK, self::PROCESS_SIGNALS, $originalMask)) {
            throw new ProcessException('Cannot block signals while installing the worker wait.');
        }

        try {
            $this->waitBase ??= new EventBase();
            foreach (self::PROCESS_SIGNALS as $signal) {
                $event = Event::signal($this->waitBase, $signal, function (int $receivedSignal): void {
                    $this->pendingProcessSignals[$receivedSignal] = true;
                });
                if ($event === false) {
                    throw new ProcessException("Cannot create worker signal event for signal $signal.");
                }
                $this->processSignalEvents[] = $event;
                if (!$event->add()) {
                    throw new ProcessException("Cannot install worker signal event for signal $signal.");
                }
            }
        } catch (Throwable $failure) {
            $this->close();
            throw $failure;
        } finally {
            if (!pcntl_sigprocmask(SIG_SETMASK, $originalMask)) {
                $this->close();
                throw new ProcessException('Cannot restore the signal mask after installing the worker wait.');
            }
        }
    }

    /**
     * Dispatches one ready batch without waiting, even before connection or after
     * EOF. LOOP_ONCE prevents an unread persistent socket from spinning here.
     * Retains process signal marks for consumeProcessSignals(); a completed native
     * awaitReadable() has already dispatched callbacks and needs only that drain.
     *
     * @throws ProcessException When the event base cannot dispatch ready signals
     */
    public function pollProcessSignals(): void
    {
        if ($this->processSignalEvents !== [] && !$this->waitBase->loop(EventBase::LOOP_ONCE | EventBase::LOOP_NONBLOCK)) {
            throw new ProcessException('Cannot dispatch worker process signals.');
        }
    }

    /**
     * Takes already dispatched marks without pumping the event base. Call after
     * awaitReadable(), or pollProcessSignals() on paths without a native read wait.
     *
     * @return list<int> Signals to apply outside event callbacks
     */
    public function consumeProcessSignals(): array
    {
        $signals = array_keys($this->pendingProcessSignals);
        $this->pendingProcessSignals = [];
        return $signals;
    }

    /**
     * Connect to daemon WorkerServer (non-blocking)
     *
     * Starts connection attempt. Use checkConnection() to verify connection status.
     * Connection is established when isConnected() returns true.
     * Does nothing outside the IDLE state: a connection that was established or
     * lost is never re-dialled, because the daemon supervises workers and starts
     * a replacement instead of expecting one to come back.
     *
     * @throws SocketException When socket operations fail
     * @throws EnvException When WORKER_COMM_HOST or WORKER_COMM_PORT is missing or invalid
     */
    public function connect(): void
    {
        if ($this->state !== DaemonConnectionState::IDLE) {
            return;
        }

        $host = Hilos::$env[EnvConstants::WORKER_COMM_HOST]->string();
        $port = Hilos::$env[EnvConstants::WORKER_COMM_PORT]->int();

        // Create socket
        $socket = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        if ($socket === false) {
            $this->handleSocketError(SocketOperation::CREATE);
            return;
        }
        $this->socket = $socket;

        // Set non-blocking mode
        if (!socket_set_nonblock($this->socket)) {
            $this->handleSocketError(SocketOperation::SET_NONBLOCK);
            return;
        }

        // Connect (non-blocking)
        $result = socket_connect($this->socket, $host, $port);
        if ($result === false) {
            // handleSocketError will handle ERR_INPROGRESS, ERR_WOULDBLOCK/WSA_WOULDBLOCK (returns silently)
            // For other errors, it will throw appropriate exceptions
            $this->handleSocketError(SocketOperation::CONNECT);
            // Connection started, will complete asynchronously (if no exception was thrown)
        }

        // Connection started (non-blocking), will be checked asynchronously
        // Note: Worker ID will be sent after connection is established
        // by the worker manager that has access to worker ID
        $this->state = DaemonConnectionState::CONNECTING;
    }

    /**
     * Check connection status asynchronously
     *
     * For non-blocking sockets, this checks if connection is established
     * using socket_select. Must be called repeatedly until isConnected() returns true.
     * Only the CONNECTING state is polled: a socket the peer has already closed
     * still selects as writable, so any other state would be resurrected here.
     *
     * @throws SocketException When socket select or connection check fails
     */
    public function checkConnection(): void
    {
        if ($this->state !== DaemonConnectionState::CONNECTING || $this->socket === null) {
            return;
        }

        // Check if socket is ready for writing (indicates connection is established)
        $write = [$this->socket];
        $except = [$this->socket];
        $read = [];

        $result = socket_select($read, $write, $except, 0);

        if ($result === false) {
            // Error occurred - handleSocketError will handle ERR_WOULDBLOCK/WSA_WOULDBLOCK
            $this->handleSocketError(SocketOperation::CONNECT);
            return;
        }

        if ($result > 0) {
            // Check if there's an error in the exception set
            if (!empty($except)) {
                // Connection failed
                $this->handleSocketError(SocketOperation::CONNECT);
                return;
            }

            // Socket is ready for writing - connection is established
            // Check for connection errors using SO_ERROR
            $errorCode = socket_get_option($this->socket, SOL_SOCKET, SO_ERROR);
            if ($errorCode !== 0 && $errorCode !== false) {
                // Connection error occurred
                socket_clear_error($this->socket);
                $this->handleSocketError(SocketOperation::CONNECT);
                return;
            }

            // Connection is established
            $this->state = DaemonConnectionState::CONNECTED;
        }
    }

    /**
     * Get next message from queue
     *
     * Returns one message from queue and removes it.
     * Returns null if queue is empty.
     *
     * @return ?WorkerDTO Message DTO or null if queue is empty
     */
    public function getNextMessage(): ?WorkerDTO
    {
        if (empty($this->messageQueue)) {
            return null;
        }

        return array_shift($this->messageQueue);
    }

    /**
     * Drain available socket bytes and parse them once, before reporting EOF or a read error.
     *
     * An empty read means the daemon closed its end: the connection goes to the
     * terminal LOST state, and already parsed messages stay in the queue.
     *
     * @throws SocketException When socket read fails or read buffer limits are exceeded
     * @throws InvalidFormatException When a frame does not decode, names no known type,
     *     or lacks a field its DTO needs
     * @throws HilosException When buffered wire input refuses to become a DTO
     */
    public function read(): void
    {
        if (!$this->isConnected()) {
            return;
        }

        $data = '';
        do {
            // warning-suppressed: after parsing the bytes, would-block is cleared and other errors go to handleSocketError()
            $chunk = @socket_read($this->socket, self::READ_CHUNK_BYTES, PHP_BINARY_READ);
            if ($chunk === '' || $chunk === false) {
                break;
            }
            $data .= $chunk;
        } while (true);

        if ($data !== '') {
            $this->readBuffer .= $data;
            $this->processReadBuffer();
        }

        if ($chunk === false) {
            $errorCode = socket_last_error($this->socket);
            if ($errorCode === self::ERR_WOULDBLOCK || $errorCode === self::WSA_WOULDBLOCK) {
                socket_clear_error($this->socket);
                return;
            }
            $this->handleSocketError(SocketOperation::READ);
        } else {
            $this->loseConnection();
        }
    }

    /**
     * Write buffered data to socket.
     *
     * Silently does nothing once the connection is lost; undelivered bytes are
     * dropped rather than kept for a reconnect that never happens.
     *
     * @throws SocketException When socket write fails
     */
    public function write(): void
    {
        if (!$this->isConnected()) {
            return;
        }
        if ($this->writeBuffer === '') {
            $this->advanceWriteTurn();
            if ($this->writeBuffer === '') {
                return;
            }
        }

        // warning-suppressed: a false return goes to handleSocketError(), which reads the error code
        $written = @socket_write($this->socket, $this->writeBuffer);

        if ($written === false) {
            // handleSocketError will handle ERR_WOULDBLOCK/WSA_WOULDBLOCK
            $this->handleSocketError(SocketOperation::WRITE);
            return;
        }

        $this->writePosition += $written;
        $this->writeBuffer = substr($this->writeBuffer, $written);
    }

    /**
     * Check whether bytes handed to send() are still waiting for the socket.
     *
     * @return bool True while the write buffer is not empty
     */
    public function hasPendingWrite(): bool
    {
        return $this->writeBuffer !== '' || $this->writeTurns !== null;
    }

    /**
     * Monotonic count of bytes already handed to the socket or waiting in the write buffer.
     *
     * @return int Byte offset on the current daemon connection
     */
    public function queuedWriteOffset(): int
    {
        return $this->writePosition + strlen($this->writeBuffer);
    }

    /**
     * Wait until the socket takes more bytes, no longer than the given time.
     *
     * Returns either way - ready or out of time - and writes nothing: the caller
     * writes. Does nothing unless connected. An interrupted wait returns like one
     * that ran out, because select() leaves its error on the process and not on
     * the socket.
     *
     * @param float $timeoutSeconds Longest wait, in seconds
     * @throws SocketException When the select fails and the socket carries an error of its own
     */
    public function awaitWritable(float $timeoutSeconds): void
    {
        if (!$this->isConnected()) {
            return;
        }

        $read = [];
        $write = [$this->socket];
        $except = [];
        $seconds = (int)floor($timeoutSeconds);
        $microseconds = (int)(($timeoutSeconds - floor($timeoutSeconds)) * TimeConstants::US_PER_SECOND);

        // warning-suppressed: a false return goes to handleSocketError(), which reads the socket's error code
        if (@socket_select($read, $write, $except, $seconds, $microseconds) === false) {
            $this->handleSocketError(SocketOperation::SELECT);
        }
    }

    /**
     * Wait until the daemon sends something, no longer than the given time.
     *
     * Reads nothing. READABLE includes EOF; the caller reads on its next pass.
     * The persistent read watch shares its base with the process signal receiver.
     * Every early return removes the reusable one-shot timer, leaving signals
     * marked for consumeProcessSignals() and bytes for read(). Drain those marks
     * without pollProcessSignals(): this native loop already ran the callbacks.
     *
     * @param float $timeoutSeconds Longest wait, in seconds
     * @return WorkerReadWake Readiness, elapsed bound, interruption, or no socket
     * @throws SocketException When a watch, timer, or event loop cannot run
     */
    public function awaitReadable(float $timeoutSeconds): WorkerReadWake
    {
        if (!$this->isConnected() || $this->socket === null) {
            return WorkerReadWake::UNAVAILABLE;
        }
        if ($this->pendingProcessSignals !== []) {
            return WorkerReadWake::INTERRUPTED;
        }

        $this->waitBase ??= new EventBase();
        if ($this->waitEvent === null) {
            $this->waitEvent = new Event($this->waitBase, $this->socket, Event::READ | Event::PERSIST, function (): void {
                $this->waitReadable = true;
            });
            if (!$this->waitEvent->add()) {
                $this->waitEvent->free();
                $this->waitEvent = null;
                throw new SocketException('Cannot watch the daemon socket for worker input.');
            }
        }
        $this->waitTimer ??= new Event($this->waitBase, -1, Event::TIMEOUT, static function (): void {
        });
        $this->waitReadable = false;
        try {
            if (!$this->waitTimer->add(max(0.0, $timeoutSeconds))) {
                throw new SocketException('Cannot arm the worker socket wait timer.');
            }
            if (!$this->waitBase->loop(EventBase::LOOP_ONCE)) {
                throw new SocketException('Cannot wait for worker socket input.');
            }
            if ($this->waitReadable) {
                return WorkerReadWake::READABLE;
            }
            return $this->waitTimer->pending(Event::TIMEOUT) ? WorkerReadWake::INTERRUPTED : WorkerReadWake::TIMEOUT;
        } finally {
            $this->waitTimer->del();
        }
    }

    /**
     * Send message to daemon (appends to write buffer).
     *
     * @param WorkerDTO|array<string, mixed> $data Message DTO or array to encode as JSON
     */
    public function send(WorkerDTO|array $data): void
    {
        $this->sendEncodedLine(self::encodeLine($data));
    }

    /**
     * @param string $requestId Original request id
     * @param WorkerGroupWait $wait Continuation for the exact initiating owner
     * @return bool Whether the original IPC and owner can still take the request
     */
    public function awaitGroupAttempt(string $requestId, WorkerGroupWait $wait): bool
    {
        if (!$this->isConnected() || isset($this->groupWaits[$requestId]) || !($wait->isCurrent)()) {
            return false;
        }
        $this->groupWaits[$requestId] = $wait;
        $slot = ++$this->lastGroupWaitSlot;
        $this->groupWaitSlots[$requestId] = $slot;
        $this->groupWaitRequests[$slot] = $requestId;
        ($this->groupWaitsByConnection[$wait->acceptKey] ??= new SignalHoldIndex())->add($slot);
        if ($wait->operation->groupJoinAttemptId !== null) {
            $this->browserGroupWaits[$wait->operation->groupJoinAttemptId] = $requestId;
        }
        return true;
    }

    /**
     * @param string $requestId Frame's original request id
     * @param string $line Encoded frame, including its delimiter
     */
    public function writeGroupAttempt(string $requestId, string $line): void
    {
        $append = function () use ($requestId, $line): void {
            $wait = $this->groupWaits[$requestId] ?? null;
            if ($wait === null) {
                return;
            }
            if (!$this->isConnected() || !($wait->isCurrent)()) {
                $this->cancelGroupAttempt($requestId);
                return;
            }
            $this->writeBuffer .= $line;
        };
        if ($this->writeTurns === null) {
            $append();
        } else {
            $this->writeTurns->enqueue($append);
        }
    }

    /** @param GroupOperationResultDTO $result Outcome returned on this IPC */
    public function acceptGroupResult(GroupOperationResultDTO $result): void
    {
        $wait = $this->groupWaits[$result->requestId] ?? null;
        if ($wait === null || ($result->groupResult !== null && !$wait->operation->kind->acceptsGroupResult($result->groupResult))) {
            return;
        }
        $acceptedJoin = $wait->operation->kind === ConnectionsOrderKind::JoinGroup && $result->groupResult === ConnectionOrderResult::Applied;
        if ($acceptedJoin !== ($result->groupOperationId !== null)) {
            return;
        }
        $this->forgetGroupAttempt($result->requestId);
        if (($wait->isCurrent)()) {
            ($wait->complete)($result);
        } else {
            foreach ($wait->retire?->__invoke() ?? [] as $_) {
            }
        }
    }

    /** @param string $requestId Exact attempt owned by the initiating instance */
    public function cancelGroupAttempt(string $requestId): void
    {
        foreach ($this->retireGroupWait($requestId) ?? [] as $_) {
        }
    }

    /**
     * @param string $requestId Exact attempt leaving this IPC's wait set
     * @return ?WorkerGroupWait Original wait, if still present
     */
    private function forgetGroupAttempt(string $requestId): ?WorkerGroupWait
    {
        $wait = $this->groupWaits[$requestId] ?? null;
        if ($wait !== null) {
            $slot = $this->groupWaitSlots[$requestId];
            unset($this->groupWaits[$requestId], $this->groupWaitSlots[$requestId], $this->groupWaitRequests[$slot]);
            $index = $this->groupWaitsByConnection[$wait->acceptKey];
            $index->remove($slot);
            if ($index->isEmpty()) {
                unset($this->groupWaitsByConnection[$wait->acceptKey]);
            }
            $id = $wait->operation->groupJoinAttemptId;
            if ($id !== null && ($this->browserGroupWaits[$id] ?? null) === $requestId) {
                unset($this->browserGroupWaits[$id]);
            }
        }

        return $wait;
    }

    /**
     * @param string $acceptKey Changed or closed connection
     * @param ?int $throughGeneration Largest retired generation, or null to retire every affected generation
     * @param bool $withRepliesOnly Whether a lost RT copy retires only the family effects that hold replies
     */
    public function cancelConnectionGroupAttempts(string $acceptKey, ?int $throughGeneration = null, bool $withRepliesOnly = false): void
    {
        foreach (($this->groupWaitsByConnection[$acceptKey] ?? null)?->candidates() ?? [] as $slot) {
            $id = $this->groupWaitRequests[$slot];
            $wait = $this->groupWaits[$id];
            if ((!$withRepliesOnly || $wait->retire !== null)
                && ($throughGeneration === null || $wait->operation->membershipGeneration <= $throughGeneration)) {
                $this->cancelGroupAttempt((string)$id);
            }
        }
    }

    /**
     * @param string $acceptKey Connection covered by the original publication
     * @param int $throughGeneration Last generation retired by the publication
     * @param Closure(): bool $isCurrent Authority of the publication on this IPC
     * @return Generator<int, RtWork, int, void> Visits and retirements of the original waits
     */
    public function reconcileSnapshotGroupWaits(string $acceptKey, int $throughGeneration, Closure $isCurrent): Generator
    {
        foreach (($this->groupWaitsByConnection[$acceptKey] ?? null)?->candidates() ?? [] as $slot) {
            yield new RtWork();
            if (!$isCurrent()) {
                return;
            }
            $id = $this->groupWaitRequests[$slot] ?? null;
            $wait = $id === null ? null : ($this->groupWaits[$id] ?? null);
            if ($wait === null || $wait->operation->membershipGeneration > $throughGeneration) {
                continue;
            }
            yield new RtWork();
            if (!$isCurrent()) {
                return;
            }
            if (($this->groupWaits[$id] ?? null) === $wait) {
                yield from $this->retireGroupWait($id) ?? [];
            }
        }
    }

    /**
     * @param DaemonGroupAdmissionCanceledDTO $fact Exact unfinished admission that ended
     * @return ?Generator<int, RtWork, int, void> Physical release of replies, if any
     */
    public function cancelBrowserGroupAdmission(DaemonGroupAdmissionCanceledDTO $fact): ?Generator
    {
        $id = $this->browserGroupWaits[$fact->groupJoinAttemptId] ?? null;
        $wait = $id === null ? null : ($this->groupWaits[$id] ?? null);
        if ($wait?->acceptKey === $fact->acceptKey && $wait->operation->membershipGeneration === $fact->membershipGeneration) {
            return $this->retireGroupWait($id);
        }

        return null;
    }

    /**
     * @param string $id Original request id
     * @return ?Generator<int, RtWork, int, void> Remaining physical release after the wait loses authority
     */
    private function retireGroupWait(string $id): ?Generator
    {
        $release = $this->forgetGroupAttempt($id)?->retire?->__invoke();
        return $release instanceof Generator ? $release : null;
    }

    /** @param AgentInterface $agent The execution that has just stopped on this worker */
    public function cancelAgentGroupAdmissions(AgentInterface $agent): void
    {
        foreach ($this->groupWaits as $id => $wait) {
            if ($wait->agent === $agent && $wait->operation->groupJoinAttemptId !== null) {
                $this->cancelGroupAttempt((string)$id);
            }
        }
    }

    /** @return iterable<string> Connections still represented by this IPC's group waits */
    public function pendingGroupConnections(): iterable
    {
        foreach ($this->groupWaitsByConnection as $key => $_) {
            yield (string)$key;
        }
    }

    /** @return int Next protected-mode request number on this connection */
    public function nextProtectedModeRequestId(): int
    {
        return ++$this->protectedModeRequestSequence;
    }

    /**
     * @param WorkerProtectedModeRequestDTO $request Numbered request whose first byte is tracked
     * @throws InvalidFormatException When the request cannot be packed
     */
    public function sendProtectedModeRequest(WorkerProtectedModeRequestDTO $request): void
    {
        if (!$this->isConnected()) {
            return;
        }
        $line = $request->toJson();
        if ($line === WorkerDTO::JSON_ENCODING_FAILURE) {
            throw new InvalidFormatException('Protected-mode IPC request cannot be encoded');
        }
        $id = $request->requestId;
        $this->protectedModeRequestOffsets[$id] = null;
        $append = function () use ($id, $line): void {
            if (array_key_exists($id, $this->protectedModeRequestOffsets)) {
                $this->protectedModeRequestOffsets[$id] = $this->writePosition + strlen($this->writeBuffer);
                $this->writeBuffer .= $line . "\n";
            }
        };
        if ($this->writeTurns === null) {
            $append();
        } else {
            $this->writeTurns->enqueue($append);
        }
    }

    /**
     * @param int $requestId Original request on this connection
     * @return bool Whether any byte of the request entered the transport
     */
    public function retireProtectedModeRequest(int $requestId): bool
    {
        $offset = $this->protectedModeRequestOffsets[$requestId] ?? null;
        unset($this->protectedModeRequestOffsets[$requestId]);
        return $offset !== null && $offset < $this->writePosition;
    }

    /**
     * @param WorkerDTO|array<string, mixed> $data Message to encode for the daemon
     * @return string Complete IPC line, including its terminating LF
     */
    public static function encodeLine(WorkerDTO|array $data): string
    {
        return ($data instanceof WorkerDTO ? $data->toJson() : json_encode($data)) . "\n";
    }

    /** @param string $line Complete IPC line produced by {@see self::encodeLine()} */
    public function sendEncodedLine(string $line): void
    {
        if ($this->writeTurns === null) {
            $this->writeBuffer .= $line;
        } else {
            $this->writeTurns->enqueue($line);
        }
    }

    /**
     * @param ProtectedModeCircleSignalData $photo Captured before the ready hook queues its own signals
     * @param int $requestId Number assigned on this exact IPC before the RT turn
     * @return Closure(self): void Opens the photograph's position on the original connection
     * @throws InvalidArgumentException Never: the part capacity is positive
     */
    public function prepareCircle(ProtectedModeCircleSignalData $photo, int $requestId): Closure
    {
        $cursor = new WorkerCircleOutput($requestId, $photo);
        $this->windowRequestOffsets[$requestId] = null;
        if ($photo->freezeId !== null) {
            $this->circleEvidence = [$requestId, $photo->freezeId];
        }

        return function (self $client) use ($cursor): void {
            if ($client === $this && $this->isConnected() && array_key_exists($cursor->requestId, $this->windowRequestOffsets)) {
                $this->writeTurns ??= new SplQueue();
                $this->writeTurns->enqueue($cursor);
            }
        };
    }

    /**
     * @param string $freezeId Generation the enable has just confirmed
     * @return bool Whether this IPC has a queued or accepted contribution for that generation
     */
    public function hasCircleEvidence(string $freezeId): bool
    {
        return ($this->circleEvidence[1] ?? null) === $freezeId;
    }

    /** @return int Next request number in this connection's submission order */
    public function nextWindowRequestId(): int
    {
        return ++$this->windowRequestSequence;
    }

    /**
     * Tracks a request before any RT write turn can hold it.
     *
     * @param WorkerProtectedModeWindowRequestDTO $request Numbered window request to serialize
     * @return ?Closure(self): void Write turn on this IPC, absent when packing or admission failed
     * @throws InvalidFormatException Never: the request has a positive number and the local outcome has no refusal
     */
    public function prepareWindowRequest(WorkerProtectedModeWindowRequestDTO $request): ?Closure
    {
        $requestId = $request->requestId;
        try {
            $line = self::encodeLine($request);
        } catch (Throwable) {
            $line = null;
        }
        if (!$this->isConnected() || $line === null || $line === WorkerDTO::JSON_ENCODING_FAILURE . "\n") {
            self::reportWindowOutcome(new ProtectedModeWindowOutcomeDTO($requestId, DeliveryOutcome::NotDelivered));
            return null;
        }

        $this->windowRequestOffsets[$requestId] = null;
        return function (self $client) use ($requestId, $line): void {
            if ($client !== $this || !array_key_exists($requestId, $this->windowRequestOffsets)
                || $this->windowRequestOffsets[$requestId] !== null) {
                return;
            }

            $append = function () use ($requestId, $line): void {
                $this->windowRequestOffsets[$requestId] = $this->writePosition + strlen($this->writeBuffer);
                $this->writeBuffer .= $line;
            };
            if ($this->writeTurns === null) {
                $append();
            } else {
                $this->writeTurns->enqueue($append);
            }
        };
    }

    /**
     * @param ProtectedModeWindowOutcomeDTO $outcome Terminal outcome settled on this IPC
     */
    public static function reportWindowOutcome(ProtectedModeWindowOutcomeDTO $outcome): void
    {
        if ($outcome->outcome === DeliveryOutcome::Done) {
            Logger::debug($outcome->describe());
        } else {
            Logger::warning($outcome->describe());
        }
    }

    /** Visits one queued turn only after the socket has taken the preceding bytes. */
    private function advanceWriteTurn(): void
    {
        if ($this->writeTurns === null) {
            return;
        }
        $head = $this->writeTurns->bottom();
        if ($head instanceof WorkerCircleOutput) {
            $this->advanceCircle($head);
            return;
        }
        if ($head instanceof Closure) {
            $head();
        } else {
            $this->writeBuffer = $head;
        }
        $this->finishWriteTurn();
    }

    /** Releases the writer's head after its last frame is buffered or the turn is canceled. */
    private function finishWriteTurn(): void
    {
        $this->writeTurns->dequeue();
        if ($this->writeTurns->isEmpty()) {
            $this->writeTurns = null;
        }
    }

    /** @param WorkerCircleOutput $cursor Photograph in the current write turn */
    private function advanceCircle(WorkerCircleOutput $cursor): void
    {
        $id = $cursor->requestId;
        if (!array_key_exists($id, $this->windowRequestOffsets)) {
            $this->finishWriteTurn();
            return;
        }

        $discard = null;
        try {
            if ($cursor->deadlineAtMs <= TimeHelper::nowMs()) {
                $discard = DeliveryOutcome::Expired;
            } elseif (($part = $cursor->advance(new RtWorkBudget())) !== null) {
                $this->writeBuffer = self::encodeLine($part);
                $this->windowRequestOffsets[$id] ??= $this->writePosition;
                if ($part->last) {
                    $this->finishWriteTurn();
                }
            }
        } catch (Throwable) {
            $discard = DeliveryOutcome::NotDelivered;
        }
        if ($discard === null) {
            return;
        }
        if ($this->windowRequestOffsets[$id] === null) {
            $this->retireWindowRequest($id, $discard);
            try {
                self::reportWindowOutcome(new ProtectedModeWindowOutcomeDTO($id, $discard));
            } catch (InvalidFormatException $failure) {
                Logger::error($failure->getMessage());
            }
        }

        // A started request still belongs to the master, even if its tail can no longer run.
        $this->finishWriteTurn();
    }

    /**
     * @param int $id Settled request on this connection
     * @param DeliveryOutcome $outcome Terminal result of that exact request
     */
    private function retireWindowRequest(int $id, DeliveryOutcome $outcome): void
    {
        unset($this->windowRequestOffsets[$id]);
        if (($this->circleEvidence[0] ?? null) === $id && $outcome !== DeliveryOutcome::Done && $outcome !== DeliveryOutcome::Unknown) {
            $this->circleEvidence = null;
        }
    }

    /** Settles the requests that did not have a complete answer before EOF. */
    private function finishLostWindowRequests(): void
    {
        foreach ($this->windowRequestOffsets as $requestId => $offset) {
            try {
                $this->messageQueue[] = new ProtectedModeWindowOutcomeDTO(
                    $requestId,
                    $offset !== null && $offset < $this->writePosition ? DeliveryOutcome::Unknown : DeliveryOutcome::NotDelivered,
                );
            } catch (InvalidFormatException $failure) {
                Logger::error($failure->getMessage());
            }
        }
        $this->windowRequestOffsets = [];
        $this->circleEvidence = null;
        $this->writeTurns = null;
    }

    /**
     * Extract complete JSON messages from the read buffer and enqueue DTOs.
     *
     * @throws SocketException When read buffer or JSON depth exceeds limits
     * @throws InvalidFormatException When a frame does not decode, names no known type,
     *     or lacks a field its DTO needs
     */
    private function processReadBuffer(): void
    {
        while ($this->readBuffer !== '') {
            $message = $this->extractCompleteJsonMessage($this->readBuffer);
            if ($message === null) {
                // Incomplete message, wait for more data
                break;
            }

            $frame = WorkerDTO::factoryWorkerDTO($message);
            if ($frame instanceof ProtectedModeWindowOutcomeDTO) {
                $offset = $this->windowRequestOffsets[$frame->requestId] ?? null;
                if ($offset === null || $offset >= $this->writePosition) {
                    continue;
                }

                $this->retireWindowRequest($frame->requestId, $frame->outcome);
            }
            $this->messageQueue[] = $frame;
        }
    }

    /**
     * Check if connected.
     *
     * @return bool True if connected
     */
    public function isConnected(): bool
    {
        return $this->state === DaemonConnectionState::CONNECTED && $this->socket !== null;
    }

    /**
     * Check whether the daemon connection is gone for good.
     *
     * @return bool True once the connection reached its terminal LOST state
     */
    public function isConnectionLost(): bool
    {
        return $this->state === DaemonConnectionState::LOST;
    }

    /**
     * Release process signal ownership, close the connection and reset its buffers.
     * The empty event base remains reusable when a caller adopts another socket.
     */
    public function close(): void
    {
        foreach ($this->processSignalEvents as $event) {
            $event->del();
            $event->free();
        }
        $this->processSignalEvents = [];
        $this->pendingProcessSignals = [];
        $this->finishLostWindowRequests();
        foreach ($this->messageQueue as $message) {
            if ($message instanceof ProtectedModeWindowOutcomeDTO) {
                self::reportWindowOutcome($message);
            }
        }
        $this->protectedModeRequestOffsets = [];
        $this->retireGroupWaits();
        $this->writePosition = 0;
        $this->closeSocket();
        $this->state = DaemonConnectionState::IDLE;
        $this->readBuffer = '';
        $this->writeBuffer = '';
        $this->messageQueue = [];
    }

    /**
     * Mark socket for closing (abstract implementation).
     */
    public function markShouldClose(): void
    {
        $this->loseConnection();
    }

    /**
     * Move the connection to its terminal state and release the socket.
     *
     * Buffers are dropped because nothing will be sent or parsed further, while
     * the queue of already parsed messages survives for the caller to drain.
     */
    private function loseConnection(): void
    {
        $this->finishLostWindowRequests();
        $this->closeSocket();
        $this->state = DaemonConnectionState::LOST;
        $this->retireGroupWaits();
        $this->readBuffer = '';
        $this->writeBuffer = '';
    }

    /** Retires each attempt owned by this IPC direction. */
    private function retireGroupWaits(): void
    {
        foreach ($this->groupWaits as $wait) {
            foreach ($wait->retire?->__invoke() ?? [] as $_) {
            }
        }
        $this->groupWaits = [];
        $this->groupWaitsByConnection = [];
        $this->groupWaitSlots = [];
        $this->groupWaitRequests = [];
        $this->browserGroupWaits = [];
    }

    /**
     * Close the underlying socket if it is still open.
     */
    private function closeSocket(): void
    {
        if ($this->waitTimer !== null) {
            $this->waitTimer->free();
            $this->waitTimer = null;
        }
        if ($this->waitEvent !== null) {
            $this->waitEvent->free();
            $this->waitEvent = null;
        }
        if ($this->socket !== null) {
            socket_close($this->socket);
            $this->socket = null;
        }
    }
}
