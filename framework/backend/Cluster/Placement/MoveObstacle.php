<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

/**
 * Why an agent cannot be taken off its node by a planned move.
 *
 * The first three come from the agent's declaration and hold until the declaration changes.
 * The other three describe this moment ({@see self::passes()}).
 */
enum MoveObstacle: string
{
    /** A copy runs on every node, so there is nowhere to move it. */
    case NodeDuty = 'node_duty';

    /** The agent runs wherever leadership sits and moves only with it. */
    case LeaderDuty = 'leader_duty';

    /** The agent's registry entry forbids planned moves. */
    case Pinned = 'pinned';

    /** The agent's worker is inside a declared long operation. */
    case Busy = 'busy';

    /** Nobody can confirm here that one settled copy runs on one known node. */
    case StateUnknown = 'state_unknown';

    /** No node other than the agent's host can take it now. */
    case NoDestination = 'no_destination';

    /**
     * @return bool Whether waiting can clear the obstacle without a change of the declaration
     */
    public function passes(): bool
    {
        return $this === self::Busy || $this === self::StateUnknown || $this === self::NoDestination;
    }
}
