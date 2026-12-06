<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Closure;

/** Identifies the named and fallback phases of one restart and its original operator. */
final readonly class PlacementRestartIntent
{
    /** @param ?Closure(?string, ?string): void $reply Completion for the original operator, when supplied */
    public function __construct(public ?Closure $reply)
    {
    }
}
