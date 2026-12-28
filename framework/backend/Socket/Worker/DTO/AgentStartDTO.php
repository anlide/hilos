<?php

declare(strict_types=1);

namespace Hilos\Socket\Worker\DTO;

use Hilos\Constants\HilosAgentType;
use Hilos\Core\Analytics\VisitClaimData;
use Hilos\Core\Analytics\VisitRestore;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Constants\AgentConstants;
use Hilos\Constants\WorkerConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\Worker\WorkerDTO;

/**
 * AgentStartDTO - DTO for agent start signal.
 *
 * Used when daemon sends agent_start signal to worker.
 *
 * The frame also carries the node's live sockets (HIL-664), because starting an agent is the
 * moment its runtime connection rows can be trusted again: the master names who is still on
 * the wire, and the worker strikes out the rows of everyone who is not.
 */
class AgentStartDTO extends WorkerDTO
{
    // Message type
    public const string MESSAGE_TYPE = WorkerConstants::MESSAGE_AGENT_START;

    /**
     * Creates agent start DTO.
     *
     * @param string $agentId Agent unique ID to start
     * @param list<string> $liveAcceptKeys Accept keys of the node's live sockets, empty when it holds none
     * @param ?PlacementId $placementId Managed order, absent for a local start without placement
     * @param ?int $startSequence Positive dispatch number within the sending master, absent on older frames
     * @param ?string $masterStart Launch on the visits host
     * @param ?VisitRestore $visitRestore Restore round awaiting Backup
     * @throws InvalidFormatException When dispatch or restore coordinates are inconsistent
     */
    public function __construct(
        public readonly string $agentId,
        public readonly array $liveAcceptKeys = [],
        public readonly ?PlacementId $placementId = null,
        public readonly ?int $startSequence = null,
        public readonly ?string $masterStart = null,
        public readonly ?VisitRestore $visitRestore = null,
    ) {
        if ($startSequence !== null && $startSequence <= 0) {
            throw new InvalidFormatException('Agent start sequence must be positive');
        }
        if ((($masterStart !== null || $visitRestore !== null) && $agentId !== HilosAgentType::HILOS_ANALYTICS_VISITS)
            || ($masterStart !== null && !VisitClaimData::validMasterStart($masterStart))
            || ($visitRestore !== null && ($visitRestore->freezeId === null) !== ($placementId === null))) {
            throw new InvalidFormatException('Invalid visit start coordinates');
        }
    }

    /**
     * @return DeliveryClass Agent start order
     */
    public static function delivery(): DeliveryClass
    {
        return DeliveryClass::Request;
    }

    /**
     * Get message type.
     *
     * @return string Message type
     */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    /**
     * Converts DTO to array for transport.
     *
     * @return array<string, mixed> DTO data as array
     */
    public function toArray(): array
    {
        $frame = [
            self::TYPE => $this->getType(),
            AgentConstants::FIELD_AGENT_ID => $this->agentId,
            AgentConstants::FIELD_LIVE_ACCEPT_KEYS => $this->liveAcceptKeys,
        ];
        if ($this->placementId !== null) {
            $frame[AgentConstants::FIELD_PLACEMENT_ID] = $this->placementId->toArray();
        }
        if ($this->startSequence !== null) {
            $frame[AgentConstants::FIELD_START_SEQUENCE] = $this->startSequence;
        }
        if ($this->masterStart !== null) {
            $frame[AgentConstants::FIELD_MASTER_START] = $this->masterStart;
        }
        if ($this->visitRestore !== null) {
            $frame[AgentConstants::FIELD_VISIT_RESTORE] = $this->visitRestore->toArray();
        }

        return $frame;
    }

    /**
     * Older frames may omit the roster, which defaults to an empty list.
     * The placement and dispatch number are independently optional and must be valid when present.
     *
     * @param array<string, mixed> $data Worker start frame
     * @return static Restored start order
     * @throws InvalidFormatException When the agent id, roster, placement or dispatch number is malformed
     */
    public static function fromArray(array $data): static
    {
        $liveAcceptKeys = [];
        foreach (self::optionalArray($data, AgentConstants::FIELD_LIVE_ACCEPT_KEYS) ?? [] as $acceptKey) {
            if (is_string($acceptKey) && $acceptKey !== '') {
                $liveAcceptKeys[] = $acceptKey;
            }
        }

        try {
            $placementId = array_key_exists(AgentConstants::FIELD_PLACEMENT_ID, $data)
                ? PlacementId::fromWire($data[AgentConstants::FIELD_PLACEMENT_ID])
                : null;
        } catch (PeerTransportException $failure) {
            throw new InvalidFormatException($failure->getMessage(), previous: $failure);
        }

        return new static(
            agentId: self::requireString($data, AgentConstants::FIELD_AGENT_ID),
            liveAcceptKeys: $liveAcceptKeys,
            placementId: $placementId,
            startSequence: array_key_exists(AgentConstants::FIELD_START_SEQUENCE, $data)
                ? self::requireInt($data, AgentConstants::FIELD_START_SEQUENCE)
                : null,
            masterStart: array_key_exists(AgentConstants::FIELD_MASTER_START, $data)
                ? self::requireString($data, AgentConstants::FIELD_MASTER_START) : null,
            visitRestore: array_key_exists(AgentConstants::FIELD_VISIT_RESTORE, $data)
                ? VisitRestore::fromArray(self::requireArray($data, AgentConstants::FIELD_VISIT_RESTORE)) : null,
        );
    }
}
