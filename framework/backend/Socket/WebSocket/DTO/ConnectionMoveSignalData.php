<?php

declare(strict_types=1);

namespace Hilos\Socket\WebSocket\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;

/**
 * ConnectionMoveSignalData - a master's request that a tab reconnect through the shared entrance.
 *
 * The frame names no destination: the entrance picks the master, and the tab comes back to the
 * same address. It carries the limit on the tab's wait for the replies its socket is still owed.
 * The tab counts that wait after a random delay of its own, which spreads the reconnects.
 */
final class ConnectionMoveSignalData extends BaseDTO implements SignalDataInterface
{
    public const string waitMs = 'waitMs';

    /**
     * @param int $waitMs Longest wait for outstanding replies before the tab reconnects anyway, in milliseconds
     */
    public function __construct(
        public readonly int $waitMs,
    ) {
    }

    /**
     * @return array<string, int> DTO payload for transport
     */
    public function toArray(): array
    {
        return [
            self::waitMs => $this->waitMs,
        ];
    }

    /**
     * @param array<string, mixed> $data Source data
     * @return static DTO instance
     * @throws InvalidFormatException When the payload carries no integer wait
     */
    public static function fromArray(array $data): static
    {
        return new static(
            waitMs: self::requireInt($data, self::waitMs),
        );
    }
}
