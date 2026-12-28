<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Closure;

/** Identifies the named and fallback phases of one restart and whoever waits for its end. */
final readonly class PlacementRestartIntent
{
    /**
     * @param ?Closure(?string, ?string): void $reply Completion for the original operator, when supplied; a planned move
     *     reads its own end out of it
     * @param ?Closure(MoveEnd): void $ended Caller of a planned move, told once how it ended; null for any other restart
     * @param ?NodeDrainMove $drain Evidence retained across the picks and the narrow return of a drain move
     */
    public function __construct(
        public ?Closure $reply,
        public ?Closure $ended = null,
        public ?NodeDrainMove $drain = null,
    ) {
    }
}
