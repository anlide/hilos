<?php

declare(strict_types=1);

namespace Hilos\Socket\Server;

/** An opened database replacement that members of its transport snapshot can still receive at registration. */
final readonly class WorkerReHydrateAnnouncement
{
    /**
     * @param int $round Number assigned when the barrier opened
     * @param string $frame Encoded announcement shared with the physical delivery walk
     * @param ?int $lastSlot Last occupied slot at capture, null for an empty snapshot
     */
    public function __construct(public int $round, public string $frame, public ?int $lastSlot)
    {
    }
}
