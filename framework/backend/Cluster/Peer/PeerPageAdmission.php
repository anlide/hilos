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
     */
    public function __construct(public string $id, public PeerNodeSession $session)
    {
    }
}
