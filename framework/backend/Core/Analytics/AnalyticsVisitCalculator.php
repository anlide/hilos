<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Generator;
use Hilos\Core\Exception\InvalidArgumentException;

/** Calculates visits, activity membership and source event order for one browser session. */
final class AnalyticsVisitCalculator
{
    /**
     * Uses one complete, consistent snapshot after browser session tokens have been resolved.
     *
     * @param AnalyticsPresenceTimeline $presence Proven presence of the resolved browser session
     * @param AnalyticsVisitFact ...$facts Facts of that session in any order
     * @return AnalyticsVisitTimeline Visit parts and source facts outside their events
     * @throws InvalidArgumentException When a fact belongs to a different browser session
     */
    public function calculate(AnalyticsPresenceTimeline $presence, AnalyticsVisitFact ...$facts): AnalyticsVisitTimeline
    {
        foreach ($facts as $fact) {
            if ($fact->browserSessionId !== $presence->browserSessionId) {
                throw new InvalidArgumentException('Visit facts must belong to the browser session of the presence timeline');
            }
        }

        $unassigned = [];
        $byMoment = $this->groupFacts($facts, $unassigned);
        $identity = new AnalyticsVisitIdentity($byMoment);
        $groups = $this->groups($byMoment);
        $drafts = [];
        $transitions = [];
        foreach ($presence as $span) {
            $relation = $span->boundary;
            foreach ($span as $part) {
                $previous = $drafts[count($drafts) - 1] ?? null;
                $ambiguousGap = $this->readGap($groups, $part->startedTs, $identity, $previous, $unassigned);
                $identity->confirmSignOutThrough($part->startedTs);
                $adjacentParticipant = !$ambiguousGap && $relation === null && $previous?->identityInterval === $identity->interval
                    ? $previous->participant
                    : null;
                $physicalEnd = AnalyticsPresenceCalculator::classifyEnd($part, false, $presence->coveredThroughTs);
                $parts = $this->cutPart(
                    $part,
                    $physicalEnd,
                    $groups,
                    $identity,
                    $identity->confirmedAtOpening($previous),
                    $adjacentParticipant ?? $identity->participant,
                    $unassigned,
                    $transitions,
                );
                $nextSegment = 0;
                $active = [];
                foreach ($parts as $draft) {
                    $this->attachSegments($part, $draft, $nextSegment, $active);
                    $this->append($drafts, $draft, $relation, $ambiguousGap);
                    $relation = AnalyticsPresenceBoundary::SEPARATE;
                    $ambiguousGap = false;
                }
                $relation = null;
            }
        }
        $this->readGap($groups, null, $identity, $drafts[count($drafts) - 1] ?? null, $unassigned);

        $events = $this->orderEvents($drafts, $transitions);
        $visits = [];
        foreach ($drafts as $index => $draft) {
            $visits[] = $this->assemble($draft, $identity->ends[$draft->identityInterval] ?? null, $events[$index] ?? []);
        }

        return new AnalyticsVisitTimeline(
            $presence->browserSessionId,
            $presence->coveredThroughTs,
            $presence->incomplete,
            $this->orderUnassigned($unassigned),
            ...$visits,
        );
    }

    /**
     * @param list<AnalyticsVisitFact> $facts Source facts from a consistent reading
     * @param list<AnalyticsVisitUnassignedFact> $unassigned Keyed facts with inconsistent copies
     * @return array<int, list<AnalyticsVisitFact>> Deduplicated facts by ascending source moment
     */
    private function groupFacts(array $facts, array &$unassigned): array
    {
        usort($facts, AnalyticsVisitEventOrder::compareFacts(...));
        $byMoment = [];
        $keyed = [];
        $conflicts = [];
        foreach ($facts as $fact) {
            $key = match (true) {
                $fact->actionKey !== null => 'action:' . $fact->actionKey,
                $fact->viewNo !== null => 'view:' . AnalyticsVisitEventOrder::sourceKey($fact),
                default => null,
            };
            if ($key === null) {
                $byMoment[$fact->ts][] = $fact;
            } elseif (!isset($keyed[$key])) {
                $keyed[$key] = $fact;
            } elseif (AnalyticsVisitEventOrder::compareFacts($fact, $keyed[$key]) !== 0) {
                $conflicts[$key] = true;
            }
        }
        foreach ($keyed as $key => $fact) {
            if (isset($conflicts[$key])) {
                $unassigned[] = new AnalyticsVisitUnassignedFact($fact, AnalyticsVisitUnassignedReason::CONFLICTING_SOURCE);
            } else {
                $byMoment[$fact->ts][] = $fact;
            }
        }
        ksort($byMoment);

        return $byMoment;
    }

    /**
     * @param array<int, list<AnalyticsVisitFact>> $byMoment Facts indexed by source moment
     * @return Generator<int, list<AnalyticsVisitFact>> Exactly one group per source millisecond
     */
    private function groups(array $byMoment): Generator
    {
        yield from $byMoment;
    }

    /**
     * Consumes facts before the next proven opening, or all remaining facts when there is no opening.
     *
     * @param Generator<int, list<AnalyticsVisitFact>> $groups Cursor over the moment groups
     * @param ?int $openingTs Next proven opening
     * @param AnalyticsVisitIdentity $identity Identity context to carry forward
     * @param ?AnalyticsVisitDraft $previous Last visit draft before the gap
     * @param list<AnalyticsVisitUnassignedFact> $unassigned Source facts outside visit events
     * @return bool Whether identity boundaries in the gap could not be resolved
     */
    private function readGap(
        Generator $groups,
        ?int $openingTs,
        AnalyticsVisitIdentity $identity,
        ?AnalyticsVisitDraft $previous,
        array &$unassigned,
    ): bool {
        $ambiguous = false;
        while ($groups->valid() && ($openingTs === null || $groups->key() < $openingTs)) {
            $facts = $groups->current();
            $identity->confirmSignOutThrough($groups->key());
            $this->activity($facts, false, $unassigned);
            $boundaries = $identity->boundaries($facts);
            if ($boundaries !== []) {
                $change = $identity->resolveInGap($boundaries, $previous);
                $previous = null;
                if ($change !== null) {
                    $identity->apply($change, $groups->key());
                } else {
                    $identity->forgetParticipant();
                    $ambiguous = true;
                }
                $this->retainBoundaries(
                    $boundaries,
                    $change === null || $change->departureUndecided
                        ? AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT
                        : AnalyticsVisitUnassignedReason::NO_PROVEN_PRESENCE,
                    $unassigned,
                );
            }
            $groups->next();
        }

        return $ambiguous;
    }

    /**
     * Cuts one continuous part at proven identity changes.
     *
     * @param AnalyticsPresencePart $part Proven continuous presence
     * @param AnalyticsPresenceEnd $physicalEnd End of this part if it reaches its disconnect
     * @param Generator<int, list<AnalyticsVisitFact>> $groups Cursor over the moment groups
     * @param AnalyticsVisitIdentity $identity Identity context to carry forward
     * @param ?AnalyticsVisitParticipant $confirmed Context established by a boundary for this part
     * @param ?AnalyticsVisitParticipant $carried Earlier context available as a fallback
     * @param list<AnalyticsVisitUnassignedFact> $unassigned Source facts outside visit events
     * @param array<int, true> $transitions Source moments with confirmed cuts
     * @return Generator<int, AnalyticsVisitDraft> Cuts within the part
     */
    private function cutPart(
        AnalyticsPresencePart $part,
        AnalyticsPresenceEnd $physicalEnd,
        Generator $groups,
        AnalyticsVisitIdentity $identity,
        ?AnalyticsVisitParticipant $confirmed,
        ?AnalyticsVisitParticipant $carried,
        array &$unassigned,
        array &$transitions,
    ): Generator {
        $draft = new AnalyticsVisitDraft($part->startedTs, $identity->interval, $confirmed, $part->incomplete);
        $hasCut = false;
        while ($groups->valid() && $groups->key() <= $part->lastPresentTs) {
            $ts = $groups->key();
            $facts = $groups->current();
            $groups->next();
            $identity->confirmSignOutThrough($ts);
            $boundaries = $identity->boundaries($facts);
            $activity = $this->activity($facts, true, $unassigned);
            if ($boundaries === []) {
                $this->recordActivity($activity, $draft, $confirmed, $unassigned);
                continue;
            }

            $before = $confirmed ?? $draft->participant;
            $boundary = $boundaries[array_key_first($boundaries)][0];
            $loneSignIn = count($boundaries) === 1 && $boundary->kind === AnalyticsVisitEventKind::SignIn;
            if ($before === null && !$draft->participantUndecided && $loneSignIn) {
                $this->observeBeforeSignIn($activity, $boundary, $draft);
                $before = $draft->participant;
                if (!$draft->participantUndecided && ($ts > $part->startedTs || $this->isSigningIn($carried, $boundary))) {
                    $before ??= $carried;
                }
            }
            $change = $identity->resolve($boundaries, $before, $draft->participantUndecided ? null : $carried);
            if ($change === null || $change->departureUndecided) {
                $this->settleActions($draft, $unassigned);
                $this->retainBoundaries($boundaries, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT, $unassigned);
                foreach ($activity as $fact) {
                    $this->retainAmbiguous($fact, $unassigned);
                }
                $draft->disputeParticipant();
            }
            if ($change === null) {
                $identity->forgetParticipant();
                $confirmed = $carried = null;
                continue;
            }
            $identity->apply($change, $ts);
            $confirmed = $change->after;
            $carried = null;
            if (!$change->changesParticipant) {
                if (!$draft->participantUndecided) {
                    $draft->participant = $change->after;
                }
                array_push($draft->facts, ...$change->opening);
                $this->recordActivity($activity, $draft, $change->after, $unassigned);
                continue;
            }

            $arriving = new AnalyticsVisitDraft($ts, $identity->interval, $change->after, $part->incomplete);
            $guest = null;
            if (!$change->departureUndecided) {
                $guest = $this->attributeTransition($activity, $change, $draft, $arriving, $unassigned);
                $this->settleActions($draft, $unassigned);
                array_push($draft->facts, ...$change->closing);
            }
            $arriving->facts = [...$change->opening, ...$arriving->facts];
            foreach ([...$change->closing, ...$change->opening] as $boundary) {
                $transitions[$boundary->ts] = true;
            }
            if ($draft->startedTs < $ts || $draft->facts !== []) {
                $draft->lastPresentTs = $draft->endedByTs = $draft->endedTs = $ts;
                $draft->end = AnalyticsVisitEnd::IDENTITY_CHANGE;
                yield $draft;
            }
            if ($guest !== null) {
                yield $guest;
            }
            $hasCut = true;
            $draft = $arriving;
        }

        if (!$draft->participantUndecided) {
            $draft->participant ??= $carried;
        }
        $this->settleActions($draft, $unassigned);
        if (!$hasCut || $draft->startedTs < $part->lastPresentTs || $draft->facts !== [] || $part->live) {
            $draft->lastPresentTs = $part->lastPresentTs;
            $draft->endedByTs = $part->endedByTs;
            $draft->endedTs = $part->closedTs;
            $draft->end = match ($physicalEnd) {
                AnalyticsPresenceEnd::LIVE => AnalyticsVisitEnd::LIVE,
                AnalyticsPresenceEnd::CLOSED => AnalyticsVisitEnd::CLOSED,
                AnalyticsPresenceEnd::PROVISIONAL => AnalyticsVisitEnd::PROVISIONAL,
                AnalyticsPresenceEnd::UNCERTAIN => AnalyticsVisitEnd::UNCERTAIN,
            };
            yield $draft;
        }
    }

    /**
     * @param list<AnalyticsVisitFact> $facts Facts at one source moment
     * @param bool $present Whether this moment lies inside proven presence
     * @param list<AnalyticsVisitUnassignedFact> $unassigned Facts kept at session level
     * @return list<AnalyticsVisitFact> Activity eligible to supply membership evidence
     */
    private function activity(array $facts, bool $present, array &$unassigned): array
    {
        $activity = [];
        foreach ($facts as $fact) {
            if ($fact->isConnectionOpeningProven === null) {
                continue;
            }
            $action = $fact->kind === AnalyticsVisitEventKind::Action;
            $reason = match (true) {
                !$present || !$fact->isConnectionOpeningProven => AnalyticsVisitUnassignedReason::NO_PROVEN_PRESENCE,
                $action && $fact->hasActorConflict => AnalyticsVisitUnassignedReason::ACTOR_CONFLICT,
                $action && $fact->participant === null => AnalyticsVisitUnassignedReason::UNKNOWN_ACTOR,
                $action && $fact->actionKey === null => AnalyticsVisitUnassignedReason::MISSING_ACTION_KEY,
                default => null,
            };
            if ($reason !== null) {
                $unassigned[] = new AnalyticsVisitUnassignedFact($fact, $reason);
            }
            if ($reason === null || $reason === AnalyticsVisitUnassignedReason::MISSING_ACTION_KEY) {
                $activity[] = $fact;
            }
        }

        return $activity;
    }

    /**
     * @param list<AnalyticsVisitFact> $activity Activity in a continuous part without a transition at this moment
     * @param list<AnalyticsVisitUnassignedFact> $unassigned Attempts with incompatible evidence
     */
    private function recordActivity(
        array $activity,
        AnalyticsVisitDraft $draft,
        ?AnalyticsVisitParticipant $confirmed,
        array &$unassigned,
    ): void {
        foreach ($activity as $fact) {
            if ($fact->participant === null) {
                $draft->facts[] = $fact;
            } elseif ($confirmed === null) {
                $draft->observe($fact->participant, $fact->ts);
                if ($fact->actionKey !== null) {
                    $draft->pendingActions[] = $fact;
                }
            } elseif ($confirmed == $fact->participant) {
                if ($fact->actionKey !== null) {
                    $draft->facts[] = $fact;
                }
            } else {
                $this->retainAmbiguous($fact, $unassigned);
                $draft->disputeParticipant(localEvidenceTs: $fact->ts);
            }
        }
    }

    /**
     * Establishes the context before a lone sign-in when exactly one independently proven actor fits that side.
     *
     * @param list<AnalyticsVisitFact> $activity Activity at the sign-in moment on proven connections
     */
    private function observeBeforeSignIn(array $activity, AnalyticsVisitFact $signIn, AnalyticsVisitDraft $draft): void
    {
        foreach ($activity as $fact) {
            if ($fact->participant !== null && !$this->isSigningIn($fact->participant, $signIn)) {
                $draft->observe($fact->participant, $fact->ts);
            }
        }
    }

    private function isSigningIn(?AnalyticsVisitParticipant $participant, AnalyticsVisitFact $signIn): bool
    {
        return $participant?->kind === AnalyticsActionActorKind::Account && $participant->userId === $signIn->userId;
    }

    /**
     * @param list<AnalyticsVisitFact> $activity Activity sharing a moment with a confirmed cut
     * @param list<AnalyticsVisitUnassignedFact> $unassigned Activity without a unique side of the cut
     * @return ?AnalyticsVisitDraft Guest visit proven between a sign-out and sign-in in this millisecond
     */
    private function attributeTransition(
        array $activity,
        AnalyticsVisitIdentityChange $change,
        AnalyticsVisitDraft $departing,
        AnalyticsVisitDraft $arriving,
        array &$unassigned,
    ): ?AnalyticsVisitDraft {
        $before = $change->before;
        if (!$departing->participantUndecided) {
            $departing->participant = $before;
        }

        $between = null;
        $pageOwners = [];
        foreach ($activity as $fact) {
            if ($fact->participant === null) {
                continue;
            }
            $old = $before === null || $fact->participant == $before;
            $new = $fact->participant == $change->after;
            if ($old && !$new && $before !== null) {
                if ($fact->actionKey !== null) {
                    $departing->facts[] = $fact;
                }
                if ($fact->hasPageMatch) {
                    $pageOwners[$fact->pageKey] = $departing;
                }
            } elseif ($new && !$old) {
                if ($fact->actionKey !== null) {
                    $arriving->facts[] = $fact;
                }
            } elseif ($change->closing !== [] && $change->opening !== []
                && $fact->participant->kind === AnalyticsActionActorKind::Guest && $fact->actionKey !== null
            ) {
                $between ??= new AnalyticsVisitDraft($fact->ts, $departing->identityInterval, $fact->participant, $departing->incomplete);
                $between->facts[] = $fact;
                if ($fact->hasPageMatch) {
                    // A match with a departing attempt takes precedence even if that attempt sorts later.
                    $pageOwners[$fact->pageKey] ??= $between;
                }
            } else {
                $this->retainAmbiguous($fact, $unassigned);
            }
        }
        foreach ($activity as $fact) {
            if ($fact->viewNo === null) {
                continue;
            }
            if ($fact->isPageSessionOpening && isset($pageOwners[$fact->pageKey])) {
                $pageOwners[$fact->pageKey]->facts[] = $fact;
            } else {
                $this->retainAmbiguous($fact, $unassigned);
            }
        }
        if ($between !== null) {
            $between->endedByTs = $between->endedTs = $between->startedTs;
            $between->end = AnalyticsVisitEnd::IDENTITY_CHANGE;
        }

        return $between;
    }

    /**
     * @param list<AnalyticsVisitUnassignedFact> $unassigned Attempts whose participants could not be reconciled
     */
    private function settleActions(AnalyticsVisitDraft $draft, array &$unassigned): void
    {
        foreach ($draft->pendingActions as $fact) {
            if ($draft->participant === null || $fact->participant != $draft->participant) {
                $this->retainAmbiguous($fact, $unassigned);
            } else {
                $draft->facts[] = $fact;
            }
        }
        $draft->pendingActions = [];
    }

    /**
     * @param list<AnalyticsVisitUnassignedFact> $unassigned Facts without a unique visit
     */
    private function retainAmbiguous(AnalyticsVisitFact $fact, array &$unassigned): void
    {
        if ($fact->kind !== AnalyticsVisitEventKind::Action || $fact->actionKey !== null) {
            $unassigned[] = new AnalyticsVisitUnassignedFact($fact, AnalyticsVisitUnassignedReason::AMBIGUOUS_VISIT);
        }
    }

    /**
     * @param array<string, list<AnalyticsVisitFact>> $boundaries Effective boundaries at one moment
     * @param AnalyticsVisitUnassignedReason $reason Why their membership is unproven
     * @param list<AnalyticsVisitUnassignedFact> $unassigned Facts to carry into the result
     */
    private function retainBoundaries(array $boundaries, AnalyticsVisitUnassignedReason $reason, array &$unassigned): void
    {
        foreach ($boundaries as $copies) {
            foreach ($copies as $fact) {
                $unassigned[] = new AnalyticsVisitUnassignedFact($fact, $reason);
            }
        }
    }

    /**
     * Sweep the cuts before joining returns. A tab ending at a cut supplies no interval
     * on the arriving side. A point inside one context still records its origin.
     *
     * @param AnalyticsPresencePart $part Continuous presence
     * @param AnalyticsVisitDraft $draft One identity interval in this part
     * @param int $next First opening still ahead
     * @param array<int, AnalyticsPresenceSegment> $active Tabs reaching this interval
     */
    private function attachSegments(AnalyticsPresencePart $part, AnalyticsVisitDraft $draft, int &$next, array &$active): void
    {
        while (isset($part->segments[$next]) && $part->segments[$next]->startedTs <= $draft->lastPresentTs) {
            $active[] = $part->segments[$next++];
        }
        foreach ($active as $index => $segment) {
            $start = max($segment->startedTs, $draft->startedTs);
            $end = min($segment->lastPresentTs, $draft->lastPresentTs);
            $instantTab = $segment->startedTs === $segment->lastPresentTs
                && ($start > $draft->startedTs || $start === $part->startedTs)
                && ($end < $draft->lastPresentTs || $end === $part->lastPresentTs);
            $instantVisit = $draft->startedTs === $draft->lastPresentTs
                && $segment->startedTs < $start && $segment->lastPresentTs > $end;
            if ($start < $end || ($start === $end && ($instantTab || $instantVisit))) {
                $draft->segments[] = new AnalyticsPresenceSegment($segment->connectionId, $start, $end);
            }
            if ($segment->lastPresentTs <= $draft->lastPresentTs) {
                unset($active[$index]);
            }
        }
    }

    /**
     * @param list<AnalyticsVisitDraft> $drafts Visit parts in source time order
     * @param AnalyticsVisitDraft $draft Next proven part
     * @param ?AnalyticsPresenceBoundary $relation Null for a return inside the same presence span
     * @param bool $ambiguousGap Whether a boundary in the gap has unresolved identity context
     */
    private function append(
        array &$drafts,
        AnalyticsVisitDraft $draft,
        ?AnalyticsPresenceBoundary $relation,
        bool $ambiguousGap,
    ): void {
        $previous = $drafts[count($drafts) - 1] ?? null;
        if ($previous === null) {
            $drafts[] = $draft;
            return;
        }

        $sameInterval = $previous->identityInterval === $draft->identityInterval;
        $differentParticipants = $previous->participant !== null && $draft->participant !== null
            && $previous->participant != $draft->participant;
        $compatible = $sameInterval && !$differentParticipants;
        $disputedParticipant = $ambiguousGap || $previous->participantUndecided || $draft->participantUndecided;
        if ($relation === null && $compatible && !$disputedParticipant) {
            $previous->extend($draft);
            return;
        }

        if ($relation === AnalyticsPresenceBoundary::UNDECIDED && $sameInterval) {
            $relation = AnalyticsPresenceCalculator::boundaryAfter($previous->possibleIntervalEnd(), $draft->startedTs);
        }
        if ($compatible && ($relation === AnalyticsPresenceBoundary::UNDECIDED || ($relation === null && $disputedParticipant))) {
            $previous->hasUndecidedSuccessor = true;
            $draft->boundary = AnalyticsVisitBoundary::UNDECIDED;
        } else {
            $draft->boundary = AnalyticsVisitBoundary::SEPARATE;
            if ($previous->end === AnalyticsVisitEnd::PROVISIONAL) {
                $previous->end = AnalyticsVisitEnd::CLOSED;
            }
        }
        if ($compatible) {
            $draft->rememberEarlierEnd($previous->possibleIntervalEnd());
        }
        $drafts[] = $draft;
    }

    /**
     * @param list<AnalyticsVisitDraft> $drafts Proven membership in visit order
     * @param array<int, true> $transitions Source moments with confirmed cuts
     * @return array<int, list<AnalyticsVisitEvent>> Events by visit, with positions shared across the session
     */
    private function orderEvents(array $drafts, array $transitions): array
    {
        $byMoment = [];
        foreach ($drafts as $visit => $draft) {
            foreach ($draft->facts as $fact) {
                $byMoment[$fact->ts][$visit][] = $fact;
            }
        }
        ksort($byMoment);
        $events = [];
        $order = new AnalyticsVisitEventOrder();
        foreach ($byMoment as $ts => $byVisit) {
            foreach ($order->atMoment($byVisit, isset($transitions[$ts])) as $visit => $event) {
                $events[$visit][] = $event;
            }
        }

        return $events;
    }

    /**
     * @param list<AnalyticsVisitUnassignedFact> $unassigned Facts without proven visit membership
     * @return list<AnalyticsVisitUnassignedFact> Facts in source order with occurrences for unnamed tuples
     */
    private function orderUnassigned(array $unassigned): array
    {
        usort($unassigned, static fn (AnalyticsVisitUnassignedFact $a, AnalyticsVisitUnassignedFact $b): int =>
            AnalyticsVisitEventOrder::compareFacts($a->fact, $b->fact));
        $copies = [];
        foreach ($unassigned as $index => $entry) {
            $kind = $entry->fact->kind->value;
            $occurrence = $copies[$kind][$entry->sourceKey] ?? 0;
            $copies[$kind][$entry->sourceKey] = $occurrence + 1;
            if ($occurrence !== 0) {
                $unassigned[$index] = new AnalyticsVisitUnassignedFact($entry->fact, $entry->reason, $occurrence);
            }
        }

        return $unassigned;
    }

    /**
     * @param list<AnalyticsVisitEvent> $events Proven events in source time and position order
     */
    private function assemble(AnalyticsVisitDraft $draft, ?int $identityEndedTs, array $events): AnalyticsVisit
    {
        $disputed = $draft->participantUndecided || $draft->hasUndecidedSuccessor || $draft->boundary === AnalyticsVisitBoundary::UNDECIDED;
        $views = $disputed ? null : 0;
        $actions = $disputed ? null : 0;
        if (!$disputed) {
            foreach ($events as $event) {
                if ($event->fact->kind === AnalyticsVisitEventKind::Action) {
                    ++$actions;
                } elseif ($event->fact->viewNo !== null) {
                    ++$views;
                }
            }
        }

        $endedByTs = $draft->endedByTs;
        $end = $draft->end;
        if ($identityEndedTs !== null) {
            $endedByTs = min($endedByTs ?? $identityEndedTs, $identityEndedTs);
            $end = match ($end) {
                AnalyticsVisitEnd::LIVE => AnalyticsVisitEnd::UNCERTAIN,
                AnalyticsVisitEnd::PROVISIONAL => AnalyticsVisitEnd::CLOSED,
                default => $end,
            };
        }
        if ($end === AnalyticsVisitEnd::CLOSED && $draft->hasUndecidedSuccessor) {
            $end = AnalyticsVisitEnd::PROVISIONAL;
        }

        return new AnalyticsVisit(
            $draft->participant,
            $draft->startedTs,
            $draft->lastPresentTs,
            $endedByTs,
            $draft->endedTs,
            $end,
            $draft->boundary,
            $draft->hasUndecidedSuccessor,
            $draft->incomplete,
            $draft->participantUndecided,
            $views,
            $actions,
            $draft->segments,
            ...$events,
        );
    }
}
