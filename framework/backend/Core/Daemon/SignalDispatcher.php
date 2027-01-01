<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Hilos\Cluster\Peer\Topic\FreezePayloadRetirement;
use Generator;
use Hilos\Cluster\AgentSignalMesh;
use Hilos\Cluster\Exception\ClusterConfigurationException;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerCleanup;
use Hilos\Cluster\Peer\PeerPageAdmission;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\PeerSendAdmission;
use Hilos\Cluster\Peer\DTO\PeerClientSignalDTO;
use Hilos\Cluster\Peer\Session\PeerFrameReply;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Placement\AgentLocation;
use Hilos\Cluster\Placement\AgentLocationKind;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PlacementPause;
use Hilos\Cluster\Placement\PlacementProofMap;
use Hilos\Cluster\Placement\PlacementRecovery;
use Hilos\Constants\AgentConstants;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\SignalConstants;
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
use Hilos\Core\Page\DTO\PageResubscribeSignalData;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalDelivery;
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
use Hilos\Core\Router\LocalAgentSignalSend;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use Hilos\Socket\Server\CommandServer;
use Hilos\Socket\Server\HttpServer;
use Hilos\Socket\Server\LocalSignalWait;
use Hilos\Socket\Server\WebSocketServer;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\WebSocket\DTO\DeliveryCompleteSignalData;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupUnsubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupUpdateSubscriptionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\WebSocket\Delivery\DeliveryCleanup;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use Hilos\TruthSource\RtReplicaConfirmation;
use Hilos\Utils\Logger;
use Random\RandomException;
use Throwable;
use WeakMap;
use Hilos\ProtectedMode\ClusterProtectedMode;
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

    /** @var ?WeakReference<SignalRouter> Published FIFO whose claim this attached reader is waiting for */
    private ?WeakReference $awaitedRouter = null;

    /** @var ?WorkerServer Exact server whose empty stop barrier wakes that same dispatch phase */
    private ?WorkerServer $signalDispatchWorkerServer = null;

    /** @var ?WeakReference<AgentManagerDaemon> Exact report owner bound to this master's source FIFO */
    private ?WeakReference $signalDispatchAgentManager = null;

    /** @var ?WeakReference<PeerServer> Exact source-interest transport on the same guarded source FIFO */
    private ?WeakReference $signalDispatchPeerServer = null;

    /** @var ?Closure(Closure(SignalDispatch): Generator<int, void>, bool=, bool=, ?SignalDispatch=): void Weak peer binding */
    private ?Closure $sourceInterestDeliveryBinding = null;

    /** Bounded shutdown walk; its presence also closes admission of new confirmed local waits. */
    private ?SignalDispatch $shutdownHolds = null;

    private ?ClusterPlacement $signalHoldPlacement = null;

    private ?WorkerServer $signalHoldWorkerServer = null;

    /** @var ?Closure(?string): void Exact local placement binding, independent of readiness */
    private ?Closure $placementHoldWake = null;

    /** @var ?Closure(string, bool=, bool=): void Exact binding to a follower's retry pause */
    private ?Closure $placementRetryWake = null;

    /** @var ?Closure(string): bool Exact local hold whose synchronous retry needs a new pause if the request fails */
    private ?Closure $awaitsPlacementRetry = null;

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

    /** @var ?WeakMap<SignalDispatch, int> Work sleeping until the native loop replenishes the freeze allowance */
    private ?WeakMap $freezeBudgetWaits = null;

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

    /** @internal Synchronous enqueue context across router assignments, restored on every exit and nested portion. */
    public private(set) static ?SignalDispatch $enqueueOrigin = null;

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

    /** Per-agent hold ceiling read once from env on dispatcher creation. */
    private readonly int $maxHeldSignalsPerAgent;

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
        $this->maxHeldSignalsPerAgent = self::resolveMaxHeldPerAgent();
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
            $this->signalDispatchState?->discard(
                beforeReleaseCancel: function (SignalDispatch $released): void {
                    $hold = $released->heldId === null ? null : $this->agentSignalHolds?->get($released->heldId);
                    if ($hold?->dispatch === $released && self::isConfirmedLocalSend($released->getSignal())) {
                        $this->answerShutdownHold($hold);
                    }
                },
                beforeActiveCancel: function (SignalDispatch $active): void {
                    $signal = $active->getSignal();
                    if (self::isConfirmedLocalSend($signal)) {
                        $report = $active->onAdmissionFailure ?? $this->localAdmissionFailure($signal);
                        $report($active, AgentDeliveryOutcome::ShutdownSkipped);
                    }
                },
                cancelQueued: fn (SignalDTO $signal) =>
                    $this->host->answerSignalAgentOutcome(null, $signal, AgentDeliveryOutcome::ShutdownSkipped, null, false),
            );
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
        $entropyFailure = null;
        try {
            if ($this->placementRefusalCleanup->hasPending()) {
                $this->placementRefusalCleanup->advance();
            }
            $this->captureSignalDispatchPrefixes($workers, $shuttingDown);
            $unusedSteps = $this->drainSignals($workers, $browsers, $commands, $http, $peers);
        } catch (RandomException $entropyFailure) {
            throw $entropyFailure;
        } finally {
            try {
                $this->host->afterSignalDispatch();
            } catch (Throwable $accountingFailure) {
                throw $entropyFailure ?? $accountingFailure;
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
        // A small retirement can finish before the master sleeps, using only steps that had no ready service.
        while ($unusedSteps > 0 && $state->prefixReleases !== []) {
            $state->advancePrefixRelease();
            --$unusedSteps;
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
            for ($step = 0; $step < self::AGENT_REPORT_STEPS_PER_PORTION
                && isset($state->effects[$effect->effectId]) && $this->canAdvanceDispatch($effect); $step++) {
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
     * @return int Unused steps available to retire boundaries completed by this pass's accounting
     * @throws InvalidArgumentException When a queued signal cannot be named
     * @throws EnvException When destination configuration is invalid
     * @throws ClusterConfigurationException When a node-addressed destination cannot resolve its node
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    private function drainSignals(
        ?WorkerServer $workerServer, ?WebSocketServer $webSocketServer, ?CommandServer $commandServer,
        ?HttpServer $httpServer, ?PeerServer $peerServer,
    ): int
    {
        $unusedSteps = 0;
        $state = $this->signalDispatchState();
        for ($step = 0; $step < self::SIGNAL_DISPATCH_STEPS_PER_PORTION; $step++) {
            // Retired and current boundaries share the stop slot. Both progress even under continuous intake.
            if ($step % self::SIGNAL_DISPATCH_SCHEDULING_GROUP_STEPS === 0) {
                $validateStop = $state->stop?->hasRunnableValidation() ?? false;
                if ($state->prefixReleases !== [] && ($step === 0 || !$validateStop)) {
                    $state->advancePrefixRelease();
                    continue;
                }
                if ($validateStop) {
                    $state->stop->advanceValidation($this->agentSignalHolds(), key($state->identities), key($state->peers), key($state->effects));
                    continue;
                }
            }
            if ($step % self::SIGNAL_DISPATCH_SCHEDULING_GROUP_STEPS === 1 && ($state->browsers?->hasRunnableValidation() ?? false)) {
                $state->browsers?->advanceValidation($this->agentSignalHolds(), key($state->identities),
                    key($state->peers), key($state->effects));
                continue;
            }
            if ($workerServer !== null && $step % self::SIGNAL_DISPATCH_SCHEDULING_GROUP_STEPS === 2
                && ($state->agentProbe !== null || $state->agentDiscoveries !== [])) {
                if ($state->agentProbe === null) {
                    $key = key($state->agentDiscoveries);
                    $state->agentProbe = $state->agentDiscoveries[$key]();
                    unset($state->agentDiscoveries[$key]);
                }
                $this->advanceSignalDiscovery($state->agentProbe);
                continue;
            }
            if ($workerServer !== null && $step % self::SIGNAL_DISPATCH_SCHEDULING_GROUP_STEPS === 3
                && ($state->identityProbe !== null || $state->identityDiscoveries !== [])) {
                if ($state->identityProbe === null) {
                    $key = key($state->identityDiscoveries);
                    $state->identityProbe = $state->identityDiscoveries[$key];
                    unset($state->identityDiscoveries[$key]);
                }
                $this->advanceSignalDiscovery($state->identityProbe);
                continue;
            }
            $service = $this->selectSignalService($workerServer !== null);
            if ($service === null) {
                ++$unusedSteps;
                continue;
            }
            switch ($service) {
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
                    $this->advanceSignalEffect($this->readySignalEffectId($state));
                    break;
            }
        }
        return $unusedSteps;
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
                self::SIGNAL_RELEASE_SERVICE => $withWorkers && $this->hasRunnableReleasedSignal($state),
                self::SIGNAL_ORDINARY_SERVICE => $this->hasRunnableOrdinarySignal($state, $withWorkers),
                self::SIGNAL_CANCELLATION_SERVICE => $this->readyCommandCancellationId() !== null,
                self::SIGNAL_EFFECT_SERVICE => $this->readySignalEffectId($state) !== null,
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
                $this->settleEffectHold(null, $hold);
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
                $this->settleEffectHold(null, $hold);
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
     * @param ?WorkerServer $workerServer Original worker transport, absent for local browser delivery
     * @param ?WebSocketServer $webSocketServer Original browser transport
     * @param ?CommandServer $commandServer Original command transport
     * @param ?HttpServer $httpServer Original HTTP transport
     * @param ?PeerServer $peerServer Original peer transport
     * @throws Throwable When an original admission, predecessor or delivery fails
     */
    private function advanceOrdinarySignal(?WorkerServer $workerServer, ?WebSocketServer $webSocketServer,
        ?CommandServer $commandServer, ?HttpServer $httpServer, ?PeerServer $peerServer): void
    {
        $state = $this->signalDispatchState();
        if ($state->active !== null) {
            if ($workerServer !== null && $state->active->preemptHoldId !== null) {
                $predecessor = $this->agentSignalHolds()->get($state->active->preemptHoldId);
                if ($predecessor !== null && $this->agentSignalHolds()->isCanceled($predecessor)) {
                    $state->active->preemptHoldId = null;
                    $this->settleEffectHold(null, $predecessor);
                    return;
                }
                if ($predecessor !== null && !$predecessor->isParked()) {
                    unset($predecessor);
                    $this->advanceReleasedSignal($workerServer, $peerServer);
                    return;
                }
                unset($predecessor);
                $state->active->preemptHoldId = null;
            }
            $this->advanceSignalDelivery($state->active);
            return;
        }
        $admission = $this->selectSignalAdmission($workerServer !== null);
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
            $state->active = $this->createSignalDispatch($signal, true, $workerServer, $webSocketServer,
                $commandServer, $httpServer, $peerServer);
            $state->active->identityReleaseId = $identityId;
            $state->active->identityDeadlineRefusal = $identity->identityDeadlineRefusal;
            $state->active->windowSubscribeCurrent = $identity->windowCurrent;
            unset($identity);
        } elseif ($admission === self::SIGNAL_PEER_ADMISSION) {
            $peerId = key($state->peers);
            $state->active = $state->peers[$peerId];
            unset($state->peers[$peerId]);
        } else {
            $intake = $state->runnableIntake($workerServer !== null);
            if (!$intake->hasQueuedSignals()) {
                $state->finishIntake($intake);
                if ($state->intake === null && $this->signalDispatchRouter === $intake->router && $this->signalDispatchNotifier !== null) {
                    $this->signalDispatchRouter->removeQueueWake($this->signalDispatchNotifier);
                    $this->signalDispatchRouter = null;
                }
                return;
            }
            $state->active = $this->admitSignalInput($intake, $workerServer, $webSocketServer,
                $commandServer, $httpServer, $peerServer);
        }
        $this->trackSignalDispatch($state->active);
        unset($signal, $intake);
    }

    /**
     * Admission rotates between ready identity, peer and original input FIFOs. An active
     * lifetime finishes before another is admitted; each FIFO keeps its original head.
     *
     * @param bool $withWorkers Whether this pass can admit ordinary DTOs and identity releases
     * @return int Selected ready queue; callers establish that ordinary work is available
     * @throws LogicException When no ordinary queue is ready
     */
    private function selectSignalAdmission(bool $withWorkers): int
    {
        $state = $this->signalDispatchState();
        for ($candidate = 0; $candidate < self::SIGNAL_ADMISSION_COUNT; $candidate++) {
            $admission = $state->nextAdmission;
            $state->nextAdmission = ($admission + 1) % self::SIGNAL_ADMISSION_COUNT;
            $ready = match ($admission) {
                self::SIGNAL_IDENTITY_ADMISSION => $withWorkers && $state->identities !== [],
                self::SIGNAL_PEER_ADMISSION => $state->peers !== [],
                self::SIGNAL_INPUT_ADMISSION => $state->runnableIntake($withWorkers) !== null,
            };
            if ($ready) {
                return $admission;
            }
        }
        throw new LogicException('No ordinary signal admission is ready');
    }

    /**
     * @internal Register a numbered receipt before enqueue can wake the loop. A write to an
     * already retired FIFO cannot extend its captured tail or move the current binding.
     * @param SignalRouter $router Exact destination FIFO of the ingress IPC
     * @param LocalAgentSignalSend $send Original return handle, unique even across equal worker numbers
     */
    public function recordQueuedWorkerSend(SignalRouter $router, LocalAgentSignalSend $send): void
    {
        $this->assignAvailableRouter($router);
        $router->recordWorkerReceipt($send);
    }

    /** @param ?SignalRouter $router Published FIFO at worker ingress, loop attachment, command cancellation or dispatch */
    private function assignAvailableRouter(?SignalRouter $router): void
    {
        $router = $this->availableRouter($router);
        if ($router !== null) {
            $this->assignSignalRouter($router);
        }
    }

    /**
     * @param ?SignalRouter $router Candidate FIFO at ingress or the current publication
     * @return ?SignalRouter FIFO ready for an assignment in the next guarded portion
     */
    private function availableRouter(?SignalRouter $router): ?SignalRouter
    {
        $claimed = $router?->hasAssignedIntake() ?? false;
        if ($this->isAttached() && $router === Hilos::$sr) {
            $current = $this->signalDispatchState?->intake;
            $this->awaitRouter($claimed && ($current?->router !== $router || $current->retiredTail !== null) ? $router : null);
        }
        return $claimed ? null : $router;
    }

    /** @param ?SignalRouter $router Exact published source to observe until assignment, replacement or detach */
    private function awaitRouter(?SignalRouter $router): void
    {
        $previous = $this->awaitedRouter?->get();
        if ($previous === $router) {
            return;
        }
        $previous?->removeIntakeWaiter($this);
        $router?->awaitIntakeRelease($this);
        $this->awaitedRouter = $router === null ? null : WeakReference::create($router);
    }

    /**
     * @internal
     * @param SignalRouter $router FIFO explicitly assigned by the receiving master
     */
    public function assignSignalRouter(SignalRouter $router): void
    {
        if ($this->awaitedRouter?->get() === $router) {
            $this->awaitRouter(null);
        }
        if ($this->signalDispatchState === null) {
            $this->signalDispatchState = new SignalDispatchState($router, WeakReference::create($this));
        } else {
            $this->signalDispatchState->useRouter($router);
        }
        $router->setSubscriptionCleanup($this->deliveryCleanup());
        $this->bindSignalDispatchRouter();
    }

    /** @return SignalDispatchState Exact original intake and retained guarded progress */
    public function signalDispatchState(): SignalDispatchState
    {
        if ($this->signalDispatchState === null) {
            $this->assignAvailableRouter(Hilos::$sr);
            $this->signalDispatchState ??= new SignalDispatchState(null, WeakReference::create($this));
        }
        return $this->signalDispatchState;
    }

    /**
     * @param SignalDispatchIntake $intake Original consuming router API and its finite position
     * @param ?WorkerServer $workers Worker transport, optional for a local batch
     * @param ?WebSocketServer $browsers Browser transport
     * @param ?CommandServer $commands Command transport
     * @param ?HttpServer $http HTTP transport
     * @param ?PeerServer $peers Peer transport
     * @return SignalDispatch Original admitted lifetime
     */
    private function admitSignalInput(SignalDispatchIntake $intake, ?WorkerServer $workers, ?WebSocketServer $browsers,
        ?CommandServer $commands, ?HttpServer $http, ?PeerServer $peers): SignalDispatch
    {
        $canceled = $intake->router->isDispatchHeadCanceled();
        $signal = $intake->router->dispatchEntry();
        if ($signal instanceof SignalDTO && $signal->signalSource instanceof LocalRequestSource
            && $signal->parkingKey() !== null && $this->host instanceof AbandonedCommandSink) {
            $signal->signalSource->admit($this->host);
        }
        $dispatch = $signal instanceof LocalClientSignalBatch
            ? new SignalDispatch(null, fn(SignalDispatch $dispatch): Generator =>
                $this->localClientSignalDelivery($dispatch, $signal), cleanup: $this->signalDeliveryCleanup())
            : $this->createSignalDispatch($signal, false, $workers, $browsers, $commands, $http, $peers);
        $dispatch->intakeId = $intake->id;
        $dispatch->inputPosition = $intake->router->dispatchHead;
        $intake->consumeSignal($dispatch);
        if ($canceled) {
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
        $effect = $this->precedingSignalEffect($state, $dispatch);
        if ($effect !== null) {
            if ($this->canAdvanceDispatch($effect)) {
                $this->advanceSignalEffect($effect->effectId);
            }
        } elseif ($this->canAdvanceDispatch($dispatch)) {
            $this->advanceOwnedSignal($dispatch);
        }
    }

    /**
     * @param SignalDispatchState $state Original effect FIFO and causal boundaries
     * @param SignalDispatch $dispatch Delivery that may owe an earlier effect
     * @return ?SignalDispatch Oldest prerequisite, including a budget wait
     */
    private function precedingSignalEffect(SignalDispatchState $state, SignalDispatch $dispatch): ?SignalDispatch
    {
        $first = $state->effectCohorts->successor(null);
        if (($first !== null && $first <= ($dispatch->effectCohortWatermark ?? $state->effectCohortSequence))
            || ($dispatch->effectCohortId !== null && isset($state->effectCohortCounts[$dispatch->effectCohortId]))) {
            return $state->effects[key($state->causalEffects)] ?? null;
        }
        return null;
    }

    /**
     * @param ?SignalDispatch $dispatch Actual retained owner slot, cleared before receipt accounting
     * @throws RandomException When delivery encounters an entropy refusal and the master must stop
     * @throws Throwable When the master guard must handle a delivery or cleanup failure
     */
    private function advanceOwnedSignal(?SignalDispatch &$dispatch): void
    {
        $primary = null;
        try {
            $this->runSignalPortion($dispatch, 1);
        } catch (Throwable $failure) {
            $primary = $failure;
            if ($failure instanceof RandomException) {
                throw $failure;
            }
            if (!$dispatch->agentDeliveryParked && !$dispatch->peerReply?->signalAdmitted
                && ($dispatch->heldId === null || $this->agentSignalHolds()->get($dispatch->heldId)?->dispatch === $dispatch)) {
                try {
                    $dispatch->peerReply?->refuse(DeliveryRefusalReason::HandlerFailed);
                } catch (RandomException $replyFailure) {
                    $primary = $replyFailure;
                    throw $replyFailure;
                } catch (Throwable) {
                    throw $failure;
                }
            }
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
                $finished = $dispatch;
                unset($this->freezeBudgetWaits[$finished]);
                $dispatch = null;
                try {
                    if ($finished->heldId !== null) {
                        $hold = $this->agentSignalHolds()->get($finished->heldId);
                        if ($hold?->dispatch === $finished) {
                            $this->agentSignalHolds()->settle($finished->heldId);
                        } elseif (isset($hold->reparkedReleases[$finished])) {
                            unset($hold->reparkedReleases[$finished]);
                        }
                    }
                } catch (Throwable $cleanupFailure) {
                    throw $primary ?? $cleanupFailure;
                }
            }
        }
    }

    /**
     * @param ?Generator<int, void> $probe Finite fact or deadline discovery, runnable until its cohort ends
     * @throws EnvException When the running probe reads invalid placement configuration
     * @throws EventLoopException When discovery encounters a transport or native poll failure
     * @throws Throwable First failure retained by a completed hold probe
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
        $state->setWorkerInput($workers !== null);
        $generation = $workers?->pendingStopDispatch();
        if ($generation !== null && ($state->stop?->workerServer !== $workers || $state->stop?->workerGeneration !== $generation)) {
            $state->stop?->fail();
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
        $prefix = new SignalDispatchPrefix(++$state->prefixSequence, $state->intake, $state->priorInputs,
            $this->agentSignalHolds()->getWatermark(), $state->identitySequence, $state->peerSequence, $workers, $generation,
            $state->effectSequence, WeakReference::create($state));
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
        // Installing the enqueue wake is one finite step, even for an empty or workerless FIFO.
        return $this->availableRouter(Hilos::$sr) !== null || $this->hasRunnableOrdinarySignal($state, $workers !== null)
            || $this->readySignalEffectId($state) !== null || $this->placementRefusalCleanup->hasPending() || $state->prefixReleases !== []
            || $this->readyCommandCancellationId() !== null
            || ($workers !== null && ($state->identityProbe !== null || $state->identityDiscoveries !== []))
            || ($workers !== null && ($state->agentProbe !== null || $state->agentDiscoveries !== []))
            || ($workers !== null && $this->hasRunnableReleasedSignal($state))
            || ($state->stop?->hasRunnableValidation() ?? false)
            || ($state->browsers?->hasRunnableValidation() ?? false)
            || ($generation !== null && ($state->stop?->workerServer !== $workers || $state->stop?->workerGeneration !== $generation));
    }

    /**
     * @param SignalDispatchState $state Original dispatcher FIFO
     * @param bool $withWorkers Whether the worker transport is available
     * @return bool Whether ordinary delivery can advance without waiting for the native freeze owner
     */
    private function hasRunnableOrdinarySignal(SignalDispatchState $state, bool $withWorkers): bool
    {
        if ($state->active !== null) {
            return !$state->active->waitingForFreezeBatch && ($state->active->preemptHoldId !== null
                || $this->canAdvanceDispatch($this->precedingSignalEffect($state, $state->active) ?? $state->active));
        }

        return $state->peers !== [] || ($withWorkers && $state->identities !== []) || $state->runnableIntake($withWorkers) !== null;
    }

    /**
     * @param SignalDispatchState $state Original dispatcher FIFO
     * @return bool Whether a one-agent release can advance without retrying its sleeping predecessor
     */
    private function hasRunnableReleasedSignal(SignalDispatchState $state): bool
    {
        if ($state->released !== null) {
            return $state->released->preemptHoldId !== null
                || $this->canAdvanceDispatch($this->precedingSignalEffect($state, $state->released) ?? $state->released);
        }
        return $state->suspendedReleases !== [] || $this->agentSignalHolds()->hasReleased();
    }

    /**
     * @param SignalDispatchState $state Original effects, including work held at its FIFO position
     * @return ?int First effect ready for service, or an independent RT pump during a freeze wait
     */
    private function readySignalEffectId(SignalDispatchState $state): ?int
    {
        $id = key($state->effects);
        if ($id === null || $this->canAdvanceDispatch($state->effects[$id])) {
            return $id;
        }
        $rt = key($state->independentRtEffects);
        return $rt !== null && $this->canAdvanceDispatch($state->effects[$rt]) ? $rt : null;
    }

    /**
     * @param SignalDispatch $dispatch Lifetime whose budget wait may still belong to this pass
     * @return bool Whether this pass may attempt its next step
     */
    private function canAdvanceDispatch(SignalDispatch $dispatch): bool
    {
        return !$dispatch->waitingForFreezeBudget || !isset($this->freezeBudgetWaits[$dispatch])
            || $this->freezeBudgetWaits[$dispatch] !== $this->eventLoop?->dispatchNumber();
    }

    /** @return ?int Oldest finite caller cancellation ready to forget, excluding unconsumed input */
    private function readyCommandCancellationId(): ?int
    {
        $state = $this->signalDispatchState;
        $id = $state === null ? null : key($state->commandCancellations);
        if ($id === null || !$state->commandCancellations[$id]->holdsComplete) {
            return null;
        }
        return $state->commandCancellations[$id]->pendingEnds === 0 ? $id : null;
    }

    /** @param int $id Exact completed cancellation generation */
    private function settleCommandCancellation(int $id): void
    {
        $state = $this->signalDispatchState();
        $cancellation = $state->commandCancellations[$id];
        unset($state->commandCancellations[$id]);
        if (($state->abandonedCommands[$cancellation->parkingKey] ?? null) === $cancellation) {
            unset($state->abandonedCommands[$cancellation->parkingKey]);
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
     * @param bool $independentRt Whether this ordinary RT pump can advance past a budget wait
     * @return SignalDispatch Newly queued effect, eligible for a separate bounded initial portion
     */
    public function queueSignalEffect(
        Closure $work,
        ?SignalDispatch $origin,
        ?string $peerApplyContext = null,
        ?RtReplicaConfirmation $rtConfirmation = null,
        bool $workerLifecycle = false,
        bool $independentRt = false,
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
        if ($independentRt) {
            $state->independentRtEffects[$effect->effectId] = true;
        }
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
        $origin?->trackSuccessor($effect);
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
                unset($state->effects[$id], $state->causalEffects[$id], $state->independentRtEffects[$id]);
                if ($cohortId !== null && --$state->effectCohortCounts[$cohortId] === 0) {
                    unset($state->effectCohortCounts[$cohortId]);
                    $state->effectCohorts->remove($cohortId);
                }
            }
        }
    }

    /**
     * Run one accepted hold's terminal step under its own origin. The enclosing effect keeps
     * its independently captured cohort and continues to own the remaining candidates.
     *
     * @param ?SignalDispatch $effect Effect visiting the candidate, absent for independent discovery or release
     * @param AgentSignalHold $hold Accepted destination
     * @param ?Closure(): void $refuse Original refusal, absent for page cancellation
     * @param ?Closure(): bool $unarmed Registration already servicing this settlement
     * @param bool $settleBeforeRefusal Whether the reply needs the slot released before it is queued
     * @throws Throwable First refusal or settlement failure after this exact slot has been released
     */
    public function settleEffectHold(
        ?SignalDispatch $effect, AgentSignalHold $hold, ?Closure $refuse = null, ?Closure $unarmed = null, bool $settleBeforeRefusal = false,
    ): void {
        if ($this->agentSignalHolds()->get($hold->id) !== $hold) {
            return;
        }
        $accepted = new SignalDispatch(null, function (SignalDispatch $step) use (
            $effect, $hold, $refuse, $unarmed, $settleBeforeRefusal,
        ): Generator {
            yield;
            $failure = null;
            try {
                $effect?->trackSuccessor($step);
                $hold->trackSuccessor($step);
                $hold->dispatch?->trackSuccessor($step);
                foreach ($hold->reparkedReleases ?? [] as $release => $_) {
                    $release->trackSuccessor($step);
                }
                $state = $this->signalDispatchState();
                foreach ([$state->stop, $state->browsers] as $prefix) {
                    if ($prefix !== null && $prefix->includesHold($hold)) {
                        $prefix->captureActive($step);
                    }
                }
                if (!$settleBeforeRefusal) {
                    $refuse?->__invoke();
                }
            } catch (Throwable $refusalFailure) {
                $failure = $refusalFailure;
            }
            try {
                $this->agentSignalHolds()->settle($hold->id, $unarmed);
                if ($settleBeforeRefusal) {
                    $refuse?->__invoke();
                }
            } catch (Throwable $cleanupFailure) {
                $failure ??= $cleanupFailure;
            }
            if ($failure !== null) {
                throw $failure;
            }
        });
        $accepted->effectCohortId = $effect?->effectCohortId;
        $this->runSignalPortion($accepted, 1);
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
        $envelope = Hilos::$sr->offerAgentSend($signal, null);
        if ($envelope !== $signal) {
            $envelope->localSend->admit(routing: true);
        }
        $dispatch = new SignalDispatch($envelope, fn(SignalDispatch $dispatch): Generator => $this->walkSignal(
            $dispatch, $wasParked, $workerServer, $webSocketServer, $commandServer, $httpServer, $peerServer,
        ), cleanup: $this->signalDeliveryCleanup(), onAdmissionFailure: $this->localAdmissionFailure($envelope));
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
        $hold = $dispatch->heldId === null ? null : $this->agentSignalHolds()->get($dispatch->heldId);
        if ($this->shutdownOwnsHold($hold)) {
            // The bounded shutdown walk will answer and cancel even an already executing release.
            return;
        }
        $canceledHold = $hold !== null && $this->agentSignalHolds()->isCanceled($hold) ? $hold : null;
        if ($canceledHold === null && $hold !== null && $this->agentSignalHolds()->awaitsWorkerLoss($hold)) {
            // A release may already be executing when its worker closes. The loss effect
            // owns its refusal and the transfer of its original stop and browser prefix debt.
            return;
        }
        $stop = $this->signalDispatchState?->stop;
        $stopOwned = $stop !== null && ($dispatch->stopPrefixId === $stop->id || ($hold !== null && $stop->includesHold($hold)));
        $browsers = $this->signalDispatchState?->browsers;
        $browserOwned = $browsers !== null && ($dispatch->browserPrefixId === $browsers->id || ($hold !== null && $browsers->includesHold($hold)));
        unset($hold);
        if ($stopOwned) {
            $stop->captureActive($dispatch);
        }
        if ($browserOwned) {
            $browsers->captureActive($dispatch);
        }
        $previous = $this->runningPortion;
        $previousOrigin = self::$enqueueOrigin;
        self::$enqueueOrigin = $dispatch;
        $this->runningPortion = $dispatch;
        try {
            unset($this->freezeBudgetWaits[$dispatch]);
            if ($canceledHold !== null) {
                $this->settleEffectHold(null, $canceledHold);
            } elseif ($dispatch->groupOperation !== null && !$dispatch->groupOperation->isCurrent()) {
                $this->guardGroupOperation($dispatch);
            } elseif (!$this->host->mayContinueSignalDispatch($dispatch)) {
                $dispatch->cancel();
            } else {
                $dispatch->runPortion($steps);
                if ($dispatch->waitingForFreezeBudget && $this->eventLoop !== null) {
                    $this->freezeBudgetWaits ??= new WeakMap();
                    $this->freezeBudgetWaits[$dispatch] = $this->eventLoop->dispatchNumber();
                }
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
            self::$enqueueOrigin = $previousOrigin;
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
        $signal = Hilos::$sr->prepareActionRoute($dispatch->getSignal());
        $dispatch->replaceSignal($signal);
        $dispatch->phase = SignalDispatchPhase::Destinations;
        $placementFailure = $this->localAdmissionFailure($signal);
        $dispatch->onAdmissionFailure = $placementFailure;
        $dispatch->destinations = Hilos::$sr->destinationCandidates($signal);
        $pendingAgentFailure = null;
        if ($signal->localSend?->placing !== null) {
            // Keep the resolved address across the yield before the first candidate visit.
            $pendingAgentFailure = $this->localAdmissionFailure($signal, self::agentId($signal->localSend->placing));
            $signal->localSend->placing = null;
            $dispatch->onAdmissionFailure = $pendingAgentFailure;
        }
        yield;
        $this->host->beginSignalDestinations($dispatch);

        // Prepare application JSON lazily, once for the signal's whole local fan-out.
        $hasDestination = false;
        foreach ($dispatch->destinations as $destination) {
            if ($dispatch->skip) {
                break;
            }
            if ($destination === null) {
                // Route checks and filtered candidates use the same dispatch budget.
                yield;
                continue;
            }
            $hasDestination = true;
            $dispatch->agentDeliveryParked = false;
            if ($placementFailure !== null && $destination instanceof AgentAddressedDestination) {
                $dispatch->onAdmissionFailure = $this->localAdmissionFailure($signal, self::agentId($destination));
                $pendingAgentFailure = null;
            } else {
                $dispatch->onAdmissionFailure = $pendingAgentFailure ?? $placementFailure;
            }
            $dispatch->physical = $this->walkSignalDestination($dispatch, $destination, $workerServer,
                $webSocketServer, $commandServer, $httpServer, $peerServer);
            yield from $dispatch->physical;
            $dispatch->onAdmissionFailure = $pendingAgentFailure ?? $placementFailure;
            if (!$dispatch->hasWork()) {
                return;
            }
            $dispatch->physical = null;
        }
        $dispatch->destinations = null;
        $this->host->finishUnservedSignal($dispatch, $hasDestination);
        $signal->localSend?->endRoute();
        $dispatch->onAdmissionFailure = null;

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
            } elseif ($destination instanceof WebSocketDestination
                && ($signal->signalSource instanceof PendingPageRefusalSource || $signal->signalSource instanceof PendingPageRecoverySource)) {
                $this->host->finishUnservedSignal($dispatch, false);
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
                    $this->host->answerSignalAgentOutcome($dispatch, $signal, $outcome, self::agentId($destination), false);
                    $dispatch->skip = true;
                    break;
                case AgentDeliveryOutcome::AdmissionFailed:
                case AgentDeliveryOutcome::RemoteUnreachable:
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
                    $this->parkSignalAgent($dispatch, $signal, self::agentId($destination), $workerServer, true,
                        requestPlacement: fn () => $this->host->requireSignalPlacement($dispatch, $destination->agentType, $destination->agentIndex));
                    break;
                case AgentDeliveryOutcome::StartRefused:
                    // The agent belongs here and did not come up; the node already wrote
                    // it down and told the project. The askers are answered as above, and
                    // the signal's other destinations go on: one agent costs only itself.
                    // No placement is asked for - the address is known, it is this node.
                    $this->host->answerSignalAgentOutcome($dispatch, $signal, $outcome, self::agentId($destination), false);
                    break;
                case AgentDeliveryOutcome::Held:
                    // The original send has a continuation outside this walk.
                    // The other destinations can proceed.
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
                SignalDelivery::of($signal)->logDrop("Peer client fanout dropped: {$signalType}/{$signalName} - no peer server", Logger::error(...));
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
            $reply = $signal->data;
            if ($reply instanceof HttpReplyDTO) {
                if ($signal->signalSource instanceof LocalRequestSource) {
                    $signal->signalSource->deliver($reply);
                } else {
                    $source = LocalRequestSource::parked($destination->correlationId);
                    if ($source !== null) {
                        $source->deliver($reply);
                    } elseif ($signal->signalSource->getSource() === SignalSource::AGENT) {
                        HttpServer::reportUnheldReply($destination->correlationId);
                    } else {
                        $httpServer?->deliver($destination->correlationId, $reply);
                    }
                }
            }
        } else {
            // Unknown destination type, skip
            Logger::error("Unknown destination type: " . get_class($destination) . " for signal: {$signalType}/{$signalName}");
        }
    }

    /**
     * The serving ledger keeps its attempt until peer admission. The resolved remote socket
     * decides whether the original token still authorizes a page recovery.
     *
     * @param ?PeerServer $peerServer Peer transport of the serving master
     * @param SignalDTO $signal Addressed page recovery control or refusal phase
     * @param string $acceptKey Connection that admitted the attempt
     * @param ?string $deliveryId Original socket token for a control, absent for completion
     * @param ?Closure(?string): void $retry Standalone return still owed if the socket route cannot take it
     * @param ?Closure(): void $offered Application phase following the standalone return
     * @param ?Closure(): bool $authority Original serving address of a standalone return
     * @param ?PeerPageAdmission $pageAdmission Original socket session for every phase of its admitted return
     * @return Generator<int, void> Existing routing and one bounded peer delivery
     * @throws EnvException When destination placement reads invalid cluster configuration
     * @throws ClusterConfigurationException When a named-node route cannot read its local node
     * @throws InvalidArgumentException When a moderation kind directory is malformed
     * @throws PeerTransportException When the recovery metadata is invalid for the signal
     */
    public function terminalPageRecoveryDelivery(
        ?PeerServer $peerServer, SignalDTO $signal, string $acceptKey, ?string $deliveryId,
        ?Closure $retry = null, ?Closure $offered = null, ?Closure $authority = null, ?PeerPageAdmission $pageAdmission = null,
    ): Generator {
        foreach (Hilos::$sr->destinationCandidates($signal) as $destination) {
            if ($destination instanceof RemoteClientDestination && $destination->acceptKey === $acceptKey) {
                yield from $this->remoteClientSignalDelivery(
                    $peerServer, $destination, $signal, $deliveryId, $retry, $offered, $authority, $pageAdmission,
                );
                return;
            }
            yield;
        }
        $retry?->__invoke(null);
    }

    /**
     * @internal An addressed browser return can run even when there is no worker transport.
     * @param PeerServer $peerServer Peer transport of the serving master
     * @param PeerNodeSession $origin Ingress session of the original action
     * @param string $acceptKey Browser socket validated against the ingress session
     * @param SignalDTO $signal Correlated action refusal addressed to that socket
     * @param Closure(): void $finish Releases the original session's drain obligation
     * @return Generator<int, void> One bounded attempt through the addressed client transport
     * @throws PeerTransportException When the addressed frame cannot be formed
     */
    public function returnUndeliveredPeerAction(
        PeerServer $peerServer, PeerNodeSession $origin, string $acceptKey, SignalDTO $signal, Closure $finish,
    ): Generator {
        yield from $peerServer->addressedDelivery(
            $origin->nodeId, static fn () => $peerServer->sendActionRefusal($origin, $acceptKey, $signal, $finish),
        );
    }

    /**
     * @param ?PeerServer $peerServer Peer transport of this master
     * @param RemoteClientDestination $destination Resolved socket address
     * @param SignalDTO $signal Addressed application signal
     * @param ?string $pageRecoveryDeliveryId Original socket token for terminal recovery
     * @param ?Closure(?string): void $retry Standalone return whose application outcome remains owed
     * @param ?Closure(): void $offered Application phase following the standalone return
     * @param ?Closure(): bool $authority Whether the original return still belongs to this delivery
     * @param ?PeerPageAdmission $pageAdmission Exact original socket session and its return admission
     * @return Generator<int, void> Bounded route lookup and one addressed send
     * @throws PeerTransportException When the recovery metadata is invalid for the signal
     */
    private function remoteClientSignalDelivery(
        ?PeerServer $peerServer,
        RemoteClientDestination $destination,
        SignalDTO $signal,
        ?string $pageRecoveryDeliveryId = null,
        ?Closure $retry = null,
        ?Closure $offered = null,
        ?Closure $authority = null,
        ?PeerPageAdmission $pageAdmission = null,
    ): Generator {
        $address = $signal->signalType->getType() . '/' . $signal->signalName->getName()
            . " -> node {$destination->nodeId} client {$destination->acceptKey}";
        $source = $signal->signalSource;
        if ($source instanceof PendingPageRefusalSource || $source instanceof PendingPageRecoverySource) {
            $source->notePeer($destination->nodeId);
        }
        if ($source instanceof PendingPageRecoverySource && $signal->data instanceof WebSocketSignalData
            && $signal->data->data instanceof PageResubscribeSignalData) {
            $pageAdmission ??= $source->pageAdmission();
            if ($pageAdmission !== null && $pageRecoveryDeliveryId === null
                && is_string($signal->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID] ?? null)) {
                // A queued control can outlive the request boundary. Its wrapper carries the opening proof.
                $signal = new SignalDTO($source, $signal->signalType, $signal->signalName, $signal->data);
            }
        }
        if ($peerServer === null) {
            $retry?->__invoke($destination->nodeId);
            SignalDelivery::of($signal)->logDrop("Peer client signal dropped: {$address} - no peer server", Logger::error(...));
            return;
        }

        $delivered = false;
        $abandoned = false;
        yield from $peerServer->addressedDelivery($destination->nodeId, function () use (
            $peerServer, $destination, $signal, $pageRecoveryDeliveryId, $source, $retry, $offered, $authority,
            $pageAdmission, &$delivered, &$abandoned,
        ): void {
            $current = static fn (): bool => ($destination->original === null || Hilos::$sr->isCurrentClientDestination($destination->original))
                && ((!$source instanceof PendingPageRefusalSource && !$source instanceof PendingPageRecoverySource) || $source->isCurrent())
                && Hilos::$cluster?->clientLocation()?->nodeFor($destination->acceptKey) === $destination->nodeId
                && ($authority === null || $authority());
            if (($destination->original !== null && !Hilos::$sr->isCurrentClientDestination($destination->original))
                || (($retry !== null || $source instanceof PendingPageRefusalSource || $source instanceof PendingPageRecoverySource)
                    && !$current())) {
                $abandoned = true;
                $retry?->__invoke($destination->nodeId);
                return;
            }
            if ($source instanceof PendingPageRecoverySource) {
                $reply = $source->peerReply();
            } elseif ($source instanceof PendingPageRefusalSource) {
                $reply = $source->peerReply($signal->signalName->getName() === SignalConstants::DELIVERY_COMPLETE);
            } elseif ($retry !== null) {
                $reply = new PeerFrameReply(PeerClientSignalDTO::MESSAGE_TYPE, fn () => $retry($destination->nodeId), $offered);
            } else {
                if ($authority?->__invoke() === false) {
                    $abandoned = true;
                    return;
                }
                $delivered = $peerServer->sendSignalToClientNode($destination->nodeId, $destination->acceptKey, $signal, $pageRecoveryDeliveryId);
                return;
            }
            if ($reply === null) {
                $abandoned = true;
                return;
            }
            $generation = $source instanceof PendingPageRecoverySource ? $source->pageMirrorGeneration() : null;
            $admission = $peerServer->sendPageOutcomeToClientNode(
                $destination->nodeId, $destination->acceptKey, $signal, $pageRecoveryDeliveryId, $reply, $current,
                $generation === null ? $pageAdmission : $source->pageAdmission(), $generation,
            );
            if ($admission === PeerSendAdmission::Refused) {
                $reply->reportUnwritten($destination->nodeId, null);
            } elseif ($source instanceof PendingPageRecoverySource) {
                $source->finishPeerAdmission();
            }
            $delivered = $admission === PeerSendAdmission::Accepted;
        });
        if (!$delivered && !$abandoned) {
            $status = $retry !== null || $source instanceof PendingPageRefusalSource || $source instanceof PendingPageRecoverySource
                ? 'pending' : 'dropped';
            SignalDelivery::of($signal)->logDrop("Peer client signal {$status}: {$address} - peer send refused");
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
     * @throws Throwable When the predecessor cohort finishes with a probe or placement failure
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
        if ($batch->freezeWork?->transportLoop() !== null) {
            // Keep the FIFO position and let only the shared freeze owner advance its physical work.
            $dispatch->waitingForFreezeBatch = true;
            $batch->freezeWork->enqueue($this->localFreezeBatch($dispatch, $batch));
            do {
                yield;
            } while ($dispatch->waitingForFreezeBatch);
            if ($dispatch->freezeBatchFailure !== null) {
                throw $dispatch->freezeBatchFailure;
            }
            return;
        }
        while (!$batch->isComplete()) {
            if ($batch->isCurrent?->__invoke() === false) {
                return;
            }
            if ($batch->targetDelivery !== null) {
                $batch->targetDelivery->next();
                if (!$batch->targetDelivery->valid()) {
                    $batch->targetDelivery = null;
                }
                yield;
                continue;
            }
            $target = $batch->consumeTarget();
            if ($target !== null) {
                if (!$dispatch->framePrepared) {
                    $dispatch->frame = $this->host->prepareSignalFrame($batch->signal);
                    $dispatch->framePrepared = true;
                }
                if ($dispatch->frame !== null) {
                    if ($batch->deliverTarget === null) {
                        yield from $this->host->deliverSignalTarget($dispatch, $target, $dispatch->frame, null);
                    } else {
                        $batch->targetDelivery = ($batch->deliverTarget)($target, $dispatch->frame);
                        $batch->targetDelivery->rewind();
                    }
                }
            }
            unset($target);
            yield;
        }
        $batch->onComplete?->__invoke();
    }

    /**
     * @param SignalDispatch $dispatch Existing FIFO obligation, canceled on terminal detach
     * @param LocalClientSignalBatch $batch Original transports and their remaining effects
     * @return Generator<int, int> Actual RT preparation, target visits and browser frame admissions
     */
    private function localFreezeBatch(SignalDispatch $dispatch, LocalClientSignalBatch $batch): Generator
    {
        $mayAdvance = static fn (): bool => $dispatch->hasWork() && $batch->isCurrent?->__invoke() !== false;
        try {
            yield 0;
            if (!$mayAdvance()) {
                return;
            }
            if (($preparation = $batch->takeFreezePreparation()) !== null) {
                foreach ($preparation as $bytes) {
                    yield $bytes;
                    if (!$mayAdvance()) {
                        return;
                    }
                }
            }
            while (!$batch->isComplete()) {
                yield 0;
                if (!$mayAdvance()) {
                    return;
                }
                if ($batch->targetDelivery !== null) {
                    yield from FreezePayloadRetirement::portions(strlen($batch->freezeFrame->json));
                    if (!$mayAdvance()) {
                        return;
                    }
                    $batch->targetDelivery->next();
                    if (!$batch->targetDelivery->valid()) {
                        $batch->targetDelivery = null;
                    }
                    continue;
                }
                $batch->freezeTarget ??= $batch->consumeTarget();
                if ($batch->freezeTarget === null) {
                    continue;
                }
                if (!$batch->freezeFramePrepared) {
                    $frameWork = $batch->freezeFrameWork;
                    if ($frameWork === null) {
                        yield $batch->freezePayloadBytes;
                        if (!$mayAdvance()) {
                            return;
                        }
                        $batch->freezeFrame = $this->host->prepareSignalFrame($batch->signal);
                    } else {
                        while ($frameWork->valid()) {
                            yield $frameWork->current();
                            if (!$mayAdvance()) {
                                return;
                            }
                            $frameWork->next();
                        }
                        $batch->freezeFrame = $frameWork->getReturn();
                    }
                    $batch->freezeFramePrepared = true;
                }
                if ($batch->freezeFrame !== null) {
                    $batch->targetDelivery = $batch->deliverTarget === null
                        ? $this->host->deliverSignalTarget($dispatch, $batch->freezeTarget, $batch->freezeFrame, null)
                        : ($batch->deliverTarget)($batch->freezeTarget, $batch->freezeFrame);
                    $batch->targetDelivery->rewind();
                }
                $batch->freezeTarget = null;
            }
            $batch->onComplete?->__invoke();
        } catch (Throwable $failure) {
            $dispatch->freezeBatchFailure = $failure;
        } finally {
            $dispatch->waitingForFreezeBatch = false;
            $this->markReady();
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
     * @throws InvalidArgumentException When the answer to a translated group's join cannot be named or numbered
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
        $pageSourceId = $hold->remotePageSourceId;
        $release = $hold->parked->nextOwner();
        return new SignalDispatch(
            $release->signal,
            fn(SignalDispatch $dispatch): Generator => $this->walkReleasedAgentSignal($dispatch, $workerServer, $mesh, $pageSourceId),
            $release,
            $this->signalDeliveryCleanup(),
            $release->localOnly ? null : $this->localAdmissionFailure($release->signal, $release->agentId),
        );
    }

    /**
     * @param SignalDTO $signal Original envelope carrying the sender's return connection and send number
     * @param ?string $agentId Selected destination, absent while the router is locating its first candidate
     * @return ?Closure(SignalDispatch, AgentDeliveryOutcome=): void Report while this attempt still owns a confirmed local send
     */
    private function localAdmissionFailure(SignalDTO $signal, ?string $agentId = null): ?Closure
    {
        if ($signal->localSend === null || !SignalDelivery::confirms($signal)) {
            return null;
        }
        return function (
            SignalDispatch $dispatch, AgentDeliveryOutcome $outcome = AgentDeliveryOutcome::AdmissionFailed,
        ) use ($signal, $agentId): void {
            $placing = $signal->localSend->placing;
            $agentId ??= $placing === null ? null : self::agentId($placing);
            if ($signal->localSend->ownsOutcome()) {
                $this->host->answerSignalAgentOutcome($dispatch, $signal, $outcome, $agentId, false);
                $signal->localSend->endRoute();
            }
        };
    }

    /**
     * @param SignalDispatch $dispatch Exact one-agent release lifetime
     * @param WorkerServer $workerServer Worker transport
     * @param ?AgentSignalMesh $mesh Existing peer port
     * @param ?int $pageSourceId Original remote selection of a tracked page held for placement
     * @return Generator<int, void> One addressed attempt with bounded physical peer lookup
     * @throws EnvException When placement configuration is invalid
     * @throws InvalidArgumentException When a refusal cannot be named
     * @throws LogicException When an obligation cannot be parked again
     * @throws Throwable When physical delivery or predecessor cleanup fails
     */
    private function walkReleasedAgentSignal(
        SignalDispatch $dispatch, WorkerServer $workerServer, ?AgentSignalMesh $mesh, ?int $pageSourceId,
    ): Generator {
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
            $outcome = yield from $this->walkPlacementRecovery($dispatch, $workerServer, $mesh, $parked, $agent, $pageSourceId);
        } elseif ($parked->localOnly) {
            yield from $this->agentSignalPredecessors($dispatch, $workerServer, new AgentDestination($agent->type, $agent->index));
            $this->guardGroupOperation($dispatch);
            if (!$dispatch->hasWork() || $this->host->settleReturnedPageAction($signal, $parked->agentId) !== null) {
                return;
            }
            $destination = Hilos::$sr->placeAgentDestination(new AgentDestination($agent->type, $agent->index));
            $destination = $workerServer->confirmedSignalDestination($destination, $signal);
            if ($destination instanceof RemoteAgentDestination) {
                $this->finishPeerHoldOnOtherNode(
                    $parked, $destination, $signal->signalSource instanceof PeerActionRequestSource ? $dispatch->heldId : null,
                );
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
            case AgentDeliveryOutcome::AdmissionFailed:
            case AgentDeliveryOutcome::RemoteUnreachable:
            case AgentDeliveryOutcome::ShutdownSkipped:
            case AgentDeliveryOutcome::StartRefused:
                if ($signal->signalType->getType() === SignalTypeConstants::ACTION
                    && $this->agentSignalHolds()->get($dispatch->heldId)?->dispatch === $dispatch) {
                    $this->agentSignalHolds()->settle($dispatch->heldId);
                }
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
     * @param ?int $pageSourceId Original remote selection of this tracked page
     * @return Generator<int, void, void, AgentDeliveryOutcome> One confirmed delivery attempt, or the same hold parked again
     * @throws Throwable When predecessor, delivery or settlement work fails
     */
    private function walkPlacementRecovery(
        SignalDispatch $dispatch,
        WorkerServer $workers,
        ?AgentSignalMesh $mesh,
        ParkedAgentSignal $parked,
        AgentId $agent,
        ?int $pageSourceId,
    ): Generator {
        $local = new AgentDestination($agent->type, $agent->index);
        yield from $this->agentSignalPredecessors($dispatch, $workers, $local);
        $this->guardGroupOperation($dispatch);
        if (!$dispatch->hasWork()) {
            return AgentDeliveryOutcome::Delivered;
        }

        $outcome = $this->host->settleReturnedPageAction($parked->signal, $parked->agentId)
            ?? $this->placementPageRecoveryOutcome($dispatch, $parked, $pageSourceId);
        if ($outcome !== null) {
            return $outcome;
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
            SignalDelivery::of($parked->signal)->logDrop(
                "Peer recovery signal dropped: agent {$parked->agentId} now runs on node {$location->nodeId}",
            );
            return AgentDeliveryOutcome::StartRefused;
        }

        $destination = new RemoteAgentDestination($location->nodeId, $agent->type, $agent->index);
        if (!$mesh instanceof PeerServer) {
            return $this->host->deliverSignalAgent($dispatch, $workers, $mesh, $destination, $parked->signal);
        }

        $outcome = AgentDeliveryOutcome::Delivered;
        yield from $mesh->addressedDelivery($destination->nodeId,
            function () use ($dispatch, $workers, $mesh, $parked, $agent, $destination, $pageSourceId, &$outcome): void {
                $this->guardGroupOperation($dispatch);
                if (!$dispatch->hasWork()) {
                    return;
                }
                $terminal = $this->host->settleReturnedPageAction($parked->signal, $parked->agentId)
                    ?? $this->placementPageRecoveryOutcome($dispatch, $parked, $pageSourceId);
                if ($terminal !== null) {
                    $outcome = $terminal;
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
     * @param SignalDispatch $dispatch Exact release about to use the replacement placement
     * @param ParkedAgentSignal $parked Original FIFO obligation
     * @param ?int $pageSourceId Original remote address of the tracked attempt
     * @return ?AgentDeliveryOutcome Whether retirement or the original freeze owns this release
     * @throws Throwable When the original hold cannot be parked again
     */
    private function placementPageRecoveryOutcome(SignalDispatch $dispatch, ParkedAgentSignal $parked, ?int $pageSourceId): ?AgentDeliveryOutcome
    {
        if ($pageSourceId === null) {
            return null;
        }
        $pages = $this->pendingPageIndex();
        $pending = $pages->candidate($pageSourceId);
        if ($pending === null) {
            return AgentDeliveryOutcome::Delivered;
        }
        if (!$pages->holdsNodeRecovery($pending)) {
            return null;
        }
        // The departure cursor owns this attempt. Polling a ready placement would only release it again.
        $this->agentSignalHolds()->park($dispatch->heldId, $parked);
        return AgentDeliveryOutcome::Held;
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
        $this->agentSignalHolds()->park($holdId, $parked->nextOwner());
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
        $this->awaitRouter(null);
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
            RtNativeRetirement::unbindWake($this->signalDispatchNotifier);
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
        $this->freezeBudgetWaits = null;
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
            static function (string $agentId) use ($owner): bool {
                $dispatcher = $owner->get();
                return $dispatcher?->agentSignalHolds?->awaitsPeerPlacement($agentId)
                    || $dispatcher?->awaitsPlacementRetry?->__invoke($agentId);
            });
        $workers?->setAgentHoldWake($this->workerHoldWake);
        if ($this->placementRefusalCleanup->hasPending()) {
            $this->markReady();
        }
        $this->queueAgentCandidates('binding', $this->agentSignalHolds()->candidates(), $workers);
    }

    /**
     * @param ?string $agentId Address selected by the notification, or all affected waits
     * @param bool $placement Whether the notification carries a new placement fact
     * @return string Coalescing key for this discovery in the guarded queue
     */
    private static function discoveryKey(?string $agentId, bool $placement): string
    {
        return ($placement ? 'placement:' : 'progress:') . ($agentId === null ? 'all' : 'agent:' . $agentId);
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
        $key = self::discoveryKey($agentId, $placementFact !== null);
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
                        $this->retryPlacementForHold($holds->get($id), $agent, null);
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
     * @throws Throwable First candidate or placement ask failure after the finite walk finishes
     */
    private function probeAgentSignalHolds(WorkerServer $workerServer, Generator $candidates,
        ?SignalDispatch $preempted = null, ?int $placementFact = null, ?Closure $retryCurrent = null): Generator
    {
        yield;
        $discovery = $placementFact === null ? null : WeakReference::create($candidates);
        /** @var array<string, array{AgentId, int}> One ask per address and its last selected hold */
        $placementAsks = [];
        $failure = null;
        foreach ($candidates as $holdId) {
            try {
                $this->probeAgentSignalHold($workerServer, $holdId, $preempted, $discovery, $placementAsks);
            } catch (Throwable $holdFailure) {
                $failure ??= $holdFailure;
            }
            yield;
        }

        foreach ($placementAsks as $agentId => [$agent, $through]) {
            $agentId = (string)$agentId;
            try {
                if (!$this->agentSignalHolds()->awaitsPlacement($agentId, !$workerServer->signalPlacementAskWaits($agentId))) {
                    yield;
                    continue;
                }
                $hold = yield from $this->originalPlacementWait($agent, $agentId, $through, $discovery, $workerServer);
                $parked = $hold?->parked;
                if ($parked !== null && $retryCurrent?->__invoke() !== false
                    && ($placementFact === null || $this->signalHoldPlacement?->invalidateOnDemandAsk($agentId, $placementFact) !== false)
                    && $hold->isParked() && $hold->parked === $parked) {
                    $this->retryPlacementForHold($hold, $agent, $preempted);
                }
            } catch (Throwable $askFailure) {
                $failure ??= $askFailure;
            }
            unset($hold, $parked);
            yield;
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param WorkerServer $workerServer Existing start and protected-resume owner
     * @param int $holdId Exact candidate selected by this fact or predecessor walk
     * @param ?SignalDispatch $preempted Active cursor waiting for a predecessor
     * @param ?WeakReference $discovery Original placement fact's cohort, absent for ordinary visits
     * @param array<string, array{AgentId, int}> $placementAsks Pending addresses and their last selected holds
     * @throws Throwable When probing, releasing or settling this candidate fails
     */
    private function probeAgentSignalHold(WorkerServer $workerServer, int $holdId, ?SignalDispatch $preempted,
        ?WeakReference $discovery, array &$placementAsks): void
    {
        $hold = $this->agentSignalHolds()->get($holdId);
        if ($this->shutdownOwnsHold($hold)) {
            return;
        }
        if ($hold !== null && $this->agentSignalHolds()->isCanceled($hold)) {
            // Settle outside the waiting cursor so a failing predecessor cannot end its successor.
            if ($preempted !== null && ($preempted === $this->signalDispatchState?->released
                || $preempted === $this->signalDispatchState?->active)) {
                $preempted->preemptHoldId = $holdId;
            } else {
                $this->settleEffectHold(null, $hold);
            }
            return;
        }
        if ($hold !== null && $this->agentSignalHolds()->awaitsWorkerLoss($hold)) {
            return;
        }
        if ($hold === null || !$hold->isParked()) {
            if ($preempted !== null && ($hold?->released || ($preempted->heldId === null && $hold?->dispatch !== null))) {
                $preempted->preemptHoldId = $holdId;
            }
            return;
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
            return;
        }

        $destination = $this->locatePlacementHold($hold, $workerServer, new AgentDestination($agent->type, $agent->index));
        if ($destination === null) {
            return;
        }
        if ($destination instanceof RemoteAgentDestination) {
            if ($parked->localOnly) {
                // A frame that already crossed the mesh does not cross it again: the sender
                // named this node, and sending it on would put a third opinion about the host
                // on the wire - two nodes that disagree would pass it back and forth.
                $this->finishPeerHoldOnOtherNode($parked, $destination, $holdId);
                return;
            }

            $this->agentSignalHolds()->release($holdId);
            if ($preempted !== null) {
                $preempted->preemptHoldId = $holdId;
            }
            return;
        }

        if ($parked->signal->signalType->getType() === SignalTypeConstants::AGENT_SIGNAL
            && $workerServer->waitsForSignalWorker($parked->agentId)) {
            return;
        }

        if ($hold->awaitingLocalStop) {
            if ($workerServer->signalPlacementWaitsForStop($parked->agentId)) {
                return;
            }
            $hold->awaitingLocalStop = false;
            if ($this->signalHoldPlacement?->localPlacementId($parked->agentId) === null) {
                // A retained Here can still name the worker that just stopped. Ask once
                // behind its stop, sharing any ask already issued by the IPC recovery.
                $this->selectPlacementHold($placementAsks, $agent, $hold, $discovery);
                return;
            }
        }

        if ($parked->awaitingPlacementOrder) {
            if ($this->host->isSignalAgentStarted($parked->agentId)) {
                $this->agentSignalHolds()->release($holdId);
                if ($preempted !== null) {
                    $preempted->preemptHoldId = $holdId;
                }
                return;
            }

            if ($this->host->isAgentStartUnderWay($workerServer, $parked->agentId)) {
                $parked = $parked->withoutPlacementOrderWait();
            } elseif (!$destination instanceof AgentDestination) {
                $this->agentSignalHolds()->release($holdId);
                if ($preempted !== null) {
                    $preempted->preemptHoldId = $holdId;
                }
                return;
            }
        }

        if ($parked->awaitingResume && !$workerServer->awaitsProtectedModeResume($agent->type, $agent->index)) {
            if ($this->host->isSignalAgentStarted($parked->agentId)) {
                $this->agentSignalHolds()->release($holdId);
                if ($preempted !== null) {
                    $preempted->preemptHoldId = $holdId;
                }
                return;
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
                return;
            }
        }

        if ($parked->awaitingPlacement && $this->host->isAgentStartUnderWay($workerServer, $parked->agentId)) {
            $parked = $parked->withoutPlacementWait();
        }

        if ($discovery !== null && $parked->awaitingPlacement && $destination instanceof AgentDestination
            && !$this->deliveryAwaitsPlacement($workerServer, $destination, $hold)) {
            // A retained Here may still name the stopped worker. Release only when
            // this delivery can move past its placement wait.
            $this->agentSignalHolds()->release($holdId);
            return;
        }

        if ($parked->awaitingPlacement) {
            $this->selectPlacementHold($placementAsks, $agent, $hold, $discovery);
        }

        $this->agentSignalHolds()->park($holdId, $parked);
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
     * @return Generator<int, void, void, ?AgentSignalHold> Exact remaining wait that can spend this retry
     * @throws EnvException When the placement lookup reads invalid cluster configuration
     */
    private function originalPlacementWait(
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
            $parked = $hold?->parked;
            if ($hold?->isParked() && ($discovery === null || $hold->placementDiscovery === $discovery)
                && $hold->parked->awaitingPlacement && !$holds->isCanceled($hold) && !$holds->awaitsWorkerLoss($hold)
                && $this->needsPlacementAsk($hold, $workers, $address) && $hold->isParked() && $hold->parked === $parked) {
                return $hold;
            }
            unset($hold, $parked);
            yield;
        }
        return null;
    }

    /**
     * @param AgentSignalHold $hold Exact delivery whose placement this discovery asks for
     * @param AgentId $agent Its original address
     * @param ?SignalDispatch $preempted Cursor waiting for predecessor discovery
     * @throws EnvException When placement configuration is invalid
     * @throws EventLoopException When the retry deadline cannot be armed
     * @throws Throwable When an ordinary placement attempt fails
     */
    private function retryPlacementForHold(AgentSignalHold $hold, AgentId $agent, ?SignalDispatch $preempted): void
    {
        $parked = $hold->parked;
        // A numbered send owns only its own ask. The older address wait owns the retry timer
        // even when its first envelope is unconfirmed and will never receive a report.
        $origin = $parked->signal->localSend === null && $preempted?->getSignal()?->localSend === null ? $preempted : null;
        $previous = $this->awaitsPlacementRetry;
        $this->awaitsPlacementRetry = static fn (string $id): bool =>
            $id === $hold->agentId && $hold->parked === $parked && $hold->isParked();
        try {
            $this->askForParkedSignal($parked, fn () => $this->host->requireSignalPlacement($origin, $agent->type, $agent->index));
        } catch (EventLoopPollException $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            if ($parked->signal->localSend === null) {
                throw $failure;
            }
            $this->failedSignalPark($hold->id, $parked, $failure, placementRetry: true);
        } finally {
            $this->awaitsPlacementRetry = $previous;
        }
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
        if ($this->shutdownOwnsHold($hold)
            || $parked->recovery !== null || (!$parked->linkBoundUpload && $this->signalHoldPlacement?->placementRecovery($agentId) !== null)
            || $this->host->isAgentStartUnderWay($workers, $agentId)
            || ($hold->agentSignal && ($workers->waitsForSignalWorker($agentId) || $workers->signalPlacementAskWaits($agentId)))) {
            return false;
        }
        $destination = $this->locatePlacementHold($hold, $workers, $address);
        return $destination !== null && $this->deliveryAwaitsPlacement($workers, $destination, $hold);
    }

    /**
     * @param AgentSignalHold $hold Exact original placement visit
     * @param WorkerServer $workers Current worker authority
     * @param AgentDestination $address Type and index already resolved for this envelope
     * @return ?AgentAddressedDestination Current destination, absent when this visit failed
     * @throws Throwable When the original caller owns a lookup failure
     */
    private function locatePlacementHold(AgentSignalHold $hold, WorkerServer $workers, AgentDestination $address): ?AgentAddressedDestination
    {
        $parked = $hold->parked;
        if ($parked->signal->localSend !== null && !Hilos::$sr->isSignalApplicable($parked->signal)) {
            if ($hold->isParked() && $hold->parked === $parked) {
                $this->agentSignalHolds()->settle($hold->id);
            }
            return null;
        }
        try {
            return $workers->confirmedSignalDestination(Hilos::$sr->placeAgentDestination($address), $parked->signal);
        } catch (Throwable $failure) {
            $this->failedSignalPark($hold->id, $parked, $failure);
            return null;
        }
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
        if (!$unresolved || $this->host->canPlaceHeldSignal($parked)) {
            return $unresolved;
        }
        if ($parked->signal->localSend?->finished && $hold->isParked() && $hold->parked === $parked) {
            $this->agentSignalHolds()->settle($hold->id);
        }
        return false;
    }

    /**
     * @param ParkedAgentSignal $parked Ordinary hold already forwarded over the mesh
     * @param RemoteAgentDestination $destination Current host of its agent
     * @param ?int $holdId Hold to settle here, absent when the release owes its own cleanup
     * @throws Throwable When the hold or its original reply cannot be settled
     */
    private function finishPeerHoldOnOtherNode(ParkedAgentSignal $parked, RemoteAgentDestination $destination, ?int $holdId): void
    {
        $signal = $parked->signal;
        if ($parked->peerReply !== null) {
            $parked->peerReply->notDelivered();
        } else {
            SignalDelivery::of($signal)->logDrop("Peer signal dropped: {$signal->signalType->getType()}/{$signal->signalName->getName()}"
                . " -> agent {$parked->agentId} turned up on node {$destination->nodeId} while the frame waited");
        }
        if ($holdId !== null) {
            $this->agentSignalHolds()->settle($holdId);
        }
        if ($parked->peerReply === null && $signal->signalSource instanceof PeerActionRequestSource) {
            $this->host->answerSignalAgentOutcome(null, $signal, AgentDeliveryOutcome::AdmissionFailed, $parked->agentId, true);
        }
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
     * @throws EventLoopException When the next original identity deadline cannot be armed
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
                if ($data instanceof WebSocketGroupSubscribeSignalDTO || $data instanceof WebSocketGroupUpdateSubscriptionSignalDTO
                    || $data instanceof WebSocketGroupUnsubscribeSignalDTO) {
                    $pending = $this->host->groupAdmissionPending($data->acceptKey);
                }
                $identity = $this->identitySignals()->get($id);
                if ($identity !== null && !$this->identitySignals()->isCanceled($identity)
                    && (!$pending || $due)) {
                    if ($pending && $identity->windowCurrent === null) {
                        Logger::error("Subscription of connection {$data->acceptKey} routed without its identity:"
                            . ' it did not arrive within ' . self::SUBSCRIPTION_IDENTITY_WAIT_TIMEOUT_MS . 'ms');
                    }
                    $this->releaseIdentitySignal($id, expired: $pending && $due);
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
     * @param int $id Exact identity wait ready to leave parking
     * @param bool $expired Whether the original deadline found the identity still pending
     * @throws EventLoopException When the next original identity deadline cannot be armed
     */
    private function releaseIdentitySignal(int $id, bool $expired = false): void
    {
        $identity = $this->identitySignals()->get($id);
        $parked = $this->parkedSignals[$id] ?? null;
        if ($identity === null || $parked === null || $this->identitySignals()->isCanceled($identity)) {
            return;
        }
        if (!$expired) {
            $identity->identityDeadlineRefusal = null;
        }
        $identity->stopWindowWatch?->__invoke();
        $identity->stopWindowWatch = null;
        $state = $this->signalDispatchState();
        $state->identities[++$state->identitySequence] = $parked->signal;
        $this->identitySignals()->release($id, $state->identitySequence);
        unset($this->parkedSignals[$id]);
        $this->rearmIdentitySignalTimer();
        $this->signalDispatchWake?->markReady();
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
        }, $this->settleEffectHold(...), $this->maxHeldSignalsPerAgent);
    }

    /** @return IdentitySignalIndex Scalar index over this master's original parked and ready arrays */
    public function identitySignals(): IdentitySignalIndex
    {
        return $this->identitySignals ??= new IdentitySignalIndex(function (IdentitySignalEntry $entry): void {
            $entry->stopWindowWatch?->__invoke();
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
            $this->deliveryCleanup(),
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
     * @param ?PendingPageDelivery $selectedPage Exact address chosen by this placement admission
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
        ?PendingPageDelivery $selectedPage = null,
    ): AgentDeliveryOutcome {
        $payload = $signal->data;
        if ($dispatch !== null && !$dispatch->hasWork()
            && ($payload instanceof CommandRequestDTO || $payload instanceof HttpRequestDTO)
            && isset($this->signalDispatchState->abandonedCommands[$signal->parkingKey()])) {
            return AgentDeliveryOutcome::Delivered;
        }
        $holds = $this->agentSignalHolds();
        $holdId = $dispatch?->heldId;
        if ($holdId !== null && $holds->get($holdId)?->agentId !== $agentId) {
            $holdId = null;
        }
        if ($this->shutdownHolds !== null && self::isConfirmedLocalSend($signal)) {
            $this->host->answerSignalAgentOutcome($dispatch, $signal, AgentDeliveryOutcome::ShutdownSkipped, $agentId, $localOnly);
            return AgentDeliveryOutcome::Delivered;
        }
        $protectedClose = $awaitingResume && $signal->signalType->getType() === SignalTypeConstants::CONNECTION_CLOSE;
        if ($holdId === null && !$protectedClose && $holds->isFull($agentId)) {
            $this->host->answerSignalAgentOutcome($dispatch, $signal, AgentDeliveryOutcome::HoldFull, $agentId, $localOnly);
            return AgentDeliveryOutcome::HoldFull;
        }
        $recovery = $dispatch?->linkBoundUpload ? null
            : ($dispatch?->release?->recovery ?? $recovery ?? Hilos::$cluster?->placement()?->placementRecovery($agentId));
        $source = $signal->signalSource;
        if ($localOnly && $payload instanceof WebSocketActionSignalDTO && $source instanceof PeerActionRequestSource
            && $source->pageSession !== null && $source->actionPageDeliveryId === null && $source->pageDelivery === null && $holdId === null) {
            $prior = $this->pendingPageIndex()->last($payload->acceptKey);
            $predecessor = $prior === null ? null : $holds->pageDeliveryHold($prior);
            $precedingWait = $predecessor?->parked ?? $predecessor?->dispatch?->release;
            if ($precedingWait?->localOnly && $precedingWait->recovery === $recovery && !$holds->isCanceled($predecessor)) {
                $source->bindMatchingPage($prior, $payload, $agentId);
            }
        }
        $parked = new ParkedAgentSignal(
            Hilos::$sr->offerAgentSend($signal, $agentId),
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
                    protectedClose: $protectedClose, admittedId: $holdId, origin: $dispatch);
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
            if (!$hold->isParked() || $hold->parked !== $parked) {
                return AgentDeliveryOutcome::Held;
            }
            if ($selectedPage !== null) {
                $hold->remotePageSourceId = $selectedPage->nodeId === null ? null : $this->pendingPageIndex()->sourceId($selectedPage);
                if ($selectedPage->pageAdmission !== null && !$selectedPage->handoff) {
                    $hold->ordinaryPageAttempt = $selectedPage->actionPageDelivery();
                }
            }
            if ($holds->awaitsWorkerLoss($hold)) {
                return AgentDeliveryOutcome::Held;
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
            } elseif ($requestPlacement !== null) {
                $this->askForParkedSignal($parked, $requestPlacement);
            }
        } catch (Throwable $failure) {
            return $this->failedSignalPark($holdId, $parked, $failure);
        } finally {
            // The admitting cursor can still throw as it returns from a successful park.
            if ($holdId !== null && $dispatch !== null && $holds->get($holdId)?->dispatch !== $dispatch
                && ($dispatch->peerReply !== null || ($signal->localSend !== null && $dispatch->getSignal() === $signal))) {
                $dispatch->agentDeliveryParked = true;
                $dispatch->onAdmissionFailure = null;
            }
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
     * @param ?string $attemptId Master-issued parking identity for this continuation
     * @throws Throwable When the initial cancellation effect fails
     */
    public function dropParkedCommandSignals(string $correlationId, ?SignalDispatch $origin, ?string $attemptId = null): void
    {
        $state = $this->signalDispatchState;
        if ($state === null) {
            return;
        }
        $this->assignAvailableRouter(Hilos::$sr);
        $key = CommandSignalCancellation::key($correlationId, $attemptId);
        $cancellation = new CommandSignalCancellation(++$state->commandCancellationSequence, $key,
            WeakReference::create($state));
        $state->commandCancellations[$cancellation->id] = $cancellation;
        $state->abandonedCommands[$key] = $cancellation;
        foreach ($state->retired as $intake) {
            $intake->router->cancelDispatchInputs($cancellation, $intake);
        }
        $state->intake?->router->cancelDispatchInputs($cancellation, $state->intake);
        $cleanup = $this->agentSignalHolds()->cancelCorrelation($correlationId, $attemptId, $cancellation,
            fn(AgentSignalHold $hold) => $this->settleEffectHold($this->runningPortion, $hold));
        $failure = null;
        foreach ([$state->active, $state->released, $origin] as $dispatch) {
            if ($dispatch?->getSignal()?->parkingKey() !== $key) {
                continue;
            }
            try {
                $hold = $dispatch->heldId === null ? null : $this->agentSignalHolds()->get($dispatch->heldId);
                if ($hold !== null && $this->agentSignalHolds()->isCanceled($hold)) {
                    $this->settleEffectHold(null, $hold);
                } else {
                    $dispatch->cancel();
                }
            } catch (Throwable $cleanupFailure) {
                $failure ??= $cleanupFailure;
            }
        }
        $effect = $this->queueSignalEffect(static fn (): Generator => $cleanup, $origin);
        $this->markReady();
        if ($failure !== null) {
            throw $failure;
        }
        if ($origin === null || $origin->isDirect()) {
            $this->advanceInitialSignalEffect($effect);
        }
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
        return new DeliveryCleanup(static function (
            Generator $cleanup, ?SignalDispatch $origin, bool $receivedAgentSends,
        ) use ($manager, $workerDelivery): void {
            $owner = $manager->get();
            $state = $owner?->retainedState();
            if ($state === null) {
                foreach ($cleanup as $_) {
                }
                return;
            }
            $work = static fn (): Generator => $cleanup;
            if ($workerDelivery) {
                $effect = new SignalDispatch(null, $work, cleanup: $owner->signalDeliveryCleanup(), receivedAgentSends: $receivedAgentSends);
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
        $this->assignAvailableRouter(Hilos::$sr);
        $this->eventLoop = $eventLoop;
        $this->signalDispatchWake = $eventLoop->createReadyWork(static function (): void {
            // The guarded dispatch phase follows source announcements in this iteration.
        });
        $this->signalDispatchNotifier = $this->signalDispatchWake->markReady(...);
        RtRowArena::process()->bindPassWake($this->signalDispatchNotifier);
        RtNativeRetirement::bindWake($this->signalDispatchNotifier);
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
     * @return Closure(Closure(SignalDispatch): Generator<int, int|true|null>, bool=, bool=, ?SignalDispatch=): void Weak source observer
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
        $intake = $this->signalDispatchState->intake;
        if ($this->signalDispatchNotifier === null || $intake === null || $intake->retiredTail !== null) {
            return;
        }
        $this->signalDispatchRouter?->removeQueueWake($this->signalDispatchNotifier);
        $this->signalDispatchRouter = $intake->router;
        $intake->router->setQueueWake($this->signalDispatchNotifier);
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
        if ($this->signalDispatchWake !== null
            && ($this->hasRunnableSignalDispatch($workers) || ($this->freezeBudgetWaits?->count() ?? 0) > 0)) {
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
        $this->assignAvailableRouter(Hilos::$sr);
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
     * @param ?ClusterProtectedMode $mode Coordinator of a code-admitted Maintenance subscribe
     * @param ?Closure(): bool $windowCurrent Original verification authority of that subscribe
     * @param ?PageDeliveryRefusal $identityDeadlineRefusal Exact opening to refuse if its wait expires
     * @throws EventLoopException When the original identity deadline cannot be armed
     */
    public function parkIdentitySignal(
        SignalDTO $signal, string $acceptKey, string $page, ?ClusterProtectedMode $mode = null,
        ?Closure $windowCurrent = null, ?PageDeliveryRefusal $identityDeadlineRefusal = null,
    ): void {
        $id = ++$this->parkedSignalSequence;
        $this->parkedSignals[$id] = new ParkedSignal(
            $signal,
            hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND
                + self::SUBSCRIPTION_IDENTITY_WAIT_TIMEOUT_MS / TimeConstants::MS_PER_SECOND,
        );
        $this->identitySignals()->add($id, $acceptKey, $page);
        $identity = $this->identitySignals()->get($id);
        $identity->identityDeadlineRefusal = $identityDeadlineRefusal;
        if ($mode !== null && $windowCurrent !== null) {
            $identity->windowCurrent = $windowCurrent;
            $owner = WeakReference::create($this);
            $identity->stopWindowWatch = $mode->watchLocalWindowAdmission(
                $windowCurrent, static fn () => $owner->get()?->releaseIdentitySignal($id),
            );
            if ($identity->stopWindowWatch === null) {
                $identity->windowCurrent = static fn (): bool => false;
                $this->releaseIdentitySignal($id);
                return;
            }
        }
        $this->rearmIdentitySignalTimer();
    }

    /** @param PendingPageDelivery $pending Exact attempt and its sole payload owner */
    public function recordPendingPageDelivery(PendingPageDelivery $pending): void
    {
        $this->pendingPageIndex()->record($pending);
        $this->pendingPageDeliveries[$pending->acceptKey][$pending->deliveryId] = $pending;
    }

    /**
     * @internal Associates the worker's existing replies with the transport that wrote its FULL.
     * @param WorkerAgentMessageDTO $message Reply read from the worker FIFO
     * @param WorkerClient $worker Actual ingress IPC
     */
    public function observeWorkerPageMirrorReply(WorkerAgentMessageDTO $message, WorkerClient $worker): void
    {
        $signal = $message->signal;
        $target = $signal->data;
        if ($signal->signalType->getType() !== SignalTypeConstants::WS_USER || !$target instanceof WebSocketSignalData
            || $target->targetAcceptKey === null || $signal->signalSource->getSource() !== SignalSource::AGENT) {
            return;
        }

        $name = $signal->signalName->getName();
        $response = $name === SignalTypeConstants::PAGE_RESPONSE && $target->data instanceof PageResponseSignalData;
        $completion = $name === SignalConstants::DELIVERY_COMPLETE && $target->data instanceof DeliveryCompleteSignalData;
        if (!$response && !$completion) {
            return;
        }
        $token = $completion ? $target->data->deliveryId : ($signal->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID] ?? null);
        $page = $completion ? $target->data->page : $target->data->pageKey;
        if (!is_string($token) || ($response && ($signal->meta[WebSocketPageSubscribeSignalDTO::PAGE] ?? null) !== $page)) {
            return;
        }
        $pending = $this->pendingPageIndex()->get($target->targetAcceptKey, $token);
        $execution = $pending?->mirrorExecution;
        if ($execution === null || $execution->completion !== null || $execution->worker->get() !== $worker
            || $pending->page !== $page || $pending->agentId !== $message->agentId
            || $execution->basis->address->type !== $signal->signalSource->getType()
            || $execution->basis->address->index !== $signal->signalSource->getIndex()) {
            return;
        }

        if ($response) {
            $execution->answered = true;
        } elseif ($execution->answered) {
            $execution->completion = $signal->signalSource;
        }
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

    /** Queue the remaining local outcomes while the originating workers can still read their IPC. */
    public function beginShutdown(): void
    {
        $holds = $this->agentSignalHolds();
        $candidates = $holds->candidates();
        $state = $this->signalDispatchState();
        $this->shutdownHolds ??= $this->queueSignalEffect(function () use ($holds, $candidates, $state): Generator {
            yield;
            foreach ($candidates as $id) {
                $hold = $holds->get($id);
                if ($hold !== null && self::isConfirmedLocalSend($hold->getSignal())) {
                    try {
                        $this->answerShutdownHold($hold);
                    } catch (Throwable $reportFailure) {
                        $state->shutdownHoldFailure ??= $reportFailure;
                    }
                    try {
                        $holds->settle($id);
                    } catch (Throwable $cleanupFailure) {
                        $state->shutdownHoldFailure ??= $cleanupFailure;
                    }
                }
                unset($hold);
                yield;
            }
            if ($state->shutdownHoldFailure !== null) {
                $failure = $state->shutdownHoldFailure;
                $state->shutdownHoldFailure = null;
                throw $failure;
            }
        }, null);
    }

    /** @return bool Whether a shutdown dispatch portion still owes visits to the original holds */
    public function hasPendingShutdownHolds(): bool
    {
        return $this->shutdownHolds?->hasWork() ?? false;
    }

    /**
     * @param ?AgentSignalHold $hold Original entry selected by a release or placement walk
     * @return bool Whether that walk must leave the entry to the shutdown sweep
     */
    private function shutdownOwnsHold(?AgentSignalHold $hold): bool
    {
        return $this->shutdownHolds !== null && self::isConfirmedLocalSend($hold?->getSignal());
    }

    /**
     * @param ?SignalDTO $signal Original envelope, absent once settled
     * @return bool Whether this delivery carries a numbered local outcome
     */
    private static function isConfirmedLocalSend(?SignalDTO $signal): bool
    {
        return $signal?->localSend !== null && SignalDelivery::confirms($signal);
    }

    /**
     * @param AgentSignalHold $hold Unwritten send whose original connection receives the outcome
     * @throws InvalidArgumentException When a signal reply cannot be named
     * @throws InvalidFormatException When a tracked delivery address is malformed
     */
    private function answerShutdownHold(AgentSignalHold $hold): void
    {
        $this->host->answerSignalAgentOutcome($hold->dispatch, $hold->getSignal(), AgentDeliveryOutcome::ShutdownSkipped, $hold->agentId, false);
    }

    /**
     * @throws Throwable First disposal failure after every independent retained owner has cleared
     */
    public function discard(): void
    {
        $this->deliveryCleanup?->detach();
        $this->workerDeliveryCleanup?->detach();
        $failure = $this->signalDispatchState?->shutdownHoldFailure;
        try {
            $this->detachEventLoop();
        } catch (Throwable $disposalFailure) {
            $failure ??= $disposalFailure;
        }
        try {
            $this->discardState();
        } catch (Throwable $disposalFailure) {
            $failure ??= $disposalFailure;
        }
        try {
            $this->agentSignalHolds?->discard(function (AgentSignalHold $hold): void {
                if (self::isConfirmedLocalSend($hold->getSignal())) {
                    $this->answerShutdownHold($hold);
                }
            });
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
            $this->askForParkedSignal($parked, $requestPlacement);
        } catch (Throwable $failure) {
            $this->failedSignalPark($id, $parked, $failure);
        }
    }

    /**
     * @param ParkedAgentSignal $parked Original delivery registered before the placement request
     * @param Closure(): void $requestPlacement Request whose synchronous verdict can queue discovery
     * @throws Throwable When no addressed discovery took over the local send
     */
    private function askForParkedSignal(ParkedAgentSignal $parked, Closure $requestPlacement): void
    {
        if ($parked->signal->localSend === null) {
            $requestPlacement();
            return;
        }

        $key = self::discoveryKey($parked->agentId, true);
        $before = $this->signalDispatchState?->agentDiscoveries[$key] ?? null;
        try {
            $requestPlacement();
        } catch (Throwable $failure) {
            // An addressed fact replaces the queued walk with a fresh cohort that includes this already parked send.
            $discovery = $this->signalDispatchState?->agentDiscoveries[$key] ?? null;
            if ($failure instanceof EventLoopPollException || $discovery === null || $discovery === $before) {
                throw $failure;
            }
            SignalDelivery::of($parked->signal)->logDrop(
                "Placement notification for {$parked->agentId} failed after discovery was queued: {$failure->getMessage()}",
            );
        }
    }

    /**
     * @param ?int $holdId Identity assigned before admission or notification failed
     * @param ParkedAgentSignal $parked Original attempt whose peer can still be waiting
     * @param Throwable $failure Admission or placement request failure
     * @param bool $placementRetry Whether the selected local hold owns this retry even for an unconfirmed send
     * @return AgentDeliveryOutcome Outcome already transferred or answered to the sender
     * @throws Throwable When the ordinary caller owns the failure
     */
    private function failedSignalPark(?int $holdId, ParkedAgentSignal $parked, Throwable $failure, bool $placementRetry = false): AgentDeliveryOutcome
    {
        $local = $parked->signal->localSend !== null && ($placementRetry || SignalDelivery::confirms($parked->signal));
        if (!$local && $parked->peerReply === null) {
            throw $failure;
        }
        $holds = $this->agentSignalHolds();
        SignalDelivery::of($parked->signal)->logDrop("Signal admission to {$parked->agentId} failed: {$failure->getMessage()}");
        if ($holdId !== null) {
            $hold = $holds->get($holdId);
            // A verdict in the same stack may already have consumed or transferred this wait.
            if ($hold === null || !$hold->isParked() || $hold->parked !== $parked || $holds->awaitsWorkerLoss($hold)) {
                return AgentDeliveryOutcome::Held;
            }
            if ($local && $this->signalHoldWorkerServer !== null
                && $this->host->isAgentStartUnderWay($this->signalHoldWorkerServer, $parked->agentId)) {
                return AgentDeliveryOutcome::Held;
            }
            $timer = $this->placementSignalTimers[$parked->agentId] ?? null;
            if ($local && $parked->awaitingPlacement && $timer?->getDeadline() !== null && isset($this->placementSignalDeadlines[$timer])
                && $this->placementSignalDeadlines[$timer] === $this->signalHoldPlacement?->onDemandPause($parked->agentId)) {
                return AgentDeliveryOutcome::Held;
            }
            try {
                $holds->settle($holdId);
            } catch (Throwable $cleanupFailure) {
                // The indexes are already settled when a change notification throws.
                Logger::warning("Failed to finish signal cleanup for {$parked->agentId}: {$cleanupFailure->getMessage()}");
            }
        }
        if ($parked->peerReply !== null) {
            $parked->peerReply->refuse(DeliveryRefusalReason::HandlerFailed);
        } elseif (SignalDelivery::confirms($parked->signal)) {
            $this->host->answerSignalAgentOutcome(null, $parked->signal, AgentDeliveryOutcome::AdmissionFailed, $parked->agentId, false);
        }
        return AgentDeliveryOutcome::Delivered;
    }

    /**
     * Uses the startup ceiling in the daemon. A standalone dispatcher keeps the catalog read
     * and can still be constructed if the accessor is absent or the value is unreadable.
     *
     * @return int Maximum held obligations per addressed agent
     */
    private static function resolveMaxHeldPerAgent(): int
    {
        $env = Hilos::$env;
        if ($env === null) {
            return AgentSignalHolds::MAX_HELD_PER_AGENT;
        }
        try {
            return $env->nodeMemoryCeilings()?->agentSignalHoldMaxPerAgent
                ?? $env[EnvConstants::AGENT_SIGNAL_HOLD_MAX_PER_AGENT]->int();
        } catch (EnvException $failure) {
            Logger::error('Agent signal hold ceiling is unreadable; using default', ['error' => $failure->getMessage()]);

            return AgentSignalHolds::MAX_HELD_PER_AGENT;
        }
    }
}
