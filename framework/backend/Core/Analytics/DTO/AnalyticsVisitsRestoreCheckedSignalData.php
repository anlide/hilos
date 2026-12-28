<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics\DTO;

use Hilos\BaseDTO;
use Hilos\Constants\HilosAgentType;
use Hilos\Core\Analytics\VisitClaimData;
use Hilos\Core\Analytics\VisitRestore;
use Hilos\Core\Analytics\VisitRestoreResult;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;

/** Backup's decision is scoped to the requesting observation and the complete freeze identity. */
final class AnalyticsVisitsRestoreCheckedSignalData extends BaseDTO implements SignalDataInterface
{
    private const string RESULT = 'result';

    /**
     * @param string $claimId Observation named by the request
     * @param VisitRestore $restore Round named by the request
     * @param VisitRestoreResult $result Evidence held by the initiator
     * @throws InvalidFormatException When the claim id is malformed
     */
    public function __construct(
        public readonly string $claimId,
        public readonly VisitRestore $restore,
        public readonly VisitRestoreResult $result,
    ) {
        VisitClaimData::validateAddress(HilosAgentType::HILOS_ANALYTICS_VISITS, $claimId);
    }

    /** @return array<string, ?string> Decision with the original correlation fields */
    public function toArray(): array
    {
        return [VisitClaimData::CLAIM_ID => $this->claimId, ...$this->restore->toArray(), self::RESULT => $this->result->value];
    }

    /**
     * @param array<string, mixed> Addressed answer
     * @return static Result of this check
     * @throws InvalidFormatException When a coordinate or the result is missing or malformed
     */
    public static function fromArray(array $data): static
    {
        return new static(
            self::requireString($data, VisitClaimData::CLAIM_ID),
            VisitRestore::fromArray($data),
            VisitRestoreResult::tryFrom(self::requireString($data, self::RESULT)) ?? throw new InvalidFormatException('Invalid visit restore result'),
        );
    }
}
