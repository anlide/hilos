<?php

declare(strict_types=1);

namespace Hilos\Socket\WebSocket\Delivery;

use Closure;
use Hilos\Core\Daemon\PageRerouteRefusalSource;
use Hilos\Core\Router\PageSubscription;

/** A packed frame's location in the socket write buffer before its first byte is accepted. */
final class ScopedSocketWrite
{
    /**
     * @param int $offset Logical position of the first byte, including discarded prefixes
     * @param int $length Complete framed byte length
     * @param ?string $deliveryId Page scope of this frame
     * @param bool $recovery Whether this is a recovery control
     * @param string $unscopedBytes Alternate complete frame, empty if no neighbors survive
     * @param ?PageRerouteRefusalSource $reroute Registration that must still hold before its first byte
     * @param ?Closure(): ?PageSubscription $nodeRecovery NODE registration while its original recovery scope still holds
     * @param bool $nodeUpdateRecovery Whether the guard also requires the exact lost NODE update
     * @param ?Closure(): bool $groupAuthority Original group membership checked before the transport starts the frame
     * @param ?TranslationDelivery $translation Original language decision checked before starting this frame
     */
    public function __construct(
        public readonly int $offset,
        public readonly int $length,
        public readonly ?string $deliveryId,
        public readonly bool $recovery,
        public readonly string $unscopedBytes,
        public readonly ?PageRerouteRefusalSource $reroute = null,
        public readonly ?Closure $nodeRecovery = null,
        public readonly bool $nodeUpdateRecovery = false,
        public readonly ?Closure $groupAuthority = null,
        public readonly ?TranslationDelivery $translation = null,
    ) {
    }
}
