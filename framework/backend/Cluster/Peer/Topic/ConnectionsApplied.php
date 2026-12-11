<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\BaseDTO;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Core\Exception\InvalidFormatException;

/** An applied order, identified by its publisher and number in that publisher's process. */
final class ConnectionsApplied extends BaseDTO
{
    public const string FIELD_ORIGIN_NODE_ID = 'originNodeId';
    public const string FIELD_ORIGIN_START = 'originStart';
    public const string FIELD_ID = ConnectionsOrder::FIELD_ID;

    /**
     * @param string $originNodeId Node that issued the order
     * @param string $originStart Process start of the issuing node
     * @param int $id Positive order number in the issuing process
     * @throws PeerTransportException When the issuing coordinates are incomplete
     */
    public function __construct(
        public readonly string $originNodeId,
        public readonly string $originStart,
        public readonly int $id,
    ) {
        if ($originNodeId === '' || $originStart === '' || $id <= 0) {
            throw new PeerTransportException('A connections applied record requires a complete origin address and a positive id');
        }
    }

    /** @return string Exact key for this publisher, start and order number */
    public function key(): string
    {
        return strlen($this->originNodeId) . ':' . $this->originNodeId . ':' . $this->originStart . ':' . $this->id;
    }

    /** @return array<string, mixed> Applied order coordinates */
    public function toArray(): array
    {
        return [
            self::FIELD_ORIGIN_NODE_ID => $this->originNodeId,
            self::FIELD_ORIGIN_START => $this->originStart,
            self::FIELD_ID => $this->id,
        ];
    }

    /**
     * @param array<string, mixed> $data Applied order coordinates
     * @return static Restored applied record
     * @throws PeerTransportException When the applied record cannot be restored
     */
    public static function fromArray(array $data): static
    {
        try {
            $applied = new static(
                self::requireString($data, self::FIELD_ORIGIN_NODE_ID),
                self::requireString($data, self::FIELD_ORIGIN_START),
                self::requireInt($data, self::FIELD_ID),
            );
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
        if (array_diff_key($data, $applied->toArray()) !== []) {
            throw new PeerTransportException('Unexpected fields for a connections applied record');
        }

        return $applied;
    }
}
