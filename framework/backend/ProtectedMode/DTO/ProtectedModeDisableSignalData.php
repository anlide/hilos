<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\ProtectedMode\ClusterProtectedMode;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;

/**
 * ProtectedModeDisableSignalData - initiator -> daemon payload for PROTECTED_MODE_DISABLE.
 *
 * The initiator sends it once its operation has finished, asking for the freeze to be lifted.
 * It names the agent that asks. Both a single node and a cluster authorize the release by the
 * type and index recorded on {@see ProtectedModeRuntime}; another agent cannot thaw the system
 * mid-restore. The cluster forwards that identity to {@see ClusterProtectedMode::onPeerDisable()},
 * so a moved initiator retains its right to release the freeze.
 */
final class ProtectedModeDisableSignalData extends BaseDTO implements SignalDataInterface
{
    /** Payload key: the agent type asking for the release. */
    public const string initiatorAgentType = 'initiatorAgentType';

    /** Payload key: the agent index asking for the release. */
    public const string initiatorAgentIndex = 'initiatorAgentIndex';
    public const string releaseMode = 'releaseMode';
    public const string expectedFreezeAttemptId = 'expectedFreezeAttemptId';
    public const string expectedFreezeId = 'expectedFreezeId';

    public const string RELEASE_OPERATOR = 'operator';
    public const string RELEASE_ATTEMPT = 'attempt';

    /**
     * @param string $initiatorAgentType Agent type asking for the release
     * @param ?int $initiatorAgentIndex Agent index, or null for a singleton agent
     * @param ?string $expectedFreezeAttemptId Attempt the requester intends to release
     * @param ?string $expectedFreezeId Cluster generation the requester observed
     * @param string $releaseMode Whether the request must name an exact attempt
     */
    public function __construct(
        public readonly string $initiatorAgentType,
        public readonly ?int $initiatorAgentIndex,
        public readonly ?string $expectedFreezeAttemptId = null,
        public readonly ?string $expectedFreezeId = null,
        public readonly string $releaseMode = self::RELEASE_OPERATOR,
    ) {
    }

    /**
     * @param bool $clustered Whether an attempt must also name the cluster generation
     * @return bool Whether the release carries the identifiers its mode requires
     */
    public function hasReleaseCondition(bool $clustered): bool
    {
        if (($this->expectedFreezeAttemptId !== null && trim($this->expectedFreezeAttemptId) === '')
            || ($this->expectedFreezeId !== null && trim($this->expectedFreezeId) === '')) {
            return false;
        }
        return match ($this->releaseMode) {
            self::RELEASE_OPERATOR => true,
            self::RELEASE_ATTEMPT => $this->expectedFreezeAttemptId !== null && (!$clustered || $this->expectedFreezeId !== null),
            default => false,
        };
    }

    /**
     * @param ?string $freezeId Generation observed before the operator's release enters the peer queue
     * @return self The same release with its generation fixed
     */
    public function withExpectedFreezeId(?string $freezeId): self
    {
        return new self($this->initiatorAgentType, $this->initiatorAgentIndex, $this->expectedFreezeAttemptId, $freezeId, $this->releaseMode);
    }

    /**
     * @return array<string, mixed> DTO data as array
     */
    public function toArray(): array
    {
        return [
            self::initiatorAgentType => $this->initiatorAgentType,
            self::initiatorAgentIndex => $this->initiatorAgentIndex,
            self::releaseMode => $this->releaseMode,
            self::expectedFreezeAttemptId => $this->expectedFreezeAttemptId,
            self::expectedFreezeId => $this->expectedFreezeId,
        ];
    }

    /**
     * @param array<string, mixed> $data Source data
     * @return static DTO instance
     * @throws InvalidFormatException When the initiator or release condition has the wrong format
     */
    public static function fromArray(array $data): static
    {
        $agentType = self::requireString($data, self::initiatorAgentType);
        if ($agentType === '') {
            throw new InvalidFormatException('Protected-mode release has an empty initiator agent type');
        }
        $mode = array_key_exists(self::releaseMode, $data) ? self::requireString($data, self::releaseMode) : self::RELEASE_OPERATOR;
        if ($mode !== self::RELEASE_OPERATOR && $mode !== self::RELEASE_ATTEMPT) {
            throw new InvalidFormatException('Unknown protected-mode release mode');
        }
        return new static(
            initiatorAgentType: $agentType,
            initiatorAgentIndex: self::optionalInt($data, self::initiatorAgentIndex),
            expectedFreezeAttemptId: self::optionalString($data, self::expectedFreezeAttemptId),
            expectedFreezeId: self::optionalString($data, self::expectedFreezeId),
            releaseMode: $mode,
        );
    }
}
