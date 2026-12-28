<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

/** One insertion in a placement inventory. A removed position can still lead an open reader to its successor. */
final class PlacementAddressPosition
{
    public ?self $next = null;
    public bool $removed = false;

    /**
     * @param string $address Placement address
     * @param int $sequence Monotonic insertion position
     * @param ?string $previous Address preceding this live position
     */
    public function __construct(
        public readonly string $address,
        public readonly int $sequence,
        public ?string $previous,
    ) {
    }
}
