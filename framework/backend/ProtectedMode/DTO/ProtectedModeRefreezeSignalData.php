<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode\DTO;

use Hilos\Core\Exception\InvalidFormatException;
use Hilos\ProtectedMode\ClusterProtectedMode;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;

/**
 * ProtectedModeRefreezeSignalData - initiator -> daemon payload for PROTECTED_MODE_REFREEZE.
 *
 * The other way out of the verification window: the operator did not like what the verifiers
 * found, so the system closes again instead of opening to everyone. It closes the way it entered,
 * through {@see ProtectedModeRuntime::PHASE_ACTIVATING}: agents are stopped once more, every pass
 * is void, and {@see ProtectedModeRuntime::PHASE_ACTIVE} is written only once the agents have
 * stopped on every node (HIL-1128) - after which another destructive operation may run. Without
 * this exit an operator who has just seen broken data would have to open the system to real users
 * in order to do anything about it.
 *
 * It carries and authorizes by the same identity as {@see ProtectedModeVerifySignalData}
 * ({@see ClusterProtectedMode::acceptWindowContribution()} for the clustered half).
 */
final class ProtectedModeRefreezeSignalData extends ProtectedModeWindowSignalData
{
    /** Payload key: the agent type asking to close the system again. */
    public const string initiatorAgentType = 'initiatorAgentType';

    /** Payload key: the agent index asking to close the system again. */
    public const string initiatorAgentIndex = 'initiatorAgentIndex';

    /**
     * @return array<string, mixed> DTO data as array
     */
    public function toArray(): array
    {
        return [
            self::initiatorAgentType => $this->initiatorAgentType,
            self::initiatorAgentIndex => $this->initiatorAgentIndex,
            self::freezeId => $this->freezeId,
        ];
    }

    /**
     * @param array<string, mixed> $data Source data
     * @return static DTO instance
     * @throws InvalidFormatException When a generation field is not a string
     */
    public static function fromArray(array $data): static
    {
        $agentIndex = $data[self::initiatorAgentIndex] ?? null;

        return new static(
            initiatorAgentType: (string)$data[self::initiatorAgentType],
            initiatorAgentIndex: $agentIndex === null ? null : (int)$agentIndex,
            freezeId: self::optionalString($data, self::freezeId),
        );
    }
}
