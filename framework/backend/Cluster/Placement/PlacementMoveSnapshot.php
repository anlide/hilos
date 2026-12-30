<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Hilos\Cluster\ClusterCommandConstants;
use Hilos\Constants\AgentConstants;

/**
 * One unfinished move of an agent to another node, as the leader keeps it for inspection (HIL-2785).
 *
 * Until an order is assigned `toNodeId` is only the node proposed for it, and a returning move names
 * its source there.
 */
final readonly class PlacementMoveSnapshot
{
    /**
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param string $fromNodeId Node the agent is taken off
     * @param string $toNodeId Node the agent is to run on at this stage
     * @param PlacementMoveStage $stage How far the move has come
     * @param ?string $reason Why the start elsewhere failed; null unless the move is returning
     */
    public function __construct(
        public string $agentType,
        public ?string $agentIndex,
        public string $fromNodeId,
        public string $toNodeId,
        public PlacementMoveStage $stage,
        public ?string $reason,
    ) {
    }

    /**
     * Returns the agent id ("type" or "type:index") the move is kept under.
     *
     * @return string Agent id
     */
    public function agentId(): string
    {
        return $this->agentIndex !== null
            ? $this->agentType . AgentConstants::ID_SEPARATOR . $this->agentIndex
            : $this->agentType;
    }

    /**
     * Renders the snapshot as a row of the `test:cluster:inspect` reply.
     *
     * @return array<string, mixed> Snapshot row
     */
    public function toArray(): array
    {
        return [
            ClusterCommandConstants::FIELD_PLACEMENT_AGENT_TYPE => $this->agentType,
            ClusterCommandConstants::FIELD_PLACEMENT_AGENT_INDEX => $this->agentIndex,
            ClusterCommandConstants::FIELD_PLACEMENT_AGENT_ID => $this->agentId(),
            ClusterCommandConstants::FIELD_MOVE_FROM_NODE_ID => $this->fromNodeId,
            ClusterCommandConstants::FIELD_MOVE_TO_NODE_ID => $this->toNodeId,
            ClusterCommandConstants::FIELD_MOVE_STAGE => $this->stage->value,
            ClusterCommandConstants::FIELD_PLACEMENT_REASON => $this->reason,
        ];
    }
}
