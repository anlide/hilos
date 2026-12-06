<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use WeakReference;

/** A receipt shared by the Stops selected for one rejoin query. */
final class PlacementStopReplay
{
    public private(set) bool $positioned = false;

    /** @var ?WeakReference<PlacementStopIndex> The queued turn owns its snapshot until it runs or is released. */
    private ?WeakReference $orders;

    /**
     * @param string $queryId Rejoin query that can judge the included orders
     * @param int $attempt Attempt taken by each included order on admission
     * @param PlacementStopIndex $orders Snapshot open for withdrawals while the turn lives
     */
    public function __construct(public readonly string $queryId, public readonly int $attempt, PlacementStopIndex $orders)
    {
        $this->orders = WeakReference::create($orders);
    }

    /** @param int $ordinal Address withdrawn before its turn is numbered */
    public function withdraw(int $ordinal): void
    {
        $this->orders?->get()?->withdraw($ordinal);
    }

    /** @return bool Whether a captured prefix can still take a position */
    public function isPending(): bool
    {
        return $this->orders?->get() !== null;
    }

    /** Publish the receipt to the included Stops in constant time. */
    public function markPositioned(): void
    {
        if ($this->isPending()) {
            $this->positioned = true;
        }
        $this->discard();
    }

    /** Close withdrawals and leave any published receipt available to the Stops. */
    public function discard(): void
    {
        $this->orders = null;
    }
}
