<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

/** Frame counts for one peer session at the time the owner requested them. */
final readonly class PeerSessionCounters
{
    /**
     * @param int $sent Payloads accepted by send(), including the one that overflowed the buffer
     * @param int $acknowledged Payloads released by a cumulative receipt
     * @param int $resent Numbered writes beyond the first write of each payload
     * @param int $duplicatesDropped Incoming payloads discarded because their position was already accepted
     */
    public function __construct(
        public int $sent,
        public int $acknowledged,
        public int $resent,
        public int $duplicatesDropped,
    ) {
    }
}
