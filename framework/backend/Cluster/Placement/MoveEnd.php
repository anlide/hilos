<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

/**
 * The one end of a planned move, as its caller hears it.
 */
final readonly class MoveEnd
{
    /**
     * @param MoveOutcome $outcome How the move ended
     * @param ?string $nodeId Node the agent works on now: the target once moved, the source once called off or returned
     * @param ?MoveObstacle $obstacle What called the move off, known only with {@see MoveOutcome::CalledOff}
     * @param ?int $busyUntilMs Declared end of the host's long operation (UTC, epoch ms), known only with {@see MoveObstacle::Busy}
     * @param ?string $reason Why the agent did not stay where the move sent it, in English; null when moved or called off
     */
    public function __construct(
        public MoveOutcome $outcome,
        public ?string $nodeId = null,
        public ?MoveObstacle $obstacle = null,
        public ?int $busyUntilMs = null,
        public ?string $reason = null,
    ) {
    }
}
