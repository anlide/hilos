<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use SplPriorityQueue;

/** Open requests and retry pauses owned by one node's placement coordinator. */
final class PlacementAsks
{
    /** @var array<string, PlacementAsk|array{float, int}> Open request or retry deadline and latest fact when the pause began */
    private array $pending = [];

    /** @var SplPriorityQueue<float, array{string, float}> Pauses ordered by earliest deadline */
    private readonly SplPriorityQueue $expirations;

    public function __construct()
    {
        $this->expirations = new SplPriorityQueue();
    }

    /**
     * @param string $agentId Unresolved address
     * @return ?float Retry deadline for a paused address
     */
    public function deadlineOf(string $agentId): ?float
    {
        $pending = $this->pending[$agentId] ?? null;
        return is_array($pending) ? $pending[0] : null;
    }

    /**
     * @param string $agentId Address visited by a deferred placement fact
     * @param int $fact Sequence captured at notification
     * @return bool Whether the current pause began after that fact
     */
    public function pausedSinceFact(string $agentId, int $fact): bool
    {
        $pending = $this->pending[$agentId] ?? null;
        return is_array($pending) && $pending[1] >= $fact;
    }

    /**
     * @param string $agentId Address whose next request must wait
     * @param float $deadline Coordinator-clock moment when another request may open
     * @param int $lastFact Latest placement notification before this pause
     */
    public function pauseUntil(string $agentId, float $deadline, int $lastFact = 0): void
    {
        $this->pending[$agentId] = [$deadline, $lastFact];
        $this->expirations->insert([$agentId, $deadline], -$deadline);
    }

    /**
     * @param string $agentId Address whose request is being sent
     * @param string $leaderNodeId Destination of the request
     * @param int $authorityTerm Authority of the destination
     * @return PlacementAsk Exact request captured by its outcome handler
     */
    public function open(string $agentId, string $leaderNodeId, int $authorityTerm): PlacementAsk
    {
        $ask = new PlacementAsk($agentId, $leaderNodeId, $authorityTerm);
        $this->pending[$agentId] = $ask;
        return $ask;
    }

    /**
     * @param string $agentId Address whose placement is wanted
     * @param ?string $leaderNodeId Leader currently followed
     * @param ?int $authorityTerm Leader's current term, when known
     * @return bool Whether a request to this authority is open
     */
    public function matchesAuthority(string $agentId, ?string $leaderNodeId, ?int $authorityTerm): bool
    {
        $ask = $this->pending[$agentId] ?? null;
        return $ask instanceof PlacementAsk && $ask->leaderNodeId === $leaderNodeId && $ask->authorityTerm === $authorityTerm;
    }

    /**
     * @param PlacementAsk $ask Request captured when its handler was installed
     * @return bool Whether demand still belongs to that request
     */
    public function isCurrent(PlacementAsk $ask): bool
    {
        return ($this->pending[$ask->agentId] ?? null) === $ask;
    }

    /** @param string $agentId Address whose demand ended or changed */
    public function forget(string $agentId): void
    {
        unset($this->pending[$agentId]);
    }

    /**
     * Every heap extraction spends one visit, including a canceled or replaced pause.
     *
     * @param float $now Coordinator's current monotonic time
     * @param int $steps Maximum expired entries to release in this call
     */
    public function expire(float $now, int $steps): void
    {
        for ($step = 0; $step < $steps && !$this->expirations->isEmpty(); $step++) {
            [$agentId, $deadline] = $this->expirations->top();
            if ($now < $deadline) {
                return;
            }
            $this->expirations->extract();
            if ($this->deadlineOf($agentId) === $deadline) {
                unset($this->pending[$agentId]);
            }
        }
    }
}
