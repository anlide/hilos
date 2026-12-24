<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

/**
 * How a command to change the placement mode of a node ended ({@see NodePlacementModeControl::change()}).
 */
enum NodePlacementModeResult: string
{
    /** The node is in the requested mode: it answered so, or it confirmed that mode before the command. */
    case Applied = 'applied';

    /** The command was not carried out, and the node keeps the mode it had ({@see NodePlacementModeRefusal}). */
    case Refused = 'refused';

    /** No answer of the node was heard: it was lost or late, or the order never left. The node may be in either mode. */
    case Unknown = 'unknown';
}
