<?php

declare(strict_types=1);

namespace Hilos\Socket\Worker\DTO;

use Hilos\Constants\AgentConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\Worker\WorkerDTO;

/**
 * WorkerAgentStoppedDTO - DTO for agent stopped notification.
 *
 * Used when worker notifies daemon that agent has stopped.
 */
class WorkerAgentStoppedDTO extends WorkerDTO
{
    // Message type
    public const string MESSAGE_TYPE = 'agent_stopped';

    private ?int $stopId = null;

    /**
     * Creates agent stopped notification DTO.
     *
     * @param string $agentId Agent ID that stopped
     */
    public function __construct(
        public readonly string $agentId,
    ) {
    }

    /**
     * @param string $agentId Agent ID that stopped
     * @param int $stopId Identity of the order being answered
     * @return static Report of a requested stop
     */
    public static function forOrder(string $agentId, int $stopId): static
    {
        $report = new static($agentId);
        $report->stopId = $stopId;
        return $report;
    }

    /** @return ?int Identity of the order being answered, absent for a spontaneous stop */
    public function stopId(): ?int
    {
        return $this->stopId;
    }

    /**
     * @return DeliveryClass Stop report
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
     * @return array<string, string|int> DTO data as array
     */
    public function toArray(): array
    {
        return [
            self::TYPE => self::MESSAGE_TYPE,
            AgentConstants::FIELD_AGENT_ID => $this->agentId,
            ...($this->stopId === null ? [] : [AgentStopDTO::stopId => $this->stopId]),
        ];
    }

    /**
     * Creates DTO from array.
     *
     * @param array<string, mixed> $data Source agent and optional stop order identity
     * @return static DTO instance
     * @throws InvalidFormatException When the agent id or stop identity is invalid
     */
    public static function fromArray(array $data): static
    {
        $agentId = self::requireString($data, AgentConstants::FIELD_AGENT_ID);
        $stopId = self::optionalInt($data, AgentStopDTO::stopId);
        return $stopId === null ? new static($agentId) : static::forOrder($agentId, $stopId);
    }
}
