<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Closure;

/** Accepted positive replies observed by local signal holds at one address. */
final class LocalPlacementAnswers
{
    public ?PlacementAsk $latest = null;

    /** @param Closure(): void $retire Removes the address from the coordinator when its last reader leaves */
    public function __construct(private readonly Closure $retire)
    {
    }

    public function __destruct()
    {
        ($this->retire)();
    }
}
