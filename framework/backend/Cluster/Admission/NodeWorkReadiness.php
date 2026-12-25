<?php

declare(strict_types=1);

namespace Hilos\Cluster\Admission;

/**
 * Whether an accepted node can take placed work, and if not, what it lacks.
 *
 * Apart from the acceptance on purpose: a node that is in the cluster and takes no work is a normal
 * state, not a failed admission.
 */
enum NodeWorkReadiness: string
{
    /** The node confirms that it is open and declares room for at least one placed agent. */
    case Ready = 'ready';

    /** The node has not stated its placement mode on the current session, or states less than it once did. */
    case WaitingPlacementMode = 'waiting_placement_mode';

    /** The node confirms that it is blocked for new placed work. */
    case PlacementBlocked = 'placement_blocked';

    /** The node is open and declares no slot for a placed agent. */
    case NoDeclaredCapacity = 'no_declared_capacity';
}
