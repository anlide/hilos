<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Hilos\Core\Exception\ValidationException;
use Hilos\Database\View\Item\AnalyticsVisitSnapshot;
use Hilos\Hilos;
use Hilos\HilosException;

/** Prior evidence for one connected group. A local sequence is meaningful only inside its own snapshot. */
final class AnalyticsVisitSliceBasis
{
    /** @var array<int, array<int, list<AnalyticsVisitSlice>>> States by old browser session and local sequence */
    private array $histories = [];

    /** @var array<int, array<int, array{AnalyticsVisitStoredPlan, ?AnalyticsVisitSlice}>> Records and deferred opening witnesses by series */
    private array $visits = [];

    /** @var array<int, array<string, int>> Published source occurrences and their original times by visit number */
    private array $eventTimes = [];

    /** @var array<int, array<int, list<AnalyticsPresenceSegment>>> Connection evidence accounting for a stored dispute */
    private array $held = [];

    /** @var array<int, array<int, list<AnalyticsVisitSlice>>> Surviving ends awaiting confirmation on a unique reconstructed opening */
    private array $survivingEnds = [];

    /**
     * @param array<AnalyticsVisitHoldPlan> $holds Published witnesses in storage order
     * @param int $sequence Last local sequence already used by the numbered visits
     * @return array<int, list<AnalyticsVisitSlice>> Connection evidence and gaps by held number
     */
    public static function projectHolds(array $holds, int $sequence): array
    {
        $presence = [];
        foreach ($holds as $hold) {
            if ($hold->evidence instanceof AnalyticsPresenceSegment) {
                $number = $hold->visitNo;
                $start = $hold->evidence->startedTs;
                $presence[$number][$start] = max($presence[$number][$start] ?? $start, $hold->evidence->lastPresentTs);
            }
        }

        $histories = [];
        foreach ($presence as $number => $through) {
            $histories[$number] = self::heldSlices($through, ++$sequence);
        }
        return $histories;
    }

    /**
     * With a matching count, locate ordinary candidates by opening. For a single
     * candidate, keep the selected witness with the record. Reconciliation checks
     * the witness if the fresh calculation still relies on the association.
     *
     * @param AnalyticsVisitSnapshot $version Visible predecessor in the calculation snapshot
     * @param array<int, AnalyticsVisitStoredPlan> $visits Numbered evidence by record id
     * @param list<AnalyticsVisitHoldPlan> $holds Held witnesses from the same predecessor
     * @param array<int, array<string, int>> $eventTimes Published source times by number and exact event key
     * @throws HilosException When the old intervals, records or witnesses cannot be read
     * @throws ValidationException When damaged interval evidence cannot be interpreted
     */
    public function remember(AnalyticsVisitSnapshot $version, array $visits, array $holds, array $eventTimes): void
    {
        ksort($visits);
        $session = $version->browserSessionId;
        $series = [];
        $held = self::projectHolds($holds, count($visits));
        $heldSequences = [];
        $count = 0;
        if ($version->cubeSliceCount !== null) {
            foreach (Hilos::$db->analyticsVisitSlices->forSnapshot($version->id) as $row) {
                ++$count;
                $series[$row->visitSeq][] = new AnalyticsVisitSlice(
                    $row->visitSeq, $row->startedTs, $row->validFromTs, $row->validUntilTs, $row->participantGroup,
                    $row->endKind, $row->endedTs, $row->lastPresentTs, $row->endedByTs, $row->incomplete,
                );
            }
        }
        if ($version->cubeSliceCount === null || $count !== $version->cubeSliceCount) {
            $stored = $series;
            $series = [];
            foreach ($visits as $visit) {
                $seq = count($series) + 1;
                $series[$seq] = $visit->slices($seq);
                $this->visits[$session][$seq] = [$visit, null];
            }
            foreach ($held as $number => $states) {
                $seq = $states[0]->visitSeq;
                $series[$seq] = $states;
                $heldSequences[$number] = $seq;
            }
            if ($version->cubeSliceCount !== null) {
                $this->survivingEnds[$session] = self::recoverIntervals($stored, $series, $heldSequences);
                $heldSequences = self::confirmedHolds($held, $series);
                if ($series === [] && $version->cubeSliceCount > 0) {
                    throw new ValidationException('A damaged visit slice count has no recoverable evidence.');
                }
            }
        } else {
            $openings = [];
            foreach ($series as $seq => $states) {
                foreach ($states as $state) {
                    if ($state->endKind !== AnalyticsVisitSlice::UNDECIDED) {
                        // Keep each candidate and prefer a consistent opening witness for comparisons.
                        if (!isset($openings[$state->startedTs][$seq]) || self::hasConsistentBounds($state, null)) {
                            $openings[$state->startedTs][$seq] = $state;
                        }
                    }
                }
            }
            foreach ($visits as $visit) {
                $opening = $visit->record->startedTs;
                $candidates = $openings[$opening] ?? [];
                if (count($candidates) === 1) {
                    $seq = array_key_first($candidates);
                    $this->visits[$session][$seq] = [$visit, $candidates[$seq]];
                    continue;
                }
                foreach ($candidates as $witness) {
                    self::checkSurvivingBounds($witness, null);
                }
                $sequences = array_keys($candidates);
                $tails = [];
                foreach ($sequences as $seq) {
                    $last = array_key_last($series[$seq]);
                    $tail = $series[$seq][$last];
                    self::checkSurvivingBounds($tail, $series[$seq][$last - 1] ?? null);
                    if ($tail->validUntilTs === null && $tail->endedTs === $visit->record->endedTs
                        && ($tail->lastPresentTs === null || $tail->lastPresentTs === $visit->record->lastPresentTs)) {
                        $tails[] = $seq;
                    }
                }
                if (count($tails) !== 1) {
                    continue;
                }
                $main = $tails[0];
                $this->visits[$session][$main] = [$visit, null];
                self::checkSurvivingBounds($series[$main][0], null);
                foreach ($sequences as $seq) {
                    if ($seq === $main) {
                        continue;
                    }
                    $tail = $series[$seq][array_key_last($series[$seq])];
                    self::checkSurvivingBounds($series[$seq][0], null);
                    if ($series[$seq][0]->validFromTs === $opening && $tail->endKind === AnalyticsVisitSlice::OPEN
                        && $tail->validUntilTs === $series[$main][0]->validFromTs) {
                        $this->visits[$session][$seq] = [$visit, null];
                    }
                }
            }
            $heldSequences = self::confirmedHolds($held, $series);
        }
        foreach ($holds as $hold) {
            $seq = $heldSequences[$hold->visitNo] ?? null;
            if ($seq !== null && $hold->evidence instanceof AnalyticsPresenceSegment) {
                $this->held[$session][$seq][] = $hold->evidence;
            }
        }
        $this->histories[$session] = $series;
        $this->eventTimes += $eventTimes;
    }

    /**
     * A complete shape locates a candidate. The witness dates must also select
     * that series without a competing disputed observation, including surviving tails.
     *
     * @param array<int, list<AnalyticsVisitSlice>> $held Reconstruction from holds by visit number
     * @param array<int, list<AnalyticsVisitSlice>> $series Stored histories by sequence
     * @return array<int, int> Confirmed sequence by held number
     * @throws ValidationException When a competing disputed state has contradictory bounds
     */
    private static function confirmedHolds(array $held, array $series): array
    {
        if ($held === []) {
            return [];
        }

        $shapes = [];
        $dates = [];
        foreach ($series as $seq => $states) {
            if (self::isDispute($states)) {
                $shapes[self::stateKey($states)][] = $seq;
            }
            foreach ($states as $index => $state) {
                if ($state->endKind === AnalyticsVisitSlice::UNDECIDED) {
                    self::checkSurvivingBounds($state, $states[$index - 1] ?? null);
                    $dates[$state->startedTs][$seq] = true;
                    if ($state->lastPresentTs !== null) {
                        $dates[$state->lastPresentTs][$seq] = true;
                    }
                }
            }
        }
        $candidates = [];
        foreach ($held as $number => $states) {
            $matches = $shapes[self::stateKey($states)] ?? [];
            if (count($matches) !== 1) {
                continue;
            }
            foreach ($states as $state) {
                if (count($dates[$state->startedTs]) !== 1
                    || ($state->lastPresentTs !== null && count($dates[$state->lastPresentTs]) !== 1)) {
                    continue 2;
                }
            }
            $candidates[$matches[0]][] = $number;
        }
        $confirmed = [];
        foreach ($candidates as $seq => $numbers) {
            if (count($numbers) === 1) {
                $confirmed[$numbers[0]] = $seq;
            }
        }
        return $confirmed;
    }

    /**
     * Recover dated evidence in a damaged version. Matching states can fill a hole in a
     * disputed history. A dated group or loss needs an independently supported ordinary interval.
     *
     * @param array<int, list<AnalyticsVisitSlice>> $stored Surviving rows by old sequence
     * @param array<int, list<AnalyticsVisitSlice>> $series Independently reconstructed histories
     * @param array<int, int> $heldSequences Reconstructed sequence by held number
     * @return array<int, list<AnalyticsVisitSlice>> Earlier ends inside reconstructed presence by candidate sequence
     * @throws ValidationException When a surviving boundary is contradictory
     */
    private static function recoverIntervals(array $stored, array &$series, array $heldSequences): array
    {
        $ends = [];
        $known = [];
        $held = array_fill_keys($heldSequences, true);
        $openings = [];
        foreach ($series as $seq => $states) {
            if (!isset($held[$seq])) {
                $openings[$states[0]->startedTs][] = $seq;
            }
            foreach ($states as $state) {
                $known[self::stateKey([$state])][$seq] = true;
            }
        }
        $oldOpenings = [];
        foreach ($stored as $seq => $states) {
            foreach ($states as $index => $state) {
                self::checkSurvivingBounds($state, $states[$index - 1] ?? null);
                if ($state->endKind !== AnalyticsVisitSlice::UNDECIDED) {
                    $oldOpenings[$state->startedTs][$seq] = true;
                }
            }
        }

        $observations = [];
        $matches = [];
        $sources = [];
        $groups = [];
        $losses = [];
        foreach ($stored as $seq => $states) {
            foreach ($states as $state) {
                $key = self::stateKey([$state]);
                $candidates = $openings[$state->startedTs] ?? [];
                $unique = count($oldOpenings[$state->startedTs] ?? []) === 1 && count($candidates) === 1;
                if ($state->endKind === AnalyticsVisitSlice::UNDECIDED) {
                    foreach ($known[$key] ?? [] as $source => $_) {
                        $matches[$seq][$source] = true;
                        $sources[$source][$seq] = true;
                    }
                } elseif ($unique && $state->validUntilTs !== null && $state->endKind !== AnalyticsVisitSlice::OPEN
                    && self::supportsInterval($series[$candidates[0]], $state, insideOpen: true)) {
                    // A final anchor can span a historical end. Wait for the matched
                    // projection before deciding whether that end is a separate dispute.
                    $ends[$candidates[0]][] = $state;
                    continue;
                } elseif (self::hasDatedGroup($state) || self::hasDatedLoss($state)) {
                    if ($unique && self::supportsInterval($series[$candidates[0]], $state)) {
                        $candidate = $candidates[0];
                        if (self::hasDatedGroup($state)) {
                            $groups[$candidate][] = $state;
                        }
                        if (self::hasDatedLoss($state)) {
                            $losses[$candidate][] = $state;
                        }
                        continue;
                    }
                } elseif (!$state->incomplete || isset($known[$key])) {
                    continue;
                }
                $observations[$seq][] = self::disputed($state);
            }
        }
        foreach (array_keys($groups + $losses) as $seq) {
            $series[$seq] = self::combine($series[$seq], $groups[$seq] ?? [], $losses[$seq] ?? []);
        }
        foreach ($observations as $seq => $states) {
            $candidates = $matches[$seq] ?? [];
            $source = count($candidates) === 1 ? array_key_first($candidates) : null;
            if ($source === null || !isset($held[$source]) || count($sources[$source]) !== 1) {
                $series[] = $states;
                continue;
            }

            $recovered = $series[$source];
            $remaining = $states;
            $cuts = array_map(static fn (AnalyticsVisitSlice $state): array => [$state->validFromTs, $state->validUntilTs], $states);
            foreach ($recovered as $state) {
                foreach (self::subtract($state->validFromTs, $state->validUntilTs, $cuts) as [$from, $until]) {
                    $remaining[] = self::slice($state, $from, $until);
                }
            }
            usort($remaining, static fn (AnalyticsVisitSlice $a, AnalyticsVisitSlice $b): int => $a->validFromTs <=> $b->validFromTs);
            $series[$source] = $remaining;
        }
        return $ends;
    }

    /**
     * @param AnalyticsVisitSlice $state Surviving evidence in validity order
     * @param ?AnalyticsVisitSlice $previous Previous surviving row in the same sequence
     * @throws ValidationException When the validity, end kind or end bounds disagree
     */
    private static function checkSurvivingBounds(AnalyticsVisitSlice $state, ?AnalyticsVisitSlice $previous): void
    {
        if (!self::hasConsistentBounds($state, $previous)) {
            throw new ValidationException('Prior visit evidence has contradictory interval boundaries.');
        }
    }

    /**
     * @param AnalyticsVisitSlice $state Stored state being compared
     * @param ?AnalyticsVisitSlice $previous Previous row when the validity order is used
     * @return bool Whether the state has consistent validity and end fields
     */
    private static function hasConsistentBounds(AnalyticsVisitSlice $state, ?AnalyticsVisitSlice $previous): bool
    {
        $exact = $state->endedTs;
        $lower = $state->lastPresentTs;
        $upper = $state->endedByTs;
        $validEnd = match ($state->endKind) {
            AnalyticsVisitSlice::OPEN => $exact === null && $lower === null && $upper === null,
            AnalyticsVisitSlice::CLOSED => $exact !== null,
            AnalyticsVisitSlice::UNCERTAIN => $exact === null && $lower !== null,
            AnalyticsVisitSlice::UNDECIDED => true,
            default => false,
        };
        return $validEnd && $state->startedTs <= $state->validFromTs
            && ($state->validUntilTs === null || $state->validFromTs < $state->validUntilTs)
            && ($previous === null || ($previous->validUntilTs !== null && $previous->validUntilTs <= $state->validFromTs))
            && ($lower === null || ($lower >= $state->startedTs && $lower <= $state->validFromTs))
            && ($upper === null || $upper >= ($lower ?? $state->startedTs))
            && ($exact === null || ($exact >= ($lower ?? $state->startedTs) && $exact <= $state->validFromTs
                && ($upper === null || $exact <= $upper)));
    }

    /**
     * @param list<AnalyticsVisitSlice> $rows One reconstructed contribution in validity order
     * @param AnalyticsVisitSlice $state Earlier dated evidence on the same unique ordinary opening
     * @param bool $insideOpen Check for an earlier end within a reconstructed continuous clip
     * @param bool $exact Require agreement on the dated group and incomplete flag too
     * @param ?int $matchedOpening Fresh opening when a covered return has extended to the left
     * @param bool $refineGroup Allow independently known group on an otherwise compatible unknown interval
     * @return bool Whether contiguous compatible states support the entire surviving interval
     */
    private static function supportsInterval(
        array $rows, AnalyticsVisitSlice $state, bool $insideOpen = false, bool $exact = false,
        ?int $matchedOpening = null, bool $refineGroup = false,
    ): bool {
        $from = $state->validFromTs;
        $opening = $matchedOpening ?? $state->startedTs;
        foreach ($rows as $row) {
            if ($row->validUntilTs !== null && $row->validUntilTs <= $from) {
                continue;
            }
            if ($row->validFromTs > $from || $row->startedTs !== $opening) {
                return false;
            }
            if ($insideOpen) {
                if ($row->endKind !== AnalyticsVisitSlice::OPEN) {
                    return false;
                }
            } elseif ($row->endKind !== $state->endKind || $row->endedTs !== $state->endedTs
                || $row->lastPresentTs !== $state->lastPresentTs || $row->endedByTs !== $state->endedByTs) {
                return false;
            }
            if ($exact && $row->incomplete !== $state->incomplete) {
                return false;
            }
            $compatibleGroup = $row->participantGroup === $state->participantGroup
                || ($state->participantGroup === AnalyticsVisitSlice::UNKNOWN && ($refineGroup || (!$exact && self::hasDatedLoss($state))))
                || (!$exact && self::takesEarlierEvidence($row));
            if (!$compatibleGroup) {
                return false;
            }
            if ($row->validUntilTs === null || ($state->validUntilTs !== null && $row->validUntilTs >= $state->validUntilTs)) {
                return true;
            }
            $from = $row->validUntilTs;
        }
        return false;
    }

    /**
     * @param AnalyticsVisitGroup $group Survivors and absorbed sessions in this reading
     * @param array<int, AnalyticsVisitTimeline> $timelines New calculations by surviving session
     * @param AnalyticsVisitNumberMatcher $matcher Witness links for the entire group, including retired numbers
     * @param array<int, ?int> $numbers Definite parts, including parts that will receive a new number
     * @return array<int, list<AnalyticsVisitSlice>> Reconciled states by surviving session
     * @throws HilosException When a published record or anchor cannot be read
     * @throws ValidationException When prior evidence used by the calculation has contradictory boundaries
     */
    public function reconcile(AnalyticsVisitGroup $group, array $timelines, AnalyticsVisitNumberMatcher $matcher, array $numbers): array
    {
        if ($this->histories === []) {
            return array_map(static fn (AnalyticsVisitTimeline $timeline): array => $timeline->slices, $timelines);
        }

        $current = [];
        $destinations = [];
        $partSessions = [];
        $segments = [];
        $related = [];
        $events = [];
        $proofEvents = [];
        $predecessors = [];
        $disputePrefixes = [];
        $position = 0;
        $returns = [];
        $joined = [];
        $unlinked = [];
        foreach ($timelines as $session => $timeline) {
            $series = [];
            foreach ($timeline->slices as $slice) {
                $series[$slice->visitSeq][] = $slice;
            }
            $ordinary = [];
            $firstPart = $position;
            foreach ($timeline->disputePrefixes as $suffix => $prefix) {
                $disputePrefixes[$firstPart + $suffix] = $firstPart + $prefix;
            }
            foreach ($timeline as $index => $visit) {
                $states = $series[$index + 1] ?? [];
                $ordinary[$index + 1] = $states;
                $part = $position++;
                if ($states === []) {
                    continue;
                }
                $current[$part] = $states;
                $destinations[$session][] = $part;
                $partSessions[$part] = $session;
                foreach ($visit->segments as $segment) {
                    $segments[$segment->connectionId][$part] = $segment;
                }
                foreach ($visit as $event) {
                    $key = AnalyticsVisitNumberMatcher::eventKey($event);
                    $events[$part][$key] = $event->fact->ts;
                    $proof = match ($event->fact->kind) {
                        AnalyticsVisitEventKind::PageOpen, AnalyticsVisitEventKind::PageUpdate => null,
                        AnalyticsVisitEventKind::Action => match ($event->fact->participant?->kind) {
                            null => null,
                            AnalyticsActionActorKind::Guest => AnalyticsVisitSlice::GUEST,
                            default => AnalyticsVisitSlice::SIGNED_IN,
                        },
                        default => AnalyticsVisitSlice::SIGNED_IN,
                    };
                    if ($proof !== null) {
                        $proofEvents[$part][$key] = $proof;
                    }
                }
                foreach ($matcher->predecessors($part) as $number) {
                    $related[$number][$part] = true;
                    $predecessors[$part][$number] = true;
                }
                foreach ($matcher->holds($part) as $hold) {
                    $related[$hold->visitNo][$part] = true;
                    $predecessors[$part][$hold->visitNo] = true;
                }
            }
            $returns[$session] = array_diff_key($series, $ordinary);
            if ($returns[$session] !== []) {
                $unlinked[$session] = array_diff_key(
                    $this->histories[$session] ?? [], $this->visits[$session] ?? [], $this->held[$session] ?? [],
                );
                $joined[$session] = self::joinedDisputes($unlinked[$session], $ordinary, $returns[$session]);
            }
        }

        $past = [];
        $prefixes = [];
        $overlays = [];
        $freshJoins = [];
        foreach ($this->histories as $session => $series) {
            $target = $group->absorbed[$session] ?? $session;
            $unlinked[$session] ??= array_diff_key($series, $this->visits[$session] ?? [], $this->held[$session] ?? []);
            $accounted = $joined[$session] ?? [];
            $ambiguous = [];
            // Resolve matched joins before releasing their separate histories.
            foreach (array_diff_key($series, $unlinked[$session]) + $unlinked[$session] as $seq => $states) {
                [$priorVisit, $openingWitness] = $this->visits[$session][$seq] ?? [null, null];
                $held = $this->held[$session][$seq] ?? [];
                $attachesTo = null;
                if (isset($accounted[$seq])) {
                    continue;
                }
                $ends = $this->survivingEnds[$session][$seq] ?? [];
                $parts = $priorVisit === null ? [] : ($related[$priorVisit->visitNo] ?? []);
                // An anonymous opening point cannot retain a number. Its own connection
                // can still identify a unique extension of the same physical bounds.
                if ($parts === [] && $priorVisit !== null && count($priorVisit->anchors) === 1
                    && $priorVisit->record->endedTs === null && $priorVisit->record->endedByTs !== null) {
                    $anchor = $priorVisit->anchors[0];
                    if ($anchor->startedTs !== null && $anchor->startedTs === $anchor->lastPresentTs) {
                        foreach ($segments[$anchor->connectionId] ?? [] as $part => $clip) {
                            if (!isset($predecessors[$part]) && $clip->startedTs === $anchor->startedTs && $clip->lastPresentTs > $clip->startedTs) {
                                $parts[$part] = true;
                            }
                        }
                    }
                }
                if ($held !== []) {
                    [$states, $attachesTo] = self::unreplacedDispute($states, $held, $segments, $current);
                } elseif ($priorVisit !== null && $parts !== []) {
                    $links = self::ordinaryLinks(
                        $priorVisit, $parts, $segments, $events, $this->eventTimes[$priorVisit->visitNo] ?? [], $proofEvents,
                    );
                    $join = self::linkedDisputedJoin($priorVisit, $links, $disputePrefixes, $predecessors);
                    $reproduced = [];
                    $reproducedParts = [];
                    if ($join !== null) {
                        [$prefix, $suffix] = $join;
                        $joinedStates = [...$current[$prefix], ...$current[$suffix]];
                        $cut = $current[$suffix][0]->validFromTs;
                        [$reproduced, $reproducedParts] = self::reproducedJoinStates($states, $joinedStates, $cut);
                        [$reproducedEnds] = self::reproducedJoinStates($ends, $joinedStates, $cut);
                        $ends = array_diff_key($ends, $reproducedEnds);
                        if (count($reproduced) === count($states) && $ends === []) {
                            continue;
                        }
                    }
                    $whole = array_filter($links, static fn (array $link): bool => $link['whole']);
                    $only = count($links) === 1 ? array_key_first($whole) : null;
                    if ($only !== null && count($predecessors[$only] ?? []) > 1) {
                        $only = null;
                    }
                    if ($only !== null) {
                        $destination = $partSessions[$only];
                        if ($unlinked[$session] !== [] && $returns[$destination] !== []) {
                            [$current[$only], $freshJoins[$only]] = self::retainJoiningProof(
                                $current[$only], $states, array_diff_key($unlinked[$session], $accounted), $returns[$destination],
                                $links[$only]['clips'], $links[$only]['points'], $openingWitness, $accounted, $ambiguous,
                            );
                        }
                        $current[$only] = self::retainLowerBounds(
                            $current[$only], $states, $openingWitness, freshJoins: $freshJoins[$only] ?? [],
                        );
                        if ($ends !== []) {
                            $current[$only] = self::retainLowerBounds($current[$only], $ends, null, recovered: true);
                        }
                        foreach ($ends as $index => $end) {
                            if (self::supportsInterval($current[$only], $end, exact: true)) {
                                unset($ends[$index]);
                            }
                        }
                    }
                    $sessions = array_unique(array_intersect_key($partSessions, $links));
                    $destination = count($sessions) === 1 ? reset($sessions) : $target;
                    $returns[$destination] ??= [];
                    [$states, $attachesTo] = self::unreplacedOrdinary(
                        $states, $links, $current, $returns[$destination], $overlays, $only, $priorVisit, $openingWitness, $reproduced,
                        $reproducedParts,
                    );
                    if ($reproducedParts !== []) {
                        $cuts = array_merge(...array_values($reproducedParts));
                        $residual = [];
                        foreach ($states as $state) {
                            foreach (self::subtract($state->validFromTs, $state->validUntilTs, $cuts) as [$from, $until]) {
                                $residual[] = self::slice($state, $from, $until);
                            }
                        }
                        $states = $residual;
                    }
                    foreach ($links as $part => $link) {
                        if (array_key_exists($part, $numbers) && (count($predecessors[$part] ?? []) > 1
                            || ($numbers[$part] === $priorVisit->visitNo && !$link['whole'] && $link['clips'] !== []))) {
                            $states = array_map(self::disputed(...), $states);
                            $attachesTo = null;
                            break;
                        }
                    }
                } else {
                    $states = self::withoutOrdinaryLinks(
                        $states, $priorVisit, $timelines[$target]->slices[0]->startedTs ?? null, isset($ambiguous[$seq]),
                    );
                }
                if ($ends !== []) {
                    $past[$target][] = [array_map(self::disputed(...), $ends), false];
                }
                if ($states === []) {
                    continue;
                }
                if ($attachesTo !== null) {
                    $prefixes[$attachesTo][] = [$target, $states];
                } else {
                    $past[$target][] = [$states, $priorVisit === null && $held === []];
                }
            }
        }

        foreach ($current as $part => $states) {
            // A rejected join cannot supply group or loss to a range filled by other sources.
            if (($freshJoins[$part] ?? []) !== []) {
                foreach ($overlays[$part] ?? [] as $kind => $earlier) {
                    $overlays[$part][$kind] = [];
                    foreach ($earlier as $proof) {
                        foreach (self::subtract($proof->validFromTs, $proof->validUntilTs, $freshJoins[$part]) as [$from, $until]) {
                            $overlays[$part][$kind][] = self::slice($proof, $from, $until);
                        }
                    }
                }
            }
            $current[$part] = self::combine($states, $overlays[$part]['group'] ?? [], $overlays[$part]['loss'] ?? []);
            $prefix = $prefixes[$part] ?? [];
            if (count($prefix) === 1) {
                $current[$part] = [...$prefix[0][1], ...$current[$part]];
            } else {
                foreach ($prefix as [$session, $states]) {
                    $past[$session][] = [$states, false];
                }
            }
        }

        $result = [];
        foreach ($timelines as $session => $timeline) {
            $previous = $past[$session] ?? [];
            usort($previous, static fn (array $a, array $b): int => $a[0][0]->validFromTs <=> $b[0][0]->validFromTs);
            $fresh = [];
            foreach ($destinations[$session] ?? [] as $part) {
                $fresh[$part] = $current[$part];
            }
            $result[$session] = self::numberStates($previous, $fresh, $numbers, $returns[$session]);
        }
        return $result;
    }

    /**
     * A later maximum can erase the source point that ended a previous close.
     * Keep a higher published lower bound until fresh evidence overtakes it.
     * Continuous presence and a new return take precedence at their own dates.
     *
     * @param list<AnalyticsVisitSlice> $fresh States with a unique whole link
     * @param list<AnalyticsVisitSlice> $old Previous contribution with the same anchors
     * @param ?AnalyticsVisitSlice $witness Opening used to identify the contribution
     * @param bool $recovered Require the surviving row to agree in group and fit within one fresh state before using it
     * @param list<array{int, int}> $freshJoins Ranges filled with fresh evidence after old join support ended
     * @return list<AnalyticsVisitSlice> Fresh states with earlier proven end changes
     * @throws ValidationException When a used witness has contradictory boundaries
     */
    private static function retainLowerBounds(
        array $fresh, array $old, ?AnalyticsVisitSlice $witness, bool $recovered = false, array $freshJoins = [],
    ): array {
        $states = [];
        $cursor = 0;
        foreach ($fresh as $row) {
            $lower = $row->endedTs ?? $row->lastPresentTs;
            if ($lower === null || $row->validUntilTs === null || $row->endKind === AnalyticsVisitSlice::UNDECIDED) {
                $states[] = $row;
                continue;
            }
            $from = $row->validFromTs;
            while (isset($old[$cursor]) && $old[$cursor]->validUntilTs !== null && $old[$cursor]->validUntilTs <= $from) {
                ++$cursor;
            }
            for ($i = $cursor; isset($old[$i]) && $old[$i]->validFromTs < $row->validUntilTs; ++$i) {
                $prior = $old[$i];
                if ($prior->endKind !== AnalyticsVisitSlice::UNCERTAIN || $prior->startedTs !== $row->startedTs
                    || $prior->lastPresentTs === null || $prior->lastPresentTs <= $lower) {
                    continue;
                }
                if ($recovered && ($prior->participantGroup !== $row->participantGroup
                    || $prior->validFromTs < $from || $prior->validUntilTs > $row->validUntilTs)) {
                    continue;
                }
                self::checkSurvivingBounds($prior, $old[$i - 1] ?? null);
                if ($witness !== null) {
                    self::checkSurvivingBounds($witness, null);
                }
                $first = max($from, $prior->validFromTs);
                $last = min($prior->validUntilTs ?? $row->validUntilTs, $row->validUntilTs);
                foreach (self::subtract($first, $last, $freshJoins) as [$start, $until]) {
                    if ($from < $start) {
                        $states[] = self::slice($row, $from, $start);
                    }
                    $states[] = new AnalyticsVisitSlice(
                        $row->visitSeq, $row->startedTs, $start, $until, $row->participantGroup,
                        AnalyticsVisitSlice::UNCERTAIN, null, $prior->lastPresentTs, $prior->endedByTs, true,
                    );
                    $from = $until;
                }
            }
            if ($from < $row->validUntilTs) {
                $states[] = self::slice($row, $from, $row->validUntilTs);
            }
        }
        return $states;
    }

    /**
     * Covered return histories and the matched record must agree on both sides of
     * an earlier join before its date and all of its exclusive edges can move together.
     * At an unchanged join a shared source clip or opening point can confirm a dated group refinement.
     *
     * @param list<AnalyticsVisitSlice> $fresh Newly dated states of the matched ordinary visit
     * @param list<AnalyticsVisitSlice> $old Published states of that visit
     * @param array<int, list<AnalyticsVisitSlice>> $unlinked Published series without a record or holds
     * @param array<int, list<AnalyticsVisitSlice>> $returns Separate contributions in the new projection
     * @param array<int, array{int, int}> $clips Covered clips of the unique predecessor
     * @param array<int, array{int, int}> $points Shared opening points by prior anchor position
     * @param ?AnalyticsVisitSlice $witness Opening used to identify the contribution
     * @param array<int, true> $accounted Old series consumed by a retained join
     * @param array<int, true> $ambiguous Old series with competing or incompatible return matches
     * @return array{list<AnalyticsVisitSlice>, list<array{int, int}>} Matched visit and ranges that used fresh evidence in place of old joins
     * @throws ValidationException When used prior evidence has contradictory boundaries
     */
    private static function retainJoiningProof(
        array $fresh, array $old, array $unlinked, array &$returns, array $clips, array $points,
        ?AnalyticsVisitSlice $witness, array &$accounted, array &$ambiguous,
    ): array {
        $publishedReturns = [];
        foreach ($unlinked as $sequence => $states) {
            $edge = $states[array_key_last($states)]->validUntilTs;
            if ($edge !== null) {
                $publishedReturns[$edge][$sequence] = $states;
            }
        }
        foreach ($fresh as $index => $after) {
            $before = $fresh[$index - 1] ?? null;
            if ($before === null || $before->validUntilTs !== $after->validFromTs
                || !in_array($before->endKind, [AnalyticsVisitSlice::CLOSED, AnalyticsVisitSlice::UNCERTAIN], true)
                || !in_array($after->endKind, [AnalyticsVisitSlice::OPEN, AnalyticsVisitSlice::UNCERTAIN], true)) {
                continue;
            }
            $join = $after->validFromTs;
            $incoming = array_filter($returns, static fn (array $states): bool => $states[array_key_last($states)]->validUntilTs === $join);
            if ($incoming === []) {
                continue;
            }
            foreach ($old as $edge => $joined) {
                $earlier = $joined->validFromTs;
                $priorBefore = $old[$edge - 1] ?? null;
                if ($earlier <= $before->validFromTs || $earlier > $join
                    || !in_array($joined->endKind, [AnalyticsVisitSlice::OPEN, AnalyticsVisitSlice::UNCERTAIN], true)
                    || $priorBefore === null || $priorBefore->validUntilTs !== $earlier || !isset($publishedReturns[$earlier])) {
                    continue;
                }
                self::checkSurvivingBounds($priorBefore, $old[$edge - 2] ?? null);
                self::checkSurvivingBounds($joined, $priorBefore);
                $prefix = self::slice($priorBefore, max($before->validFromTs, $priorBefore->validFromTs), $earlier);
                if (!self::supportsInterval([$before], $prefix, exact: true)
                    || $joined->startedTs !== $after->startedTs || $joined->incomplete !== $after->incomplete
                    || ($joined->participantGroup !== $after->participantGroup && $joined->participantGroup !== $before->participantGroup)) {
                    continue;
                }
                if ($earlier === $join) {
                    $until = $joined->validUntilTs;
                    if ($until === null || ($after->validUntilTs !== null && $after->validUntilTs < $until)) {
                        $until = $after->validUntilTs;
                    }
                    $leading = array_filter($clips, static fn (array $clip): bool => $clip[0] === $before->startedTs && $clip[1] >= $join);
                    if (count($leading) === 1 && self::supportsInterval(
                        [$after], self::slice($joined, $join, $until), exact: true,
                    )) {
                        $refined = self::refinedJoinedDisputes($incoming, $publishedReturns[$join], $clips + $points);
                        if ($refined !== [] && $witness !== null) {
                            self::checkSurvivingBounds($witness, null);
                        }
                        $accounted += $refined;
                    }
                    break;
                }
                [$extension, $matched, $freshJoins] = self::joinedIntervals(
                    $old, $edge, $join, $before, $incoming, $publishedReturns, $clips, $ambiguous,
                );
                if ($extension === []) {
                    continue;
                }
                if ($witness !== null) {
                    self::checkSurvivingBounds($witness, null);
                }
                foreach ($matched as $sequence => [$prior, $at]) {
                    $returns[$sequence] = self::beforeJoin($incoming[$sequence], $at);
                    $accounted[$prior] = true;
                }
                $fresh[$index - 1] = self::slice($before, $before->validFromTs, $earlier);
                array_splice($fresh, $index, 0, $extension);
                return [$fresh, $freshJoins];
            }
        }
        return [$fresh, []];
    }

    /**
     * Match disputes on a confirmed join using their own shared physical bounds.
     * A group change can subdivide an interval while preserving its end evidence.
     *
     * @param array<int, list<AnalyticsVisitSlice>> $incoming Fresh returns ending at the join
     * @param array<int, list<AnalyticsVisitSlice>> $published Unlinked published returns ending at the same join
     * @param array<int, array{int, int}> $sourceBounds Clips and opening points by prior anchor position
     * @return array<int, true> Published sequences replaced by their fresh states
     * @throws ValidationException When compared prior evidence has contradictory boundaries
     */
    private static function refinedJoinedDisputes(array $incoming, array $published, array $sourceBounds): array
    {
        $matched = [];
        $intervals = static fn (array $rows): array => self::union(array_map(
            static fn (AnalyticsVisitSlice $row): array => [$row->validFromTs, $row->validUntilTs], $rows,
        ));
        foreach ($incoming as $return) {
            if (!self::isDispute($return)) {
                continue;
            }
            $opening = $return[0]->startedTs;
            $opensThere = static fn (array $states): bool => array_any(
                $states, static fn (AnalyticsVisitSlice $row): bool => $row->startedTs === $opening,
            );
            $prior = array_filter($published, $opensThere);
            if (count($prior) !== 1 || count(array_filter($incoming, $opensThere)) !== 1) {
                continue;
            }
            $sequence = array_key_first($prior);
            $states = $prior[$sequence];
            $through = $opening;
            foreach ($states as $index => $state) {
                self::checkSurvivingBounds($state, $states[$index - 1] ?? null);
                if ($state->startedTs !== $opening || !self::supportsInterval($return, $state, exact: true, refineGroup: true)) {
                    continue 2;
                }
                $through = max($through, $state->endedTs ?? $state->lastPresentTs ?? $state->validUntilTs);
            }
            $witnesses = array_filter($sourceBounds, static fn (array $bounds): bool => $bounds[0] === $opening && $bounds[1] >= $through);
            if (count($witnesses) === 1 && $intervals($states) === $intervals($return)) {
                $matched[$sequence] = true;
            }
        }
        return $matched;
    }

    /**
     * @param array<int, list<AnalyticsVisitSlice>> $incoming Fresh returns already open before the published join
     * @param array<int, list<AnalyticsVisitSlice>> $unlinked Old return candidates ending at this edge
     * @param array<int, array{int, int}> $clips Covered clips of the unique predecessor
     * @param int $earlier Published join being tested
     * @param array<int, true> $ambiguous Old series with competing or incompatible matches
     * @return array<int, int> Fresh return sequence to uniquely matching published sequence
     * @throws ValidationException When compared prior evidence has contradictory boundaries
     */
    private static function matchJoiningReturns(array $incoming, array $unlinked, array $clips, int $earlier, array &$ambiguous): array
    {
        $matched = [];
        foreach ($incoming as $sequence => $return) {
            $history = array_filter($unlinked, static fn (array $states): bool =>
                self::coversReturnOpening($return, $states[0]->startedTs));
            if ($history === []) {
                continue;
            }
            if (count($history) !== 1) {
                $ambiguous += array_fill_keys(array_keys($history), true);
                continue;
            }
            $prior = array_key_first($history);
            $states = $history[$prior];
            $opening = $states[0]->startedTs;
            $through = $opening;
            $from = $states[0]->validFromTs;
            foreach ($states as $index => $row) {
                self::checkSurvivingBounds($row, $states[$index - 1] ?? null);
                if ($row->validFromTs !== $from || !self::supportsInterval(
                    $return, $row, exact: true, matchedOpening: $return[0]->startedTs, refineGroup: true,
                )) {
                    $ambiguous[$prior] = true;
                    continue 2;
                }
                $through = max($through, $row->endedTs ?? $row->lastPresentTs ?? $row->validUntilTs ?? $earlier);
                $from = $row->validUntilTs;
            }
            $witnesses = array_filter($clips, static fn (array $clip): bool => $clip[0] === $opening && $clip[1] >= $through);
            if (count($witnesses) !== 1 || in_array($prior, $matched, true)) {
                $ambiguous[$prior] = true;
                continue;
            }
            $matched[$sequence] = $prior;
        }
        return $matched;
    }

    /**
     * @param list<AnalyticsVisitSlice> $return Projected separate contribution
     * @param int $opening Published opening within its original physical clip
     * @return bool Whether the fresh return opens there or already proves presence there
     */
    private static function coversReturnOpening(array $return, int $opening): bool
    {
        return $return[0]->startedTs === $opening || ($return[0]->startedTs < $opening && array_any(
            $return,
            static fn (AnalyticsVisitSlice $state): bool => $state->endKind === AnalyticsVisitSlice::OPEN
                && $state->validFromTs <= $opening && $opening < $state->validUntilTs,
        ));
    }

    /**
     * @param list<AnalyticsVisitSlice> $return Current history of a uniquely matched return
     * @param int $join Confirmed exclusive end of the separate contribution
     * @return list<AnalyticsVisitSlice> Fresh evidence up to the confirmed edge
     */
    private static function beforeJoin(array $return, int $join): array
    {
        $prefix = [];
        foreach ($return as $state) {
            if ($state->validFromTs >= $join) {
                break;
            }
            $prefix[] = self::slice($state, $state->validFromTs, min($state->validUntilTs, $join));
        }
        return $prefix;
    }

    /**
     * @param list<AnalyticsVisitSlice> $old Published ordinary contribution
     * @param int $edge First state after the published join
     * @param int $join Applicable date of the latest join proof
     * @param AnalyticsVisitSlice $before Fresh leading state before that proof
     * @param array<int, list<AnalyticsVisitSlice>> $incoming Fresh return histories before the latest proof
     * @param array<int, array<int, list<AnalyticsVisitSlice>>> $publishedReturns Published return candidates by exclusive edge
     * @param array<int, array{int, int}> $clips Covered clips of the unique predecessor
     * @param array<int, true> $ambiguous Old series with competing or incompatible return matches
     * @return array{list<AnalyticsVisitSlice>, array<int, array{int, int}>, list<array{int, int}>} States, matched edges and fresh ranges
     * @throws ValidationException When compared prior evidence has contradictory boundaries
     */
    private static function joinedIntervals(
        array $old, int $edge, int $join, AnalyticsVisitSlice $before, array $incoming, array $publishedReturns, array $clips, array &$ambiguous,
    ): array {
        $extension = [];
        $matched = [];
        $participating = [];
        $groups = [];
        $freshJoins = [];
        $covered = true;
        $from = $old[$edge]->validFromTs;
        for ($index = $edge; isset($old[$index]) && $from < $join; ++$index) {
            $row = $old[$index];
            self::checkSurvivingBounds($row, $old[$index - 1]);
            if ($from < $row->validFromTs) {
                $until = min($row->validFromTs, $join);
                $freshJoins[] = [$from, $until];
                array_push($extension, ...self::joinedTail($participating, $before, $extension[array_key_last($extension)], $from, $until));
                $from = $until;
                $covered = false;
                if ($from === $join) {
                    break;
                }
            }
            $links = [];
            if (isset($publishedReturns[$from])) {
                $eligible = array_filter(array_diff_key($incoming, $matched), static fn (array $return): bool => $return[0]->startedTs < $from);
                $leading = array_filter($clips, static fn (array $clip): bool => $clip[0] === $row->startedTs && $clip[1] >= $from);
                $links = count($leading) === 1 ? self::matchJoiningReturns($eligible, $publishedReturns[$from], $clips, $from, $ambiguous) : [];
                if ($links === [] || ($index === $edge && count($links) !== count($eligible))) {
                    break;
                }
                if (!$covered) {
                    // Across a break, the fresh left side must independently support this edge.
                    $previous = $old[$index - 1];
                    $left = $extension[array_key_last($extension)];
                    if ($previous->validUntilTs !== $from || !self::supportsInterval(
                        [$left], self::slice($previous, max($left->validFromTs, $previous->validFromTs), $from), exact: true, refineGroup: true,
                    )) {
                        break;
                    }
                }
            }
            $trial = $participating + array_intersect_key($incoming, $links);
            $until = min($join, $row->validUntilTs ?? $join);
            $supportedUntil = $covered || $links !== [] ? self::supportedJoinedUntil($trial, $row, $until) : $from;
            if ($from < $supportedUntil) {
                foreach ($links as $sequence => $prior) {
                    $matched[$sequence] = [$prior, $from];
                    foreach ($incoming[$sequence] as $state) {
                        if ($state->participantGroup !== AnalyticsVisitSlice::UNKNOWN && $state->validUntilTs > $from) {
                            $groups[] = self::slice($state, max($from, $state->validFromTs), $state->validUntilTs);
                        }
                    }
                }
                $participating = $trial;
                $extension[] = self::slice($row, $from, $supportedUntil);
            }
            if ($extension === []) {
                break;
            }
            $covered = $supportedUntil === $until;
            if (!$covered) {
                $freshJoins[] = [$supportedUntil, $until];
                array_push($extension, ...self::joinedTail(
                    $participating, $before, $extension[array_key_last($extension)], $supportedUntil, $until,
                ));
            }
            $from = $until;
        }
        if ($extension === []) {
            return [[], [], []];
        }
        for (++$index; isset($old[$index]) && $old[$index]->validFromTs < $join; ++$index) {
            self::checkSurvivingBounds($old[$index], $old[$index - 1]);
        }
        if ($from < $join) {
            $freshJoins[] = [$from, $join];
            array_push($extension, ...self::joinedTail($participating, $before, $extension[array_key_last($extension)], $from, $join));
        }
        return [self::combine($extension, $groups, [], joinedGroups: true), $matched, $freshJoins];
    }

    /**
     * @param array<int, list<AnalyticsVisitSlice>> $incoming Fresh return histories before the latest proof
     * @param AnalyticsVisitSlice $row Published state after the earlier join
     * @param int $until Exclusive end of the compared interval
     * @return int Exclusive end of the contiguous supported prefix, or its opening if unsupported
     */
    private static function supportedJoinedUntil(array $incoming, AnalyticsVisitSlice $row, int $until): int
    {
        $from = $row->validFromTs;
        $open = $row->endKind === AnalyticsVisitSlice::OPEN;
        if (!$open && ($row->endKind !== AnalyticsVisitSlice::UNCERTAIN || $row->endedByTs !== null)) {
            return $from;
        }
        $coverage = [];
        $limit = $until;
        foreach ($incoming as $return) {
            foreach ($return as $state) {
                if ($state->validFromTs >= $limit || $state->validUntilTs <= $from) {
                    continue;
                }
                $present = self::returnProvesPresence($state);
                $bound = $state->endedTs ?? $state->lastPresentTs;
                if ($open ? $present : ($bound === $row->lastPresentTs && !$present)) {
                    $coverage[] = [$state->validFromTs, $state->validUntilTs];
                } elseif (!$open && ($present || ($bound !== null && $bound > $row->lastPresentTs))) {
                    $limit = max($from, $state->validFromTs);
                }
            }
        }
        return $limit === $from ? $from : (self::subtract($from, $limit, $coverage)[0][0] ?? $limit);
    }

    /**
     * @param AnalyticsVisitSlice $state Applicable state of a matched return
     * @return bool Whether the state proves presence throughout its validity interval
     */
    private static function returnProvesPresence(AnalyticsVisitSlice $state): bool
    {
        return $state->endKind === AnalyticsVisitSlice::OPEN || (
            $state->endKind === AnalyticsVisitSlice::UNDECIDED
            && $state->endedTs === null && $state->lastPresentTs === null && $state->endedByTs === null
        );
    }

    /**
     * @param array<int, list<AnalyticsVisitSlice>> $returns Fresh evidence of returns already joined to the leading visit
     * @param AnalyticsVisitSlice $before Fresh leading state before its new proof
     * @param AnalyticsVisitSlice $prior Last supported published interval
     * @param int $from End of the supported published prefix
     * @param int $join Date the fresh leading contribution resumes
     * @return list<AnalyticsVisitSlice> Leading states derived from fresh evidence after the prefix
     */
    private static function joinedTail(array $returns, AnalyticsVisitSlice $before, AnalyticsVisitSlice $prior, int $from, int $join): array
    {
        $times = [$from => true, $join => true];
        foreach ($returns as $return) {
            foreach ($return as $state) {
                foreach ([$state->validFromTs, $state->validUntilTs] as $at) {
                    if ($from < $at && $at < $join) {
                        $times[$at] = true;
                    }
                }
            }
        }
        ksort($times);
        $edges = array_keys($times);
        $tail = [];
        $leadingLower = $before->endedTs ?? $before->lastPresentTs;
        for ($index = 0; isset($edges[$index + 1]); ++$index) {
            $from = $edges[$index];
            $until = $edges[$index + 1];
            $open = $incomplete = false;
            $lower = $leadingLower;
            foreach ($returns as $return) {
                foreach ($return as $state) {
                    if ($state->validFromTs <= $from && $from < $state->validUntilTs) {
                        $present = self::returnProvesPresence($state);
                        $open = $open || $present;
                        $incomplete = $incomplete || ($present && $state->incomplete);
                        $lower = max($lower, $state->endedTs ?? $state->lastPresentTs);
                    }
                }
            }
            if ($open) {
                $tail[] = new AnalyticsVisitSlice(
                    $before->visitSeq, $before->startedTs, $from, $until, $before->participantGroup,
                    AnalyticsVisitSlice::OPEN, null, null, null,
                    $before->incomplete || $incomplete || ($prior->endKind === AnalyticsVisitSlice::OPEN && $prior->incomplete),
                );
            } elseif ($lower > $leadingLower) {
                $tail[] = new AnalyticsVisitSlice(
                    $before->visitSeq, $before->startedTs, $from, $until, $before->participantGroup,
                    AnalyticsVisitSlice::UNCERTAIN, null, $lower, null, true,
                );
            } else {
                $tail[] = self::slice($before, $from, $until);
            }
            $prior = $tail[array_key_last($tail)];
        }
        return $tail;
    }

    /**
     * A dispute can have neither records nor holds. The historical contributions
     * in the new projection must reproduce both sides up to the same joining proof.
     *
     * @param array<int, list<AnalyticsVisitSlice>> $old Unattributed histories
     * @param array<int, list<AnalyticsVisitSlice>> $fresh Ordinary contributions in the new projection
     * @param array<int, list<AnalyticsVisitSlice>> $returns Separate contributions ending at their joining proof
     * @return array<int, true> Old series accounted for up to that proof
     * @throws ValidationException When a compared interval has contradictory boundaries
     */
    private static function joinedDisputes(array $old, array $fresh, array $returns): array
    {
        $matched = [];
        foreach ($returns as $return) {
            if (!self::isDispute($return)) {
                continue;
            }
            $until = $return[array_key_last($return)]->validUntilTs;
            $prefixes = [];
            foreach ($old as $seq => $states) {
                foreach ($states as $index => $state) {
                    if ($state->validFromTs >= $until) {
                        break;
                    }
                    self::checkSurvivingBounds($state, $states[$index - 1] ?? null);
                    $prefixes[$seq][] = self::slice($state, $state->validFromTs, min($state->validUntilTs ?? $until, $until));
                }
            }
            $keys = array_map(self::stateKey(...), $prefixes);
            $openings = array_keys($keys, self::stateKey($return), true);
            if (count($openings) !== 1) {
                continue;
            }
            foreach ($fresh as $states) {
                $before = [];
                foreach ($states as $state) {
                    if ($state->validFromTs === $until && $before !== []
                        && $before[array_key_last($before)]->endKind === AnalyticsVisitSlice::UNCERTAIN) {
                        $owners = array_keys($keys, self::stateKey($before), true);
                        if (count($owners) === 1) {
                            $matched[$owners[0]] = $matched[$openings[0]] = true;
                        }
                        break;
                    }
                    $before[] = $state;
                }
            }
        }
        return $matched;
    }

    /**
     * Check the whole unlinked sequence, including any opening witness, before
     * retaining or discarding its history.
     *
     * @param list<AnalyticsVisitSlice> $states Old sequence with no linked part
     * @param ?AnalyticsVisitStoredPlan $visit Old numbered record, when the sequence belongs to one
     * @param ?int $firstOpening Earliest recalculated opening in the destination session
     * @param bool $ambiguous Whether this series has competing or incompatible return matches
     * @return list<AnalyticsVisitSlice> Residual states at the source or its final merge survivor
     * @throws ValidationException When the unlinked states have contradictory boundaries
     */
    private static function withoutOrdinaryLinks(
        array $states, ?AnalyticsVisitStoredPlan $visit, ?int $firstOpening, bool $ambiguous,
    ): array {
        foreach ($states as $index => $state) {
            self::checkSurvivingBounds($state, $states[$index - 1] ?? null);
        }
        if ($ambiguous) {
            return array_map(self::disputed(...), $states);
        }
        $tail = $states[array_key_last($states)];
        $discardOrdinary = !self::isDispute($states) && !$tail->incomplete && ($tail->endedTs === null
            || ($tail->validUntilTs === null && $firstOpening !== null && $tail->endedTs >= $firstOpening));
        if (!$discardOrdinary) {
            return $states;
        }
        $remaining = [];
        foreach ($states as $state) {
            if ($state->endKind === AnalyticsVisitSlice::UNDECIDED) {
                $remaining[] = $state;
            } elseif ($visit !== null && (self::hasDatedGroup($state) || self::hasDatedLoss($state))) {
                $remaining[] = self::disputed($state);
            }
        }
        return $remaining;
    }

    /**
     * @param list<AnalyticsVisitSlice> $states Disputed observation explained by the held connection clips
     * @param list<AnalyticsPresenceSegment> $held Old clips of this observation
     * @param array<int, array<int, AnalyticsPresenceSegment>> $segments Current clips by connection and part
     * @param array<int, list<AnalyticsVisitSlice>> $current Fresh states by part
     * @return array{list<AnalyticsVisitSlice>, ?int} Residual observation and optional continuation after a terminal point
     */
    private static function unreplacedDispute(array $states, array $held, array $segments, array $current): array
    {
        $remaining = [];
        $consumed = [];
        foreach ($held as $old) {
            $from = $old->startedTs;
            $end = $old->lastPresentTs;
            $cuts = [];
            foreach ($segments[$old->connectionId] ?? [] as $part => $clip) {
                if ($from === $end && $clip->startedTs <= $from
                    && ($clip->startedTs === $from || $from < $clip->lastPresentTs)) {
                    $consumed[$part] = true;
                    continue 2;
                }
                $lower = max($from, $clip->startedTs);
                $upper = min($end, $clip->lastPresentTs);
                if ($lower < $upper) {
                    $cuts[] = [$lower, $upper];
                    $consumed[$part] = true;
                }
            }
            array_push($remaining, ...self::subtract($from, $end, $cuts));
        }
        if ($consumed === []) {
            return [$states, null];
        }

        $result = [];
        $ends = array_fill_keys(array_column($remaining, 1), true);
        $tail = $states[array_key_last($states)];
        $merged = self::union($remaining);
        foreach ($states as $state) {
            if ($state->lastPresentTs !== null) {
                if (isset($ends[$state->lastPresentTs])) {
                    $result[] = $state;
                }
                continue;
            }
            foreach ($merged as [$start, $end]) {
                $from = max($state->validFromTs, $start);
                $until = min($state->validUntilTs ?? $end, $end);
                if ($from < $until) {
                    $result[] = self::slice($state, $from, $until);
                }
            }
        }
        $part = count($consumed) === 1 ? array_key_first($consumed) : null;
        if ($part !== null && $tail->startedTs === $tail->lastPresentTs && !isset($ends[$tail->startedTs])
            && $current[$part][0]->validFromTs === $tail->startedTs) {
            return [$result, $part];
        }
        return [$result, null];
    }

    /**
     * @param AnalyticsVisitStoredPlan $visit Old numbered record with its bounded anchors
     * @param array<int, true> $parts New parts with a matcher link to the number
     * @param array<int, array<int, AnalyticsPresenceSegment>> $segments Current clips by connection and part
     * @param array<int, array<string, int>> $events Current event times by part and source key
     * @param array<string, int> $oldEvents Published events of the record
     * @param array<int, array<string, string>> $proofEvents Dated participant evidence by part and source key
     * @return array<int, array{clips: array<int, array{int, int}>, points: array<int, array{int, int}>, ends: array<int, true>,
     *     events: array<string, int>, proofs: array<string, array<int, true>>, whole: bool, through: ?int, revisedEnd: ?int}>
     *     Source links with overlapping clips and shared opening points keyed by their prior anchor position
     * @throws HilosException When an anchor or record field cannot be read
     */
    private static function ordinaryLinks(
        AnalyticsVisitStoredPlan $visit,
        array $parts,
        array $segments,
        array $events,
        array $oldEvents,
        array $proofEvents,
    ): array {
        $links = [];
        foreach ($parts as $part => $_) {
            $shared = array_intersect_assoc($oldEvents, $events[$part] ?? []);
            $proofs = [];
            foreach (array_intersect_key($proofEvents[$part] ?? [], $shared) as $key => $group) {
                $proofs[$group][$shared[$key]] = true;
            }
            $links[$part] = [
                'clips' => [], 'points' => [], 'ends' => [], 'events' => $shared, 'proofs' => $proofs, 'whole' => $visit->anchors !== [],
                'through' => null, 'revisedEnd' => null,
            ];
        }
        foreach ($visit->anchors as $index => $anchor) {
            foreach ($links as $part => &$link) {
                $clip = $segments[$anchor->connectionId][$part] ?? null;
                $link['whole'] = $link['whole'] && $clip !== null && $clip->startedTs === $anchor->startedTs
                    && $anchor->lastPresentTs !== null && $clip->lastPresentTs >= $anchor->lastPresentTs;
                if ($clip === null || $anchor->startedTs === null || $anchor->lastPresentTs === null) {
                    continue;
                }
                if ($clip->startedTs === $anchor->startedTs) {
                    if ($clip->lastPresentTs >= $anchor->lastPresentTs) {
                        $link['through'] = max($link['through'] ?? $clip->lastPresentTs, $clip->lastPresentTs);
                    } elseif (count($visit->anchors) === 1 && $visit->record->endedTs === $anchor->lastPresentTs
                        && $anchor->startedTs < $clip->lastPresentTs
                        && array_all($oldEvents, static fn (int $at): bool => $at <= $clip->lastPresentTs)) {
                        $link['revisedEnd'] = $clip->lastPresentTs;
                    }
                }
                $from = max($anchor->startedTs, $clip->startedTs);
                $until = min($anchor->lastPresentTs, $clip->lastPresentTs);
                if ($from < $until) {
                    $link['clips'][$index] = [$from, $until];
                    if ($until === $anchor->lastPresentTs) {
                        $link['ends'][$until] = true;
                    }
                } elseif ($anchor->startedTs === $anchor->lastPresentTs && $clip->startedTs === $anchor->startedTs) {
                    $link['ends'][$from] = true;
                    $link['points'][$index] = [$from, $from];
                }
            }
            unset($link);
        }
        return $links;
    }

    /**
     * @param AnalyticsVisitStoredPlan $visit Old numbered record
     * @param array<int, array{clips: array<int, array{int, int}>, points: array<int, array{int, int}>}> $links Shared sources
     * @param array<int, int> $disputePrefixes Proven prefix by disputed suffix
     * @param array<int, array<int, true>> $predecessors Linked prior visit numbers by part
     * @return ?array{int, int} Prefix and suffix of a single predecessor with complete physical support
     * @throws HilosException When an anchor field cannot be read
     */
    private static function linkedDisputedJoin(AnalyticsVisitStoredPlan $visit, array $links, array $disputePrefixes, array $predecessors): ?array
    {
        if (count($links) !== 2 || $visit->anchors === []) {
            return null;
        }
        $prefix = min(array_keys($links));
        $suffix = max(array_keys($links));
        if (($disputePrefixes[$suffix] ?? null) !== $prefix
            || count($predecessors[$prefix] ?? []) !== 1 || count($predecessors[$suffix] ?? []) !== 1) {
            return null;
        }

        foreach ($visit->anchors as $index => $anchor) {
            $clips = [];
            foreach ($links as $link) {
                $clip = $link['clips'][$index] ?? $link['points'][$index] ?? null;
                if ($clip !== null) {
                    $clips[] = $clip;
                }
            }
            if (self::union($clips) !== [[$anchor->startedTs, $anchor->lastPresentTs]]) {
                return null;
            }
        }
        return [$prefix, $suffix];
    }

    /**
     * A state crossing the dispute is compared with the applicable evidence on both sides.
     *
     * @param list<AnalyticsVisitSlice> $old Earlier states or independently recovered ends, in validity order
     * @param list<AnalyticsVisitSlice> $fresh Consecutive parts linked to the same predecessor
     * @param int $cut Start of the disputed suffix
     * @return array{array<int, true>, array<int, list<array{int, ?int}>>} Fully matched rows and reproduced intervals by partial row index
     * @throws ValidationException When earlier evidence has contradictory boundaries
     */
    private static function reproducedJoinStates(array $old, array $fresh, int $cut): array
    {
        $matched = [];
        $partial = [];
        $cursor = 0;
        foreach ($old as $index => $state) {
            if ($state->startedTs !== $fresh[0]->startedTs) {
                continue;
            }
            $start = $state->validFromTs;
            $end = $state->validUntilTs;
            while (isset($fresh[$cursor]) && $fresh[$cursor]->validUntilTs !== null && $fresh[$cursor]->validUntilTs <= $start) {
                ++$cursor;
            }
            $covered = [];
            for ($part = $cursor; isset($fresh[$part]); ++$part) {
                $row = $fresh[$part];
                if ($end !== null && $end <= $row->validFromTs) {
                    break;
                }
                if (self::sameJoinEvidence($state, $row, $cut)) {
                    $until = $row->validUntilTs;
                    if ($end !== null) {
                        $until = min($until ?? $end, $end);
                    }
                    $covered[] = [max($start, $row->validFromTs), $until];
                }
                if ($row->validUntilTs === null || ($end !== null && $end <= $row->validUntilTs)) {
                    break;
                }
            }
            if ($covered === []) {
                continue;
            }
            self::checkSurvivingBounds($state, $old[$index - 1] ?? null);
            if (self::subtract($start, $end, $covered) === []) {
                $matched[$index] = true;
            } else {
                $partial[$index] = $covered;
            }
        }
        return [$matched, $partial];
    }

    /**
     * @param AnalyticsVisitSlice $old Prior state on the same proven contribution
     * @param AnalyticsVisitSlice $fresh Fresh state intersecting the prior validity
     * @param int $cut Start of the disputed suffix
     * @return bool Whether both states express the same evidence on their intersection
     */
    private static function sameJoinEvidence(AnalyticsVisitSlice $old, AnalyticsVisitSlice $fresh, int $cut): bool
    {
        if ($fresh->validFromTs < $cut) {
            return $old->startedTs === $fresh->startedTs && $old->participantGroup === $fresh->participantGroup
                && $old->incomplete === $fresh->incomplete && $old->endKind === $fresh->endKind
                && $old->endedTs === $fresh->endedTs && $old->lastPresentTs === $fresh->lastPresentTs && $old->endedByTs === $fresh->endedByTs;
        }
        if ($fresh->startedTs !== $cut || $fresh->endKind !== AnalyticsVisitSlice::UNDECIDED) {
            return false;
        }
        return match ($old->endKind) {
            AnalyticsVisitSlice::OPEN => $fresh->endedTs === null && $fresh->lastPresentTs === null && $fresh->endedByTs === null,
            AnalyticsVisitSlice::UNCERTAIN => $old->incomplete && $fresh->endedTs === null
                && $old->lastPresentTs === $fresh->lastPresentTs && $old->endedByTs === $fresh->endedByTs,
            AnalyticsVisitSlice::CLOSED => $old->lastPresentTs === null && $old->endedByTs === null
                && $old->endedTs === $fresh->endedTs && $old->endedTs === $fresh->lastPresentTs && $old->endedTs === $fresh->endedByTs,
            default => false,
        };
    }

    /**
     * @param list<AnalyticsVisitSlice> $states Old sequence, possibly with an earlier disputed prefix
     * @param array<int, array{clips: array<int, array{int, int}>, points: array<int, array{int, int}>, ends: array<int, true>,
     *     events: array<string, int>, proofs: array<string, array<int, true>>,
     *     whole: bool, through: ?int, revisedEnd: ?int}> $links Source links and their applicable bounds
     * @param array<int, list<AnalyticsVisitSlice>> $current Fresh states by part
     * @param array<int, list<AnalyticsVisitSlice>> $returns Separate contributions before joining a current part
     * @param array<int, array{group?: list<AnalyticsVisitSlice>, loss?: list<AnalyticsVisitSlice>}> $overlays Earlier proof by fresh part
     * @param ?int $whole Unique part fully covering the prior anchors
     * @param AnalyticsVisitStoredPlan $visit Old numbered record
     * @param ?AnalyticsVisitSlice $openingWitness Selected witness for the association with the record, if validation was deferred
     * @param array<int, true> $reproduced Rows fully accounted for by a linked disputed join
     * @param array<int, list<array{int, ?int}>> $reproducedParts Exact matches within partially reproduced rows, by row index
     * @return array{list<AnalyticsVisitSlice>, ?int} Residual history and optional continuation of a disputed prefix
     * @throws HilosException When a record or anchor field cannot be read
     * @throws ValidationException When applied prior evidence or its opening witness has contradictory boundaries
     */
    private static function unreplacedOrdinary(
        array $states,
        array $links,
        array $current,
        array &$returns,
        array &$overlays,
        ?int $whole,
        AnalyticsVisitStoredPlan $visit,
        ?AnalyticsVisitSlice $openingWitness,
        array $reproduced,
        array $reproducedParts,
    ): array {
        $remaining = [];
        $proofIndex = 0;
        $unresolvedProof = false;
        $usesPriorLink = false;
        $clips = [];
        $correctedEnd = false;
        foreach ($links as $link) {
            array_push($clips, ...$link['clips']);
        }
        if (count($links) === 1) {
            $part = array_key_first($links);
            $end = $links[$part]['revisedEnd'];
            $tail = $current[$part][array_key_last($current[$part])];
            $correctedEnd = $end !== null && $tail->endKind === AnalyticsVisitSlice::CLOSED && $tail->endedTs === $end;
        }
        foreach ($states as $index => $state) {
            $from = $state->validFromTs;
            $until = $state->validUntilTs;
            $group = $state->participantGroup;
            $previous = $states[$index - 1] ?? null;
            if ($previous === null || $previous->participantGroup !== $group || $previous->validUntilTs !== $from) {
                $proofIndex = $index;
            }
            if (isset($reproduced[$index])) {
                continue;
            }

            if (self::hasDatedLoss($state)) {
                $usesPriorLink = true;
                self::checkSurvivingBounds($state, $previous);
                $loss = self::overlayReturnLoss($state, $links, $returns, $remaining);
                if ($loss !== null) {
                    self::overlayLoss($loss, $links, $current, $overlays);
                }
            }
            $datedGroup = self::hasDatedGroup($state);
            $needsPriorProof = $datedGroup
                && ($whole === null || !self::hasFreshParticipant($current[$whole], $links[$whole]['proofs'], $from, $until));
            if ($needsPriorProof) {
                $usesPriorLink = true;
                self::checkSurvivingBounds($state, $previous);
                if ($proofIndex !== $index) {
                    self::checkSurvivingBounds($states[$proofIndex], $states[$proofIndex - 1] ?? null);
                }
            }

            $proof = $states[$proofIndex]->validFromTs;
            $candidates = [];
            $byEvent = [];
            $covered = [];
            foreach ($links as $part => $link) {
                if (isset($link['proofs'][$group][$proof])) {
                    $byEvent[$part] = true;
                }
                foreach ($link['clips'] as $anchor => [$start, $end]) {
                    if ($start <= $proof && $proof < $end) {
                        $candidates[$part] = true;
                        $covered[$anchor] = true;
                    }
                }
            }
            $candidates = $byEvent === [] ? $candidates : $byEvent;
            $owner = count($candidates) === 1 ? array_key_first($candidates) : null;
            // A whole match already accounts for every anchor, including ones
            // that only proved their opening and so have no positive clip.
            if ($datedGroup && $byEvent === [] && $owner !== null && $owner !== $whole) {
                foreach (array_diff_key($visit->anchors, $covered) as $anchor) {
                    if ($anchor->startedTs === null || $anchor->lastPresentTs === null
                        || ($anchor->startedTs <= $proof && ($proof < $anchor->lastPresentTs
                            || $anchor->startedTs === $proof && $anchor->lastPresentTs === $proof))) {
                        $owner = null;
                        break;
                    }
                }
            }
            if ($needsPriorProof && $owner === null) {
                $remaining[] = self::disputed($state);
                $unresolvedProof = true;
                continue;
            }
            if ($owner !== null && $state->endKind !== AnalyticsVisitSlice::UNDECIDED
                && ($datedGroup || $whole !== $owner || $links[$owner]['events'] === [])) {
                $overlap = [];
                foreach ($links[$owner]['clips'] as [$start, $end]) {
                    $first = max($start, $from);
                    $last = min($end, $until ?? $end);
                    if ($first < $last && array_any($current[$owner], static fn (AnalyticsVisitSlice $fresh): bool =>
                        self::takesEarlierEvidence($fresh) && $fresh->validFromTs < $last
                        && ($fresh->validUntilTs === null || $first < $fresh->validUntilTs))) {
                        $overlap[] = [$first, $last];
                    }
                }
                foreach ($current[$owner] as $fresh) {
                    if (self::takesEarlierEvidence($fresh) && $fresh->endKind !== AnalyticsVisitSlice::OPEN
                        && isset($links[$owner]['ends'][$fresh->validFromTs])
                        && $from <= $fresh->validFromTs && ($until === null || $fresh->validFromTs < $until)) {
                        $overlap[] = [$fresh->validFromTs, $fresh->validUntilTs];
                    }
                }
                if ($overlap !== []) {
                    $usesPriorLink = true;
                    self::checkSurvivingBounds($state, $previous);
                    if ($proofIndex !== $index) {
                        self::checkSurvivingBounds($states[$proofIndex], $states[$proofIndex - 1] ?? null);
                    }
                    foreach ($overlap as [$first, $last]) {
                        $overlays[$owner]['group'][] = self::slice($state, $first, $last);
                    }
                }
            }

            if ($from >= $visit->record->startedTs && $state->endKind !== AnalyticsVisitSlice::UNDECIDED) {
                if ($correctedEnd && !$state->incomplete
                    && ($state->endKind === AnalyticsVisitSlice::OPEN || $state->endedTs === $visit->record->endedTs)) {
                    $usesPriorLink = true;
                    self::checkSurvivingBounds($state, $previous);
                    continue;
                }
                if ($whole !== null) {
                    $upper = $state->endKind === AnalyticsVisitSlice::UNCERTAIN ? $visit->record->endedByTs : null;
                    if ($state->endKind === AnalyticsVisitSlice::UNCERTAIN && $state->endedByTs !== null && $state->endedByTs <= $from
                        && ($upper === null || $state->endedByTs > $upper)) {
                        self::checkSurvivingBounds($state, $previous);
                        $upper = $state->endedByTs;
                    }
                    $usesPriorLink = $usesPriorLink || $upper !== null;
                    $through = $links[$whole]['through'];
                    if ($upper === null || ($through !== null && $through >= $upper)
                        || self::provesPresenceThrough($current[$whole], $state->lastPresentTs, $upper)) {
                        continue;
                    }
                    if ($state->lastPresentTs !== null && isset($links[$whole]['ends'][$state->lastPresentTs])
                        && self::resumesMatchedTail($current[$whole], $state, $upper)) {
                        self::checkSurvivingBounds($state, $previous);
                        continue;
                    }
                }
            }
            // The residual is decided using the record, its clips or its published events.
            $usesPriorLink = true;
            self::checkSurvivingBounds($state, $previous);
            if ($state->endKind === AnalyticsVisitSlice::OPEN) {
                if ($until === null && $visit->record->endKind === AnalyticsVisitEnd::LIVE_KIND) {
                    continue;
                }
                foreach (self::subtract($from, $until, $clips) as [$start, $end]) {
                    $remaining[] = self::slice($state, $start, $end);
                }
                continue;
            }

            // Credit only the reproduced intervals of a partially matched end state.
            if (isset($reproducedParts[$index])) {
                $remaining[] = $state;
                continue;
            }

            $replaced = false;
            foreach ($links as $part => $link) {
                $bound = $state->lastPresentTs ?? $state->endedTs ?? $from;
                if (!isset($link['ends'][$bound]) && !in_array($bound, $link['events'], true)) {
                    continue;
                }
                if ($state->endKind !== AnalyticsVisitSlice::UNCERTAIN || array_any(
                    $current[$part],
                    static fn (AnalyticsVisitSlice $fresh): bool => $fresh->endedTs === $bound
                        || ($fresh->lastPresentTs === $bound && $fresh->endedByTs === $state->endedByTs
                            && $fresh->validFromTs <= $from && ($fresh->validUntilTs === null || $fresh->validUntilTs === $until)),
                )) {
                    $replaced = true;
                    break;
                }
            }
            if (!$replaced) {
                $remaining[] = $state;
            }
        }

        if ($usesPriorLink && $openingWitness !== null) {
            self::checkSurvivingBounds($openingWitness, null);
        }
        $part = count($links) === 1 ? array_key_first($links) : null;
        if (!$unresolvedProof && $part !== null && $remaining !== [] && self::isDispute($remaining)
            && $remaining[array_key_last($remaining)]->validUntilTs === $current[$part][0]->validFromTs) {
            return [$remaining, $part];
        }
        return [$remaining, null];
    }

    /**
     * A covered physical clip can belong to a separate contribution until its join.
     *
     * @param AnalyticsVisitSlice $state Earlier loss on a numbered contribution
     * @param array<int, array{clips: array<int, array{int, int}>}> $links Source clips for the old record
     * @param array<int, list<AnalyticsVisitSlice>> $returns Separate contributions by local sequence
     * @param list<AnalyticsVisitSlice> $remaining Earlier evidence without a unique compatible destination
     * @return ?AnalyticsVisitSlice Remaining loss applicable to ordinary states
     */
    private static function overlayReturnLoss(
        AnalyticsVisitSlice $state, array $links, array &$returns, array &$remaining,
    ): ?AnalyticsVisitSlice {
        $at = $state->validFromTs;
        $opening = $state->startedTs;
        $matches = array_filter($returns, static fn (array $series): bool => self::coversReturnOpening($series, $opening)
            && $series[0]->validFromTs <= $at && $at < $series[array_key_last($series)]->validUntilTs);
        if ($matches === []) {
            return $state;
        }
        $witnesses = [];
        foreach ($links as $link) {
            foreach ($link['clips'] as [$start, $end]) {
                if ($start === $opening && ($at < $end || ($state->endKind === AnalyticsVisitSlice::CLOSED && $state->endedTs === $end))) {
                    $witnesses[] = $end;
                }
            }
        }
        if (count($matches) !== 1 || count($witnesses) !== 1) {
            $remaining[] = self::disputed($state);
            return null;
        }
        $seq = array_key_first($matches);
        $series = $matches[$seq];
        $end = $series[array_key_last($series)]->validUntilTs;
        $until = min($end, $state->validUntilTs ?? $end);
        $prefix = self::slice($state, $at, $until);
        $through = $state->endedTs ?? $until;
        if (self::supportsInterval($series, $prefix, matchedOpening: $series[0]->startedTs) && $witnesses[0] >= $through) {
            $returns[$seq] = self::combine($series, [], [$prefix]);
        } else {
            $remaining[] = self::disputed($prefix);
        }
        return $state->validUntilTs === null || $end < $state->validUntilTs ? self::slice($state, $end, $state->validUntilTs) : null;
    }

    /**
     * The owner must be known at the loss's original date. A later overlapping
     * cut can clip that validity without becoming the owner of the earlier loss.
     *
     * @param AnalyticsVisitSlice $state Checked ordinary loss with its original validity
     * @param array<int, array{clips: array<int, array{int, int}>, points: array<int, array{int, int}>, ends: array<int, true>,
     *     events: array<string, int>, proofs: array<string, array<int, true>>,
     *     whole: bool, through: ?int, revisedEnd: ?int}> $links Overlapping source anchors
     * @param array<int, list<AnalyticsVisitSlice>> $current Fresh states by part
     * @param array<int, array{group?: list<AnalyticsVisitSlice>, loss?: list<AnalyticsVisitSlice>}> $overlays Earlier proof by fresh part
     */
    private static function overlayLoss(AnalyticsVisitSlice $state, array $links, array $current, array &$overlays): void
    {
        $at = $state->validFromTs;
        $matches = [];
        foreach ($links as $part => $link) {
            if ($state->endKind === AnalyticsVisitSlice::CLOSED) {
                if (isset($link['ends'][$state->endedTs])) {
                    foreach ($current[$part] as $fresh) {
                        if ($fresh->endKind === AnalyticsVisitSlice::CLOSED && $fresh->endedTs === $state->endedTs
                            && $fresh->validFromTs <= $at && ($fresh->validUntilTs === null || $at < $fresh->validUntilTs)) {
                            $end = $fresh->validUntilTs;
                            $until = $state->validUntilTs;
                            $matches[$part][] = [$at, $end === null || ($until !== null && $until < $end) ? $until : $end];
                        }
                    }
                }
            } elseif (array_any($link['clips'], static fn (array $clip): bool => $clip[0] <= $at && $at < $clip[1])) {
                foreach ($link['clips'] as [$start, $end]) {
                    $from = max($at, $start);
                    $until = min($state->validUntilTs ?? $end, $end);
                    if ($from < $until) {
                        $matches[$part][] = [$from, $until];
                    }
                }
            }
        }
        if (count($matches) === 1) {
            $owner = array_key_first($matches);
            foreach (self::union($matches[$owner]) as [$from, $until]) {
                $overlays[$owner]['loss'][] = self::slice($state, $from, $until);
            }
        }
    }

    /**
     * @param list<AnalyticsVisitSlice> $fresh Linked contribution with its distinct states
     * @param ?int $from Old lower bound for an uncertain end
     * @param int $through Old upper bound
     * @return bool Whether a single continuous open interval now proves presence across both bounds
     */
    private static function provesPresenceThrough(array $fresh, ?int $from, int $through): bool
    {
        if ($from === null) {
            return false;
        }
        foreach ($fresh as $row) {
            if ($row->validUntilTs !== null && $row->validUntilTs <= $from) {
                continue;
            }
            if ($row->validFromTs > $from || $row->endKind !== AnalyticsVisitSlice::OPEN || $row->validUntilTs === null) {
                return false;
            }
            if ($row->validUntilTs >= $through) {
                return true;
            }
            $from = $row->validUntilTs;
        }
        return false;
    }

    /**
     * The old tail and the shortened tail end the same fully matched source.
     * A following proven opening on that contribution supersedes the obsolete suffix.
     *
     * @param list<AnalyticsVisitSlice> $fresh States of the unique whole continuation
     * @param AnalyticsVisitSlice $old Prior state on the uncertain tail
     * @param int $upper Old upper bound
     * @return bool Whether the same tail is now followed by a proven return before the upper bound
     */
    private static function resumesMatchedTail(array $fresh, AnalyticsVisitSlice $old, int $upper): bool
    {
        if ($fresh[0]->startedTs !== $old->startedTs) {
            return false;
        }
        foreach ($fresh as $index => $row) {
            $next = $fresh[$index + 1] ?? null;
            if ($row->endKind === AnalyticsVisitSlice::UNCERTAIN && $row->validFromTs === $old->lastPresentTs
                && $row->lastPresentTs === $old->lastPresentTs && $row->endedByTs === null
                && $row->validUntilTs !== null && $row->validUntilTs <= $upper
                && $next !== null && $next->validFromTs === $row->validUntilTs && $next->endKind === AnalyticsVisitSlice::OPEN) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param list<AnalyticsVisitSlice> $fresh States of the part covering the prior anchors
     * @param array<string, array<int, true>> $proofs Surviving exact participant proof by group and time
     * @param int $from Start of the old validity
     * @param ?int $until End of the old validity
     * @return bool Whether a nonempty interval is covered by independently proved participation
     */
    private static function hasFreshParticipant(array $fresh, array $proofs, int $from, ?int $until): bool
    {
        if ($until !== null && $until <= $from) {
            return false;
        }
        foreach ($fresh as $row) {
            if ($row->endKind !== AnalyticsVisitSlice::UNDECIDED && $row->validFromTs <= $from
                && ($row->validUntilTs === null || ($until !== null && $until <= $row->validUntilTs))
                && array_any($proofs[$row->participantGroup] ?? [], static fn (bool $_, int $at): bool => $at <= $row->validFromTs)) {
                return true;
            }
        }
        return false;
    }

    /**
     * A held number keeps one sequence for all its evidence. Each continuous part carries its own opening.
     *
     * @param non-empty-array<int, int> $through Last proven presence by opening of this number's connection witnesses
     * @param int $sequence Local sequence of the disputed history
     * @return list<AnalyticsVisitSlice> Disputed presence and the gaps following each part
     */
    private static function heldSlices(array $through, int $sequence): array
    {
        ksort($through);
        $start = array_key_first($through);
        $last = $through[$start];
        $parts = [];
        foreach ($through as $from => $to) {
            if ($from > $last) {
                $parts[$start] = $last;
                $start = $from;
            }
            $last = max($last, $to);
        }
        $parts[$start] = $last;

        $starts = array_keys($parts);
        $slices = [];
        foreach ($starts as $index => $start) {
            $last = $parts[$start];
            if ($start < $last) {
                $slices[] = new AnalyticsVisitSlice(
                    $sequence, $start, $start, $last, AnalyticsVisitSlice::UNKNOWN, AnalyticsVisitSlice::UNDECIDED, null, null, null, true,
                );
            }
            // The next opening ends this state without supplying a closing time for the previous part.
            $slices[] = new AnalyticsVisitSlice(
                $sequence, $start, $last, $starts[$index + 1] ?? null, AnalyticsVisitSlice::UNKNOWN, AnalyticsVisitSlice::UNDECIDED,
                null, $last, null, true,
            );
        }
        return $slices;
    }

    /**
     * @param list<AnalyticsVisitSlice> $states One occurrence in validity order
     * @return bool Whether all states describe disputed participation
     */
    private static function isDispute(array $states): bool
    {
        return array_all($states, static fn (AnalyticsVisitSlice $state): bool => $state->endKind === AnalyticsVisitSlice::UNDECIDED);
    }

    /**
     * @param list<AnalyticsVisitSlice> $states Complete observation within its session
     * @return string Exact content independent of the snapshot's local numbering
     */
    private static function stateKey(array $states): string
    {
        return serialize(array_map(static fn (AnalyticsVisitSlice $state): array => array_slice((array)$state, 1), $states));
    }

    /**
     * @param list<array{int, ?int}> $ranges Validities or bounded clips, including points
     * @return list<array{int, ?int}> Ordered union of the intervals
     */
    private static function union(array $ranges): array
    {
        sort($ranges);
        $union = [];
        foreach ($ranges as [$start, $end]) {
            $last = array_key_last($union);
            if ($last !== null && ($union[$last][1] === null || $start <= $union[$last][1])) {
                $union[$last][1] = $union[$last][1] === null || $end === null ? null : max($end, $union[$last][1]);
            } else {
                $union[] = [$start, $end];
            }
        }
        return $union;
    }

    /**
     * @param int $from Inclusive start of the original range
     * @param ?int $until Exclusive end, or an unknown upper limit
     * @param list<array{int, ?int}> $cuts Intervals accounted for by other evidence
     * @return list<array{int, ?int}> Remaining prefixes, gaps and tails
     */
    private static function subtract(int $from, ?int $until, array $cuts): array
    {
        if ($cuts === []) {
            return [[$from, $until]];
        }
        $parts = [];
        foreach (self::union($cuts) as [$start, $end]) {
            if (($end !== null && $end <= $from) || ($until !== null && $start >= $until)) {
                continue;
            }
            if ($from < $start) {
                $parts[] = [$from, $start];
            }
            if ($end === null) {
                return $parts;
            }
            $from = $end;
        }
        if ($until === null || $from < $until) {
            $parts[] = [$from, $until];
        }
        return $parts;
    }

    /**
     * @param AnalyticsVisitSlice $fresh Independently calculated state
     * @return bool Whether a prior observation can supply missing evidence here
     */
    private static function takesEarlierEvidence(AnalyticsVisitSlice $fresh): bool
    {
        return $fresh->participantGroup === AnalyticsVisitSlice::UNKNOWN
            && (!$fresh->incomplete || $fresh->endKind === AnalyticsVisitSlice::UNCERTAIN);
    }

    /**
     * @param list<AnalyticsVisitSlice> $current Newly calculated contribution in validity order
     * @param list<AnalyticsVisitSlice> $groups Earlier participant proof clipped to its validity
     * @param list<AnalyticsVisitSlice> $losses Earlier independent losses clipped to their validity
     * @param bool $joinedGroups The matched returns prove group even when the join is incomplete
     * @return list<AnalyticsVisitSlice> Distinct states with the new contribution's end evidence
     */
    private static function combine(array $current, array $groups, array $losses, bool $joinedGroups = false): array
    {
        $result = [];
        foreach ($current as $slice) {
            $acceptGroup = self::takesEarlierEvidence($slice) || ($joinedGroups && $slice->participantGroup === AnalyticsVisitSlice::UNKNOWN);
            $groupProof = $acceptGroup ? $groups : [];
            $lossProof = !$slice->incomplete && $slice->endKind !== AnalyticsVisitSlice::UNDECIDED ? $losses : [];
            if ($groupProof === [] && $lossProof === []) {
                $result[] = $slice;
                continue;
            }
            $times = [$slice->validFromTs => true];
            foreach ([...$groupProof, ...$lossProof] as $state) {
                foreach ([$state->validFromTs, $state->validUntilTs] as $at) {
                    if ($at !== null && $at > $slice->validFromTs && ($slice->validUntilTs === null || $at < $slice->validUntilTs)) {
                        $times[$at] = true;
                    }
                }
            }
            ksort($times);
            $starts = array_keys($times);
            foreach ($starts as $index => $from) {
                $applies = static fn (AnalyticsVisitSlice $state): bool =>
                    $state->validFromTs <= $from && ($state->validUntilTs === null || $from < $state->validUntilTs);
                $applicable = [];
                foreach ($groupProof as $state) {
                    if ($state->participantGroup !== AnalyticsVisitSlice::UNKNOWN && $applies($state)) {
                        $applicable[$state->participantGroup] = true;
                    }
                }
                $result[] = new AnalyticsVisitSlice(
                    $slice->visitSeq, $slice->startedTs, $from, $starts[$index + 1] ?? $slice->validUntilTs,
                    count($applicable) === 1 ? array_key_first($applicable) : $slice->participantGroup,
                    $slice->endKind, $slice->endedTs, $slice->lastPresentTs, $slice->endedByTs,
                    $slice->incomplete || array_any($lossProof, $applies) || count($applicable) > 1,
                );
            }
        }

        return AnalyticsVisitSlice::distinct($result);
    }

    /**
     * @param list<array{list<AnalyticsVisitSlice>, bool}> $past Preserved observations and whether their sources are unknown
     * @param array<int, list<AnalyticsVisitSlice>> $current Fresh contributions by position
     * @param array<int, ?int> $numbers Parts with definite contributions
     * @param array<int, list<AnalyticsVisitSlice>> $returns Distinct contributions before their joining proof
     * @return list<AnalyticsVisitSlice> Stable local sequences for the replacement snapshot
     */
    private static function numberStates(array $past, array $current, array $numbers, array $returns): array
    {
        $seen = [];
        foreach ([...array_diff_key($current, $numbers), ...$returns] as $states) {
            $seen[self::stateKey($states)] = true;
        }
        $retained = [];
        foreach ($past as [$states, $unattributed]) {
            if ($unattributed) {
                $key = self::stateKey($states);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
            }
            $retained[] = $states;
        }

        $rows = [];
        foreach ([...$retained, ...array_values($current), ...$returns] as $index => $states) {
            foreach ($states as $state) {
                $rows[] = $state->visitSeq === $index + 1 ? $state : new AnalyticsVisitSlice(
                    $index + 1, $state->startedTs, $state->validFromTs, $state->validUntilTs, $state->participantGroup,
                    $state->endKind, $state->endedTs, $state->lastPresentTs, $state->endedByTs, $state->incomplete,
                );
            }
        }
        return $rows;
    }

    /**
     * @param AnalyticsVisitSlice $state Original state
     * @param int $from Inclusive validity of the retained part
     * @param ?int $until Exclusive validity of the retained part
     * @return AnalyticsVisitSlice Same evidence with the selected validity
     */
    private static function slice(AnalyticsVisitSlice $state, int $from, ?int $until): AnalyticsVisitSlice
    {
        return new AnalyticsVisitSlice(
            $state->visitSeq, $state->startedTs, $from, $until, $state->participantGroup, $state->endKind,
            $state->endedTs, $state->lastPresentTs, $state->endedByTs, $state->incomplete,
        );
    }

    /**
     * @param AnalyticsVisitSlice $state Stored state with a dated validity
     * @return bool Whether this ordinary state supplies participant evidence
     */
    private static function hasDatedGroup(AnalyticsVisitSlice $state): bool
    {
        return $state->participantGroup !== AnalyticsVisitSlice::UNKNOWN && $state->endKind !== AnalyticsVisitSlice::UNDECIDED;
    }

    /**
     * @param AnalyticsVisitSlice $state Stored state with a dated validity
     * @return bool Whether the flag can describe loss independently of a tail or a dispute
     */
    private static function hasDatedLoss(AnalyticsVisitSlice $state): bool
    {
        return $state->incomplete && ($state->endKind === AnalyticsVisitSlice::OPEN || $state->endKind === AnalyticsVisitSlice::CLOSED);
    }

    /**
     * @param AnalyticsVisitSlice $state Checked evidence without an independently countable visit
     * @return AnalyticsVisitSlice Disputed validity with a known end carried as equal bounds
     */
    private static function disputed(AnalyticsVisitSlice $state): AnalyticsVisitSlice
    {
        return new AnalyticsVisitSlice(
            $state->visitSeq, $state->startedTs, $state->validFromTs, $state->validUntilTs, $state->participantGroup,
            AnalyticsVisitSlice::UNDECIDED, null, $state->endedTs ?? $state->lastPresentTs, $state->endedTs ?? $state->endedByTs, true,
        );
    }
}
