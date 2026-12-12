<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;

/** The recipient's current work declaration for one open peer signal request. */
final class PeerRequestWorkingDTO extends PeerDTO
{
    public const string MESSAGE_TYPE = 'peer_request_working';
    public const string FIELD_REQUEST_ID = PeerRequestWire::FIELD_REQUEST_ID;
    public const string FIELD_UNTIL = 'until';

    /**
     * @param int $requestId Request number assigned by the previous node
     * @param int $until End of the work declaration in UTC epoch milliseconds
     * @throws PeerTransportException When either field is outside its wire range
     */
    public function __construct(public readonly int $requestId, public readonly int $until)
    {
        if ($requestId < 1 || $until < 1) {
            throw new PeerTransportException('Peer request working requires positive requestId and until');
        }
    }

    /** @return PeerFrameDelivery Reliable control independent of the RT prefix */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(DeliveryClass::Reliable, PeerLane::Control, afterWrites: false, orderGroups: []);
    }

    /**
     * @param array<string, mixed> $data Decoded working frame
     * @return static Restored work declaration
     * @throws PeerTransportException When a required field is missing or invalid
     */
    public static function fromArray(array $data): static
    {
        try {
            return new static(self::requireInt($data, self::FIELD_REQUEST_ID), self::requireInt($data, self::FIELD_UNTIL));
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
    }

    /** @return string Message type */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    /** @return array<string, int|string> Declaration with its request number */
    public function toArray(): array
    {
        return [
            self::TYPE => self::MESSAGE_TYPE,
            self::FIELD_REQUEST_ID => $this->requestId,
            self::FIELD_UNTIL => $this->until,
        ];
    }
}
