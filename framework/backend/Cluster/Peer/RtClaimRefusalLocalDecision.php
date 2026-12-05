<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

use Closure;
use Generator;
use Hilos\Cluster\Peer\DTO\PeerRtClaimEntry;
use Hilos\Cluster\Peer\DTO\RtClaimRefusal;
use WeakReference;

/** One local judgment and the immutable claims that supplied its overlap. */
final class RtClaimRefusalLocalDecision
{
    /** @var WeakReference<PeerRtClaimEntry> */
    private readonly WeakReference $claim;
    /** @var WeakReference<PeerRtClaimEntry> */
    private readonly WeakReference $holder;
    private ?int $generation = null;
    private ?self $previous = null;

    /**
     * @param int $position Registry sequence unique to this judgment
     * @param RtClaimRefusal $refusal Exact judgment in the local picture
     * @param PeerRtClaimEntry $claim Rejected claim, owned by the registry
     * @param PeerRtClaimEntry $holder Selected incumbent, owned by the registry
     * @param ?self $previous Prior local judgment at this address, if still potentially continuous
     */
    public function __construct(
        private readonly int $position,
        public readonly RtClaimRefusal $refusal,
        PeerRtClaimEntry $claim,
        PeerRtClaimEntry $holder,
        ?self $previous,
    ) {
        $this->claim = WeakReference::create($claim);
        $this->holder = WeakReference::create($holder);
        if ($previous !== null && $refusal->canContinue($previous->refusal)) {
            $this->previous = $previous;
        } else {
            $this->generation = $position;
        }
    }

    /**
     * @param PeerRtClaimEntry $claim Current rejected entry
     * @param int $term Current term
     * @return ?PeerRtClaimEntry Prior holder while the same rejected entry and term are live
     */
    public function holderFor(PeerRtClaimEntry $claim, int $term): ?PeerRtClaimEntry
    {
        return $this->claim->get() === $claim && $this->refusal->authorityTerm === $term ? $this->holder->get() : null;
    }

    /**
     * @param Closure(): bool $current Whether the authority and this exact judgment are still current
     * @return Generator<int, void, mixed, ?int> Continuous decision generation, or null if superseded
     */
    public function resolveGeneration(Closure $current): Generator
    {
        // Predecessors were fixed at judgment time. Later publications cannot add comparisons to this position.
        $candidate = $this;
        while ($candidate->generation === null) {
            if (!$current()) {
                return null;
            }
            $previous = $candidate->previous;
            $same = yield from $candidate->refusal->compareInSteps($previous->refusal, $current);
            if ($same === null) {
                return null;
            }
            if (!$same) {
                $candidate->generation = $candidate->position;
                break;
            }
            $candidate = $previous;
            yield;
        }
        return $this->generation = $candidate->generation;
    }

    /** @return Generator<int, void> Release evidence no longer needed by this judgment */
    public function releaseResolvedPredecessor(): Generator
    {
        if ($this->generation !== null && $this->previous !== null) {
            $release = self::release($this->previous);
            $this->previous = null;
            yield from $release;
        }
    }

    /**
     * @param self $decision Entry whose owner is releasing it
     * @return Generator<int, void> One detached generation or row key released per step
     */
    public static function release(self $decision): Generator
    {
        while ($decision !== null) {
            $owner = WeakReference::create($decision);
            $release = RtClaimRefusal::releaseStateIds($decision->refusal);
            $previous = $decision->previous;
            unset($decision);
            if ($owner->get() !== null) {
                return;
            }
            yield;
            yield from $release;
            $decision = $previous;
        }
    }
}
