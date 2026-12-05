<?php

declare(strict_types=1);

namespace Hilos\Cluster;

use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Cluster\Exception\ClusterException;
use Random\RandomException;
use Hilos\Cluster\Peer\DTO\PeerRtClaimEntry;
use Hilos\Cluster\Peer\DTO\RtClaimRefusal;

/** Publishes local RT claims and delivers the leader's addressed verdicts. */
interface RtClaimMesh
{
    /**
     * Records the complete local picture for current and future peer sessions and folds it locally.
     *
     * @param list<PeerRtClaimEntry> $claims What each agent of this node owns
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @throws ClusterException When the claims cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function announceRtClaims(array $claims, ?SignalDispatch $origin = null): void;

    /**
     * Publishes all current decisions for the addressed node start.
     *
     * @param string $nodeId Node whose claim lost
     * @param list<RtClaimRefusal> $refusals All decisions for this recipient, including an empty list
     * @throws ClusterException When the addressed picture cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function publishRtClaimRefusals(string $nodeId, array $refusals): void;
}
