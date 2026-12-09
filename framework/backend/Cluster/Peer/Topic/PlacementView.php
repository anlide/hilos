<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\BaseDTO;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Placement\PlacementSnapshot;
use Hilos\Core\Exception\InvalidFormatException;
use stdClass;

/** A leader's routing map and complete placement registry at the same revision. */
final class PlacementView extends BaseDTO
{
    public const string FIELD_LEADER_NODE_ID = PlacementSnapshot::FIELD_LEADER_NODE_ID;
    public const string FIELD_AGENTS = HostedAgentsPicture::FIELD_AGENTS;
    public const string FIELD_PLACEMENT_SNAPSHOT = 'placementSnapshot';

    /**
     * @param string $leaderNodeId Leader publishing this view
     * @param array<string|int, list<PeerPlacedAgentEntry>> $agents Hosted entries keyed by node id
     * @param PlacementSnapshot $placementSnapshot Complete registry including entries absent from the routing map
     * @throws PeerTransportException When the complete registry names another leader
     */
    public function __construct(
        public readonly string $leaderNodeId,
        public readonly array $agents,
        public readonly PlacementSnapshot $placementSnapshot,
    ) {
        if ($placementSnapshot->leaderNodeId !== $leaderNodeId) {
            throw new PeerTransportException('Peer placement view snapshot names another leader');
        }
    }

    /**
     * @param array<string, mixed> $data Leader's view from the topic body
     * @return static Restored view
     * @throws PeerTransportException When the leader, routing map or complete registry is malformed
     */
    public static function fromArray(array $data): static
    {
        try {
            $leaderNodeId = self::requireString($data, self::FIELD_LEADER_NODE_ID);
            $snapshot = PlacementSnapshot::fromArray(self::requireArray($data, self::FIELD_PLACEMENT_SNAPSHOT));
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }

        $rawAgents = $data[self::FIELD_AGENTS] ?? null;
        if (!$rawAgents instanceof stdClass && !is_array($rawAgents)) {
            throw new PeerTransportException('Peer placement view requires an agents map');
        }

        $agents = [];
        foreach ($rawAgents as $nodeId => $entries) {
            if ($nodeId === '') {
                throw new PeerTransportException('Peer placement view requires a node id for each list of agents');
            }
            $agents[$nodeId] = PlacementTopicPayload::readEntries($entries);
        }
        return new static($leaderNodeId, $agents, $snapshot);
    }

    /** @return array<string, mixed> Complete view with the agents map encoded as a JSON object */
    public function toArray(): array
    {
        $agents = [];
        foreach ($this->agents as $nodeId => $entries) {
            $agents[$nodeId] = array_map(static fn(PeerPlacedAgentEntry $entry): array => $entry->toArray(), $entries);
        }
        return [
            self::FIELD_LEADER_NODE_ID => $this->leaderNodeId,
            self::FIELD_AGENTS => (object) $agents,
            self::FIELD_PLACEMENT_SNAPSHOT => $this->placementSnapshot->toArray(),
        ];
    }
}
