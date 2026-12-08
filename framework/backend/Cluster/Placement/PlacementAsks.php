<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use SplPriorityQueue;

/** Open requests and retry pauses owned by one node's placement coordinator. */
final class PlacementAsks
{
    /** @var array<string, PlacementAsk|PlacementPause> Open request or retry deadline and latest fact when the pause began */
    private array $pending = [];

    /** @var SplPriorityQueue<array{float, int}, array{string, PlacementPause}> Earliest deadline, then oldest deferred visit */
    private readonly SplPriorityQueue $expirations;

    private int $deferredPriority = 0;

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
        return $this->pauseOf($agentId)?->at;
    }

    /**
     * @param string $agentId Unresolved address
     * @return ?PlacementPause Exact suppression interval for this address
     */
    public function pauseOf(string $agentId): ?PlacementPause
    {
        $pending = $this->pending[$agentId] ?? null;
        return $pending instanceof PlacementPause ? $pending : null;
    }

    /**
     * @param string $agentId Address visited by a deferred placement fact
     * @param int $fact Sequence captured at notification
     * @return bool Whether the current pause began after that fact
     */
    public function pausedSinceFact(string $agentId, int $fact): bool
    {
        $pending = $this->pending[$agentId] ?? null;
        return $pending instanceof PlacementPause && $pending->lastFact >= $fact;
    }

    /**
     * @param string $agentId Address whose next request must wait
     * @param float $deadline Coordinator-clock moment when another request may open
     * @param int $lastFact Latest placement notification before this pause
     */
    public function pauseUntil(string $agentId, float $deadline, int $lastFact = 0): void
    {
        $pause = new PlacementPause($deadline, $lastFact);
        $this->pending[$agentId] = $pause;
        $this->expirations->insert([$agentId, $pause], [-$deadline, 0]);
    }

    /**
     * @param string $agentId Address whose request is being sent
     * @param string $leaderNodeId Destination of the request
     * @param int $authorityTerm Authority of the destination
     * @param ?string $host Live address of the agent in the accepted view
     * @param ?PlacementRecord $record Complete record of the agent at opening
     * @return PlacementAsk Exact request captured by its outcome handler
     */
    public function open(
        string $agentId, string $leaderNodeId, int $authorityTerm, ?string $host = null, ?PlacementRecord $record = null,
    ): PlacementAsk {
        $ask = new PlacementAsk($agentId, $leaderNodeId, $authorityTerm, $host, $record);
        $this->pending[$agentId] = $ask;
        return $ask;
    }

    /**
     * @param array<string, string> $hosts Live addresses in the accepted view
     * @param array<string, PlacementRecord> $records Complete records in the same revision
     */
    public function acceptView(array $hosts, array $records): void
    {
        foreach ($this->pending as $agentId => $ask) {
            if ($ask instanceof PlacementAsk) {
                $ask->acceptView($hosts[$agentId] ?? null, $records[$agentId] ?? null);
            }
        }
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
     * @return list<string> Addresses whose current pause ended in this portion
     */
    public function expire(float $now, int $steps): array
    {
        $expired = [];
        $deferred = [];
        for ($step = 0; $step < $steps && !$this->expirations->isEmpty(); $step++) {
            [$agentId, $pause] = $this->expirations->top();
            if ($now < $pause->at) {
                break;
            }
            $this->expirations->extract();
            if ($this->pauseOf($agentId) === $pause) {
                if ($pause->awaitsPeerRefusals()) {
                    $deferred[] = [$agentId, $pause];
                } else {
                    unset($this->pending[$agentId]);
                    $expired[] = $agentId;
                }
            }
        }
        // A protected pause spends one visit and goes behind the other entries already due.
        foreach ($deferred as $entry) {
            $this->expirations->insert($entry, [-$now, --$this->deferredPriority]);
        }
        return $expired;
    }
}
