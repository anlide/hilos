<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/**
 * Collects the distinct states of one contribution during a single visit calculation.
 * The current state stays pending until its exclusive end is known.
 *
 * @internal
 */
final class AnalyticsVisitSliceProjector
{
    private readonly int $startedTs;
    private readonly bool $undecided;
    private int $validFromTs;
    private string $group = AnalyticsVisitSlice::UNKNOWN;
    private bool $incomplete;
    private bool $stopped = false;

    /** @var list<AnalyticsVisitSlice> States in source order */
    private array $slices = [];

    /** @var list<AnalyticsPresenceInterval> Ends still applicable within this part */
    private array $earlierBounds = [];

    /** @var array<int, list<array{AnalyticsPresenceInterval, string, bool}>> Return bounds with their applicable group and loss */
    private array $returns = [];

    private ?int $departureTs = null;

    /**
     * @param int $visitSeq One-based position in this session's timeline
     * @param AnalyticsVisitDraft $first First continuous part after the join decision
     * @param ?int $separateFromTs Local proof that settles an initially undecided return
     * @param ?int $disputeFromTs Start of a disputed suffix after a proven return
     * @param ?int $disputeAfterSeparationTs Start of a dispute on a previously distinct contribution
     */
    public function __construct(
        private readonly int $visitSeq,
        AnalyticsVisitDraft $first,
        private readonly ?int $separateFromTs = null,
        ?int $disputeFromTs = null,
        private readonly ?int $disputeAfterSeparationTs = null,
    ) {
        $this->startedTs = $disputeFromTs ?? $first->startedTs;
        $this->undecided = $first->boundary === AnalyticsVisitBoundary::UNDECIDED;
        $this->open($first, fromTs: $this->startedTs);
    }

    /**
     * @param AnalyticsVisitDraft $previous Accumulated bounds before the calculator folds in the return
     * @param AnalyticsVisitDraft $next Compatible returning part
     * @param ?int $untilTs End of the proven prefix when the return becomes disputed
     */
    public function resume(AnalyticsVisitDraft $previous, AnalyticsVisitDraft $next, ?int $untilTs = null): void
    {
        $this->disconnect($previous->lastPresentTs, $previous->endedTs, $previous->endedByTs, $next->startedTs);
        $this->open($next, $next->startedTs, $untilTs);
        if ($untilTs !== null) {
            $this->emit($untilTs, AnalyticsVisitSlice::OPEN);
            $this->stopped = true;
        }
    }

    /**
     * @param AnalyticsVisit $visit Final bounds including any identity cut in an unproven tail
     * @return list<AnalyticsVisitSlice> Completed intervals for this contribution
     */
    public function finish(AnalyticsVisit $visit): array
    {
        if ($this->stopped) {
            return AnalyticsVisitSlice::distinct($this->slices);
        }
        if ($visit->end === AnalyticsVisitEnd::LIVE) {
            $this->emit(null, AnalyticsVisitSlice::OPEN);
        } else {
            $this->disconnect($visit->lastPresentTs, $visit->endedTs, $visit->endedByTs, null);
        }

        return AnalyticsVisitSlice::distinct($this->slices);
    }

    /**
     * @param int $sequence Last local sequence reserved in the session
     * @return list<AnalyticsVisitSlice> Contributions visible separately before a later proof joins them
     */
    public function earlierReturns(int &$sequence): array
    {
        $states = [];
        ksort($this->returns);
        foreach ($this->returns as $opening => $intervals) {
            ++$sequence;
            foreach ($intervals as [$bounds, $group, $incomplete]) {
                $last = $bounds->lastPresentTs;
                $exact = $bounds->closedTs;
                $kind = match (true) {
                    $bounds->undecided => AnalyticsVisitSlice::UNDECIDED,
                    $last === null => AnalyticsVisitSlice::OPEN,
                    $exact !== null => AnalyticsVisitSlice::CLOSED,
                    default => AnalyticsVisitSlice::UNCERTAIN,
                };
                $uncertain = $last !== null && $exact === null;
                $upper = $bounds->endedByTs;
                $from = $bounds->fromTs;
                if ($uncertain && $upper !== null && $from < $upper && $upper < $bounds->untilTs) {
                    $states[] = new AnalyticsVisitSlice($sequence, $opening, $from, $upper, $group, $kind, null, $last, null, true);
                    $from = $upper;
                }
                $states[] = new AnalyticsVisitSlice(
                    $sequence, $opening, $from, $bounds->untilTs, $group, $kind, $exact,
                    $uncertain || $bounds->undecided ? $last : null,
                    ($uncertain || $bounds->undecided) && $upper !== null && $upper <= $from ? $upper : null,
                    $bounds->undecided || $uncertain || $incomplete,
                );
            }
        }
        return AnalyticsVisitSlice::distinct($states);
    }

    /**
     * @param AnalyticsVisitDraft $part Continuous presence up to a change or disconnect
     * @param int $fromTs Start of the projected part
     * @param ?int $untilTs End of the proven prefix when there is a disputed suffix
     */
    private function open(AnalyticsVisitDraft $part, int $fromTs, ?int $untilTs = null): void
    {
        $this->validFromTs = max($fromTs, $part->arrivalTs ?? $fromTs);
        $this->incomplete = false;
        $this->departureTs = $part->departureTs;
        $this->earlierBounds = [];
        $joins = [];
        $returnChanges = [];
        $returnParticipants = $part->returnParticipantChanges();
        foreach ($part->earlierBounds as $bounds) {
            $opening = $bounds->returnTs;
            if ($opening === null) {
                $this->earlierBounds[] = $bounds;
                continue;
            }
            $joins[$opening] = $bounds->untilTs;
            foreach ($returnParticipants[$opening] ?? [] as $at => $participant) {
                if (AnalyticsVisitDraft::coversReturnProof($bounds, $at)) {
                    $returnChanges[$opening][$at] = $participant?->kind;
                }
            }
        }

        $incompleteFromTs = null;
        $returnLosses = [];
        $byLatestOpening = $joins;
        krsort($byLatestOpening);
        foreach ($part->losses as ['source' => $source, 'opened' => $opened, 'from' => $from, 'through' => $through]) {
            $at = max($part->startedTs, $from);
            $origin = max($source->startedTs, $opened);
            foreach ($byLatestOpening as $opening => $join) {
                if ($opening <= $origin && $at < $join && ($through === null || $origin <= $through)) {
                    $returnLosses[$opening] = min($returnLosses[$opening] ?? $at, $at);
                    $at = $join;
                    break;
                }
            }
            $incompleteFromTs = min($incompleteFromTs ?? $at, $at);
        }

        $changes = [];
        // The common group takes effect at the join. A resolved boundary can also supply return context.
        foreach ($part->participantChanges as $at => [$actor, $sourceOpenedTs, $fromAction]) {
            $origin = min($at, $sourceOpenedTs ?? $at);
            foreach ($byLatestOpening as $opening => $join) {
                if ($opening <= $origin && $at < $join) {
                    if (!$fromAction && !array_key_exists($at, $returnChanges[$opening] ?? [])) {
                        $returnChanges[$opening][$at] = $actor;
                    }
                    $at = $join;
                    break;
                }
            }
            $changes[$at] = $actor;
        }
        ksort($changes);
        foreach ($part->earlierBounds as $bounds) {
            $opening = $bounds->returnTs;
            // Each return belongs to the side of the dispute cut that contains its opening.
            if ($opening !== null && $fromTs <= $opening && ($untilTs === null || $opening < $untilTs)) {
                $context = array_filter($changes, static fn (int $at): bool => $at < $opening, ARRAY_FILTER_USE_KEY);
                $this->projectReturn($bounds, $context + ($returnChanges[$opening] ?? []), $returnLosses[$opening] ?? null);
            }
        }
        if ($incompleteFromTs !== null) {
            $incompleteFromTs = $untilTs === null || $incompleteFromTs < $untilTs ? max($fromTs, $incompleteFromTs) : null;
        }
        foreach ($changes as $ts => $actor) {
            if ($ts < $fromTs || ($untilTs !== null && $ts >= $untilTs)) {
                continue;
            }
            if ($incompleteFromTs !== null && $incompleteFromTs <= $ts) {
                $this->markIncomplete($incompleteFromTs);
                $incompleteFromTs = null;
            }
            $group = self::participantGroup($actor);
            $incomplete = $this->incomplete || $actor === null;
            if ($this->group === $group && $ts !== $this->separateFromTs && $ts !== $this->disputeAfterSeparationTs
                && ($this->isUndecided() || $this->incomplete === $incomplete)) {
                continue;
            }
            $this->emit($ts, AnalyticsVisitSlice::OPEN);
            $this->group = $group;
            $this->incomplete = $incomplete;
        }
        if ($incompleteFromTs !== null) {
            $this->markIncomplete($incompleteFromTs);
        }
    }

    /**
     * @param AnalyticsPresenceInterval $bounds Evidence before a later join
     * @param array<int, ?AnalyticsActionActorKind> $changes Earlier context and local proof applied on its own date
     * @param ?int $loss First loss belonging to this separate contribution
     */
    private function projectReturn(AnalyticsPresenceInterval $bounds, array $changes, ?int $loss): void
    {
        $times = array_fill_keys(array_keys($changes), true);
        $times[$bounds->untilTs] = true;
        if ($loss !== null) {
            $times[$loss] = true;
        }
        ksort($times);
        $group = $this->group;
        $from = $bounds->fromTs;
        foreach (array_keys($times) as $at) {
            if ($at > $from) {
                $prefix = new AnalyticsPresenceInterval(
                    $from, $at, $bounds->lastPresentTs, $bounds->endedByTs, $bounds->closedTs, $bounds->returnTs, $bounds->undecided,
                );
                $this->returns[$bounds->returnTs][] = [$prefix, $group, $loss !== null && $loss <= $from];
                $from = $at;
            }
            if ($at === $bounds->untilTs) {
                break;
            }
            if (array_key_exists($at, $changes)) {
                $group = self::participantGroup($changes[$at]);
            }
        }
    }

    /**
     * @param ?AnalyticsActionActorKind $actor Participant at the source moment
     * @return string Group for the applicable interval
     */
    private static function participantGroup(?AnalyticsActionActorKind $actor): string
    {
        return match ($actor) {
            null => AnalyticsVisitSlice::UNKNOWN,
            AnalyticsActionActorKind::Guest => AnalyticsVisitSlice::GUEST,
            AnalyticsActionActorKind::Account, AnalyticsActionActorKind::Takeover => AnalyticsVisitSlice::SIGNED_IN,
        };
    }

    /**
     * @param int $from First moment of a source loss applicable to this cut
     */
    private function markIncomplete(int $from): void
    {
        if (!$this->incomplete && (!$this->undecided || $this->disputeAfterSeparationTs !== null)
            && ($this->separateFromTs === null || $from >= $this->separateFromTs)) {
            $this->emit($from, AnalyticsVisitSlice::OPEN);
        }
        $this->incomplete = true;
    }

    /**
     * @param int $lastPresentTs Last proof before the gap
     * @param ?int $endedTs Exact disconnect, including a provisional one
     * @param ?int $endedByTs Latest possible end
     * @param ?int $returnTs Next opening of this contribution, null on its last part
     */
    private function disconnect(int $lastPresentTs, ?int $endedTs, ?int $endedByTs, ?int $returnTs): void
    {
        $this->emit($this->departureTs ?? $lastPresentTs, AnalyticsVisitSlice::OPEN);
        if ($endedTs !== null) {
            $bound = $this->isUndecided() ? $endedTs : null;
            $this->emit($returnTs, AnalyticsVisitSlice::CLOSED, $endedTs, $bound, $bound);
            return;
        }

        // A later run end or identity change narrows the tail only from its own moment.
        $this->incomplete = true;
        if ($endedByTs !== null && ($returnTs === null || $endedByTs < $returnTs)) {
            $this->emit($endedByTs, AnalyticsVisitSlice::UNCERTAIN, lastPresentTs: $lastPresentTs);
        } else {
            $endedByTs = null;
        }
        $this->emit($returnTs, AnalyticsVisitSlice::UNCERTAIN, null, $lastPresentTs, $endedByTs);
    }

    /**
     * Changes at the same moment replace the pending state without emitting an empty interval.
     *
     * @param ?int $untilTs Next change or null for the tail
     * @param string $endKind Status of the connection
     * @param ?int $endedTs Exact end
     * @param ?int $lastPresentTs Lower bound
     * @param ?int $endedByTs Upper bound
     */
    private function emit(
        ?int $untilTs,
        string $endKind,
        ?int $endedTs = null,
        ?int $lastPresentTs = null,
        ?int $endedByTs = null,
    ): void {
        if ($untilTs !== null && $untilTs <= $this->validFromTs) {
            return;
        }
        if ($endKind === AnalyticsVisitSlice::OPEN) {
            foreach ($this->earlierBounds as $index => $bounds) {
                if ($untilTs !== null && $untilTs <= $bounds->fromTs) {
                    break;
                }
                if ($this->validFromTs < $bounds->fromTs) {
                    $this->emitState($bounds->fromTs, AnalyticsVisitSlice::OPEN, null, null, null);
                }
                $end = min($untilTs ?? $bounds->untilTs, $bounds->untilTs);
                if ($bounds->closedTs !== null) {
                    $bound = $this->isUndecided() ? $bounds->closedTs : null;
                    $this->emitState($end, AnalyticsVisitSlice::CLOSED, $bounds->closedTs, $bound, $bound);
                } else {
                    $upper = $bounds->endedByTs;
                    if ($upper !== null && $this->validFromTs < $upper) {
                        $this->emitState(min($upper, $end), AnalyticsVisitSlice::UNCERTAIN, null, $bounds->lastPresentTs, null);
                    }
                    $this->emitState($end, AnalyticsVisitSlice::UNCERTAIN, null, $bounds->lastPresentTs, $upper);
                }
                if ($end < $bounds->untilTs) {
                    return;
                }
                unset($this->earlierBounds[$index]);
            }
        }
        $this->emitState($untilTs, $endKind, $endedTs, $lastPresentTs, $endedByTs);
    }

    /**
     * @param ?int $untilTs Next change or null for the tail
     * @param string $endKind Applicable status of the connection
     * @param ?int $endedTs Exact end
     * @param ?int $lastPresentTs Lower bound
     * @param ?int $endedByTs Upper bound
     */
    private function emitState(
        ?int $untilTs,
        string $endKind,
        ?int $endedTs,
        ?int $lastPresentTs,
        ?int $endedByTs,
    ): void {
        if ($untilTs !== null && $untilTs <= $this->validFromTs) {
            return;
        }
        $undecided = $this->isUndecided();
        $this->slices[] = new AnalyticsVisitSlice(
            $this->visitSeq,
            $undecided ? ($this->disputeAfterSeparationTs ?? $this->startedTs) : $this->startedTs,
            $this->validFromTs,
            $untilTs,
            $this->group,
            $undecided ? AnalyticsVisitSlice::UNDECIDED : $endKind,
            $endedTs,
            $lastPresentTs,
            $endedByTs,
            $this->incomplete || $undecided || $endKind === AnalyticsVisitSlice::UNCERTAIN,
        );
        if ($untilTs !== null) {
            $this->validFromTs = $untilTs;
        }
    }

    /** @return bool Whether the current state has a disputed count */
    private function isUndecided(): bool
    {
        return $this->disputeAfterSeparationTs !== null ? $this->validFromTs >= $this->disputeAfterSeparationTs
            : ($this->undecided || ($this->separateFromTs !== null && $this->validFromTs < $this->separateFromTs));
    }
}
