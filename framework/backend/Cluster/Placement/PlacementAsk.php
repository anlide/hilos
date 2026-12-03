<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

/** One open peer request, captured by its outcome handler. */
final readonly class PlacementAsk
{
    /**
     * @param string $agentId Address whose placement was asked for
     * @param string $leaderNodeId Leader asked
     * @param int $authorityTerm Authority of the leader when the request opened
     */
    public function __construct(
        public string $agentId,
        public string $leaderNodeId,
        public int $authorityTerm,
    ) {
    }
}
