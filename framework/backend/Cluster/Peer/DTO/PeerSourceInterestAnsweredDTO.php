<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\Topic\SourceInterestPicture;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;

/** Disposition of one interest version or one addressed repair, ordered behind the snapshots taken for it. */
final class PeerSourceInterestAnsweredDTO extends PeerDTO
{
    public const string MESSAGE_TYPE = 'peer_source_interest_answered';
    public const string FIELD_NODE_ID = 'nodeId';
    public const string FIELD_VERSION = 'version';
    public const string FIELD_REFUSED_COLLECTIONS = 'refusedCollections';
    public const string FIELD_REFUSED = 'refused';

    /** @param ?list<string> $refusedCollections RT collections this version could not be served for */
    private function __construct(
        public readonly string $nodeId,
        public readonly ?int $version,
        public readonly ?array $refusedCollections,
        public readonly ?int $repairId,
        public readonly ?bool $refused,
    ) {
    }

    /**
     * @param string $nodeId Node sending the answer
     * @param int $version Topic version received
     * @param list<string> $refusedCollections Collections whose snapshots could not be taken
     * @return self Disposition of this picture
     */
    public static function forVersion(string $nodeId, int $version, array $refusedCollections): self
    {
        return new self($nodeId, $version, $refusedCollections, null, null);
    }

    /**
     * @param string $nodeId Node sending the answer
     * @param int $repairId Exact repair request received
     * @param bool $refused Whether the repair could not be served
     * @return self Disposition of this repair
     */
    public static function forRepair(string $nodeId, int $repairId, bool $refused): self
    {
        return new self($nodeId, null, null, $repairId, $refused);
    }

    /** @return string Wire message type */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    /** @return PeerFrameDelivery Session order behind RT snapshots */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(DeliveryClass::State, PeerLane::Control, afterWrites: true, orderGroups: []);
    }

    /** @return array<string, mixed> Exactly one answer form on the wire */
    public function toArray(): array
    {
        return [self::TYPE => self::MESSAGE_TYPE, self::FIELD_NODE_ID => $this->nodeId] + (
            $this->version !== null
                ? [self::FIELD_VERSION => $this->version, self::FIELD_REFUSED_COLLECTIONS => $this->refusedCollections]
                : [PeerRtSnapshotRequestDTO::FIELD_REPAIR_ID => $this->repairId, self::FIELD_REFUSED => $this->refused]
        );
    }

    /**
     * @param array<string, mixed> $data Answer read from the wire
     * @return static Restored answer
     * @throws PeerTransportException When the fields do not form either answer
     */
    public static function fromArray(array $data): static
    {
        try {
            $nodeId = self::requireString($data, self::FIELD_NODE_ID);
            $versionAnswer = array_key_exists(self::FIELD_VERSION, $data) || array_key_exists(self::FIELD_REFUSED_COLLECTIONS, $data);
            $repairAnswer = array_key_exists(PeerRtSnapshotRequestDTO::FIELD_REPAIR_ID, $data) || array_key_exists(self::FIELD_REFUSED, $data);
            if ($nodeId === '' || $versionAnswer === $repairAnswer) {
                throw new PeerTransportException('Peer source interest answer must identify its sender and exactly one exchange');
            }
            if ($versionAnswer) {
                $version = self::requireInt($data, self::FIELD_VERSION);
                if ($version < PeerTopicSnapshotDTO::FIRST_VERSION) {
                    throw new PeerTransportException('Peer source interest answer needs a positive version');
                }
                return new static($nodeId, $version, SourceInterestPicture::collectionList($data, self::FIELD_REFUSED_COLLECTIONS), null, null);
            }
            $repairId = self::requireInt($data, PeerRtSnapshotRequestDTO::FIELD_REPAIR_ID);
            if ($repairId < PeerRtSnapshotRequestDTO::FIRST_REPAIR_ID) {
                throw new PeerTransportException('Peer source interest answer needs a positive repair id');
            }
            return new static($nodeId, null, null, $repairId, self::requireBool($data, self::FIELD_REFUSED));
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
    }
}
