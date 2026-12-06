<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Socket\DeliveryClass;

/** Requests a replacement snapshot, with an answer position in this session. */
final class PeerRtSnapshotRequestDTO extends PeerDTO
{
    /** @var string Wire message type for the RT-snapshot-request frame */
    public const string MESSAGE_TYPE = 'peer_rt_snapshot_request';

    /** @var string Payload key: id of the node asking for the snapshot */
    public const string FIELD_NODE_ID = 'nodeId';

    /** @var string Payload key: RT collection the snapshot is asked of */
    public const string FIELD_COLLECTION_KEY = 'collectionKey';
    public const string FIELD_REPAIR_ID = 'repairId';
    public const int FIRST_REPAIR_ID = 1;

    /**
     * @param string $nodeId Id of the node asking for the snapshot
     * @param string $collectionKey RT collection the snapshot is asked of
     * @param int $repairId Exact operation in this direction of the session
     */
    public function __construct(
        public readonly string $nodeId,
        public readonly string $collectionKey,
        public readonly int $repairId,
    ) {
    }

    /**
     * Returns the wire message type of this frame.
     *
     * @return string Message type
     */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    /**
     * @return PeerFrameDelivery Delivery of the RT snapshot request frame
     */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(DeliveryClass::State, PeerLane::Control, afterWrites: false, orderGroups: []);
    }

    /**
     * Serializes the snapshot request to its wire array.
     *
     * @return array<string, mixed> Frame payload
     */
    public function toArray(): array
    {
        return [
            self::TYPE => self::MESSAGE_TYPE,
            self::FIELD_NODE_ID => $this->nodeId,
            self::FIELD_COLLECTION_KEY => $this->collectionKey,
            self::FIELD_REPAIR_ID => $this->repairId,
        ];
    }

    /**
     * Restores a snapshot request from its wire array.
     *
     * @param array<string, mixed> $data Frame payload
     * @return static Restored snapshot request
     * @throws PeerTransportException When a required field is missing or malformed
     */
    public static function fromArray(array $data): static
    {
        $nodeId = $data[self::FIELD_NODE_ID] ?? null;
        if (!is_string($nodeId) || $nodeId === '') {
            throw new PeerTransportException('Peer RT snapshot request is missing the node id');
        }

        $collectionKey = $data[self::FIELD_COLLECTION_KEY] ?? null;
        if (!is_string($collectionKey) || $collectionKey === '') {
            throw new PeerTransportException('Peer RT snapshot request is missing the collection key');
        }

        $repairId = $data[self::FIELD_REPAIR_ID] ?? null;
        if (!is_int($repairId) || $repairId < self::FIRST_REPAIR_ID) {
            throw new PeerTransportException('Peer RT snapshot request needs a positive repair id');
        }

        return new static(
            nodeId: $nodeId,
            collectionKey: $collectionKey,
            repairId: $repairId,
        );
    }
}
