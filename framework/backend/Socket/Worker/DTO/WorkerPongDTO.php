<?php

declare(strict_types=1);

namespace Hilos\Socket\Worker\DTO;

use Hilos\Constants\WorkerConstants;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\Worker\WorkerDTO;

/** Answers the master's liveness question and clears a silent long operation at iteration end on the same connection. */
final class WorkerPongDTO extends WorkerDTO
{
    public const string MESSAGE_TYPE = WorkerConstants::MESSAGE_WORKER_PONG;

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
