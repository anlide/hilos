<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

/**
 * Placement mode of a cluster node: whether the node is open to new placed work or blocked.
 *
 * The node itself keeps the mode, on its own disk ({@see NodePlacementModeStore}). Work already
 * placed on the node is outside the mode: a placement block stops nothing that runs. A blocked node
 * is chosen for no new placed work, and it refuses such work itself when an order still reaches it
 * ({@see PlacementCandidate::refusal()}, HIL-2778).
 */
enum NodePlacementMode: string
{
    /** The node is open to new placed work; the mode of a node nobody has blocked yet. */
    case Open = 'open';

    /** The node is closed to new placed work until the block is lifted. */
    case Blocked = 'blocked';
}
