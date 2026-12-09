<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;
use ValueError;

/** Asks the topic owner for a new snapshot on the current session. */
final class PeerTopicResyncDTO extends PeerDTO
{
    public const string MESSAGE_TYPE = 'peer_topic_resync';
    public const string FIELD_TOPIC = PeerTopicSnapshotDTO::FIELD_TOPIC;

    /**
     * @param PeerTopicName $topic Placement topic whose picture is needed
     * @throws PeerTransportException When the topic does not support resync
     */
    public function __construct(public readonly PeerTopicName $topic)
    {
        if (!$topic->supportsResync()) {
            throw new PeerTransportException("Peer topic {$topic->value} does not support resync");
        }
    }

    /**
     * @param array<string, mixed> $data Resync frame from a topic subscriber
     * @return static Restored resync frame
     * @throws PeerTransportException When the topic is absent, invalid or does not support resync
     */
    public static function fromArray(array $data): static
    {
        try {
            return new static(PeerTopicName::from(self::requireString($data, self::FIELD_TOPIC)));
        } catch (InvalidFormatException | ValueError $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
    }

    /** @return PeerFrameDelivery Numbered reliable control delivery on the current session */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(DeliveryClass::Reliable, PeerLane::Control, afterWrites: false, orderGroups: []);
    }

    /** @return string Resync frame type */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    /** @return array<string, mixed> Resync frame with the requested topic */
    public function toArray(): array
    {
        return [self::TYPE => self::MESSAGE_TYPE, self::FIELD_TOPIC => $this->topic->value];
    }
}
