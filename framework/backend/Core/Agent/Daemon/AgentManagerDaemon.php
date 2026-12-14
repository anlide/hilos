<?php

declare(strict_types=1);

namespace Hilos\Core\Agent\Daemon;

use Hilos\Cluster\Placement\PlacementRecovery;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Core\Daemon\SignalDispatcher;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Closure;
use Generator;

use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;
use Hilos\Runtime\Stream\RtSyncStreamOperation;
use Hilos\Runtime\Stream\RtSyncStreamSettle;
use Hilos\Constants\AgentConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AgentId;
use Hilos\Core\Agent\Exception\AgentDaemonCreationFailedException;
use Hilos\Core\Agent\Exception\AgentDaemonNotRegisteredException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Group\DTO\GroupLeaveAllSignalData;
use Hilos\Core\Page\DTO\PageAccessReassessConnectionsSignalData;
use Hilos\Core\Page\DTO\PageAccessReassessUserSignalData;
use Hilos\Core\Router\LocalAgentSignalSend;
use Hilos\Core\Router\SignalDelivery;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Source\Interest\SourceReaderMap;
use Hilos\Core\Source\Interest\SourceReaderUnion;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Daemon\AgentLossSink;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\RtCopyConfirmation;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Sync\DTO\DbReHydrateSignalData;
use Hilos\Database\DTO\ReHydrateVerdict;
use Hilos\Database\ReHydrateBarrierSink;
use Hilos\Database\ReHydrateRound;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\ProtectedMode\ProtectedModeAgentStopSink;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStartedDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStartFailedDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStoppedDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncClearedMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncCreatedMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncDeletedMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbReHydratedDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncUpdatedMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerGroupLeaveAllDTO;
use Hilos\Socket\Worker\DTO\WorkerPageAccessReassessConnectionsMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerPageAccessReassessMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSourceRegisteredDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSourceReleasedDTO;
use Hilos\Socket\Worker\DTO\WorkerSourceInterestDTO;
use Hilos\TruthSource\RtNodeSourceMap;
use Hilos\TruthSource\RtReplicaOriginMap;
use Hilos\Utils\Logger;
use Throwable;
use WeakReference;

/**
 * AgentManagerDaemon - Base class for managing agent daemons in daemon process.
 *
 * Manages lifecycle of agent daemons running in daemon process.
 * Provides unified interface for agent daemon creation, storage and retrieval.
 * Uses workerId mapping instead of WorkerClient objects (workerId: negative = monopolistic, positive = regular).
 * Child classes must implement createAgentDaemon() factory method.
 */
abstract class AgentManagerDaemon implements ReHydrateBarrierSink
{
    /** Problem line of a round abandoned because a newer announcement opened one over it; takes its number. */
    private const string REHYDRATE_SUPERSEDED_PROBLEM = 'round #%d: superseded by a newer re-hydrate announcement';

    /** @var array<string, AgentDaemonInterface> Active agent daemons indexed by agent ID */
    protected array $agentDaemons = [];

    /** @var array<string, int> Mapping agentId => workerId (negative = monopolistic, positive = regular) */
    protected array $agentToWorker = [];

    /** @var array<string, true> Ids of agents that reported agent_started, so their onStart has completed */
    private array $startedAgentIds = [];

    /** @var ?WeakReference<SignalDispatcher> Master whose worker IPC feeds this roster */
    private ?WeakReference $signalDispatcher = null;

    /** Membership and started-status revision for the master's process roster. */
    private int $rosterRevision = 0;

    /**
     * @var ?ReHydrateRound Barrier of the re-hydrate announcement in flight, null when none is.
     *
     * It lives here rather than in {@see DaemonManager} because this object is the one the
     * daemon loop and every inbound {@see WorkerClient} already share: the announcement arrives
     * on one worker's link, the answers arrive on all of them, and the verdict is addressed to
     * an agent - which is this class's subject.
     */
    private ?ReHydrateRound $reHydrateRound = null;

    /** @var ?Closure(): void Private master-loop cue, independent of readiness and worker capacity */
    private ?Closure $reHydrateWake = null;

    /** Exact round whose captured participant roster and announcements are still being dispatched. */
    private ?int $reHydrateDispatchingRound = null;

    /** @var array<string, true> Answers and departures that a later preparation visit must not undo */
    private array $reHydrateFinishedParticipants = [];

    /** @var ?string Agent that announced the swap on this node; null when another node announced it */
    private ?string $reHydrateInitiator = null;

    /** @var ?string Node that announced the swap to this one; null when this node announced it itself */
    private ?string $reHydrateReplyToNodeId = null;

    /** @var ?int Round number of the node that announced the swap to this one; null when this node did */
    private ?int $reHydrateReplyToRound = null;

    /**
     * @var int Number the next round opened here will answer under.
     *
     * Monotonic within this process and starting at 1, which leaves 0 meaning "no round at all"
     * - the reading a frame that carries no number falls back to. Nothing wider is needed: an
     * answer travels back over the very link it was announced on, and no link outlives the
     * process that holds it, so a number from a previous master cannot arrive here (HIL-694).
     */
    private int $reHydrateNextRound = 1;

    /**
     * @var ?RtNodeSourceMap What RT collections this node owns, built lazily on first use.
     *
     * Here for the same reason the barrier above is: the reports arrive on the workers' links
     * and the answer is read by the daemon loop, and this object is what those two share. It is
     * keyed by agent because that is what a report names - which is also this class's subject.
     */
    private ?RtNodeSourceMap $rtNodeSourceMap = null;

    /**
     * @var ?RtReplicaOriginMap Which node each replica this one holds came from, built lazily.
     *
     * Beside the map above and separate from it because the two are filled from opposite ends:
     * that one from what this node's own workers report, this one from what the peer transport
     * delivers. Here rather than in the daemon for the reason that one is - it is the shared
     * answer between the frames arriving on one loop pass and the link closing on another.
     */
    private ?RtReplicaOriginMap $rtReplicaOriginMap = null;

    /**
     * @var ?RtCopyConfirmation Whether this node's copy of each collection it reads may be handed to
     *      a worker yet, built lazily. Here beside the origin map for the reason that one is: the
     *      worker links ask it as a worker takes a collection up, the daemon answers it as the mesh
     *      answers this node's announcements.
     */
    private ?RtCopyConfirmation $rtCopyConfirmation = null;

    /**
     * @var ?SourceReaderMap What RT collections the workers of this node read, built lazily.
     *
     * The reading half of the map above, kept apart from it because the two answer different
     * questions about different things: that one is keyed by agent and says what this NODE
     * owns, this one is keyed by worker and says where a frame is worth writing.
     */
    private ?SourceReaderMap $workerReaderMap = null;
    /** @var array<int, WeakReference<WorkerClient>> Exact links holding the current worker reports */
    private array $readerWorkerLinks = [];

    /**
     * @var ?array{rt: list<string>, db: list<string>} What this node reads that the mesh has not been told yet.
     *
     * What the map above adds up to, kept beside it so the loop can ask in one property read
     * whether there is anything to announce. The union moves far more rarely than the map does -
     * a page subscribing on a second worker changes who reads a collection, not whether this node
     * does - so this stays null through nearly every report, and the master pays a null check per
     * pass instead of walking the map ({@see consumeChangedReaderInterest()}).
     */
    private ?array $changedReaderInterest = null;

    /** @var ?WeakReference<SourceReaderMap> Exact source of the complete pending pair */
    private ?WeakReference $changedReaderInterestMap = null;

    /** @var ?Closure(Closure(SignalDispatch): Generator<int, void>, bool): void Exact master's guarded source FIFO, absent for consuming callers */
    private ?Closure $readerInterestDelivery = null;

    /**
     * @var ?ProtectedModeAgentStopSink Who to tell that an agent stopped, or null when nobody asked.
     *
     * Registered by {@see DaemonManager} at start and left null everywhere else, exactly like the
     * relays the cluster context holds: an agent stop is this class's own event, and one watcher of
     * the freeze wants to hear it the moment it happens rather than at the next look at the roster.
     */
    private ?ProtectedModeAgentStopSink $agentStopSink = null;

    /**
     * @var ?AgentLossSink Who to tell that a worker died hosting agents, or null when nobody asked.
     *
     * Registered by {@see DaemonManager} at start, like the stop sink above. Separate from it on
     * purpose: that one is told about agents this node stopped, one at a time and for a reason,
     * while this one is told about agents nobody stopped at all. A project reading the first for
     * the second would count an ordinary idle stop as a lost process.
     */
    private ?AgentLossSink $agentLossSink = null;

    /**
     * @var ?AgentStartSink Who is told how an agent's start on this node ended, null until one registers.
     *
     * Its own seam beside the stop sink rather than a second meaning inside it: the stop sink is the
     * freeze watchdog's alone, while this one lets the master release frames it holds for an agent
     * that was coming up (HIL-629) and lets them go unanswered when a stop ends that wait (HIL-1041).
     */
    private ?AgentStartSink $agentStartSink = null;

    /** Local worker queue owner, notified only when a linked roster entry frees a seat. */
    private ?Closure $workerCapacityWake = null;

    /**
     * @var array<int, true> Writes the workers of this node streamed, handed to the dispatch and not settled yet, by
     *      hand-over number, oldest first. Framework-first: process-local bookkeeping of RT replication, as the answers
     *      it is kept beside are ({@see RtSyncStreamSettle}); nothing else reads it and nothing replicates it.
     */
    private array $unsettledStreamedWrites = [];

    /**
     * Hand-over number of the last write a worker of this node streamed. Framework-first: the same process-local
     * bookkeeping as {@see self::$unsettledStreamedWrites}, which it numbers.
     */
    private int $streamedWrites = 0;

    /**
     * @var list<array{int, Closure(?SignalDispatch): void}> Work held behind the writes streamed before it, oldest first: the last
     *      one's number, the work. Framework-first: the same process-local bookkeeping as the writes it waits for.
     */
    private array $behindStreamedWrites = [];

    /**
     * @var array<string, int> Releases of RT sources held behind the writes streamed before them, by agent: the
     *      number of the agent's last release read. A claim the agent reports anew drops it. Framework-first: the
     *      same process-local bookkeeping as the writes it waits for.
     */
    private array $releasesBehindStreamedWrites = [];

    /**
     * Number of the last release of RT sources read from a worker of this node. Framework-first: the same
     * process-local bookkeeping as {@see self::$releasesBehindStreamedWrites}, which it numbers.
     */
    private int $rtSourceReleases = 0;

    /**
     * Create agent daemon instance (factory method)
     *
     * Must be implemented in child classes to create specific agent daemon types.
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index (optional)
     * @return AgentDaemonInterface Agent daemon instance
     * @throws AgentDaemonCreationFailedException If agent daemon cannot be created
     * @throws HilosException Whatever the project's factory raises, a missing agent index among it
     */
    abstract protected function createAgentDaemon(string $agentType, ?string $agentIndex): AgentDaemonInterface;

    /**
     * @param ?string $agentType Agent type (null for non-agent sources like DB sync)
     * @param ?string $agentIndex Agent index (optional)
     * @return ?string Agent ID (format: "type" or "type:index") or null if agentType is null
     */
    public function buildAgentId(?string $agentType, ?string $agentIndex): ?string
    {
        if ($agentType === null) {
            return null;
        }
        return $agentIndex !== null ? $agentType . AgentConstants::ID_SEPARATOR . $agentIndex : $agentType;
    }

    /**
     * Registers who is told that an agent on this node stopped.
     *
     * One sink and not a list, mirroring the relays the cluster context registers: the fact has
     * exactly one watcher in the framework, and a registry for it would be machinery in front of
     * a single call.
     *
     * @param ProtectedModeAgentStopSink $sink Who to tell when an agent stops
     */
    public function registerAgentStopSink(ProtectedModeAgentStopSink $sink): void
    {
        $this->agentStopSink = $sink;
    }

    /**
     * Registers who is told how an agent's start on this node ended.
     *
     * One sink and not a list, for the same reason as the stop sink above.
     *
     * @param AgentStartSink $sink Who to tell when an agent's start is reported, or a stop ends the wait
     */
    public function registerAgentStartSink(AgentStartSink $sink): void
    {
        $this->agentStartSink = $sink;
    }

    /**
     * Registers who is told that a worker died hosting agents.
     *
     * One sink and not a list, for the same reason as the stop sink above.
     *
     * @param AgentLossSink $sink Who to tell when agents go down with their worker
     */
    public function registerAgentLossSink(AgentLossSink $sink): void
    {
        $this->agentLossSink = $sink;
    }

    /**
     * @param int $workerIndex Worker index
     * @param bool $isMonopolistic True if worker is monopolistic
     * @return int Worker ID (negative = monopolistic, positive = regular)
     */
    public function calculateWorkerId(int $workerIndex, bool $isMonopolistic): int
    {
        return $isMonopolistic ? -$workerIndex : $workerIndex;
    }

    /**
     * Derives worker placement from a workerId.
     *
     * @param int $workerId Worker ID (negative = monopolistic, positive = regular)
     * @return WorkerInfo Worker index and monopolistic flag
     */
    public function extractWorkerInfo(int $workerId): WorkerInfo
    {
        return new WorkerInfo(abs($workerId), $workerId < 0);
    }

    /**
     * @param string $agentId Agent ID
     * @param AgentDaemonInterface $agentDaemon Agent daemon instance
     * @param int $workerIndex Worker index
     * @param bool $isMonopolistic True if worker is monopolistic
     */
    public function addAgent(string $agentId, AgentDaemonInterface $agentDaemon, int $workerIndex, bool $isMonopolistic): void
    {
        $this->agentDaemons[$agentId] = $agentDaemon;
        $this->agentToWorker[$agentId] = $this->calculateWorkerId($workerIndex, $isMonopolistic);
        $this->rosterRevision++;
        Hilos::$cluster?->protectedModeEntryGate()?->noteRosterChanged();
    }

    /**
     * @param ?Closure(): void $wake Local worker queue owner, null on detach
     */
    public function setWorkerCapacityWake(?Closure $wake): void
    {
        $this->workerCapacityWake = $wake;
    }

    /**
     * @param string $agentId Agent ID
     */
    public function removeAgent(string $agentId): void
    {
        $removed = isset($this->agentDaemons[$agentId]);
        $releasedSeat = $removed && ($this->agentToWorker[$agentId] ?? 0) !== 0;
        if ($removed) {
            $this->rosterRevision++;
        }
        unset($this->agentDaemons[$agentId]);
        unset($this->agentToWorker[$agentId]);
        unset($this->startedAgentIds[$agentId]);
        if ($removed) {
            Hilos::$cluster?->protectedModeEntryGate()?->noteRosterChanged();
        }
        if ($releasedSeat) {
            ($this->workerCapacityWake)?->__invoke();
        }
    }

    /**
     * @param string $agentId Agent ID
     * @return ?AgentDaemonInterface Agent daemon instance or null if not found
     */
    public function getAgent(string $agentId): ?AgentDaemonInterface
    {
        return $this->agentDaemons[$agentId] ?? null;
    }

    /**
     * @param string $agentId Agent ID
     * @return ?int Worker ID (negative = monopolistic, positive = regular) or null if not found
     */
    public function getAgentWorkerId(string $agentId): ?int
    {
        return $this->agentToWorker[$agentId] ?? null;
    }

    /**
     * Returns worker placement for an agent, or null when the agent is not mapped to a worker.
     *
     * @param string $agentId Agent ID
     * @return ?WorkerInfo Worker index and monopolistic flag, or null if not found
     */
    public function getAgentWorkerInfo(string $agentId): ?WorkerInfo
    {
        $workerId = $this->getAgentWorkerId($agentId);
        if ($workerId === null) {
            return null;
        }

        return $this->extractWorkerInfo($workerId);
    }

    /**
     * @param string $agentId Agent ID
     * @return bool True if agent exists
     */
    public function hasAgent(string $agentId): bool
    {
        return isset($this->agentDaemons[$agentId]);
    }

    /**
     * @param string $agentId Agent ID
     * @return bool True once the agent reported agent_started, so its onStart has completed
     */
    public function isAgentStarted(string $agentId): bool
    {
        return isset($this->startedAgentIds[$agentId]);
    }

    /**
     * @return array<string, AgentDaemonInterface> All agent daemons indexed by agent ID
     */
    public function getAgents(): array
    {
        return $this->agentDaemons;
    }

    /**
     * @return int Number of active agent daemons
     */
    public function getAgentCount(): int
    {
        return count($this->agentDaemons);
    }

    /** @return int Revision of membership and started status */
    public function rosterRevision(): int
    {
        return $this->rosterRevision;
    }

    /**
     * @param int $workerIndex Worker index
     * @param bool $isMonopolistic True if worker is monopolistic
     * @return int Number of agents on worker
     */
    public function getAgentCountOnWorker(int $workerIndex, bool $isMonopolistic): int
    {
        $targetWorkerId = $this->calculateWorkerId($workerIndex, $isMonopolistic);
        $count = 0;

        foreach ($this->agentToWorker as $agentId => $workerId) {
            if ($workerId === $targetWorkerId) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Builds a throwaway agent daemon without registering it, to read its type-level
     * contract (e.g. required capabilities) before deciding where to place it.
     *
     * Distinct from {@see createAndAddAgent()}, which registers the daemon and links it to a
     * worker; this one has no side effects on the manager's state.
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index (optional)
     * @return AgentDaemonInterface Transient agent daemon instance
     * @throws AgentDaemonCreationFailedException If agent daemon cannot be created
     * @throws HilosException Whatever the project's factory raises, a missing agent index among it
     */
    public function instantiateAgentDaemon(string $agentType, ?string $agentIndex): AgentDaemonInterface
    {
        return $this->createAgentDaemon($agentType, $agentIndex);
    }

    /**
     * Returns the agent daemon already registered for this id, or creates and registers a new one.
     *
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index (optional)
     * @param int $workerIndex Worker index
     * @param bool $isMonopolistic True if worker is monopolistic
     * @return AgentDaemonInterface Created or existing agent daemon instance
     * @throws AgentDaemonCreationFailedException If agent daemon cannot be created
     * @throws HilosException Whatever the project's factory raises, a missing agent index among it
     */
    public function createAndAddAgent(string $agentType, ?string $agentIndex, int $workerIndex, bool $isMonopolistic): AgentDaemonInterface
    {
        $agentId = $this->buildAgentId($agentType, $agentIndex);

        // Check if agent already exists
        if ($this->hasAgent($agentId)) {
            return $this->getAgent($agentId);
        }

        // Create agent daemon
        $agentDaemon = $this->createAgentDaemon($agentType, $agentIndex);
        $this->addAgent($agentId, $agentDaemon, $workerIndex, $isMonopolistic);

        return $agentDaemon;
    }

    /**
     * Runs the daemon-side onStart hook for an already-registered agent, records it as started, and logs it.
     *
     * @param WorkerAgentStartedDTO $dto DTO with agent started data
     * @param ?Closure(): bool $allowsStart Report sanction to check around the daemon's start hook
     * @throws AgentDaemonNotRegisteredException When the roster does not name the agent reported
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    public function handleAgentStarted(WorkerAgentStartedDTO $dto, ?Closure $allowsStart = null): void
    {
        $agentId = $dto->agentId;

        // Two ways the roster can be missing an agent a worker just started, and this says only
        // that it is: a registration bug, or a stop that crossed the start report on the wire -
        // a freeze deregisters here while the report is already travelling. Which of the two it
        // was, and what to do about it, belongs to the caller that holds the link
        // ({@see WorkerClient::handleAgentStartedMessage()}); raising it any further than that
        // would cost the whole worker for one stale line.
        $agent = $this->getAgent($agentId) ?? throw new AgentDaemonNotRegisteredException($agentId);
        if ($allowsStart !== null && !$allowsStart()) {
            return;
        }
        $agent->onStart();
        if ($allowsStart !== null && ($this->getAgent($agentId) !== $agent || !$allowsStart())) {
            return;
        }
        $wasStarted = isset($this->startedAgentIds[$agentId]);
        $this->startedAgentIds[$agentId] = true;
        $this->rosterRevision++;
        if (!$wasStarted) {
            Hilos::$cluster?->protectedModeEntryGate()?->noteRosterChanged();
        }
        $workerIndex = $this->getAgentWorkerInfo($agentId)?->workerIndex ?? 'unknown';

        Logger::info("Agent '{$agentId}' started on worker #{$workerIndex}");

        // Told after the mark, the same order the stop sink is told in, so frames the master held
        // for this agent find it started when they are let go (HIL-629).
        $this->agentStartSink?->onAgentStarted($agentId);
    }

    /**
     * Forgets an agent whose start the worker reports as not finished, and says so to the start sink.
     *
     * The record goes because it was written before the worker did anything
     * ({@see WorkerServer::startAgent()}) and, left standing, would call the agent linked and
     * coming up for good: nothing would ever start it again, and every frame addressed to it would
     * wait for a report that already came. Without it the next frame starts the agent from
     * scratch, the way an agent stopped for idleness is started again (HIL-629).
     *
     * @param WorkerAgentStartFailedDTO $dto DTO naming the agent whose start did not finish, and why
     * @param ?PlacementRecovery $recovery Replay obligation captured before removing the failed assignment
     * @throws InvalidArgumentException When the start sink cannot name an answer it owes a held frame
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    public function handleAgentStartFailed(WorkerAgentStartFailedDTO $dto, ?PlacementRecovery $recovery = null): void
    {
        Logger::warning("Agent '{$dto->agentId}' did not start: {$dto->reason}");

        $this->reportAgentStartFailed($dto->agentId, $dto->reason, recovery: $recovery);
    }

    /**
     * Forgets an agent whose start on this node ended without it, and tells the start sink.
     *
     * The worker's report of a failed start comes here, and so does the master's own verdict on an
     * agent that waited for a monopolistic worker and got none (HIL-998): both are a start that
     * will not finish, and the frames held for it are owed the same answer at once rather than at
     * the hold's deadline.
     *
     * @param string $agentId Id of the agent whose start failed, in the `type` or `type:index` form
     * @param string $reason Why the start did not finish
     * @param ?AgentStartSink $immediateStartSink Synchronous reports for this call only; deferred reports use the registered sink
     * @param ?PlacementRecovery $recovery Live replay obligation that can outlast the failure
     * @throws InvalidArgumentException When the start sink cannot name an answer it owes a held frame
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    public function reportAgentStartFailed(
        string $agentId,
        string $reason,
        ?AgentStartSink $immediateStartSink = null,
        ?PlacementRecovery $recovery = null,
    ): void {
        $this->removeAgent($agentId);

        ($immediateStartSink ?? $this->agentStartSink)?->onAgentStartFailed($agentId, $reason, $recovery);
    }

    /**
     * Tells the start sink that a removed agent no longer satisfies a startup wait.
     *
     * The caller has already taken the agent off the roster: this method does not. A stop is not
     * a failed start - startup-held frames are let go (HIL-1041); test node-report waits are refused.
     *
     * @param string $agentId Id of the agent that stopped, in the `type` or `type:index` form
     * @param ?AgentStartSink $immediateStartSink Synchronous reports for this call only; deferred reports use the registered sink
     * @throws InvalidFormatException When a pending page recovery address is malformed
     * @throws EventLoopException When a live node-report deadline cannot be armed or canceled
     */
    public function reportAgentStopped(string $agentId, ?AgentStartSink $immediateStartSink = null): void
    {
        ($immediateStartSink ?? $this->agentStartSink)?->onAgentStopped($agentId);
    }

    /**
     * Handle agent_stopped signal from worker
     *
     * Removes agent daemon and calls onStop(). The cluster's placement hears of the stop only behind
     * the writes the workers streamed before the report, once the dispatch has handed them to the
     * peers and every peer answered them before the placement acts ({@see self::afterStreamedWrites()}):
     * the report is read as soon as those writes are queued here ({@see WorkerClient::waitsForRtSyncStream()}),
     * ahead of their delivery. A worker that dies without the report is answered the same way
     * ({@see self::forgetAgentsOfWorker()}).
     *
     * @param WorkerAgentStoppedDTO $dto DTO with agent stopped data
     * @throws InvalidFormatException When the start sink cannot resolve a pending page recovery
     * @throws EventLoopException When a live node-report deadline cannot be armed or canceled
     */
    public function handleAgentStopped(WorkerAgentStoppedDTO $dto): void
    {
        if (!$this->hasAgent($dto->agentId)) {
            return;
        }

        $workerIndex = $this->getAgentWorkerInfo($dto->agentId)?->workerIndex ?? 'unknown';
        $this->getAgent($dto->agentId)?->onStop();
        $this->clearPlacementWorkerProof($dto->agentId);
        $this->removeAgent($dto->agentId);
        $this->notePlacementAgentStopped($dto->agentId);

        // Told after the removal, so a sink that looks at the roster finds it already gone. The
        // one sink there is watches a freeze whose initiator may legally start again, which is
        // why this fact has to travel as an event and not as something re-read later (HIL-482).
        $this->agentStopSink?->onAgentStopped($dto->agentId);

        Logger::info("Agent '{$dto->agentId}' stopped on worker #{$workerIndex}");
        $this->reportAgentStopped($dto->agentId);
    }

    /**
     * @internal
     * @param SignalDispatcher $dispatcher Owner of this master's worker ingress
     * @param SignalRouter $router Exact router selected by the receiving master
     */
    public function bindSignalDispatcher(SignalDispatcher $dispatcher, SignalRouter $router): void
    {
        $this->signalDispatcher = WeakReference::create($dispatcher);
        $dispatcher->assignSignalRouter($router);
    }

    /**
     * Handle worker signal message (agent_message wire type)
     *
     * Receives signal from worker and queues it in daemon's SignalRouter.
     * DaemonManager will process the signal and decide what to do with it
     * (routing to other agents, WebSocket delivery to clients, etc.).
     *
     * @param WorkerAgentMessageDTO $dto DTO containing signal from worker
     * @param ?WorkerClient $worker Actual ingress IPC, absent for in-process callers
     * @throws InvalidArgumentException When the worker's signal carries an empty name
     */
    public function handleAgentMessage(WorkerAgentMessageDTO $dto, ?WorkerClient $worker = null): void
    {
        $send = $dto->sendId === null ? null : new LocalAgentSignalSend($dto->sendId, $dto->reportDone, $worker);
        $router = Hilos::$sr;
        if ($send !== null && $worker !== null && $dto->signal->isAgentSend() && SignalDelivery::confirms($dto->signal)) {
            $this->signalDispatcher?->get()?->recordQueuedWorkerSend($router, $send);
        }
        $router->queueWorkerSignal($dto->signal, $send);
        if ($worker !== null) {
            $this->signalDispatcher?->get()?->observeWorkerPageMirrorReply($dto, $worker);
        }
    }

    /**
     * Handle DB sync created message from worker (worker-level broadcast to daemon + all workers).
     *
     * @param WorkerDbSyncCreatedMessageDTO $dto DTO with sync created data
     * @throws InvalidArgumentException When the signal name or the queued signal is malformed
     */
    public function handleWorkerDbSyncCreated(WorkerDbSyncCreatedMessageDTO $dto): void
    {
        Hilos::$sr->queueSignal(
            signalSource: new SignalSource(SignalSource::DB),
            signalType: new SignalType(SignalTypeConstants::DB_SYNC_CREATED),
            signalName: new SignalName(SignalConstants::DB_SYNC_CREATED),
            signalData: $dto->signalData,
        );
    }

    /**
     * Handle the access re-decision announcement from a worker (HIL-644).
     *
     * It queues; it must not act. The database sync of the flag that was just written travels
     * this same queue and was queued ahead of the announcement, so both leave the writing
     * worker in that order, are drained here in that order, and are written to each worker
     * link in that order. A frame acted on at receipt would overtake the sync, and a worker
     * would then re-decide the verdict against a flag it has not seen change.
     *
     * @param WorkerPageAccessReassessMessageDTO $dto DTO naming the user whose rights changed
     * @throws InvalidArgumentException When the signal name or the queued signal is malformed
     */
    public function handleWorkerPageAccessReassess(WorkerPageAccessReassessMessageDTO $dto): void
    {
        Hilos::$sr->queueSignal(
            signalSource: new SignalSource(SignalSource::WORKER),
            signalType: new SignalType(SignalTypeConstants::PAGE_ACCESS_REASSESS_USER),
            signalName: new SignalName(SignalConstants::PAGE_ACCESS_REASSESS_USER),
            signalData: new PageAccessReassessUserSignalData($dto->userId),
        );
    }

    /**
     * Handle the by-connection re-decision announcement from a worker (HIL-652).
     *
     * It queues for the same reason its twin does, and here the reason is load-bearing rather
     * than precautionary: the runtime write that un-pointed these connections travels this same
     * queue and was queued ahead of the announcement. Acted on at receipt, the frame would
     * overtake that write, and a worker would re-judge the page while the connection still
     * answers to the person who just signed out - answering "allow" and re-sending the very
     * page the sign-out was meant to take away.
     *
     * @param WorkerPageAccessReassessConnectionsMessageDTO $dto DTO naming the connections that lost their person
     * @throws InvalidArgumentException When the signal name or the queued signal is malformed
     */
    public function handleWorkerPageAccessReassessConnections(
        WorkerPageAccessReassessConnectionsMessageDTO $dto,
    ): void {
        Hilos::$sr->queueSignal(
            signalSource: new SignalSource(SignalSource::WORKER),
            signalType: new SignalType(SignalTypeConstants::PAGE_ACCESS_REASSESS_CONNECTIONS),
            signalName: new SignalName(SignalConstants::PAGE_ACCESS_REASSESS_CONNECTIONS),
            signalData: new PageAccessReassessConnectionsSignalData($dto->acceptKeys),
        );
    }

    /**
     * Queues the fan-out of a group leave-all a worker announced (HIL-1284).
     *
     * Only the fan-out queues: the leave itself was applied to this master's registry at receipt
     * ({@see WorkerClient}). The queued signal names the sender, so the master hands the frame to
     * every OTHER worker of the node - the sender cleared its own mirror before sending and may
     * have joined again since, and the frame written back to it would erase that join.
     *
     * @param WorkerGroupLeaveAllDTO $dto Connections leaving every group
     * @param int $senderWorkerIndex Index of the worker that sent the frame
     * @throws InvalidArgumentException When the signal name or the queued signal is malformed
     */
    public function handleWorkerGroupLeaveAll(WorkerGroupLeaveAllDTO $dto, int $senderWorkerIndex): void
    {
        Hilos::$sr->queueSignal(
            signalSource: new SignalSource(SignalSource::WORKER),
            signalType: new SignalType(SignalTypeConstants::GROUP_LEAVE_ALL),
            signalName: new SignalName(SignalTypeConstants::GROUP_LEAVE_ALL),
            signalData: new GroupLeaveAllSignalData(
                $dto->data->acceptKeys,
                exceptWorkerIndex: $senderWorkerIndex,
                throughMembershipGeneration: $dto->data->throughMembershipGeneration,
            ),
        );
    }

    /**
     * Handle DB sync updated message from worker (worker-level broadcast).
     *
     * @param WorkerDbSyncUpdatedMessageDTO $dto DTO with sync updated data
     * @throws InvalidArgumentException When the signal name or the queued signal is malformed
     */
    public function handleWorkerDbSyncUpdated(WorkerDbSyncUpdatedMessageDTO $dto): void
    {
        Hilos::$sr->queueSignal(
            signalSource: new SignalSource(SignalSource::DB),
            signalType: new SignalType(SignalTypeConstants::DB_SYNC_UPDATED),
            signalName: new SignalName(SignalConstants::DB_SYNC_UPDATED),
            signalData: $dto->signalData,
        );
    }

    /**
     * Handle DB sync deleted message from worker (worker-level broadcast).
     *
     * @param WorkerDbSyncDeletedMessageDTO $dto DTO with sync deleted data
     * @throws InvalidArgumentException When the signal name or the queued signal is malformed
     */
    public function handleWorkerDbSyncDeleted(WorkerDbSyncDeletedMessageDTO $dto): void
    {
        Hilos::$sr->queueSignal(
            signalSource: new SignalSource(SignalSource::DB),
            signalType: new SignalType(SignalTypeConstants::DB_SYNC_DELETED),
            signalName: new SignalName(SignalConstants::DB_SYNC_DELETED),
            signalData: $dto->signalData,
        );
    }

    /**
     * Handle DB sync cleared message from worker (worker-level broadcast).
     *
     * @param WorkerDbSyncClearedMessageDTO $dto DTO with cleared collection data
     * @throws InvalidArgumentException When the signal name or the queued signal is malformed
     */
    public function handleWorkerDbSyncCleared(WorkerDbSyncClearedMessageDTO $dto): void
    {
        Hilos::$sr->queueSignal(
            signalSource: new SignalSource(SignalSource::DB),
            signalType: new SignalType(SignalTypeConstants::DB_SYNC_CLEARED),
            signalName: new SignalName(SignalConstants::DB_SYNC_CLEARED),
            signalData: $dto->signalData,
        );
    }

    /**
     * Handle the whole-database re-hydrate announcement from a worker (HIL-479).
     *
     * Queues the fact into the daemon's own router, from where the ordinary sync dispatch
     * applies it to the daemon and sends it on to every worker. The signal is sourced from the
     * database rather than from the announcing agent: by the time it is re-queued here, the
     * event belongs to the node, not to whoever noticed the swap first. The announcing agent is
     * still named in the payload, because it is the one waiting for the verdict (HIL-436).
     *
     * @param ?string $agentId Agent that awaits the barrier's verdict, null when nobody does
     * @throws InvalidArgumentException When the signal name or the queued signal is malformed
     */
    public function handleWorkerDbReHydrate(?string $agentId): void
    {
        Hilos::$sr->queueSignal(
            signalSource: new SignalSource(SignalSource::DB),
            signalType: new SignalType(SignalTypeConstants::DB_REHYDRATE),
            signalName: new SignalName(SignalConstants::DB_REHYDRATE),
            signalData: new DbReHydrateSignalData($agentId),
        );
    }

    /**
     * Opens the re-hydrate barrier over the roster the daemon fanned the announcement out to.
     *
     * An announcement arriving while a round is still open replaces it: the older round is about
     * a database that has since been replaced again, so its answers no longer say anything about
     * what is on disk now. The number the new round gets is what keeps those two apart afterwards
     * - the roster of both is spelled with the same labels, so an answer left over from the
     * abandoned round would otherwise be credited here (HIL-694).
     *
     * @param ?string $agentId Agent that announced the swap here, null when another node announced it
     * @param ?string $replyToNodeId Node that announced the swap to this one, null when this node did
     * @param ?int $replyToRound Round number that node opened its own round under, null when this node did
     * @param list<string> $participants Participant labels, from {@see ReHydrateRound}'s factories
     * @param float $deadline Original absolute monotonic seconds on the process's hrtime scale
     * @return int Number the round just opened answers under
     */
    public function openReHydrateRound(
        ?string $agentId,
        ?string $replyToNodeId,
        ?int $replyToRound,
        array $participants,
        float $deadline,
    ): int {
        $number = $this->reHydrateNextRound++;

        $round = new ReHydrateRound();
        $round->start($number, $participants, $deadline);

        $this->reHydrateRound = $round;
        $this->reHydrateInitiator = $agentId;
        $this->reHydrateReplyToNodeId = $replyToNodeId;
        $this->reHydrateReplyToRound = $replyToRound;
        $this->reHydrateDispatchingRound = null;
        $this->reHydrateFinishedParticipants = [];
        $this->reHydrateWake?->__invoke();

        return $number;
    }

    /**
     * Opens before any announcement, without exposing a partly populated roster to polling.
     *
     * @param ?string $agentId Local initiator
     * @param ?string $replyToNodeId Remote initiator node
     * @param ?int $replyToRound Remote round, absent for local initiation
     * @param float $deadline Original absolute monotonic deadline
     * @return int Exact round owned by this finite dispatch
     */
    public function beginReHydrateDispatch(?string $agentId, ?string $replyToNodeId, ?int $replyToRound, float $deadline): int
    {
        $number = $this->openReHydrateRound($agentId, $replyToNodeId, $replyToRound,
            [ReHydrateRound::daemonParticipant()], $deadline);
        $this->reHydrateDispatchingRound = $number;
        return $number;
    }

    /**
     * @param int $round Exact still-dispatching round
     * @param string $participant One original live participant
     * @param WorkerClient|PeerNodeSession|null $owner Exact worker channel or peer session owning the label
     */
    public function includeReHydrateParticipant(int $round, string $participant, WorkerClient|PeerNodeSession|null $owner = null): void
    {
        if ($this->reHydrateDispatchingRound === $round && $this->reHydrateRound?->round() === $round
            && !isset($this->reHydrateFinishedParticipants[$participant]) && !$this->reHydrateRound->isPending($participant)) {
            $this->reHydrateRound->includeParticipant($participant, $owner);
            $this->reHydrateWake?->__invoke();
        }
    }

    /**
     * @param PeerNodeSession $peer Captured peer session
     * @return bool Whether the open round is waiting on this session
     */
    public function expectsReHydratePeer(PeerNodeSession $peer): bool
    {
        return $this->reHydrateRound?->expectsPeer($peer) ?? false;
    }

    /**
     * @param PeerNodeSession $peer Selected peer session
     * @param ?string $refusal Why its announcement did not reach a transport queue, null if queued
     */
    public function noteReHydratePeerDelivery(PeerNodeSession $peer, ?string $refusal): void
    {
        $this->reHydrateRound?->notePeerDelivery($peer, $refusal);
    }

    /**
     * @param int $round Dispatch that finished or failed, never a replacement's generation
     */
    public function completeReHydrateDispatch(int $round): void
    {
        if ($this->reHydrateDispatchingRound === $round) {
            $this->reHydrateDispatchingRound = null;
            $this->reHydrateFinishedParticipants = [];
            $this->reHydrateWake?->__invoke();
        }
    }

    /**
     * Takes the open round away as superseded and hands back the verdict its initiator is owed.
     *
     * Called before a new round is opened over a live one. The old round is about a database that
     * has since been replaced again, so its answers say nothing about what is on disk now - but
     * whoever opened it is still waiting, and with the agent's own deadline gone (HIL-694) nothing
     * else would ever end that wait. So the round leaves loudly: one problem line naming its
     * number, addressed exactly the way an ordinary verdict is.
     *
     * @return ?ReHydrateVerdict Verdict of the abandoned round and who is waiting for it, or null when none was open
     */
    public function supersedeReHydrateRound(): ?ReHydrateVerdict
    {
        $round = $this->reHydrateRound;
        if ($round === null) {
            return null;
        }

        $verdict = new ReHydrateVerdict(
            $this->reHydrateInitiator,
            $this->reHydrateReplyToNodeId,
            false,
            [sprintf(self::REHYDRATE_SUPERSEDED_PROBLEM, $round->round())],
            $this->reHydrateReplyToRound,
        );

        $this->reHydrateRound = null;
        $this->reHydrateInitiator = null;
        $this->reHydrateReplyToNodeId = null;
        $this->reHydrateReplyToRound = null;
        $this->reHydrateDispatchingRound = null;
        $this->reHydrateFinishedParticipants = [];
        $this->reHydrateWake?->__invoke();

        return $verdict;
    }

    /**
     * The number the round open here answers under, for a participant on this very node.
     *
     * The master re-reads its own collections like everybody else, and its answer takes no wire
     * at all - so it has nowhere to echo a number back from and reads it here instead. Everyone
     * else gets the number in the announcement and returns that (HIL-694).
     *
     * @return int Number of the open round, 0 when no round is open
     */
    public function currentReHydrateRound(): int
    {
        return $this->reHydrateRound?->round() ?? 0;
    }

    /** @return ?float Original absolute monotonic deadline, absent without an open round */
    public function reHydrateDeadline(): ?float
    {
        return $this->reHydrateRound?->deadline();
    }

    /**
     * @param Closure(): void $wake Master-loop cue; it only marks readiness, never consumes a verdict
     */
    public function setReHydrateWake(Closure $wake): void
    {
        $this->reHydrateWake = $wake;
        if ($this->reHydrateRound !== null) {
            $wake();
        }
    }

    /**
     * @param Closure(): void $wake Exact old binding; an escaped detach cannot remove its replacement
     */
    public function removeReHydrateWake(Closure $wake): void
    {
        if ($this->reHydrateWake === $wake) {
            $this->reHydrateWake = null;
        }
    }

    /**
     * Records one participant's answer to the open re-hydrate barrier.
     *
     * A no-op when no round is open: an answer with no question is a late duplicate, and the
     * round itself drops those too.
     *
     * An answer that names another round is the one refusal worth a log line (HIL-694): the
     * participant is on this round's roster too, so nothing downstream would ever notice that a
     * previous restore's answer was quietly dropped here, and the operator reading a barrier that
     * timed out needs to see that its participant did reply - to the wrong question.
     *
     * @param int $round Number the answering participant echoed back, 0 when the frame carried none
     * @param string $participant Participant label, from {@see ReHydrateRound}'s factories
     * @param bool $ok Whether that participant re-read its collections successfully
     * @param ?string $error Failure text when it did not
     */
    public function ackReHydrateParticipant(int $round, string $participant, bool $ok, ?string $error): void
    {
        $openRound = $this->reHydrateRound;
        if ($openRound === null) {
            return;
        }
        $pending = $openRound->isPending($participant);
        if ($openRound->ack($round, $participant, $ok, $error)) {
            if ($pending) {
                if ($this->reHydrateDispatchingRound === $round) {
                    $this->reHydrateFinishedParticipants[$participant] = true;
                }
                $this->reHydrateWake?->__invoke();
            }
            return;
        }

        Logger::warning(
            'DB re-hydrate answer from another round dropped',
            [
                'participant' => $participant,
                'answered' => $round,
                'open' => $openRound->round(),
            ],
        );
    }

    /**
     * Takes a participant that disappeared off the open re-hydrate barrier.
     *
     * @param string $participant Participant label, from {@see ReHydrateRound}'s factories
     * @param ?WorkerClient $worker Departing worker transport, absent for an explicit label release
     */
    public function dropReHydrateParticipant(string $participant, ?WorkerClient $worker = null): void
    {
        if ($worker !== null && !$this->reHydrateRound?->expectsWorker($participant, $worker)) {
            return;
        }
        $changed = $this->reHydrateRound?->isPending($participant) ?? false;
        if ($this->reHydrateDispatchingRound !== null && !isset($this->reHydrateFinishedParticipants[$participant])) {
            $this->reHydrateFinishedParticipants[$participant] = true;
            $changed = true;
        }
        $this->reHydrateRound?->drop($participant);
        if ($changed) {
            $this->reHydrateWake?->__invoke();
        }
    }

    /**
     * Handles one worker's answer to the re-hydrate announcement (HIL-436).
     *
     * The frame does not name its sender - it arrived on that worker's own link - so the index
     * comes from the {@see WorkerClient} that read it.
     *
     * @param WorkerClient $worker Transport that received this answer
     * @param WorkerDbReHydratedDTO $dto That worker's verdict on re-reading its collections
     */
    public function handleWorkerDbReHydrated(WorkerClient $worker, WorkerDbReHydratedDTO $dto): void
    {
        $participant = ReHydrateRound::workerParticipant($worker->getWorkerIndex());
        if ($this->reHydrateRound?->expectsWorker($participant, $worker)) {
            $this->ackReHydrateParticipant($dto->round, $participant, $dto->ok, $dto->error);
        }
    }

    /**
     * @param int $round Round echoed by the peer
     * @param PeerNodeSession $peer Session delivering the application answer
     * @param bool $ok Whether the peer's processes confirmed the replacement
     * @param ?string $error Peer diagnostics if any process could not confirm the replacement
     */
    public function ackReHydratePeer(int $round, PeerNodeSession $peer, bool $ok, ?string $error): void
    {
        if ($this->reHydrateRound?->acceptsPeerAnswer($peer)) {
            $this->ackReHydrateParticipant($round, ReHydrateRound::nodeParticipant($peer->nodeId), $ok, $error);
        }
    }

    /**
     * A fresh process verifies its catalog before connecting. Other session ends leave the
     * same process's catalog unconfirmed and the old session unable to answer.
     *
     * @param PeerNodeSession $peer Session that can no longer deliver its answer
     * @param PeerSessionEndReason $reason Why the session ended
     */
    public function endReHydratePeerSession(PeerNodeSession $peer, PeerSessionEndReason $reason): void
    {
        if (!$this->expectsReHydratePeer($peer)) {
            return;
        }
        $participant = ReHydrateRound::nodeParticipant($peer->nodeId);
        if ($reason === PeerSessionEndReason::NewStart) {
            $this->dropReHydrateParticipant($participant);
        } else {
            $this->ackReHydrateParticipant($this->currentReHydrateRound(), $participant, false, 'peer session ended: ' . $reason->value);
        }
    }

    /**
     * Ends the open re-hydrate barrier once nobody is left to wait for, and reports its verdict.
     *
     * Consuming rather than peeking: the round exists to be answered exactly once, and leaving a
     * settled one in place would send the same verdict again on every following tick.
     *
     * @param float $now Current absolute monotonic seconds on the process's hrtime scale
     * @return ?ReHydrateVerdict Verdict and who is waiting for it, or null while the barrier still waits
     */
    public function pollReHydrateVerdict(float $now): ?ReHydrateVerdict
    {
        $round = $this->reHydrateRound;
        if ($round === null || $this->reHydrateDispatchingRound === $round->round()) {
            return null;
        }

        $round->expire($now);
        if (!$round->isSettled()) {
            return null;
        }

        $agentId = $this->reHydrateInitiator;
        $replyToNodeId = $this->reHydrateReplyToNodeId;
        $replyToRound = $this->reHydrateReplyToRound;
        $this->reHydrateRound = null;
        $this->reHydrateInitiator = null;
        $this->reHydrateReplyToNodeId = null;
        $this->reHydrateReplyToRound = null;
        $this->reHydrateWake?->__invoke();

        return new ReHydrateVerdict(
            $agentId,
            $replyToNodeId,
            $round->isComplete(),
            $round->problems(),
            $replyToRound,
        );
    }

    /**
     * Queues one operation a worker streamed as the ordinary RT sync signal this master's
     * dispatch walks, in the same FIFO as everything else the worker sent; the dispatch answers
     * the stream once it applied the operation here and queued its further delivery
     * ({@see RtSyncStreamSettle}). A worker speaks for its own writes and names no node.
     *
     * The operation is counted until that answer, applied or refused: what must not reach the mesh
     * ahead of the writes the workers streamed before it waits for them to settle
     * ({@see self::afterStreamedWrites()}).
     *
     * @param RtSyncStreamOperation $operation Operation read from its parts
     * @param Closure(bool, ?SignalDispatch): void $settled The stream's answer
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @throws InvalidArgumentException When the queued signal is malformed
     */
    public function handleWorkerRtSyncStream(RtSyncStreamOperation $operation, Closure $settled, ?SignalDispatch $origin = null): void
    {
        if ($operation->originNodeId !== null) {
            Logger::warning("Refusing a streamed RT write from a worker that names a node [node={$operation->originNodeId}]");
            $settled(false, $origin);

            return;
        }
        $data = $operation->signalData();
        $signal = $operation->signal($data);
        $number = ++$this->streamedWrites;
        $this->unsettledStreamedWrites[$number] = true;
        $owner = WeakReference::create($this);
        RtSyncStreamSettle::await($data, static function (bool $applied, ?SignalDispatch $origin = null) use ($settled, $owner, $number): void {
            $settled($applied, $origin);
            $owner->get()?->settleStreamedWrite($number);
        });
        Hilos::$sr->queueSignal($signal->signalSource, $signal->signalType, $signal->signalName, $data);
    }

    /**
     * Runs work behind every write the workers of this node streamed before now: at once when each
     * of them has settled, otherwise when the last of them does ({@see self::settleStreamedWrite()}).
     * The dispatch settles a write once it applied it here and handed it to the peers
     * ({@see DaemonManager::broadcastRtSyncToPeers()}), in the order the writes came. Held here are this
     * manager's own placement note, which the placement then holds until every peer answered those
     * writes before it acts, and its release of an agent's claim - for a stop the worker reported
     * ({@see self::handleAgentStopped()}, {@see self::handleRtSourceReleased()}) and for the agents of
     * a worker whose link closed ({@see self::forgetAgentsOfWorker()}, {@see self::releaseRtSourcesOfWorker()}).
     * Besides them, the worker server holds a start that waited for the report of its agent's stop
     * here, and tells a revoke's caller that the stopped instance is gone ({@see WorkerServer::$stopCompletions}),
     * on a report read or never to come from a link that left ({@see WorkerServer::noteWorkerStopReport()},
     * {@see WorkerServer::removeClient()}). It holds the next start of an agent that stopped unasked here
     * as well, and of one lost with a worker whose link closed ({@see WorkerServer::holdStartsOfLostAgents()}).
     *
     * Deferred work receives null; it must not capture the immediate origin or an operation-bound sink.
     *
     * @param Closure(?SignalDispatch): void $work Work that must not go ahead of those writes
     * @param ?SignalDispatch $immediateOrigin Origin used only if the barrier is already clear
     */
    public function afterStreamedWrites(Closure $work, ?SignalDispatch $immediateOrigin = null): void
    {
        $last = array_key_last($this->unsettledStreamedWrites);
        if ($last === null) {
            $work($immediateOrigin);

            return;
        }
        $this->behindStreamedWrites[] = [$last, $work];
    }

    /**
     * One streamed write settled, applied or refused: the work held behind it and behind every write
     * streamed before it runs now, oldest first.
     *
     * @param int $number Hand-over number of the write
     */
    private function settleStreamedWrite(int $number): void
    {
        unset($this->unsettledStreamedWrites[$number]);
        $oldest = array_key_first($this->unsettledStreamedWrites);
        while ($this->behindStreamedWrites !== [] && ($oldest === null || $this->behindStreamedWrites[0][0] < $oldest)) {
            [, $work] = array_shift($this->behindStreamedWrites);
            $work(null);
        }
    }

    /**
     * Records what an agent started on this node took ownership of. A release of the same agent that
     * still waits behind the writes streamed before it ({@see self::handleRtSourceReleased()}) spoke
     * for the instance before this one: it lets go of nothing now, and the claim reported here
     * replaces the old one.
     *
     * @param WorkerRtSourceRegisteredDTO $dto DTO with the agent and the collections it owns
     */
    public function handleRtSourceRegistered(WorkerRtSourceRegisteredDTO $dto): void
    {
        unset($this->releasesBehindStreamedWrites[$dto->agentId]);
        $this->rtNodeSourceMap()->note(
            $dto->agentId,
            $dto->collectionKeys,
            $dto->partialCollectionKeys,
            $dto->keysByCollection,
            $dto->setKeyByCollection,
        );
    }

    /**
     * Records everything one worker reads, of both kinds, replacing what it read before.
     *
     * The returned collections are the ones this worker has just started reading, and its link
     * owes each of them an answer: an RT one owes a snapshot, because the worker holds no copy of
     * a collection it never asked for and a delta would land on nothing; a DB one owes only the
     * word that it is in the map, because the rows are in the database it reads itself.
     *
     * Both kinds are noted on the one report rather than on a report each, because the frame
     * carries both and a second pass over it would be a second place for the map to disagree
     * with what the worker said.
     *
     * @param WorkerSourceInterestDTO $dto DTO with every RT and DB collection that worker reads
     * @param int $workerIndex Index of the worker that reported
     * @param ?WorkerClient $worker Original worker transport when the report came from IPC
     * @return array{rt: list<string>, db: list<string>} Collections that worker did not read before, keyed
     *     by the kind constants of {@see SourceChange}
     * @throws LogicException When an internal reader-union comparison precedes complete preparation
     */
    public function handleSourceInterest(WorkerSourceInterestDTO $dto, int $workerIndex, ?WorkerClient $worker = null): array
    {
        $announced = $this->workerReaderMap()->unionPlan();
        $holderId = self::workerHolderId($workerIndex);
        $previous = $this->readerWorkerLinks[$workerIndex] ?? null;
        if ($worker !== null && $previous?->get() !== $worker) {
            if ($previous !== null) {
                $this->workerReaderMap()->release($holderId);
                $this->rtCopyConfirmation()->forgetWorker($workerIndex);
            }
            $this->readerWorkerLinks[$workerIndex] = WeakReference::create($worker);
        }
        $added = [
            SourceChange::KIND_RT => $this->workerReaderMap()->note(
                $holderId,
                SourceChange::KIND_RT,
                $dto->rtCollections,
            ),
            SourceChange::KIND_DB => $this->workerReaderMap()->note(
                $holderId,
                SourceChange::KIND_DB,
                $dto->dbCollections,
            ),
        ];
        $this->noteReaderInterestChange($announced);

        return $added;
    }

    /**
     * @param WorkerClient $worker Link presenting a deferred snapshot request
     * @return bool Whether that exact link still owns the worker's reader report
     */
    public function isCurrentReaderWorker(WorkerClient $worker): bool
    {
        return ($this->readerWorkerLinks[$worker->getWorkerIndex()] ?? null)?->get() === $worker;
    }

    /**
     * Drops what one worker read, because that worker is gone.
     *
     * Its own step next to {@see self::releaseRtSourcesOfWorker()} and not folded into it: a
     * worker owns collections through the agents it hosts and reads them through pages too, so
     * the two lists empty on the same event but neither implies the other.
     *
     * @param int $workerIndex Index of the worker whose link closed
     * @param ?WorkerClient $worker Exact closing transport, when called from the worker link
     * @throws LogicException When an internal reader-union comparison precedes complete preparation
     */
    public function releaseReaderInterestOfWorker(int $workerIndex, ?WorkerClient $worker = null): void
    {
        $current = $this->readerWorkerLinks[$workerIndex] ?? null;
        if ($worker !== null && $current !== null && $current->get() !== $worker) {
            return;
        }
        unset($this->readerWorkerLinks[$workerIndex]);
        $announced = $this->workerReaderMap()->unionPlan();
        $this->workerReaderMap()->release(self::workerHolderId($workerIndex));
        $this->rtCopyConfirmation()->forgetWorker($workerIndex);
        $this->noteReaderInterestChange($announced, workerLost: true);
    }

    /** @param Closure(Closure(SignalDispatch): Generator<int, void>, bool): void $deliver Exact master's existing guarded source FIFO */
    public function setReaderInterestDelivery(Closure $deliver): void
    {
        $this->readerInterestDelivery = $deliver;
    }

    /** @param Closure(Closure(SignalDispatch): Generator<int, void>, bool): void $deliver Original binding, unable to remove its replacement */
    public function removeReaderInterestDelivery(Closure $deliver): void
    {
        if ($this->readerInterestDelivery === $deliver) {
            $this->readerInterestDelivery = null;
        }
    }

    /**
     * Keeps the original BEFORE/AFTER pair on the existing source FIFO. Both kinds publish
     * together after bounded construction and ordered comparison; later reports cannot rewrite
     * this transition. The binding and progress are private to this master's instance, with no
     * cross-process reader or shared domain state.
     *
     * @param SourceReaderUnion $announced Original complete or privately preparing BEFORE basis
     * @param bool $workerLost Whether the close callback leaves comparison for guarded dispatch
     * @throws LogicException When an internal reader-union comparison precedes complete preparation
     */
    private function noteReaderInterestChange(SourceReaderUnion $announced, bool $workerLost = false): void
    {
        $reads = $this->workerReaderMap()->unionPlan();
        $owner = WeakReference::create($this);
        $map = WeakReference::create($this->workerReaderMap());
        $isCurrent = static fn(): bool => $owner->get() !== null && $map->get() !== null
            && $owner->get()->workerReaderMap === $map->get();
        $work = static function () use ($announced, $reads, $owner, $map, $isCurrent): Generator {
            yield;
            if (!$isCurrent()) {
                return;
            }
            foreach ([$announced, $reads] as $basis) {
                foreach ($basis->build() as $_) {
                    if (!$isCurrent()) {
                        return;
                    }
                    yield;
                }
            }
            $comparison = $announced->compare($reads);
            foreach ($comparison as $_) {
                if (!$isCurrent()) {
                    return;
                }
                yield;
            }
            if (!$comparison->getReturn() && $isCurrent()) {
                $owner->get()->changedReaderInterest = $reads->collections;
                $owner->get()->changedReaderInterestMap = $map;
            }
        };
        if ($this->readerInterestDelivery === null) {
            foreach ($work() as $_) {
            }
        } else {
            ($this->readerInterestDelivery)($work, $workerLost);
        }
    }

    /**
     * The final source FIFO step can leave this debt after all native work has drained.
     * Identity qualifies its original map; later reports do not invalidate completed pairs.
     *
     * @return bool Whether the current reader source owes a whole announcement, including an empty pair
     */
    public function hasChangedReaderInterest(): bool
    {
        return $this->changedReaderInterest !== null && $this->workerReaderMap !== null
            && $this->changedReaderInterestMap?->get() === $this->workerReaderMap;
    }

    /**
     * Hands over what this node reads, of both kinds, once, when it has changed.
     *
     * Consuming rather than asking twice, because the caller is the daemon loop and the answer is
     * a duty: what it takes here it has to announce, and an answer left in place would be
     * announced again on every pass. Null is not an empty list - a node whose last reader went
     * away reads nothing and must say so, or the mesh goes on sending it frames forever.
     *
     * @return ?array{rt: list<string>, db: list<string>} What this node reads, or null when the mesh already knows
     */
    public function consumeChangedReaderInterest(): ?array
    {
        $reads = $this->hasChangedReaderInterest() ? $this->changedReaderInterest : null;
        $this->changedReaderInterest = null;
        $this->changedReaderInterestMap = null;

        return $reads;
    }

    /**
     * Names one worker as a holder of collections.
     *
     * A holder id is a plain string because the same map serves nodes as well as workers
     * ({@see SourceReaderMap}), so the prefix is what keeps a worker index from reading as a
     * node id in a map that ever held both.
     *
     * @param int $workerIndex Index of the worker
     * @return string Holder id of that worker
     */
    public static function workerHolderId(int $workerIndex): string
    {
        return 'worker:' . $workerIndex;
    }

    /**
     * Records that an agent stopped here and owns nothing any more - behind the writes the workers
     * streamed before the release, once the dispatch has handed them to the peers
     * ({@see self::afterStreamedWrites()}). The worker writes the release behind the agent's last writes
     * ({@see WorkerManager::sendToDaemon()}), and the link reads it as soon as those writes are queued
     * here ({@see WorkerClient::waitsForRtSyncStream()}), ahead of their delivery: dropped at once, the
     * claim would be gone when the dispatch asks whether those writes are this node's to announce
     * ({@see DaemonManager::broadcastRtSyncToPeers()}), and the other nodes would never get them.
     *
     * @param WorkerRtSourceReleasedDTO $dto DTO with the agent that stopped
     */
    public function handleRtSourceReleased(WorkerRtSourceReleasedDTO $dto): void
    {
        $this->releaseRtSourceBehindStreamedWrites($dto->agentId);
    }

    /**
     * Drops what the agents of one worker owned, because that worker is gone.
     *
     * A worker that dies never gets to send its releases, and an ownership claim that outlives
     * the process holding it is worse than none: the node would go on refusing every replica
     * for a collection nobody here writes any more. The same reason a dead worker is taken off
     * the re-hydrate barrier rather than waited for.
     *
     * It goes the way a release the worker sent does - behind the writes the workers streamed
     * before now, once the dispatch has handed them to the peers ({@see self::afterStreamedWrites()}),
     * and dropped when the agent claims anew before then ({@see self::handleRtSourceRegistered()}).
     * The master read those writes from the worker before its link closed: dropped at once, the
     * claim would be gone when the dispatch asks whether they are this node's to announce
     * ({@see DaemonManager::broadcastRtSyncToPeers()}), and the other nodes would never get them.
     * The agents are named now, while the roster still binds them to this worker.
     *
     * @param int $workerIndex Index of the worker whose link closed
     * @param bool $isMonopolistic Whether that worker was the monopolistic one
     */
    public function releaseRtSourcesOfWorker(int $workerIndex, bool $isMonopolistic): void
    {
        $workerId = $this->calculateWorkerId($workerIndex, $isMonopolistic);
        foreach ($this->agentToWorker as $agentId => $agentWorkerId) {
            if ($agentWorkerId === $workerId) {
                $this->releaseRtSourceBehindStreamedWrites((string)$agentId);
            }
        }
    }

    /**
     * Lets go of what an agent owned here behind the writes the workers streamed before now
     * ({@see self::afterStreamedWrites()}), unless the agent claims anew before then
     * ({@see self::handleRtSourceRegistered()}) or a later release of it takes this one's place.
     *
     * @param string $agentId Agent whose claim goes
     */
    private function releaseRtSourceBehindStreamedWrites(string $agentId): void
    {
        $release = ++$this->rtSourceReleases;
        $this->releasesBehindStreamedWrites[$agentId] = $release;
        $this->afterStreamedWrites(function () use ($agentId, $release): void {
            if (($this->releasesBehindStreamedWrites[$agentId] ?? null) !== $release) {
                return;
            }
            unset($this->releasesBehindStreamedWrites[$agentId]);
            $this->rtNodeSourceMap()->release($agentId);
        });
    }

    /**
     * Forgets the agents a dead worker was hosting, as if each had reported its own stop.
     *
     * An agent leaves the roster when its worker reports the stop ({@see handleAgentStopped()}),
     * and that report never comes from a process that died - the same reason the RT ownership
     * above is handed back here rather than waited for (HIL-586). Left alone, the roster goes on
     * naming agents that went down with their process, still bound to its dead client:
     * `AbstractAgentDaemon::hasWorkerClient()` is a null check on a reference nothing clears, so
     * every later reader takes them for alive.
     *
     * That costs far more than a stale row - it silently disables the restart. "The agent lives
     * until the worker does" and "starting is what addressing does" are one bargain, and the
     * second half only holds while a lost agent looks missing: `WorkerServer::sendSignalToAgent()`
     * declines to start what the roster already claims, so frames to such an agent are written
     * into a dead client and lost with nothing logged anywhere. An agent nothing stopped on
     * purpose - the mail pool the freeze deliberately spares - is then gone until the daemon
     * restarts.
     *
     * Each agent leaves through the same four effects a reported stop has: the daemon-side stop
     * hook, the roster, the freeze's stop sink and the placement map. Dropping any of them would
     * move the silence rather than end it - the freeze watchdog is counting on hearing that an
     * initiator stopped (HIL-482), and the placement map would keep naming a host that no longer
     * runs the agent. The first three take effect at once; the placement hears of the stop the
     * way it does of a reported one ({@see handleAgentStopped()}), behind the writes the workers
     * streamed before now - those the master read from this worker before its link closed among
     * them - once the dispatch has handed them to the peers and every peer answered them before
     * the placement acts: the leader places the agent anew on that word, and the old instance's
     * last write must not be overtaken.
     *
     * A failing stop hook is contained per agent so one bad hook never strands the rest of the
     * roster, mirroring the worker-side cleanup this is the daemon's answer to. The framework's own
     * steps hold the same line: every agent goes through all four of them whatever one of them
     * threw, the loss report names every agent, each failure is written to that agent's log, and
     * the first one leaves only after the report has been made.
     *
     * @param int $workerIndex Index of the worker that died
     * @param bool $isMonopolistic True when that worker was monopolistic
     * @return list<string> Ids of the agents forgotten, in roster order; empty when it hosted none
     * @throws InvalidArgumentException When the loss sink cannot name an answer it owes a held frame
     * @throws InvalidFormatException When a tracked delivery has an invalid completion address
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    public function forgetAgentsOfWorker(int $workerIndex, bool $isMonopolistic): array
    {
        $workerId = $this->calculateWorkerId($workerIndex, $isMonopolistic);

        // Collected before anything is removed: the removal below mutates the very map a direct
        // foreach would be walking.
        $agentIds = [];
        foreach ($this->agentToWorker as $agentId => $agentWorkerId) {
            if ($agentWorkerId === $workerId) {
                $agentIds[] = (string)$agentId;
            }
        }

        $failure = null;
        foreach ($agentIds as $agentId) {
            try {
                $this->getAgent($agentId)?->onStop();
            } catch (Throwable $e) {
                Logger::logAgentError(
                    $agentId,
                    "Stop hook failed for an agent lost with its worker: {$e->getMessage()}",
                );
            }
            $failure = $this->forgetLostAgentStep(
                $agentId, 'placement proof', fn () => $this->clearPlacementWorkerProof($agentId), $failure,
            );
            $failure = $this->forgetLostAgentStep($agentId, 'roster', fn () => $this->removeAgent($agentId), $failure);
            $failure = $this->forgetLostAgentStep(
                $agentId, 'placement stop', fn () => $this->notePlacementAgentStopped($agentId), $failure,
            );
            $failure = $this->forgetLostAgentStep(
                $agentId, 'stop sink', fn () => $this->agentStopSink?->onAgentStopped($agentId), $failure,
            );
        }

        // Told once for the worker rather than once per agent: what a reader can act on is that a
        // host went down with a roster on it, and the agents are that fact's detail. Told after the
        // roster is empty, so a sink that looks at it finds them already gone - the same order
        // {@see handleAgentStopped()} keeps for the stop sink.
        if ($agentIds !== []) {
            try {
                $this->agentLossSink?->reportAgentsLostWithWorker($workerIndex, $isMonopolistic, $agentIds);
            } catch (Throwable $reportFailure) {
                if ($failure === null) {
                    $failure = $reportFailure;
                } else {
                    Logger::error(
                        "Loss report for worker {$workerIndex} failed, displaced by an earlier cleanup failure: "
                        . $reportFailure->getMessage(),
                    );
                }
            }
        }

        if ($failure !== null) {
            throw $failure;
        }

        return $agentIds;
    }


    /**
     * Returns what this node owns, as its workers have reported it.
     *
     * @return RtNodeSourceMap Map of the RT collections owned on this node
     */
    public function rtNodeSourceMap(): RtNodeSourceMap
    {
        return $this->rtNodeSourceMap ??= new RtNodeSourceMap();
    }

    /**
     * Returns which node each replica this one holds arrived from.
     *
     * @return RtReplicaOriginMap Map of the RT rows replicated onto this node, by origin
     */
    public function rtReplicaOriginMap(): RtReplicaOriginMap
    {
        return $this->rtReplicaOriginMap ??= new RtReplicaOriginMap();
    }

    /**
     * Returns whether this node's copy of each RT collection it reads may be handed to a worker yet.
     *
     * @return RtCopyConfirmation This master's confirmation of its copies
     */
    public function rtCopyConfirmation(): RtCopyConfirmation
    {
        return $this->rtCopyConfirmation ??= new RtCopyConfirmation();
    }

    /**
     * Returns which of this node's workers read which RT collection.
     *
     * Kept here for the reason the ownership map is kept here: a worker link talks to this
     * manager and to nothing else, so this is the one place both halves of what a worker
     * reports can be written down.
     *
     * @return SourceReaderMap Map of the RT collections read by the workers of this node
     */
    public function workerReaderMap(): SourceReaderMap
    {
        return $this->workerReaderMap ??= new SourceReaderMap();
    }

    /**
     * Capture the placement before a new start or takeover can change its order. Its completed
     * stop still waits for the writes read before the worker's report or departure.
     *
     * @param string $agentId Agent whose worker stopped or left
     */
    private function notePlacementAgentStopped(string $agentId): void
    {
        $stopped = AgentId::fromId($agentId);
        Hilos::$cluster?->placement()?->noteAgentStopped($stopped->type, $stopped->index, $this->afterStreamedWrites(...));
    }

    /**
     * Runs one cleanup step for an agent lost with its worker, so its failure strands no other step.
     *
     * @param string $agentId Agent being forgotten
     * @param string $step Name of the step, for the agent's log
     * @param Closure(): void $run The step itself
     * @param ?Throwable $failure First failure of the cleanup so far, if any
     * @return ?Throwable The first failure of the cleanup, this step's when it is the first to fail
     */
    private function forgetLostAgentStep(string $agentId, string $step, Closure $run, ?Throwable $failure): ?Throwable
    {
        try {
            $run();
        } catch (Throwable $stepFailure) {
            Logger::logAgentError(
                $agentId,
                "Cleanup step '{$step}' failed for an agent lost with its worker: {$stepFailure->getMessage()}",
            );

            return $failure ?? $stepFailure;
        }

        return $failure;
    }

    /** @param string $agentId Agent whose worker can no longer prove it runs */
    private function clearPlacementWorkerProof(string $agentId): void
    {
        $placement = Hilos::$cluster?->placement();
        $placementId = $placement?->localPlacementId($agentId);
        if ($placementId !== null) {
            $placement->suspendLocalPlacement($agentId, $placementId, publishAddress: false);
        }
    }
}
