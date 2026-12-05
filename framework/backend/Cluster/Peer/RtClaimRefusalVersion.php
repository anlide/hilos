<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

use Closure;
use Generator;
use Hilos\Cluster\Peer\DTO\RtClaimRefusal;
use Hilos\Cluster\Peer\Topic\RtClaimRefusalsPicture;

/** Local preparation and lifetime of one received refusal picture. */
final class RtClaimRefusalVersion
{
    /** @var array<string, int> Decision identities and their first position in publication order */
    public private(set) array $decisions = [];
    /** @var array<string, true> Addressed agent type and index pairs */
    private array $targets = [];
    public private(set) bool $prepared = false;
    public private(set) bool $valid = false;
    public private(set) bool $localEffectsComplete = false;

    /**
     * @param RtClaimRefusalsPicture|RtClaimRefusalList $picture Accepted topic payload or shared local decisions
     * @param ?int $term Eligible membership term at receipt
     */
    public function __construct(
        public private(set) RtClaimRefusalsPicture|RtClaimRefusalList|null $picture,
        public readonly ?int $term,
    )
    {
    }

    /**
     * @param ?Closure(): bool $current Authority of a local publication, absent for received decision history
     * @return Generator<int, void> One decision header or row key per preparation step
     */
    public function prepare(?Closure $current = null): Generator
    {
        if ($this->term !== null) {
            $entries = $this->picture instanceof RtClaimRefusalList ? $this->picture->walk() : $this->picture->refusals;
            foreach ($entries as $position => $refusal) {
                if ($current !== null && !$current()) {
                    return;
                }
                if ($refusal->authorityTerm !== $this->term) {
                    $this->prepared = true;
                    return;
                }
                $key = yield from self::decisionKey($refusal, $current);
                if ($key === null) {
                    return;
                }
                $this->decisions[$key] ??= $position;
                if ($this->picture instanceof RtClaimRefusalsPicture) {
                    $this->targets[serialize([$refusal->agentType, $refusal->agentIndex])] = true;
                }
            }
            $this->valid = true;
        }
        $this->prepared = true;
    }

    /**
     * @param string $agentType Agent type of the operation
     * @param ?string $agentIndex Address of the instance, or null for a singleton
     * @return bool Whether a valid prepared picture has a decision for that agent
     */
    public function concerns(string $agentType, ?string $agentIndex): bool
    {
        return $this->valid && isset($this->targets[serialize([$agentType, $agentIndex])]);
    }

    /**
     * @param int $position Position recorded during preparation
     * @return RtClaimRefusal Decision in that position
     */
    public function refusalAt(int $position): RtClaimRefusal
    {
        return $this->picture instanceof RtClaimRefusalList ? $this->picture->at($position) : $this->picture->refusals[$position];
    }

    /** @return Generator<int, void> One received row key, raw entry or index entry released per step */
    public function release(): Generator
    {
        yield from $this->picture->releaseReceivedEntries();
        yield from $this->releaseIndexes();
    }

    /** @return Generator<int, void> One prepared index entry released per step */
    public function releaseIndexes(): Generator
    {
        while ($this->decisions !== []) {
            array_pop($this->decisions);
            yield;
        }
        while ($this->targets !== []) {
            array_pop($this->targets);
            yield;
        }
    }

    /** Leaves the current picture readable and gives its retirement to the next replacement. */
    public function finishLocalEffects(): void
    {
        $this->localEffectsComplete = true;
    }

    /** @return Generator<int, void> Bounded retirement if this delivery was the last owner of the list */
    public function releaseLocalPicture(): Generator
    {
        if (!$this->picture instanceof RtClaimRefusalList) {
            return;
        }
        $release = RtClaimRefusalList::release($this->picture);
        $this->picture = null;
        yield from $release;
    }

    /**
     * @param RtClaimRefusal $refusal Decision described by its fields and ordered row keys
     * @param ?Closure(): bool $current Whether local preparation may still advance
     * @return Generator<int, void, mixed, ?string> Fixed-size identity, or null if local preparation was canceled
     */
    private static function decisionKey(RtClaimRefusal $refusal, ?Closure $current): Generator
    {
        $hash = hash_init('sha256');
        hash_update($hash, serialize([
            $refusal->collectionKey, $refusal->agentType, $refusal->agentIndex, $refusal->agentId,
            $refusal->holderNodeId, $refusal->holderAgentId, $refusal->authorityTerm,
        ]));
        yield;
        foreach ($refusal->walkStateIds() as $stateId) {
            if ($current !== null && !$current()) {
                return null;
            }
            hash_update($hash, serialize($stateId));
            yield;
        }
        return hash_final($hash);
    }
}
