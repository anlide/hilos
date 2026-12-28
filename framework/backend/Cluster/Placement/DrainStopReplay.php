<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Closure;
use Hilos\Cluster\Peer\Session\PeerNodeSession;

/** Rechecks the existing Stop's destination before another possible admission. */
final class DrainStopReplay
{
    public ?DrainPlacementSearch $search = null;

    /**
     * @param PlacementStop $stop Numbered obligation whose admission remains uncertain
     * @param PlacementRestartIntent $intent Restart still owned by that Stop
     * @param PeerNodeSession $session Exact new source session
     * @param int $leaves Leave epoch in which replay was offered
     * @param ?Closure $route Admission route when replay depends on a refusal publication
     */
    public function __construct(
        public readonly PlacementStop $stop,
        public readonly PlacementRestartIntent $intent,
        public readonly PeerNodeSession $session,
        public readonly int $leaves,
        public readonly ?Closure $route,
    ) {
    }
}
