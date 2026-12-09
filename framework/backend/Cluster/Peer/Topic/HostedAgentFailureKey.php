<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\BaseDTO;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Core\Exception\InvalidFormatException;

/** The address and exact placement that a host reports as failed. */
final class HostedAgentFailureKey extends BaseDTO
{
    /**
     * @param string $agentType Type of the failed agent
     * @param ?string $agentIndex Index of the failed agent, or null for a singleton
     * @param PlacementId $placementId Exact failed order
     */
    public function __construct(
        public readonly string $agentType,
        public readonly ?string $agentIndex,
        public readonly PlacementId $placementId,
    ) {
    }

    /**
     * @param array<string, mixed> Wire fields identifying a failed order
     * @return static Restored failure identity
     * @throws PeerTransportException When the address or placement id is missing or malformed
     */
    public static function fromArray(array $data): static
    {
        try {
            $agentType = trim(self::requireString($data, PeerPlacedAgentEntry::FIELD_AGENT_TYPE));
            $agentIndex = self::requireNullableString($data, PeerPlacedAgentEntry::FIELD_AGENT_INDEX);
            $placementId = self::requireArray($data, PeerPlacedAgentEntry::FIELD_PLACEMENT_ID);
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
        if ($agentType === '') {
            throw new PeerTransportException('Hosted agent failure requires an agent type');
        }

        return new static($agentType, PeerPlacedAgentEntry::readAgentIndex($agentIndex), PlacementId::fromWire($placementId));
    }

    /** @return array<string, mixed> Complete coordinates of the failed order */
    public function toArray(): array
    {
        return [
            PeerPlacedAgentEntry::FIELD_AGENT_TYPE => $this->agentType,
            PeerPlacedAgentEntry::FIELD_AGENT_INDEX => $this->agentIndex,
            PeerPlacedAgentEntry::FIELD_PLACEMENT_ID => $this->placementId->toArray(),
        ];
    }

    /** @return string Order group for frames addressed to the agent */
    public function agentKey(): string
    {
        return PeerLink::orderAgentId($this->agentType, $this->agentIndex);
    }

    /** @return string Local index that can distinguish multiple failed orders for one agent */
    public function orderKey(): string
    {
        return serialize($this->toArray());
    }
}
