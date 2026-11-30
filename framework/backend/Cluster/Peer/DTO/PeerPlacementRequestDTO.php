<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerOrderGroup;
use Hilos\Socket\DeliveryClass;

/**
 * Placement frame a node sends the leader to ask that an agent be placed somewhere.
 *
 * The inverse direction of {@see PeerPlaceAgentDTO}: that one is the leader telling a node to
 * run an agent, this one is a node telling the leader that an agent is wanted at all. It exists
 * because an instance agent is started by being addressed (HIL-628), and the frame that
 * addresses it can land on any node — while only the leader owns the placement view and may
 * decide where it runs.
 *
 * Carries the agent and ask coordinates, with no node id: naming a target would be this sender picking the host,
 * which is the leader's placement policy to decide. The reply is a {@see PeerPlacementVerdictDTO}
 * on this ask — placed, or not, with the record's state — because a second failure of the same
 * agent does not change the published view, and a waiter would never learn of it from a view
 * update alone (HIL-1041). The frame that provoked the request waits in that node's master
 * until the view names a node running the agent, or until the verdict answers it.
 */
final class PeerPlacementRequestDTO extends PeerDTO
{
    /** @var string Wire message type for the placement-request frame */
    public const string MESSAGE_TYPE = 'peer_placement_request';

    /** @var string Payload key: agent type */
    public const string FIELD_AGENT_TYPE = 'agentType';

    /** @var string Payload key: agent index */
    public const string FIELD_AGENT_INDEX = 'agentIndex';

    public const string FIELD_AUTHORITY_TERM = PeerPlacementQueryDTO::FIELD_AUTHORITY_TERM;

    public const string FIELD_REQUEST_ID = 'requestId';

    /**
     * @param string $agentType Agent type that wants placing
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param int $authorityTerm Term when the command was issued
     * @param string $requestId Incarnation of this node's ask
     */
    public function __construct(
        public readonly string $agentType,
        public readonly ?string $agentIndex,
        public readonly int $authorityTerm,
        public readonly string $requestId,
    ) {
    }

    /**
     * Returns the wire message type of this frame.
     *
     * @return string Message type
     */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    /**
     * @return PeerFrameDelivery Delivery of the placement request frame
     */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(
            DeliveryClass::Request,
            PeerLane::Control,
            afterWrites: false,
            orderGroups: [PeerOrderGroup::Agent],
        );
    }

    /**
     * Serializes the placement-request frame to its wire array.
     *
     * @return array<string, mixed> Frame payload
     */
    public function toArray(): array
    {
        return [
            self::TYPE => self::MESSAGE_TYPE,
            self::FIELD_AGENT_TYPE => $this->agentType,
            self::FIELD_AGENT_INDEX => $this->agentIndex,
            self::FIELD_AUTHORITY_TERM => $this->authorityTerm,
            self::FIELD_REQUEST_ID => $this->requestId,
        ];
    }

    /**
     * Restores a placement-request frame from its wire array.
     *
     * @param array<string, mixed> $data Frame payload
     * @return static Restored frame
     * @throws PeerTransportException When the agent address, authority or correlation is malformed
     */
    public static function fromArray(array $data): static
    {
        $agentTypeValue = $data[self::FIELD_AGENT_TYPE] ?? null;
        $agentType = is_string($agentTypeValue) ? trim($agentTypeValue) : null;
        if ($agentType === null || $agentType === '') {
            throw new PeerTransportException('Peer placement-request frame is missing the agent type');
        }

        return new static(
            $agentType,
            PeerPlacedAgentEntry::readAgentIndex($data[self::FIELD_AGENT_INDEX] ?? null),
            self::readAuthorityTerm($data),
            self::readCorrelationId($data, self::FIELD_REQUEST_ID),
        );
    }
}
