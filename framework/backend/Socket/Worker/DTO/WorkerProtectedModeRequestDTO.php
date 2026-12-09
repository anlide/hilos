<?php

declare(strict_types=1);

namespace Hilos\Socket\Worker\DTO;

use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\Worker\WorkerDTO;

/** The shared IPC address and deadline for a protected-mode enable or disable. */
abstract class WorkerProtectedModeRequestDTO extends WorkerDTO
{
    public const string REQUEST_ID = 'requestId';
    public const string DEADLINE_AT_MS = 'deadlineAtMs';

    /**
     * @param int $requestId Positive request number on the originating worker connection
     * @param int $deadlineAtMs Absolute recipient deadline in UTC milliseconds
     * @throws InvalidFormatException When either field is not positive
     */
    public function __construct(public readonly int $requestId, public readonly int $deadlineAtMs)
    {
        if ($requestId < 1 || $deadlineAtMs < 1) {
            throw new InvalidFormatException('Protected-mode IPC requires a positive request ID and deadline');
        }
    }

    /** @return DeliveryClass Request answered by the master on this connection */
    public static function delivery(): DeliveryClass
    {
        return DeliveryClass::Request;
    }
}
