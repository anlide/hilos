<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Closure;
use Hilos\Cluster\Peer\DTO\PeerNodeDrainDTO;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Random\RandomException;

/** Direct route from the leader to a drain's owner, including its own process. */
interface NodeDrainMesh
{
    /**
     * @param string $nodeId Source node
     * @return ?string Local start or the start on a live direct route
     */
    public function drainStart(string $nodeId): ?string;

    /**
     * @param string $nodeId Source node
     * @param PeerNodeDrainDTO $request Operation for this start and revision
     * @param Closure(PeerRequestOutcome): void $reply Called once, possibly inline
     * @param Closure(): bool $mayAdmit Leader's permission at admission
     * @throws RandomException When request admission cannot obtain entropy
     */
    public function requestDrain(string $nodeId, PeerNodeDrainDTO $request, Closure $reply, Closure $mayAdmit): void;
}
