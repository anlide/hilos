<?php

declare(strict_types=1);

namespace Hilos\Socket\Worker\DTO;

use Hilos\Constants\AgentConstants;
use Hilos\Constants\WorkerConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\ProtectedMode\ProtectedModeRequestOutcome;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusal;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\Worker\WorkerDTO;

/** Returns the protected-mode decision to the worker connection that asked for it. */
final class ProtectedModeRequestOutcomeDTO extends WorkerDTO
{
    public const string MESSAGE_TYPE = WorkerConstants::MESSAGE_PROTECTED_MODE_REQUEST_OUTCOME;

    private const string OUTCOME = 'outcome';
    private const string REASON = 'reason';
    private const string UNTIL = 'until';
    private const string FREEZE_ID = 'freezeId';

    /**
     * @param string $agentId Sending agent's address on the originating worker
     * @param int $requestId Original worker connection's request number
     * @param ProtectedModeRequestOutcome $result Terminal result
     * @throws InvalidFormatException When the address or outcome is inconsistent
     */
    public function __construct(
        public readonly string $agentId,
        public readonly int $requestId,
        public readonly ProtectedModeRequestOutcome $result,
    ) {
        if ($agentId === '' || $requestId < 1
            || ($result->outcome === DeliveryOutcome::Refused) !== ($result->refusal !== null)
            || ($result->freezeId !== null && ($result->outcome !== DeliveryOutcome::Done || $result->freezeId === ''))) {
            throw new InvalidFormatException('Invalid protected-mode IPC outcome');
        }
    }

    /** @return DeliveryClass Reliable outcome on the original connection */
    public static function delivery(): DeliveryClass
    {
        return DeliveryClass::Reliable;
    }

    /** @return string Master-to-worker message type */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    /** @return array<string, mixed> Addressed terminal outcome */
    public function toArray(): array
    {
        $data = [
            self::TYPE => self::MESSAGE_TYPE,
            AgentConstants::FIELD_AGENT_ID => $this->agentId,
            WorkerProtectedModeRequestDTO::REQUEST_ID => $this->requestId,
            self::OUTCOME => $this->result->outcome->value,
        ];
        if ($this->result->refusal !== null) {
            $data[self::REASON] = $this->result->refusal->reason->value;
            if ($this->result->refusal->until !== null) {
                $data[self::UNTIL] = $this->result->refusal->until;
            }
        }
        if ($this->result->freezeId !== null) {
            $data[self::FREEZE_ID] = $this->result->freezeId;
        }
        return $data;
    }

    /**
     * @param array<string, mixed> $data Incoming master frame
     * @return static Parsed outcome
     * @throws InvalidFormatException When a field is missing, invalid or inconsistent with the outcome
     */
    public static function fromArray(array $data): static
    {
        $outcome = DeliveryOutcome::tryFrom(self::requireString($data, self::OUTCOME))
            ?? throw new InvalidFormatException('Unknown protected-mode request outcome');
        $refusal = null;
        if ($outcome === DeliveryOutcome::Refused) {
            $reason = DeliveryRefusalReason::tryFrom(self::requireString($data, self::REASON))
                ?? throw new InvalidFormatException('Unknown protected-mode refusal reason');
            $refusal = new DeliveryRefusal($reason, array_key_exists(self::UNTIL, $data) ? self::requireInt($data, self::UNTIL) : null);
        } elseif (array_key_exists(self::REASON, $data) || array_key_exists(self::UNTIL, $data)) {
            throw new InvalidFormatException('Only a refused protected-mode request carries refusal details');
        }
        if ($outcome !== DeliveryOutcome::Done && array_key_exists(self::FREEZE_ID, $data)) {
            throw new InvalidFormatException('Only a successful protected-mode enable carries a generation');
        }
        return new static(
            self::requireString($data, AgentConstants::FIELD_AGENT_ID),
            self::requireInt($data, WorkerProtectedModeRequestDTO::REQUEST_ID),
            new ProtectedModeRequestOutcome($outcome, $refusal, self::optionalString($data, self::FREEZE_ID)),
        );
    }
}
