<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

/**
 * Whether one agent can be taken off its node by a planned move, and what stands in the way.
 */
final readonly class MoveVerdict
{
    /**
     * @param ?MoveObstacle $obstacle The one obstacle named, or null when the move is allowed
     * @param bool $singleWriter Whether the agent's worker class claims writes to a DB or RT collection
     * @param ?int $busyUntilMs Declared end of the worker's long operation (UTC, epoch ms), known only with {@see MoveObstacle::Busy}
     */
    public function __construct(
        public ?MoveObstacle $obstacle,
        public bool $singleWriter,
        public ?int $busyUntilMs = null,
    ) {
    }

    /**
     * @return bool Whether nothing stands in the way of a planned move
     */
    public function isAllowed(): bool
    {
        return $this->obstacle === null;
    }
}
