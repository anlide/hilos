<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Generator;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use WeakReference;
use Throwable;
use WeakMap;

/** Process-private progress of the master's existing guarded delivery phase. */
final class SignalDispatchState
{
    public private(set) bool $workerInput = true;

    public int $intakeSequence = 0;

    public int $prefixSequence = 0;

    public int $identitySequence = 0;

    public int $peerSequence = 0;

    public int $effectSequence = 0;

    public int $effectCohortSequence = 0;

    public SignalHoldIndex $effectCohorts;

    /** @var array<int, int> Outstanding FIFO effects per causal family, without payload references */
    public array $effectCohortCounts = [];

    public int $commandCancellationSequence = 0;

    /** Next ready service and admission queue; private to this master's guarded phase. */
    public int $nextService = 0;

    public int $nextAdmission = 0;

    public ?SignalDispatchIntake $intake = null;

    /** First failure of the shutdown hold sweep, retained across its yields until reported. */
    public ?Throwable $shutdownHoldFailure = null;

    /** @var array<int, SignalDispatchIntake> Retired original FIFOs, each with an immutable tail */
    public array $retired = [];

    /** @var array<int, array{SignalDispatchOriginIndex, WeakReference<SignalRouter>, int}> Physical tails accepted before the current assignment */
    public private(set) array $priorInputs = [];

    /** @var array<int, int> Last undrained retired intake on each physical FIFO */
    private array $lastRetired = [];

    public ?SignalDispatch $active = null;

    public ?SignalDispatch $released = null;

    /** @var list<int> Suspended one-agent cursors remain payload-owned and indexed by their holds */
    public array $suspendedReleases = [];

    /** @var array<int, SignalDTO> Ready identity releases; removing the head releases its payload */
    public array $identities = [];

    /** @var array<int, SignalDispatch> Received local-only peer lifetimes, captured on arrival */
    public array $peers = [];

    /** @var array<int, true> Ordered subset of effects that ordinary deliveries can depend on */
    public array $causalEffects = [];

    /** @var array<int, SignalDispatch> Guarded work in admission order, including local worker bookkeeping */
    public array $effects = [];

    /** @var array<int, true> Independent ordinary RT pumps allowed to run while the effect head waits for freeze capacity */
    public array $independentRtEffects = [];

    /** @var array<int, CommandSignalCancellation> Finite cancellation debt, ordered by captured input tail */
    public array $commandCancellations = [];

    /** @var array<string, CommandSignalCancellation> Current caller invalidations until their finite debt settles */
    public array $abandonedCommands = [];

    /** @var array<string, Closure(): Generator<int, void>> Actual address, resume and retry facts awaiting bounded discovery */
    public array $agentDiscoveries = [];

    /** @var ?Generator<int, void> Finite discovery currently spending its guarded service share */
    public ?Generator $agentProbe = null;

    /** @var array<string, Generator<int, void>> Coalesced finite identity facts awaiting their discovery share */
    public array $identityDiscoveries = [];

    /** @var ?Generator<int, void> Current bounded identity discovery, runnable until its finite cohort ends */
    public ?Generator $identityProbe = null;

    /** @var WeakMap<SignalDispatchPrefix, true> Boundaries that can still capture a transition before their discovery visit */
    public readonly WeakMap $livePrefixes;

    public ?SignalDispatchPrefix $stop = null;

    public ?SignalDispatchPrefix $browsers = null;

    /** @var array<int, Generator<int, void>> Terminal observers still releasing their exact registrations */
    public private(set) array $prefixReleases = [];

    /**
     * @param ?SignalRouter $router Initial master input, absent while the published FIFO has another reader
     * @param WeakReference<SignalDispatcher> $dispatcher Readiness sink for this master
     */
    public function __construct(?SignalRouter $router, private readonly WeakReference $dispatcher)
    {
        $this->livePrefixes = new WeakMap();
        $this->effectCohorts = new SignalHoldIndex();
        if ($router !== null) {
            $this->useRouter($router);
        }
    }

    /** Cues this master's guarded phase after a preceding receipt has been released. */
    public function wake(): void
    {
        $this->dispatcher->get()?->markReady();
    }

    /** @param Generator<int, void> $release Terminal prefix work that survives replacement and detach */
    public function retirePrefix(Generator $release): void
    {
        $this->prefixReleases[] = $release;
        $this->wake();
    }

    /** Advances one reverse registration within the master's prefix share. */
    public function advancePrefixRelease(): void
    {
        $id = key($this->prefixReleases);
        $release = $this->prefixReleases[$id];
        try {
            $release->next();
        } finally {
            if (!$release->valid()) {
                unset($this->prefixReleases[$id]);
            }
        }
    }

    /** @param SignalRouter $router FIFO assigned to this dispatcher */
    public function useRouter(SignalRouter $router): void
    {
        $previous = $this->intake;
        if ($previous?->router === $router && $previous->retiredTail === null) {
            return;
        }
        if ($previous !== null) {
            $previous->retire();
            $index = $previous->router->dispatchOrigins();
            $key = spl_object_id($index);
            if ($previous->hasQueuedSignals() || $index->hasWork($previous->getWatermark())) {
                $this->retired[$previous->id] = $previous;
                $this->lastRetired[$key] = $previous->id;
                $this->priorInputs[$key] = $previous->physicalBoundary();
                $this->wake();
            } else {
                $previous->router->releaseIntake($previous);
                $index->releaseReader($this);
                unset($this->priorInputs[$key]);
            }
        }
        $this->intake = new SignalDispatchIntake(++$this->intakeSequence, $router);
        $router->dispatchOrigins()->bind($this);
        $router->assignIntake($this->intake, $this->dispatcher);
    }

    /**
     * @param SignalDispatchIntake $intake Exact incarnation registered to this master
     * @param int $position Original physical position
     * @return bool Whether a pending prefix must track and settle this input's cursor
     */
    public function guardsInput(SignalDispatchIntake $intake, int $position): bool
    {
        foreach ([$this->stop, $this->browsers] as $prefix) {
            if ($prefix !== null && !$prefix->complete && !$prefix->failed
                && $prefix->includesInput($intake->id, $position, $intake->router)) {
                return true;
            }
        }
        return false;
    }

    /** @param bool $available Whether this master's ordinary reader can serve worker-backed DTOs */
    public function setWorkerInput(bool $available): void
    {
        if ($this->workerInput !== $available) {
            $this->workerInput = $available;
            $this->intake?->router->wakeDispatchReaders();
            foreach ($this->retired as $intake) {
                $intake->router->wakeDispatchReaders();
            }
        }
    }

    /**
     * @param bool $withWorkers Whether a worker transport can serve ordinary DTOs
     * @return ?SignalDispatchIntake Oldest serviceable FIFO or a drained incarnation ready for release
     */
    public function runnableIntake(bool $withWorkers): ?SignalDispatchIntake
    {
        foreach ($this->retired as $intake) {
            if (!$intake->hasQueuedSignals() || $intake->router->canAdmitDispatchHead($this, $withWorkers)) {
                return $intake;
            }
        }
        // A takeover freezes the current assignment even if this reader never switches routers.
        if ($this->intake?->hasQueuedSignals()) {
            return $this->intake->router->canAdmitDispatchHead($this, $withWorkers) ? $this->intake : null;
        }
        return $this->intake?->retiredTail === null ? null : $this->intake;
    }

    /** @param SignalDispatchIntake $intake Retired FIFO whose captured prefix has drained */
    public function finishIntake(SignalDispatchIntake $intake): void
    {
        unset($this->retired[$intake->id]);
        $intake->router->releaseIntake($intake);
        $index = $intake->router->dispatchOrigins();
        $key = spl_object_id($index);
        if ($this->intake === $intake) {
            if ($index->hasWork($intake->getWatermark())) {
                $this->priorInputs[$key] = $intake->physicalBoundary();
            }
            $this->intake = null;
        }
        if (($this->lastRetired[$key] ?? null) === $intake->id) {
            unset($this->lastRetired[$key]);
        }
        $this->forgetFinishedOrigins($index);
    }

    /** @param SignalDispatchOriginIndex $index Physical obligations that reached their final terminal */
    public function forgetFinishedOrigins(SignalDispatchOriginIndex $index): void
    {
        $key = spl_object_id($index);
        if (isset($this->lastRetired[$key])) {
            return;
        }
        $tail = $this->priorInputs[$key][2] ?? null;
        if ($tail !== null && $index->hasWork($tail)) {
            return;
        }
        unset($this->priorInputs[$key]);
        if ($index !== $this->intake?->router->dispatchOrigins()) {
            $index->releaseReader($this);
        }
    }

    /**
     * Final departure finishes the remaining incoming worker diagnostics before canceling retained work.
     * The captured prefixes precede any further sends accepted on the current router.
     *
     * @param ?Closure(SignalDispatch): void $beforeReleaseCancel Accounts for the hold whose envelope is owned by the release cursor
     * @param ?Closure(SignalDispatch): void $beforeActiveCancel Accounts for a worker send still owned by the ordinary cursor
     * @param ?Closure(SignalDTO): void $cancelQueued Accounts for an original worker send still waiting in its intake
     * @throws Throwable First disposal failure, after all independent owners and prefix debt have cleared
     */
    public function discard(?Closure $beforeReleaseCancel = null, ?Closure $beforeActiveCancel = null, ?Closure $cancelQueued = null): void
    {
        $failure = $this->shutdownHoldFailure;
        $this->shutdownHoldFailure = null;
        $intakes = $this->retired;
        if ($this->intake !== null) {
            $this->intake->retire();
            $intakes[] = $this->intake;
        }
        $batches = [];
        if ($cancelQueued !== null) {
            $tails = new WeakMap();
            foreach ($intakes as $intake) {
                $tails[$intake->router] ??= [];
                $tails[$intake->router][$intake->id] = $intake->getWatermark();
            }
            foreach ($tails as $router => $ends) {
                $batches += $router->takeQueuedAgentSends($ends, $this);
            }
        }
        foreach ($intakes as $intake) {
            $intake->router->releaseIntake($intake);
            $intake->router->dispatchOrigins()->releaseReader($this);
        }
        foreach ($this->priorInputs as [$index]) {
            $index->releaseReader($this);
        }
        foreach ($intakes as $intake) {
            foreach ($batches[$intake->id] ?? [] as $signal) {
                try {
                    $cancelQueued($signal);
                } catch (Throwable $reportFailure) {
                    $failure ??= $reportFailure;
                }
            }
        }
        foreach ($this->effects as $dispatch) {
            if ($dispatch->receivedAgentSends) {
                try {
                    $dispatch->runPortion(PHP_INT_MAX);
                } catch (Throwable $reportFailure) {
                    $failure ??= $reportFailure;
                }
            }
        }
        $this->stop?->fail();
        $this->browsers?->fail();
        $this->cancelDispatch($this->active, $failure, $beforeActiveCancel);
        $this->cancelDispatch($this->released, $failure, $beforeReleaseCancel);
        foreach ($this->peers as $dispatch) {
            $this->cancelDispatch($dispatch, $failure);
        }
        foreach ($this->effects as $dispatch) {
            $this->cancelDispatch($dispatch, $failure);
        }
        foreach (['active', 'released', 'agentProbe', 'identityProbe', 'stop', 'browsers'] as $field) {
            try {
                $this->$field = null;
            } catch (Throwable $disposalFailure) {
                $failure ??= $disposalFailure;
            }
        }
        foreach (['peers', 'effects', 'causalEffects', 'independentRtEffects', 'effectCohortCounts', 'identities',
            'identityDiscoveries', 'agentDiscoveries', 'retired',
            'suspendedReleases', 'priorInputs', 'lastRetired',
            'commandCancellations', 'abandonedCommands'] as $field) {
            try {
                $this->$field = [];
            } catch (Throwable $disposalFailure) {
                $failure ??= $disposalFailure;
            }
        }
        while ($this->prefixReleases !== []) {
            try {
                $this->advancePrefixRelease();
            } catch (Throwable $disposalFailure) {
                $failure ??= $disposalFailure;
            }
        }
        $this->effectCohorts = new SignalHoldIndex();
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param ?SignalDispatch $dispatch Exact retained owner, absent for an empty slot
     * @param ?Throwable $failure First cleanup failure, retained while independent owners finish
     * @param ?Closure(SignalDispatch): void $beforeCancel Reports an owned send before cancellation releases its envelope
     */
    private function cancelDispatch(?SignalDispatch $dispatch, ?Throwable &$failure, ?Closure $beforeCancel = null): void
    {
        if ($dispatch === null) {
            return;
        }
        try {
            $beforeCancel?->__invoke($dispatch);
        } catch (Throwable $reportFailure) {
            $failure ??= $reportFailure;
        }
        try {
            $dispatch->cancel();
        } catch (Throwable $disposalFailure) {
            $failure ??= $disposalFailure;
        }
    }
}
