<?php

declare(strict_types=1);

namespace Hilos\Socket\WebSocket\Delivery;

use Closure;
use Hilos\Core\Daemon\ActionPageDelivery;

/** The local relay's opening and identity authority through the browser write. */
final readonly class RelayedPageRecovery
{
    /**
     * @param string $deliveryId Exact request returned by the relay
     * @param string $nodeId Original selected node of that request
     * @param ?int $sourceId Address that must pass any newer departure boundary
     * @param Closure(): ?array<string, mixed> $currentParams Original authority for this opening, identity and registration
     * @param ?ActionPageDelivery $action Exact returned attempt when the relay proves a missed action admission
     */
    public function __construct(
        public string $deliveryId,
        public string $nodeId,
        public ?int $sourceId,
        public Closure $currentParams,
        public ?ActionPageDelivery $action,
    ) {
    }
}
