<?php

declare(strict_types=1);

namespace Hilos\Socket\Server;

/** An opened replacement retained for worker channels that may have bootstrapped before it. */
final readonly class WorkerReHydrateAnnouncement
{
    /**
     * @param int $round Number assigned when the barrier opened
     * @param string $frame Encoded announcement shared with the physical delivery walk
     * @param ?int $lastSlot Last occupied slot at capture, null for an empty snapshot
     * @param ?int $lastLaunch Last child launch at capture, null when launches are not tracked
     */
    public function __construct(public int $round, public string $frame, public ?int $lastSlot, public ?int $lastLaunch)
    {
    }
}
