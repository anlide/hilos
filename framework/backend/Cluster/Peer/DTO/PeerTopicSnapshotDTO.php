<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\Topic\PeerTopicPicture;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;
use ValueError;

/** Current picture of the topic owner at the stated version. */
final class PeerTopicSnapshotDTO extends PeerDTO
{
    public const string MESSAGE_TYPE = 'peer_topic_snapshot';
    public const string FIELD_TOPIC = 'topic';
    public const string FIELD_VERSION = 'version';
    public const string FIELD_PICTURE = 'picture';
    public const int FIRST_VERSION = 1;

    /**
     * @param PeerTopicName $topic Topic the owner publishes
     * @param int $version Version described by the picture
     * @param PeerTopicPicture $picture Current picture of the topic owner
     * @throws PeerTransportException When the version is below the first snapshot or the picture belongs to another topic
     */
    public function __construct(
        public readonly PeerTopicName $topic,
        public readonly int $version,
        public readonly PeerTopicPicture $picture,
    ) {
        if ($version < self::FIRST_VERSION) {
            throw new PeerTransportException('A peer topic snapshot requires a version of at least one');
        }
        $expected = $topic->pictureClass();
        if (!$picture instanceof $expected) {
            throw new PeerTransportException("Peer topic {$topic->value} requires a {$expected} picture");
        }
    }

    /** @return string Message type */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    /** @return PeerFrameDelivery Numbered state delivery common to all topics */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(DeliveryClass::State, PeerLane::Control, afterWrites: false, orderGroups: []);
    }

    /** @return PeerFrameDelivery State delivery with this topic's ordering */
    public function frameDelivery(): PeerFrameDelivery
    {
        return $this->topic->frameDelivery();
    }

    /** @return array<string, mixed> The versioned picture on the wire */
    public function toArray(): array
    {
        return [
            self::TYPE => self::MESSAGE_TYPE,
            self::FIELD_TOPIC => $this->topic->value,
            self::FIELD_VERSION => $this->version,
            self::FIELD_PICTURE => $this->picture->toArray(),
        ];
    }

    /**
     * @param array<string, mixed> $data Decoded topic snapshot
     * @return static Restored snapshot
     * @throws PeerTransportException When the topic, version or picture is invalid
     */
    public static function fromArray(array $data): static
    {
        try {
            $topic = PeerTopicName::from(self::requireString($data, self::FIELD_TOPIC));
            $version = self::requireInt($data, self::FIELD_VERSION);
            $pictureClass = $topic->pictureClass();
            return new static($topic, $version, $pictureClass::fromArray(self::requireArray($data, self::FIELD_PICTURE)));
        } catch (InvalidFormatException | ValueError $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
    }
}
