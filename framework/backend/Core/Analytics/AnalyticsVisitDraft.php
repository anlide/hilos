<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/**
 * The evidence accumulated for one visit during a single calculation.
 *
 * @internal
 */
final class AnalyticsVisitDraft
{
    public int $lastPresentTs;
    public ?int $endedByTs = null;
    public ?int $endedTs = null;
    public AnalyticsVisitEnd $end = AnalyticsVisitEnd::UNCERTAIN;
    public AnalyticsVisitBoundary $boundary = AnalyticsVisitBoundary::FIRST;
    public bool $hasUndecidedSuccessor = false;
    public bool $participantUndecided = false;

    /** @var ?int Source moment of applicable local actor evidence, including conflicting attempts */
    public ?int $participantEvidenceTs = null;

    private bool $hasEarlierEnd = false;
    private ?int $earlierEnd = null;

    /** @var list<AnalyticsPresenceSegment> Source intervals inside the visit's identity cuts */
    public array $segments = [];

    /** @var list<AnalyticsVisitFact> Source facts with proven membership */
    public array $facts = [];

    /** @var list<AnalyticsVisitFact> Attempts awaiting a consistent participant within this part */
    public array $pendingActions = [];

    public function __construct(
        public readonly int $startedTs,
        public readonly int $identityInterval,
        public ?AnalyticsVisitParticipant $participant,
        public bool $incomplete,
    ) {
        $this->lastPresentTs = $startedTs;
    }

    /**
     * Records compatible context evidence for this part. A disagreement has no known time of change.
     *
     * @param AnalyticsVisitParticipant $participant Actor proven by the attempt
     * @param int $ts Source moment of the attempt
     */
    public function observe(AnalyticsVisitParticipant $participant, int $ts): void
    {
        if ($this->participantUndecided) {
            return;
        }
        if ($this->participant !== null && $this->participant != $participant) {
            $this->disputeParticipant(localEvidenceTs: $ts);
        } else {
            $this->participant = $participant;
            $this->participantEvidenceTs = $ts;
        }
    }

    /**
     * Marks the visit disputed and replaces its applicable local evidence.
     *
     * @param ?int $localEvidenceTs Source moment of a conflicting attempt, or null for a boundary dispute
     */
    public function disputeParticipant(?int $localEvidenceTs = null): void
    {
        $this->participant = null;
        $this->participantUndecided = true;
        $this->participantEvidenceTs = $localEvidenceTs;
    }

    /**
     * Retains an earlier possible end for deciding subsequent neighboring boundaries.
     */
    public function rememberEarlierEnd(?int $endedByTs): void
    {
        $this->hasEarlierEnd = true;
        $this->earlierEnd = $endedByTs;
    }

    public function possibleIntervalEnd(): ?int
    {
        if (!$this->hasEarlierEnd) {
            return $this->endedByTs;
        }

        return $this->earlierEnd === null || $this->endedByTs === null ? null : max($this->earlierEnd, $this->endedByTs);
    }

    /**
     * Extends the visit with the next proven part, retaining the latest possible end across both.
     *
     * @param self $next Compatible part that continues this visit
     */
    public function extend(self $next): void
    {
        $this->participant ??= $next->participant;
        $this->participantEvidenceTs = $next->participantEvidenceTs ?? $this->participantEvidenceTs;
        $this->incomplete = $this->incomplete || $next->incomplete;
        $this->lastPresentTs = $next->lastPresentTs;
        $this->endedByTs = match (true) {
            $next->end === AnalyticsVisitEnd::IDENTITY_CHANGE => $next->endedByTs,
            $this->endedByTs === null || $next->endedByTs === null => null,
            default => max($this->endedByTs, $next->endedByTs),
        };
        $this->endedTs = $next->endedTs === $this->endedByTs ? $next->endedTs : null;
        $this->end = $this->endedTs !== null || $next->end === AnalyticsVisitEnd::LIVE
            ? $next->end
            : AnalyticsVisitEnd::UNCERTAIN;
        array_push($this->segments, ...$next->segments);
        foreach ($next->facts as $fact) {
            $this->facts[] = $fact;
        }
    }
}
