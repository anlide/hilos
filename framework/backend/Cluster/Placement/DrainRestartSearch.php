<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

/** The restart owns selection after its predecessor stopped and settled its writes. */
final class DrainRestartSearch
{
    public ?DrainPlacementSearch $search = null;

    /**
     * @param PlacementSelection $selection Continuation transferred by placement settlement
     * @param string $agentType Agent type
     * @param ?string $agentIndex Indexed instance, if any
     * @param ?string $namedTarget First destination, when its fit must be checked again after Stop
     * @param bool $returning Whether the source is being rechecked for the narrow return
     */
    public function __construct(
        public readonly PlacementSelection $selection,
        public readonly string $agentType,
        public readonly ?string $agentIndex,
        public readonly ?string $namedTarget = null,
        public readonly bool $returning = false,
    ) {
    }
}
