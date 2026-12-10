<?php

declare(strict_types=1);

namespace Hilos\Socket\Worker\DTO;

use Hilos\Constants\WorkerConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\ProtectedMode\DTO\ProtectedModePassSignalData;

/**
 * WorkerProtectedModePassDTO - worker -> daemon request to record one more verifier's pass.

 */
final class WorkerProtectedModePassDTO extends WorkerProtectedModeWindowRequestDTO
{
    public const string MESSAGE_TYPE = WorkerConstants::MESSAGE_PROTECTED_MODE_PASS;

    /**
     * @param ProtectedModePassSignalData $data Window contribution
     * @param int $requestId Number on this IPC
     * @param int $deadlineAtMs Original deadline in UTC epoch milliseconds
     * @throws InvalidFormatException When the correlation fields are inconsistent
     */
    public function __construct(
        public readonly ProtectedModePassSignalData $data,
        int $requestId,
        int $deadlineAtMs,
    ) {
        parent::__construct($requestId, $deadlineAtMs);
    }

    /** @return string Worker-to-master message type */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    /** @return ProtectedModePassSignalData The captured window contribution */
    public function payload(): ProtectedModePassSignalData
    {
        return $this->data;
    }

    /**
     * @param array<string, mixed> $data Incoming window request
     * @return static Parsed request
     * @throws InvalidFormatException When a field is missing, mistyped or inconsistent with the envelope
     */
    public static function fromArray(array $data): static
    {
        return new static(
            ProtectedModePassSignalData::fromArray(self::requireArray($data, self::FIELD_PAYLOAD)),
            self::requireInt($data, self::REQUEST_ID),
            self::requireInt($data, self::DEADLINE_AT_MS),
        );
    }
}
