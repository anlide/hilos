<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Hilos\Core\Exception\ValidationException;
use Hilos\Database\Database;
use Hilos\Database\DatabaseNames;
use Hilos\Database\View\Item\AnalyticsVisitEvent as StoredVisitEvent;
use Hilos\Database\View\Item\AnalyticsVisitSnapshot;
use Hilos\Hilos;
use Hilos\HilosException;
use Throwable;
use WeakMap;

/**
 * One synchronous step for the dedicated visit writer. No transaction spans calculation or a return to the loop.
 */
final class AnalyticsVisitBuild
{
    /**
     * Prepare one surviving version after all input groups have been processed. No source stream is involved.
     *
     * @param AnalyticsVisitSnapshot $version Inherited version without a projection
     * @return AnalyticsVisitBuildResult Copy with the same observation, flags, participants, witnesses and numbers
     * @throws Throwable When the published evidence cannot be read
     */
    public static function prepare(AnalyticsVisitSnapshot $version): AnalyticsVisitBuildResult
    {
        return Database::readSnapshot(DatabaseNames::PRIMARY, static fn (): AnalyticsVisitBuildResult => self::copy($version));
    }

    /**
     * @param AnalyticsVisitInput $input Captured bounds for this pass
     * @param int $candidate Any live or absorbed session on the input page
     * @param int $publishedGeneration Previous publication selected by the owner, zero before the first
     * @param ?int $coveredThroughTs Inclusive proof across all nodes, null without that proof
     * @param ?int $buildGeneration When publishing, skip a group already committed through another candidate
     * @param bool $prepareTraces Compare published ordinary evidence and collect the candidate's currently stored actors
     * @return ?AnalyticsVisitBuildResult Ordinary group or prepared candidate, null when no work remains for that candidate
     * @throws Throwable When the snapshot, source evidence or prior version cannot be read or calculated
     */
    public function calculate(
        AnalyticsVisitInput $input,
        int $candidate,
        int $publishedGeneration,
        ?int $coveredThroughTs = null,
        ?int $buildGeneration = null,
        bool $prepareTraces = false,
    ): ?AnalyticsVisitBuildResult {
        $actorSources = new WeakMap();
        $streams = new AnalyticsVisitFactReader($actorSources);
        $matcher = new AnalyticsVisitNumberMatcher();
        $basis = $prepareTraces ? null : new AnalyticsVisitSliceBasis();
        $previous = [];
        $readings = [];
        $userIds = [];
        $prepared = null;
        $group = Database::readSnapshot(DatabaseNames::PRIMARY, function () use (
            $input, $candidate, $publishedGeneration, $buildGeneration, $matcher, $basis, $prepareTraces, $streams,
            &$readings, &$userIds, &$previous, &$observed, &$prepared,
        ): ?AnalyticsVisitGroup {
            $observed = AnalyticsVisitInput::latestId();
            $group = $input->group($candidate, $publishedGeneration);
            $survivor = $group->absorbed[$candidate] ?? null;
            if ($buildGeneration !== null && $survivor !== null
                && Hilos::$db->analyticsVisitSnapshots->forSession($survivor, $buildGeneration)?->fromGeneration === $buildGeneration) {
                return null;
            }
            $versionToPrepare = null;
            if ($publishedGeneration > 0) {
                foreach ([...$group->sessions, ...array_keys($group->absorbed)] as $sessionId) {
                    $version = Hilos::$db->analyticsVisitSnapshots->forSession($sessionId, $publishedGeneration);
                    if ($version !== null) {
                        $previous[$sessionId] = $version->id;
                        $this->indexPublished($matcher, $version, $input->hasPublishedBasis ? $basis : null);
                        if ($prepareTraces && $sessionId === $candidate && $version->undecided && $version->userTraceCount === null) {
                            $versionToPrepare = $version;
                        }
                    }
                }
            }

            if ($prepareTraces && $versionToPrepare === null) {
                return null;
            }
            foreach ($group->sessions as $sessionId) {
                $readings[$sessionId] = $this->read($sessionId, $streams);
            }
            // Matching can withhold parts of any surviving history after the snapshot closes.
            foreach ($streams->participantPairs($group->sessions) as $sessionId => $userId) {
                $userIds[$sessionId][] = $userId;
            }
            if ($versionToPrepare !== null) {
                // The selected actors supplement the copy. Its intervals use the published basis.
                $prepared = self::copy($versionToPrepare, $userIds[$candidate] ?? []);
            }

            return $group;
        });
        if ($group === null) {
            return null;
        }

        $timelines = [];
        $visits = [];
        foreach ($readings as $sessionId => $reading) {
            $presence = (new AnalyticsPresenceCalculator())->calculate($sessionId, $coveredThroughTs, ...$reading->connections);
            $timeline = (new AnalyticsVisitCalculator($actorSources))->calculate($presence, ...$reading->facts);
            $timelines[$sessionId] = $timeline;
            foreach ($timeline as $visit) {
                $visits[] = $visit;
            }
        }

        $numbers = $matcher->match(...$visits);
        $slices = $basis?->reconcile($group, $timelines, $matcher, $numbers) ?? [];
        $histories = [];
        $index = 0;
        $fresh = 0;
        foreach ($timelines as $sessionId => $timeline) {
            $plans = [];
            $holds = [];
            $undecided = false;
            $provisional = false;
            foreach ($timeline as $visit) {
                $position = $index++;
                $provisional = $provisional || $visit->end === AnalyticsVisitEnd::PROVISIONAL;
                if (!array_key_exists($position, $numbers)) {
                    $undecided = true;
                    foreach ($matcher->holds($position) as $hold) {
                        $holds[$hold->key()] = $hold;
                    }
                    continue;
                }
                $number = $numbers[$position];
                $plans[] = new AnalyticsVisitPlan($visit, $number);
                if ($number === null) {
                    ++$fresh;
                }
            }
            $histories[$sessionId] = new AnalyticsVisitHistory(
                $sessionId, $timeline->incomplete, $undecided, $readings[$sessionId]->needsLiveness, $provisional, $plans, $holds,
                slices: $slices[$sessionId] ?? [], userIds: $undecided ? ($userIds[$sessionId] ?? []) : [],
            );
        }

        if ($prepared !== null) {
            $replayed = $histories[$candidate] ?? null;
            if ($replayed === null || !self::reproducesOrdinary($prepared->histories[$candidate], $replayed)) {
                throw new ValidationException('The source facts do not reproduce the published visit history for participant preparation.');
            }
            return $prepared;
        }

        return new AnalyticsVisitBuildResult($group, $observed, $previous, $histories, $fresh);
    }

    /**
     * @param AnalyticsVisitSnapshot $version Version selected in the caller's PRIMARY snapshot
     * @param ?list<int> $replayedActors Actors selected from stored facts in the same snapshot, null to copy the published set
     * @return AnalyticsVisitBuildResult Copy with the original observation and ordinary history
     * @throws HilosException When the published evidence cannot be read
     * @throws ValidationException When either published count disagrees with its stored rows
     */
    private static function copy(AnalyticsVisitSnapshot $version, ?array $replayedActors = null): AnalyticsVisitBuildResult
    {
        $session = $version->browserSessionId;
        $visits = [];
        foreach (Hilos::$db->analyticsVisitRecords->forSnapshot($version->id) as $record) {
            $visits[$record->id] = new AnalyticsVisitStoredPlan($record);
        }
        // Insertion order preserves the two sides of an identity cut even when their numbers run backwards.
        ksort($visits);
        $holds = [];
        foreach (Hilos::$db->analyticsVisitHolds->forSnapshot($version->id) as $row) {
            $hold = $row->plan();
            $holds[$hold->key()] = $hold;
        }

        $slices = [];
        if ($version->cubeSliceCount === null) {
            $sequence = 0;
            foreach ($visits as $visit) {
                array_push($slices, ...$visit->slices(++$sequence));
            }
            foreach (AnalyticsVisitSliceBasis::projectHolds($holds, $sequence) as $series) {
                array_push($slices, ...$series);
            }
        } else {
            foreach (Hilos::$db->analyticsVisitSlices->forSnapshot($version->id) as $row) {
                $slices[] = new AnalyticsVisitSlice(
                    $row->visitSeq, $row->startedTs, $row->validFromTs, $row->validUntilTs, $row->participantGroup,
                    $row->endKind, $row->endedTs, $row->lastPresentTs, $row->endedByTs, $row->incomplete,
                );
            }
            if (count($slices) !== $version->cubeSliceCount) {
                throw new ValidationException('The published visit intervals do not match the expected count.');
            }
        }

        $userIds = $replayedActors ?? [];
        if ($version->undecided && $replayedActors === null) {
            foreach (Hilos::$db->analyticsVisitUserTraces->forSnapshot($version->id) as $trace) {
                $userIds[] = $trace->userId;
            }
            if (count($userIds) !== $version->userTraceCount) {
                throw new ValidationException('The published visit participants do not match the expected count.');
            }
        }
        $history = new AnalyticsVisitHistory(
            $session, $version->incomplete, $version->undecided, $version->needsLiveness, $version->hasProvisional,
            array_values($visits), $holds, slices: $slices, userIds: $userIds,
        );
        return new AnalyticsVisitBuildResult(
            new AnalyticsVisitGroup([$session], []), $version->observedInputId, [$session => $version->id], [$session => $history], 0,
        );
    }

    /**
     * @param AnalyticsVisitHistory $published Ordinary records and witnesses copied from the comparison version
     * @param AnalyticsVisitHistory $replayed Numbered history from the currently stored facts
     * @return bool Whether the flags, numbered records, events, anchors and held witnesses agree
     * @throws HilosException When the visit fields cannot be compared
     */
    private static function reproducesOrdinary(AnalyticsVisitHistory $published, AnalyticsVisitHistory $replayed): bool
    {
        if ($published->incomplete !== $replayed->incomplete || $published->undecided !== $replayed->undecided
            || $published->needsLiveness !== $replayed->needsLiveness || $published->hasProvisional !== $replayed->hasProvisional
            || count($published->visits) !== count($replayed->visits)
            || array_diff_key($published->holds, $replayed->holds) !== [] || array_diff_key($replayed->holds, $published->holds) !== []) {
            return false;
        }
        foreach ($published->visits as $index => $visit) {
            if (!$visit->matches($replayed->visits[$index])) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param int $sessionId Surviving browser session
     * @param AnalyticsVisitFactReader $streams Source reader for the group
     * @return AnalyticsVisitReading Connection evidence, identity boundaries, attempts and views for the timeline
     * @throws HilosException When a source or runtime read fails
     */
    private function read(int $sessionId, AnalyticsVisitFactReader $streams): AnalyticsVisitReading
    {
        $reader = new AnalyticsWsConnectionReader();
        $connections = [];
        $liveness = false;
        $after = 0;
        while (($page = $reader->forSession($sessionId, $after)) !== []) {
            foreach ($page as $connection) {
                $after = $connection->connectionId;
                $connections[] = $connection;
                $liveness = $liveness || $connection->state === AnalyticsWsConnectionState::Live
                    || $connection->state === AnalyticsWsConnectionState::Unknown;
            }
        }

        $facts = [];
        foreach ([$streams->boundaries(...), $streams->actions(...), $streams->views(...)] as $stream) {
            $after = 0;
            while (($page = $stream($sessionId, $after))->lastId !== null) {
                array_push($facts, ...$page->facts);
                $after = $page->lastId;
            }
        }

        return new AnalyticsVisitReading($connections, $facts, $liveness);
    }

    /**
     * @param AnalyticsVisitNumberMatcher $matcher Shared index for the connected histories
     * @param AnalyticsVisitSnapshot $version Visible session version in the prior publication
     * @param ?AnalyticsVisitSliceBasis $basis Prior evidence from an accepted publication of this attempt
     * @throws HilosException When a stored record or source identity cannot be read
     * @throws ValidationException When damaged interval evidence cannot be interpreted
     */
    private function indexPublished(AnalyticsVisitNumberMatcher $matcher, AnalyticsVisitSnapshot $version, ?AnalyticsVisitSliceBasis $basis): void
    {
        $holds = [];
        foreach (Hilos::$db->analyticsVisitHolds->forSnapshot($version->id) as $row) {
            $hold = $row->plan();
            $matcher->rememberHold($hold);
            $holds[] = $hold;
        }
        $visits = [];
        $eventTimes = [];
        foreach (Hilos::$db->analyticsVisitRecords->forSnapshot($version->id) as $record) {
            $plan = new AnalyticsVisitStoredPlan($record);
            $actorKind = AnalyticsActionActorKind::tryFrom($record->participantKind);
            $participant = $actorKind === null ? null : AnalyticsVisitParticipant::tryCreate($actorKind, $record->userId, $record->subjectUserId);
            foreach ($plan->anchors as $anchor) {
                if ($anchor->startedTs === null || $anchor->lastPresentTs === null) {
                    continue;
                }
                $matcher->rememberConnection(
                    $record->visitNo,
                    new AnalyticsPresenceSegment($anchor->connectionId, $anchor->startedTs, $anchor->lastPresentTs),
                    $participant,
                );
            }
            foreach ($plan->events as $event) {
                $kind = AnalyticsVisitEventKind::from($event->kind);
                $key = $this->sourceKey($version->browserSessionId, $kind, $event);
                $matcher->rememberEvent($record->visitNo, $kind, $key, $event->occurrence ?? 0, $participant);
                $eventTimes[$record->visitNo][AnalyticsVisitNumberMatcher::key($kind, $key, $event->occurrence ?? 0)] = $event->createdTs;
            }
            $visits[$record->id] = $plan;
        }
        $basis?->remember($version, $visits, $holds, $eventTimes);
    }

    /**
     * @param int $sessionId Browser session in the prior publication
     * @param AnalyticsVisitEventKind $kind Stored source kind
     * @param StoredVisitEvent $event One published event
     * @return string Stable source key in the calculator's format
     * @throws HilosException When a published event lacks its source coordinates
     */
    private function sourceKey(int $sessionId, AnalyticsVisitEventKind $kind, StoredVisitEvent $event): string
    {
        if ($kind === AnalyticsVisitEventKind::Action) {
            return $event->actionKey ?? throw new ValidationException('A published attempt requires its source key.');
        }
        if ($kind === AnalyticsVisitEventKind::PageOpen || $kind === AnalyticsVisitEventKind::PageUpdate) {
            if ($event->pageKey === null || $event->viewNo === null) {
                throw new ValidationException('A published view requires its subscription and view number.');
            }
            return $event->pageKey . ':' . $event->viewNo;
        }
        if ($event->userId === null || $event->occurrence === null) {
            throw new ValidationException('A published identity boundary requires its actor and occurrence.');
        }

        return AnalyticsVisitIdentity::boundaryKey(AnalyticsVisitFact::boundary(
            $sessionId, $event->createdTs, $kind, $event->sessionId, $event->userId, $event->subjectUserId,
        ));
    }
}
