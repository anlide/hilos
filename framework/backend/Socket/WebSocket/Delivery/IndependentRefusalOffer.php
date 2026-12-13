<?php

declare(strict_types=1);

namespace Hilos\Socket\WebSocket\Delivery;

/** A normal-order writer prefix that includes separately stored refusal frames. */
final readonly class IndependentRefusalOffer
{
    /**
     * @param string $bytes Prefix offered to the transport
     * @param int $mainLength Bytes in the prefix that came from the main buffer
     * @param int $refusalCount Refusal frames in the prefix
     */
    public function __construct(
        public string $bytes,
        public int $mainLength,
        public int $refusalCount,
    ) {
    }
}
