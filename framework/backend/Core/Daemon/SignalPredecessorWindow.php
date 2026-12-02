<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Generator;
use SplQueue;

/** Overlapping observations of one address. Only physical removals need extra scalar history. */
final class SignalPredecessorWindow
{
    /** @var SplQueue<array{int, Generator<int, void>}> Unresolved observations in original call order */
    private readonly SplQueue $observations;

    private int $through = 0;

    public readonly SignalHoldIndex $retired;

    /** @var array<int, SignalHoldPresence> Original membership of physically removed holds */
    public array $removed = [];

    /** @param Closure(self): void Detaches this observation window and schedules its bounded retirement */
    public function __construct(private readonly Closure $finished)
    {
        $this->observations = new SplQueue();
        $this->retired = new SignalHoldIndex();
    }

    /**
     * @param int $observation Direct call's position relative to cancellation and settlement
     * @param int $through Last address identity included in the observation
     * @param Generator<int, void> $probe Bounded scan of the live and retired indexes
     */
    public function append(int $observation, int $through, Generator $probe): void
    {
        $this->through = max($this->through, $through);
        $this->observations->enqueue([$observation, $probe]);
    }

    /**
     * @param int $id Physically removed address identity
     * @param SignalHoldPresence $presence Scalar membership across the original observations
     */
    public function remember(int $id, SignalHoldPresence $presence): void
    {
        if ($id <= $this->through) {
            $this->removed[$id] = $presence;
            $this->retired->add($id);
        }
    }

    /** Every consumer advances the oldest decision first, even if a later loss owns the running portion. */
    public function advance(): void
    {
        [$observation, $first] = $this->observations->bottom();
        $id = key($this->removed);
        if ($id !== null && $this->removed[$id]->settledAt <= $observation) {
            $this->forget($id);
        }
        $first->next();
        if (!$first->valid()) {
            $this->observations->dequeue();
            if ($this->observations->isEmpty()) {
                ($this->finished)($this);
            }
        }
    }

    /** @return Generator<int, void> One scalar lifetime and index removal per guarded step */
    public function release(): Generator
    {
        yield;
        while (($id = array_key_last($this->removed)) !== null) {
            $this->forget($id);
            yield;
        }
    }

    /** @param int $id Scalar history no remaining observation needs */
    private function forget(int $id): void
    {
        unset($this->removed[$id]);
        $this->retired->remove($id);
    }
}
