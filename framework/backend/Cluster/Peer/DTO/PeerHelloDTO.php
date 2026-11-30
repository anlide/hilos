<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Socket\DeliveryClass;

/**
 * Handshake frame a dialing node sends first to introduce itself to a peer.
 */
final class PeerHelloDTO extends PeerHandshakeDTO
{
    /** @var string Wire message type for the hello frame */
    public const string MESSAGE_TYPE = 'peer_hello';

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
     * @return PeerFrameDelivery Delivery of the hello frame
     */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(DeliveryClass::Unguaranteed, PeerLane::Control, afterWrites: false, orderGroups: []);
    }
}
