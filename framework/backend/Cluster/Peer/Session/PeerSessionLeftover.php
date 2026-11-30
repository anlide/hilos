<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

/** One unacknowledged payload returned to the owner at the end of the session. */
final readonly class PeerSessionLeftover
{
    /**
     * @param int $sequence Position assigned when the session accepted the payload
     * @param string $payload Original payload bytes
     * @param bool $written Whether any connection's writer was ever handed this position
     */
    public function __construct(
        public int $sequence,
        public string $payload,
        public bool $written,
    ) {
    }
}
