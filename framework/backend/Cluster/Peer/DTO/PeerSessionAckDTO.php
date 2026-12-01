<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;

/** Standalone receipt for the contiguous prefix accepted by a peer session. */
final class PeerSessionAckDTO extends PeerDTO
{
    /** @var string Wire message type */
    public const string MESSAGE_TYPE = 'peer_session_ack';

    /** @var string Wire key for the last accepted position */
    public const string FIELD_ACK = 'ack';

    /**
     * @param int $acknowledged Last accepted position, starting at one
     * @throws PeerTransportException When the receipt acknowledges no payload
     */
    public function __construct(public readonly int $acknowledged)
    {
        if ($acknowledged < 1) {
            throw new PeerTransportException('Peer session acknowledgment requires a positive ack');
        }
    }

    /** @return string Message type */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    /** @return PeerFrameDelivery Delivery of a receipt below the session */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(DeliveryClass::Unguaranteed, PeerLane::Control, afterWrites: false, orderGroups: []);
    }

    /** @return array<string, mixed> Standalone receipt */
    public function toArray(): array
    {
        return [self::TYPE => self::MESSAGE_TYPE, self::FIELD_ACK => $this->acknowledged];
    }

    /**
     * @param array<string, mixed> $data Decoded receipt
     * @return static Restored receipt
     * @throws PeerTransportException When ack is missing or is not a positive integer
     */
    public static function fromArray(array $data): static
    {
        try {
            return new static(self::requireInt($data, self::FIELD_ACK));
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
    }
}
