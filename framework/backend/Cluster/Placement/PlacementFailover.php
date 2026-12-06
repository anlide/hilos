<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

/** The lost host and original grace belonging to one leader-local failover request. */
final readonly class PlacementFailover
{
    /**
     * @param string $nodeId Host observed offline
     * @param PlacementDeparture $departure Exact offline period of the host
     * @param float $deadline Original absolute monotonic failover due
     * @param ?PlacementRecord $cancellation Exact canceled record, when waiting to settle its stop
     * @param ?PlacementStop $stop Exact stop awaiting the isolation boundary
     * @param bool $restartFallback Whether the renewed duty resumes an operator's fallback
     */
    public function __construct(
        public string $nodeId,
        public PlacementDeparture $departure,
        public float $deadline,
        public ?PlacementRecord $cancellation = null,
        public ?PlacementStop $stop = null,
        public bool $restartFallback = false,
    )
    {
    }
}
