<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

use Hilos\Socket\DeliveryClass;

/**
 * A peer frame's delivery declaration from docs/agents/architecture/transport.md.
 *
 * The transport does not read this declaration yet. HIL-2353 and HIL-2354 use the class,
 * HIL-2382 the lane, and HIL-2383 the after-write mark and order groups.
 */
final readonly class PeerFrameDelivery
{
    /**
     * @param DeliveryClass $deliveryClass Delivery promised by the frame type
     * @param PeerLane $lane Lane carrying the frame
     * @param bool $afterWrites Whether the receiver must settle preceding RT writes before handling the frame
     * @param list<PeerOrderGroup> $orderGroups Groups whose earlier frames this frame must follow
     */
    public function __construct(
        public DeliveryClass $deliveryClass,
        public PeerLane $lane,
        public bool $afterWrites,
        public array $orderGroups,
    ) {
    }
}
