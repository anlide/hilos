<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

use Hilos\Socket\DeliveryOutcome;

/** One position in the frozen suffix after the last peer receipt. */
final readonly class PeerFrameOutcome
{
    /**
     * @param int $sequence Position assigned by the ended session
     * @param string $frameType Type recorded when the frame was packed
     * @param DeliveryOutcome $outcome Delivery certainty at session end
     */
    public function __construct(public int $sequence, public string $frameType, public DeliveryOutcome $outcome)
    {
    }
}
