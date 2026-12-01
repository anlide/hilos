<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

use Hilos\Cluster\Peer\PeerLink;

/** Membership of one open transport, including a drained reader awaiting physical close. */
final class PeerSessionBinding
{
    public ?self $previous = null;
    public ?self $next = null;

    /** @param PeerLink $link Transport removed from this generation on close */
    public function __construct(public readonly PeerLink $link)
    {
    }
}
