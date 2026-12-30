<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Hilos\Cluster\ClusterCommandConstants;

/** The drain passes a leader holds in its current term, for inspection (HIL-2785). */
final readonly class NodeDrainPassesSnapshot
{
    /**
     * @param int $term Term the leader holds them in
     * @param bool $scanning Whether some nodes are still to be checked for a drain, so the list may grow
     * @param list<NodeDrainPassSnapshot> $passes Passes held now, ordered by node id
     */
    public function __construct(
        public int $term,
        public bool $scanning,
        public array $passes,
    ) {
    }

    /**
     * Renders the snapshot as the `drainPasses` object of the `test:cluster:inspect` reply.
     *
     * @return array<string, mixed> Snapshot object
     */
    public function toArray(): array
    {
        return [
            ClusterCommandConstants::FIELD_TERM => $this->term,
            ClusterCommandConstants::FIELD_DRAIN_SCANNING => $this->scanning,
            ClusterCommandConstants::FIELD_DRAIN_PASS_ROWS => array_map(
                static fn(NodeDrainPassSnapshot $pass): array => $pass->toArray(),
                $this->passes,
            ),
        ];
    }
}
