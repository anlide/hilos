<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Hilos\Core\Analytics\VisitClaimData;

/** A single Place observed at issuance or acceptance. Hosted snapshots cannot reconstruct this evidence. */
final class VisitPlace
{
    /** The first dispatch requiring this proof can retry against the same order. */
    public ?int $dispatch = null;

    /**
     * @param PlacementId $order Actual Place
     * @param int $generation Local authority incarnation
     * @param string $nodeId Host addressed by this order
     * @param string $masterStart Host launch at issuance or acceptance
     * @param ?string $sessionId Session between host and leader, absent for local execution
     */
    public function __construct(
        public readonly PlacementId $order,
        public readonly int $generation,
        public readonly string $nodeId,
        public readonly string $masterStart,
        public readonly ?string $sessionId,
    ) {
    }

    /**
     * @param VisitClaimData $claim Dispatch under consideration
     * @param int $generation Current placement authority
     * @param string $nodeId Confirmed host
     * @param ?string $sessionId Current session with the other node
     * @return bool Whether this Place belongs to the confirmed order and the same two node launches
     */
    public function matches(VisitClaimData $claim, int $generation, string $nodeId, ?string $sessionId): bool
    {
        return $this->generation === $generation && $this->nodeId === $nodeId && $this->sessionId === $sessionId
            && $this->masterStart === $claim->masterStart && $this->order->equals($claim->placementId);
    }
}
