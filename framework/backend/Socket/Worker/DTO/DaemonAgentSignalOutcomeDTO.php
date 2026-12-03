<?php

declare(strict_types=1);

namespace Hilos\Socket\Worker\DTO;

use Hilos\Constants\AgentConstants;
use Hilos\Constants\WorkerConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusal;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\Worker\WorkerDTO;

/** Returns a local delivery refusal to the worker that holds the sending agent. */
final class DaemonAgentSignalOutcomeDTO extends WorkerDTO
{
    private const string FIELD_SIGNAL_NAME = 'signalName';
    private const string FIELD_ADDRESSEE = 'addressee';
    private const string FIELD_OUTCOME = 'outcome';
    private const string FIELD_REASON = 'reason';
    private const string FIELD_UNTIL = 'until';

    /**
     * @param string $agentId Sending agent whose worker receives this frame
     * @param string $signalName Name of the refused signal
     * @param ?string $addressee Addressed agent, absent when there was no route
     * @param DeliveryRefusal $refusal Reason and, for busy, the end of the declaration
     * @throws InvalidFormatException When a refusal other than no_agent omits its addressee
     */
    public function __construct(
        public readonly string $agentId,
        public readonly string $signalName,
        public readonly ?string $addressee,
        public readonly DeliveryRefusal $refusal,
    ) {
        if ($addressee === null && $refusal->reason !== DeliveryRefusalReason::NoAgent) {
            throw new InvalidFormatException('An agent signal refusal requires an addressee unless there was no route');
        }
    }

    /** @return DeliveryClass Reliable refusal on the sending agent's worker connection */
    public static function delivery(): DeliveryClass
    {
        return DeliveryClass::Reliable;
    }

    /** @return string Master-to-worker message type */
    public function getType(): string
    {
        return WorkerConstants::MESSAGE_DAEMON_AGENT_SIGNAL_OUTCOME;
    }

    /** @return array<string, mixed> Refusal addressed to the sending agent */
    public function toArray(): array
    {
        $data = [
            self::TYPE => $this->getType(),
            AgentConstants::FIELD_AGENT_ID => $this->agentId,
            self::FIELD_SIGNAL_NAME => $this->signalName,
        ];
        if ($this->addressee !== null) {
            $data[self::FIELD_ADDRESSEE] = $this->addressee;
        }
        $data[self::FIELD_OUTCOME] = DeliveryOutcome::Refused->value;
        $data[self::FIELD_REASON] = $this->refusal->reason->value;
        if ($this->refusal->until !== null) {
            $data[self::FIELD_UNTIL] = $this->refusal->until;
        }
        return $data;
    }

    /**
     * @param array<string, mixed> Incoming master refusal
     * @return static Parsed refusal
     * @throws InvalidFormatException When a field is missing, mistyped or inconsistent with the refusal
     */
    public static function fromArray(array $data): static
    {
        if (self::requireString($data, self::FIELD_OUTCOME) !== DeliveryOutcome::Refused->value) {
            throw new InvalidFormatException('The master agent signal outcome must be refused');
        }
        $reason = DeliveryRefusalReason::tryFrom(self::requireString($data, self::FIELD_REASON))
            ?? throw new InvalidFormatException('Unknown master agent signal refusal reason');

        return new static(
            self::requireString($data, AgentConstants::FIELD_AGENT_ID),
            self::requireString($data, self::FIELD_SIGNAL_NAME),
            array_key_exists(self::FIELD_ADDRESSEE, $data) ? self::requireString($data, self::FIELD_ADDRESSEE) : null,
            new DeliveryRefusal($reason, array_key_exists(self::FIELD_UNTIL, $data) ? self::requireInt($data, self::FIELD_UNTIL) : null),
        );
    }
}
