<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerOrderGroup;
use Hilos\Cluster\Placement\NodeDrainStopCondition;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;

/**
 * Placement frame a leader sends to ask a node to stop a placed agent.
 *
 * The mirror of {@see PeerPlaceAgentDTO}: the recipient runs its local stop path and
 * returns a {@see PeerAgentStatusDTO} in the request outcome's nested reply. A move or
 * rebalance is a stop followed by a place; the rebalance policy itself is HIL-182 / HIL-183.
 * A planned stop is the one the host may refuse as busy, while the agent's worker has a long
 * operation declared; every other stop is carried out whatever the worker does.
 * A drain source Stop also requires the moving record that authorized it.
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

    /** @var string Payload key: the moving record confirmed by a drain source */
    public const string FIELD_DRAIN = 'drain';

    /**
     * @param string $agentType Agent type to stop
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param int $authorityTerm Term when the command was issued
     * @param string $stopId Correlation of this logical stop
     * @param ?PlacementId $placementId Assignment to stop, absent for an ordinary agent
     * @param bool $planned Whether the host refuses the stop while the agent's worker is busy
     * @param ?NodeDrainStopCondition $drain Confirmed coordinates for the source Stop of a drain
     */
    public function __construct(
        public readonly string $agentType,
        public readonly ?string $agentIndex,
        public readonly int $authorityTerm,
        public readonly string $stopId,
        public readonly ?PlacementId $placementId = null,
        public readonly bool $planned = false,
        public readonly ?NodeDrainStopCondition $drain = null,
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
            + ($this->planned ? [self::FIELD_PLANNED => true] : [])
            + ($this->drain === null ? [] : [self::FIELD_DRAIN => [
                PeerNodeDrainDTO::FIELD_START => $this->drain->start,
                PeerNodeDrainDTO::FIELD_REVISION => $this->drain->revision,
                PeerNodeDrainDTO::FIELD_VERSION => $this->drain->version,
            ]]);
    }

    /**
     * Restores a stop-agent frame from its wire array.
     *
     * @param array<string, mixed> $data Frame payload
     * @return static Restored frame
     * @throws PeerTransportException When the address, authority, correlation, planned mark or drain condition is malformed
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

        $placementId = array_key_exists(self::FIELD_PLACEMENT_ID, $data) ? PlacementId::fromWire($data[self::FIELD_PLACEMENT_ID]) : null;
        $drain = null;
        if (array_key_exists(self::FIELD_DRAIN, $data)) {
            if (!$planned || $placementId === null) {
                throw new PeerTransportException('A drain Stop requires a planned stop of an exact placement');
            }
            try {
                $fields = self::requireArray($data, self::FIELD_DRAIN);
                if (count($fields) !== 3) {
                    throw new PeerTransportException('Invalid drain Stop condition fields');
                }
                $drain = new NodeDrainStopCondition(
                    self::requireString($fields, PeerNodeDrainDTO::FIELD_START),
                    self::requireInt($fields, PeerNodeDrainDTO::FIELD_REVISION),
                    self::requireInt($fields, PeerNodeDrainDTO::FIELD_VERSION),
                );
            } catch (InvalidFormatException $failure) {
                throw new PeerTransportException('Malformed drain Stop condition', previous: $failure);
            }
        }

        return new static(
            $agentType,
            PeerPlacedAgentEntry::readAgentIndex($data[self::FIELD_AGENT_INDEX] ?? null),
            self::readAuthorityTerm($data),
            self::readCorrelationId($data, self::FIELD_STOP_ID),
            $placementId,
            $planned,
            $drain,
        );
    }
}
