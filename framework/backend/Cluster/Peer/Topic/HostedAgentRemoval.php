<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\BaseDTO;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Core\Exception\InvalidFormatException;

/** The exact hosted instance withdrawn by the publishing node. */
final class HostedAgentRemoval extends BaseDTO
{
    /**
     * @param string $agentType Type of the withdrawn agent
     * @param ?string $agentIndex Index of the withdrawn agent, or null for a singleton
     * @param ?PlacementId $placementId Identity of the withdrawn order, or null for an unmanaged agent
     */
    public function __construct(
        public readonly string $agentType,
        public readonly ?string $agentIndex,
        public readonly ?PlacementId $placementId,
    ) {
    }

    /**
     * @param array<string, mixed> $data Withdrawal from the hosting node
     * @return static Restored withdrawal
     * @throws PeerTransportException When the type, index or order identity is missing or malformed
     */
    public static function fromArray(array $data): static
    {
        try {
            $agentType = trim(self::requireString($data, PeerPlacedAgentEntry::FIELD_AGENT_TYPE));
            $agentIndex = self::requireNullableString($data, PeerPlacedAgentEntry::FIELD_AGENT_INDEX);
            $placementId = self::requireNullableArray($data, PeerPlacedAgentEntry::FIELD_PLACEMENT_ID);
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
        if ($agentType === '') {
            throw new PeerTransportException('Hosted agent removal requires an agent type');
        }

        return new static(
            $agentType,
            PeerPlacedAgentEntry::readAgentIndex($agentIndex),
            $placementId === null ? null : PlacementId::fromWire($placementId),
        );
    }

    /** @return array<string, mixed> Coordinates of the withdrawn instance */
    public function toArray(): array
    {
        return [
            PeerPlacedAgentEntry::FIELD_AGENT_TYPE => $this->agentType,
            PeerPlacedAgentEntry::FIELD_AGENT_INDEX => $this->agentIndex,
            PeerPlacedAgentEntry::FIELD_PLACEMENT_ID => $this->placementId?->toArray(),
        ];
    }

    /**
     * @param PeerPlacedAgentEntry $entry Current hosted entry
     * @return bool Whether the withdrawal names this exact instance
     */
    public function matches(PeerPlacedAgentEntry $entry): bool
    {
        return $this->agentType === $entry->agentType && $this->agentIndex === $entry->agentIndex
            && ($this->placementId === null ? $entry->placementId === null : $this->placementId->equals($entry->placementId));
    }
}
