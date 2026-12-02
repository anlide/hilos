<?php

declare(strict_types=1);

namespace Hilos\DaemonSection\DTO;

use Hilos\BaseDTO;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;

/** A linked node's complete socket list, observed by the receiving master. */
final class IntegrationsPeerConnectionsSnapshotSignalData extends BaseDTO implements SignalDataInterface
{
    public const string nodeId = 'nodeId';
    public const string acceptKeys = 'acceptKeys';
    public const string receivedAt = 'receivedAt';

    /**
     * @param string $nodeId Node holding the sockets
     * @param list<string> $acceptKeys All sockets reported by that node
     * @param float $receivedAt Local microtime at ingress, before queuing worker delivery
     */
    public function __construct(
        public readonly string $nodeId,
        public readonly array $acceptKeys,
        public readonly float $receivedAt,
    ) {
    }

    /** @return array<string, mixed> Local worker signal data with the receipt moment in epoch milliseconds */
    public function toArray(): array
    {
        return [
            self::nodeId => $this->nodeId,
            self::acceptKeys => $this->acceptKeys,
            self::receivedAt => $this->receivedAt * TimeConstants::MS_PER_SECOND,
        ];
    }

    /**
     * @param array<string, mixed> $data Local worker signal data with the receipt moment in epoch milliseconds
     * @return static Complete socket snapshot
     * @throws InvalidFormatException When a required field is missing or malformed
     */
    public static function fromArray(array $data): static
    {
        $acceptKeys = self::optionalStringList($data, self::acceptKeys);
        if ($acceptKeys === null) {
            throw new InvalidFormatException('Integrations socket snapshot is missing its accept keys');
        }

        return new static(
            self::requireString($data, self::nodeId),
            $acceptKeys,
            self::requireFloat($data, self::receivedAt) / TimeConstants::MS_PER_SECOND,
        );
    }
}
