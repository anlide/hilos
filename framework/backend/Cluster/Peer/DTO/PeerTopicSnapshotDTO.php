<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\Topic\MembershipPicture;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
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
     * @param MembershipPicture $picture Current picture of the topic owner
     * @throws PeerTransportException When the version is below the first snapshot
     */
    public function __construct(
        public readonly PeerTopicName $topic,
        public readonly int $version,
        public readonly MembershipPicture $picture,
    ) {
        if ($version < self::FIRST_VERSION) {
            throw new PeerTransportException('A peer topic snapshot requires a version of at least one');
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
        return new PeerFrameDelivery(DeliveryClass::State, PeerLane::Control, afterWrites: false, orderGroups: $this->topic->orderGroups());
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
            return new static($topic, self::requireInt($data, self::FIELD_VERSION), match ($topic) {
                PeerTopicName::Membership => MembershipPicture::fromArray(self::requireArray($data, self::FIELD_PICTURE)),
            });
        } catch (InvalidFormatException | ValueError $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
    }
}
