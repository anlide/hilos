<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Hilos\Cluster\Peer\PeerPageAdmission;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalSourceInterface;

/** Master-local source of an addressed request, kept with it across local dispatch holds. */
final class PeerPageRequestSource extends SignalSource
{
    public readonly ?PeerPageOpening $opening;

    /**
     * @param SignalSourceInterface $source Application source carried over the mesh
     * @param PeerPageAdmission $admission Exact ingress session and original socket admission
     */
    public function __construct(SignalSourceInterface $source, public readonly PeerPageAdmission $admission)
    {
        parent::__construct($source->getSource(), $source->getType(), $source->getIndex());
        $this->opening = PeerPageOpening::fromSource($source);
    }
}
