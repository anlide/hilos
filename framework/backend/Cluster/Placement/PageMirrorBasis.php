<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Hilos\Core\Agent\AgentId;

/** The serving basis of one FULL, independent of the readiness of the published placement. */
final readonly class PageMirrorBasis
{
    /**
     * @param AgentId $address Agent that handled the request
     * @param string $nodeId Master that delivered the request
     * @param ?PlacementId $order Local execution order or last order observed on the remote route
     * @param ?string $generation Execution generation, or the observed start for a legacy return
     * @param ?string $generationBeforeSend Start already observed on the remote route before this execution answered
     */
    public function __construct(
        public AgentId $address,
        public string $nodeId,
        public ?PlacementId $order,
        public ?string $generation,
        private ?string $generationBeforeSend = null,
    ) {
    }

    /**
     * @param PageMirrorProof $current Fresh, confirmed publication for this opening
     * @return bool Whether that start requires the opening to build a new mirror
     */
    public function needsRecovery(PageMirrorProof $current): bool
    {
        if ($current->address != $this->address || $current->nodeId !== $this->nodeId) {
            return true;
        }

        if ($this->generation !== null && $current->generation !== null) {
            // A publication seen before sending cannot supersede the proved execution of that FULL.
            return $this->generation !== $current->generation && $this->generationBeforeSend !== $current->generation;
        }
        return $this->order?->precedes($current->order) === true;
    }
}
