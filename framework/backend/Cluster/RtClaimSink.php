<?php

declare(strict_types=1);

namespace Hilos\Cluster;

use Closure;
use Hilos\Cluster\Exception\ClusterException;
use Random\RandomException;
use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Cluster\Peer\DTO\PeerRtClaimEntry;
use Hilos\Cluster\Peer\DTO\RtClaimRefusal;

/**
 * Local port between the peer transport and the daemon's view of who owns which RT state.
 *
 * The receiving half of the two-owner guard, and the mirror of {@see RtClaimMesh}. It exists
 * for the reason {@see RtSyncSink} does — the transport must not reach into the daemon, and a
 * test supplies a fake so the transport runs without one — but it answers a different question:
 * that seam carries the CONTENT of an RT write, this one carries the RIGHT to make it.
 *
 * The peer server supplies each accepted picture and the leader's verdicts.
 */
interface RtClaimSink
{
    /**
     * Leader side: folds one node's whole ownership report into the cluster-wide map and judges it.
     *
     * Every node can drop copies it no longer reads. The leader alone judges the claims.
     *
     * @param string $nodeId Node whose agents hold the claims
     * @param list<PeerRtClaimEntry> $claims What each agent of that node owns
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @param ?Closure(): bool $sourceCurrent Freshness of the exact accepted copy, absent for the local fold
     * @throws ClusterException When the addressed picture cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When the executor cannot arm the stop deadline
     */
    public function applyRemoteRtClaims(
        string $nodeId,
        array $claims,
        ?SignalDispatch $origin = null,
        ?Closure $sourceCurrent = null,
    ): void;

    /**
     * Withdraws the judging contribution of the peer server's current copy.
     *
     * @param string $nodeId Owner whose exact session no longer has a fresh copy
     * @param bool $newStart Whether the old process also lost any decisions addressed to it
     */
    public function forgetRemoteRtClaims(string $nodeId, bool $newStart = false): void;

    /**
     * Node side: acts on the leader's refusal of one claim made here.
     *
     * @param RtClaimRefusal $refusal What was claimed, by which agent, and who holds it
     * @throws InvalidFormatException When a tracked stop completion address is invalid
     * @throws EventLoopException When the executor cannot arm the stop deadline
     */
    public function applyRtClaimRefusal(RtClaimRefusal $refusal): void;
}
