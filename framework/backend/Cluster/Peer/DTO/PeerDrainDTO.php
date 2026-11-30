<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Socket\DeliveryClass;

/** End marker for application frames already queued on a replaced peer link. */
final class PeerDrainDTO extends PeerDTO
{
    /** @var string Wire message type */
    public const string MESSAGE_TYPE = 'peer_drain';

    /** @return string Message type */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    /**
     * This frame stays below the session until HIL-2357 removes it from the peer protocol.
     *
     * @return PeerFrameDelivery Delivery of the drain frame
     */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(DeliveryClass::Unguaranteed, PeerLane::Control, afterWrites: false, orderGroups: []);
    }

    /** @return array<string, mixed> Frame payload */
    public function toArray(): array
    {
        return [self::TYPE => self::MESSAGE_TYPE];
    }

    /**
     * @param array<string, mixed> $data Frame payload
     * @return static Restored frame
     */
    public static function fromArray(array $data): static
    {
        return new static();
    }
}
