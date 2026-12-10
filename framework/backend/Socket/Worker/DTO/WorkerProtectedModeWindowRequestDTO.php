<?php

declare(strict_types=1);

namespace Hilos\Socket\Worker\DTO;

use Hilos\Core\Exception\InvalidFormatException;
use Hilos\ProtectedMode\DTO\ProtectedModePassSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeProgressSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeRefreezeSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeVerifySignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeWindowSignalData;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\Worker\WorkerDTO;

/** IPC envelope for a contribution from the agent that initiated the freeze. */
abstract class WorkerProtectedModeWindowRequestDTO extends WorkerDTO
{
    public const string FIELD_PAYLOAD = 'payload';
    public const string REQUEST_ID = 'requestId';
    public const string DEADLINE_AT_MS = 'deadlineAtMs';

    /**
     * @param int $requestId Number on this IPC
     * @param int $deadlineAtMs Original deadline in UTC epoch milliseconds
     * @throws InvalidFormatException When the correlation fields are inconsistent
     */
    protected function __construct(
        public readonly int $requestId,
        public readonly int $deadlineAtMs,
    ) {
        if ($requestId <= 0) {
            throw new InvalidFormatException('A protected-mode window request needs a positive id and a deadline');
        }
    }

    /** @return DeliveryClass Request from the initiator's worker to its master */
    final public static function delivery(): DeliveryClass
    {
        return DeliveryClass::Request;
    }

    /**
     * @param ProtectedModeWindowSignalData $data Contribution captured by the worker before queueing
     * @param int $requestId Number on this IPC
     * @return self Request with the original placement deadline
     * @throws InvalidFormatException When the signal or correlation is invalid
     */
    public static function forSignal(ProtectedModeWindowSignalData $data, int $requestId): self
    {
        $deadline = $data->deadlineAtMs;
        return match (true) {
            $data instanceof ProtectedModeVerifySignalData => new WorkerProtectedModeVerifyDTO($data, $requestId, $deadline),
            $data instanceof ProtectedModeProgressSignalData => new WorkerProtectedModeProgressDTO($data, $requestId, $deadline),
            $data instanceof ProtectedModePassSignalData => new WorkerProtectedModePassDTO($data, $requestId, $deadline),
            $data instanceof ProtectedModeRefreezeSignalData => new WorkerProtectedModeRefreezeDTO($data, $requestId, $deadline),
            default => throw new InvalidFormatException('Unknown protected-mode window signal'),
        };
    }

    /** @return ProtectedModeWindowSignalData The captured window contribution */
    abstract public function payload(): ProtectedModeWindowSignalData;

    /** @return array<string, mixed> Correlation envelope and contribution */
    final public function toArray(): array
    {
        return [
            self::TYPE => $this->getType(),
            self::REQUEST_ID => $this->requestId,
            self::DEADLINE_AT_MS => $this->deadlineAtMs,
            self::FIELD_PAYLOAD => $this->payload()->toArray(),
        ];
    }
}
