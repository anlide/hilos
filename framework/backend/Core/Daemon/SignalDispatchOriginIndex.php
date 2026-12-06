<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Generator;
use WeakMap;
use WeakReference;

/** Live obligations inherited from one FIFO, or from one directly captured cursor. */
final class SignalDispatchOriginIndex
{
    private int $sequence = 0;
    private readonly SignalHoldIndex $live;

    /** @var array<int, WeakReference<SignalDispatchOrigins>> Work at each stable membership */
    private array $entries = [];

    /** Boundaries already visiting this index. */
    private ?SignalDispatchObservers $prefixes = null;

    /** @var WeakMap<SignalDispatchState, true> Masters that can capture this physical FIFO */
    private readonly WeakMap $readers;

    public function __construct()
    {
        $this->live = new SignalHoldIndex();
        $this->readers = new WeakMap();
    }

    /** @param SignalDispatchState $reader Master accepting positions from this FIFO */
    public function bind(SignalDispatchState $reader): void
    {
        $this->readers[$reader] = true;
    }

    /** @param SignalDispatchState $reader Master whose drained range has no live obligations */
    public function releaseReader(SignalDispatchState $reader): void
    {
        unset($this->readers[$reader]);
    }

    /**
     * @param SignalDispatchOrigins $origin Queued child, active cursor or hold
     * @param int $position Earliest position contributing to this work
     * @param ?int $id Existing membership, when an earlier position is inherited
     * @return int Stable membership until this obligation ends
     */
    public function record(SignalDispatchOrigins $origin, int $position, ?int $id): int
    {
        if ($id === null) {
            $id = ++$this->sequence;
        }
        $this->live->add($id, $position);
        $this->entries[$id] = WeakReference::create($origin);
        $this->observeTransition($origin, $position);
        return $id;
    }

    /** @param int $id Settled original membership */
    public function remove(int $id): void
    {
        unset($this->entries[$id]);
        $before = $this->live->minimumPosition();
        $this->live->remove($id);
        if ($before !== $this->live->minimumPosition()) {
            $readers = $this->readers->getIterator();
            while ($readers->valid()) {
                $reader = $readers->key();
                $readers->next();
                $reader->forgetFinishedOrigins($this);
            }
        }
    }

    /**
     * @param int $tail Last physical input the reader accepted
     * @return bool Whether a contributing obligation is still live
     */
    public function hasWork(int $tail = PHP_INT_MAX): bool
    {
        $first = $this->live->minimumPosition();
        return $first !== null && $first <= $tail;
    }

    /**
     * A failure or handoff may precede the discovery cursor's visit.
     *
     * @param SignalDispatchOrigins $origin Work at the transition
     * @param int $position Original physical position
     */
    public function observeTransition(SignalDispatchOrigins $origin, int $position): void
    {
        foreach ($this->prefixes?->members() ?? [] as $prefix => $tail) {
            if ($position <= $tail) {
                $origin->capture($prefix);
            }
        }
        foreach ($this->readers as $reader => $_) {
            foreach ($reader->livePrefixes as $prefix => $_live) {
                if ($this->prefixes?->tail($prefix) === null && $prefix->includesOrigin($this, $position)) {
                    $origin->capture($prefix);
                }
            }
        }
    }

    /**
     * @param SignalDispatchPrefix $prefix Finite stop or final-browser boundary
     * @param int $tail Last contributing position
     * @return Generator<int, void> One live membership visit per step
     */
    public function discover(SignalDispatchPrefix $prefix, int $tail): Generator
    {
        ($this->prefixes ??= new SignalDispatchObservers())->register($prefix, $tail);
        $ids = $this->live->candidates(tail: $tail);
        return $this->visit($ids, $prefix);
    }

    /** @param SignalDispatchPrefix $prefix Boundary whose discovery and accounting have ended */
    public function releasePrefix(SignalDispatchPrefix $prefix): void
    {
        $this->prefixes?->remove($prefix);
    }

    /**
     * @param Generator<int, int> $ids Original cohort, skipping settled positions
     * @param SignalDispatchPrefix $prefix Observer
     * @return Generator<int, void> Bounded membership discovery
     */
    private function visit(Generator $ids, SignalDispatchPrefix $prefix): Generator
    {
        yield;
        foreach ($ids as $id) {
            $this->entries[$id]->get()?->capture($prefix);
            yield;
        }
    }
}
