<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalSourceInterface;

/** Authenticated socket master and exact admission for a browser request waiting on this master. */
final class PeerGroupRequestSource extends SignalSource
{
    /** Whether the socket master has withdrawn this admission. */
    public bool $canceled = false;

    /**
     * @param SignalSourceInterface $source Application source carried by the signal
     * @param PeerNodeSession $session Authenticated socket-master session that handed off the request
     * @param string $acceptKey Original browser connection
     * @param int $generation Membership generation of the original request
     * @param string $attemptId Exact pending admission issued by the socket master
     */
    public function __construct(
        SignalSourceInterface $source,
        public readonly PeerNodeSession $session,
        public readonly string $acceptKey,
        public readonly int $generation,
        public readonly string $attemptId,
    ) {
        parent::__construct($source->getSource(), $source->getType(), $source->getIndex());
    }
}
