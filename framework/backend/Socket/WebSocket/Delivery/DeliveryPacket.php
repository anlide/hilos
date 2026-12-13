<?php

declare(strict_types=1);

namespace Hilos\Socket\WebSocket\Delivery;

use Hilos\Core\Daemon\PageRerouteRefusalSource;

/** One complete WebSocket text message, with the neighbors that survive a scope change. */
final readonly class DeliveryPacket
{
    /**
     * @param string $text Packed JSON to send while its scope is current
     * @param ?string $deliveryId Socket token protecting this packet, if scoped
     * @param ?string $unscopedText Alternate JSON containing just the unscoped neighbors
     * @param bool $recovery Whether the token authorizes an already accepted recovery control
     * @param ?PageRerouteRefusalSource $reroute Registration to check before writing a reroute refusal
     * @param bool $subscriptionIndependentRefusal Whether an accepted peer refusal can pass a frozen page control
     */
    public function __construct(
        public string $text,
        public ?string $deliveryId = null,
        public ?string $unscopedText = null,
        public bool $recovery = false,
        public ?PageRerouteRefusalSource $reroute = null,
        public bool $subscriptionIndependentRefusal = false,
    ) {
    }
}
