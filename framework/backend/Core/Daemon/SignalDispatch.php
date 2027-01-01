<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Generator;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Constants\SignalConstants;
use Hilos\Core\Router\Destination\AgentAddressedDestination;
use Hilos\Core\Router\Destination\Destination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\GroupOperationAuthority;
use Hilos\Core\Router\SignalRouter;
use Hilos\TruthSource\RtReplicaConfirmation;
use Hilos\Socket\Server\WebSocketServer;
use Hilos\Socket\WebSocket\Delivery\DeliveryCleanup;
use Hilos\Socket\WebSocket\Delivery\DeliveryFrame;
use SplQueue;
use Throwable;

/**
 * One master-local delivery lifetime. Completed cursors release their payload before accounting.
 */
final class SignalDispatch
{
    /** Fixed ownership slots; clearing one must not skip another slot after a throwing finalizer. */
    private const array PAYLOAD_FIELDS = [
        'work', 'continuations', 'signal', 'frame', 'release', 'destinations', 'physical', 'reparkPlacementAsk',
        'clientTarget', 'clientServer', 'rtConfirmation', 'groupOperation', 'onAdmissionFailure', 'translatedGroup',
    ];

    private const array PAYLOAD_MAPS = ['agentsDelivered', 'predecessorsChecked'];

    public SignalDispatchPhase $phase = SignalDispatchPhase::Admission;

    public ?DeliveryFrame $frame = null;

    public bool $framePrepared = false;

    /** Editions of a translated group's update, in place of the one shared frame. */
    public ?TranslatedGroupFrames $translatedGroup = null;

    public bool $waitingForFreezeBatch = false;

    public ?Throwable $freezeBatchFailure = null;

    public bool $skip = false;

    public ?int $heldId = null;

    public int $precedingHoldWatermark = 0;

    public ?int $preemptHoldId = null;

    /** @var array<string, true> Agent predecessor cohorts already visited by this lifetime */
    public array $predecessorsChecked = [];

    /** FIFO serializing this physical admission until its actual terminal phase. */
    public ?SignalRouter $inputRouter = null;

    /** Independent masters observing this lifetime */
    private ?SignalDispatchObservers $prefixes = null;

    /** Descendants of a non-FIFO cursor that may itself be captured after a handoff. */
    public private(set) ?SignalDispatchOriginIndex $successorIndex = null;

    /** Physical input positions inherited from another cursor, hold or queued child. */
    public ?SignalDispatchOrigins $origins = null;

    public ?int $intakeId = null;

    public ?int $inputPosition = null;

    public ?int $identityReleaseId = null;

    /** Local refusal chosen when this opening's identity wait expired. */
    public ?PageDeliveryRefusal $identityDeadlineRefusal = null;

    public ?int $peerFanoutId = null;

    public ?string $peerOrigin = null;

    public ?string $peerApplyContext = null;

    public bool $placementRecoveryRelay = false;

    public bool $linkBoundUpload = false;

    /** Selected page address from before a peer's synchronous admission attempt. */
    public ?int $remotePageRefusalSourceId = null;

    public ?PeerRequestReply $peerReply = null;

    /** The current addressed attempt passed its local send or peer reply to an indexed hold. */
    public bool $agentDeliveryParked = false;

    public ?RtReplicaConfirmation $rtConfirmation = null;

    public ?GroupOperationAuthority $groupOperation = null;

    public ?int $effectId = null;

    /** Current causal effect family; a settled family is never reused for a later operation. */
    public ?int $effectCohortId = null;

    /** Preexisting causal families captured before this delivery's first guarded step. */
    public ?int $effectCohortWatermark = null;

    public ?int $stopPrefixId = null;

    public ?int $browserPrefixId = null;

    public bool $clientResolved = false;

    public ?string $clientAcceptKey = null;

    public ?BrowserDeliveryTarget $clientTarget = null;

    public ?WebSocketServer $clientServer = null;

    /** @var ?Generator<int, ?Destination> Captured ordered destination progress */
    public ?Generator $destinations = null;

    /** @var ?Generator<int, void> Current destination's physical continuation */
    public ?Generator $physical = null;

    /** @var ?Generator<int, void> Receipt checks before the release repeats placement for its original hold */
    public ?Generator $reparkPlacementAsk = null;

    /** @var list<AgentAddressedDestination> Agents already addressed, including refused attempts */
    public array $agentsDelivered = [];

    /** @var ?Closure(): bool Verification authority retained while the original socket awaited identity */
    public ?Closure $windowSubscribeCurrent = null;

    /** This portion stopped on the shared freeze allowance. */
    public private(set) bool $waitingForFreezeBudget = false;

    private ?SignalDTO $signal;

    /** @var ?Generator<int, mixed> Work yields before its first effect and after each bounded step, true on a freeze budget wait */
    private ?Generator $work;

    /** @var ?SplQueue<Generator<int, mixed>> Finite work retained at an executing step's FIFO position */
    private ?SplQueue $continuations = null;

    /** @var array<int, Generator<int, void>> Effect-free retirement cursors retained independently of the work */
    private array $retirements = [];

    /**
     * @param ?SignalDTO $signal Original envelope, absent for a local lifecycle fact
     * @param Closure(self): Generator<int, mixed> $workFactory Binds the continuation to this exact lifetime
     * @param ?ParkedAgentSignal $release Exact one-agent hold being released, or null for ordinary input
     * @param ?DeliveryCleanup $cleanup Existing guarded metadata retirement, absent for standalone consuming lifetimes
     * @param ?Closure(self, AgentDeliveryOutcome=): void $onAdmissionFailure Reports an unwritten send using the current agent address
     * @param bool $receivedAgentSends Whether this effect must settle worker IPC outcomes even at final departure
     */
    public function __construct(
        ?SignalDTO $signal,
        Closure $workFactory,
        public ?ParkedAgentSignal $release = null,
        private readonly ?DeliveryCleanup $cleanup = null,
        public ?Closure $onAdmissionFailure = null,
        public readonly bool $receivedAgentSends = false,
    )
    {
        $this->signal = $signal;
        $this->groupOperation = $release?->groupOperation;
        $this->placementRecoveryRelay = $release?->placementRecoveryRelay ?? false;
        $this->linkBoundUpload = $release?->linkBoundUpload ?? false;
        $this->peerReply = $release?->peerReply;
        $this->work = $workFactory($this);
    }

    /** @param SignalDispatchPrefix $prefix Exact finite boundary observing this cursor */
    public function observe(SignalDispatchPrefix $prefix): void
    {
        ($this->prefixes ??= new SignalDispatchObservers())->register($prefix);
    }

    /** @param SignalDispatchPrefix $prefix Observer whose accounting already ended */
    public function releasePrefix(SignalDispatchPrefix $prefix): void
    {
        $this->prefixes?->remove($prefix);
    }

    /** @param self|AgentSignalHold $successor Effect or held destination accepted from this cursor */
    public function trackSuccessor(self|AgentSignalHold $successor): void
    {
        if ($successor === $this) {
            return;
        }
        if ($this->inputRouter === null) {
            $this->successorIndex ??= new SignalDispatchOriginIndex();
        }
        ($successor->origins ??= new SignalDispatchOrigins($successor))->inherit($this);
        foreach ($this->prefixes?->members() ?? [] as $prefix => $_) {
            if ($successor instanceof self) {
                $prefix->captureActive($successor);
            } else {
                $prefix->captureHold($successor);
            }
        }
    }

    /** @param SignalRouter $router Physical FIFO accepting a child in this portion */
    public function recordChild(SignalRouter $router): void
    {
        if ($this->inputRouter === null) {
            $this->successorIndex ??= new SignalDispatchOriginIndex();
        }
        $child = $router->queuedChildOrigins();
        $child->inherit($this);
        foreach ($this->prefixes?->members() ?? [] as $prefix => $_) {
            $child->capture($prefix);
        }
    }

    /** @return ?SignalDTO Active envelope, absent after settling */
    public function getSignal(): ?SignalDTO
    {
        return $this->signal;
    }

    /** @param SignalDTO $signal Prepared envelope for the remaining destination and delivery steps */
    public function replaceSignal(SignalDTO $signal): void
    {
        $this->signal = $signal;
    }

    /** @return bool Whether this is a synchronous lifetime with no scheduler-owned admission */
    public function isDirect(): bool
    {
        return $this->intakeId === null && $this->heldId === null && $this->identityReleaseId === null
            && $this->peerFanoutId === null && $this->effectId === null;
    }

    /** @return bool Whether another portion can execute work */
    public function hasWork(): bool
    {
        return $this->work !== null;
    }

    /**
     * Keeps a synchronous source decision at this effect's position before its next step.
     *
     * @param Generator<int, mixed> $work Continuation with an effect-free initial yield
     */
    public function continueAfterStep(Generator $work): void
    {
        $this->continuations ??= new SplQueue();
        $this->continuations->enqueue($work);
    }

    /**
     * Registers retirement at admission, even if the delivery never reaches its first step.
     *
     * @param Generator<int, void> $work Effects at this lifetime's FIFO position
     * @param Generator<int, void> $retirement Retirement cursor with an effect-free initial yield
     * @return Generator<int, void> Original effects followed by their retirement steps
     */
    public function withRetirement(Generator $work, Generator $retirement): Generator
    {
        $id = spl_object_id($retirement);
        $this->retirements[$id] = $retirement;
        return $this->walkWithRetirement($work, $retirement, $id);
    }

    /**
     * The generator's first yield is effect-free. next() then performs at most one step,
     * so checking the last yield never executes an extra recipient outside the budget.
     * Exceptions end the cursor and propagate to the existing master guard, without retry.
     *
     * @param int $steps Maximum bounded steps this portion may execute
     * @throws Throwable When a delivery or terminal effect fails
     */
    public function runPortion(int $steps): void
    {
        $this->waitingForFreezeBudget = false;
        if ($steps <= 0 || $this->work === null) {
            return;
        }

        try {
            if ($this->continuations === null && !$this->work->valid()) {
                $this->settle(SignalDispatchPhase::Complete);
                return;
            }
            for ($step = 0; $step < $steps && $this->work !== null; $step++) {
                if ($this->continuations === null) {
                    $this->work->next();
                    $this->waitingForFreezeBudget = $this->work?->current() === true;
                } else {
                    $continuation = $this->continuations->bottom();
                    $continuation->next();
                    $this->waitingForFreezeBudget = $continuation->current() === true;
                    if ($this->continuations !== null && !$continuation->valid()) {
                        $this->continuations->dequeue();
                        if ($this->continuations->isEmpty()) {
                            $this->continuations = null;
                        }
                    }
                    unset($continuation);
                }
                if ($this->work !== null && $this->continuations === null && !$this->work->valid()) {
                    $this->settle(SignalDispatchPhase::Complete);
                }
                if ($this->waitingForFreezeBudget) {
                    break;
                }
            }
        } catch (Throwable $failure) {
            $this->settle(SignalDispatchPhase::Failed, $failure);
        }
    }

    /**
     * Drops undelivered continuation work; an already sent operation is not undone.
     *
     * @throws Throwable First disposal failure, after every owned payload slot has been released
     */
    public function cancel(): void
    {
        if ($this->work !== null) {
            $this->settle(SignalDispatchPhase::Canceled);
        }
    }

    /**
     * Discards a lifetime whose owner failed before entering the continuation itself.
     *
     * @throws Throwable First disposal failure, after every owned payload slot has been released
     */
    public function fail(): void
    {
        if ($this->work !== null) {
            $this->settle(SignalDispatchPhase::Failed);
        }
    }

    /**
     * @param Generator<int, void> $work Original delivery, already registered with its owner
     * @param Generator<int, void> $retirement Effect-free retirement at the same position
     * @param int $id Registered retirement slot
     * @return Generator<int, void> One delivery or retirement step per advance
     */
    private function walkWithRetirement(Generator $work, Generator $retirement, int $id): Generator
    {
        yield from $work;
        yield from $retirement;
        unset($this->retirements[$id]);
    }

    /**
     * Raw carriers end here; detached destination metadata uses the existing guarded cleanup.
     * This portions slot release, not a frame/DTO's decoded tree or PHP allocation costs.
     *
     * @param SignalDispatchPhase $phase Final cursor outcome
     * @param ?Throwable $failure Existing primary failure, preferred to independent disposal failures
     * @throws Throwable Primary or first disposal failure, after all independent slots have cleared
     */
    private function settle(SignalDispatchPhase $phase, ?Throwable $failure = null): void
    {
        $this->origins?->observeTransition();
        $this->phase = $phase;
        $this->waitingForFreezeBudget = false;
        if ($phase === SignalDispatchPhase::Failed && $this->onAdmissionFailure !== null) {
            try {
                ($this->onAdmissionFailure)($this);
            } catch (Throwable $reportFailure) {
                $failure ??= $reportFailure;
            }
        }
        $source = $this->signal?->signalSource;
        if ($source instanceof PendingPageRefusalSource) {
            $source->finishDispatch($this->signal->signalName->getName() === SignalConstants::DELIVERY_COMPLETE);
        } elseif ($source instanceof PendingPageRecoverySource) {
            $source->finishDispatch();
        }
        try {
            $this->cleanup?->resumeRetirements($this->retirements, $this);
            $this->retirements = [];
        } catch (Throwable $disposalFailure) {
            $failure ??= $disposalFailure;
        }
        foreach (self::PAYLOAD_FIELDS as $field) {
            try {
                $this->$field = null;
            } catch (Throwable $disposalFailure) {
                $failure ??= $disposalFailure;
            }
        }
        foreach (self::PAYLOAD_MAPS as $field) {
            try {
                if ($this->cleanup === null) {
                    $this->$field = [];
                } else {
                    $this->cleanup->retire($this->$field, $this);
                }
            } catch (Throwable $disposalFailure) {
                $failure ??= $disposalFailure;
            }
        }
        $observers = $this->prefixes;
        $this->prefixes = null;
        foreach ($observers?->members() ?? [] as $prefix => $_) {
            if ($phase === SignalDispatchPhase::Failed || $failure !== null) {
                $prefix->fail();
            } else {
                $prefix->settle($this);
            }
        }
        $this->successorIndex = null;
        $this->origins = null;
        $this->inputRouter?->settleDispatch($this);
        $this->inputRouter = null;
        if ($failure !== null) {
            throw $failure;
        }
    }
}
