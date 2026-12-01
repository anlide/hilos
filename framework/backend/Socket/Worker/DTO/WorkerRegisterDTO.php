<?php

declare(strict_types=1);

namespace Hilos\Socket\Worker\DTO;

use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\Worker\WorkerDTO;

/**
 * WorkerRegisterDTO - DTO for worker registration message.
 *
 * Used when worker sends registration request to daemon.
 */
class WorkerRegisterDTO extends WorkerDTO
{
    // Field name constants
    public const string TYPE = 'type';
    public const string WORKER_INDEX = 'workerIndex';
    public const string MONOPOLISTIC = 'monopolistic';
    public const string LAUNCH = 'launch';

    // Message type
    public const string MESSAGE_TYPE = 'worker_register';

    /**
     * Creates worker registration DTO.
     *
     * @param int $workerIndex Worker index assigned by daemon
     * @param bool $monopolistic Whether worker is monopolistic
     * @param int $launch Positive launch number assigned by the master
     * @throws InvalidFormatException When the launch number is not positive
     */
    public function __construct(
        public readonly int $workerIndex,
        public readonly bool $monopolistic,
        public readonly int $launch,
    ) {
        if ($launch <= 0) {
            throw new InvalidFormatException('Worker launch must be positive');
        }
    }

    /**
     * @return DeliveryClass Worker registration handshake
     */
    public static function delivery(): DeliveryClass
    {
        return DeliveryClass::Unguaranteed;
    }

    /**
     * Get message type.
     *
     * @return string Message type
     */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    /**
     * Converts DTO to array for transport.
     *
     * @return array<string, mixed> DTO data as array
     */
    public function toArray(): array
    {
        return [
            self::TYPE => self::MESSAGE_TYPE,
            self::WORKER_INDEX => $this->workerIndex,
            self::MONOPOLISTIC => $this->monopolistic,
            self::LAUNCH => $this->launch,
        ];
    }

    /**
     * Creates DTO from array.
     *
     * @param array<string, mixed> $data Slot identity and the launch that was assigned to it
     * @return static DTO instance
     * @throws InvalidFormatException When the slot identity or positive launch is missing or malformed
     */
    public static function fromArray(array $data): static
    {
        return new static(
            workerIndex: self::requireInt($data, self::WORKER_INDEX),
            monopolistic: self::requireBool($data, self::MONOPOLISTIC),
            launch: self::requireInt($data, self::LAUNCH),
        );
    }
}
