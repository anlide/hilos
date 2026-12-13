<?php

declare(strict_types=1);

namespace Hilos\Socket\WebSocket\Delivery;

use Closure;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Core\Daemon\ActionPageDelivery;

/** One exact return and its live authority at the socket master. */
final readonly class PageOpeningRecoveryBasis
{
    /**
     * @param string $deliveryId Exact request settled by this return
     * @param ?string $nodeId Original selected node, absent for a local worker
     * @param ?PeerNodeSession $session Logical session owning an addressed return, absent for a local recovery fact
     * @param ?int $sourceId Original indexed address for the freeze boundary, if still pending on arrival
     * @param Closure(): ?array<string, mixed> $currentParams Full accepted address while the return is live
     * @param ?ActionPageDelivery $action Exact action decision when the return also proves placement recovery
     */
    public function __construct(
        public string $deliveryId,
        public ?string $nodeId,
        public ?PeerNodeSession $session,
        public ?int $sourceId,
        public Closure $currentParams,
        public ?ActionPageDelivery $action,
    ) {
    }
}
