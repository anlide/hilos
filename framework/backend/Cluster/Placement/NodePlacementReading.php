<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

/**
 * What a reader may say about the placement mode of a node, its own or another one.
 *
 * Not {@see NodePlacementMode}, because that is what a node states about itself and it always has
 * one of two values. A reader can also be without a statement it may rely on, and that is neither
 * open nor blocked.
 */
enum NodePlacementReading
{
    /** The node states that it is open to new placed work. */
    case Open;

    /** The node states that it is blocked. */
    case Blocked;

    /** There is no statement of the node to rely on. */
    case Unknown;
}
