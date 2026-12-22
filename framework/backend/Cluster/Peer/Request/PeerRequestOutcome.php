<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Request;

use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;

/** Result delivered to the subsystem that opened a peer request. */
final readonly class PeerRequestOutcome
{
    /**
     * @param DeliveryOutcome $outcome Recipient decision or local transport outcome
     * @param ?DeliveryRefusalReason $reason Recipient's reason for refusing
     * @param ?PeerDTO $reply Typed answer returned by a successful handler
     * @param ?int $until End of a busy declaration in UTC epoch milliseconds
     * @param ?string $afterAgent Agent id whose earlier hosted facts leave for the requester first; the recipient's own order, never on the wire
     */
    public function __construct(
        public DeliveryOutcome $outcome,
        public ?DeliveryRefusalReason $reason = null,
        public ?PeerDTO $reply = null,
        public ?int $until = null,
        public ?string $afterAgent = null,
    ) {
    }
}
