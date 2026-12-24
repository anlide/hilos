<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

/**
 * Placement mode of one node together with the revision that orders its changes.
 *
 * The revision only grows, across restarts too, so of two states of one node the one with the
 * higher revision is the later.
 */
final readonly class NodePlacementModeState
{
    /**
     * @param NodePlacementMode $mode Whether the node is open to new placed work or blocked
     * @param int $revision Number of the change that set the mode, 0 before the first one
     */
    public function __construct(
        public NodePlacementMode $mode,
        public int $revision,
    ) {
    }

    /**
     * State of a node whose mode was never changed, and so of a node that carries no file.
     *
     * @return self Open at revision 0
     */
    public static function initial(): self
    {
        return new self(NodePlacementMode::Open, 0);
    }
}
