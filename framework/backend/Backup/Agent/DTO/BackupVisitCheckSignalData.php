<?php

declare(strict_types=1);

namespace Hilos\Backup\Agent\DTO;

use Hilos\BaseDTO;
use Hilos\Constants\HilosAgentType;
use Hilos\Core\Analytics\VisitClaimData;
use Hilos\Core\Analytics\VisitRestore;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;

/** A visit writer asks the initiator about the freeze carried by its start. */
final class BackupVisitCheckSignalData extends BaseDTO implements SignalDataInterface
{
    /**
     * @param string $claimId One observation of the visit head
     * @param VisitRestore $restore Round carried by the dispatch
     * @throws InvalidFormatException When the claim id is malformed
     */
    public function __construct(public readonly string $claimId, public readonly VisitRestore $restore)
    {
        VisitClaimData::validateAddress(HilosAgentType::HILOS_ANALYTICS_VISITS, $claimId);
    }

    /** @return array<string, ?string> Claim and both freeze coordinates */
    public function toArray(): array
    {
        return [VisitClaimData::CLAIM_ID => $this->claimId, ...$this->restore->toArray()];
    }

    /**
     * @param array<string, mixed> Addressed check
     * @return static Request for the original round
     * @throws InvalidFormatException When a coordinate is missing or malformed
     */
    public static function fromArray(array $data): static
    {
        return new static(self::requireString($data, VisitClaimData::CLAIM_ID), VisitRestore::fromArray($data));
    }
}
