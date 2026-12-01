<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

/** Identity and cause shared by all outcomes from one ended generation. */
final readonly class PeerSessionEnd
{
    /**
     * @param string $nodeId Remote node
     * @param string $sessionId Ended session at that node
     * @param PeerSessionEndReason $reason First cause of its end
     */
    public function __construct(public string $nodeId, public string $sessionId, public PeerSessionEndReason $reason)
    {
    }
}
