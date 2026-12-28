<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Throwable;

/** Completed destination walk, with the refusal details already prepared when requested. */
final readonly class DrainPlacementChoice
{
    /**
     * @param ?DrainPlacementFit $fit Winner, absent when no destination fits
     * @param ?PlacementRefusalSnapshot $failure Ordinary fallback diagnosis when the walk found no fit
     * @param ?DrainPlacementFit $returnFit Paid source candidate for the existing return gate after no fit
     * @param ?Throwable $fault Failure to evaluate the placement profile or registry
     */
    public function __construct(
        public ?DrainPlacementFit $fit,
        public ?PlacementRefusalSnapshot $failure = null,
        public ?DrainPlacementFit $returnFit = null,
        public ?Throwable $fault = null,
    ) {
    }
}
