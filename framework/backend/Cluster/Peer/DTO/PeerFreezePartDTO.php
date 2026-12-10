<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerOrderGroup;
use Hilos\Cluster\Peer\Topic\FreezePartData;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;

/** One part of the current freeze publication on the addressed peer's logical session. */
final class PeerFreezePartDTO extends PeerDTO
{
    public const string MESSAGE_TYPE = 'peer_freeze_part';
    public const string SNAPSHOT = 'snapshot';
    public const string CHANGE = 'change';
    public const int MAX_PART_BYTES = FreezePartData::MAX_BYTES;

    private const string FIELD_VERSION = 'version';
    private const string FIELD_KIND = 'kind';
    private const string FIELD_PART = 'part';
    private const string FIELD_LAST = 'last';
    private const string FIELD_DATA = 'data';

    /**
     * @param int $version Number of the logical picture or replacement
     * @param string $kind Snapshot or change
     * @param int $part Zero-based position within this version
     * @param bool $last Whether this part completes the version
     * @param string $data Standard base64 for this part's bytes
     * @throws PeerTransportException When the part envelope cannot describe a freeze publication
     */
    public function __construct(
        public readonly int $version,
        public readonly string $kind,
        public readonly int $part,
        public readonly bool $last,
        public readonly string $data,
    ) {
        if ($version < PeerTopicSnapshotDTO::FIRST_VERSION || $part < 0 || !in_array($kind, [self::SNAPSHOT, self::CHANGE], true)
            || !FreezePartData::fits($data)) {
            throw new PeerTransportException('Invalid peer freeze part envelope');
        }
    }

    /** @return string Wire type of the part */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    /** @return PeerFrameDelivery Numbered state delivery ordered with protected-mode control */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(DeliveryClass::State, PeerLane::Control, afterWrites: false, orderGroups: [PeerOrderGroup::ProtectedMode]);
    }

    /** @return array<string, mixed> Part envelope */
    public function toArray(): array
    {
        return [
            self::TYPE => self::MESSAGE_TYPE,
            self::FIELD_VERSION => $this->version,
            self::FIELD_KIND => $this->kind,
            self::FIELD_PART => $this->part,
            self::FIELD_LAST => $this->last,
            self::FIELD_DATA => $this->data,
        ];
    }

    /**
     * @param array<string, mixed> $data Decoded part envelope
     * @return static Part queued for bounded payload decode
     * @throws PeerTransportException When the envelope is malformed
     */
    public static function fromArray(array $data): static
    {
        try {
            return new static(
                self::requireInt($data, self::FIELD_VERSION),
                self::requireString($data, self::FIELD_KIND),
                self::requireInt($data, self::FIELD_PART),
                self::requireBool($data, self::FIELD_LAST),
                self::requireString($data, self::FIELD_DATA),
            );
        } catch (InvalidFormatException $failure) {
            throw new PeerTransportException($failure->getMessage(), previous: $failure);
        }
    }

    /** @return int Raw byte charge of this part as inferred from its base64 size */
    public function decodedLength(): int
    {
        return FreezePartData::decodedLength($this->data);
    }

    /**
     * @return string Raw JSON bytes of this part
     * @throws PeerTransportException When the part is outside the canonical base64 or size boundary
     */
    public function bytes(): string
    {
        return FreezePartData::decode($this->data);
    }
}
