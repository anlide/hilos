<?php

declare(strict_types=1);

namespace Hilos\TruthSource;

use Hilos\Cluster\Peer\DTO\PeerRtClaimEntry;
use Hilos\Cluster\Peer\DTO\RtClaimRefusal;
use Hilos\Cluster\Peer\RtClaimRefusalList;
use Hilos\Cluster\Peer\RtClaimRefusalLocalDecision;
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
 * against what it hosts (HIL-976). The handshake's start value identifies the node process.
 * A changed value ends the old session with NewStart. Placement checks the agent incarnation.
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
    public const string PREVIOUS_REFUSALS = 'previous';
    public const string CURRENT_REFUSALS = 'current';

    /** @var array<string, list<PeerRtClaimEntry>> Claims of every node that has reported, keyed by node id */
    private array $byNode = [];

    /** @var array<string, list<PeerRtClaimEntry>> Losing portions of the last report, never allowed to judge other claims */
    private array $rejectedByNode = [];
    /** @var array<string, true> Lost sessions may retain a refusal, but cannot supply a new claim */
    private array $staleRejectedNodes = [];
    /** @var array<string, RtClaimRefusalList> Last complete decisions for the current term */
    private array $refusalsByNode = [];
    private int $localDecisionSequence = 0;

    /**
     * Withdraws a node's holdings. A refusal against this start can still be valid on a fresh session.
     *
     * @param string $nodeId Node to forget
     */
    public function forget(string $nodeId): void
    {
        unset($this->byNode[$nodeId]);
        if (isset($this->rejectedByNode[$nodeId])) {
            $this->staleRejectedNodes[$nodeId] = true;
        }
    }

    /** @param string $nodeId Node starting a different process */
    public function forgetRefusedClaims(string $nodeId): void
    {
        unset($this->rejectedByNode[$nodeId], $this->staleRejectedNodes[$nodeId]);
    }

    /**
     * Discards the whole view; used before a fresh leader rebuilds it from node reports.
     */
    public function clear(): void
    {
        $this->byNode = [];
        $this->rejectedByNode = [];
        $this->staleRejectedNodes = [];
        $this->refusalsByNode = [];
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
     * @return list<RtClaimRefusal> One verdict per claim that lost, empty when none did
     * @param int $authorityTerm Leader term deciding these claims
     */
    public function fold(string $nodeId, array $claims, int $authorityTerm = 0): array
    {
        $this->evictStaleIncarnations($nodeId, $claims);

        $refusals = [];
        $held = [];
        $rejected = [];
        foreach ($claims as $claim) {
            $lost = [];
            foreach ($claim->collectionKeys as $collectionKey) {
                $refusal = $this->findConflict($nodeId, $claim, $collectionKey, $authorityTerm);
                if ($refusal !== null) {
                    $refusals[] = $refusal;
                    $lost[] = $collectionKey;
                }
            }

            if ($lost !== []) {
                $rejected[] = $claim->without(array_values(array_diff($claim->collectionKeys, $lost)));
            }
            $accepted = $lost === [] ? $claim : $claim->without($lost);
            if ($accepted->collectionKeys !== []) {
                $held[] = $accepted;
            }
        }

        if ($held === []) {
            unset($this->byNode[$nodeId]);
        } else {
            $this->byNode[$nodeId] = $held;
        }

        unset($this->staleRejectedNodes[$nodeId]);
        if ($rejected === []) {
            unset($this->rejectedByNode[$nodeId]);
        } else {
            $this->rejectedByNode[$nodeId] = $rejected;
        }
        return $refusals;
    }

    /**
     * Rechecks prior losses against current holders without folding any report twice.
     * A fresh rejected claim can meet a returning holder. Once the loser's source is stale,
     * a ceased overlap is retired until the loser replaces its report.
     *
     * @param int $term Current leader term
     * @param ?string $localNodeId Recipient whose decisions this leader applies here
     * @param bool $onlyRemovedHoldings Whether this refresh only removed holdings from the registry
     * @return array<string, array{previous: RtClaimRefusalList, current: RtClaimRefusalList}> Changed remote lists and the current local list
     */
    public function refreshRefusals(int $term, ?string $localNodeId, bool $onlyRemovedHoldings = false): array
    {
        $current = [];
        foreach ($this->rejectedByNode as $nodeId => $claims) {
            $local = (string)$nodeId === $localNodeId;
            $previousList = $local ? ($this->refusalsByNode[$nodeId] ?? null) : null;
            $rejected = [];
            foreach ($claims as $claim) {
                $released = [];
                foreach ($claim->collectionKeys as $collectionKey) {
                    $previousDecision = $previousList?->localDecisionFor($claim, $collectionKey);
                    $previousHolder = $previousDecision?->holderFor($claim, $term);
                    $holder = null;
                    if ($onlyRemovedHoldings && $previousHolder !== null
                        && in_array($previousHolder, $this->byNode[$previousDecision->refusal->holderNodeId] ?? [], true)) {
                        // Removing holdings cannot place a new incumbent ahead of this exact one.
                        $refusal = $previousDecision->refusal;
                    } else {
                        $refusal = $this->findConflict(
                            (string)$nodeId, $claim, $collectionKey, $term, $holder, $previousDecision, $previousHolder,
                        );
                    }
                    if ($refusal === null) {
                        $released[] = $collectionKey;
                    } else {
                        $current[$nodeId] ??= new RtClaimRefusalList(local: $local);
                        if (!$local) {
                            $current[$nodeId]->append($refusal);
                        } elseif ($refusal === $previousDecision?->refusal) {
                            $current[$nodeId]->append($previousDecision);
                        } else {
                            $current[$nodeId]->append(
                                new RtClaimRefusalLocalDecision(++$this->localDecisionSequence, $refusal, $claim, $holder, $previousDecision),
                            );
                        }
                    }
                }
                if (count($released) < count($claim->collectionKeys)) {
                    $rejected[] = $released === [] ? $claim : $claim->without($released);
                }
            }
            if (isset($this->staleRejectedNodes[$nodeId])) {
                if ($rejected === []) {
                    $this->forgetRefusedClaims((string)$nodeId);
                } else {
                    $this->rejectedByNode[$nodeId] = $rejected;
                }
            }
        }
        $changed = [];
        foreach ($current + $this->refusalsByNode as $nodeId => $_) {
            $list = $current[$nodeId] ?? new RtClaimRefusalList();
            $previous = $this->refusalsByNode[$nodeId] ?? new RtClaimRefusalList();
            // Every local publication has a position that can take over any still-unapplied decision.
            if ((string)$nodeId === $localNodeId || !$list->matches($previous)) {
                $changed[$nodeId] = [self::PREVIOUS_REFUSALS => $previous, self::CURRENT_REFUSALS => $list];
            } else {
                $current[$nodeId] = $previous;
            }
        }
        $this->refusalsByNode = $current;
        return $changed;
    }

    /**
     * @param string $nodeId Recipient of the list
     * @return list<RtClaimRefusal> Decisions published for that recipient
     */
    public function refusalsFor(string $nodeId): array
    {
        return ($this->refusalsByNode[$nodeId] ?? null)?->entries() ?? [];
    }

    /**
     * @param string $nodeId Recipient of these decisions
     * @param RtClaimRefusalList $list Exact list returned by the refresh
     * @return bool Whether the registry still supplies this list
     */
    public function suppliesRefusals(string $nodeId, RtClaimRefusalList $list): bool
    {
        return isset($this->refusalsByNode[$nodeId]) ? $this->refusalsByNode[$nodeId] === $list : $list->isEmpty();
    }

    /**
     * @param string $nodeId Local recipient of the judgment
     * @param RtClaimRefusal $refusal Exact decision from a local publication
     * @return bool Whether the current registry picture supplies that decision
     */
    public function retainsRefusal(string $nodeId, RtClaimRefusal $refusal): bool
    {
        return ($this->refusalsByNode[$nodeId] ?? null)?->contains($refusal) ?? false;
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

        $this->byNode = self::withoutMovedClaims($this->byNode, $nodeId, $movedAgentIds);
        $this->rejectedByNode = self::withoutMovedClaims($this->rejectedByNode, $nodeId, $movedAgentIds);
        $this->staleRejectedNodes = array_intersect_key($this->staleRejectedNodes, $this->rejectedByNode);
    }

    /**
     * @param array<string, list<PeerRtClaimEntry>> $reports Held or rejected portions of past reports
     * @param string $nodeId Reporter of the new incarnations
     * @param list<string> $movedAgentIds Agent ids the new report names
     * @return array<string, list<PeerRtClaimEntry>> Report portions still belonging to each node
     */
    private static function withoutMovedClaims(array $reports, string $nodeId, array $movedAgentIds): array
    {
        foreach ($reports as $holderNodeId => $claims) {
            if ((string)$holderNodeId === $nodeId) {
                continue;
            }

            $kept = [];
            foreach ($claims as $claim) {
                if (!in_array($claim->agentId, $movedAgentIds, true)
                    || AgentRegistry::startsOnEveryNode(Hilos::appClass()::AGENTS[$claim->agentType] ?? null)) {
                    $kept[] = $claim;
                }
            }

            if ($kept === []) {
                unset($reports[$holderNodeId]);
            } else {
                $reports[$holderNodeId] = $kept;
            }
        }
        return $reports;
    }

    /**
     * Finds the held claim one collection of one report collides with, if any.
     *
     * @param string $nodeId Node whose report is being judged
     * @param PeerRtClaimEntry $claim Claim being judged
     * @param string $collectionKey RT collection of that claim to judge
     * @param int $authorityTerm Leader term deciding the claim
     * @param ?PeerRtClaimEntry $holder Selected incumbent, supplied when a conflict is found
     * @param ?RtClaimRefusalLocalDecision $previous Prior local decision at the same address
     * @param ?PeerRtClaimEntry $previousHolder Exact basis of that decision for this claim and term
     * @return ?RtClaimRefusal Verdict against the claim, or null when it stands
     */
    private function findConflict(
        string $nodeId, PeerRtClaimEntry $claim, string $collectionKey, int $authorityTerm,
        ?PeerRtClaimEntry &$holder = null, ?RtClaimRefusalLocalDecision $previous = null, ?PeerRtClaimEntry $previousHolder = null,
    ): ?RtClaimRefusal {
        foreach ($this->byNode as $holderNodeId => $heldClaims) {
            if ((string)$holderNodeId === $nodeId) {
                continue;
            }

            foreach ($heldClaims as $held) {
                if ($held === $previousHolder && (string)$holderNodeId === $previous->refusal->holderNodeId) {
                    return $previous->refusal;
                }
                $stateIds = self::overlap($held, $claim, $collectionKey);
                if ($stateIds === null) {
                    continue;
                }

                $holder = $held;
                return new RtClaimRefusal(
                    collectionKey: $collectionKey,
                    stateIds: $stateIds,
                    agentType: $claim->agentType,
                    agentIndex: $claim->agentIndex,
                    agentId: $claim->agentId,
                    holderNodeId: (string)$holderNodeId,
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
