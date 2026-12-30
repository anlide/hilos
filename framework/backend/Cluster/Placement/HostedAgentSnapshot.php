<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Hilos\Cluster\ClusterCommandConstants;

/**
 * One placed agent this node holds, as the node itself knows it, for inspection (HIL-2785).
 *
 * The node's own account and not the leader's: the record carries the order the node accepted, so the
 * same order is recognized by its placement id here and in the leader's placements. An accepted order
 * is not yet a running agent: only `workerStarted` says that the worker confirmed it.
 */
final readonly class HostedAgentSnapshot
{
    /**
     * @param PlacementRecord $record Record of the order this node holds, placing or started
     * @param bool $stopping Whether a local stop of the agent is not settled yet
     */
    public function __construct(
        public PlacementRecord $record,
        public bool $stopping,
    ) {
    }

    /**
     * Renders the snapshot as a row of the `test:cluster:inspect` reply.
     *
     * @return array<string, mixed> Snapshot row
     */
    public function toArray(): array
    {
        return [
            ClusterCommandConstants::FIELD_PLACEMENT_AGENT_TYPE => $this->record->agentType,
            ClusterCommandConstants::FIELD_PLACEMENT_AGENT_INDEX => $this->record->agentIndex,
            ClusterCommandConstants::FIELD_PLACEMENT_AGENT_ID => $this->record->agentId(),
            ClusterCommandConstants::FIELD_PLACEMENT_ID => $this->record->placementId?->toArray(),
            ClusterCommandConstants::FIELD_PLACEMENT_STATE => $this->record->state->value,
            ClusterCommandConstants::FIELD_PLACEMENT_WORKER_STARTED => $this->record->workerStarted,
            ClusterCommandConstants::FIELD_HOSTED_AGENT_STOPPING => $this->stopping,
        ];
    }
}
