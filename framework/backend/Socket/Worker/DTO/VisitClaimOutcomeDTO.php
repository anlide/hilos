<?php

declare(strict_types=1);

namespace Hilos\Socket\Worker\DTO;

use Hilos\Constants\AgentConstants;
use Hilos\Constants\WorkerConstants;
use Hilos\Core\Analytics\VisitClaimData;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\Worker\WorkerDTO;

final class VisitClaimOutcomeDTO extends WorkerDTO
{
    public const string MESSAGE_TYPE = WorkerConstants::MESSAGE_VISIT_CLAIM_OUTCOME;

    private const string OUTCOME = 'outcome';

    /**
     * @param string $agentId Visits singleton
     * @param string $claimId Worker observation
     * @param int $requestId Original request on this IPC
     * @param DeliveryOutcome $outcome Terminal outcome
     * @throws InvalidFormatException When the address or request id is invalid
     */
    public function __construct(
        public readonly string $agentId,
        public readonly string $claimId,
        public readonly int $requestId,
        public readonly DeliveryOutcome $outcome,
    ) {
        VisitClaimData::validateAddress($agentId, $claimId);
        if ($requestId < 1) {
            throw new InvalidFormatException('Invalid visit outcome request number');
        }
    }

    /** @return array<string, mixed> Outcome without the admission facts retained by the worker */
    public function toArray(): array
    {
        return [
            self::TYPE => self::MESSAGE_TYPE,
            AgentConstants::FIELD_AGENT_ID => $this->agentId,
            VisitClaimData::CLAIM_ID => $this->claimId,
            WorkerVisitClaimDTO::REQUEST_ID => $this->requestId,
            self::OUTCOME => $this->outcome->value,
        ];
    }

    /**
     * @param array<string, mixed> $data Master frame
     * @return static Outcome for one attempt
     * @throws InvalidFormatException When the address or outcome is invalid
     */
    public static function fromArray(array $data): static
    {
        return new static(
            self::requireString($data, AgentConstants::FIELD_AGENT_ID),
            self::requireString($data, VisitClaimData::CLAIM_ID),
            self::requireInt($data, WorkerVisitClaimDTO::REQUEST_ID),
            DeliveryOutcome::tryFrom(self::requireString($data, self::OUTCOME)) ?? throw new InvalidFormatException('Invalid visit outcome'),
        );
    }

    /** @return DeliveryClass Delivery on the original worker link */
    public static function delivery(): DeliveryClass
    {
        return DeliveryClass::Reliable;
    }

    /** @return string IPC type */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }
}
