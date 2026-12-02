<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\Session\PeerSession;
use WeakReference;

/** A socket master's exact release, retained until the serving node receives it or the socket closes. */
final class PeerPageRelease
{
    /** @var ?WeakReference<PeerLink> Writer originally asked to assign a session position */
    public ?WeakReference $writer = null;

    /** @var ?WeakReference<PeerSession> Session that assigned the position */
    public ?WeakReference $session = null;

    /** Position assigned after any wait in the writer's RT stream. */
    public ?int $position = null;

    /**
     * @param PeerSignalDTO $frame Existing addressed unsubscribe
     * @param string $acceptKey Socket whose full connection list can revive the old mirror
     */
    public function __construct(public readonly PeerSignalDTO $frame, public readonly string $acceptKey)
    {
    }
}
