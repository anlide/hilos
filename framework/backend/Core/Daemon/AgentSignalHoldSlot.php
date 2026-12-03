<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;

/** One place shared by the startup hold and any unwritten IPC position for the same frame. */
final class AgentSignalHoldSlot
{
    private int $owners = 1;

    /** @var ?Closure(): void Address count update, cleared at the first terminal edge */
    private ?Closure $free;

    /** @param ?Closure(): void $free Returns the place to its master's count, absent for a protected-resume close */
    public function __construct(?Closure $free)
    {
        $this->free = $free;
    }

    /** The IPC slot can overlap its original hold until the handoff or predecessor decision settles. */
    public function retain(): void
    {
        ++$this->owners;
    }

    /** Drops one storage position, including the losing side of a conditional admission. */
    public function release(): void
    {
        if ($this->free !== null && --$this->owners === 0) {
            $this->finish();
        }
    }

    /** The first IPC byte or the selected IPC position's terminal outcome frees the place immediately. */
    public function finish(): void
    {
        $free = $this->free;
        $this->free = null;
        $free?->__invoke();
    }
}
