<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

/** One open peer request, captured by its outcome handler. */
final class PlacementAsk
{
    private bool $superseded = false;

    /** @var ?string Host published for this request after it opened */
    private ?string $publishedHost = null;

    /**
     * @param string $agentId Address whose placement was asked for
     * @param string $leaderNodeId Leader asked
     * @param int $authorityTerm Authority of the leader when the request opened
     * @param ?string $basisHost Accepted live address at opening, or the first one published during the request
     * @param ?PlacementRecord $basisRecord Accepted record at opening, or the first record when the address was unknown
     */
    public function __construct(
        public readonly string $agentId,
        public readonly string $leaderNodeId,
        public readonly int $authorityTerm,
        private ?string $basisHost = null,
        private ?PlacementRecord $basisRecord = null,
    ) {
    }

    /**
     * @param ?string $host Live address in the newly accepted view
     * @param ?PlacementRecord $record Complete record of the addressed agent in that view
     */
    public function acceptView(?string $host, ?PlacementRecord $record): void
    {
        if ($this->superseded) {
            return;
        }
        $sameRecord = $this->basisRecord === $record || ($record !== null && $this->basisRecord?->sameAs($record));
        if ($this->basisHost === $host && $sameRecord) {
            return;
        }

        $this->superseded = ($this->basisHost !== null && $host !== $this->basisHost)
            || ($record === null && $this->basisRecord !== null)
            || ($record !== null && !$record->state->hostsAgent())
            || ($record?->placementId !== null && $this->basisRecord?->placementId?->precedes($record->placementId) === true);
        $this->publishedHost = $host;
        $this->basisHost ??= $host;
        if ($this->basisRecord?->placementId === null) {
            $this->basisRecord = $record;
        }
    }

    /**
     * @param string $nodeId Address named by the Started outcome
     * @return bool Whether this request can still supply the address from its Started answer
     */
    public function allowsStartHint(string $nodeId): bool
    {
        return !$this->superseded && ($this->publishedHost === null || $nodeId === $this->publishedHost);
    }
}
