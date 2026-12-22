<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerOrderGroup;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Socket\DeliveryClass;

/**
 * Placement frame a leader sends to ask a node to stop a placed agent.
 *
 * The mirror of {@see PeerPlaceAgentDTO}: the recipient runs its local stop path and
 * returns a {@see PeerAgentStatusDTO} in the request outcome's nested reply. A move or
 * rebalance is a stop followed by a place; the rebalance policy itself is HIL-182 / HIL-183.
 * A planned stop is the one the host may refuse as busy, while the agent's worker has a long
 * operation declared; every other stop is carried out whatever the worker does.
 */
final class PeerStopAgentDTO extends PeerDTO
{
    /** @var string Wire message type for the stop-agent frame */
    public const string MESSAGE_TYPE = 'peer_stop_agent';

    /** @var string Payload key: agent type */
    public const string FIELD_AGENT_TYPE = 'agentType';

    /** @var string Payload key: agent index */
    public const string FIELD_AGENT_INDEX = 'agentIndex';

    public const string FIELD_AUTHORITY_TERM = PeerDTO::FIELD_AUTHORITY_TERM;

    public const string FIELD_STOP_ID = 'stopId';

    public const string FIELD_PLACEMENT_ID = PlacementRecord::FIELD_PLACEMENT_ID;

    /** @var string Payload key: the mark of a planned stop, present only on one */
    public const string FIELD_PLANNED = 'planned';

    /**
     * @param string $agentType Agent type to stop
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param int $authorityTerm Term when the command was issued
     * @param string $stopId Correlation of this logical stop
     * @param ?PlacementId $placementId Assignment to stop, absent for an ordinary agent
     * @param bool $planned Whether the host refuses the stop while the agent's worker is busy
     */
    public function __construct(
        public readonly string $agentType,
        public readonly ?string $agentIndex,
        public readonly int $authorityTerm,
        public readonly string $stopId,
        public readonly ?PlacementId $placementId = null,
        public readonly bool $planned = false,
    ) {
    }

    /** @return PeerAgentStatusDTO Stopped status carrying the exact command's coordinates */
    public function stoppedStatus(): PeerAgentStatusDTO
    {
        return PeerAgentStatusDTO::stopped($this->agentType, $this->agentIndex, $this->placementId, $this->authorityTerm, $this->stopId);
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
     * @return PeerFrameDelivery Delivery of the stop agent frame
     */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(
            DeliveryClass::Request,
            PeerLane::Control,
            afterWrites: true,
            orderGroups: [PeerOrderGroup::Agent, PeerOrderGroup::Placement],
        );
    }

    /**
     * Serializes the stop-agent frame to its wire array.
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
            self::FIELD_STOP_ID => $this->stopId,
        ] + ($this->placementId === null ? [] : [self::FIELD_PLACEMENT_ID => $this->placementId->toArray()])
            + ($this->planned ? [self::FIELD_PLANNED => true] : []);
    }

    /**
     * Restores a stop-agent frame from its wire array.
     *
     * @param array<string, mixed> $data Frame payload
     * @return static Restored frame
     * @throws PeerTransportException When the agent address, authority, correlation or planned mark is malformed
     */
    public static function fromArray(array $data): static
    {
        $agentTypeValue = $data[self::FIELD_AGENT_TYPE] ?? null;
        $agentType = is_string($agentTypeValue) ? trim($agentTypeValue) : null;
        if ($agentType === null || $agentType === '') {
            throw new PeerTransportException('Peer stop-agent frame is missing the agent type');
        }
        $planned = false;
        if (array_key_exists(self::FIELD_PLANNED, $data)) {
            $planned = $data[self::FIELD_PLANNED];
            if (!is_bool($planned)) {
                throw new PeerTransportException('Peer stop-agent frame carries an invalid planned mark');
            }
        }

        return new static(
            $agentType,
            PeerPlacedAgentEntry::readAgentIndex($data[self::FIELD_AGENT_INDEX] ?? null),
            self::readAuthorityTerm($data),
            self::readCorrelationId($data, self::FIELD_STOP_ID),
            array_key_exists(self::FIELD_PLACEMENT_ID, $data) ? PlacementId::fromWire($data[self::FIELD_PLACEMENT_ID]) : null,
            $planned,
        );
    }
}
