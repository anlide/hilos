<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\Topic\ConnectionsChange;
use Hilos\Cluster\Peer\Topic\FreezePayload;
use Hilos\Cluster\Peer\Topic\PeerTopicChange;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\Topic\PlacementTopicPayload;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\InvalidJsonException;
use Hilos\Core\Exception\NonArrayPayloadException;
use Hilos\Socket\DeliveryClass;
use ValueError;

/** One change to the owner's picture at the stated version. */
final class PeerTopicChangeDTO extends PeerDTO
{
    public const string MESSAGE_TYPE = 'peer_topic_change';
    public const string FIELD_TOPIC = PeerTopicSnapshotDTO::FIELD_TOPIC;
    public const string FIELD_VERSION = PeerTopicSnapshotDTO::FIELD_VERSION;
    public const string FIELD_CHANGE = 'change';

    /**
     * @param PeerTopicName $topic Topic the owner publishes
     * @param int $version Version after applying this change
     * @param PeerTopicChange $change One change to the owner's picture
     * @throws PeerTransportException When the version or change is unsupported by this topic's wire format
     */
    public function __construct(
        public readonly PeerTopicName $topic,
        public readonly int $version,
        public readonly PeerTopicChange $change,
    ) {
        if ($version <= PeerTopicSnapshotDTO::FIRST_VERSION) {
            throw new PeerTransportException('A peer topic change requires a version of at least two');
        }
        $expected = $topic->changeClass();
        if (!$change instanceof $expected) {
            throw new PeerTransportException("Peer topic {$topic->value} requires a {$expected} change");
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
        return $this->topic->frameDelivery($this->change);
    }

    /** @return array<string, mixed> The versioned change on the wire */
    public function toArray(): array
    {
        return [
            self::TYPE => self::MESSAGE_TYPE,
            self::FIELD_TOPIC => $this->topic->value,
            self::FIELD_VERSION => $this->version,
            self::FIELD_CHANGE => $this->change->toArray(),
        ];
    }

    /**
     * @param string $json JSON carrying a topic change
     * @return static Restored change
     * @throws InvalidJsonException When the payload is not valid JSON
     * @throws NonArrayPayloadException When the payload is not a JSON container
     * @throws PeerTransportException When the topic, version or change is invalid
     */
    public static function fromJson(string $json): static
    {
        return static::fromArray(static::decodePayload($json), $json);
    }

    /**
     * @param array<string, mixed> $data Decoded topic change
     * @param ?string $json Original JSON, when read from the wire
     * @return static Restored change
     * @throws PeerTransportException When the topic, version or change is invalid
     */
    public static function fromArray(array $data, ?string $json = null): static
    {
        try {
            $topic = PeerTopicName::from(self::requireString($data, self::FIELD_TOPIC));
            if ($json !== null) {
                $data = FreezePayload::restoreEnvelope($data, $json, self::FIELD_CHANGE);
                PlacementTopicPayload::requireEnvelopeShape($topic, $json, self::FIELD_CHANGE);
                if ($topic === PeerTopicName::BrowserConnections) {
                    ConnectionsChange::requireEnvelopeShape($json, self::FIELD_CHANGE);
                }
            }
            $version = self::requireInt($data, self::FIELD_VERSION);
            $changeClass = $topic->changeClass();
            return new static($topic, $version, $changeClass::fromArray(self::requireArray($data, self::FIELD_CHANGE)));
        } catch (InvalidFormatException | ValueError $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
    }
}
