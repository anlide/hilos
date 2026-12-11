<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\Topic\ConnectionsPicture;
use Hilos\Cluster\Peer\Topic\FreezePayload;
use Hilos\Cluster\Peer\Topic\HostedAgentsCover;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\Topic\PeerTopicPicture;
use Hilos\Cluster\Peer\Topic\PlacementTopicPayload;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\InvalidJsonException;
use Hilos\Core\Exception\NonArrayPayloadException;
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
        return $this->topic->frameDelivery($this->picture);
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
     * @param string $json JSON carrying a complete topic snapshot
     * @return static Restored snapshot
     * @throws InvalidJsonException When the payload is not valid JSON
     * @throws NonArrayPayloadException When the payload is not a JSON container
     * @throws PeerTransportException When the topic, version or picture is invalid
     */
    public static function fromJson(string $json): static
    {
        return static::fromArray(static::decodePayload($json), $json);
    }

    /**
     * @param array<string, mixed> $data Decoded topic snapshot
     * @param ?string $json Original JSON, when read from the wire
     * @param ?HostedAgentsCover $hostedCover Local index for a hosted picture that will cover pending Stop proofs
     * @param bool $deferConnectionsIndex Whether native acceptance will check the reassessment index
     * @return static Restored snapshot
     * @throws PeerTransportException When the topic, version or picture is invalid
     */
    public static function fromArray(
        array $data, ?string $json = null, ?HostedAgentsCover $hostedCover = null, bool $deferConnectionsIndex = false,
    ): static {
        try {
            $topic = PeerTopicName::from(self::requireString($data, self::FIELD_TOPIC));
            if ($json !== null) {
                $data = FreezePayload::restoreEnvelope($data, $json, self::FIELD_PICTURE);
                PlacementTopicPayload::requireEnvelopeShape($topic, $json, self::FIELD_PICTURE);
                if ($topic === PeerTopicName::BrowserConnections) {
                    ConnectionsPicture::requireEnvelopeShape($json, self::FIELD_PICTURE);
                }
            }
            $version = self::requireInt($data, self::FIELD_VERSION);
            $pictureClass = $topic->pictureClass();
            $picture = self::requireArray($data, self::FIELD_PICTURE);
            return new static($topic, $version, match ($topic) {
                PeerTopicName::HostedAgents => HostedAgentsPicture::fromArray($picture, $hostedCover),
                PeerTopicName::BrowserConnections => ConnectionsPicture::fromArray($picture, $deferConnectionsIndex),
                default => $pictureClass::fromArray($picture),
            });
        } catch (InvalidFormatException | ValueError $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
    }
}
