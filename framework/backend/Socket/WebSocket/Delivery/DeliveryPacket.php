<?php

declare(strict_types=1);

namespace Hilos\Socket\WebSocket\Delivery;

use Closure;
use Hilos\Core\Daemon\PageRerouteRefusalSource;
use Hilos\Core\Router\PageSubscription;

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
     * @param ?Closure(): ?PageSubscription $nodeRecovery NODE registration while its original recovery scope still holds
     * @param bool $nodeUpdateRecovery Whether the guard also requires the exact lost NODE update
     * @param ?Closure(): bool $groupAuthority Original group membership to check at the first byte
     * @param ?TranslationDelivery $translation Original language decision checked before starting this frame
     */
    public function __construct(
        public string $text,
        public ?string $deliveryId = null,
        public ?string $unscopedText = null,
        public bool $recovery = false,
        public ?PageRerouteRefusalSource $reroute = null,
        public bool $subscriptionIndependentRefusal = false,
        public ?Closure $nodeRecovery = null,
        public bool $nodeUpdateRecovery = false,
        public ?Closure $groupAuthority = null,
        public ?TranslationDelivery $translation = null,
    ) {
    }
}
