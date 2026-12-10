<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;
use Generator;

/** Owned progress entries or a branch of the changes to the received positions. */
final readonly class FreezeProgressPositionPage
{
    /**
     * @param array<int, FreezeProgressSeen|self> $positions Owned slots in this page
     * @param ?Closure(Generator<int, ?int>): void $retire Budget owner for the page
     */
    public function __construct(public array $positions, ?Closure $retire = null)
    {
        if ($retire !== null) {
            FreezePayloadRetirement::bind($this, $retire);
        }
    }

    public function __destruct()
    {
        FreezePayloadRetirement::release($this, $this->positions);
    }
}
