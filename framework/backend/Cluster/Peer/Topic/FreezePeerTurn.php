<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;

/** An exact freeze publication's place between ordinary RT writes. */
final class FreezePeerTurn
{
    private bool $open = false;
    private bool $closed = false;

    /** @param Closure(): void $wake Makes the original publication runnable */
    public function __construct(private readonly Closure $wake)
    {
    }

    /** @return bool Whether parts may now take their numbered positions */
    public function isOpen(): bool
    {
        return $this->open && !$this->closed;
    }

    /** @return bool Whether the RT stream can open or remove this turn */
    public function canVisit(): bool
    {
        return !$this->open || $this->closed;
    }

    /** Opens the reserved turn after earlier RT writes and wakes its cursor. */
    public function open(): void
    {
        if (!$this->closed && !$this->open) {
            $this->open = true;
            ($this->wake)();
        }
    }

    /** Ends this turn after its last part or expiration of its exact session. */
    public function close(): void
    {
        $this->closed = true;
    }

    /** @return bool Whether later writes can follow the last numbered part */
    public function isClosed(): bool
    {
        return $this->closed;
    }
}
