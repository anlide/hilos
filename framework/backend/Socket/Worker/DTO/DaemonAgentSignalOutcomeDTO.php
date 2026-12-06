<?php

declare(strict_types=1);

namespace Hilos\Socket\Worker\DTO;

use Hilos\Constants\AgentConstants;
use Hilos\Constants\WorkerConstants;
use Hilos\Core\Agent\SentSignalOutcome;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusal;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\Worker\WorkerDTO;

/** Returns a local delivery outcome on the sending worker connection. */
final class DaemonAgentSignalOutcomeDTO extends WorkerDTO
{
    private const string FIELD_SIGNAL_NAME = 'signalName';
    private const string FIELD_ADDRESSEE = 'addressee';
    private const string FIELD_OUTCOME = 'outcome';
    private const string FIELD_REASON = 'reason';
    private const string FIELD_UNTIL = 'until';

    /** Terminal fact passed to the sending instance. */
    public readonly SentSignalOutcome $sentSignal;

    /**
     * @param string $agentId Sending agent whose worker receives this frame
     * @param string $signalName Name of the original signal
     * @param ?string $addressee Addressed agent, absent when routing found none or delivery ended before resolution
     * @param int $sendId Original worker-local send number
     * @param DeliveryOutcome $outcome Terminal delivery outcome
     * @param ?DeliveryRefusal $refusal Reason and, for busy, the end of the declaration
     * @throws InvalidFormatException When the number, address or refusal is inconsistent
     */
    public function __construct(
        public readonly string $agentId,
        public readonly string $signalName,
        public readonly ?string $addressee,
        public readonly int $sendId,
        public readonly DeliveryOutcome $outcome,
        public readonly ?DeliveryRefusal $refusal = null,
    ) {
        $this->sentSignal = new SentSignalOutcome($sendId, $signalName, $addressee, $outcome, $refusal);
        if ($addressee === '' || ($addressee === null && $outcome !== DeliveryOutcome::NotDelivered
            && $refusal?->reason !== DeliveryRefusalReason::NoAgent)) {
            throw new InvalidFormatException('An agent signal outcome requires an addressee unless routing failed or found no agent');
        }
    }

    /** @return DeliveryClass Reliable outcome on the sending agent's worker connection */
    public static function delivery(): DeliveryClass
    {
        return DeliveryClass::Reliable;
    }

    /** @return string Master-to-worker message type */
    public function getType(): string
    {
        return WorkerConstants::MESSAGE_DAEMON_AGENT_SIGNAL_OUTCOME;
    }

    /** @return array<string, mixed> Outcome addressed to the sending agent */
    public function toArray(): array
    {
        $data = [
            self::TYPE => $this->getType(),
            AgentConstants::FIELD_AGENT_ID => $this->agentId,
            WorkerAgentMessageDTO::SEND_ID => $this->sendId,
            self::FIELD_SIGNAL_NAME => $this->signalName,
        ];
        if ($this->addressee !== null) {
            $data[self::FIELD_ADDRESSEE] = $this->addressee;
        }
        $data[self::FIELD_OUTCOME] = $this->outcome->value;
        if ($this->refusal !== null) {
            $data[self::FIELD_REASON] = $this->refusal->reason->value;
        }
        if ($this->refusal?->until !== null) {
            $data[self::FIELD_UNTIL] = $this->refusal->until;
        }
        return $data;
    }

    /** @return string Terminal fact for the sender's log or the master if the IPC is gone */
    public function describe(): string
    {
        return $this->sentSignal->describe();
    }

    /**
     * @param array<string, mixed> $data Incoming master outcome
     * @return static Parsed outcome
     * @throws InvalidFormatException When a field is missing, mistyped or inconsistent with the outcome
     */
    public static function fromArray(array $data): static
    {
        $outcome = DeliveryOutcome::tryFrom(self::requireString($data, self::FIELD_OUTCOME))
            ?? throw new InvalidFormatException('Unknown master agent signal outcome');
        $refusal = null;
        if ($outcome === DeliveryOutcome::Refused) {
            $reason = DeliveryRefusalReason::tryFrom(self::requireString($data, self::FIELD_REASON))
                ?? throw new InvalidFormatException('Unknown master agent signal refusal reason');
            $refusal = new DeliveryRefusal($reason, array_key_exists(self::FIELD_UNTIL, $data) ? self::requireInt($data, self::FIELD_UNTIL) : null);
        } elseif (array_key_exists(self::FIELD_REASON, $data) || array_key_exists(self::FIELD_UNTIL, $data)) {
            throw new InvalidFormatException('Only a refused agent signal carries refusal details');
        }
        return new static(
            self::requireString($data, AgentConstants::FIELD_AGENT_ID),
            self::requireString($data, self::FIELD_SIGNAL_NAME),
            array_key_exists(self::FIELD_ADDRESSEE, $data) ? self::requireString($data, self::FIELD_ADDRESSEE) : null,
            self::requireInt($data, WorkerAgentMessageDTO::SEND_ID),
            $outcome,
            $refusal,
        );
    }
}
