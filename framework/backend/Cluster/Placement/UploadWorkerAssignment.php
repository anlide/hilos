<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

/** Continuous confirmation of one upload worker. A later return to this order gets a new identity. */
final readonly class UploadWorkerAssignment
{
    /**
     * @param string $nodeId Node running the confirmed worker
     * @param bool $local Whether this is the observing node
     * @param ?PlacementId $order Worker-confirmed order for a policy-placed upload agent
     * @param ?string $leader Confirming authority for a cluster-wide upload agent
     * @param ?int $term Current authority term when the placement has one
     */
    public function __construct(
        public string $nodeId,
        public bool $local,
        public ?PlacementId $order,
        public ?string $leader,
        public ?int $term,
    ) {
    }

    /** @return string Common identity at the two masters; local continuity is checked by object identity */
    public function checkAddress(): string
    {
        return hash('sha256', serialize([$this->nodeId, $this->leader, $this->term, $this->order?->toArray()]));
    }
}
