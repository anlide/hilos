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
    public ?AnalyticsVisitParticipant $participantBeforeDispute = null;

    /** @var ?int Source moment of the first local dispute */
    public ?int $localDisputeFromTs = null;

    /** @var list<array{source: AnalyticsPresenceSegment, opened: int, from: int, through: ?int}> Independent losses reaching this cut */
    public array $losses = [];

    /** @var list<AnalyticsPresenceInterval> Prior ends and separate returns inside this cut */
    public array $earlierBounds = [];

    /** @var ?int First proof of the arriving side of a cut in a gap */
    public ?int $arrivalTs = null;

    /** @var ?int First proof of a cut after an earlier end */
    public ?int $departureTs = null;

    /** @var ?int Source moment of applicable local actor evidence, including conflicting attempts */
    public ?int $participantEvidenceTs = null;

    /** @var array<int, array{?AnalyticsActionActorKind, ?int, bool}> Group, source opening and action origin by date for the common contribution */
    public array $participantChanges = [];

    public ?AnalyticsVisitParticipant $confirmedReturnParticipant;

    /**
     * @var array<int, list<array{int, ?int, AnalyticsVisitParticipant, ?AnalyticsVisitParticipant}>>
     * Evidence by return opening in causal order. A sign-in has no action connection.
     */
    private array $returnEvidence = [];

    private bool $hasEarlierEnd = false;
    private ?int $earlierEnd = null;

    /** @var list<AnalyticsPresenceSegment> Source intervals inside the visit's identity cuts */
    public array $segments = [];

    /** @var list<AnalyticsVisitFact> Source facts with proven membership */
    public array $facts = [];

    /** @var list<AnalyticsVisitFact> Attempts awaiting a consistent participant within this part */
    public array $pendingActions = [];

    /**
     * @param int $startedTs First proven presence
     * @param int $identityInterval Interval between confirmed changes
     * @param ?AnalyticsVisitParticipant $participant Context confirmed at opening
     * @param bool $incomplete Whether the connection evidence is incomplete
     * @param ?AnalyticsVisitParticipant $carried Earlier context available before local evidence
     */
    public function __construct(
        public readonly int $startedTs,
        public readonly int $identityInterval,
        public ?AnalyticsVisitParticipant $participant,
        public bool $incomplete,
        ?AnalyticsVisitParticipant $carried = null,
    ) {
        $this->lastPresentTs = $startedTs;
        $this->confirmedReturnParticipant = $participant;
        $opening = $participant ?? $carried;
        if ($opening !== null) {
            $this->participantChanges[$startedTs] = [$opening->kind, null, false];
        }
    }

    /**
     * Records compatible context evidence for this part. A disagreement has no known time of change.
     *
     * @param AnalyticsVisitParticipant $participant Actor proven by the attempt
     * @param int $ts Source moment of the attempt
     * @param ?int $connectionOpenedTs Proven opening of the source connection
     */
    public function observe(AnalyticsVisitParticipant $participant, int $ts, ?int $connectionOpenedTs): void
    {
        if ($this->participantUndecided) {
            return;
        }
        if ($this->participant !== null && $this->participant != $participant) {
            $this->disputeParticipant($ts, localEvidence: true, connectionOpenedTs: $connectionOpenedTs);
        } else {
            $this->confirmParticipant($participant, $ts, $connectionOpenedTs, fromAction: true);
            $this->participantEvidenceTs = $ts;
        }
    }

    /**
     * Retains a candidate and the context at its source time until the final clips are known.
     *
     * @param AnalyticsVisitParticipant $participant Actor proven by the attempt
     * @param int $ts Source moment of the attempt in causal order
     * @param ?array{id: int, opened: int} $source Proven connection of the attempt on this side
     * @param list<AnalyticsPresenceInterval> $earlierBounds Physical history before the join
     */
    public function retainReturnParticipant(
        AnalyticsVisitParticipant $participant, int $ts, ?array $source, array $earlierBounds,
    ): void {
        if ($source === null || $ts < $source['opened']) {
            return;
        }
        $return = null;
        foreach ($earlierBounds as $bounds) {
            if ($bounds->returnTs !== null && $bounds->returnTs <= $source['opened'] && $bounds->fromTs <= $ts && $ts < $bounds->untilTs
                && ($return === null || $return->returnTs < $bounds->returnTs)) {
                $return = $bounds;
            }
        }
        if ($return !== null && self::coversReturnProof($return, $ts)) {
            $this->returnEvidence[$return->returnTs][] = [$ts, $source['id'], $participant, $this->confirmedReturnParticipant];
        }
    }

    /**
     * Retains a compatible sign-in for a separate or disputed return with unique proof of presence at its source moment.
     *
     * @param AnalyticsVisitParticipant $participant Account confirmed by the sign-in
     * @param int $ts Source moment of the sign-in
     * @param list<AnalyticsPresenceInterval> $earlierBounds Physical history before the join
     */
    public function retainReturnSignIn(AnalyticsVisitParticipant $participant, int $ts, array $earlierBounds): void
    {
        $return = null;
        foreach ($earlierBounds as $bounds) {
            if (!self::coversReturnProof($bounds, $ts)) {
                continue;
            }
            if ($return !== null || $bounds->returnTs === null || $bounds->returnTs > $ts) {
                return;
            }
            $return = $bounds;
        }
        if ($return !== null) {
            $this->returnEvidence[$return->returnTs][] = [$ts, null, $participant, null];
        }
    }

    /**
     * Dates the first proof and first conflict on the final return clip. An attempt also needs its own source on this side.
     *
     * @return array<int, array<int, ?AnalyticsVisitParticipant>> Changes by return opening and source moment
     */
    public function returnParticipantChanges(): array
    {
        if ($this->returnEvidence === []) {
            return [];
        }
        $segments = array_column($this->segments, null, 'connectionId');
        $clips = [];
        foreach ($this->earlierBounds as $bounds) {
            if ($bounds->returnTs !== null) {
                $clips[$bounds->returnTs][] = $bounds;
            }
        }

        $changes = [];
        foreach ($this->returnEvidence as $opening => $evidence) {
            $previous = null;
            foreach ($evidence as [$at, $connectionId, $participant, $confirmed]) {
                if ($connectionId !== null) {
                    $segment = $segments[$connectionId] ?? null;
                    if ($segment === null || $at < $segment->startedTs || $at > $segment->lastPresentTs) {
                        continue;
                    }
                }
                if (!array_any($clips[$opening] ?? [], static fn (AnalyticsPresenceInterval $clip): bool => self::coversReturnProof($clip, $at))) {
                    continue;
                }
                $applicable = $previous ?? $confirmed;
                if ($applicable !== null && $applicable != $participant) {
                    $changes[$opening][$at] = null;
                    break;
                }
                if ($previous === null) {
                    $changes[$opening][$at] = $participant;
                    $previous = $participant;
                }
            }
        }

        return $changes;
    }

    /**
     * @param AnalyticsPresenceInterval $bounds Historical presence clip being considered for the proof
     * @param int $ts Source moment of the participant proof
     * @return bool Whether the clip proves presence at this moment, including its exact last point
     */
    public static function coversReturnProof(AnalyticsPresenceInterval $bounds, int $ts): bool
    {
        return $bounds->fromTs <= $ts && $ts < $bounds->untilTs && ($bounds->lastPresentTs === $ts
            || ($bounds->lastPresentTs === null && $bounds->endedByTs === null && $bounds->closedTs === null));
    }

    /**
     * Updates the common participant and dates its first proof while it is still unknown.
     *
     * @param ?AnalyticsVisitParticipant $participant Context established by activity or a resolved boundary
     * @param int $ts Source moment of that proof
     * @param ?int $connectionOpenedTs Proven opening when an action supplied the proof
     * @param bool $fromAction Whether the proof came from an action, including one without a known source opening
     */
    public function confirmParticipant(
        ?AnalyticsVisitParticipant $participant, int $ts, ?int $connectionOpenedTs = null, bool $fromAction = false,
    ): void {
        if ($this->participantUndecided) {
            return;
        }
        if ($this->participant === null && $participant !== null) {
            $this->participantChanges[$ts] = [$participant->kind, $connectionOpenedTs, $fromAction];
        }
        $this->participant = $participant;
    }

    /**
     * Marks the common contribution disputed from the first conflict.
     *
     * @param int $ts Source moment of the conflict
     * @param bool $localEvidence Whether the conflict came from an attempt
     * @param ?int $connectionOpenedTs Proven opening when an action supplied the conflicting proof
     */
    public function disputeParticipant(int $ts, bool $localEvidence = false, ?int $connectionOpenedTs = null): void
    {
        if (!$this->participantUndecided) {
            $this->participantBeforeDispute = $this->participant;
            $this->localDisputeFromTs = $localEvidence ? $ts : null;
            $this->participantChanges[$ts] = [null, $connectionOpenedTs, $localEvidence];
        }
        $this->participant = null;
        $this->participantUndecided = true;
        $this->participantEvidenceTs = $localEvidence ? $ts : null;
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
