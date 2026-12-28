<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Hilos\BaseDTO;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Constants\AgentConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Core\Exception\InvalidFormatException;

/** The part of a worker claim the placing master may forward to its leader. */
final class VisitClaimData extends BaseDTO
{
    public const string CLAIM_ID = 'claimId';
    public const int DEADLINE_MS = 5000;

    private const string REQUIRE_NEW_PLACE = 'requireNewPlace';

    /**
     * @param string $agentId Visits singleton
     * @param string $masterStart Launch of the host
     * @param int $startSequence Dispatch within that launch
     * @param string $claimId Worker observation
     * @param ?PlacementId $placementId Order in cluster mode
     * @param bool $requireNewPlace Whether inherited placement is insufficient
     * @throws InvalidFormatException When the address or dispatch is invalid
     */
    public function __construct(
        public readonly string $agentId,
        public readonly string $masterStart,
        public readonly int $startSequence,
        public readonly string $claimId,
        public readonly ?PlacementId $placementId,
        public readonly bool $requireNewPlace,
    ) {
        self::validateAddress($agentId, $claimId);
        if (!self::validMasterStart($masterStart) || $startSequence < 1 || ($requireNewPlace && $placementId === null)) {
            throw new InvalidFormatException('Invalid visit dispatch');
        }
    }

    /**
     * @param string $masterStart Launch on the placing node
     * @return bool Whether the label has the peer start format
     */
    public static function validMasterStart(string $masterStart): bool
    {
        return preg_match('/\A[0-9a-f]{16}\z/', $masterStart) === 1;
    }

    /**
     * @param string $agentId Worker address
     * @param string $claimId Worker observation
     * @throws InvalidFormatException When the address or correlation id is invalid
     */
    public static function validateAddress(string $agentId, string $claimId): void
    {
        if ($agentId !== HilosAgentType::HILOS_ANALYTICS_VISITS || preg_match('/\A[0-9a-f]{32}\z/', $claimId) !== 1) {
            throw new InvalidFormatException('Invalid visit claim address');
        }
    }

    /** @return array<string, mixed> Dispatch and claim without the observed head */
    public function toArray(): array
    {
        $fields = [
            AgentConstants::FIELD_AGENT_ID => $this->agentId,
            AgentConstants::FIELD_MASTER_START => $this->masterStart,
            AgentConstants::FIELD_START_SEQUENCE => $this->startSequence,
            self::CLAIM_ID => $this->claimId,
        ];
        if ($this->placementId !== null) {
            $fields[AgentConstants::FIELD_PLACEMENT_ID] = $this->placementId->toArray();
        }
        $fields[self::REQUIRE_NEW_PLACE] = $this->requireNewPlace;
        return $fields;
    }

    /**
     * @param array<string, mixed> $data Worker or peer frame
     * @return static Claim for the visits singleton
     * @throws InvalidFormatException When the claim or placement is malformed
     */
    public static function fromArray(array $data): static
    {
        try {
            return new static(
                self::requireString($data, AgentConstants::FIELD_AGENT_ID),
                self::requireString($data, AgentConstants::FIELD_MASTER_START),
                self::requireInt($data, AgentConstants::FIELD_START_SEQUENCE),
                self::requireString($data, self::CLAIM_ID),
                array_key_exists(AgentConstants::FIELD_PLACEMENT_ID, $data) ? PlacementId::fromWire($data[AgentConstants::FIELD_PLACEMENT_ID]) : null,
                self::requireBool($data, self::REQUIRE_NEW_PLACE),
            );
        } catch (PeerTransportException $failure) {
            throw new InvalidFormatException($failure->getMessage(), previous: $failure);
        }
    }
}
