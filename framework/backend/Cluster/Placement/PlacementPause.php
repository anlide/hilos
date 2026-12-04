<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Closure;
use WeakReference;

/** One follower suppression interval, including the last placement fact it has seen. */
final class PlacementPause
{
    /** Last held signal included in a failed native registration for this interval. */
    public int $failedThrough = 0;

    /** @var ?WeakReference<Closure> Current binding and fact check owned by the walk settling confirmed peers */
    public ?WeakReference $peerRefusals = null;

    /** Latest addressed discovery notified while this pause was current. */
    public int $addressedFact = 0;

    /**
     * @param float $at Absolute monotonic retry time
     * @param int $lastFact Latest placement notification before this pause
     */
    public function __construct(public readonly float $at, public readonly int $lastFact)
    {
    }

    /** @return bool Whether a failed registration still owns the peer pass of this pause */
    public function awaitsPeerRefusals(): bool
    {
        return $this->peerRefusals?->get()?->__invoke() ?? false;
    }
}
