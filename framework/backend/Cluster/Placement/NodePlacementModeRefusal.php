<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

/**
 * Why a command to change the placement mode of a node was refused ({@see NodePlacementModeControl::change()}).
 *
 * The two refusals about a drain belong to the lifting of a block alone ({@see NodeDrainControl::open()}).
 */
enum NodePlacementModeRefusal: string
{
    /** This node does not lead the cluster, and only the leader changes a placement mode. */
    case NotLeader = 'not_leader';

    /** The leader sees no quorum of masters. */
    case NoQuorum = 'no_quorum';

    /** The registry of the leader holds no record of the node. */
    case UnknownNode = 'unknown_node';

    /** The node states no placement mode on its current session, so there is no revision to follow. */
    case ModeUnconfirmed = 'mode_unconfirmed';

    /** An earlier order to the same node has not ended yet. */
    case Busy = 'busy';

    /** The node refused the order, or answered with another state than the ordered one. */
    case NodeRefused = 'node_refused';

    /** The node holds an unfinished drain, and lifting the block would end it without the operator's consent. */
    case DrainActive = 'drain_active';

    /** The drain record of the node could not be read, so lifting the block might end a drain nobody was told of. */
    case DrainUnconfirmed = 'drain_unconfirmed';
}
