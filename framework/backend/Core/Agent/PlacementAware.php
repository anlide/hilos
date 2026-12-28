<?php

declare(strict_types=1);

namespace Hilos\Core\Agent;

use Hilos\Core\Analytics\VisitRestore;
use Hilos\Cluster\Placement\PlacementId;

/** A worker agent that needs its original start order in onStart(). */
interface PlacementAware
{
    /**
     * Store the metadata on the new instance. Leave writes to onStart() because
     * a binding failure rolls back the claims without calling onStop().
     *
     * @param ?PlacementId $placementId Order issued by the placing leader, null when the frame omits it
     * @param ?int $startSequence Positive number local to the sending master, null on an unnumbered start
     * @param ?string $masterStart Launch label for visits
     * @param ?VisitRestore $visitRestore Pending restore round
     */
    public function bindPlacement(
        ?PlacementId $placementId, ?int $startSequence, ?string $masterStart = null, ?VisitRestore $visitRestore = null,
    ): void;
}
