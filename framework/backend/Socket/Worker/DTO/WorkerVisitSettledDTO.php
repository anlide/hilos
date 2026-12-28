<?php

declare(strict_types=1);

namespace Hilos\Socket\Worker\DTO;

use Hilos\Constants\AgentConstants;
use Hilos\Constants\WorkerConstants;
use Hilos\Core\Analytics\VisitClaimData;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\Worker\WorkerDTO;

final class WorkerVisitSettledDTO extends WorkerDTO
{
    public const string MESSAGE_TYPE = WorkerConstants::MESSAGE_WORKER_VISIT_SETTLED;

    private const string INSTALLED = 'installed';

    /**
     * @param string $agentId Visits singleton
     * @param string $claimId Worker observation
     * @param bool $installed Whether the installation committed
     * @throws InvalidFormatException When the claim address is invalid
     */
    public function __construct(public readonly string $agentId, public readonly string $claimId, public readonly bool $installed)
    {
        VisitClaimData::validateAddress($agentId, $claimId);
    }

    /** @return array<string, mixed> Settlement of the issued admission */
    public function toArray(): array
    {
        return [
            self::TYPE => self::MESSAGE_TYPE,
            AgentConstants::FIELD_AGENT_ID => $this->agentId,
            VisitClaimData::CLAIM_ID => $this->claimId,
            self::INSTALLED => $this->installed,
        ];
    }

    /**
     * @param array<string, mixed> $data Worker frame
     * @return static Installation result
     * @throws InvalidFormatException When the address or result is invalid
     */
    public static function fromArray(array $data): static
    {
        return new static(
            self::requireString($data, AgentConstants::FIELD_AGENT_ID),
            self::requireString($data, VisitClaimData::CLAIM_ID),
            self::requireBool($data, self::INSTALLED),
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
