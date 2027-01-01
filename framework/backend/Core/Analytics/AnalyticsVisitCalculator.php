<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Generator;
use Hilos\Core\Exception\InvalidArgumentException;
use WeakMap;

/** Calculates visits, activity membership and source event order for one browser session. */
final class AnalyticsVisitCalculator
{
    /** @param ?WeakMap<AnalyticsVisitFact, array{id: int, opened: int}> $actorSources Proven connections read alongside the visit facts */
    public function __construct(private readonly ?WeakMap $actorSources = null)
    {
    }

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
        $projectors = [];
        $disputePrefixes = [];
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
                    $identity->participant,
                    $adjacentParticipant,
                    $unassigned,
                    $transitions,
                );
                $nextSegment = 0;
                $active = [];
                $nextLoss = 0;
                $activeLosses = [];
                foreach ($parts as $draft) {
                    $this->attachSegments($part, $draft, $nextSegment, $active);
                    $this->dateLoss($part, $draft, $nextLoss, $activeLosses);
                    $this->append($drafts, $projectors, $disputePrefixes, $draft, $relation, $ambiguousGap);
                    $relation = AnalyticsPresenceBoundary::SEPARATE;
                    $ambiguousGap = false;
                }
                $relation = null;
            }
        }
        $this->readGap($groups, null, $identity, $drafts[count($drafts) - 1] ?? null, $unassigned);

        $events = $this->orderEvents($drafts, $transitions);
        $visits = [];
        $slices = [];
        $returns = [];
        $sequence = count($drafts);
        foreach ($drafts as $index => $draft) {
            $visit = $this->assemble($draft, $identity->ends[$draft->identityInterval] ?? null, $events[$index] ?? []);
            $visits[] = $visit;
            array_push($slices, ...$projectors[$index]->finish($visit));
            array_push($returns, ...$projectors[$index]->earlierReturns($sequence));
        }
        array_push($slices, ...$returns);

        return new AnalyticsVisitTimeline(
            $presence->browserSessionId,
            $presence->coveredThroughTs,
            $presence->incomplete,
            $this->orderUnassigned($unassigned),
            $slices,
            $disputePrefixes,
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
     * @param ?AnalyticsVisitParticipant $carried Earlier boundary context available as a fallback
     * @param ?AnalyticsVisitParticipant $inherited Proven participant of the adjacent compatible part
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
        ?AnalyticsVisitParticipant $inherited,
        array &$unassigned,
        array &$transitions,
    ): Generator {
        $carried = $inherited ?? $carried;
        $draft = new AnalyticsVisitDraft($part->startedTs, $identity->interval, $confirmed, $part->incomplete, $carried);
        $draft->confirmedReturnParticipant ??= $inherited;
        $hasCut = false;
        while ($groups->valid() && $groups->key() <= $part->lastPresentTs) {
            $ts = $groups->key();
            $facts = $groups->current();
            $groups->next();
            $identity->confirmSignOutThrough($ts);
            $boundaries = $identity->boundaries($facts);
            $activity = $this->activity($facts, true, $unassigned);
            if ($boundaries === []) {
                $this->recordActivity($activity, $draft, $confirmed, $unassigned, $part->earlierBounds);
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
                $draft->disputeParticipant($ts);
            }
            if ($change === null) {
                $identity->forgetParticipant();
                $draft->confirmedReturnParticipant = $confirmed = $carried = null;
                continue;
            }
            $identity->apply($change, $ts);
            $confirmed = $change->after;
            $carried = null;
            if (!$change->changesParticipant) {
                $draft->confirmParticipant($change->after, $ts);
                $draft->confirmedReturnParticipant = $change->after;
                $draft->retainReturnSignIn($change->after, $ts, $part->earlierBounds);
                array_push($draft->facts, ...$change->opening);
                $this->recordActivity($activity, $draft, $change->after, $unassigned, $part->earlierBounds);
                continue;
            }

            $arriving = new AnalyticsVisitDraft($ts, $identity->interval, $change->after, $part->incomplete);
            $guest = null;
            if (!$change->departureUndecided) {
                $draft->confirmParticipant($change->before, $ts);
                $guest = $this->attributeTransition($activity, $change, $draft, $arriving, $unassigned, $part);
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
     * @param AnalyticsVisitDraft $draft Accumulated evidence in the current identity interval
     * @param ?AnalyticsVisitParticipant $confirmed Context established by an identity boundary
     * @param list<AnalyticsVisitUnassignedFact> $unassigned Attempts with incompatible evidence
     * @param list<AnalyticsPresenceInterval> $earlierBounds Physical history before the join
     */
    private function recordActivity(
        array $activity,
        AnalyticsVisitDraft $draft,
        ?AnalyticsVisitParticipant $confirmed,
        array &$unassigned,
        array $earlierBounds,
    ): void {
        foreach ($activity as $fact) {
            if ($fact->participant === null) {
                $draft->facts[] = $fact;
                continue;
            }
            $source = $this->actorSources[$fact] ?? null;
            $sourceOpening = $source['opened'] ?? null;
            if ($confirmed === null) {
                $draft->observe($fact->participant, $fact->ts, $sourceOpening);
                if ($fact->actionKey !== null) {
                    $draft->pendingActions[] = $fact;
                }
            } elseif ($confirmed == $fact->participant) {
                if ($fact->actionKey !== null) {
                    $draft->facts[] = $fact;
                }
            } else {
                $this->retainAmbiguous($fact, $unassigned);
                $draft->disputeParticipant($fact->ts, localEvidence: true, connectionOpenedTs: $sourceOpening);
            }
            $draft->retainReturnParticipant($fact->participant, $fact->ts, $source, $earlierBounds);
        }
    }

    /**
     * Supplies context for resolving a lone sign-in from actors other than the signing-in account.
     * A separate return receives action evidence after the cut has decided its side.
     *
     * @param list<AnalyticsVisitFact> $activity Activity at the sign-in moment on proven connections
     * @param AnalyticsVisitFact $signIn Boundary being resolved
     * @param AnalyticsVisitDraft $draft Evidence for the departing side
     */
    private function observeBeforeSignIn(array $activity, AnalyticsVisitFact $signIn, AnalyticsVisitDraft $draft): void
    {
        foreach ($activity as $fact) {
            if ($fact->participant !== null && !$this->isSigningIn($fact->participant, $signIn)) {
                $draft->observe($fact->participant, $fact->ts, $this->actorSources[$fact]['opened'] ?? null);
            }
        }
    }

    private function isSigningIn(?AnalyticsVisitParticipant $participant, AnalyticsVisitFact $signIn): bool
    {
        return $participant?->kind === AnalyticsActionActorKind::Account && $participant->userId === $signIn->userId;
    }

    /**
     * @param list<AnalyticsVisitFact> $activity Activity sharing a moment with a confirmed cut
     * @param AnalyticsVisitIdentityChange $change Resolved participant boundary
     * @param AnalyticsVisitDraft $departing Part before the cut
     * @param AnalyticsVisitDraft $arriving Part starting at the cut
     * @param list<AnalyticsVisitUnassignedFact> $unassigned Activity without a unique side of the cut
     * @param AnalyticsPresencePart $part Presence with source intervals and the history before the join
     * @return ?AnalyticsVisitDraft Guest visit proven between a sign-out and sign-in in this millisecond
     */
    private function attributeTransition(
        array $activity,
        AnalyticsVisitIdentityChange $change,
        AnalyticsVisitDraft $departing,
        AnalyticsVisitDraft $arriving,
        array &$unassigned,
        AnalyticsPresencePart $part,
    ): ?AnalyticsVisitDraft {
        $before = $change->before;
        $between = null;
        $pageOwners = [];
        foreach ($activity as $fact) {
            if ($fact->participant === null) {
                continue;
            }
            $old = $before === null || $fact->participant == $before;
            $new = $fact->participant == $change->after;
            if ($old && !$new && $before !== null) {
                $source = $this->actorSources[$fact] ?? null;
                if ($source !== null && $source['opened'] < $fact->ts) {
                    $departing->retainReturnParticipant($fact->participant, $fact->ts, $source, $part->earlierBounds);
                }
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
     * Date losses and earlier physical ends on the cuts reached by their sources.
     * Presence on a separate return can establish an identity cut before the join.
     *
     * @param AnalyticsPresencePart $part Continuous presence with dated source losses
     * @param AnalyticsVisitDraft $draft One identity interval in this part
     * @param int $next First loss still ahead
     * @param array<int, array{source: AnalyticsPresenceSegment, opened: int, from: int, through: ?int}> $active Losses reaching this interval
     */
    private function dateLoss(AnalyticsPresencePart $part, AnalyticsVisitDraft $draft, int &$next, array &$active): void
    {
        while (isset($part->losses[$next]) && $part->losses[$next]['from'] <= $draft->lastPresentTs) {
            $active[] = $part->losses[$next++];
        }
        foreach ($active as $index => $loss) {
            ['source' => $source, 'opened' => $opened, 'through' => $through] = $loss;
            if ($through !== null && $through < $draft->startedTs) {
                unset($active[$index]);
                continue;
            }
            // An opening at the cut belongs to the arriving side. A bound there cannot reach past the cut.
            if (($opened === $draft->lastPresentTs && $draft->end === AnalyticsVisitEnd::IDENTITY_CHANGE)
                || ($through === $draft->startedTs && $source->startedTs < $through && $through < $draft->lastPresentTs)) {
                continue;
            }
            $draft->losses[] = $loss;
        }
        $cut = $draft->lastPresentTs;
        $opening = self::returnAt($part->earlierBounds, $draft->startedTs);
        $closing = $draft->end === AnalyticsVisitEnd::IDENTITY_CHANGE ? self::returnAt($part->earlierBounds, $cut) : null;
        if ($closing !== null && ($closing->returnTs <= $draft->startedTs || $closing->returnTs >= $cut)) {
            $closing = null;
        }
        $closedReturnUntil = null;
        foreach ($part->earlierBounds as $bounds) {
            if ($closing !== null && $bounds->returnTs === $closing->returnTs) {
                $closedReturnUntil = max($closedReturnUntil ?? $cut, $bounds->untilTs);
                if ($bounds->fromTs < $cut) {
                    $draft->earlierBounds[] = new AnalyticsPresenceInterval(
                        $bounds->fromTs, min($cut, $bounds->untilTs), $bounds->lastPresentTs, $bounds->endedByTs,
                        $bounds->closedTs, $bounds->returnTs, $bounds->undecided,
                    );
                }
                continue;
            }
            if ($bounds->untilTs <= $draft->startedTs || $bounds->fromTs >= $cut) {
                continue;
            }
            if ($bounds->returnTs !== null) {
                if ($bounds->returnTs > $draft->startedTs) {
                    $draft->earlierBounds[] = $bounds;
                    continue;
                }
                if ($bounds->returnTs !== $opening?->returnTs || $bounds->lastPresentTs === null) {
                    continue;
                }
                $bounds = new AnalyticsPresenceInterval(
                    $bounds->fromTs, $bounds->untilTs, $bounds->lastPresentTs, $bounds->endedByTs, $bounds->closedTs,
                );
            }
            // A cut in an unproven gap becomes effective only with the next proof.
            if ($bounds->lastPresentTs < $draft->startedTs) {
                if ($opening === null) {
                    $draft->arrivalTs = $bounds->untilTs;
                }
                continue;
            }
            if ($draft->lastPresentTs < $bounds->untilTs && $draft->end === AnalyticsVisitEnd::IDENTITY_CHANGE) {
                $draft->departureTs = $bounds->untilTs;
                if ($bounds->closedTs === null) {
                    $bounds = new AnalyticsPresenceInterval(
                        $bounds->fromTs, $bounds->untilTs, $bounds->lastPresentTs,
                        min($bounds->endedByTs ?? $draft->lastPresentTs, $draft->lastPresentTs), null,
                    );
                }
            }
            $draft->earlierBounds[] = $bounds;
        }
        if ($closedReturnUntil !== null) {
            $draft->earlierBounds[] = new AnalyticsPresenceInterval(
                $cut, $closedReturnUntil, $cut, $cut, $cut, $closing->returnTs, $closing->undecided,
            );
        }
    }

    /**
     * @param list<AnalyticsPresenceInterval> $bounds Historical presence before a later join
     * @param int $at Moment of an identity cut
     * @return ?AnalyticsPresenceInterval Separate return that proves presence at the cut
     */
    private static function returnAt(array $bounds, int $at): ?AnalyticsPresenceInterval
    {
        return array_find($bounds, static fn (AnalyticsPresenceInterval $interval): bool => $interval->returnTs !== null
            && ($interval->lastPresentTs === null || $interval->lastPresentTs === $at) && $interval->fromTs <= $at && $at < $interval->untilTs);
    }

    /**
     * @param list<AnalyticsVisitDraft> $drafts Visit parts in source time order
     * @param list<AnalyticsVisitSliceProjector> $projectors Cutoff evidence in the same order, independent of public visit numbers
     * @param array<int, int> $disputePrefixes Proven prefix by disputed suffix, both indexed by draft position
     * @param AnalyticsVisitDraft $draft Next proven part
     * @param ?AnalyticsPresenceBoundary $relation Null for a return inside the same presence span
     * @param bool $ambiguousGap Whether a boundary in the gap has unresolved identity context
     */
    private function append(
        array &$drafts,
        array &$projectors,
        array &$disputePrefixes,
        AnalyticsVisitDraft $draft,
        ?AnalyticsPresenceBoundary $relation,
        bool $ambiguousGap,
    ): void {
        $previous = $drafts[count($drafts) - 1] ?? null;
        if ($previous === null) {
            $drafts[] = $draft;
            $projectors[] = new AnalyticsVisitSliceProjector(count($drafts), $draft);
            return;
        }

        $sameInterval = $previous->identityInterval === $draft->identityInterval;
        $differentParticipants = $previous->participant !== null && $draft->participant !== null
            && $previous->participant != $draft->participant;
        $compatible = $sameInterval && !$differentParticipants;
        $disputedParticipant = $ambiguousGap || $previous->participantUndecided || $draft->participantUndecided;
        if ($relation === null && $compatible && !$disputedParticipant) {
            $projectors[array_key_last($projectors)]->resume($previous, $draft);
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
        $disputeFromTs = null;
        $disputeAfterSeparationTs = null;
        if ($relation === null && $compatible && !$ambiguousGap && !$previous->participantUndecided
            && $draft->localDisputeFromTs !== null && $draft->localDisputeFromTs > $draft->startedTs) {
            if ($previous->participant === null || $draft->participantBeforeDispute == $previous->participant) {
                $disputeFromTs = $draft->localDisputeFromTs;
                $disputePrefixes[count($drafts)] = count($drafts) - 1;
                $projectors[array_key_last($projectors)]->resume($previous, $draft, $disputeFromTs);
            } elseif ($draft->participantBeforeDispute !== null) {
                $disputeAfterSeparationTs = $draft->localDisputeFromTs;
            }
        }
        // A different local actor can settle an otherwise undecided return after the opening.
        $separateFromTs = $sameInterval && $differentParticipants && $relation === AnalyticsPresenceBoundary::UNDECIDED
            ? array_key_last($draft->participantChanges)
            : null;
        $drafts[] = $draft;
        $projectors[] = new AnalyticsVisitSliceProjector(count($drafts), $draft, $separateFromTs, $disputeFromTs, $disputeAfterSeparationTs);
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
