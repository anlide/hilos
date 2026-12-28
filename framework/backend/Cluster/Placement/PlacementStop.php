<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use WeakReference;

/** One leader-side stop obligation, retained through acknowledgement and rejoin. */
final class PlacementStop
{
    public bool $sent = false;
    /** A refusal publication took ownership of this Stop's admission. */
    public bool $dependsOnRefusal = false;

    /** Advances for each submission of this duty. */
    public int $sendAttempt = 0;

    /** Positioned drain requests without proof that they ended before admission. */
    public int $unsettledDrainSends = 0;

    /** Addressed fit renewed for an exact retry, without reranking the cluster. */
    public ?DrainPlacementFit $replayFit = null;

    /** Local position at which this duty entered the current host index. */
    public int $indexedSequence = 0;

    /** @var ?WeakReference<PeerNodeSession> Exact generation that last positioned this Stop */
    public ?WeakReference $positionedSession = null;

    /** Leave epoch of the ordinary position while it can still account for this Stop. */
    public ?int $ordinaryPositionedLeaves = null;

    /** @var ?WeakReference<PeerNodeSession> Previous distinct generation to position this Stop */
    public ?WeakReference $previousPositionedSession = null;

    /**
     * @param string $nodeId Host ordered to stop
     * @param PeerStopAgentDTO $order Exact command issued to the host
     */
    public function __construct(
        public readonly string $nodeId,
        public readonly PeerStopAgentDTO $order,
    ) {
    }

    /**
     * @param ?PlacementRecord $record Registry record still awaiting this stop
     * @return bool Whether the stop belongs to this assignment and host
     */
    public function matches(?PlacementRecord $record): bool
    {
        $id = $this->order->placementId;

        return $record?->nodeId === $this->nodeId
            && ($id === null ? $record->placementId === null : $id->equals($record->placementId));
    }
}
