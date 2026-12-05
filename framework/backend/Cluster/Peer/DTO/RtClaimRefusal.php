<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Closure;
use Generator;
use Hilos\BaseDTO;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Constants\AgentConstants;
use WeakReference;

/** One RT claim the leader refused, with both agents and the deciding term. */
final class RtClaimRefusal extends BaseDTO
{
    public const string FIELD_COLLECTION_KEY = 'collectionKey';
    public const string FIELD_STATE_IDS = 'stateIds';
    public const string FIELD_HOLDER_NODE_ID = 'holderNodeId';
    public const string FIELD_HOLDER_AGENT_ID = 'holderAgentId';
    public const string FIELD_AUTHORITY_TERM = PeerPlacementQueryDTO::FIELD_AUTHORITY_TERM;

    /** @var list<string> Rows over which the claim lost, in their original order */
    public array $stateIds {
        get {
            // The public value can outlive the received decision and its transport storage.
            $ids = [];
            foreach ($this->rowKeys as $index => $key) {
                $ids[$index] = $key;
            }
            return $ids;
        }
    }

    /** @var list<string> Private row list a retired picture can give to its cursor */
    private readonly array $rowKeys;

    /**
     * @param string $collectionKey RT collection the refused claim is over
     * @param list<string> $stateIds Rows the refusal is over, empty for the whole collection
     * @param string $agentType Type of the agent whose claim is refused
     * @param ?string $agentIndex Index of that agent, or null for a singleton
     * @param string $agentId Id of that agent, as its node keys it
     * @param string $holderNodeId Node that holds the rows already
     * @param string $holderAgentId Agent of that node that holds them
     * @param int $authorityTerm Leader term in which the claim was judged
     */
    public function __construct(
        public readonly string $collectionKey,
        array $stateIds,
        public readonly string $agentType,
        public readonly ?string $agentIndex,
        public readonly string $agentId,
        public readonly string $holderNodeId,
        public readonly string $holderAgentId,
        public readonly int $authorityTerm,
    ) {
        $this->rowKeys = $stateIds;
    }

    /**
     * @param self $refusal Entry removed from a retired picture
     * @return Generator<int, void> One privately owned row key released per step
     */
    public static function releaseStateIds(self $refusal): Generator
    {
        $keys = $refusal->rowKeys;
        $entry = WeakReference::create($refusal);
        unset($refusal);
        if ($entry->get() !== null) {
            // A sink still owns the entry, including its row list.
            return;
        }
        while ($keys !== []) {
            array_pop($keys);
            yield;
        }
    }

    /** @return Generator<int, string> Ordered row keys without exposing their backing list */
    public function walkStateIds(): Generator
    {
        yield from $this->rowKeys;
    }

    /**
     * @param string $separator Separator between the names
     * @return ?string Joined row names, or null when the decision is collection-wide
     */
    public function joinStateIds(string $separator): ?string
    {
        return $this->rowKeys === [] ? null : implode($separator, $this->rowKeys);
    }

    /**
     * @param self $other Another decision
     * @return bool Whether both decisions name the same parties, scope and term
     */
    public function equals(self $other): bool
    {
        return $this->samePartiesAndTerm($other) && $this->rowKeys === $other->rowKeys;
    }

    /**
     * @param self $other Judgment at the preceding position
     * @return bool Whether exact continuity still needs a row comparison
     */
    public function canContinue(self $other): bool
    {
        return $this->samePartiesAndTerm($other) && count($this->rowKeys) === count($other->rowKeys);
    }

    /**
     * @param self $other Decision in the adjacent local picture
     * @param Closure(): bool $current Whether the authority still owns this comparison
     * @return Generator<int, void, mixed, ?bool> Exact comparison, or null on authority loss
     */
    public function compareInSteps(self $other, Closure $current): Generator
    {
        if (!$this->canContinue($other)) {
            return false;
        }
        foreach ($this->rowKeys as $index => $key) {
            if (!$current()) {
                return null;
            }
            $same = $key === $other->rowKeys[$index];
            yield;
            if (!$same) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param list<self> $current Published list of decisions
     * @param list<self> $replacement Proposed full list in publication order
     * @return bool Whether both lists describe the same decisions in order
     */
    public static function sameList(array $current, array $replacement): bool
    {
        if (count($current) !== count($replacement)) {
            return false;
        }
        foreach ($current as $index => $refusal) {
            if (!$refusal->equals($replacement[$index])) {
                return false;
            }
        }
        return true;
    }

    /** @return array<string, mixed> Refusal fields carried in a peer frame */
    public function toArray(): array
    {
        return [
            self::FIELD_COLLECTION_KEY => $this->collectionKey,
            self::FIELD_STATE_IDS => $this->stateIds,
            AgentConstants::FIELD_AGENT_TYPE => $this->agentType,
            AgentConstants::FIELD_AGENT_INDEX => $this->agentIndex,
            AgentConstants::FIELD_AGENT_ID => $this->agentId,
            self::FIELD_HOLDER_NODE_ID => $this->holderNodeId,
            self::FIELD_HOLDER_AGENT_ID => $this->holderAgentId,
            self::FIELD_AUTHORITY_TERM => $this->authorityTerm,
        ];
    }

    /**
     * @param array<string, mixed> $data Refusal fields carried in a peer frame
     * @return static Restored refusal
     * @throws PeerTransportException When the refusal names no collection, agent, holder, or valid authority
     */
    public static function fromArray(array $data): static
    {
        $collectionKey = self::readName($data, self::FIELD_COLLECTION_KEY, 'collection');
        $stateIds = [];
        $rawStateIds = $data[self::FIELD_STATE_IDS] ?? [];
        if (is_array($rawStateIds)) {
            foreach ($rawStateIds as $stateId) {
                if (is_string($stateId) && $stateId !== '') {
                    $stateIds[] = $stateId;
                }
            }
        }

        return new static(
            collectionKey: $collectionKey,
            stateIds: $stateIds,
            agentType: self::readName($data, AgentConstants::FIELD_AGENT_TYPE, 'refused agent type'),
            agentIndex: PeerPlacedAgentEntry::readAgentIndex($data[AgentConstants::FIELD_AGENT_INDEX] ?? null),
            agentId: self::readName($data, AgentConstants::FIELD_AGENT_ID, 'refused agent id'),
            holderNodeId: self::readName($data, self::FIELD_HOLDER_NODE_ID, 'holder node'),
            holderAgentId: self::readName($data, self::FIELD_HOLDER_AGENT_ID, 'holder agent'),
            authorityTerm: PeerDTO::readAuthorityTerm($data),
        );
    }

    /**
     * @param self $other Another decision
     * @return bool Whether both decisions agree outside their row scopes
     */
    private function samePartiesAndTerm(self $other): bool
    {
        return $this->collectionKey === $other->collectionKey
            && $this->agentType === $other->agentType
            && $this->agentIndex === $other->agentIndex
            && $this->agentId === $other->agentId
            && $this->holderNodeId === $other->holderNodeId
            && $this->holderAgentId === $other->holderAgentId
            && $this->authorityTerm === $other->authorityTerm;
    }

    /**
     * @param array<string, mixed> $data Refusal fields carried in a peer frame
     * @param string $field Payload key holding the name
     * @param string $what How the missing name is described in the failure message
     * @return string Name as read from the wire
     * @throws PeerTransportException When the field is absent, not a string, or blank
     */
    private static function readName(array $data, string $field, string $what): string
    {
        $value = $data[$field] ?? null;
        $name = is_string($value) ? trim($value) : null;
        if ($name === null || $name === '') {
            throw new PeerTransportException("Peer RT claim refusal is missing the {$what}");
        }

        return $name;
    }
}
