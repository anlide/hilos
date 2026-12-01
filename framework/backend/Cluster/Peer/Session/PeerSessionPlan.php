<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

/** Session negotiated by a candidate, applied only when that candidate wins. */
final readonly class PeerSessionPlan
{
    /**
     * @param string $id Session named by the accepting node
     * @param bool $resume Whether activation continues the existing session
     * @param int $peerReceivedThrough Last outbound position the peer received
     */
    private function __construct(public string $id, public bool $resume, public int $peerReceivedThrough)
    {
    }

    /**
     * @param string $id Existing session identity
     * @param int $peerReceivedThrough Receive cursor supplied by the peer
     * @return self Plan to continue that session
     */
    public static function resume(string $id, int $peerReceivedThrough): self
    {
        return new self($id, true, $peerReceivedThrough);
    }

    /**
     * @param string $id Newly offered session identity
     * @return self Plan to open an empty session
     */
    public static function fresh(string $id): self
    {
        return new self($id, false, 0);
    }
}
