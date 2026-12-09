<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Hilos\Cluster\Peer\Session\PeerNodeSession;
use WeakReference;

/** Cutoff captured before a new exact session can reenter placement. */
final class HostedStopRejoin
{
    /** @var WeakReference<PeerNodeSession> Exact generation, independent of its writers */
    public readonly WeakReference $session;

    /** Whether the one replay pass has been claimed. */
    public bool $replayed = false;

    /**
     * @param PeerNodeSession $session Newly opened exact peer session
     * @param ?WeakReference<PeerNodeSession> $previousSession Previous exact session of this same node
     * @param string $issuer Leader whose issuance counters were captured
     * @param int $term Issuer's term at capture
     * @param int $generation Issuer's local authority generation at capture
     * @param int $placementSequence Last known placement issuance at capture
     * @param int $stopSequence Last Stop issuance or attempt at capture
     */
    public function __construct(
        PeerNodeSession $session,
        public readonly ?WeakReference $previousSession,
        public readonly string $issuer,
        public readonly int $term,
        public readonly int $generation,
        public readonly int $placementSequence,
        public readonly int $stopSequence,
    ) {
        $this->session = WeakReference::create($session);
    }

    /**
     * @param PlacementStop $stop Exact duty being judged
     * @return bool Whether the duty was positioned by the old session before this boundary
     */
    public function covers(PlacementStop $stop): bool
    {
        $id = $stop->order->placementId;
        if ($id === null || $this->previousSession === null || $stop->indexedSequence > $this->stopSequence
            || $stop->order->authorityTerm !== $this->term
            || ($id->leaderNodeId === $this->issuer && $id->term === $this->term && $id->sequence > $this->placementSequence)) {
            return false;
        }
        return $this->previousSession === $stop->positionedSession || $this->previousSession === $stop->previousPositionedSession;
    }
}
