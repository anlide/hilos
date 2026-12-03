<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Generator;

/** Both guarded consumers share the original direct send's predecessor decision. */
final class DirectSignalDecision
{
    public ?bool $held = null;

    /** The original hold's place, passed to IPC when its conditional position is reserved. */
    public ?AgentSignalHoldSlot $holdSlot = null;

    /** @param ?SignalPredecessorWindow $window Address visits still owed in call order */
    public function __construct(private ?SignalPredecessorWindow $window)
    {
    }

    /** @param bool $held Whether a live predecessor owned the address at the call */
    public function finish(bool $held): void
    {
        $this->held = $held;
        $this->window = null;
    }

    /** @return Generator<int, void> One indexed visit per dispatch step, shared with the IPC and loss walks */
    public function resolve(): Generator
    {
        while ($this->window !== null) {
            $this->window->advance();
            yield;
        }
    }
}
