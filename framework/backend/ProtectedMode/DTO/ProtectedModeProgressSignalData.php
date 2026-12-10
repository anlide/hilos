<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode\DTO;

use Hilos\Core\Exception\InvalidFormatException;
use Hilos\ProtectedMode\ClusterProtectedMode;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;

/**
 * ProtectedModeProgressSignalData - initiator -> daemon payload for PROTECTED_MODE_PROGRESS.
 *
 * The initiator sends it whenever the work behind the freeze moved, so that a watchdog reading
 * {@see ProtectedModeRuntime::$progressAt} can tell an operation that is legitimately long from one
 * that hung. It is the one request of the set that asks for nothing: no phase moves, no client is
 * let in or out, and a mark that never arrives costs an alert rather than a stuck system.
 *
 * It carries the same two identity fields {@see ProtectedModeVerifySignalData} carries, for the
 * same reason: the recorded initiator agent is the whole authorization on a single node and in a
 * cluster ({@see ClusterProtectedMode::acceptWindowContribution()}). It deliberately carries no progress time:
 * the master that owns the row stamps it, so a node with a skewed clock cannot push another
 * node's silence threshold around.
 */
final class ProtectedModeProgressSignalData extends ProtectedModeWindowSignalData
{
    /** Payload key: the agent type reporting that its operation moved. */
    public const string initiatorAgentType = 'initiatorAgentType';

    /** Payload key: the agent index reporting that its operation moved. */
    public const string initiatorAgentIndex = 'initiatorAgentIndex';

    /** Payload key for the progress epoch observed within this freeze. */
    public const string progressEpoch = 'progressEpoch';

    /**
     * @param string $initiatorAgentType Agent type reporting the progress
     * @param ?int $initiatorAgentIndex Agent index, or null for a singleton agent
     * @param ?string $freezeId Observed generation, if present
     * @param ?string $progressEpoch Progress epoch of that generation, if observed
     * @param ?int $deadlineAtMs Earlier deadline of the caller, if supplied
     */
    public function __construct(
        string $initiatorAgentType,
        ?int $initiatorAgentIndex,
        ?string $freezeId = null,
        public readonly ?string $progressEpoch = null,
        ?int $deadlineAtMs = null,
    ) {
        parent::__construct($initiatorAgentType, $initiatorAgentIndex, $freezeId, $deadlineAtMs);
    }

    /**
     * @return array<string, mixed> DTO data as array
     */
    public function toArray(): array
    {
        return [
            self::initiatorAgentType => $this->initiatorAgentType,
            self::initiatorAgentIndex => $this->initiatorAgentIndex,
            self::freezeId => $this->freezeId,
            self::progressEpoch => $this->progressEpoch,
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
            progressEpoch: self::optionalString($data, self::progressEpoch),
        );
    }
}
