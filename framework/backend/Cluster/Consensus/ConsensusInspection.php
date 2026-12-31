<?php

declare(strict_types=1);

namespace Hilos\Cluster\Consensus;

use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Leadership;
use Hilos\Cluster\LeadershipTerm;

/**
 * Read-only window into a consensus coordinator's term and role.
 *
 * The {@see Leadership} seam exposes only the caller-facing verdicts (leader /
 * quorum); this narrow interface adds the internal consensus values a test
 * harness and the Daemon section read — the monotonic election term, the current
 * {@see ConsensusRole}, and the saved voter set's quorum view. Only a
 * {@see ClusterCoordinator} carries them, so
 * {@see ClusterContext::inspect()} reports them as null on a node whose leadership
 * seam does not run consensus.
 */
interface ConsensusInspection extends LeadershipTerm
{
    /**
     * @return ConsensusRole Current consensus role of the local node
     */
    public function consensusRole(): ConsensusRole;

    /** @return ?int Live saved pairs, or null before readiness */
    public function onlineMasterCount(): ?int;

    /** @return ?int Size of the saved voter set, or null before readiness */
    public function masterSetSize(): ?int;

    /** @return ?int Majority of the saved voter set, or null before readiness */
    public function quorumSize(): ?int;
}
