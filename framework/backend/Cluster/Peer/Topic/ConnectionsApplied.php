<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\BaseDTO;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Core\Exception\InvalidFormatException;
use ValueError;

/** An applied order, identified by its publisher and number in that publisher's process. */
final class ConnectionsApplied extends BaseDTO
{
    public const string FIELD_ORIGIN_NODE_ID = 'originNodeId';
    public const string FIELD_ORIGIN_START = 'originStart';
    public const string FIELD_ID = ConnectionsOrder::FIELD_ID;
    public const string FIELD_GROUP_RESULT = 'groupResult';

    /**
     * @param string $originNodeId Node that issued the order
     * @param string $originStart Process start of the issuing node
     * @param int $id Positive order number in the issuing process
     * @param ?ConnectionOrderResult $groupResult Terminal outcome of a group order with a typed result
     * @throws PeerTransportException When the coordinates or outcome are invalid
     */
    public function __construct(
        public readonly string $originNodeId,
        public readonly string $originStart,
        public readonly int $id,
        public readonly ?ConnectionOrderResult $groupResult = null,
    ) {
        if ($originNodeId === '' || $originStart === '' || $id <= 0) {
            throw new PeerTransportException('A connections applied record requires a complete origin address and a positive id');
        }
        if ($groupResult?->isGroupResult() === false) {
            throw new PeerTransportException('A group receipt requires a terminal group outcome');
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
        ] + ($this->groupResult === null ? [] : [self::FIELD_GROUP_RESULT => $this->groupResult->value]);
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
                groupResult: array_key_exists(self::FIELD_GROUP_RESULT, $data)
                    ? ConnectionOrderResult::from(self::requireString($data, self::FIELD_GROUP_RESULT)) : null,
            );
        } catch (InvalidFormatException | ValueError $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
        if (array_diff_key($data, $applied->toArray()) !== []) {
            throw new PeerTransportException('Unexpected fields for a connections applied record');
        }

        return $applied;
    }

    /**
     * @param iterable<self> $records Applied receipts from one picture or change
     * @param array<string, self> $known Receipts already accepted in that picture
     * @return array<string, self> One immutable result per publisher and order number
     * @throws PeerTransportException When the same receipt changes result
     */
    public static function index(iterable $records, array $known = []): array
    {
        foreach ($records as $record) {
            $key = $record->key();
            $previous = $known[$key] ?? null;
            if ($previous !== null && $previous->groupResult !== $record->groupResult) {
                throw new PeerTransportException("Connections applied record {$record->id} changed result");
            }
            $known[$key] ??= $record;
        }
        return $known;
    }
}
