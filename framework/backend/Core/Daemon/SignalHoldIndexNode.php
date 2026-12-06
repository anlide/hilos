<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

/** Scalar-only AVL node owned by one index; no cursor retains a branch or a payload. */
final class SignalHoldIndexNode
{
    public ?self $left = null;

    public ?self $right = null;

    public int $height = 1;

    public int $minimumPosition;

    /**
     * @param int $identity Stable owner-local order key
     * @param int $position Earliest contributing physical input
     */
    public function __construct(public int $identity, public int $position = 0)
    {
        $this->minimumPosition = $position;
    }
}
