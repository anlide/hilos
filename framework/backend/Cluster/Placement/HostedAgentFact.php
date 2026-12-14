<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;

/** Pairs the exact published local record with its hosted topic entry. */
final readonly class HostedAgentFact
{
    public PeerPlacedAgentEntry $entry;

    /**
     * @param PlacementRecord $record Exact local record retained for placement decisions
     * @param ?string $pageMirrorGeneration Generation of the confirmed worker's page mirrors
     */
    public function __construct(public PlacementRecord $record, ?string $pageMirrorGeneration = null)
    {
        $this->entry = new PeerPlacedAgentEntry(
            $record->agentType,
            $record->agentIndex,
            $record->placementId,
            $record->state,
            $record->workerStarted,
            $pageMirrorGeneration,
        );
    }
}
