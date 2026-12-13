<?php

declare(strict_types=1);

namespace Hilos\Socket\WebSocket\Delivery;

/** An admitted refusal held separately so it can pass a frozen control. */
final readonly class IndependentRefusalWrite
{
    /**
     * @param int $offset Position in the main buffer stream at which this frame normally goes
     * @param string $bytes Complete framed refusal
     */
    public function __construct(
        public int $offset,
        public string $bytes,
    ) {
    }
}
