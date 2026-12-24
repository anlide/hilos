<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalSourceInterface;
use WeakReference;

/** Source of an ordinary direct page reply already admitted by the peer transport. */
final class PeerDirectPageReplySource extends SignalSource
{
    /** @var WeakReference<PendingPageDelivery> Serving attempt at ingress */
    public readonly WeakReference $delivery;

    /**
     * @param SignalSourceInterface $source Application source of the reply
     * @param PeerNodeSession $session Authenticated direct socket session
     * @param PendingPageDelivery $delivery Exact serving attempt at ingress
     */
    public function __construct(SignalSourceInterface $source, public readonly PeerNodeSession $session, PendingPageDelivery $delivery)
    {
        parent::__construct($source->getSource(), $source->getType(), $source->getIndex());
        $this->delivery = WeakReference::create($delivery);
    }
}
