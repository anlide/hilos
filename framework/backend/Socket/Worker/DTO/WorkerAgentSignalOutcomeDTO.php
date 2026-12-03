<?php

declare(strict_types=1);

namespace Hilos\Socket\Worker\DTO;

use Hilos\Constants\WorkerConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\Worker\WorkerDTO;

/** Worker report for a signal addressed to a local agent. */
final class WorkerAgentSignalOutcomeDTO extends WorkerDTO
{
    public const string MESSAGE_TYPE = WorkerConstants::MESSAGE_WORKER_AGENT_SIGNAL_OUTCOME;

    private const string FIELD_OUTCOME = 'outcome';
    private const string FIELD_REASON = 'reason';

    /**
     * @param int $deliveryId Identifier assigned by the master to the original delivery
     * @param DeliveryOutcome $outcome Outcome observed by the worker
     * @param ?DeliveryRefusalReason $reason Cause of a refusal
     * @throws InvalidFormatException When the identifier or the outcome and reason combination is invalid
     */
    public function __construct(
        public readonly int $deliveryId,
        public readonly DeliveryOutcome $outcome,
        public readonly ?DeliveryRefusalReason $reason = null,
    ) {
        if ($deliveryId <= 0) {
            throw new InvalidFormatException('Agent signal outcome requires a positive deliveryId');
        }
        $valid = match ($outcome) {
            DeliveryOutcome::Done, DeliveryOutcome::Expired => $reason === null,
            DeliveryOutcome::Refused => in_array($reason, [
                DeliveryRefusalReason::HandlerFailed,
                DeliveryRefusalReason::AgentStopped,
                DeliveryRefusalReason::PageConnectionClosed,
            ], true),
            default => false,
        };
        if (!$valid) {
            throw new InvalidFormatException('Agent signal outcome and refusal reason are inconsistent');
        }
    }

    /** @return DeliveryClass Reliable final report on the worker connection */
    public static function delivery(): DeliveryClass
    {
        return DeliveryClass::Reliable;
    }

    /** @return string Worker-to-master message type */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    /** @return array<string, mixed> Outcome frame correlated with the original delivery */
    public function toArray(): array
    {
        $data = [
            self::TYPE => self::MESSAGE_TYPE,
            WorkerConstants::FIELD_DELIVERY_ID => $this->deliveryId,
            self::FIELD_OUTCOME => $this->outcome->value,
        ];
        if ($this->reason !== null) {
            $data[self::FIELD_REASON] = $this->reason->value;
        }
        return $data;
    }

    /**
     * @param array<string, mixed> $data Incoming worker report
     * @return static Parsed outcome
     * @throws InvalidFormatException When a field is missing, mistyped or inconsistent with the outcome
     */
    public static function fromArray(array $data): static
    {
        $deliveryId = self::requireInt($data, WorkerConstants::FIELD_DELIVERY_ID);
        $outcome = DeliveryOutcome::tryFrom(self::requireString($data, self::FIELD_OUTCOME))
            ?? throw new InvalidFormatException('Unknown worker agent signal outcome');
        $reason = null;
        if (array_key_exists(self::FIELD_REASON, $data)) {
            $reason = DeliveryRefusalReason::tryFrom(self::requireString($data, self::FIELD_REASON))
                ?? throw new InvalidFormatException('Unknown worker agent signal refusal reason');
        }
        return new static($deliveryId, $outcome, $reason);
    }
}
