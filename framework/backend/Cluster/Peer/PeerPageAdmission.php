<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

use Hilos\Cluster\Peer\Session\PeerNodeSession;

/** Peer-only page admission, tied to the authenticated logical session at this end. */
final readonly class PeerPageAdmission
{
    /**
     * @param string $id Opaque identifier issued by the socket master
     * @param PeerNodeSession $session Logical session selected for the request or authenticated at ingress
     * @param int $bytes Original ingress charge, zero for an outgoing admission
     */
    public function __construct(public string $id, public PeerNodeSession $session, public int $bytes = 0)
    {
    }
}
