<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

use Generator;
use Hilos\Cluster\Peer\DTO\PeerRtClaimEntry;
use Hilos\Cluster\Peer\DTO\RtClaimRefusal;
use WeakReference;

/** One leader-side judgment, shared by the registry and its local delivery. */
final class RtClaimRefusalList
{
    /** @var list<RtClaimRefusal|RtClaimRefusalLocalDecision> Decisions in arbitration order */
    private array $entries = [];

    /** @var array<string, true> Exact agent addresses known as the decisions are judged */
    private array $targets = [];

    /** @var array<string, int> One decision per collection of an addressed local claim */
    private array $positions = [];

    /** @param bool $local Whether this list is also read and retired by the leader's local delivery */
    public function __construct(private readonly bool $local = false)
    {
    }

    /** @param RtClaimRefusal|RtClaimRefusalLocalDecision $decision Next decision in arbitration order */
    public function append(RtClaimRefusal|RtClaimRefusalLocalDecision $decision): void
    {
        if ($decision instanceof RtClaimRefusalLocalDecision) {
            $refusal = $decision->refusal;
            $this->positions[self::decisionAddress($refusal->agentType, $refusal->agentIndex, $refusal->agentId, $refusal->collectionKey)] =
                count($this->entries);
            $this->targets[serialize([$refusal->agentType, $refusal->agentIndex])] = true;
        }
        $this->entries[] = $decision;
    }

    /**
     * @param PeerRtClaimEntry $claim Rejected claim in this or another picture
     * @param string $collectionKey Collection of the claim under review
     * @return ?RtClaimRefusalLocalDecision Judgment at the exact losing address
     */
    public function localDecisionFor(PeerRtClaimEntry $claim, string $collectionKey): ?RtClaimRefusalLocalDecision
    {
        $position = $this->positions[self::decisionAddress($claim->agentType, $claim->agentIndex, $claim->agentId, $collectionKey)] ?? null;
        return $position === null ? null : $this->entries[$position];
    }

    /**
     * @param int $position Position in this local judgment
     * @return RtClaimRefusalLocalDecision Entry with its comparison evidence
     */
    public function localAt(int $position): RtClaimRefusalLocalDecision
    {
        return $this->entries[$position];
    }

    /** @return list<RtClaimRefusal> Complete decisions safe to retain outside the list's lifetime */
    public function entries(): array
    {
        if (!$this->local) {
            return $this->entries;
        }
        $entries = [];
        foreach ($this->walk() as $refusal) {
            $entries[] = $refusal;
        }
        return $entries;
    }

    /** @return Generator<int, RtClaimRefusal> Local iteration without exposing the backing list */
    public function walk(): Generator
    {
        foreach ($this->entries as $position => $entry) {
            yield $position => $entry instanceof RtClaimRefusalLocalDecision ? $entry->refusal : $entry;
        }
    }

    /**
     * @param int $position Position recorded during preparation
     * @return RtClaimRefusal Decision in that position
     */
    public function at(int $position): RtClaimRefusal
    {
        $entry = $this->entries[$position];
        return $entry instanceof RtClaimRefusalLocalDecision ? $entry->refusal : $entry;
    }

    /**
     * @param string $agentType Agent type of the operation
     * @param ?string $agentIndex Address of the instance, or null for a singleton
     * @return bool Whether a decision concerns this agent
     */
    public function concerns(string $agentType, ?string $agentIndex): bool
    {
        return isset($this->targets[serialize([$agentType, $agentIndex])]);
    }

    /**
     * @param RtClaimRefusal $refusal Decision pinned by the earlier local fold
     * @return bool Whether this picture supplies that exact decision
     */
    public function contains(RtClaimRefusal $refusal): bool
    {
        $address = self::decisionAddress($refusal->agentType, $refusal->agentIndex, $refusal->agentId, $refusal->collectionKey);
        return isset($this->positions[$address]) && $this->at($this->positions[$address]) === $refusal;
    }

    /**
     * @param self $previous Last published decision list
     * @return bool Whether the complete decisions and their order are unchanged
     */
    public function matches(self $previous): bool
    {
        return RtClaimRefusal::sameList($this->entries(), $previous->entries());
    }

    /** @return bool Whether this picture withdraws all decisions */
    public function isEmpty(): bool
    {
        return $this->entries === [];
    }

    /** @return Generator<int, void> Release comparison evidence in decision and row portions */
    public function releaseResolvedPredecessors(): Generator
    {
        foreach ($this->entries as $entry) {
            yield;
            yield from $entry->releaseResolvedPredecessor();
        }
    }

    /**
     * @param self $list Local picture detached from its delivery
     * @return Generator<int, void> One index entry, decision entry or row key released per step
     */
    public static function release(self $list): Generator
    {
        $entries = $list->entries;
        $targets = $list->targets;
        $positions = $list->positions;
        $owner = WeakReference::create($list);
        unset($list);
        if ($owner->get() !== null) {
            // The registry or a later publication still reads the same picture.
            return;
        }
        while ($targets !== []) {
            array_pop($targets);
            yield;
        }
        while ($positions !== []) {
            array_pop($positions);
            yield;
        }
        while ($entries !== []) {
            $entry = array_pop($entries);
            $keys = $entry instanceof RtClaimRefusalLocalDecision
                ? RtClaimRefusalLocalDecision::release($entry)
                : RtClaimRefusal::releaseStateIds($entry);
            unset($entry);
            yield;
            yield from $keys;
        }
    }

    /**
     * @param string $agentType Type of the losing agent
     * @param ?string $agentIndex Losing instance or null for a singleton
     * @param string $agentId Losing agent's id on this node
     * @param string $collectionKey Collection over which the claim lost
     * @return string Exact losing address and collection
     */
    private static function decisionAddress(string $agentType, ?string $agentIndex, string $agentId, string $collectionKey): string
    {
        return serialize([$agentType, $agentIndex, $agentId, $collectionKey]);
    }
}
