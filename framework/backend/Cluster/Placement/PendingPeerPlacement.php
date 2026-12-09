<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

/** Leader-local facts about one remote place request up to its admission outcome. */
final class PendingPeerPlacement
{
    public readonly bool $hadReservation;

    public bool $hostDeparted = false;

    /** The new admission check let the request enter its exact session. */
    public bool $admitted = false;

    /** A fresh status or an exact report gives the previous order its own diagnosis. */
    public bool $previousConfirmedIndependently = false;

    /**
     * @param PlacementRecord $order Exact installed request
     * @param ?PlacementRecord $previous Latest fact about the previous reservation, including its independent terminal
     * @param int $generation Issuing authority
     * @param int $attempt Issuing placement attempt
     * @param PlacementSelection $selection Demand and rollback basis before admission
     */
    public function __construct(
        public readonly PlacementRecord $order,
        public ?PlacementRecord $previous,
        public readonly int $generation,
        public readonly int $attempt,
        public readonly PlacementSelection $selection,
    ) {
        $this->hadReservation = $previous?->state->hostsAgent() === true;
    }
}
