<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Generator;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Router\SignalRouter;
use Hilos\Socket\Server\WorkerServer;
use WeakMap;
use WeakReference;

/**
 * Finite completion debt, remembered with identities and positions rather than completed payloads.
 */
final class SignalDispatchPrefix
{
    public bool $complete = false;

    public bool $failed = false;

    /** @var WeakMap<self, true> Live boundaries of this master, or just this standalone boundary */
    public readonly WeakMap $livePrefixes;

    private readonly ?int $currentId;

    /** @var ?array{SignalDispatchOriginIndex, WeakReference<SignalRouter>, int} Current assignment at capture */
    private ?array $current;

    /** @var ?WeakMap<SignalDispatchOriginIndex, true> Physical and synthetic indexes this boundary observes */
    private ?WeakMap $indexes;

    /** @var array<int, Generator<int, void>> Unfinished discovery cursors */
    private array $discovery = [];

    /** @var array<int, WeakReference<SignalDispatch>> Only currently active captured ordinary/client lifetimes */
    private array $active = [];

    /** @var array<int, array<int, int>> First position of each pending child interval, keyed by FIFO and inclusive end */
    private array $children = [];

    /** @var array<int, array{SignalRouter, SignalHoldIndex}> Ordered interval ends, including children discovered by a late capture */
    private array $childTails = [];

    /** @var ?WeakMap<AgentSignalHold, true> Live holds inherited from observed cursors */
    private ?WeakMap $observedHolds = null;

    /** Physical boundary that blocked the last validation, including removals by another intake. */
    private ?SignalRouter $waitingRouter = null;

    private int $waitingTail = 0;

    private int $revision = 0;

    private ?int $lastAttemptRevision = null;

    private ?int $attemptRevision = null;

    private ?int $readyRevision = null;

    /** @var ?Generator<int, void, void, bool> Bounded scalar metadata validation */
    private ?Generator $validation = null;

    /**
     * @param int $id Owner-local prefix identity
     * @param ?SignalDispatchIntake $current Current raw reader, absent after a drained takeover
     * @param array<int, array{SignalDispatchOriginIndex, WeakReference<SignalRouter>, int}> $priorInputs Earlier physical FIFO boundaries
     * @param int $holdWatermark Last preexisting held obligation
     * @param int $identityWatermark Last already released identity waiter
     * @param int $peerWatermark Last already received one-hop fan-out
     * @param ?WorkerServer $workerServer Exact stop owner, or null for the final-browser prefix
     * @param ?int $workerGeneration Captured stop generation, absent for the final-browser prefix
     * @param int $effectWatermark Last queued lifecycle cohort at capture
     * @param ?WeakReference<SignalDispatchState> $owner Existing guarded readiness sink
     * @throws LogicException When a stop owner and its generation are not supplied together
     */
    public function __construct(
        public readonly int $id,
        ?SignalDispatchIntake $current,
        private array $priorInputs,
        private readonly int $holdWatermark,
        private readonly int $identityWatermark,
        private readonly int $peerWatermark,
        public readonly ?WorkerServer $workerServer = null,
        public readonly ?int $workerGeneration = null,
        private readonly int $effectWatermark = 0,
        private readonly ?WeakReference $owner = null,
    ) {
        if (($workerServer === null) !== ($workerGeneration === null)) {
            throw new LogicException('Signal dispatch prefix needs its exact stop owner and generation together');
        }
        $this->livePrefixes = $this->owner?->get()?->livePrefixes ?? new WeakMap();
        $this->livePrefixes[$this] = true;
        $this->indexes = new WeakMap();
        $this->currentId = $current?->id;
        $this->current = $current?->physicalBoundary();
        if ($this->current !== null) {
            [$index, , $tail] = $this->current;
            $current->router->observeDispatchPrefix($this, $tail);
            $this->discoverIndex($index, $tail);
        }
        if ($priorInputs !== []) {
            $this->discovery[] = $this->discoverPriorInputs();
        }
    }

    /** @return Generator<int, void> One physical intake or one original membership per visit */
    private function discoverPriorInputs(): Generator
    {
        yield;
        foreach ($this->priorInputs as [$index, $reference, $tail]) {
            if ($index !== ($this->current[0] ?? null)) {
                $reference->get()?->observeDispatchPrefix($this, $tail);
                yield;
                $this->indexes[$index] = true;
                yield from $index->discover($this, $tail);
            }
            yield;
        }
    }

    /**
     * @param SignalDispatchOriginIndex $index Physical origin being handed off or settled
     * @param int $position Earliest contributing position
     * @return bool Whether this boundary owns that position before its discovery visit
     */
    public function includesOrigin(SignalDispatchOriginIndex $index, int $position): bool
    {
        if ($this->failed || $this->complete) {
            return false;
        }
        $tail = $index === ($this->current[0] ?? null) ? $this->current[2] : ($this->priorInputs[spl_object_id($index)][2] ?? 0);
        return $position <= $tail;
    }

    /**
     * @param SignalDispatchOriginIndex $index Original FIFO or captured synthetic cursor
     * @param int $tail Last position included by this boundary
     */
    private function discoverIndex(SignalDispatchOriginIndex $index, int $tail): void
    {
        if ($index->hasWork($tail)) {
            $this->indexes[$index] = true;
            $this->discovery[] = $index->discover($this, $tail);
        }
    }

    /**
     * @param int $intakeId Exact router incarnation
     * @param int $position Original consumed position
     * @param ?SignalRouter $router Physical input, including a child on a later assignment
     * @return bool Whether that envelope belongs to this captured prefix
     */
    public function includesInput(int $intakeId, int $position, ?SignalRouter $router = null): bool
    {
        $router ??= $intakeId === $this->currentId ? ($this->current[1] ?? null)?->get() : null;
        return $router !== null && ($this->includesOrigin($router->dispatchOrigins(), $position) || $this->includesChild($router, $position));
    }

    /** @param SignalRouter $router FIFO that may still hold a captured child */
    public function hasChildInput(SignalRouter $router): bool
    {
        return !$this->complete && !$this->failed && isset($this->childTails[spl_object_id($router)]);
    }

    /**
     * @param SignalRouter $router FIFO receiving a child of a captured portion
     * @param int $position Physical enqueue position
     * @return bool Whether that exact position is in a child window
     */
    public function includesChild(SignalRouter $router, int $position): bool
    {
        if ($this->complete || $this->failed) {
            return false;
        }
        $id = spl_object_id($router);
        $end = ($this->childTails[$id][1] ?? null)?->successor($position - 1);
        return $end !== null && $this->children[$id][$end] <= $position;
    }

    /**
     * @param AgentSignalHold $hold Pending obligation, including a cursor that left the parked state
     * @return bool Whether its original identity or originating frame belongs to this prefix
     */
    public function includesHold(AgentSignalHold $hold): bool
    {
        return !$this->complete && !$this->failed
            && ($hold->id <= $this->holdWatermark || $hold->stopPrefixId === $this->id || $hold->browserPrefixId === $this->id);
    }

    /**
     * @param SignalDispatch $dispatch Newly admitted ordinary or one-hop lifetime
     * @return bool Whether this captured boundary owns the admitted lifetime
     */
    public function track(SignalDispatch $dispatch): bool
    {
        if ($dispatch->heldId !== null) {
            return false;
        }
        $included = $this->includesDispatch($dispatch);
        if ($included) {
            $this->captureActive($dispatch);
        }
        return $included;
    }

    /**
     * Records only input synchronously produced by a captured effect. Unrelated later input
     * ahead of it must be consumed for FIFO, but never inherits this prefix's child ownership.
     *
     * @param SignalRouter $router Exact router receiving the generated frames
     * @param int $first First newly queued position
     * @param int $last Last newly queued position, captured after the synchronous effect
     */
    public function addChildren(SignalRouter $router, int $first, int $last): void
    {
        if ($this->complete || $this->failed || $first > $last) {
            return;
        }
        $id = spl_object_id($router);
        [, $ends] = $this->childTails[$id] ??= [$router, new SignalHoldIndex()];
        // A late capture can find an earlier window through a different parent. Include the adjacent end at first - 1.
        $end = $ends->successor($first - 2);
        while ($end !== null && $this->children[$id][$end] <= $last + 1) {
            $start = $this->children[$id][$end];
            if ($start <= $first && $last <= $end) {
                return;
            }
            $first = min($start, $first);
            $last = max($end, $last);
            unset($this->children[$id][$end]);
            $ends->remove($end);
            $end = $ends->successor($end);
        }
        $this->children[$id][$last] = $first;
        $ends->add($last);
        $router->observeDispatchPrefix($this, 0);
        $this->revision++;
    }

    /**
     * @param SignalRouter $router FIFO whose head advanced after admission or terminal removal
     */
    public function advanceInput(SignalRouter $router): void
    {
        $id = spl_object_id($router);
        if ($this->complete || $this->failed) {
            unset($this->children[$id], $this->childTails[$id]);
            return;
        }
        $ends = $this->childTails[$id][1] ?? null;
        while (($end = $ends?->successor(null)) !== null && $end < $router->dispatchHead) {
            unset($this->children[$id][$end]);
            $ends->remove($end);
        }
        if ($ends?->isEmpty()) {
            unset($this->children[$id], $this->childTails[$id]);
        }
        if ($this->waitingRouter === $router && $router->dispatchHead > $this->waitingTail) {
            $this->waitingRouter = null;
            $this->revision++;
            if ($this->active === []) {
                $this->owner?->get()?->wake();
            }
        }
    }

    /**
     * @param SignalDispatch $dispatch Original envelope's scalar admission metadata
     * @return bool Whether its admitted position belongs to the captured boundary
     */
    public function includesDispatch(SignalDispatch $dispatch): bool
    {
        if ($this->complete || $this->failed) {
            return false;
        }
        return isset($this->active[spl_object_id($dispatch)]) || ($dispatch->intakeId !== null && $dispatch->inputPosition !== null
                && $this->includesInput($dispatch->intakeId, $dispatch->inputPosition, $dispatch->inputRouter))
            || ($dispatch->identityReleaseId !== null && $dispatch->identityReleaseId <= $this->identityWatermark)
            || ($dispatch->peerFanoutId !== null && $dispatch->peerFanoutId <= $this->peerWatermark)
            || ($dispatch->effectId !== null && $dispatch->effectId <= $this->effectWatermark)
            || $dispatch->stopPrefixId === $this->id || $dispatch->browserPrefixId === $this->id;
    }

    /**
     * @param SignalDispatch $dispatch Ordinary or one-hop lifetime already active at capture
     * @param bool $discoverChildren Whether this cursor also introduces an independent successor cohort
     */
    public function captureActive(SignalDispatch $dispatch, bool $discoverChildren = true): void
    {
        $identity = spl_object_id($dispatch);
        if (!$this->complete && !$this->failed && $dispatch->hasWork() && !isset($this->active[$identity])) {
            $this->active[$identity] = WeakReference::create($dispatch);
            $dispatch->observe($this);
            if ($discoverChildren && $dispatch->successorIndex !== null) {
                $this->discoverIndex($dispatch->successorIndex, 1);
            }
            $this->revision++;
        }
    }

    /**
     * @param SignalDispatch $dispatch Captured lifetime settled or canceled by its owner
     */
    public function settle(SignalDispatch $dispatch): void
    {
        $identity = spl_object_id($dispatch);
        if (!$this->complete && !$this->failed && isset($this->active[$identity])) {
            unset($this->active[$identity]);
            $this->revision++;
            $this->owner?->get()?->wake();
        }
    }

    /**
     * @param AgentSignalHold $hold Exact destination inherited from a captured dispatch
     */
    public function captureHold(AgentSignalHold $hold): void
    {
        if (!$this->complete && !$this->failed && !isset($this->observedHolds[$hold])) {
            $this->observedHolds ??= new WeakMap();
            $this->observedHolds[$hold] = true;
            $hold->observe($this);
            $this->revision++;
        }
    }

    /**
     * @param AgentSignalHold $hold Actual pending-obligation mutation
     */
    public function noteHoldChanged(AgentSignalHold $hold): void
    {
        if (!$this->failed && !$this->complete && (isset($this->observedHolds[$hold]) || $this->includesHold($hold))) {
            if ($hold->getSignal() === null && isset($this->observedHolds[$hold])) {
                unset($this->observedHolds[$hold]);
            }
            $this->revision++;
            $this->owner?->get()?->wake();
        }
    }

    /** @param int $id Original ready identity obligation canceled before admission */
    public function noteIdentitySettled(int $id): void
    {
        if (!$this->complete && !$this->failed && $id <= $this->identityWatermark) {
            $this->revision++;
        }
    }

    /** @return bool Whether another finite validation step is runnable, excluding unchanged blocked holds */
    public function hasRunnableValidation(): bool
    {
        if ($this->failed || $this->complete) {
            return false;
        }
        return $this->discovery !== [] || $this->active === [] && !$this->isReadyForAccounting()
            && ($this->validation !== null || $this->revision !== $this->lastAttemptRevision
                || ($this->waitingRouter !== null && $this->waitingRouter->dispatchHead > $this->waitingTail));
    }

    /**
     * @param AgentSignalHolds $holds Existing pending payload owner
     * @param ?int $firstIdentity First still-queued identity release, or null
     * @param ?int $firstPeer First still-queued one-hop fan-out, or null
     * @param ?int $firstEffect First still-queued lifecycle cohort, or null
     */
    public function advanceValidation(AgentSignalHolds $holds, ?int $firstIdentity = null, ?int $firstPeer = null,
        ?int $firstEffect = null): void
    {
        if (!$this->hasRunnableValidation()) {
            return;
        }
        $id = array_key_first($this->discovery);
        if ($id !== null) {
            $probe = $this->discovery[$id];
            if ($probe->valid()) {
                $probe->next();
            }
            if (!$probe->valid()) {
                unset($this->discovery[$id]);
            }
            return;
        }
        if ($this->validation === null) {
            $this->attemptRevision = $this->revision;
            $this->validation = $this->validate($holds, $firstIdentity, $firstPeer, $firstEffect);
        }
        if ($this->validation->valid()) {
            $this->validation->next();
        }
        if (!$this->validation->valid()) {
            $ready = $this->validation->getReturn();
            $this->validation = null;
            $this->lastAttemptRevision = $this->attemptRevision;
            if ($ready && $this->attemptRevision === $this->revision && $this->active === []) {
                $this->readyRevision = $this->revision;
            }
        }
    }

    /** @return bool Whether the whole captured prefix passed validation and still owes successful accounting */
    public function isReadyForAccounting(): bool
    {
        return !$this->failed && !$this->complete && $this->discovery === [] && $this->readyRevision === $this->revision && $this->active === []
            && ($this->workerServer === null || $this->workerGeneration === $this->workerServer->pendingStopDispatch());
    }

    /**
     * The owner calls this only after its existing afterDispatch returned successfully.
     *
     * @throws LogicException When a prefix is completed before its whole captured work settled
     */
    public function completeAfterAccounting(): void
    {
        if (!$this->isReadyForAccounting()) {
            throw new LogicException('Signal dispatch prefix is not ready for accounting completion');
        }
        $this->complete = true;
        $this->releaseObservations();
    }

    /** A failed phase or accounting attempt can never later acknowledge this same prefix. */
    public function fail(): void
    {
        if (!$this->complete && !$this->failed) {
            $this->failed = true;
            $this->releaseObservations();
        }
    }

    /** The outcome is final before the master visits the first reverse registration. */
    private function releaseObservations(): void
    {
        $owner = $this->owner?->get();
        unset($this->livePrefixes[$this]);
        $this->waitingRouter = null;
        $this->validation = null;
        $readers = $this->releaseRouter(($this->current[1] ?? null)?->get());
        if ($readers !== null && count($readers) > 0) {
            // Let the first waiter recheck the same head as soon as the current claim ends.
            $first = $readers->getIterator()->key();
            unset($readers[$first]);
            $first->wake();
        }
        $release = $this->releaseRegistrations($readers);
        if ($owner !== null) {
            $owner->retirePrefix($release);
        } else {
            // Standalone boundaries have no master to resume them.
            foreach ($release as $_) {
            }
        }
    }

    /**
     * @param ?SignalRouter $router FIFO whose ordinary and child ranges are both terminal
     * @return ?WeakMap<SignalDispatchState, true> Readers that were waiting on this FIFO
     */
    private function releaseRouter(?SignalRouter $router): ?WeakMap
    {
        if ($router === null) {
            return null;
        }
        $id = spl_object_id($router);
        unset($this->children[$id], $this->childTails[$id]);
        return $router->releaseDispatchPrefix($this);
    }

    /**
     * @param ?WeakMap<SignalDispatchState, true> $readers Remaining waiters of the original FIFO
     * @return Generator<int, void> One physical registration, reader wake or discovery cursor per step
     */
    private function releaseRegistrations(?WeakMap $readers): Generator
    {
        yield from self::wakeReleasedReaders($readers);
        foreach ($this->priorInputs as [$index, $reference]) {
            if ($index !== ($this->current[0] ?? null)) {
                yield from self::wakeReleasedReaders($this->releaseRouter($reference->get()));
            } else {
                yield;
            }
        }
        while ($this->childTails !== []) {
            yield from self::wakeReleasedReaders($this->releaseRouter($this->childTails[array_key_last($this->childTails)][0]));
        }
        $this->current = null;
        $this->priorInputs = [];
        while ($this->discovery !== []) {
            array_pop($this->discovery);
            yield;
        }
        yield from $this->unsubscribe($this->indexes);
        $this->indexes = null;
        while ($this->active !== []) {
            array_pop($this->active)->get()?->releasePrefix($this);
            yield;
        }
        if ($this->observedHolds !== null) {
            yield from $this->unsubscribe($this->observedHolds);
            $this->observedHolds = null;
        }
    }

    /**
     * @param WeakMap<AgentSignalHold|SignalDispatchOriginIndex, true> $observations Live owners of this boundary's registrations
     * @return Generator<int, void> One registration removed from both ends per step
     */
    private function unsubscribe(WeakMap $observations): Generator
    {
        $entries = $observations->getIterator();
        while ($entries->valid()) {
            $owner = $entries->key();
            $entries->next();
            unset($observations[$owner]);
            $owner->releasePrefix($this);
            unset($owner);
            yield;
        }
    }

    /**
     * @param ?WeakMap<SignalDispatchState, true> $readers Waiters detached from one FIFO
     * @return Generator<int, void> One visit for the FIFO itself, then one per still-live reader
     */
    private static function wakeReleasedReaders(?WeakMap $readers): Generator
    {
        yield;
        $entries = $readers?->getIterator();
        while ($entries?->valid()) {
            $reader = $entries->key();
            $entries->next();
            unset($readers[$reader]);
            $reader->wake();
            unset($reader);
            yield;
        }
    }

    /**
     * @param AgentSignalHolds $holds Existing payload owner
     * @param ?int $firstIdentity First queued identity release at validation start
     * @param ?int $firstPeer First queued one-hop fan-out at validation start
     * @param ?int $firstEffect First queued lifecycle cohort at validation start
     * @return Generator<int, void, void, bool> Whether all captured input and relevant obligations are settled
     */
    private function validate(AgentSignalHolds $holds, ?int $firstIdentity, ?int $firstPeer, ?int $firstEffect): Generator
    {
        yield;
        $this->waitingRouter = null;
        if (($this->current !== null && $this->waitsForInput($this->current[1]->get(), $this->current[2]))
            || ($firstIdentity !== null && $firstIdentity <= $this->identityWatermark)
            || ($firstPeer !== null && $firstPeer <= $this->peerWatermark)
            || ($firstEffect !== null && $firstEffect <= $this->effectWatermark)) {
            return false;
        }
        foreach ($this->priorInputs as [$index, $reference, $tail]) {
            if ($index !== ($this->current[0] ?? null) && $this->waitsForInput($reference->get(), $tail)) {
                return false;
            }
            yield;
        }
        foreach ($this->childTails as [$router, $ends]) {
            $last = $ends->lastIdentity();
            if ($last !== null && $this->waitsForInput($router, $last)) {
                return false;
            }
            yield;
        }
        $blocked = false;
        foreach ($holds->prefixCandidates($this->holdWatermark, $this->id) as $holdId) {
            $hold = $holds->get($holdId);
            if ($hold !== null && $this->includesHold($hold) && $this->waitsForHold($hold)) {
                $blocked = true;
            }
            yield;
        }
        foreach ($this->observedHolds ?? [] as $hold => $_) {
            if ($this->waitsForHold($hold)) {
                $blocked = true;
            }
            yield;
        }
        return !$blocked;
    }

    /** @param AgentSignalHold $hold Pending destination at validation time */
    private function waitsForHold(AgentSignalHold $hold): bool
    {
        return $hold->released || $hold->dispatch?->hasWork() || ($hold->isParked() && $this->workerServer !== null
            && $this->workerServer->isStopDispatchAgent($this->workerGeneration, $hold->agentId));
    }

    /**
     * @param ?SignalRouter $router Physical FIFO if it still has a reader or queued work
     * @param int $tail Physical end of the captured prefix
     * @return bool Whether an original position through that end remains in the FIFO
     */
    private function waitsForInput(?SignalRouter $router, int $tail): bool
    {
        if ($router === null || $router->dispatchHead > $tail) {
            return false;
        }
        $this->waitingRouter = $router;
        $this->waitingTail = $tail;
        return true;
    }
}
