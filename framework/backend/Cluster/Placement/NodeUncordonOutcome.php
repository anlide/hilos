<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Hilos\Cluster\Admission\NodeWorkReadiness;
use Hilos\Cluster\BrowserEntranceState;

/**
 * End of one command to lift the placement block of a node ({@see NodeDrainControl::open()}).
 *
 * The mode, the readiness for placed work and the browser entrance are told apart: an open node may declare
 * no room for work, and its browser port may still be on its way back. All three are what the registry of the
 * leader holds when the command ends.
 */
final readonly class NodeUncordonOutcome
{
    /**
     * @param NodePlacementModeOutcome $placement How the change of the mode ended
     * @param ?string $drain Status of the drain record before the order: none, in_progress, partial or complete; none for
     *                       a node that was open already, null when the record was not read
     * @param ?NodeWorkReadiness $workReadiness Whether the node can take placed work, null unless the change is applied
     * @param ?BrowserEntranceState $browserEntrance State the node names for its browser entrance; null for a node without
     *                                               one, while its word is missing, and unless the change is applied
     */
    public function __construct(
        public NodePlacementModeOutcome $placement,
        public ?string $drain,
        public ?NodeWorkReadiness $workReadiness,
        public ?BrowserEntranceState $browserEntrance,
    ) {
    }
}
