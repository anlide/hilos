<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

/** Optional placement metadata for requirements that hold throughout a node process start. */
interface PlacementCapabilityRequirements extends PlacementExecutor
{
    /**
     * @param string $agentType Agent type
     * @param ?string $agentIndex Exact address index, or null for a singleton
     * @return list<string> Immutable mandatory tags, or an empty list when no such proof is available
     */
    public function fixedRequiredCapabilities(string $agentType, ?string $agentIndex): array;
}
