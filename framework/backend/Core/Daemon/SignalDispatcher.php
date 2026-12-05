<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Generator;
use Hilos\Cluster\AgentSignalMesh;
use Hilos\Cluster\Exception\ClusterConfigurationException;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerCleanup;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Placement\AgentLocation;
use Hilos\Cluster\Placement\AgentLocationKind;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PlacementPause;
use Hilos\Cluster\Placement\PlacementProofMap;
use Hilos\Cluster\Placement\PlacementRecovery;
use Hilos\Constants\AgentConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Agent\AgentId;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\EventLoop\Exception\EventLoopPollException;
use Hilos\Core\EventLoop\ReadyWork;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\Destination\AgentAddressedDestination;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\Destination\AllClientsDestination;
use Hilos\Core\Router\Destination\CommandReplyDestination;
use Hilos\Core\Router\Destination\Destination;
use Hilos\Core\Router\Destination\HttpReplyDestination;
use Hilos\Core\Router\Destination\RemoteAgentDestination;
use Hilos\Core\Router\Destination\RemoteClientDestination;
use Hilos\Core\Router\Destination\RemoteFanoutDestination;
use Hilos\Core\Router\Destination\RemoteHttpReplyDestination;
use Hilos\Core\Router\Destination\SessionClientsDestination;
use Hilos\Core\Router\Destination\UnknownAgentDestination;
use Hilos\Core\Router\Destination\WebSocketDestination;
use Hilos\Core\Router\LocalClientSignalBatch;
use Hilos\Core\Router\SignalRouter;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use Hilos\Socket\Server\CommandServer;
use Hilos\Socket\Server\HttpServer;
use Hilos\Socket\Server\LocalSignalWait;
use Hilos\Socket\Server\WebSocketServer;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\WebSocket\Delivery\DeliveryCleanup;
use Hilos\TruthSource\RtReplicaConfirmation;
use Hilos\Utils\Logger;
use Throwable;
use WeakMap;
use WeakReference;

/** Owns retained signal queues, fair admission and finite prefix accounting for one master. */
class SignalDispatcher
{
    private const int SIGNAL_DISPATCH_STEPS_PER_PORTION = 64;
    private const int AGENT_REPORT_STEPS_PER_PORTION = 64;
    /** Up to four maintenance steps per group; idle reservations belong to delivery. */
    private const int SIGNAL_DISPATCH_SCHEDULING_GROUP_STEPS = 8;
    private const int SIGNAL_RELEASE_SERVICE = 0;
    private const int SIGNAL_ORDINARY_SERVICE = 1;
    private const int SIGNAL_CANCELLATION_SERVICE = 2;
    private const int SIGNAL_EFFECT_SERVICE = 3;
    private const int SIGNAL_SERVICE_COUNT = 4;
    private const int SIGNAL_IDENTITY_ADMISSION = 0;
    private const int SIGNAL_PEER_ADMISSION = 1;
    private const int SIGNAL_INPUT_ADMISSION = 2;
    private const int SIGNAL_ADMISSION_COUNT = 3;

    /**
     * @var int Milliseconds a subscription waits for the identity behind its connection before
     *     it is routed on whatever is known (HIL-627)
     *
     * Deliberately its own number and not the worker's {@see PageSignalRouter} wait under a shared
     * name. The two happen to be equal today and are answerable to different things: the worker
     * waits for an RT row to reach the worker that judges a frame, this one waits for it to reach
     * the master that addresses a subscription. Either may move without the other.
     */
    private const int SUBSCRIPTION_IDENTITY_WAIT_TIMEOUT_MS = 500;

    /** Retained work belongs only to this master process and is never replicated. */
    private ?SignalDispatchState $signalDispatchState = null;

    /** @var ?ReadyWork Native wake ticket; dispatch remains in its guarded phase after source announcements */
    private ?ReadyWork $signalDispatchWake = null;

    /** Exact process-local binding token; a departed owner cannot detach its replacement. */
    private ?Closure $signalDispatchNotifier = null;

    /** @var ?SignalRouter Exact router incarnation whose local enqueue cue this master owns */
    private ?SignalRouter $signalDispatchRouter = null;

    /** @var ?WorkerServer Exact server whose empty stop barrier wakes that same dispatch phase */
    private ?WorkerServer $signalDispatchWorkerServer = null;

    /** @var ?WeakReference<AgentManagerDaemon> Exact report owner bound to this master's source FIFO */
    private ?WeakReference $signalDispatchAgentManager = null;

    /** @var ?WeakReference<PeerServer> Exact source-interest transport on the same guarded source FIFO */
    private ?WeakReference $signalDispatchPeerServer = null;

    /** @var ?Closure(Closure(SignalDispatch): Generator<int, void>, bool=, bool=, ?SignalDispatch=): void Weak peer binding */
    private ?Closure $sourceInterestDeliveryBinding = null;

    private ?ClusterPlacement $signalHoldPlacement = null;

    private ?WorkerServer $signalHoldWorkerServer = null;

    /** @var ?Closure(?string): void Exact local placement binding, independent of readiness */
    private ?Closure $placementHoldWake = null;

    /** @var ?Closure(string, bool=, bool=): void Exact binding to a follower's retry pause */
    private ?Closure $placementRetryWake = null;

    /** @var ?Closure(?string): void Exact local start/resume binding, independent of capacity and stop dispatch */
    private ?Closure $workerHoldWake = null;

    /** @var array<string, EventLoopTimer> Only addresses with unresolved placement obligations */
    private array $placementSignalTimers = [];

    /** @var WeakMap<EventLoopTimer, PlacementPause> Last placement pause armed on each one-shot handle, including after it fires */
    private readonly WeakMap $placementSignalDeadlines;

    /** Address to its accepted refusals on the active binding. */
    private readonly PlacementProofMap $placementRefusals;

    /** Retired branches outlive individual effects and advance in guarded master dispatch. */
    private readonly PeerCleanup $placementRefusalCleanup;

    private int $signalHoldGeneration = 0;

    /** @var array<int, ParkedSignal> Signals held until their identity arrives; stable keys support finite live probes */
    private array $parkedSignals = [];

    private int $parkedSignalSequence = 0;

    /** Scalar connection/page index across the original parked and ready identity lifetimes. */
    private ?IdentitySignalIndex $identitySignals = null;

    private ?EventLoopTimer $identitySignalTimer = null;

    private bool $identityDeadlinePending = false;

    /** @var ?WeakReference<RtContext> Runtime incarnation used by the last guarded identity discovery */
    private ?WeakReference $identityRuntime = null;

    /** @var ?WeakReference<BrowserContext> Project identity resolver incarnation */
    private ?WeakReference $identityBrowser = null;

    /** Retired socket arrays remain private to this master's guarded effect queue. */
    private ?DeliveryCleanup $deliveryCleanup = null;

    /** The synchronous causal owner, released before another native callback can run. */
    private ?SignalDispatch $runningPortion = null;

    /** Discovery and accounting also spend the guarded pass's budget. */
    private bool $dispatching = false;

    /** Local worker walks share dispatch portions and stop prefixes. Their ordering belongs to the worker address. */
    private ?DeliveryCleanup $workerDeliveryCleanup = null;

    /** @var array<string, array<string, PendingPageDelivery>> Connection and attempt to selected serving address */
    private array $pendingPageDeliveries = [];

    /** Scalar address and lifetime index; the original ledger above keeps sole payload ownership. */
    private ?PendingPageIndex $pendingPageIndex = null;

    /** Sole local payload owner for blocked, released and active one-agent obligations. */
    private ?AgentSignalHolds $agentSignalHolds = null;

    /** Exact native base used only by this attachment's timers. */
    private ?EventLoop $eventLoop = null;

    /** @var ?Closure(Closure(SignalDispatch): Generator<int, void>): void Exact reader-interest observer */
    private ?Closure $readerInterestDeliveryBinding = null;

    /** @param SignalDispatchHost $host General master operations, unused until the first entry */
    public function __construct(private readonly SignalDispatchHost $host)
    {
        $this->placementSignalDeadlines = new WeakMap();
        $this->placementRefusals = new PlacementProofMap();
        $this->placementRefusalCleanup = new PeerCleanup();
    }

    /** @return ?SignalDispatchState Current progress without creating or rebinding it */
    public function retainedState(): ?SignalDispatchState
    {
        return $this->signalDispatchState;
    }

    /** @throws Throwable First disposal failure, after independent retained lifetimes have cleared */
    public function discardState(): void
    {
        try {
            $this->signalDispatchState?->discard();
        } finally {
            $this->signalDispatchState = null;
        }
    }

    /** @return bool Whether the captured final browser boundary has finished accounting */
    public function isBrowserPrefixComplete(): bool
    {
        return $this->signalDispatchState?->browsers?->complete ?? false;
    }

    /**
     * @param ?WorkerServer $workers Original worker transport
     * @param ?WebSocketServer $browsers Original browser transport
     * @param ?CommandServer $commands Original command transport
     * @param ?HttpServer $http Original HTTP transport
     * @param ?PeerServer $peers Original peer transport
     * @param bool $shuttingDown Whether the master has begun shutdown
     * @throws Throwable When the guarded portion or its accounting fails
     */
    public function dispatch(?WorkerServer $workers, ?WebSocketServer $browsers, ?CommandServer $commands,
        ?HttpServer $http, ?PeerServer $peers, bool $shuttingDown): void
    {
        $this->dispatching = true;
        try {
            if ($this->placementRefusalCleanup->hasPending()) {
                $this->placementRefusalCleanup->advance();
            }
            $this->captureSignalDispatchPrefixes($workers, $shuttingDown);
            $this->drainSignals($workers, $browsers, $commands, $http, $peers);
        } finally {
            try {
                $this->host->afterSignalDispatch();
            } finally {
                $this->dispatching = false;
            }
        }
        $state = $this->signalDispatchState();
        if ($state->stop?->isReadyForAccounting()) {
            $state->stop->completeAfterAccounting();
            $state->stop->workerServer->completeStopDispatch($state->stop->workerGeneration, []);
        }
        if ($state->browsers?->isReadyForAccounting()) {
            $state->browsers->completeAfterAccounting();
        }
    }

    /**
     * @param SignalDispatch $effect Newly enqueued root or cleanup eligible for inline progress
     * @throws Throwable When the original bounded portion fails
     */
    public function advanceInitialSignalEffect(SignalDispatch $effect): void
    {
        $state = $this->signalDispatchState();
        if ($this->dispatching || $this->runningPortion !== null) {
            return;
        }
        if (key($state->causalEffects) === $effect->effectId) {
            for ($step = 0; $step < self::AGENT_REPORT_STEPS_PER_PORTION && isset($state->effects[$effect->effectId]); $step++) {
                $this->advanceSignalEffect($effect->effectId);
            }
        }
    }

    /**
     * Advance original FIFO and physical continuations; completed payload locals end before accounting.
     *
     * @param ?WorkerServer $workerServer Original worker transport
     * @param ?WebSocketServer $webSocketServer Original browser transport
     * @param ?CommandServer $commandServer Original command transport
     * @param ?HttpServer $httpServer Original HTTP transport
     * @param ?PeerServer $peerServer Original peer transport
     * @throws InvalidArgumentException When a queued signal cannot be named
     * @throws EnvException When destination configuration is invalid
     * @throws ClusterConfigurationException When a node-addressed destination cannot resolve its node
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    private function drainSignals(
        ?WorkerServer $workerServer, ?WebSocketServer $webSocketServer, ?CommandServer $commandServer,
        ?HttpServer $httpServer, ?PeerServer $peerServer,
    ): void
    {
        if ($workerServer === null) {
            $state = $this->signalDispatchState();
            for ($step = 0; $step < self::SIGNAL_DISPATCH_STEPS_PER_PORTION; $step++) {
                if ($step % self::SIGNAL_DISPATCH_SCHEDULING_GROUP_STEPS === 0 && ($state->stop?->hasRunnableValidation() ?? false)) {
                    $state->stop?->advanceValidation($this->agentSignalHolds(), key($state->identities),
                        key($state->peers), key($state->effects));
                    continue;
                }
                if ($step % self::SIGNAL_DISPATCH_SCHEDULING_GROUP_STEPS === 1 && ($state->browsers?->hasRunnableValidation() ?? false)) {
                    $state->browsers?->advanceValidation($this->agentSignalHolds(), key($state->identities),
                    key($state->peers), key($state->effects));
                    continue;
                }
                switch ($this->selectSignalService(false)) {
                    case self::SIGNAL_ORDINARY_SERVICE:
                        if ($state->active !== null) {
                            $this->advanceSignalDelivery($state->active);
                        } else {
                            $peerId = key($state->peers);
                            $state->active = $state->peers[$peerId];
                            unset($state->peers[$peerId]);
                            $this->trackSignalDispatch($state->active);
                        }
                        break;
                    case self::SIGNAL_CANCELLATION_SERVICE:
                        $this->settleCommandCancellation($this->readyCommandCancellationId());
                        break;
                    case self::SIGNAL_EFFECT_SERVICE:
                        $this->advanceSignalEffect(key($state->effects));
                        break;
                }
            }
            return;
        }
        $state = $this->signalDispatchState();
        for ($step = 0; $step < self::SIGNAL_DISPATCH_STEPS_PER_PORTION; $step++) {
            // A fixed share keeps finite validation progressing under continuous later intake.
            if ($step % self::SIGNAL_DISPATCH_SCHEDULING_GROUP_STEPS === 0 && ($state->stop?->hasRunnableValidation() ?? false)) {
                $state->stop?->advanceValidation($this->agentSignalHolds(), key($state->identities), key($state->peers), key($state->effects));
                continue;
            }
            if ($step % self::SIGNAL_DISPATCH_SCHEDULING_GROUP_STEPS === 1 && ($state->browsers?->hasRunnableValidation() ?? false)) {
                $state->browsers?->advanceValidation($this->agentSignalHolds(), key($state->identities),
                    key($state->peers), key($state->effects));
                continue;
            }
            if ($step % self::SIGNAL_DISPATCH_SCHEDULING_GROUP_STEPS === 2
                && ($state->agentProbe !== null || $state->agentDiscoveries !== [])) {
                if ($state->agentProbe === null) {
                    $key = key($state->agentDiscoveries);
                    $state->agentProbe = $state->agentDiscoveries[$key]();
                    unset($state->agentDiscoveries[$key]);
                }
                $this->advanceSignalDiscovery($state->agentProbe);
                continue;
            }
            if ($step % self::SIGNAL_DISPATCH_SCHEDULING_GROUP_STEPS === 3
                && ($state->identityProbe !== null || $state->identityDiscoveries !== [])) {
                if ($state->identityProbe === null) {
                    $key = key($state->identityDiscoveries);
                    $state->identityProbe = $state->identityDiscoveries[$key];
                    unset($state->identityDiscoveries[$key]);
                }
                $this->advanceSignalDiscovery($state->identityProbe);
                continue;
            }
            switch ($this->selectSignalService(true)) {
                case self::SIGNAL_RELEASE_SERVICE:
                    $this->advanceReleasedSignal($workerServer, $peerServer);
                    break;
                case self::SIGNAL_ORDINARY_SERVICE:
                    $this->advanceOrdinarySignal($workerServer, $webSocketServer, $commandServer, $httpServer, $peerServer);
                    break;
                case self::SIGNAL_CANCELLATION_SERVICE:
                    $this->settleCommandCancellation($this->readyCommandCancellationId());
                    break;
                case self::SIGNAL_EFFECT_SERVICE:
                    $this->advanceSignalEffect(key($state->effects));
                    break;
            }
        }
    }

    /**
     * Ready categories rotate after each actual step, including failures. Empty categories
     * donate their share; none can grow the wait ahead of another category's next step.
     *
     * @param bool $withWorkers Whether ordinary intake and one-agent releases can be served
     * @return ?int Next nonempty service, absent when only parked work remains
     */
    private function selectSignalService(bool $withWorkers): ?int
    {
        $state = $this->signalDispatchState();
        for ($candidate = 0; $candidate < self::SIGNAL_SERVICE_COUNT; $candidate++) {
            $service = $state->nextService;
            $state->nextService = ($service + 1) % self::SIGNAL_SERVICE_COUNT;
            $ready = match ($service) {
                self::SIGNAL_RELEASE_SERVICE => $withWorkers && ($state->released !== null || $state->suspendedReleases !== []
                    || $this->agentSignalHolds()->hasReleased()),
                self::SIGNAL_ORDINARY_SERVICE => $state->active !== null || $state->peers !== []
                    || ($withWorkers && ($state->identities !== [] || $state->retired !== [] || $state->intake->hasQueuedSignals())),
                self::SIGNAL_CANCELLATION_SERVICE => $this->readyCommandCancellationId() !== null,
                self::SIGNAL_EFFECT_SERVICE => $state->effects !== [],
            };
            if ($ready) {
                return $service;
            }
        }
        return null;
    }

    /**
     * @param WorkerServer $workerServer Original worker transport
     * @param ?PeerServer $peerServer Original peer transport
     * @throws Throwable When a selected hold, predecessor or delivery fails
     */
    private function advanceReleasedSignal(WorkerServer $workerServer, ?PeerServer $peerServer): void
    {
        $state = $this->signalDispatchState();
        if ($state->released?->preemptHoldId !== null) {
            $holdId = $state->released->preemptHoldId;
            $state->released->preemptHoldId = null;
            $hold = $this->agentSignalHolds()->get($holdId);
            if ($hold !== null && $this->agentSignalHolds()->isCanceled($hold)) {
                $this->agentSignalHolds()->settle($holdId);
            } elseif ($hold?->released) {
                $state->suspendedReleases[] = $state->released->heldId;
                $state->released = $this->createReleasedAgentDispatch($hold, $workerServer, $peerServer);
                $this->agentSignalHolds()->begin($holdId, $state->released);
            }
            unset($hold);
            return;
        }
        if ($state->released === null && $state->suspendedReleases !== []) {
            $state->released = $this->agentSignalHolds()->get(array_pop($state->suspendedReleases))?->dispatch;
            return;
        }
        if ($state->released === null && ($holdId = $this->agentSignalHolds()->firstReleasedId()) !== null) {
            $hold = $this->agentSignalHolds()->get($holdId);
            if ($this->agentSignalHolds()->isCanceled($hold)) {
                $this->agentSignalHolds()->settle($holdId);
                unset($hold);
                return;
            }
            $state->released = $this->createReleasedAgentDispatch($hold, $workerServer, $peerServer);
            $this->agentSignalHolds()->begin($holdId, $state->released);
            unset($hold);
            return;
        }
        if ($state->released !== null) {
            $this->advanceSignalDelivery($state->released);
        }
    }

    /**
     * Active ordinary work retains its whole cursor. A discovered same-agent predecessor
     * settles through the existing release slot before this cursor may resume.
     *
     * @param WorkerServer $workerServer Original worker transport
     * @param ?WebSocketServer $webSocketServer Original browser transport
     * @param ?CommandServer $commandServer Original command transport
     * @param ?HttpServer $httpServer Original HTTP transport
     * @param ?PeerServer $peerServer Original peer transport
     * @throws Throwable When an original admission, predecessor or delivery fails
     */
    private function advanceOrdinarySignal(WorkerServer $workerServer, ?WebSocketServer $webSocketServer,
        ?CommandServer $commandServer, ?HttpServer $httpServer, ?PeerServer $peerServer): void
    {
        $state = $this->signalDispatchState();
        if ($state->active !== null) {
            $predecessor = $state->active->preemptHoldId === null ? null : $this->agentSignalHolds()->get($state->active->preemptHoldId);
            if ($predecessor !== null && !$predecessor->isParked()) {
                unset($predecessor);
                $this->advanceReleasedSignal($workerServer, $peerServer);
                return;
            }
            unset($predecessor);
            $state->active->preemptHoldId = null;
            $this->advanceSignalDelivery($state->active);
            return;
        }
        $admission = $this->selectSignalAdmission();
        if ($admission === self::SIGNAL_IDENTITY_ADMISSION) {
            $identityId = key($state->identities);
            $identity = $this->identitySignals()->releasedEntry($identityId);
            if ($identity === null || $this->identitySignals()->isCanceled($identity)) {
                if ($identity !== null) {
                    $this->identitySignals()->settle($identity->id);
                } else {
                    unset($state->identities[$identityId]);
                    $state->stop?->noteIdentitySettled($identityId);
                    $state->browsers?->noteIdentitySettled($identityId);
                }
                unset($identity);
                return;
            }
            $signal = $state->identities[$identityId];
            $this->identitySignals()->settle($identity->id);
            unset($identity);
            $state->active = $this->createSignalDispatch($signal, true, $workerServer, $webSocketServer,
                $commandServer, $httpServer, $peerServer);
            $state->active->identityReleaseId = $identityId;
        } elseif ($admission === self::SIGNAL_PEER_ADMISSION) {
            $peerId = key($state->peers);
            $state->active = $state->peers[$peerId];
            unset($state->peers[$peerId]);
        } elseif (($intakeId = key($state->retired)) !== null) {
            $intake = $state->retired[$intakeId];
            if (!$intake->hasQueuedSignals()) {
                unset($state->retired[$intakeId]);
                return;
            }
            $state->active = $this->admitSignalInput($intake, $workerServer, $webSocketServer,
                $commandServer, $httpServer, $peerServer);
        } elseif ($state->intake->hasQueuedSignals()) {
            $state->active = $this->admitSignalInput($state->intake, $workerServer, $webSocketServer,
                $commandServer, $httpServer, $peerServer);
        }
        $this->trackSignalDispatch($state->active);
        unset($signal, $intake);
    }

    /**
     * Admission rotates between ready identity, peer and original input FIFOs. An active
     * lifetime finishes before another is admitted; each FIFO keeps its original head.
     *
     * @return int Selected ready queue; callers establish that ordinary work is available
     * @throws LogicException When no ordinary queue is ready
     */
    private function selectSignalAdmission(): int
    {
        $state = $this->signalDispatchState();
        for ($candidate = 0; $candidate < self::SIGNAL_ADMISSION_COUNT; $candidate++) {
            $admission = $state->nextAdmission;
            $state->nextAdmission = ($admission + 1) % self::SIGNAL_ADMISSION_COUNT;
            $ready = match ($admission) {
                self::SIGNAL_IDENTITY_ADMISSION => $state->identities !== [],
                self::SIGNAL_PEER_ADMISSION => $state->peers !== [],
                self::SIGNAL_INPUT_ADMISSION => $state->retired !== [] || $state->intake->hasQueuedSignals(),
            };
            if ($ready) {
                return $admission;
            }
        }
        throw new LogicException('No ordinary signal admission is ready');
    }

    /** @return SignalDispatchState Exact original intake and retained guarded progress */
    public function signalDispatchState(): SignalDispatchState
    {
        Hilos::$sr->setSubscriptionCleanup($this->deliveryCleanup());
        $state = $this->signalDispatchState ??= new SignalDispatchState(Hilos::$sr);
        if ($state->intake->router !== Hilos::$sr) {
            $state->intake->retire();
            $state->retiredRemaining += $state->intake->getWatermark() - $state->intake->consumed;
            $state->retired[$state->intake->id] = $state->intake;
            $state->intake = new SignalDispatchIntake(++$state->intakeSequence, Hilos::$sr);
        }
        $this->bindSignalDispatchRouter();
        return $state;
    }

    /**
     * @param SignalDispatchIntake $intake Original consuming router API and its finite position
     * @param WorkerServer $workers Worker transport
     * @param ?WebSocketServer $browsers Browser transport
     * @param ?CommandServer $commands Command transport
     * @param ?HttpServer $http HTTP transport
     * @param ?PeerServer $peers Peer transport
     * @return SignalDispatch Original admitted lifetime
     */
    private function admitSignalInput(SignalDispatchIntake $intake, WorkerServer $workers, ?WebSocketServer $browsers,
        ?CommandServer $commands, ?HttpServer $http, ?PeerServer $peers): SignalDispatch
    {
        $state = $this->signalDispatchState();
        $wasRetired = $intake !== $state->intake;
        $signal = $intake->consumeSignal();
        $state->admissionSequence++;
        if ($wasRetired) {
            $state->retiredRemaining--;
        }
        $dispatch = $signal instanceof LocalClientSignalBatch
            ? new SignalDispatch(null, fn(SignalDispatch $dispatch): Generator =>
                $this->localClientSignalDelivery($dispatch, $signal), cleanup: $this->signalDeliveryCleanup())
            : $this->createSignalDispatch($signal, false, $workers, $browsers, $commands, $http, $peers);
        $dispatch->intakeId = $intake->id;
        $dispatch->inputPosition = $intake->consumed;
        $payload = $signal instanceof SignalDTO ? $signal->data : null;
        if (($payload instanceof CommandRequestDTO || $payload instanceof HttpRequestDTO)
            && ($state->abandonedCommands[$payload->correlationId]->inputTail ?? 0) >= $state->admissionSequence) {
            $dispatch->cancel();
        }
        return $dispatch;
    }

    /**
     * @param SignalDispatch $dispatch Newly admitted ordinary, identity or peer lifetime
     */
    private function trackSignalDispatch(SignalDispatch $dispatch): void
    {
        $state = $this->signalDispatchState();
        if ($state->stop?->track($dispatch)) {
            $dispatch->stopPrefixId = $state->stop->id;
        }
        if ($state->browsers?->track($dispatch)) {
            $dispatch->browserPrefixId = $state->browsers->id;
        }
    }

    /**
     * Later independent effects cannot extend a selected delivery's prerequisites. Descendants
     * retain their causal family; reaching one still drains every older head in the same FIFO.
     *
     * @param ?SignalDispatch $dispatch Selected original or one-agent lifetime
     * @throws Throwable When a prerequisite or delivery fails under the existing manager guard
     */
    private function advanceSignalDelivery(?SignalDispatch &$dispatch): void
    {
        $state = $this->signalDispatchState();
        $dispatch->effectCohortWatermark ??= $state->effectCohortSequence;
        $first = $state->effectCohorts->successor(null);
        if (($first !== null && $first <= $dispatch->effectCohortWatermark)
            || ($dispatch->effectCohortId !== null && isset($state->effectCohortCounts[$dispatch->effectCohortId]))) {
            $effectId = key($state->causalEffects);
            if ($effectId !== null) {
                $this->advanceSignalEffect($effectId);
                return;
            }
        }
        $this->advanceOwnedSignal($dispatch);
    }

    /**
     * @param ?SignalDispatch $dispatch Actual retained owner slot, cleared before receipt accounting
     * @throws Throwable When an ordinary delivery fails under the existing manager guard
     */
    private function advanceOwnedSignal(?SignalDispatch &$dispatch): void
    {
        try {
            $this->runSignalPortion($dispatch, 1);
        } catch (Throwable $failure) {
            $dispatch->peerReply?->refuse(DeliveryRefusalReason::HandlerFailed);
            if ($dispatch->peerApplyContext !== null) {
                Logger::warning("Failed to apply peer {$dispatch->peerApplyContext}: {$failure->getMessage()}");
            } elseif ($dispatch->peerReply !== null) {
                Logger::warning("Failed to release peer agent signal: {$failure->getMessage()}");
            } elseif ($dispatch->peerOrigin !== null) {
                Logger::warning("Failed to fan out peer client signal from node '{$dispatch->peerOrigin}': {$failure->getMessage()}");
            } else {
                throw $failure;
            }
        } finally {
            if (!$dispatch->hasWork()) {
                $state = $this->signalDispatchState();
                $state->stop?->settle($dispatch);
                $state->browsers?->settle($dispatch);
                if ($dispatch->heldId !== null) {
                    $hold = $this->agentSignalHolds()->get($dispatch->heldId);
                    if ($hold?->dispatch === $dispatch) {
                        $this->agentSignalHolds()->settle($dispatch->heldId);
                    } elseif (isset($hold->reparkedReleases[$dispatch])) {
                        unset($hold->reparkedReleases[$dispatch]);
                    }
                }
                $dispatch = null;
            }
        }
    }

    /**
     * @param ?Generator<int, void> $probe Finite fact or deadline discovery, runnable until its cohort ends
     * @throws EnvException When the running probe reads invalid placement configuration
     * @throws EventLoopException When discovery encounters a transport or native poll failure
     */
    private function advanceSignalDiscovery(?Generator &$probe): void
    {
        if ($probe->valid()) {
            $probe->next();
        }
        if (!$probe->valid()) {
            $probe = null;
        }
    }

    /**
     * Capture each exact owner/generation and the independent final-browser boundary once.
     *
     * @param ?WorkerServer $workers Original worker transport
     * @param bool $shuttingDown Whether the master has begun shutdown
     * @throws LogicException When a new prefix cannot capture its original intake
     */
    public function captureSignalDispatchPrefixes(?WorkerServer $workers, bool $shuttingDown): void
    {
        $state = $this->signalDispatchState();
        $generation = $workers?->pendingStopDispatch();
        if ($generation !== null && ($state->stop?->workerServer !== $workers || $state->stop?->workerGeneration !== $generation)) {
            $state->stop = $this->newSignalDispatchPrefix($workers, $generation);
        }
        if ($state->browsers === null && $shuttingDown && ($workers === null || $workers->isReadyToShutdown())) {
            $state->browsers = $this->newSignalDispatchPrefix();
        }
    }

    /**
     * @param ?WorkerServer $workers Exact worker stop owner, absent for the independent browser boundary
     * @param ?int $generation Its captured stop generation
     * @return SignalDispatchPrefix Finite metadata debt, including already active physical work
     * @throws LogicException When a prefix cannot capture its original intake
     */
    public function newSignalDispatchPrefix(?WorkerServer $workers = null, ?int $generation = null): SignalDispatchPrefix
    {
        $state = $this->signalDispatchState();
        $prefix = new SignalDispatchPrefix(++$state->prefixSequence, $state->intake, $state->retired,
            $this->agentSignalHolds()->getWatermark(), $state->identitySequence, $state->peerSequence, $workers, $generation,
            $state->effectSequence);
        if ($state->active !== null) {
            $prefix->captureActive($state->active);
            if ($workers !== null) {
                $state->active->stopPrefixId = $prefix->id;
            } else {
                $state->active->browserPrefixId = $prefix->id;
            }
        }
        return $prefix;
    }

    /**
     * @param ?WorkerServer $workers Current worker transport
     * @return bool Actual ready continuations, excluding parked occupancy and retirement
     */
    public function hasRunnableSignalDispatch(?WorkerServer $workers): bool
    {
        $state = $this->signalDispatchState();
        $generation = $workers?->pendingStopDispatch();
        return $state->active !== null || $state->peers !== [] || $state->effects !== []
            || $this->placementRefusalCleanup->hasPending()
            || $this->readyCommandCancellationId() !== null
            || ($workers !== null && ($state->identityProbe !== null || $state->identityDiscoveries !== []))
            || ($workers !== null && ($state->agentProbe !== null || $state->agentDiscoveries !== []))
            || ($workers !== null && ($state->released !== null || $state->suspendedReleases !== [] || $this->agentSignalHolds()->hasReleased()
                || $state->identities !== [] || $state->retired !== [] || $state->intake->hasQueuedSignals()))
            || ($state->stop?->hasRunnableValidation() ?? false)
            || ($state->browsers?->hasRunnableValidation() ?? false)
            || ($generation !== null && ($state->stop?->workerServer !== $workers || $state->stop?->workerGeneration !== $generation));
    }

    /** @return ?int Oldest finite caller cancellation ready to forget, excluding unconsumed input */
    private function readyCommandCancellationId(): ?int
    {
        $state = $this->signalDispatchState;
        $id = $state === null ? null : key($state->commandCancellations);
        return $id !== null && $state->commandCancellations[$id]->holdsComplete
            && $state->admissionSequence >= $state->commandCancellations[$id]->inputTail ? $id : null;
    }

    /** @param int $id Exact completed cancellation generation */
    private function settleCommandCancellation(int $id): void
    {
        $state = $this->signalDispatchState();
        $cancellation = $state->commandCancellations[$id];
        unset($state->commandCancellations[$id]);
        if (($state->abandonedCommands[$cancellation->correlationId] ?? null) === $cancellation) {
            unset($state->abandonedCommands[$cancellation->correlationId]);
        }
    }

    /**
     * Keeps a report's original finite cohort before later destination delivery.
     *
     * @param Closure(SignalDispatch): Generator<int, void> $work Report bookkeeping and its ordered final effects
     * @param ?SignalDispatch $origin Explicit causal owner; null starts an independent root
     * @param ?string $peerApplyContext Original peer apply warning context, inherited only by its cleanup effects
     * @param ?RtReplicaConfirmation $rtConfirmation Original RT receipt interval, absent for other lifecycle work
     * @param bool $workerLifecycle Whether a synchronous worker fact inherits the executing portion
     * @return SignalDispatch Newly queued effect, eligible for a separate bounded initial portion
     */
    public function queueSignalEffect(
        Closure $work,
        ?SignalDispatch $origin,
        ?string $peerApplyContext = null,
        ?RtReplicaConfirmation $rtConfirmation = null,
        bool $workerLifecycle = false,
    ): SignalDispatch {
        $state = $this->signalDispatchState();
        if ($workerLifecycle) {
            $origin ??= $this->runningPortion;
        }
        $effect = new SignalDispatch(null, $work, cleanup: $this->signalDeliveryCleanup());
        $effect->peerApplyContext = $peerApplyContext ?? $origin?->peerApplyContext;
        $effect->rtConfirmation = $rtConfirmation;
        $this->inheritEffectPrefixes($state, $effect, $origin);
        $cohortId = $origin?->effectCohortId;
        if ($cohortId === null || !isset($state->effectCohortCounts[$cohortId])) {
            $cohortId = ++$state->effectCohortSequence;
            $state->effectCohorts->add($cohortId);
        }
        if ($origin !== null && ($origin->effectId === null || isset($state->causalEffects[$origin->effectId]))) {
            $origin->effectCohortId = $cohortId;
        }
        $effect->effectCohortId = $cohortId;
        $state->effectCohortCounts[$cohortId] = ($state->effectCohortCounts[$cohortId] ?? 0) + 1;
        $this->registerSignalEffect($state, $effect);
        $state->causalEffects[$effect->effectId] = true;
        return $effect;
    }

    /**
     * @param SignalDispatchState $state Guarded stop and browser boundaries
     * @param SignalDispatch $effect Synchronously admitted child
     * @param ?SignalDispatch $origin Exact parent, absent on a transport callback outside dispatch
     */
    private function inheritEffectPrefixes(SignalDispatchState $state, SignalDispatch $effect, ?SignalDispatch $origin): void
    {
        $hold = $origin?->heldId === null ? null : $this->agentSignalHolds()->get($origin->heldId);
        $effect->stopPrefixId = $origin?->stopPrefixId;
        $effect->browserPrefixId = $origin?->browserPrefixId;
        if ($origin !== null) {
            if ($state->stop !== null && ($state->stop->includesDispatch($origin) || ($hold !== null && $state->stop->includesHold($hold)))) {
                $effect->stopPrefixId = $state->stop->id;
            }
            if ($state->browsers !== null && ($state->browsers->includesDispatch($origin)
                || ($hold !== null && $state->browsers->includesHold($hold)))) {
                $effect->browserPrefixId = $state->browsers->id;
            }
        }
    }

    /**
     * @param SignalDispatchState $state This master's guarded queues
     * @param SignalDispatch $effect Finite work included in the stop and browser prefixes
     */
    private function registerSignalEffect(SignalDispatchState $state, SignalDispatch $effect): void
    {
        $effect->effectId = ++$state->effectSequence;
        $state->effects[$effect->effectId] = $effect;
        $this->trackSignalDispatch($effect);
    }

    /**
     * @param int $id Head finite lifecycle cohort
     * @throws Throwable When the retained effect or its terminal cleanup fails
     */
    private function advanceSignalEffect(int $id): void
    {
        $state = $this->signalDispatchState();
        $cohortId = $state->effects[$id]->effectCohortId;
        $this->trackSignalDispatch($state->effects[$id]);
        try {
            $this->advanceOwnedSignal($state->effects[$id]);
        } finally {
            if ($state->effects[$id] === null) {
                unset($state->effects[$id], $state->causalEffects[$id]);
                if ($cohortId !== null && --$state->effectCohortCounts[$cohortId] === 0) {
                    unset($state->effectCohortCounts[$cohortId]);
                    $state->effectCohorts->remove($cohortId);
                }
            }
        }
    }

    /**
     * Transfers completion ownership before removing a qualifying captured wait. A report
     * received after capture cannot make its earlier held destination disappear from the debt.
     *
     * @param ?SignalDispatch $effect Original effect receiving the obligation
     * @param AgentSignalHold $hold Original pending destination
     */
    public function captureSignalEffectHold(?SignalDispatch $effect, AgentSignalHold $hold): void
    {
        if ($effect?->effectId === null) {
            return;
        }
        $state = $this->signalDispatchState();
        if ($state->stop !== null && !$state->stop->complete && $state->stop->includesHold($hold)) {
            $effect->stopPrefixId = $state->stop->id;
            $state->stop->captureActive($effect);
        }
        if ($state->browsers !== null && !$state->browsers->complete && $state->browsers->includesHold($hold)) {
            $effect->browserPrefixId = $state->browsers->id;
            $state->browsers->captureActive($effect);
        }
    }

    /**
     * The guarded owner retains this lifetime until its one-time terminal phase finishes.
     *
     * @param SignalDTO $signal Original envelope
     * @param bool $wasParked Whether the identity wait already ended
     * @param WorkerServer $workerServer Owning worker server
     * @param ?WebSocketServer $webSocketServer Owning browser server
     * @param ?CommandServer $commandServer Console reply server
     * @param ?HttpServer $httpServer HTTP reply server
     * @param ?PeerServer $peerServer Peer transport of this node
     * @return SignalDispatch One signal's exact delivery lifetime
     */
    public function createSignalDispatch(
        SignalDTO $signal,
        bool $wasParked,
        WorkerServer $workerServer,
        ?WebSocketServer $webSocketServer,
        ?CommandServer $commandServer,
        ?HttpServer $httpServer,
        ?PeerServer $peerServer,
    ): SignalDispatch {
        $dispatch = new SignalDispatch($signal, fn(SignalDispatch $dispatch): Generator => $this->walkSignal(
            $dispatch, $wasParked, $workerServer, $webSocketServer, $commandServer, $httpServer, $peerServer,
        ), cleanup: $this->signalDeliveryCleanup());
        $dispatch->precedingHoldWatermark = $this->agentSignalHolds()->getWatermark();
        return $dispatch;
    }

    /**
     * Resolved local lookups are visible only to helpers executing this exact portion.
     * No current-dispatch context escapes a yield into other socket or manager work.
     *
     * @param SignalDispatch $dispatch Exact lifetime to advance
     * @param int $steps Maximum bounded steps
     * @throws Throwable When an existing delivery or terminal effect fails
     */
    public function runSignalPortion(SignalDispatch $dispatch, int $steps): void
    {
        $intake = $this->signalDispatchState?->intake;
        $before = $intake?->getWatermark();
        $hold = $dispatch->heldId === null ? null : $this->agentSignalHolds()->get($dispatch->heldId);
        $canceledHold = $hold !== null && $this->agentSignalHolds()->isCanceled($hold);
        if (!$canceledHold && $hold !== null && $this->agentSignalHolds()->awaitsWorkerLoss($hold)) {
            // A release may already be executing when its worker closes. The loss effect
            // owns its refusal and the transfer of its original stop and browser prefix debt.
            return;
        }
        $stop = $this->signalDispatchState?->stop;
        $stopOwned = $stop !== null && ($dispatch->stopPrefixId === $stop->id || ($hold !== null && $stop->includesHold($hold)));
        $browsers = $this->signalDispatchState?->browsers;
        $browserOwned = $browsers !== null && ($dispatch->browserPrefixId === $browsers->id || ($hold !== null && $browsers->includesHold($hold)));
        unset($hold);
        $previous = $this->runningPortion;
        $this->runningPortion = $dispatch;
        try {
            if ($canceledHold) {
                $dispatch->cancel();
            } elseif ($dispatch->groupOperation !== null && !$dispatch->groupOperation->isCurrent()) {
                $this->guardGroupOperation($dispatch);
            } elseif (!$this->host->mayContinueSignalDispatch($dispatch)) {
                $dispatch->cancel();
            } else {
                $dispatch->runPortion($steps);
            }
        } catch (Throwable $failure) {
            if ($stopOwned || ($stop?->includesDispatch($dispatch) ?? false)) {
                $stop->fail();
            }
            if ($browserOwned || ($browsers?->includesDispatch($dispatch) ?? false)) {
                $browsers->fail();
            }
            try {
                $dispatch->fail();
            } catch (Throwable) {
                // The original delivery failure remains the guard's failure after independent cleanup.
            }
            throw $failure;
        } finally {
            $this->runningPortion = $previous;
            if ($intake !== null && $before !== null && $intake->router === Hilos::$sr) {
                $last = $intake->getWatermark();
                if ($stopOwned || ($stop !== null && $dispatch->stopPrefixId === $stop->id)) {
                    $stop->addChildren($intake, $before + 1, $last);
                }
                if ($browserOwned || ($browsers !== null && $dispatch->browserPrefixId === $browsers->id)) {
                    $browsers->addChildren($intake, $before + 1, $last);
                }
            }
        }
    }

    /**
     * The final send door also runs inside nested peer and predecessor continuations.
     *
     * @param SignalDispatch $dispatch Exact original delivery being guarded
     * @throws Throwable When canceling the stale lifetime encounters a disposal failure
     */
    public function guardGroupOperation(SignalDispatch $dispatch): void
    {
        if ($dispatch->groupOperation !== null && !$dispatch->groupOperation->isCurrent()) {
            $dispatch->cancel();
        }
    }

    /**
     * Every phase is entered once; the generator retains only this signal's unfinished work.
     *
     * @param SignalDispatch $dispatch Exact lifetime being advanced
     * @param bool $wasParked Whether to skip an already completed identity wait
     * @param WorkerServer $workerServer Worker transport
     * @param ?WebSocketServer $webSocketServer Browser transport
     * @param ?CommandServer $commandServer Console reply transport
     * @param ?HttpServer $httpServer HTTP reply transport
     * @param ?PeerServer $peerServer Peer transport
     * @return Generator<int, void> Ordered phase and destination steps, starting with an effect-free yield
     * @throws InvalidArgumentException When an internally produced signal cannot be named
     * @throws EnvException When destination configuration is invalid
     * @throws ClusterConfigurationException When a named-node destination cannot resolve this node
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws Throwable When preparation, delivery or terminal cleanup fails
     */
    private function walkSignal(
        SignalDispatch $dispatch,
        bool $wasParked,
        WorkerServer $workerServer,
        ?WebSocketServer $webSocketServer,
        ?CommandServer $commandServer,
        ?HttpServer $httpServer,
        ?PeerServer $peerServer,
    ): Generator {
        yield;
        $signal = $dispatch->getSignal();
        if ($signal === null || Hilos::$sr->isSignalApplicable($signal) === false) {
            return;
        }
        yield from $this->host->resolveSignalClient($dispatch, $webSocketServer);
        if ((yield from $this->host->prepareSignalDispatch(
            $dispatch, $wasParked, $workerServer, $webSocketServer, $peerServer,
        )) === SignalDispatchPhase::Terminal) {
            return;
        }
        $signal = $dispatch->getSignal();
        $dispatch->phase = SignalDispatchPhase::Destinations;
        $dispatch->destinations = Hilos::$sr->destinationCandidates($signal);
        yield;
        $this->host->beginSignalDestinations($dispatch);

        // Prepare application JSON lazily, once for the signal's whole local fan-out.
        $hasDestination = false;
        foreach ($dispatch->destinations as $destination) {
            if ($dispatch->skip) {
                break;
            }
            if ($destination === null) {
                yield;
                continue;
            }
            $hasDestination = true;
            $dispatch->physical = $this->walkSignalDestination($dispatch, $destination, $workerServer,
                $webSocketServer, $commandServer, $httpServer, $peerServer);
            yield from $dispatch->physical;
            if (!$dispatch->hasWork()) {
                return;
            }
            $dispatch->physical = null;
        }
        $dispatch->destinations = null;
        $this->host->finishUnservedSignal($dispatch, $hasDestination);

        $dispatch->phase = SignalDispatchPhase::Terminal;
        yield;
        yield from $this->host->finishSignalDispatch($dispatch, $workerServer);
    }

    /**
     * Addresses one destination once; its nested physical walk retains the prepared frame.
     *
     * @param SignalDispatch $dispatch Original signal's lifetime
     * @param Destination $destination One resolved target
     * @param WorkerServer $workerServer Worker transport
     * @param ?WebSocketServer $webSocketServer Browser transport
     * @param ?CommandServer $commandServer Console reply transport
     * @param ?HttpServer $httpServer HTTP reply transport
     * @param ?PeerServer $peerServer Peer transport
     * @return Generator<int, void> Effect-free destination boundary followed by physical visits
     * @throws InvalidArgumentException When an internally produced refusal cannot be named
     * @throws EnvException When agent placement configuration is invalid
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws Throwable When physical delivery or predecessor cleanup fails
     */
    private function walkSignalDestination(
        SignalDispatch $dispatch,
        Destination $destination,
        WorkerServer $workerServer,
        ?WebSocketServer $webSocketServer,
        ?CommandServer $commandServer,
        ?HttpServer $httpServer,
        ?PeerServer $peerServer,
    ): Generator {
        yield;
        $signal = $dispatch->getSignal();
        if ($signal === null) {
            return;
        }
        $signalName = $signal->signalName->getName();
        $signalType = $signal->signalType->getType();

        if ($destination instanceof WebSocketDestination || $destination instanceof AllClientsDestination
            || $destination instanceof SessionClientsDestination) {
            if ($webSocketServer !== null) {
                yield from $this->host->deliverSignalClient($dispatch, $webSocketServer, $destination);
            }
            return;
        }

        if ($destination instanceof AgentAddressedDestination) {
            // Counted as reached before anything is attempted, and in every case:
            // what the connection-close fan-out must not do twice is ADDRESS the same
            // agent, and a delivery that failed here has already been reported to the
            // browser by the branches below (HIL-745).
            $dispatch->agentsDelivered[] = $destination;

            // The delivery itself owes nobody an answer and asks for no placement - the
            // reactions to what it reports are this walk's, and the two callers that
            // reach the same agent from a subscription record have different ones.
            $outcome = yield from $this->agentDestinationDelivery($dispatch, $workerServer, $peerServer, $destination, $signal);
            switch ($outcome) {
                case AgentDeliveryOutcome::ShutdownSkipped:
                    $dispatch->peerReply?->notDelivered();
                    $dispatch->skip = true;
                    break;
                case AgentDeliveryOutcome::RemoteUnreachable:
                    // A subscription waiting on the answer is told, and so is an operator
                    // waiting on a command; anything else stays dropped with the line the
                    // delivery already wrote.
                    $this->host->answerSignalAgentOutcome($dispatch, $signal, $outcome, self::agentId($destination), false);
                    break;
                case AgentDeliveryOutcome::AddressUnknown:
                    // An agent that starts by being addressed is asked for first, so the
                    // address can come to exist (HIL-628), and this frame is held until the
                    // agent is up rather than dropped (HIL-629). The asker is answered when
                    // the wait ends - by the agent, or by the placement verdict that says
                    // nobody could host it (HIL-1041). There is no clock: a placement that
                    // takes longer than the old six seconds is still a placement, and a
                    // missing leader is waited out by asking again. The wait becomes a
                    // start-under-way wait the moment the agent turns up starting here.
                    // Held BEFORE the ask: on the leader the verdict of its own ask comes
                    // back in the same call stack, and it answers only frames already held.
                    $hold = $this->parkSignalAgent(
                        $dispatch, $signal, self::agentId($destination), $workerServer, true,
                    );
                    if ($hold === AgentDeliveryOutcome::Held) {
                        $this->host->requireSignalPlacement($dispatch, $destination->agentType, $destination->agentIndex);
                    }
                    break;
                case AgentDeliveryOutcome::StartRefused:
                    // The agent belongs here and did not come up; the node already wrote
                    // it down and told the project. The askers are answered as above, and
                    // the signal's other destinations go on: one agent costs only itself.
                    // No placement is asked for - the address is known, it is this node.
                    $this->host->answerSignalAgentOutcome($dispatch, $signal, $outcome, self::agentId($destination), false);
                    break;
                case AgentDeliveryOutcome::Held:
                    // The door held the frame for an agent coming up on this node; like
                    // any other one agent, it does not stop the other destinations.
                    break;
                case AgentDeliveryOutcome::HoldFull:
                case AgentDeliveryOutcome::Delivered:
                    break;
            }
        } elseif ($destination instanceof RemoteClientDestination) {
            yield from $this->remoteClientSignalDelivery($peerServer, $destination, $signal);
        } elseif ($destination instanceof RemoteFanoutDestination) {
            // Carry the fan-out to the rest of the cluster. This marker travels
            // ALONGSIDE the local destinations, not instead of them: the browsers of
            // this node are served by those, and the other nodes are served by this one
            // frame, which each of them expands against its own subscription registry.
            if ($peerServer === null) {
                Logger::error("Peer client fanout dropped: {$signalType}/{$signalName} - no peer server");
                return;
            }

            yield from $peerServer->clientFanoutDelivery($signal);
        } elseif ($destination instanceof CommandReplyDestination) {
            yield from $this->host->deliverSignalCommandReply($dispatch, $destination, $commandServer, $peerServer);
        } elseif ($destination instanceof RemoteHttpReplyDestination) {
            // The origin session can hold the reply across a cut while the browser waits.
            if ($peerServer === null) {
                Logger::error("Peer HTTP reply dropped: {$signalType}/{$signalName}"
                    . " -> node {$destination->nodeId} - no peer server");
                return;
            }

            $delivered = false;
            yield from $peerServer->addressedDelivery($destination->nodeId,
                function () use ($peerServer, $destination, $signal, &$delivered): void {
                    $delivered = $peerServer->sendHttpReplyToNode($destination->nodeId, $signal);
                });
            if (!$delivered) {
                Logger::warning("Peer HTTP reply dropped: {$signalType}/{$signalName}"
                    . " -> node {$destination->nodeId} - peer send refused");
            }
        } elseif ($destination instanceof HttpReplyDestination) {
            // Write the agent reply to the connection this node parked for it
            if ($httpServer === null) {
                return;
            }

            $reply = $signal->data;
            if ($reply instanceof HttpReplyDTO) {
                $httpServer->deliver($destination->correlationId, $reply);
            }
        } else {
            // Unknown destination type, skip
            Logger::error("Unknown destination type: " . get_class($destination) . " for signal: {$signalType}/{$signalName}");
        }
    }

    /**
     * The stop effect already owns the local attempt. Only the resolved remote socket may
     * decide whether its exact token still authorizes a page recovery.
     *
     * @param ?PeerServer $peerServer Peer transport of the serving master
     * @param SignalDTO $signal Addressed page recovery control
     * @param string $acceptKey Connection that admitted the attempt
     * @param string $deliveryId Its original socket token
     * @return Generator<int, void> Existing routing and one bounded peer delivery
     * @throws EnvException When destination placement reads invalid cluster configuration
     * @throws ClusterConfigurationException When a named-node route cannot read its local node
     * @throws InvalidArgumentException When a moderation kind directory is malformed
     * @throws PeerTransportException When the recovery metadata is invalid for the signal
     */
    public function terminalPageRecoveryDelivery(?PeerServer $peerServer, SignalDTO $signal, string $acceptKey, string $deliveryId): Generator
    {
        foreach (Hilos::$sr->destinationCandidates($signal) as $destination) {
            if ($destination instanceof RemoteClientDestination && $destination->acceptKey === $acceptKey) {
                yield from $this->remoteClientSignalDelivery($peerServer, $destination, $signal, $deliveryId);
                return;
            }
            yield;
        }
    }

    /**
     * @param ?PeerServer $peerServer Peer transport of this master
     * @param RemoteClientDestination $destination Resolved socket address
     * @param SignalDTO $signal Addressed application signal
     * @param ?string $pageRecoveryDeliveryId Original socket token for terminal recovery
     * @return Generator<int, void> Bounded route lookup and one addressed send
     * @throws PeerTransportException When the recovery metadata is invalid for the signal
     */
    private function remoteClientSignalDelivery(
        ?PeerServer $peerServer, RemoteClientDestination $destination, SignalDTO $signal, ?string $pageRecoveryDeliveryId = null,
    ): Generator {
        $address = $signal->signalType->getType() . '/' . $signal->signalName->getName()
            . " -> node {$destination->nodeId} client {$destination->acceptKey}";
        if ($peerServer === null) {
            Logger::error("Peer client signal dropped: {$address} - no peer server");
            return;
        }

        $delivered = false;
        $abandoned = false;
        yield from $peerServer->addressedDelivery($destination->nodeId, function () use (
            $peerServer, $destination, $signal, $pageRecoveryDeliveryId, &$delivered, &$abandoned,
        ): void {
            if ($destination->original !== null && !Hilos::$sr->isCurrentClientDestination($destination->original)) {
                $abandoned = true;
                return;
            }
            $delivered = $peerServer->sendSignalToClientNode($destination->nodeId, $destination->acceptKey, $signal, $pageRecoveryDeliveryId);
        });
        if (!$delivered && !$abandoned) {
            Logger::warning("Peer client signal dropped: {$address} - peer send refused");
        }
    }

    /**
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param WorkerServer $workerServer Worker transport
     * @param ?AgentSignalMesh $peerServer Peer transport
     * @param AgentAddressedDestination $destination One named agent
     * @param SignalDTO $signal Original envelope
     * @return Generator<int, void, void, AgentDeliveryOutcome> One existing delivery attempt and its domain outcome
     * @throws EnvException When delivery reads invalid cluster configuration
     * @throws Throwable When the delivery hook or predecessor cleanup fails
     */
    public function agentDestinationDelivery(
        SignalDispatch $dispatch,
        WorkerServer $workerServer,
        ?AgentSignalMesh $peerServer,
        AgentAddressedDestination $destination,
        SignalDTO $signal,
    ): Generator {
        yield;
        yield from $this->agentSignalPredecessors($dispatch, $workerServer, $destination);
        if (!$dispatch->hasWork() || !Hilos::$sr->isSignalApplicable($signal)) {
            return AgentDeliveryOutcome::Delivered;
        }
        $target = Hilos::$sr->isPlacementDestination($destination)
            ? new AgentDestination($destination->agentType, $destination->agentIndex) : null;
        if ($target !== null) {
            $destination = Hilos::$sr->placeAgentDestination($target);
        }
        while ($destination instanceof RemoteAgentDestination && $peerServer instanceof PeerServer) {
            $outcome = AgentDeliveryOutcome::Delivered;
            $next = null;
            yield from $peerServer->addressedDelivery($destination->nodeId, function () use (
                $dispatch, $workerServer, $peerServer, $destination, $signal, $target, &$next, &$outcome,
            ): void {
                if (!$dispatch->hasWork() || !Hilos::$sr->isSignalApplicable($signal)) {
                    return;
                }
                if ($target !== null) {
                    $current = Hilos::$sr->placeAgentDestination($target);
                    if (!$current instanceof RemoteAgentDestination || $current->nodeId !== $destination->nodeId) {
                        $next = $current;
                        return;
                    }
                }
                $outcome = $this->host->deliverSignalAgent($dispatch, $workerServer, $peerServer, $destination, $signal);
            });
            if ($next === null) {
                return $outcome;
            }
            $destination = $next;
        }
        return $this->host->deliverSignalAgent($dispatch, $workerServer, $peerServer, $destination, $signal);
    }

    /**
     * A bounded global discovery may not have reached an older wait yet. Visit that agent's
     * original predecessors before a newer addressed attempt; released priority runs between visits.
     *
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param WorkerServer $workerServer Existing placement/start owner
     * @param AgentAddressedDestination $destination Agent the newer attempt is addressing
     * @return Generator<int, void> Scalar predecessor probes, never the original signal's other destinations
     * @throws EnvException When existing placement configuration is invalid
     * @throws LogicException When a held obligation changes its addressee
     */
    private function agentSignalPredecessors(SignalDispatch $dispatch, WorkerServer $workerServer, AgentAddressedDestination $destination): Generator
    {
        $agentId = self::agentId($destination);
        if (isset($dispatch->predecessorsChecked[$agentId])) {
            return;
        }
        $dispatch->predecessorsChecked[$agentId] = true;
        $watermark = $dispatch->heldId !== null ? $dispatch->heldId - 1 : $dispatch->precedingHoldWatermark;
        $candidates = $this->agentSignalHolds()->agentCandidates($agentId, $watermark);
        yield from $this->probeAgentSignalHolds($workerServer, $candidates, $dispatch);
    }

    /**
     * The batch's original FIFO entry settles after all physical sends. Later input stays
     * behind it, and stop/browser prefixes account this one retained obligation in full.
     *
     * @param SignalDispatch $dispatch Original local batch lifetime
     * @param LocalClientSignalBatch $batch Shared frame and finite indexed transport admissions
     * @return Generator<int, void> Effect-free admission, then one preparation, physical visit or send step
     * @throws Throwable When original preparation, candidate source or admission callback fails
     */
    private function localClientSignalDelivery(SignalDispatch $dispatch, LocalClientSignalBatch $batch): Generator
    {
        yield;
        $dispatch->phase = SignalDispatchPhase::Destinations;
        while (!$batch->isComplete()) {
            $target = $batch->consumeTarget();
            if ($target !== null) {
                if (!$dispatch->framePrepared) {
                    $dispatch->frame = $this->host->prepareSignalFrame($batch->signal);
                    $dispatch->framePrepared = true;
                }
                if ($dispatch->frame !== null) {
                    yield from $this->host->deliverSignalTarget($dispatch, $target, $dispatch->frame, null);
                }
            }
            unset($target);
            yield;
        }
    }

    /**
     * @param string $originNodeId Node whose original fan-out is being delivered
     * @param SignalDTO $signal Already routed peer envelope
     * @param WebSocketServer $server Original local browser transport
     */
    public function queueClientFanout(string $originNodeId, SignalDTO $signal, WebSocketServer $server): void
    {

        $state = $this->signalDispatchState();
        $dispatch = $this->createClientFanoutDispatch($signal, $server);
        $dispatch->peerFanoutId = ++$state->peerSequence;
        $dispatch->peerOrigin = $originNodeId;
        $state->peers[$dispatch->peerFanoutId] = $dispatch;
    }

    /**
     * @param SignalDTO $signal Forwarded fan-out, already routed by its sending node
     * @param WebSocketServer $server Local browser server
     * @return SignalDispatch Local-only lifetime with subscriptions captured before its first portion
     */
    private function createClientFanoutDispatch(SignalDTO $signal, WebSocketServer $server): SignalDispatch
    {
        $destinations = Hilos::$sr->localClientCandidates($signal);
        return new SignalDispatch($signal, fn(SignalDispatch $dispatch): Generator =>
            $this->walkClientFanout($dispatch, $server, $destinations),
            cleanup: $this->signalDeliveryCleanup());
    }

    /**
     * This path never discovers agents or adds another mesh-forward marker.
     *
     * @param SignalDispatch $dispatch Original forwarded lifetime
     * @param WebSocketServer $server Exact local browser server
     * @param Generator<int, ?Destination> $destinations Captured local-only candidates
     * @return Generator<int, void> One-hop local destination and physical portions
     * @throws InvalidFormatException When a matching completion reads an invalid delivery window
     */
    private function walkClientFanout(SignalDispatch $dispatch, WebSocketServer $server, Generator $destinations): Generator
    {
        yield;
        $dispatch->phase = SignalDispatchPhase::Destinations;
        $dispatch->destinations = $destinations;
        foreach ($destinations as $destination) {
            if (!$destination instanceof WebSocketDestination && !$destination instanceof AllClientsDestination
                && !$destination instanceof SessionClientsDestination) {
                yield;
                continue;
            }
            $dispatch->physical = $this->host->deliverSignalClient($dispatch, $server, $destination);
            yield from $dispatch->physical;
            $dispatch->physical = null;
        }
    }

    /**
     * @param AgentSignalHold $hold Exact released obligation
     * @param WorkerServer $workerServer Worker transport
     * @param ?AgentSignalMesh $mesh Existing peer port, or null off-cluster
     * @return SignalDispatch One-agent continuation, never the original frame's other destinations
     * @throws LogicException When the selected obligation is not a released pending envelope
     */
    private function createReleasedAgentDispatch(AgentSignalHold $hold, WorkerServer $workerServer, ?AgentSignalMesh $mesh): SignalDispatch
    {
        if (!$hold->released || $hold->parked === null) {
            throw new LogicException('Agent signal hold has no released envelope');
        }
        return new SignalDispatch($hold->parked->signal,
            fn(SignalDispatch $dispatch): Generator => $this->walkReleasedAgentSignal($dispatch, $workerServer, $mesh),
            $hold->parked, $this->signalDeliveryCleanup());
    }

    /**
     * @param SignalDispatch $dispatch Exact one-agent release lifetime
     * @param WorkerServer $workerServer Worker transport
     * @param ?AgentSignalMesh $mesh Existing peer port
     * @return Generator<int, void> One addressed attempt with bounded physical peer lookup
     * @throws EnvException When placement configuration is invalid
     * @throws InvalidArgumentException When a refusal cannot be named
     * @throws LogicException When an obligation cannot be parked again
     * @throws Throwable When physical delivery or predecessor cleanup fails
     */
    private function walkReleasedAgentSignal(SignalDispatch $dispatch, WorkerServer $workerServer, ?AgentSignalMesh $mesh): Generator
    {
        yield;
        $decision = $this->agentSignalHolds()->get($dispatch->heldId)?->presence->direct;
        if ($decision !== null) {
            yield from $decision->resolve();
            if ($decision->held === false) {
                return;
            }
        }
        $now = microtime(true);
        $signal = $dispatch->getSignal();
        if ($signal === null || $dispatch->release === null) {
            return;
        }
        if ((yield from $this->host->prepareReleasedSignalDispatch($dispatch)) === SignalDispatchPhase::Terminal) {
            return;
        }
        $dispatch->phase = SignalDispatchPhase::Destinations;
        yield;
        $parked = $dispatch->release;
        if ($parked === null || !$dispatch->hasWork()) {
            return;
        }
        if ($parked->recovery === null && !$parked->linkBoundUpload
            && ($recovery = $this->signalHoldPlacement?->placementRecovery($parked->agentId)) !== null) {
            $this->agentSignalHolds()->retainRecovery($dispatch->heldId, $recovery);
            $parked = $dispatch->release;
        }
        $agent = AgentId::fromId($parked->agentId);
        Logger::info(sprintf(
            'Signal %s/%s held for agent %s let go after %.3fs',
            $signal->signalType->getType(),
            $signal->signalName->getName(),
            $parked->agentId,
            $now - $parked->parkedAt,
        ));

        if ($parked->recovery !== null) {
            $outcome = yield from $this->walkPlacementRecovery($dispatch, $workerServer, $mesh, $parked, $agent);
        } elseif ($parked->localOnly) {
            yield from $this->agentSignalPredecessors($dispatch, $workerServer, new AgentDestination($agent->type, $agent->index));
            $this->guardGroupOperation($dispatch);
            if (!$dispatch->hasWork()) {
                return;
            }
            $destination = Hilos::$sr->placeAgentDestination(new AgentDestination($agent->type, $agent->index));
            $destination = $workerServer->confirmedSignalDestination($destination, $signal);
            if ($destination instanceof RemoteAgentDestination) {
                $this->logPeerHoldOnOtherNode($parked, $destination);
                return;
            }
            $outcome = $destination instanceof AgentDestination
                ? $this->host->deliverLocalSignalAgent($dispatch, $workerServer, $destination, $signal)
                : AgentDeliveryOutcome::AddressUnknown;
        } else {
            $destination = Hilos::$sr->placeAgentDestination(new AgentDestination($agent->type, $agent->index));
            $outcome = yield from $this->agentDestinationDelivery($dispatch, $workerServer, $mesh, $destination, $signal);
        }
        if ($dispatch->getSignal() === null) {
            return;
        }
        switch ($outcome) {
            case AgentDeliveryOutcome::RemoteUnreachable:
                $this->host->answerSignalAgentOutcome($dispatch, $signal, $outcome, $parked->agentId, $parked->localOnly);
                break;
            case AgentDeliveryOutcome::AddressUnknown:
                // A stop that took the agent off this node leaves no address yet, and that is
                // not a refusal: the next placement names a host, or the verdict says nobody
                // could. Answering here was the leftover of the six-second clock (HIL-1041).
                // Held before the ask, as in the walk: the leader's verdict answers in place.
                $this->parkSignalAgent($dispatch, $signal, $parked->agentId, $workerServer, true, $parked->localOnly,
                    requestPlacement: fn () => $this->host->requireSignalPlacement($dispatch, $agent->type, $agent->index));
                break;
            case AgentDeliveryOutcome::StartRefused:
                $this->host->answerSignalAgentOutcome($dispatch, $signal, $outcome, $parked->agentId, $parked->localOnly);
                break;
            case AgentDeliveryOutcome::ShutdownSkipped:
                $dispatch->peerReply?->notDelivered();
                break;
            case AgentDeliveryOutcome::Held:
            case AgentDeliveryOutcome::HoldFull:
            case AgentDeliveryOutcome::Delivered:
                break;
        }
        unset($signal, $parked);
        if ($dispatch->reparkPlacementAsk !== null) {
            yield from $dispatch->reparkPlacementAsk;
        }
    }

    /**
     * @param SignalDispatch $dispatch Original addressed lifetime
     * @param WorkerServer $workers Local start and transport owner
     * @param ?AgentSignalMesh $mesh Outbound addressed peer port
     * @param ParkedAgentSignal $parked The same FIFO hold with its original replay basis
     * @param AgentId $agent Original addressed agent
     * @return Generator<int, void, void, AgentDeliveryOutcome> One confirmed delivery attempt, or the same hold parked again
     * @throws Throwable When predecessor, delivery or settlement work fails
     */
    private function walkPlacementRecovery(
        SignalDispatch $dispatch,
        WorkerServer $workers,
        ?AgentSignalMesh $mesh,
        ParkedAgentSignal $parked,
        AgentId $agent,
    ): Generator {
        $local = new AgentDestination($agent->type, $agent->index);
        yield from $this->agentSignalPredecessors($dispatch, $workers, $local);
        $this->guardGroupOperation($dispatch);
        if (!$dispatch->hasWork()) {
            return AgentDeliveryOutcome::Delivered;
        }

        if ($this->signalHoldPlacement?->isPlacementRecoveryCanceled($parked->agentId, $parked->recovery) ?? false) {
            return AgentDeliveryOutcome::StartRefused;
        }
        $location = $this->placementRecoveryLocation($workers, $parked, $agent);
        if ($location === null || $this->agentSignalHolds()->recoveryHead($parked->agentId)?->id !== $dispatch->heldId) {
            $this->reparkPlacementRecovery($dispatch, $workers, $parked);
            return AgentDeliveryOutcome::Held;
        }
        if ($location->kind === AgentLocationKind::Here) {
            return $parked->localOnly
                ? $this->host->deliverLocalSignalAgent($dispatch, $workers, $local, $parked->signal)
                : $this->host->deliverSignalAgent($dispatch, $workers, $mesh, $local, $parked->signal);
        }
        if ($parked->placementRecoveryRelay) {
            Logger::warning("Peer recovery signal dropped: agent {$parked->agentId} now runs on node {$location->nodeId}");
            return AgentDeliveryOutcome::StartRefused;
        }

        $destination = new RemoteAgentDestination($location->nodeId, $agent->type, $agent->index);
        if (!$mesh instanceof PeerServer) {
            return $this->host->deliverSignalAgent($dispatch, $workers, $mesh, $destination, $parked->signal);
        }

        $outcome = AgentDeliveryOutcome::Delivered;
        yield from $mesh->addressedDelivery($destination->nodeId,
            function () use ($dispatch, $workers, $mesh, $parked, $agent, $destination, &$outcome): void {
                $this->guardGroupOperation($dispatch);
                if (!$dispatch->hasWork()) {
                    return;
                }
                if ($this->signalHoldPlacement?->isPlacementRecoveryCanceled($parked->agentId, $parked->recovery) ?? false) {
                    $outcome = AgentDeliveryOutcome::StartRefused;
                    return;
                }
                // A predecessor may have reparked after this cursor passed its identity.
                if ($this->placementRecoveryLocation($workers, $parked, $agent)?->nodeId !== $destination->nodeId
                    || $this->agentSignalHolds()->recoveryHead($parked->agentId)?->id !== $dispatch->heldId) {
                    $this->reparkPlacementRecovery($dispatch, $workers, $parked);
                    $outcome = AgentDeliveryOutcome::Held;
                    return;
                }

                // The addressed peer queue owns the frame as soon as this call accepts it.
                $outcome = $this->host->deliverSignalAgent($dispatch, $workers, $mesh, $destination, $parked->signal);
            });
        return $outcome;
    }

    /**
     * @param WorkerServer $workers Existing local start owner
     * @param ParkedAgentSignal $parked Exact original obligation
     * @param AgentId $agent Addressed agent
     * @return ?AgentLocation Currently deliverable recovery destination
     */
    private function placementRecoveryLocation(WorkerServer $workers, ParkedAgentSignal $parked, AgentId $agent): ?AgentLocation
    {
        $location = $this->signalHoldPlacement?->startedPlacementRecovery($parked->agentId, $parked->recovery);
        if ($location?->kind === AgentLocationKind::Here
            && (!$workers->allowsPlacementRecovery($agent->type, $agent->index) || !$this->host->isSignalAgentStarted($parked->agentId))) {
            return null;
        }

        return $location;
    }

    /**
     * @param SignalDispatch $dispatch Active released hold
     * @param WorkerServer $workers Existing start owner
     * @param ParkedAgentSignal $parked Exact envelope, including its original replay basis and hop
     * @throws Throwable When the original hold cannot be parked again
     */
    private function reparkPlacementRecovery(SignalDispatch $dispatch, WorkerServer $workers, ParkedAgentSignal $parked): void
    {
        $holdId = $dispatch->heldId;
        $this->agentSignalHolds()->park($holdId, $parked);
        // A fact may have arrived while this cursor was active and invisible to its probe.
        if ($this->agentSignalHolds()->recoveryHead($parked->agentId)?->id === $holdId) {
            $this->queueAgentCandidate($holdId, $workers);
        }
    }

    /**
     * @param AgentAddressedDestination $destination Named agent address
     * @return string Existing agent identity representation
     */
    private static function agentId(AgentAddressedDestination $destination): string
    {
        return $destination->agentIndex === null ? $destination->agentType
            : $destination->agentType . AgentConstants::ID_SEPARATOR . $destination->agentIndex;
    }

    /**
     * Releases the exact bound owners, even when the facade already names a replacement router.
     *
     * @throws Throwable First probe disposal failure after all exact native bindings have detached
     */
    public function detachEventLoop(): void
    {
        $this->signalHoldGeneration++;
        $this->removeParkedSignalWakes();
        $this->signalHoldPlacement = null;
        $this->signalHoldWorkerServer = null;
        $this->placementHoldWake = null;
        $this->placementRetryWake = null;
        $this->workerHoldWake = null;
        foreach ($this->placementSignalTimers as $timer) {
            $timer->close();
        }
        $this->placementSignalTimers = [];
        if ($this->signalDispatchNotifier !== null) {
            $this->signalDispatchRouter?->removeQueueWake($this->signalDispatchNotifier);
            $this->signalDispatchWorkerServer?->removeStopDispatchWake($this->signalDispatchNotifier);
            RtRowArena::process()->unbindPassWake($this->signalDispatchNotifier);
        }
        if ($this->sourceInterestDeliveryBinding !== null) {
            $this->signalDispatchPeerServer?->get()?->removeSourceInterestDelivery($this->sourceInterestDeliveryBinding);
        }
        if ($this->readerInterestDeliveryBinding !== null) {
            $this->signalDispatchAgentManager?->get()?->removeReaderInterestDelivery($this->readerInterestDeliveryBinding);
        }
        $this->signalDispatchRouter = null;
        $this->signalDispatchWorkerServer = null;
        $this->signalDispatchAgentManager = null;
        $this->signalDispatchPeerServer = null;
        $this->sourceInterestDeliveryBinding = null;
        $this->readerInterestDeliveryBinding = null;
        $this->eventLoop = null;
        $this->identitySignalTimer?->close();
        $this->identitySignalTimer = null;
        $this->signalDispatchWake?->close();
        $this->signalDispatchWake = null;
        $this->signalDispatchNotifier = null;
        $failure = null;
        try {
            if ($this->signalDispatchState !== null) {
                $this->signalDispatchState->agentProbe = null;
            }
        } catch (Throwable $disposalFailure) {
            $failure = $disposalFailure;
        }
        try {
            if ($this->signalDispatchState !== null) {
                $this->signalDispatchState->agentDiscoveries = [];
            }
        } catch (Throwable $disposalFailure) {
            $failure ??= $disposalFailure;
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** Unsubscribes only this dispatcher's callbacks from the owners it last bound. */
    private function removeParkedSignalWakes(): void
    {
        $cleanup = $this->placementRefusalCleanup;
        $this->placementRefusals->retire($cleanup, release: static fn (PlacementRefusalIndex $index) => $index->retire($cleanup));
        if ($this->placementHoldWake !== null) {
            $this->signalHoldPlacement?->removeHoldWake($this->placementHoldWake);
        }
        if ($this->placementRetryWake !== null) {
            $this->signalHoldPlacement?->removeRetryWake($this->placementRetryWake);
        }
        if ($this->workerHoldWake !== null) {
            $this->signalHoldWorkerServer?->removeAgentHoldWake($this->workerHoldWake);
        }
    }

    /**
     * Rebinds exact local owners; only an actual owner change creates a finite recovery cohort.
     *
     * @param ?WorkerServer $workers Current local worker transport
     */
    public function bindParkedSignalOwners(?WorkerServer $workers): void
    {
        $placement = Hilos::$cluster?->placement();
        if ($placement === $this->signalHoldPlacement && $workers === $this->signalHoldWorkerServer) {
            return;
        }
        $this->removeParkedSignalWakes();
        foreach ($this->placementSignalTimers as $timer) {
            $timer->close();
        }
        $this->placementSignalTimers = [];
        if ($this->signalDispatchState !== null) {
            $this->signalDispatchState->agentProbe = null;
            $this->signalDispatchState->agentDiscoveries = [];
        }
        $generation = ++$this->signalHoldGeneration;
        $owner = WeakReference::create($this);
        $this->placementHoldWake = static function (?string $agentId) use ($owner, $generation): void {
            $manager = $owner->get();
            if ($manager !== null && $manager->signalHoldGeneration === $generation) {
                $fact = $manager->signalHoldPlacement?->captureOnDemandFact($agentId);
                $manager->queueAgentDiscovery($agentId, $fact ?? 0);
                $manager->host->noteSignalPlacementFact($agentId, $fact);
            }
        };
        $this->placementRetryWake = static function (string $agentId, bool $due = false, bool $direct = false) use ($owner, $generation): void {
            $manager = $owner->get();
            if ($manager !== null && $manager->signalHoldGeneration === $generation) {
                try {
                    if ($due) {
                        $manager->queueAgentDiscovery($agentId, refresh: true);
                    }
                    $manager->rearmPlacementSignalTimer($agentId, reportOrdinaryFailure: $direct);
                } finally {
                    $manager->signalHoldWorkerServer?->wakeAgentRecovery($agentId);
                }
            }
        };
        $this->workerHoldWake = static function (?string $agentId) use ($owner, $generation): void {
            $manager = $owner->get();
            if ($manager !== null && $manager->signalHoldGeneration === $generation) {
                $manager->queueAgentDiscovery($agentId);
                $manager->host->noteSignalWorkerFact($agentId);
            }
        };
        $this->signalHoldPlacement = $placement;
        $this->signalHoldWorkerServer = $workers;
        $placement?->setHoldWake($this->placementHoldWake);
        $placement?->setRetryWake($this->placementRetryWake,
            static fn (string $agentId): bool => $owner->get()?->agentSignalHolds?->awaitsPeerPlacement($agentId) ?? false);
        $workers?->setAgentHoldWake($this->workerHoldWake);
        if ($this->placementRefusalCleanup->hasPending()) {
            $this->markReady();
        }
        $this->queueAgentCandidates('binding', $this->agentSignalHolds()->candidates(), $workers);
    }

    /**
     * @param ?string $agentId Address whose start or placement changed; null for a basis or resume completion
     * @param ?int $placementFact Order of the placement notification, absent for ordinary progress
     * @param bool $refresh Whether the retry deadline needs all current candidates, including later arrivals
     * @param ?Closure(): bool $retryCurrent Whether the released pause still owns a placement retry
     */
    private function queueAgentDiscovery(?string $agentId = null, ?int $placementFact = null, bool $refresh = false,
        ?Closure $retryCurrent = null): void
    {
        if ($agentId !== null && !$this->agentSignalHolds()->hasAgentSignals($agentId)) {
            $this->signalHoldWorkerServer?->retireSignalPlacementOrder($agentId);
            if (!$this->agentSignalHolds()->hasAgentCandidates($agentId)) {
                return;
            }
        }
        $key = ($placementFact !== null ? 'placement:' : 'progress:') . ($agentId === null ? 'all' : 'agent:' . $agentId);
        if ($placementFact !== null && $agentId === null) {
            $this->queueAgentCandidates('placement:replays', $this->agentSignalHolds()->resumeCandidates(), $this->signalHoldWorkerServer);
        }
        $candidates = $agentId === null
            ? ($placementFact !== null ? $this->agentSignalHolds()->placementCandidates() : $this->agentSignalHolds()->resumeCandidates())
            : $this->agentSignalHolds()->agentCandidates($agentId);
        $this->queueAgentCandidates($key, $candidates, $this->signalHoldWorkerServer, $placementFact, $refresh, $retryCurrent);
    }

    /**
     * @param int $holdId Exact obligation affected by admission, repark or predecessor settlement
     * @param ?WorkerServer $workers Existing local transport
     */
    private function queueAgentCandidate(int $holdId, ?WorkerServer $workers): void
    {
        $this->queueAgentCandidates('admission:' . $holdId, (static function () use ($holdId): Generator {
            yield $holdId;
        })(), $workers);
    }

    /**
     * @param string $key Coalescing identity of the actual fact or binding change
     * @param Generator<int, int> $candidates Captured original dependent obligations
     * @param ?WorkerServer $workers Exact local transport at the discovery fact
     * @param ?int $placementFact Original notification order for this finite cohort
     * @param bool $refresh Replace a queued older snapshot when a retry becomes due
     * @param ?Closure(): bool $retryCurrent Check on the original pause carried to the ask
     */
    private function queueAgentCandidates(string $key, Generator $candidates, ?WorkerServer $workers, ?int $placementFact = null,
        bool $refresh = false, ?Closure $retryCurrent = null): void
    {
        if ($workers === null || ($this->agentSignalHolds?->getParkedCount() ?? 0) === 0) {
            return;
        }
        $state = $this->signalDispatchState();
        if ($refresh || $placementFact !== null || !isset($state->agentDiscoveries[$key])) {
            $state->agentDiscoveries[$key] = fn (): Generator =>
                $this->probeAgentSignalHolds($workers, $candidates, placementFact: $placementFact, retryCurrent: $retryCurrent);
        }
        $this->signalDispatchWake?->markReady();
    }

    /**
     * Arms the placement owner's retry deadline for held signals. Open requests wait for their outcome.
     *
     * @param string $agentId Address whose wait or ask actually changed
     * @param ?Closure(): bool $settlingPause Whether the current settlement already serves this failed registration
     * @param bool $reportOrdinaryFailure Whether a direct caller also receives its original registration error
     * @throws EventLoopException When a direct ordinary registration or the native poll fails
     */
    public function rearmPlacementSignalTimer(string $agentId, ?Closure $settlingPause = null, bool $reportOrdinaryFailure = true): void
    {
        if ($this->signalDispatchNotifier === null || $settlingPause?->__invoke()) {
            return;
        }
        $holds = $this->agentSignalHolds();
        $placement = $this->signalHoldPlacement;
        $pause = $holds->awaitsPlacement($agentId) ? $placement?->onDemandPause($agentId) : null;
        if ($pause === null) {
            if (isset($this->placementSignalTimers[$agentId])) {
                $this->placementSignalTimers[$agentId]->close();
                unset($this->placementSignalTimers[$agentId]);
            }
            return;
        }
        // The current peer pass owns a due pause even when a different address advanced the hold watermark.
        if ($pause->awaitsPeerRefusals() && $placement->onDemandPause($agentId, dueOnly: true) === $pause) {
            return;
        }
        $through = $holds->getWatermark();
        // A later fact queues discovery behind this walk. A registration after that fact
        // belongs behind its discovery, even when the previous pause still occupies the address.
        $fact = max($placement->globalPlacementFact(), $pause->addressedFact, $pause->lastFact);
        $key = 'timer-failure:' . $agentId . ':' . spl_object_id($pause) . ':' . $through . ':' . $fact;
        $state = $this->signalDispatchState();
        $generation = $this->signalHoldGeneration;
        if (!$reportOrdinaryFailure && isset($state->agentDiscoveries[$key])) {
            return;
        }
        $failure = $this->bindPlacementSignalTimer($agentId, $pause);
        if ($failure === null) {
            return;
        }
        $unarmed = fn (): bool => $generation === $this->signalHoldGeneration
            && $this->signalHoldPlacement?->onDemandPause($agentId) === $pause && !isset($this->placementSignalTimers[$agentId])
            && $this->signalHoldPlacement->globalPlacementFact() <= $fact && $pause->addressedFact <= $fact;
        if ($unarmed() && !isset($state->agentDiscoveries[$key])) {
            $pause->failedThrough = max($through, $pause->failedThrough);
            if ($holds->awaitsPeerPlacement($agentId)) {
                $pause->peerRefusals = WeakReference::create($unarmed);
            }
            $state->agentDiscoveries[$key] = fn (): Generator => $this->recoverPlacementSignalWaits($agentId, $pause, $through, $unarmed);
            $this->signalDispatchWake?->markReady();
        }
        if ($reportOrdinaryFailure && !$holds->awaitsPeerPlacement($agentId)) {
            throw $failure;
        }
    }

    /**
     * @param string $agentId Address whose holds need a retry
     * @param PlacementPause $pause Exact follower suppression interval
     * @return ?EventLoopException Native registration error, or null when the handle owns this pause
     * @throws EventLoopPollException When the native poll fails
     */
    private function bindPlacementSignalTimer(string $agentId, PlacementPause $pause): ?EventLoopException
    {
        $previous = $this->placementSignalTimers[$agentId] ?? null;
        if ($previous !== null && isset($this->placementSignalDeadlines[$previous])) {
            if ($this->placementSignalDeadlines[$previous] === $pause) {
                return null;
            }
            $previous->close();
            unset($this->placementSignalTimers[$agentId]);
        }
        if (!isset($this->placementSignalTimers[$agentId])) {
            $owner = WeakReference::create($this);
            $wake = WeakReference::create($this->signalDispatchWake);
            $generation = $this->signalHoldGeneration;
            $incarnation = null;
            $this->placementSignalTimers[$agentId] = $this->eventLoop->createTimer(
                static function () use ($owner, $wake, $generation, $agentId, $pause, &$incarnation): void {
                    $dispatcher = $owner->get();
                    if ($dispatcher !== null && $dispatcher->signalHoldGeneration === $generation
                        && $wake->get() !== null && $dispatcher->signalDispatchWake === $wake->get()
                        && $incarnation?->get() !== null && ($dispatcher->placementSignalTimers[$agentId] ?? null) === $incarnation->get()
                        && $dispatcher->signalHoldPlacement?->onDemandPause($agentId) === $pause) {
                        $dispatcher->queueAgentDiscovery($agentId, refresh: true);
                    }
                },
            );
            $incarnation = WeakReference::create($this->placementSignalTimers[$agentId]);
        }
        $timer = $this->placementSignalTimers[$agentId];
        try {
            $timer->armAt($pause->at);
            $this->placementSignalDeadlines[$timer] = $pause;
            return null;
        } catch (EventLoopException $failure) {
            $timer->close();
            if (($this->placementSignalTimers[$agentId] ?? null) === $timer) {
                unset($this->placementSignalTimers[$agentId]);
            }
            if ($failure instanceof EventLoopPollException) {
                throw $failure;
            }
            Logger::warning("Placement retry timer for {$agentId} failed: {$failure->getMessage()}");
            return $failure;
        }
    }

    /**
     * @param string $agentId Address whose native retry registration failed
     * @param PlacementPause $pause Exact interval that failed to arm
     * @param int $through Last hold admitted when registration failed
     * @param Closure(): bool $unarmed Whether this binding and pause still need a native owner
     * @return Generator<int, void> Finite peer settlements followed by recovery of the original ordinary waits
     * @throws EnvException When discovery reads invalid placement configuration
     * @throws EventLoopPollException When the native poll fails
     */
    private function recoverPlacementSignalWaits(string $agentId, PlacementPause $pause, int $through, Closure $unarmed): Generator
    {
        yield;
        $holds = $this->agentSignalHolds();
        $agent = AgentId::fromId($agentId);
        $address = new AgentDestination($agent->type, $agent->index);
        $eligible = function (int $id) use ($holds, $address, $unarmed): bool {
            $hold = $holds->get($id);
            $parked = $hold?->parked;
            return $unarmed() && $parked?->awaitingPlacement && $hold->isParked()
                && !$holds->isCanceled($hold) && !$holds->awaitsWorkerLoss($hold)
                && $this->needsPlacementAsk($hold, $this->signalHoldWorkerServer, $address)
                && $hold->parked === $parked && $hold->isParked() && !$holds->isCanceled($hold) && !$holds->awaitsWorkerLoss($hold) && $unarmed();
        };
        $ordinary = false;
        foreach ($this->unclaimedPlacementCandidates($agentId, $through) as $id) {
            if (!$unarmed()) {
                return;
            }
            if ($id !== null && $eligible($id)) {
                $reply = $holds->get($id)->parked->peerReply;
                if ($reply === null) {
                    $ordinary = true;
                } else {
                    try {
                        $holds->settle($id, $unarmed);
                    } finally {
                        $reply->refuse(DeliveryRefusalReason::HandlerFailed);
                    }
                    unset($reply);
                }
            }
            yield;
        }
        if ($pause->peerRefusals?->get() === $unarmed) {
            $pause->peerRefusals = null;
            if ($unarmed() && $this->signalHoldPlacement->onDemandPause($agentId, dueOnly: true) === $pause) {
                // Later subscriptions and the IPC head may both have tried this address while it was protected.
                $this->signalHoldWorkerServer?->wakeAgentRecovery($agentId);
                $this->queueAgentDiscovery($agentId, refresh: true, retryCurrent: $unarmed);
                return;
            }
        }
        if (!$ordinary) {
            return;
        }
        foreach ($this->unclaimedPlacementCandidates($agentId, $through) as $id) {
            if (!$unarmed()) {
                return;
            }
            if ($id !== null && $eligible($id) && $holds->get($id)->parked->peerReply === null) {
                if ($this->signalHoldPlacement->onDemandPause($agentId, dueOnly: true) === $pause) {
                    // A later failed cohort must settle its own peers before a shared ask consumes the pause.
                    if ($through === $pause->failedThrough) {
                        $this->host->requireSignalPlacement(null, $agent->type, $agent->index);
                    }
                } elseif ($this->bindPlacementSignalTimer($agentId, $pause) !== null && $unarmed()) {
                    $candidates = $holds->agentCandidates($agentId, $through);
                    $this->host->refuseUnarmedPlacementSignals($agentId, $candidates, $eligible, $unarmed);
                }
                return;
            }
            yield;
        }
    }

    /**
     * One candidate per guarded step. A pending hold alone never marks native readiness.
     * All waits stay registered before an ask that can answer synchronously.
     *
     * @param WorkerServer $workerServer Existing start and protected-resume owner
     * @param Generator<int, int> $candidates Exact finite fact or predecessor cohort
     * @param ?SignalDispatch $preempted Active newer release, if a same-agent predecessor must go first
     * @param ?int $placementFact Original notification order, absent for ordinary visits
     * @param ?Closure(): bool $retryCurrent Whether this pause still permits the ask after the bounded hold checks
     * @return Generator<int, void> Finite hold probes and their deduplicated placement asks
     * @throws EnvException When placement configuration is invalid
     * @throws LogicException When an existing obligation changes its addressee
     */
    private function probeAgentSignalHolds(WorkerServer $workerServer, Generator $candidates,
        ?SignalDispatch $preempted = null, ?int $placementFact = null, ?Closure $retryCurrent = null): Generator
    {
        yield;
        $discovery = $placementFact === null ? null : WeakReference::create($candidates);
        /** @var array<string, array{AgentId, int}> One ask per address and its last selected hold */
        $placementAsks = [];
        foreach ($candidates as $holdId) {
            $hold = $this->agentSignalHolds()->get($holdId);
            if ($hold !== null && $this->agentSignalHolds()->isCanceled($hold)) {
                $this->agentSignalHolds()->settle($holdId);
                unset($hold);
                yield;
                continue;
            }
            if ($hold !== null && $this->agentSignalHolds()->awaitsWorkerLoss($hold)) {
                yield;
                continue;
            }
            if ($hold === null || !$hold->isParked()) {
                if ($preempted !== null && ($hold?->released || ($preempted->heldId === null && $hold?->dispatch !== null))) {
                    $preempted->preemptHoldId = $holdId;
                }
                yield;
                continue;
            }
            $parked = $hold->parked;
            $agent = AgentId::fromId($parked->agentId);
            if ($parked->recovery === null && !$parked->linkBoundUpload
                && ($recovery = $this->signalHoldPlacement?->placementRecovery($parked->agentId)) !== null) {
                $parked = $parked->withRecovery($recovery);
                $this->agentSignalHolds()->park($holdId, $parked);
            }
            if ($parked->recovery !== null) {
                if (($this->signalHoldPlacement?->isPlacementRecoveryCanceled($parked->agentId, $parked->recovery) ?? false)
                    || ($this->agentSignalHolds()->recoveryHead($parked->agentId)?->id === $holdId
                        && $this->placementRecoveryLocation($workerServer, $parked, $agent) !== null)) {
                    $this->agentSignalHolds()->release($holdId);
                    if ($preempted !== null) {
                        $preempted->preemptHoldId = $holdId;
                    }
                }
                unset($parked, $hold);
                yield;
                continue;
            }

            $destination = Hilos::$sr->placeAgentDestination(new AgentDestination($agent->type, $agent->index));
            $destination = $workerServer->confirmedSignalDestination($destination, $parked->signal);
            if ($destination instanceof RemoteAgentDestination) {
                if ($parked->localOnly) {
                    // A frame that already crossed the mesh does not cross it again: the sender
                    // named this node, and sending it on would put a third opinion about the host
                    // on the wire - two nodes that disagree would pass it back and forth. Dropped
                    // with a line, the way a forwarded frame whose start fails here is (HIL-1040).
                    $this->logPeerHoldOnOtherNode($parked, $destination);
                    $this->agentSignalHolds()->settle($holdId);
                    unset($parked, $hold);
                    yield;
                    continue;
                }

                $this->agentSignalHolds()->release($holdId);
                if ($preempted !== null) {
                    $preempted->preemptHoldId = $holdId;
                }
                unset($parked, $hold);
                yield;
                continue;
            }

            if ($parked->signal->signalType->getType() === SignalTypeConstants::AGENT_SIGNAL
                && $workerServer->waitsForSignalWorker($parked->agentId)) {
                unset($parked, $hold);
                yield;
                continue;
            }

            if ($hold->awaitingLocalStop) {
                if ($workerServer->signalPlacementWaitsForStop($parked->agentId)) {
                    unset($parked, $hold);
                    yield;
                    continue;
                }
                $hold->awaitingLocalStop = false;
                if ($this->signalHoldPlacement?->localPlacementId($parked->agentId) === null) {
                    // A retained Here can still name the worker that just stopped. Ask once
                    // behind its stop, sharing any ask already issued by the IPC recovery.
                    $this->selectPlacementHold($placementAsks, $agent, $hold, $discovery);
                    unset($parked, $hold);
                    yield;
                    continue;
                }
            }

            if ($parked->awaitingPlacementOrder) {
                if ($this->host->isSignalAgentStarted($parked->agentId)) {
                    $this->agentSignalHolds()->release($holdId);
                    if ($preempted !== null) {
                        $preempted->preemptHoldId = $holdId;
                    }
                    unset($parked, $hold);
                    yield;
                    continue;
                }

                if ($this->host->isAgentStartUnderWay($workerServer, $parked->agentId)) {
                    $parked = $parked->withoutPlacementOrderWait();
                } elseif (!$destination instanceof AgentDestination) {
                    $this->agentSignalHolds()->release($holdId);
                    if ($preempted !== null) {
                        $preempted->preemptHoldId = $holdId;
                    }
                    unset($parked, $hold);
                    yield;
                    continue;
                }
            }

            if ($parked->awaitingResume && !$workerServer->awaitsProtectedModeResume($agent->type, $agent->index)) {
                if ($this->host->isSignalAgentStarted($parked->agentId)) {
                    $this->agentSignalHolds()->release($holdId);
                    if ($preempted !== null) {
                        $preempted->preemptHoldId = $holdId;
                    }
                    unset($parked, $hold);
                    yield;
                    continue;
                }

                if ($this->host->isAgentStartUnderWay($workerServer, $parked->agentId)) {
                    $parked = $parked->withoutResumeWait();
                } else {
                    $signal = $parked->signal;
                    Logger::warning(
                        "Signal {$signal->signalType->getType()}/{$signal->signalName->getName()}"
                        . " held through the freeze for agent {$parked->agentId}"
                        . ' dropped: the lift did not bring it back to this node',
                    );
                    $this->agentSignalHolds()->settle($holdId);
                    unset($signal, $parked, $hold);
                    yield;
                    continue;
                }
            }

            if ($parked->awaitingPlacement && $this->host->isAgentStartUnderWay($workerServer, $parked->agentId)) {
                $parked = $parked->withoutPlacementWait();
            }

            if ($placementFact !== null && $parked->awaitingPlacement && $destination instanceof AgentDestination
                && !$this->deliveryAwaitsPlacement($workerServer, $destination, $hold)) {
                // A retained Here may still name the stopped worker. Release only when
                // this delivery can move past its placement wait.
                $this->agentSignalHolds()->release($holdId);
                unset($parked, $hold);
                yield;
                continue;
            }

            if ($parked->awaitingPlacement) {
                $this->selectPlacementHold($placementAsks, $agent, $hold, $discovery);
            }

            $this->agentSignalHolds()->park($holdId, $parked);
            unset($parked, $hold);
            yield;
        }

        foreach ($placementAsks as $agentId => [$agent, $through]) {
            $agentId = (string)$agentId;
            if (!$this->agentSignalHolds()->awaitsPlacement($agentId, !$workerServer->signalPlacementAskWaits($agentId))) {
                yield;
                continue;
            }
            if (!(yield from $this->hasOriginalPlacementWait($agent, $agentId, $through, $discovery, $workerServer))
                || $retryCurrent?->__invoke() === false
                || ($placementFact !== null && $this->signalHoldPlacement?->invalidateOnDemandAsk($agentId, $placementFact) === false)) {
                yield;
                continue;
            }
            $this->host->requireSignalPlacement($preempted, $agent->type, $agent->index);
            yield;
        }
    }

    /**
     * @param array<string, array{AgentId, int}> $placementAsks One decision per address for this probe
     * @param AgentId $agent Address whose placement is still needed
     * @param AgentSignalHold $hold Original candidate selected in ascending identity order
     * @param ?WeakReference $discovery This fact's cohort, absent for ordinary progress
     */
    private function selectPlacementHold(array &$placementAsks, AgentId $agent, AgentSignalHold $hold, ?WeakReference $discovery): void
    {
        if ($discovery !== null) {
            $hold->placementDiscovery = $discovery;
        }
        $placementAsks[$hold->agentId] = [$agent, $hold->id];
    }

    /**
     * @param AgentId $agent Address whose placement must still be unresolved at the ask
     * @param string $agentId Hold index key for the address
     * @param int $through Last selected identity, excluding later arrivals at this address
     * @param ?WeakReference $discovery Exact selection allowed to spend a fact, absent for ordinary progress
     * @param WorkerServer $workers Current local delivery and placement owner
     * @return Generator<int, void, void, bool> Whether a live delivery needs a verdict in this step
     * @throws EnvException When the placement lookup reads invalid cluster configuration
     */
    private function hasOriginalPlacementWait(
        AgentId $agent, string $agentId, int $through, ?WeakReference $discovery, WorkerServer $workers,
    ): Generator {
        $holds = $this->agentSignalHolds();
        $address = new AgentDestination($agent->type, $agent->index);
        foreach ($this->unclaimedPlacementCandidates($agentId, $through) as $id) {
            if ($id === null) {
                yield;
                continue;
            }
            $hold = $holds->get($id);
            if ($hold?->isParked() && ($discovery === null || $hold->placementDiscovery === $discovery)
                && $hold->parked->awaitingPlacement && !$holds->isCanceled($hold) && !$holds->awaitsWorkerLoss($hold)
                && $this->needsPlacementAsk($hold, $workers, $address)) {
                return true;
            }
            unset($hold);
            yield;
        }
        return false;
    }

    /**
     * @param AgentSignalHold $hold Live parked placement wait
     * @param WorkerServer $workers Current local start, stop and IPC owner
     * @param AgentDestination $address Original agent address
     * @return bool Whether this hold still depends on placement discovery
     * @throws EnvException When the route reads invalid cluster configuration
     */
    private function needsPlacementAsk(AgentSignalHold $hold, WorkerServer $workers, AgentDestination $address): bool
    {
        $agentId = $hold->agentId;
        $parked = $hold->parked;
        if ($parked->recovery !== null || (!$parked->linkBoundUpload && $this->signalHoldPlacement?->placementRecovery($agentId) !== null)
            || $this->host->isAgentStartUnderWay($workers, $agentId)
            || ($hold->agentSignal && ($workers->waitsForSignalWorker($agentId) || $workers->signalPlacementAskWaits($agentId)))) {
            return false;
        }
        $destination = $workers->confirmedSignalDestination(Hilos::$sr->placeAgentDestination($address), $parked->signal);
        return $this->deliveryAwaitsPlacement($workers, $destination, $hold);
    }

    /**
     * @param WorkerServer $workers Local worker transport for the addressed signal
     * @param AgentAddressedDestination $destination Current route after worker confirmation
     * @param AgentSignalHold $hold Original parked delivery waiting for placement
     * @return bool Whether the original delivery can still ask for a verdict at this destination
     */
    private function deliveryAwaitsPlacement(WorkerServer $workers, AgentAddressedDestination $destination, AgentSignalHold $hold): bool
    {
        $parked = $hold->parked;
        $unresolved = $destination instanceof UnknownAgentDestination;
        if ($destination instanceof AgentDestination && !$this->host->isSignalAgentStarted($hold->agentId)) {
            $wait = $workers->localSignalWait($destination, $parked->signal->signalType->getType());
            // Losing the last IPC entry ends admission to its wait. The original delivery
            // still needs its verdict while Here names the same assignment it waited on.
            $unresolved = $wait === LocalSignalWait::Placement || ($wait === null && $hold->waitingLocalPlacement !== null
                && !$workers->signalPlacementAskWaits($hold->agentId)
                && $workers->allowsPlacementRecovery($destination->agentType, $destination->agentIndex)
                && $this->signalHoldPlacement !== null && ($hold->waitingLocalPlacement)($this->signalHoldPlacement));
        }
        return $unresolved && $this->host->canPlaceHeldSignal($parked);
    }

    /**
     * @param ParkedAgentSignal $parked Ordinary hold already forwarded over the mesh
     * @param RemoteAgentDestination $destination Current host of its agent
     */
    private function logPeerHoldOnOtherNode(ParkedAgentSignal $parked, RemoteAgentDestination $destination): void
    {
        if ($parked->peerReply !== null) {
            $parked->peerReply->notDelivered();
            return;
        }
        $signal = $parked->signal;
        Logger::warning("Peer signal dropped: {$signal->signalType->getType()}/{$signal->signalName->getName()}"
            . " -> agent {$parked->agentId} turned up on node {$destination->nodeId} while the frame waited");
    }

    /**
     * @param string $collectionKey Applied runtime source
     * @param ?string $acceptKey Changed row, absent for a replacement of the connection source
     * @throws EventLoopException When identity discovery cannot rearm its original deadline
     */
    public function onIdentitySourceChanged(string $collectionKey, ?string $acceptKey = null): void
    {
        if ($this->parkedSignals !== [] && Hilos::$rt?->connectionsRegistry()?->getCollectionName() === $collectionKey) {
            $this->queueIdentityDiscovery($acceptKey);
        }
    }

    /**
     * @param ?string $acceptKey Exact dependent connection, absent for a deadline or context replacement
     * @param bool $deadline Whether this is the native expiry of the oldest original wait
     */
    private function queueIdentityDiscovery(?string $acceptKey = null, bool $deadline = false): void
    {
        if ($this->parkedSignals === []) {
            $this->identityDeadlinePending = false;
            return;
        }
        $state = $this->signalDispatchState();
        $key = $deadline ? 'deadline' : ($acceptKey === null ? 'all' : 'connection:' . $acceptKey);
        $state->identityDiscoveries[$key] ??= $this->probeIdentitySignals($acceptKey === null
            ? $this->identitySignals()->parkedCandidates() : $this->identitySignals()->connectionCandidates($acceptKey), $deadline);
        $this->signalDispatchWake?->markReady();
    }

    /**
     * Arms only the oldest original wait; monotonic park order is also deadline order.
     *
     * @throws EventLoopException When the native identity deadline cannot be armed
     */
    private function rearmIdentitySignalTimer(): void
    {
        if ($this->identitySignalTimer === null || $this->identityDeadlinePending) {
            return;
        }
        $first = $this->identitySignals?->firstParkedId();
        $this->identitySignalTimer->armAt($first === null ? null : $this->parkedSignals[$first]->deadline);
    }

    /**
     * @param ?Generator<int, int> $candidates Finite dependent cohort, absent for a direct whole-source check
     * @param bool $deadline Whether only the already-due original prefix needs discovery
     * @return Generator<int, void> One original identity waiter per visit
     */
    private function probeIdentitySignals(?Generator $candidates = null, bool $deadline = false): Generator
    {
        $candidates ??= $this->identitySignals()->parkedCandidates();
        yield;
        foreach ($candidates as $id) {
            $identity = $this->identitySignals()->get($id);
            if ($identity === null || $this->identitySignals()->isCanceled($identity)) {
                $this->identitySignals()->settle($id);
                unset($this->parkedSignals[$id], $identity);
                yield;
                continue;
            }
            unset($identity);
            $parked = $this->parkedSignals[$id] ?? null;
            if ($parked !== null) {
                $due = $parked->deadline <= hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
                if ($deadline && !$due) {
                    break;
                }
                $data = $parked->signal->data;
                $pending = false;
                if ($data instanceof WebSocketPageSubscribeSignalDTO) {
                    $page = $data->page ?? $parked->signal->signalName->getName();
                    $identityRouted = $data->deliveryId !== null
                        && Hilos::$sr?->pageAgentIndexRoute($page)?->source?->followsConnectionIdentity() === true;
                    $pending = $identityRouted ? PageHandoffIdentity::current($data->acceptKey) === null
                        : (Hilos::$browser?->connectionIdentity($data->acceptKey)->pending ?? false);
                }
                $identity = $this->identitySignals()->get($id);
                if ($identity !== null && !$this->identitySignals()->isCanceled($identity)
                    && (!$pending || $due)) {
                    if ($pending) {
                        Logger::error("Subscription of connection {$data->acceptKey} routed without its identity:"
                            . ' it did not arrive within ' . self::SUBSCRIPTION_IDENTITY_WAIT_TIMEOUT_MS . 'ms');
                    }
                    $state = $this->signalDispatchState();
                    $state->identities[++$state->identitySequence] = $parked->signal;
                    $this->identitySignals()->release($id, $state->identitySequence);
                    unset($this->parkedSignals[$id]);
                    $this->rearmIdentitySignalTimer();
                    $this->signalDispatchWake?->markReady();
                }
            }
            unset($data, $parked, $identity);
            yield;
        }
        if ($deadline) {
            $this->identityDeadlinePending = false;
        }
        $this->rearmIdentitySignalTimer();
    }

    /**
     * @param string $agentId Address whose waiting cohort the negative verdict covers
     * @param ?Closure(): bool $current Admission proof used by the queued refusal
     * @param ?Closure(): bool $signalCurrent Separate proof for an IPC recovery verdict on agent signals
     * @param ?PlacementRefusalCheck $coverage Earlier-receipt check for the consumer to repeat after yielding
     * @return Generator<int, ?int> Original candidates for the refusal, sharing its retry cutoff
     */
    public function placementRefusalCandidates(
        string $agentId, ?Closure $current, ?Closure $signalCurrent, ?PlacementRefusalCheck &$coverage = null,
    ): Generator {
        $holds = $this->agentSignalHolds();
        $through = $holds->getWatermark();
        $candidates = $holds->agentCandidates($agentId, $through);
        if ($current === null || !$holds->hasAgentCandidates($agentId)) {
            $coverage = null;
            return $candidates;
        }
        $receipts = $this->placementRefusals->get($agentId);
        if ($receipts === null) {
            $receipts = new PlacementRefusalIndex();
            $this->placementRefusals->set($agentId, $receipts);
        }
        $receipt = $receipts->accept($through, $current, $signalCurrent);
        $coverage = $this->placementRefusalCheck($agentId, $receipt->sequence);
        return $this->ownedPlacementRefusals($candidates, $coverage, $receipt);
    }

    /** @return AgentSignalHolds Sole payload owner for this master's agent waits */
    public function agentSignalHolds(): AgentSignalHolds
    {
        return $this->agentSignalHolds ??= new AgentSignalHolds(function (AgentSignalHold $hold, ?int $nextRecoveryId,
            ?Closure $unarmed = null): void {
            $this->signalDispatchState?->stop?->noteHoldChanged($hold);
            $this->signalDispatchState?->browsers?->noteHoldChanged($hold);
            if ($nextRecoveryId !== null && $this->agentSignalHolds()->get($nextRecoveryId)?->isParked()) {
                $this->queueAgentCandidate($nextRecoveryId, $this->signalHoldWorkerServer);
            }
            if (!$this->agentSignalHolds->hasAgentCandidates($hold->agentId)) {
                $index = $this->placementRefusals->get($hold->agentId);
                if ($index !== null) {
                    $this->placementRefusals->set($hold->agentId, null);
                    $index->retire($this->placementRefusalCleanup);
                }
            }
            if (!$this->agentSignalHolds->hasAgentSignals($hold->agentId)) {
                $this->signalHoldWorkerServer?->retireSignalPlacementOrder($hold->agentId);
            }
            $this->rearmPlacementSignalTimer($hold->agentId, $unarmed, reportOrdinaryFailure: false);
            $this->signalDispatchWake?->markReady();
        });
    }

    /** @return IdentitySignalIndex Scalar index over this master's original parked and ready arrays */
    public function identitySignals(): IdentitySignalIndex
    {
        return $this->identitySignals ??= new IdentitySignalIndex(function (IdentitySignalEntry $entry): void {
            unset($this->parkedSignals[$entry->id]);
            if ($entry->releaseId !== null && $this->signalDispatchState !== null) {
                unset($this->signalDispatchState->identities[$entry->releaseId]);
                $this->signalDispatchState->stop?->noteIdentitySettled($entry->releaseId);
                $this->signalDispatchState->browsers?->noteIdentitySettled($entry->releaseId);
            }
            $this->rearmIdentitySignalTimer();
        });
    }

    /** @return PendingPageIndex Scalar indexes over the original process-private pending payload ledger */
    public function pendingPageIndex(): PendingPageIndex
    {
        return $this->pendingPageIndex ??= new PendingPageIndex(
            fn(string $acceptKey, string $deliveryId): ?PendingPageDelivery => $this->pendingPageDeliveries[$acceptKey][$deliveryId] ?? null,
            function (PendingPageEntry $entry): void {
                unset($this->pendingPageDeliveries[$entry->acceptKey][$entry->deliveryId]);
                if (($this->pendingPageDeliveries[$entry->acceptKey] ?? []) === []) {
                    unset($this->pendingPageDeliveries[$entry->acceptKey]);
                }
            },
        );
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
     * @param ?WorkerServer $workers Current local worker transport
     * @param bool $awaitingPlacement Whether the wait is for a placement verdict rather than a start here
     * @param bool $localOnly Whether the frame arrived already addressed over the peer mesh
     * @param bool $awaitingResume Whether the frame is a connection's close waiting for the lift to bring its agent back
     * @param bool $awaitingPlacementOrder Whether the leader's order to start the agent here has not arrived
     * @param ?PlacementRecovery $recovery Recovery proof already selected by the shared admission door
     * @param bool $ready Whether the start is reported and this admission only waits for predecessors
     * @param ?DirectSignalDecision $direct Original predecessor decision shared with a reserved IPC position
     * @param ?Closure(): void $requestPlacement Placement ask that can answer this wait synchronously
     * @return AgentDeliveryOutcome Held, or the terminal outcome already handled at admission
     * @throws LogicException When a retained obligation changes its addressed agent
     * @throws EnvException When held-agent discovery reads invalid placement configuration
     * @throws EventLoopException When a placement retry deadline cannot be armed
     * @throws InvalidArgumentException When a refusal reply cannot be named
     * @throws InvalidFormatException When a refusal cannot form its envelope
     * @throws Throwable When an ordinary placement callback fails
     */
    public function parkSignalAgent(
        ?SignalDispatch $dispatch,
        SignalDTO $signal,
        string $agentId,
        ?WorkerServer $workers,
        bool $awaitingPlacement = false,
        bool $localOnly = false,
        bool $awaitingResume = false,
        bool $awaitingPlacementOrder = false,
        ?PlacementRecovery $recovery = null,
        bool $ready = false,
        ?DirectSignalDecision $direct = null,
        ?Closure $requestPlacement = null,
    ): AgentDeliveryOutcome {
        $payload = $signal->data;
        if ($dispatch !== null && !$dispatch->hasWork()
            && ($payload instanceof CommandRequestDTO || $payload instanceof HttpRequestDTO)
            && isset($this->signalDispatchState->abandonedCommands[$payload->correlationId])) {
            return AgentDeliveryOutcome::Delivered;
        }
        $holds = $this->agentSignalHolds();
        $holdId = $dispatch?->heldId;
        if ($holdId !== null && $holds->get($holdId)?->agentId !== $agentId) {
            $holdId = null;
        }
        $protectedClose = $awaitingResume && $signal->signalType->getType() === SignalTypeConstants::CONNECTION_CLOSE;
        if ($holdId === null && !$protectedClose && $holds->isFull($agentId)) {
            $this->host->answerSignalAgentOutcome($dispatch, $signal, AgentDeliveryOutcome::HoldFull, $agentId, $localOnly);
            return AgentDeliveryOutcome::HoldFull;
        }
        $recovery = $dispatch?->linkBoundUpload ? null
            : ($dispatch?->release?->recovery ?? $recovery ?? Hilos::$cluster?->placement()?->placementRecovery($agentId));
        $parked = new ParkedAgentSignal(
            $signal,
            $agentId,
            $dispatch?->release?->parkedAt ?? microtime(true),
            $awaitingPlacement && $recovery === null,
            $localOnly,
            $awaitingResume && $recovery === null,
            $awaitingPlacementOrder && $recovery === null,
            $dispatch?->getSignal() === $signal ? $dispatch->groupOperation : null,
            $recovery,
            $dispatch?->placementRecoveryRelay ?? false,
            $dispatch?->linkBoundUpload ?? false,
            actionClientTarget: !$localOnly && $payload instanceof WebSocketActionSignalDTO && $payload->pageSubscriptionProof !== null
                ? $dispatch?->clientTarget : null,
            peerReply: $dispatch?->peerReply,
        );
        if ($ready && $dispatch !== null && $this->runningPortion !== null) {
            $this->inheritEffectPrefixes($this->signalDispatchState(), $dispatch, $this->runningPortion);
        }
        if ($signal->signalType->getType() === SignalTypeConstants::AGENT_SIGNAL) {
            $workers?->retainSignalPlacementOrder($agentId);
        }
        try {
            if ($holdId === null) {
                $holds->add($parked, $dispatch?->stopPrefixId, $dispatch?->browserPrefixId, $direct,
                    protectedClose: $protectedClose, admittedId: $holdId);
            } else {
                if ($protectedClose) {
                    $holds->get($holdId)?->slot?->finish();
                }
                $holds->park($holdId, $parked);
            }
            $hold = $holds->get($holdId);
            if ($hold === null) {
                return AgentDeliveryOutcome::Delivered;
            }
            $hold->awaitingLocalStop = $parked->awaitingPlacement && $hold->agentSignal && $workers?->signalPlacementWaitsForStop($agentId) === true;
            $hold->waitingLocalPlacement = $parked->awaitingPlacement && $workers?->awaitsSignalPlacement($agentId, $hold->agentSignal)
                ? $this->signalHoldPlacement?->observeLocalSignalPlacement($agentId) : null;
            if ($ready) {
                $holds->release($holdId);
            } elseif (!$parked->awaitingPlacement) {
                $this->queueAgentCandidate($holdId, $workers);
            }
            $receipts = $this->placementRefusals->get($agentId);
            if ($requestPlacement !== null && $dispatch?->heldId === $holdId && $parked->awaitingPlacement
                && $receipts !== null && !$receipts->isEmpty()) {
                $repark = WeakReference::create($parked);
                $coverage = $this->placementRefusalCheck($agentId, repark: $repark);
                $dispatch->reparkPlacementAsk = $this->retryReparkedPlacement($holdId, $repark, $workers, $coverage, $requestPlacement);
            } else {
                $requestPlacement?->__invoke();
            }
        } catch (Throwable $failure) {
            return $this->failedSignalPark($holdId, $parked, $failure);
        }
        return AgentDeliveryOutcome::Held;
    }

    /**
     * Forgets undelivered command or HTTP frames, including those a start report already released.
     *
     * Silently, unlike every other way a hold ends: the refusal the other endings write is
     * addressed to the caller, and here the caller is precisely what has gone. A page's held
     * subscribe is dropped the same way and for the same reason
     * (DaemonManager::cancelPendingPageDeliveries).
     *
     * @param string $correlationId Correlation id of the request that was given up on
     * @param ?SignalDispatch $origin Original current lifetime, absent for a root
     * @throws Throwable When the initial cancellation effect fails
     */
    public function dropParkedCommandSignals(string $correlationId, ?SignalDispatch $origin): void
    {
        $state = $this->signalDispatchState();
        $inputTail = $state->admissionSequence + $state->retiredRemaining + $state->intake->getWatermark() - $state->intake->consumed;
        $cancellation = new CommandSignalCancellation(++$state->commandCancellationSequence, $correlationId, $inputTail);
        $state->commandCancellations[$cancellation->id] = $cancellation;
        $state->abandonedCommands[$correlationId] = $cancellation;
        $cleanup = $this->agentSignalHolds()->cancelCorrelation($correlationId);
        // Three exact executing slots; suspended releases remain indexed under their holds.
        foreach ([$state->active, $state->released, $origin] as $dispatch) {
            $payload = $dispatch?->getSignal()?->data;
            if (($payload instanceof CommandRequestDTO || $payload instanceof HttpRequestDTO) && $payload->correlationId === $correlationId) {
                $dispatch->cancel();
            }
        }
        unset($payload);
        $effect = $this->queueSignalEffect(static function () use ($cleanup, $cancellation): Generator {
            yield from $cleanup;
            $cancellation->holdsComplete = true;
        }, $origin);
        if ($origin === null || $origin->isDirect()) {
            $this->advanceInitialSignalEffect($effect);
        }
        $this->markReady();
    }

    /** @return DeliveryCleanup Existing guarded effects, without a strong callback retaining this manager */
    public function deliveryCleanup(): DeliveryCleanup
    {
        return $this->deliveryCleanup ??= $this->createDeliveryCleanup(false);
    }

    /** @return DeliveryCleanup Worker IPC bookkeeping advanced only by guarded dispatch */
    public function workerDeliveryCleanup(): DeliveryCleanup
    {
        return $this->workerDeliveryCleanup ??= $this->createDeliveryCleanup(true);
    }

    /**
     * @param bool $workerDelivery Whether the worker's address index owns ordering for this work
     * @return DeliveryCleanup Scheduler tied to this master's lifetime
     */
    private function createDeliveryCleanup(bool $workerDelivery): DeliveryCleanup
    {
        $manager = WeakReference::create($this);
        return new DeliveryCleanup(static function (Generator $cleanup, ?SignalDispatch $origin = null) use ($manager, $workerDelivery): void {
            $owner = $manager->get();
            if ($owner === null) {
                foreach ($cleanup as $_) {
                }
                return;
            }
            $work = static fn (): Generator => $cleanup;
            if ($workerDelivery) {
                $effect = new SignalDispatch(null, $work, cleanup: $owner->signalDeliveryCleanup());
                $state = $owner->signalDispatchState();
                $owner->inheritEffectPrefixes($state, $effect, $origin ?? $owner->runningPortion);
                $owner->registerSignalEffect($state, $effect);
            } else {
                $effect = $owner->queueSignalEffect($work, $origin);
                if ($origin === null || $origin->isDirect()) {
                    $owner->advanceInitialSignalEffect($effect);
                }
            }
            $owner->markReady();
        });
    }

    /** @return ?DeliveryCleanup Cleanup scheduler only while native dispatch is attached */
    public function signalDeliveryCleanup(): ?DeliveryCleanup
    {
        return !$this->isAttached() ? null : $this->deliveryCleanup();
    }

    /**
     * Native callbacks cue the guarded phase; they never advance a signal.
     *
     * @param EventLoop $eventLoop Exact native base
     * @param ?WorkerServer $workers Current stop and held-agent transport
     * @param AgentManagerDaemon $agents Current reader-interest source
     * @param ?PeerServer $peers Current peer-interest source
     * @throws EventLoopException When native dispatch or an original deadline cannot be armed
     * @throws Throwable When replacement probe disposal fails
     */
    public function attachEventLoop(EventLoop $eventLoop, ?WorkerServer $workers, AgentManagerDaemon $agents, ?PeerServer $peers): void
    {
        $this->detachEventLoop();
        $this->eventLoop = $eventLoop;
        $this->signalDispatchWake = $eventLoop->createReadyWork(static function (): void {
            // The guarded dispatch phase follows source announcements in this iteration.
        });
        $this->signalDispatchNotifier = $this->signalDispatchWake->markReady(...);
        RtRowArena::process()->bindPassWake($this->signalDispatchNotifier);
        $this->signalDispatchState();
        $this->bindSignalDispatchRouter();
        $owner = WeakReference::create($this);
        $wake = WeakReference::create($this->signalDispatchWake);
        $this->identitySignalTimer = $eventLoop->createTimer(static function () use ($owner, $wake): void {
            $dispatcher = $owner->get();
            if ($dispatcher !== null && $wake->get() !== null && $dispatcher->signalDispatchWake === $wake->get()) {
                $dispatcher->identityDeadlinePending = true;
                $dispatcher->queueIdentityDiscovery(deadline: true);
            }
        });
        $this->rearmIdentitySignalTimer();
        $this->signalDispatchWorkerServer = $workers;
        $workers?->setStopDispatchWake($this->signalDispatchNotifier);
        $this->bindSourceInterestDeliverySources($agents, $peers);
        $this->bindParkedSignalOwners($workers);
        $this->wakeRemainder($workers);
    }

    /**
     * @param AgentManagerDaemon $agents Exact current report owner
     * @param ?PeerServer $peers Exact current peer transport
     */
    public function bindSourceInterestDeliverySources(AgentManagerDaemon $agents, ?PeerServer $peers): void
    {
        if (!$this->isAttached()) {
            return;
        }
        if ($this->signalDispatchAgentManager?->get() !== $agents) {
            if ($this->readerInterestDeliveryBinding !== null) {
                $this->signalDispatchAgentManager?->get()?->removeReaderInterestDelivery($this->readerInterestDeliveryBinding);
            }
            $this->signalDispatchAgentManager = WeakReference::create($agents);
            $this->readerInterestDeliveryBinding = $this->sourceInterestDelivery($agents);
            $agents->setReaderInterestDelivery($this->readerInterestDeliveryBinding);
        }
        if ($this->signalDispatchPeerServer?->get() !== $peers) {
            if ($this->sourceInterestDeliveryBinding !== null) {
                $this->signalDispatchPeerServer?->get()?->removeSourceInterestDelivery($this->sourceInterestDeliveryBinding);
            }
            $this->signalDispatchPeerServer = $peers === null ? null : WeakReference::create($peers);
            $this->sourceInterestDeliveryBinding = $peers === null ? null : $this->sourceInterestDelivery($peers);
            if ($this->sourceInterestDeliveryBinding !== null) {
                $peers->setSourceInterestDelivery($this->sourceInterestDeliveryBinding);
            }
        }
    }

    /**
     * @param AgentManagerDaemon|PeerServer $source Original source incarnation
     * @return Closure(Closure(SignalDispatch): Generator<int, void>, bool=, bool=, ?SignalDispatch=): void Weak source observer
     */
    private function sourceInterestDelivery(AgentManagerDaemon|PeerServer $source): Closure
    {
        $owner = WeakReference::create($this);
        $wake = WeakReference::create($this->signalDispatchWake);
        $incarnation = WeakReference::create($source);
        $binding = null;
        $callback = static function (
            Closure $delivery, bool $inheritCause = false, bool $defer = false, ?SignalDispatch $origin = null,
        ) use ($owner, $wake, $incarnation, &$binding): void {
            $dispatcher = $owner->get();
            $source = $incarnation->get();
            if ($dispatcher === null || $source === null || $wake->get() === null
                || $dispatcher->signalDispatchWake !== $wake->get() || !$dispatcher->host->acceptsSignalWork()) {
                return;
            }
            if (($source instanceof AgentManagerDaemon && $dispatcher->signalDispatchAgentManager?->get() === $source
                    && $dispatcher->readerInterestDeliveryBinding === $binding?->get())
                || ($source instanceof PeerServer && $dispatcher->signalDispatchPeerServer?->get() === $source
                    && $dispatcher->sourceInterestDeliveryBinding === $binding?->get())) {
                if ($origin !== null && $origin === $dispatcher->runningPortion && $origin->effectId !== null) {
                    $origin->continueAfterStep($delivery($origin));
                    return;
                }
                $effect = $dispatcher->queueSignalEffect($delivery, null, workerLifecycle: $inheritCause);
                if (!$inheritCause && !$defer) {
                    $dispatcher->advanceInitialSignalEffect($effect);
                }
                $dispatcher->markReady();
            }
        };
        $binding = WeakReference::create($callback);
        return $callback;
    }

    /** Moves only this observer's cue; neither router FIFO is consumed here. */
    private function bindSignalDispatchRouter(): void
    {
        $this->host->noteSignalRouterChanged();
        if ($this->signalDispatchNotifier === null || $this->signalDispatchRouter === Hilos::$sr) {
            return;
        }
        $this->signalDispatchRouter?->removeQueueWake($this->signalDispatchNotifier);
        $this->signalDispatchRouter = Hilos::$sr;
        $this->signalDispatchRouter?->setQueueWake($this->signalDispatchNotifier);
    }

    /** @return bool Whether native dispatch currently owns a wake token */
    public function isAttached(): bool
    {
        return $this->signalDispatchNotifier !== null;
    }

    /** Cues only the existing guarded master phase. */
    public function markReady(): void
    {
        $this->signalDispatchWake?->markReady();
    }

    /** @param ?WorkerServer $workers Current local transport for the runnable predicate */
    public function wakeRemainder(?WorkerServer $workers): void
    {
        $this->signalDispatchWake?->cancel();
        if ($this->signalDispatchWake !== null && $this->hasRunnableSignalDispatch($workers)) {
            $this->signalDispatchWake->markReady();
        }
    }

    /**
     * Reconciles identity incarnations only in the guarded dispatch phase.
     *
     * @throws EventLoopException When identity discovery cannot rearm its original deadline
     */
    public function prepareDispatch(): void
    {
        $this->signalDispatchWake?->cancel();
        if ($this->identityRuntime?->get() !== Hilos::$rt || $this->identityBrowser?->get() !== Hilos::$browser) {
            $this->identityRuntime = Hilos::$rt === null ? null : WeakReference::create(Hilos::$rt);
            $this->identityBrowser = Hilos::$browser === null ? null : WeakReference::create(Hilos::$browser);
            $this->queueIdentityDiscovery();
        }
    }

    /** @param ?string $agentId Changed placement address, absent for a new placement basis */
    public function notePlacementFact(?string $agentId): void
    {
        $this->placementHoldWake?->__invoke($agentId);
    }

    /**
     * @param SignalDTO $signal Original identity-dependent signal
     * @param string $acceptKey Original connection
     * @param string $page Original page
     * @throws EventLoopException When the original identity deadline cannot be armed
     */
    public function parkIdentitySignal(SignalDTO $signal, string $acceptKey, string $page): void
    {
        $this->parkedSignals[++$this->parkedSignalSequence] = new ParkedSignal(
            $signal,
            hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND
                + self::SUBSCRIPTION_IDENTITY_WAIT_TIMEOUT_MS / TimeConstants::MS_PER_SECOND,
        );
        $this->identitySignals()->add($this->parkedSignalSequence, $acceptKey, $page);
        $this->rearmIdentitySignalTimer();
    }

    /** @param PendingPageDelivery $pending Exact attempt and its sole payload owner */
    public function recordPendingPageDelivery(PendingPageDelivery $pending): void
    {
        $this->pendingPageIndex()->record($pending);
        $this->pendingPageDeliveries[$pending->acceptKey][$pending->deliveryId] = $pending;
    }

    /** @param SignalDispatch $dispatch Original failed lifetime */
    public function failPrefixes(SignalDispatch $dispatch): void
    {
        if ($this->signalDispatchState?->stop?->includesDispatch($dispatch)) {
            $this->signalDispatchState->stop->fail();
        }
        if ($this->signalDispatchState?->browsers?->includesDispatch($dispatch)) {
            $this->signalDispatchState->browsers->fail();
        }
    }

    /**
     * @throws Throwable First disposal failure after every independent retained owner has cleared
     */
    public function discard(): void
    {
        $this->deliveryCleanup?->detach();
        $this->workerDeliveryCleanup?->detach();
        $failure = null;
        try {
            $this->detachEventLoop();
        } catch (Throwable $disposalFailure) {
            $failure = $disposalFailure;
        }
        try {
            $this->discardState();
        } catch (Throwable $disposalFailure) {
            $failure ??= $disposalFailure;
        }
        try {
            $this->agentSignalHolds?->discard();
        } catch (Throwable $disposalFailure) {
            $failure ??= $disposalFailure;
        }
        foreach (['agentSignalHolds', 'identitySignals', 'pendingPageIndex', 'identityRuntime', 'identityBrowser'] as $field) {
            try {
                $this->$field = null;
            } catch (Throwable $disposalFailure) {
                $failure ??= $disposalFailure;
            }
        }
        foreach (['parkedSignals', 'pendingPageDeliveries'] as $field) {
            try {
                $this->$field = [];
            } catch (Throwable $disposalFailure) {
                $failure ??= $disposalFailure;
            }
        }
        try {
            $this->placementRefusalCleanup->finish();
        } catch (Throwable $disposalFailure) {
            $failure ??= $disposalFailure;
        }
        $this->identityDeadlinePending = false;
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param string $agentId Address whose accepted receipts are read one at a time
     * @param ?int $before This refusal's place in acceptance order, absent for retry
     * @param ?WeakReference $repark Exact replacement envelope when a release itself requests the check
     * @return PlacementRefusalCheck Check tied to the hold index and its placement binding
     */
    public function placementRefusalCheck(string $agentId, ?int $before = null, ?WeakReference $repark = null): PlacementRefusalCheck
    {
        $generation = $this->signalHoldGeneration;
        $original = $before === null ? null : $this->placementRefusals->get($agentId);
        return new PlacementRefusalCheck(function (int $id) use ($generation, $agentId, $before, $original, $repark): ?array {
            $hold = $this->agentSignalHolds()->get($id);
            if ($generation !== $this->signalHoldGeneration || $hold?->agentId !== $agentId
                || ($repark !== null && (!$hold->isParked() || $hold->parked !== $repark->get()))) {
                return null;
            }
            $receipts = $this->placementRefusals->get($agentId);
            if ($before !== null && ($original !== $receipts || $receipts?->get($before) === null)) {
                return null;
            }
            // Removal cannot invalidate a negative read. An admission can, unless it follows this effect's own receipt.
            $through = $before === null ? ($receipts?->lastAdmission ?? 0) : $before - 1;
            $facts = $receipts === null || $receipts->isEmpty() ? null : $this->signalHoldPlacement?->placementRefusalBasis($agentId);
            return [$hold->agentSignal, $receipts, $through, $facts];
        });
    }

    /**
     * @param Generator<int, int> $candidates Original finite cutoff captured at acceptance
     * @param PlacementRefusalCheck $coverage Earlier receipts on this binding
     * @param PlacementRefusalReceipt $receipt This effect's registration on the admitting binding
     * @return Generator<int, ?int> Visits belonging to this request, with empty steps between ownership checks
     */
    private function ownedPlacementRefusals(Generator $candidates, PlacementRefusalCheck $coverage, PlacementRefusalReceipt $receipt): Generator
    {
        try {
            foreach ($candidates as $id) {
                yield (yield from $coverage->permits($id)) ? $id : null;
            }
        } finally {
            $receipt->retire();
        }
    }

    /**
     * @param string $agentId Address whose waiting holds may already have a verdict
     * @param int $through Last original hold in this retry or settlement
     * @return Generator<int, ?int> Unclaimed hold IDs with empty steps between receipt checks
     */
    private function unclaimedPlacementCandidates(string $agentId, int $through): Generator
    {
        $coverage = $this->placementRefusalCheck($agentId);
        foreach ($this->agentSignalHolds()->agentCandidates($agentId, $through) as $id) {
            yield (yield from $coverage->permits($id)) ? $id : null;
        }
    }

    /**
     * @param int $id Original identity retained across the release
     * @param WeakReference $repark Exact repark that requested placement
     * @param ?WorkerServer $workers Transport used for the placement wait
     * @param PlacementRefusalCheck $coverage Receipt check bound at the instant of repark
     * @param Closure(): void $requestPlacement Original release's placement request
     * @return Generator<int, void> Bounded coverage checks before spending this repark's ask
     * @throws Throwable When the original ordinary placement request fails
     */
    private function retryReparkedPlacement(
        int $id, WeakReference $repark, ?WorkerServer $workers, PlacementRefusalCheck $coverage, Closure $requestPlacement,
    ): Generator {
        if (!(yield from $coverage->permits($id))) {
            return;
        }
        $holds = $this->agentSignalHolds();
        $hold = $holds->get($id);
        $parked = $repark->get();
        if ($parked === null || $hold?->parked !== $parked || !$hold->isParked() || $holds->isCanceled($hold) || $holds->awaitsWorkerLoss($hold)) {
            return;
        }
        $agent = AgentId::fromId($parked->agentId);
        if ($workers !== null && !$this->needsPlacementAsk($hold, $workers, new AgentDestination($agent->type, $agent->index))) {
            return;
        }
        try {
            $requestPlacement();
        } catch (Throwable $failure) {
            $this->failedSignalPark($id, $parked, $failure);
        }
    }

    /**
     * @param ?int $holdId Identity assigned before admission or notification failed
     * @param ParkedAgentSignal $parked Original attempt whose peer can still be waiting
     * @param Throwable $failure Admission or placement request failure
     * @return AgentDeliveryOutcome Outcome already transferred or answered to the peer
     * @throws Throwable When the ordinary caller owns the failure
     */
    private function failedSignalPark(?int $holdId, ParkedAgentSignal $parked, Throwable $failure): AgentDeliveryOutcome
    {
        if ($parked->peerReply === null) {
            throw $failure;
        }
        $holds = $this->agentSignalHolds();
        Logger::warning("Failed to park peer signal to {$parked->agentId}: {$failure->getMessage()}");
        if ($holdId !== null) {
            $hold = $holds->get($holdId);
            // A verdict in the same stack may already have consumed or transferred this wait.
            if ($hold === null || !$hold->isParked() || $hold->parked !== $parked || $holds->awaitsWorkerLoss($hold)) {
                return AgentDeliveryOutcome::Held;
            }
            try {
                $holds->settle($holdId);
            } catch (Throwable $cleanupFailure) {
                // The indexes are already settled when a change notification throws.
                Logger::warning("Failed to finish peer signal cleanup for {$parked->agentId}: {$cleanupFailure->getMessage()}");
            }
        }
        $parked->peerReply->refuse(DeliveryRefusalReason::HandlerFailed);
        return AgentDeliveryOutcome::Delivered;
    }
}
