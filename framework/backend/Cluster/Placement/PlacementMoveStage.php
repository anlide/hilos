<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

/** How far the leader has taken a move of an agent to another node that has not ended yet. */
enum PlacementMoveStage: string
{
    /** The old host has not confirmed its stop yet. */
    case Stopping = 'stopping';

    /** The old copy is gone and no replacement order is assigned yet. */
    case Choosing = 'choosing';

    /** A replacement order is assigned to a node and its worker has not confirmed it yet. */
    case Starting = 'starting';

    /** The start elsewhere failed and the agent is being put back on its source. */
    case Returning = 'returning';
}
