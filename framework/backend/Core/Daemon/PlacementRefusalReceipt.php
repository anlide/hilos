<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

/** The queued effect owns the exact registration until cancellation or the end of its walk. */
final class PlacementRefusalReceipt
{
    /**
     * @param PlacementRefusalIndex $index Index on the binding that accepted the refusal
     * @param int $sequence This refusal's position in acceptance order
     */
    public function __construct(private ?PlacementRefusalIndex $index, public readonly int $sequence)
    {
    }

    /** A queued effect may be canceled before its generator enters its finally block. */
    public function __destruct()
    {
        $this->retire();
    }

    /** Removes this receipt at the end of its walk, including exceptional completion. */
    public function retire(): void
    {
        $this->index?->remove($this->sequence);
        $this->index = null;
    }
}
