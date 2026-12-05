<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\Cluster\Leadership;
use Hilos\Cluster\LeadershipTerm;

/** A slave's view of the masters' own membership claims over this node start. */
final class MembershipLeadership implements Leadership, LeadershipTerm
{
    private int $seen = 0;
    private ?string $leader = null;

    /**
     * @param iterable<string, MembershipLeadershipClaim> $claims Fresh claims keyed by their master
     * @return bool Whether readers need to reconsider the leader or term
     */
    public function refresh(iterable $claims): bool
    {
        $term = $this->seen;
        $leader = null;
        foreach ($claims as $nodeId => $claim) {
            if ($claim->term > $term) {
                $term = $claim->term;
                $leader = null;
            }
            if ($claim->term === $term && $claim->leads) {
                $leader = $nodeId;
            }
        }
        $changed = $term !== $this->seen || $leader !== $this->leader;
        $this->seen = $term;
        $this->leader = $leader;
        return $changed;
    }

    /** @return int Highest term observed in a fresh master's copy since startup */
    public function term(): int
    {
        return $this->seen;
    }

    /** @return ?string Master whose fresh copy says it leads in the highest observed term */
    public function leaderId(): ?string
    {
        return $this->leader;
    }

    /** @return bool A slave never leads */
    public function amLeader(): bool
    {
        return false;
    }

    /** @return bool A slave receives no consensus WebSocket verdict */
    public function leaderWebSocketOpen(): bool
    {
        return false;
    }

    /** @return bool A slave takes no part in quorum */
    public function hasQuorum(): bool
    {
        return false;
    }
}
