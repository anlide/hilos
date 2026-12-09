<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use WeakReference;

/** A Stop for a stray copy that does not own the leader's current assignment. */
final class HostedCleanupStop
{
    /** @var ?WeakReference<PeerNodeSession> Exact generation on which the request was last offered */
    public ?WeakReference $offeredOn = null;

    public int $offer = 0;
    public ?int $offeredVersion = null;
    public ?int $offeredLeaves = null;
    public bool $pending = false;
    public bool $positioned = false;

    /** @param PeerStopAgentDTO $order Command retained while the same copy requires cleanup */
    public function __construct(public readonly PeerStopAgentDTO $order)
    {
    }

    /**
     * @param ?PlacementId $id Assignment reported by the host
     * @return bool Whether the command names that same copy
     */
    public function matches(?PlacementId $id): bool
    {
        return $id?->equals($this->order->placementId) ?? $this->order->placementId === null;
    }
}
