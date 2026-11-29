<?php

declare(strict_types=1);

namespace Hilos\TruthSource;

use Hilos\Cluster\Peer\DTO\PeerRtClaimEntry;
use Hilos\Cluster\Peer\DTO\PeerRtClaimRefusedDTO;
use Hilos\Cluster\Placement\PlacementRegistry;
use Hilos\Core\Agent\AgentRegistry;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Hilos;

/**
 * Leader-side soft-state map of who in the cluster claims the right to write which RT state.
 *
 * {@see RtNodeSourceMap} answers the same question about one node, which is exactly why this
 * exists: a node can see that IT owns a collection, and cannot see that a second node owns it
 * too. Every node reports its claims to the leader, and only there do the two reports meet.
 *
 * Only an elected leader keeps this view. A fresh leader publishes its own claims locally
 * before any peer reply. Like the placement view in {@see PlacementRegistry}, the claim
 * map is rebuilt each term so a right cannot outlive the configuration that produced it.
 *
 * Keyed by node id, and a report REPLACES what that node claimed before, because the report is
 * the node's whole ownership rather than a delta. So a right released on the node disappears
 * here on its next report, with nothing to expire and no way for the two to drift apart.
 *
 * Across nodes the map holds ONE incarnation of an agent PLACEMENT places: a claim carrying an
 * agent id somebody else holds is that agent having MOVED, not a second owner of the same name,
 * and the older entry goes as the fresh one arrives (HIL-913). A move and a genuine double start
 * cannot be told apart from the frames — the report says what an agent owns, never which
 * incarnation of it is speaking — so this map does not try: the double start is placement's to
 * catch, and it is caught by the registry re-check a firing deadline makes (HIL-719) and, for a
 * copy left on a node that stayed linked, by that node checking the leader's placement view
 * against what it hosts (HIL-976). Carrying
 * the fact that a node came back as a NEW process on the handshake is separate work again
 * (proposal P-222).
 *
 * An agent declared {@see AgentScope::NODE} is outside all of that, both halves of it. Placement
 * does not place it, so it never moves and its id standing on every node is the declaration
 * working; and for the same reason the HIL-719 re-check cannot be what catches a second holder of
 * that id, so here the split verdict is still the one that names it.
 *
 * What counts as a conflict is the narrow thing, and both axes of the right decide it: two
 * claims collide only when each of them is WHOLE — every operation (HIL-688) over rows that
 * overlap (HIL-589). A co-owner short of an operation and a neighbour holding the rest is the
 * arrangement working, and two agents naming different rows are two owners of different
 * entities. Only the overlap of two whole rights is the defect.
 */
final class RtClusterClaimRegistry
{
    /** @var array<string, list<PeerRtClaimEntry>> Claims of every node that has reported, keyed by node id */
    private array $byNode = [];

    /**
     * Drops everything one node claimed, because it owns nothing or is gone.
     *
     * @param string $nodeId Node to forget
     */
    public function forget(string $nodeId): void
    {
        unset($this->byNode[$nodeId]);
    }

    /**
     * Discards the whole view; used before a fresh leader rebuilds it from node reports.
     */
    public function clear(): void
    {
        $this->byNode = [];
    }

    /**
     * Installs the prepared local report after an election. An earlier outgoing effect
     * may have reported for this same node already. Any other holding blocks publication
     * because competing claims must go through the ordinary fold.
     *
     * @param string $nodeId Id of the local node
     * @param list<PeerRtClaimEntry> $claims Complete local claims, each with at least one collection
     * @return list<PeerRtClaimEntry> Displaced or unpublished entries for portioned retirement
     */
    public function publishLocalElectionReport(string $nodeId, array $claims): array
    {
        $previous = $this->byNode[$nodeId] ?? null;
        if (count($this->byNode) !== ($previous === null ? 0 : 1)) {
            return $claims;
        }
        if ($claims === []) {
            $this->forget($nodeId);
        } else {
            $this->byNode[$nodeId] = $claims;
        }

        return $previous ?? [];
    }

    /**
     * Takes one node's report as its new holding, and names every claim in it that lost.
     *
     * Judging and recording are one step because the answer to the first decides the second: a
     * claim that lost is NOT a holding, and storing it anyway would let the loser go on to
     * dispossess the very node it lost to. That is not hypothetical — the holder reports again
     * every time anything it owns moves, and on that second report it would meet its own
     * challenger sitting in the map as an incumbent.
     *
     * The reported node is judged against what the OTHER nodes hold, never against itself: two
     * owners inside one node are a different defect with a different owner (HIL-685), and the map
     * could not tell them from one agent reported twice anyway.
     *
     * What the report says about agents it names elsewhere is settled first, by
     * {@see evictStaleIncarnations()}, because eviction changes what the judging is against.
     *
     * Which side loses is decided by arrival — the leader heard the holder first — and by nothing
     * else. A tie-break on node ids was rejected deliberately: it would move the right to the
     * other node after an election, while the whole promise of the guard is that an owner working
     * correctly is never disturbed.
     *
     * @param string $nodeId Node whose report is being folded in
     * @param list<PeerRtClaimEntry> $claims What that node says its agents own
     * @return list<PeerRtClaimRefusedDTO> One verdict per claim that lost, empty when none did
     * @param int $authorityTerm Leader term deciding these claims
     */
    public function fold(string $nodeId, array $claims, int $authorityTerm = 0): array
    {
        $this->evictStaleIncarnations($nodeId, $claims);

        $refusals = [];
        $held = [];
        foreach ($claims as $claim) {
            $lost = [];
            foreach ($claim->collectionKeys as $collectionKey) {
                $refusal = $this->findConflict($nodeId, $claim, $collectionKey, $authorityTerm);
                if ($refusal !== null) {
                    $refusals[] = $refusal;
                    $lost[] = $collectionKey;
                }
            }

            $accepted = $lost === [] ? $claim : $claim->without($lost);
            if ($accepted->collectionKeys !== []) {
                $held[] = $accepted;
            }
        }

        if ($held === []) {
            $this->forget($nodeId);
        } else {
            $this->byNode[$nodeId] = $held;
        }

        return $refusals;
    }

    /**
     * Takes every agent named by one report off whichever OTHER node still holds it.
     *
     * This is failover seen from the map: the leader re-places an agent on a surviving node, that
     * node reports the right, and the node the agent left has no report left to make. Judged as
     * it stands, the newcomer meets ITSELF as the incumbent and loses to it — the refusal is
     * terminal, so the agent then runs nowhere at all (HIL-913).
     *
     * Skipping the comparison instead of evicting would take the false verdict away and leave the
     * cause: a dead incarnation sitting in the map, judging OTHER nodes' claims, gone only on a
     * report from a node that may never speak again. Evicting makes the map what it says it is.
     *
     * The whole entry goes rather than the contested collections alone. An agent moves as one
     * thing, and half a dead incarnation is the same phantom holder, only smaller.
     *
     * An agent declared {@see AgentScope::NODE} is exempt, and by construction rather than by
     * agreement: nothing places it — topology validation refuses a placement beside that scope,
     * and each node's own bootstrap is what starts it — so it has no move for an eviction to
     * follow. One id on many nodes is what the declaration ASKED for there, and evicting it would
     * take a legitimate holding off a working neighbour and leave the guard with nothing to judge
     * a real second owner against. A type the registry does not know reads as
     * {@see AgentScope::CLUSTER} and is evicted like any other.
     *
     * @param string $nodeId Node whose report is being folded in, and the one node left alone
     * @param list<PeerRtClaimEntry> $claims What that node says its agents own
     */
    private function evictStaleIncarnations(string $nodeId, array $claims): void
    {
        $movedAgentIds = array_map(static fn(PeerRtClaimEntry $claim): string => $claim->agentId, $claims);
        if ($movedAgentIds === []) {
            return;
        }

        foreach ($this->byNode as $holderNodeId => $heldClaims) {
            if ($holderNodeId === $nodeId) {
                continue;
            }

            $kept = [];
            foreach ($heldClaims as $held) {
                if (AgentRegistry::startsOnEveryNode(Hilos::appClass()::AGENTS[$held->agentType] ?? null)) {
                    $kept[] = $held;
                    continue;
                }

                if (!in_array($held->agentId, $movedAgentIds, true)) {
                    $kept[] = $held;
                }
            }

            if ($kept === []) {
                $this->forget($holderNodeId);
            } else {
                $this->byNode[$holderNodeId] = $kept;
            }
        }
    }

    /**
     * Finds the held claim one collection of one report collides with, if any.
     *
     * @param string $nodeId Node whose report is being judged
     * @param PeerRtClaimEntry $claim Claim being judged
     * @param string $collectionKey RT collection of that claim to judge
     * @param int $authorityTerm Leader term deciding the claim
     * @return ?PeerRtClaimRefusedDTO Verdict against the claim, or null when it stands
     */
    private function findConflict(string $nodeId, PeerRtClaimEntry $claim, string $collectionKey, int $authorityTerm): ?PeerRtClaimRefusedDTO
    {
        foreach ($this->byNode as $holderNodeId => $heldClaims) {
            if ($holderNodeId === $nodeId) {
                continue;
            }

            foreach ($heldClaims as $held) {
                $stateIds = self::overlap($held, $claim, $collectionKey);
                if ($stateIds === null) {
                    continue;
                }

                return new PeerRtClaimRefusedDTO(
                    collectionKey: $collectionKey,
                    stateIds: $stateIds,
                    agentType: $claim->agentType,
                    agentIndex: $claim->agentIndex,
                    agentId: $claim->agentId,
                    holderNodeId: $holderNodeId,
                    holderAgentId: $held->agentId,
                    authorityTerm: $authorityTerm,
                );
            }
        }

        return null;
    }

    /**
     * Which rows two whole rights over one collection both speak for.
     *
     * An empty list is the answer for two collection-wide claims and reads as "all of it", the
     * meaning an unnamed row scope carries everywhere else in this protocol. Where one side or
     * both named rows, the answer is the rows they share, and it is what the refusal and the log
     * line report: naming the whole collection there would accuse two agents that between them
     * write a hundred different entities.
     *
     * @param PeerRtClaimEntry $held Claim the leader already holds
     * @param PeerRtClaimEntry $claim Claim being judged against it
     * @param string $collectionKey RT collection both are over
     * @return ?list<string> Rows both speak for, empty for the whole collection, or null when they do not clash
     */
    private static function overlap(PeerRtClaimEntry $held, PeerRtClaimEntry $claim, string $collectionKey): ?array
    {
        $heldKeys = $held->claimedKeys($collectionKey);
        $claimedKeys = $claim->claimedKeys($collectionKey);
        if ($heldKeys === null && $claimedKeys === null) {
            return $held->ownsFully($collectionKey) && $claim->ownsFully($collectionKey) ? [] : null;
        }

        $shared = [];
        foreach ($claimedKeys ?? $heldKeys ?? [] as $stateId) {
            if ($held->ownsFully($collectionKey, $stateId) && $claim->ownsFully($collectionKey, $stateId)) {
                $shared[] = $stateId;
            }
        }

        return $shared === [] ? null : $shared;
    }
}
