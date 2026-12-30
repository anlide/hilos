<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Hilos\Cluster\ClusterCommandConstants;

/**
 * The leader's pass over one drained node, as it stands at the moment of an inspection (HIL-2785).
 *
 * The record itself belongs to the source: this is the version this pass has read or written last,
 * and what it is doing about it.
 */
final readonly class NodeDrainPassSnapshot
{
    /**
     * @param string $nodeId Source node
     * @param string $start Start of the source process the pass is bound to
     * @param int $revision Revision of the block the pass is bound to
     * @param int $version Record version known to this pass, 0 until it has read the record; a reread starts from 0
     * @param NodeDrainStage $stage What the pass is doing
     * @param ?string $agentId Address the pass is busy with, or null when it is busy with none
     * @param list<string> $held Addresses whose outcome is unproven, which keep an unfinished pass from ending
     * @param array<string, ?list<PlacementRefusal>> $noDestination Current refusals per address without a destination,
     *     for online candidates after excluding the source and nodes already tried for that address in this pass.
     *     The reason is `no_online_nodes` when no candidate remains. An empty list means at least one remaining
     *     candidate passes the checks now. The earlier selection decision requires evidence from that attempt.
     *     Null means the refusals could not be computed.
     */
    public function __construct(
        public string $nodeId,
        public string $start,
        public int $revision,
        public int $version,
        public NodeDrainStage $stage,
        public ?string $agentId,
        public array $held,
        public array $noDestination,
    ) {
    }

    /**
     * Renders the snapshot as a row of the `test:cluster:inspect` reply.
     *
     * @return array<string, mixed> Snapshot row
     */
    public function toArray(): array
    {
        $noDestination = [];
        foreach ($this->noDestination as $agentId => $refusals) {
            $noDestination[] = [
                ClusterCommandConstants::FIELD_PLACEMENT_AGENT_ID => (string)$agentId,
                ClusterCommandConstants::FIELD_PLACEMENT_REFUSALS => $refusals === null ? null : array_map(
                    static fn(PlacementRefusal $refusal): array => $refusal->toArray(),
                    $refusals,
                ),
            ];
        }

        return [
            ClusterCommandConstants::FIELD_NODE_ID => $this->nodeId,
            ClusterCommandConstants::FIELD_NODE_START => $this->start,
            ClusterCommandConstants::FIELD_REVISION => $this->revision,
            ClusterCommandConstants::FIELD_DRAIN_VERSION => $this->version,
            ClusterCommandConstants::FIELD_DRAIN_STAGE => $this->stage->value,
            ClusterCommandConstants::FIELD_PLACEMENT_AGENT_ID => $this->agentId,
            ClusterCommandConstants::FIELD_DRAIN_HELD => $this->held,
            ClusterCommandConstants::FIELD_DRAIN_NO_DESTINATION => $noDestination,
        ];
    }
}
