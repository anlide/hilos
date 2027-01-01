<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Consensus\VoterSetRecord;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;
use InvalidArgumentException;

/**
 * Request of a leader to save the voter record it wrote in its own term.
 *
 * The answer is a {@see PeerVoterRecordStatusDTO} in the request outcome's nested reply. The frame
 * waits for no write and no order group: an election must not stand behind the traffic it decides.
 */
final class PeerVoterRecordDTO extends PeerDTO
{
    public const string MESSAGE_TYPE = 'peer_voter_record';
    public const string FIELD_RECORD = 'record';

    /**
     * @param VoterSetRecord $record Record to save; its author term is the term of the leader that asks
     */
    public function __construct(public readonly VoterSetRecord $record)
    {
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
     * @return PeerFrameDelivery Delivery of the voter record request
     */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(DeliveryClass::Request, PeerLane::Control, afterWrites: false, orderGroups: []);
    }

    /**
     * Serializes the voter record request to its wire array.
     *
     * @return array<string, mixed> Frame payload
     */
    public function toArray(): array
    {
        return [self::TYPE => self::MESSAGE_TYPE, self::FIELD_RECORD => $this->record->toArray()];
    }

    /**
     * Restores a voter record request from its wire array.
     *
     * @param array<string, mixed> $data Frame payload
     * @return static Restored frame
     * @throws PeerTransportException When the record is missing, inconsistent or was written by no leader
     */
    public static function fromArray(array $data): static
    {
        try {
            $record = VoterSetRecord::fromArray(self::requireArray($data, self::FIELD_RECORD));
        } catch (InvalidFormatException | InvalidArgumentException $exception) {
            throw new PeerTransportException('Peer voter record request is malformed: ' . $exception->getMessage(), previous: $exception);
        }
        if ($record->term === 0) {
            throw new PeerTransportException('Peer voter record request needs the term of the leader that wrote the record');
        }

        return new static($record);
    }
}
