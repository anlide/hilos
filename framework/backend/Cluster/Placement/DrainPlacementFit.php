<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

/** A target evaluated with these node facts and reservations. */
final readonly class DrainPlacementFit
{
    /**
     * @param string $nodeId Eligible destination
     * @param ?list<string> $tags Advertised capabilities at evaluation, absent for an offline return host
     * @param int $reservationRevision Target's live reservation revision at evaluation
     * @param ?PlacementCandidate $returnCandidate Source to judge under the narrow return gate
     */
    public function __construct(
        public string $nodeId,
        public ?array $tags,
        public int $reservationRevision,
        public ?PlacementCandidate $returnCandidate = null,
    ) {
    }
}
