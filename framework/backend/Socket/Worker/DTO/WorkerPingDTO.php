<?php

declare(strict_types=1);

namespace Hilos\Socket\Worker\DTO;

use Hilos\Constants\WorkerConstants;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\Worker\WorkerDTO;

/** Asks a quiet worker for a sign of life. */
final class WorkerPingDTO extends WorkerDTO
{
    public const string MESSAGE_TYPE = WorkerConstants::MESSAGE_WORKER_PING;

    public static function delivery(): DeliveryClass
    {
        return DeliveryClass::Unguaranteed;
    }

    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    public function toArray(): array
    {
        return [self::TYPE => self::MESSAGE_TYPE];
    }

    public static function fromArray(array $data): static
    {
        return new static();
    }
}
