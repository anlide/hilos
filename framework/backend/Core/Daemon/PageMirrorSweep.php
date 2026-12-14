<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Generator;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Core\Agent\AgentId;

/** A finite pass over the socket master's address index. */
final readonly class PageMirrorSweep
{
    public ?int $announcedLeaves;

    /**
     * @param int $through Last address and registration slot admitted by the fact
     * @param Generator<int, AgentId> $addresses Live addresses through that cutoff
     * @param ?PeerNodeSession $source Exact remote publisher, absent for a placement view
     * @param ?int $copyFloor First fresh version of the hosted copy
     */
    public function __construct(
        public int $through,
        public Generator $addresses,
        public ?PeerNodeSession $source = null,
        public ?int $copyFloor = null,
    ) {
        $this->announcedLeaves = $source?->announcedLeaves;
    }
}
