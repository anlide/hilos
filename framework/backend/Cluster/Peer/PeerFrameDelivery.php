<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Socket\DeliveryClass;

/**
 * A peer frame's delivery declaration from docs/agents/architecture/transport.md.
 *
 * The peer link uses the class and lane to choose numbered control frames. Separate lane
 * scheduling belongs to HIL-2382 and the after-write mark and order groups to HIL-2383.
 */
final readonly class PeerFrameDelivery
{
    /** Default lifetime of a request in milliseconds. */
    public const int DEFAULT_REQUEST_DEADLINE_MS = 30_000;

    /**
     * @param DeliveryClass $deliveryClass Delivery promised by the frame type
     * @param PeerLane $lane Lane carrying the frame
     * @param bool $afterWrites Whether the receiver must settle preceding RT writes before handling the frame
     * @param list<PeerOrderGroup> $orderGroups Groups whose earlier frames this frame must follow
     * @param ?int $requestDeadlineMs Request lifetime override in milliseconds, or null to use the default for requests
     */
    public function __construct(
        public DeliveryClass $deliveryClass,
        public PeerLane $lane,
        public bool $afterWrites,
        public array $orderGroups,
        public ?int $requestDeadlineMs = null,
    ) {
    }

    /**
     * @throws PeerTransportException When a data frame is selected as a request reply
     */
    public function requireControlReply(): void
    {
        if ($this->lane !== PeerLane::Control) {
            throw new PeerTransportException('A peer request reply must use the control lane');
        }
    }

    /** @return bool Whether a session assigns positions to frames with this delivery declaration */
    public function isNumbered(): bool
    {
        return $this->lane === PeerLane::Control && $this->deliveryClass !== DeliveryClass::Unguaranteed;
    }
}
