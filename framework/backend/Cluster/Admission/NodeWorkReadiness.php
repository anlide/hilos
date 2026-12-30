<?php

declare(strict_types=1);

namespace Hilos\Cluster\Admission;

use Hilos\Cluster\ClusterRegistry;
use Hilos\Cluster\Placement\NodeCapacities;
use Hilos\Cluster\Placement\NodePlacementReading;
use Hilos\Cluster\Placement\ResourceProfile;

/**
 * Whether a node of the cluster can take placed work, and if not, what it lacks.
 *
 * Apart from the acceptance of the node and from the lifting of its block on purpose: a node that is in the
 * cluster or open and takes no work is a normal state, not a failed command.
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

    /** @var float Slots a node declares at least when it has room for one placed agent */
    private const float MIN_SLOTS = 1.0;

    /**
     * @param ClusterRegistry $registry Registry of the leader that answers
     * @param string $nodeId Node to ask about
     * @return self What the registry holds of the node now, waiting for its mode when it has no record of it
     */
    public static function of(ClusterRegistry $registry, string $nodeId): self
    {
        return match ($registry->placementReading($nodeId)) {
            NodePlacementReading::Unknown => self::WaitingPlacementMode,
            NodePlacementReading::Blocked => self::PlacementBlocked,
            NodePlacementReading::Open =>
                NodeCapacities::fromTags($registry->node($nodeId)->capabilities)->capacity(ResourceProfile::RESOURCE_SLOTS) >= self::MIN_SLOTS
                    ? self::Ready
                    : self::NoDeclaredCapacity,
        };
    }
}
