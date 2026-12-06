<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

/** One uninterrupted offline period observed by this placement coordinator. */
final readonly class PlacementDeparture
{
    /** @param float $since Monotonic time when the host went offline */
    public function __construct(public float $since)
    {
    }
}
