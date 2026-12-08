<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Core\Router\SignalSourceInterface;

/** Master-local provenance of a browser action received over the mesh. */
final class PeerActionRequestSource extends ActionRequestSource
{
    /**
     * @param SignalSourceInterface $source Application source carried by the frame
     * @param ?PeerNodeSession $origin Original session validated for a refusal, absent for other peer actions
     * @param bool $refusalAllowed Original route's permission carried in the peer envelope
     */
    public function __construct(SignalSourceInterface $source, public readonly ?PeerNodeSession $origin, bool $refusalAllowed)
    {
        parent::__construct($source, $refusalAllowed);
    }
}
