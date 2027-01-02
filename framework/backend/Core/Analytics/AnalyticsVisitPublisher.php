<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Generator;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Database\Database;
use Hilos\Database\DatabaseNames;
use Hilos\Database\DatabaseSql;
use Hilos\Database\Entity\Item\AnalyticsVisitHead as EntityAnalyticsVisitHead;
use Hilos\Database\Exception\SqlRuntime\GoneAwayException;
use Hilos\Database\Exception\SqlRuntime\LostConnectionException;
use Hilos\Database\View\Collection\AnalyticsVisitSnapshots;
use Hilos\Database\View\Item\AnalyticsVisitHead;
use Hilos\Database\View\Item\AnalyticsVisitSnapshot;
use Hilos\Hilos;
use Hilos\HilosException;
use Throwable;

/**
 * One pass of the admitted writer. The cursor dies with the instance. Only the head and the
 * committed versions determine what a replacement can use.
 *
 * A pass publishes three boundaries taken from one snapshot: the last visit input, the last loss and
 * the moment the journals of every required node are proven through. While a usable publication
 * stands, the moment never goes back: a pass without a later proof republishes the published one,
 * which stays true because the new input boundary is not lower than the old.
 */
final class AnalyticsVisitPublisher
{
    public const int RULE_VERSION = 1;
    public const string BUILDING = 'building';
    public const string READY = 'ready';
    public const string FAILED = 'failed';

    private readonly AnalyticsVisitInput $input;
    private readonly ?AnalyticsVisitSnapshot $marker;

    /** @var ?int One moment for every portion: the later proof of this pass, else the published moment, else null */
    private readonly ?int $coveredThroughTs;

    /** @var bool Whether the moment is a proof the publication does not carry yet */
    private readonly bool $coverageAdvances;

    /** @var bool Whether the moment differs from the one the head carries */
    private readonly bool $coverageChanged;

    /** @var bool Whether the moment or the loss boundary alone requires a publication */
    private readonly bool $boundaryChanged;

    private bool $ended = false;

    /** @var ?Generator<int, AnalyticsVisitStep, void, AnalyticsVisitStep> Cursor for this instance alone */
    private ?Generator $steps = null;

    /**
     * @param AnalyticsVisitAuthority $owner Installed instance
     * @param int $attempt Definition attempt at the start
     * @param int $buildGeneration Unique generation of this pass
     * @param int $publishedGeneration Comparison generation, zero before publication
     */
    private function __construct(
        private readonly AnalyticsVisitAuthority $owner,
        public readonly int $attempt,
        public readonly int $buildGeneration,
        public readonly int $publishedGeneration,
    ) {
    }

    /**
     * Decide the basis from the current locked row. Capture input separately, without the input guard.
     *
     * The moment of the pass is the proof of the captured snapshot when it is later than the published
     * one. Otherwise a usable publication keeps its own moment, and without one there is only the proof.
     *
     * @param AnalyticsVisitAuthority $owner Installed instance
     * @param int $ruleVersion Version of the definition implemented by this writer
     * @return self Fresh pass, including after a crash or a late transfer
     * @throws WriteNotAllowedException When the agent must stop writing
     * @throws Throwable When the pass cannot be started
     */
    public static function start(AnalyticsVisitAuthority $owner, int $ruleVersion = self::RULE_VERSION): self
    {
        $head = Database::transaction(DatabaseNames::PRIMARY, static function () use ($owner, $ruleVersion): AnalyticsVisitHead {
            $head = $owner->lockForNewAttempt();
            $head->actions->beginBuild($ruleVersion);
            return $head;
        });

        $pass = new self($owner, $head->attempt, $head->buildGeneration, $head->publishedGeneration ?? 0);
        try {
            $pass->marker = Hilos::$db->analyticsVisitSnapshots->publishedMarker($head);
            $pass->input = AnalyticsVisitInput::capture($pass->marker?->observedInputId);
            $proven = $pass->input->progress->coveredThroughTs;
            // Without a usable marker there is nothing to inherit: only the proof of this snapshot counts.
            $published = $pass->marker === null ? null : $head->coveredThroughTs;
            $pass->coverageAdvances = $proven !== null && ($published === null || $proven > $published);
            $pass->coveredThroughTs = $pass->coverageAdvances ? $proven : $published;
            $pass->coverageChanged = $head->coveredThroughTs !== $pass->coveredThroughTs;
            $pass->boundaryChanged = $pass->coverageChanged || $head->throughLossId !== $pass->input->throughLossId;
        } catch (Throwable $failure) {
            $pass->fail();
            throw $failure;
        }
        return $pass;
    }

    /**
     * @return AnalyticsVisitStep Continue on More or Published. Restart needs a new pass.
     * @throws WriteNotAllowedException When ownership or build coordinates no longer hold
     * @throws Throwable When the pass fails and must be discarded
     */
    public function step(): AnalyticsVisitStep
    {
        if ($this->ended) {
            throw new WriteNotAllowedException('This visit pass has ended.');
        }
        try {
            if ($this->steps === null) {
                $this->steps = $this->run();
            } else {
                $this->steps->next();
            }
            if ($this->steps->valid()) {
                return $this->steps->current();
            }
            $this->ended = true;
            return $this->steps->getReturn();
        } catch (WriteNotAllowedException $failure) {
            $this->ended = true;
            throw $failure;
        } catch (Throwable $failure) {
            $this->ended = true;
            $this->fail();
            throw $failure;
        }
    }

    /**
     * Only generator exhaustion proves that all source pages were visited. A candidate is
     * consumed after the entire group commits or its existing version has been checked.
     *
     * @return Generator<int, AnalyticsVisitStep, void, AnalyticsVisitStep> Boundaries between synchronous steps
     * @throws Throwable When any portion fails
     */
    private function run(): Generator
    {
        while (Database::transaction(DatabaseNames::PRIMARY, function (): int {
            $this->lock();
            return AnalyticsVisitCleanup::recover($this->publishedGeneration);
        }) > 0) {
            yield AnalyticsVisitStep::More;
        }

        $staged = 0;
        // Without new input a recalculated history that did not change is not written again, whatever moved the boundary.
        $sameInput = $this->marker !== null && $this->input->cutoffId === $this->input->throughInputId;
        foreach ($this->input->candidates($this->publishedGeneration, $this->coverageChanged) as $page) {
            if ($page === []) {
                yield AnalyticsVisitStep::More;
            }
            foreach ($page as $candidate) {
                $added = $this->process($candidate, $sameInput);
                if ($added === null) {
                    return AnalyticsVisitStep::Restart;
                }
                $staged += $added;
                yield AnalyticsVisitStep::More;
            }
        }

        foreach ($this->input->traceCandidates($this->marker === null ? 0 : $this->publishedGeneration) as $page) {
            foreach ($page as $candidate) {
                $added = $this->process($candidate, $sameInput, prepareTraces: true);
                if ($added === null) {
                    return AnalyticsVisitStep::Restart;
                }
                $staged += $added;
                yield AnalyticsVisitStep::More;
            }
        }

        // Walk G after input and actor preparation. Staged survivors already have their projection.
        if ($this->marker !== null && $this->marker->cubeSliceCount !== 0) {
            foreach ($this->targetPages() as $page) {
                foreach ($page as $version) {
                    if ($version->cubeSliceCount !== null || $version->fromGeneration === $this->buildGeneration) {
                        continue;
                    }
                    $added = $this->stage(AnalyticsVisitBuild::prepare($version));
                    if ($added === null) {
                        return AnalyticsVisitStep::Restart;
                    }
                    $staged += $added;
                    yield AnalyticsVisitStep::More;
                }
                if (count($page) === AnalyticsVisitSnapshots::PAGE_ROWS) {
                    yield AnalyticsVisitStep::More;
                }
            }
        }

        $verified = 0;
        $after = 0;
        while (true) {
            $page = Hilos::$db->analyticsVisitSnapshots->stagedSessions($this->buildGeneration, $after);
            $verified += count($page);
            if (count($page) < AnalyticsVisitSnapshots::PAGE_ROWS) {
                break;
            }
            $after = $page[array_key_last($page)];
            yield AnalyticsVisitStep::More;
        }
        if ($verified !== $staged) {
            throw new ValidationException('The staged visit generation is incomplete.');
        }
        $publish = !$sameInput || $this->boundaryChanged || $staged > 0 || $this->marker?->cubeSliceCount !== 0;
        if ($publish) {
            foreach ($this->targetPages() as $page) {
                foreach ($page as $version) {
                    if ($version->cubeSliceCount === null
                        || $version->cubeSliceCount !== Hilos::$db->analyticsVisitSlices->countForSnapshot($version->id)) {
                        throw new ValidationException('A visible visit version lacks an exact slice count.');
                    }
                    if ($version->undecided
                        && $version->userTraceCount !== Hilos::$db->analyticsVisitUserTraces->countForSnapshot($version->id)) {
                        throw new ValidationException('A visible undecided visit version lacks an exact participant count.');
                    }
                }
                if (count($page) === AnalyticsVisitSnapshots::PAGE_ROWS) {
                    yield AnalyticsVisitStep::More;
                }
            }
        }
        $outcome = $this->finish($publish);
        if ($outcome === AnalyticsVisitStep::Restart) {
            return $outcome;
        }
        if ($outcome === AnalyticsVisitStep::Published) {
            yield $outcome;
        }

        // A previous owner may have stopped immediately after the switch.
        while (Database::transaction(DatabaseNames::PRIMARY, function (): int {
            $head = $this->owner->lockForBuild($this->attempt, $this->buildGeneration);
            return AnalyticsVisitCleanup::discard($head->publishedGeneration, retired: true);
        }) > 0) {
            yield AnalyticsVisitStep::More;
        }
        return AnalyticsVisitStep::Finished;
    }

    /**
     * @return Generator<int, list<AnalyticsVisitSnapshot>> Visible versions, including unchanged predecessors
     * @throws HilosException When versions overlap or a page cannot be read
     */
    private function targetPages(): Generator
    {
        $versions = Hilos::$db->analyticsVisitSnapshots;
        $after = 0;
        do {
            $page = [];
            foreach ($versions->rebuildPage($this->buildGeneration, $after, true, false) as $version) {
                if ($after === $version->browserSessionId) {
                    throw new ValidationException('Multiple visible visit versions for one browser session.');
                }
                $after = $version->browserSessionId;
                $page[] = $version;
            }
            if (count($page) === AnalyticsVisitSnapshots::PAGE_ROWS) {
                // A duplicate just across the page boundary would otherwise fall behind the cursor.
                $versions->forSession($after, $this->buildGeneration);
            }
            yield $page;
        } while (count($page) === AnalyticsVisitSnapshots::PAGE_ROWS);
    }

    /**
     * With the same accepted input, a changed history can still require publication, and so can a
     * moved boundary alone. The whole pass can also publish to complete legacy preparation.
     *
     * @param int $candidate Any id on this source page
     * @param bool $sameInput A prior marker exists and the input cutoff is unchanged
     * @param bool $prepareTraces Keep the verified ordinary history and stage actors selected from current stored facts
     * @return ?int Newly staged version count, null on loss of the previous marker
     * @throws Throwable When selection, calculation or the group transaction fails
     */
    private function process(int $candidate, bool $sameInput, bool $prepareTraces = false): ?int
    {
        $versions = Hilos::$db->analyticsVisitSnapshots;
        // A survivor proves the entire transaction committed. Avoid expanding a large move
        // component once per member. An absorbed id must first be resolved to a survivor.
        if ($versions->forSession($candidate, $this->buildGeneration)?->fromGeneration === $this->buildGeneration) {
            return 0;
        }
        $result = (new AnalyticsVisitBuild())->calculate(
            $this->input, $candidate, $this->publishedGeneration, $this->coveredThroughTs, $this->buildGeneration, $prepareTraces,
        );
        if ($result === null || (!$prepareTraces && $sameInput && $this->unchanged($result))) {
            return 0;
        }
        return $this->stage($result);
    }

    /**
     * @param AnalyticsVisitBuildResult $result Calculated group or a prepared copy of an inherited version
     * @return ?int Number of new snapshots, null when the published basis was lost
     * @throws Throwable When validation or the group transaction fails
     */
    private function stage(AnalyticsVisitBuildResult $result): ?int
    {
        $sliceCounts = array_map(static fn (AnalyticsVisitHistory $history): int => count($history->slices), $result->histories);
        return Database::transaction(DatabaseNames::PRIMARY, function () use ($result, $sliceCounts): ?int {
            $head = $this->lock();
            if (!$this->hasBasis($head)) {
                return null;
            }
            $versions = Hilos::$db->analyticsVisitSnapshots;
            $previous = [];
            foreach ([...$result->group->sessions, ...array_keys($result->group->absorbed)] as $sessionId) {
                $old = $versions->forSession($sessionId, $this->publishedGeneration);
                if ($old?->id !== ($result->previousSnapshotIds[$sessionId] ?? null) || $old?->untilGeneration !== null) {
                    throw new ValidationException('The published visit version changed during calculation.');
                }
                if ($old !== null) {
                    $previous[] = $old;
                }
            }
            $first = $head->actions->reserve($result->freshCount);
            $next = $first;
            $ids = $versions->actions->stage($this->buildGeneration, $result, $sliceCounts);
            $slices = Hilos::$db->analyticsVisitSlices;
            foreach ($result->histories as $sessionId => $history) {
                $snapshotId = $ids[$sessionId];
                if ($history->undecided) {
                    $traces = Hilos::$db->analyticsVisitUserTraces;
                    $traces->actions->stage($snapshotId, ...$history->userIds);
                    if ($traces->countForSnapshot($snapshotId) !== $history->userTraceCount()) {
                        throw new ValidationException('The staged visit participants do not match the expected count.');
                    }
                }
                Hilos::$db->analyticsVisitHolds->actions->stage($snapshotId, ...array_values($history->holds));
                $plans = [];
                foreach ($history->visits as $plan) {
                    $plans[$plan->visitNo ?? $next++] = $plan;
                }
                if (count($plans) !== count($history->visits)) {
                    throw new ValidationException('Two visits were assigned the same number in one history.');
                }
                $records = Hilos::$db->analyticsVisitRecords->actions->stage($snapshotId, $plans);
                foreach ($plans as $number => $plan) {
                    Hilos::$db->analyticsVisitEvents->actions->stage($records[$number], $plan);
                    Hilos::$db->analyticsVisitAnchors->actions->stage($records[$number], $plan);
                }
                foreach ($history->slices as $slice) {
                    $slices->actions->create(
                        $snapshotId, $slice->visitSeq, $slice->startedTs, $slice->validFromTs, $slice->validUntilTs,
                        $slice->participantGroup, $slice->endKind, $slice->endedTs, $slice->lastPresentTs, $slice->endedByTs, $slice->incomplete,
                    );
                }
                if ($slices->countForSnapshot($snapshotId) !== $sliceCounts[$sessionId]) {
                    throw new ValidationException('The staged visit slice count does not match the calculation.');
                }
            }
            if ($next !== $first + $result->freshCount || count($ids) !== count($result->group->sessions)) {
                throw new ValidationException('The staged visit group does not match the calculation.');
            }
            foreach ($previous as $old) {
                $old->actions->setUntil($this->buildGeneration);
            }
            return count($ids);
        });
    }

    /**
     * @param AnalyticsVisitBuildResult $result Recalculation with no new marks
     * @return bool Whether flags, participant sets, slices, holds and visits match the publication, ignoring observation ids
     * @throws HilosException When the stored versions cannot be compared
     */
    private function unchanged(AnalyticsVisitBuildResult $result): bool
    {
        foreach ($result->histories as $sessionId => $history) {
            $old = Hilos::$db->analyticsVisitSnapshots->forSession($sessionId, $this->publishedGeneration);
            if ($old === null || $old->incomplete !== $history->incomplete || $old->undecided !== $history->undecided
                || $old->needsLiveness !== $history->needsLiveness || $old->hasProvisional !== $history->hasProvisional
                || $old->userTraceCount !== $history->userTraceCount()
                || $old->cubeSliceCount !== count($history->slices) || !$this->slicesMatch($old->id, $history->slices)) {
                return false;
            }
            if ($history->undecided) {
                $seen = 0;
                foreach (Hilos::$db->analyticsVisitUserTraces->forSnapshot($old->id) as $trace) {
                    if (($history->userIds[$seen] ?? null) !== $trace->userId) {
                        return false;
                    }
                    ++$seen;
                }
                if ($seen !== $old->userTraceCount) {
                    return false;
                }
            }
            $holds = $history->holds;
            foreach (Hilos::$db->analyticsVisitHolds->forSnapshot($old->id) as $hold) {
                $key = $hold->plan()->key();
                if (!isset($holds[$key])) {
                    return false;
                }
                unset($holds[$key]);
            }
            if ($holds !== []) {
                return false;
            }
            // Records are inserted in timeline order. Retained visit numbers can run backwards.
            $records = [];
            foreach (Hilos::$db->analyticsVisitRecords->forSnapshot($old->id) as $record) {
                $records[$record->id] = $record;
            }
            if (count($records) !== count($history->visits)) {
                return false;
            }
            ksort($records);
            foreach (array_values($records) as $index => $record) {
                if (!(new AnalyticsVisitStoredPlan($record))->matches($history->visits[$index])) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * @param int $snapshotId Published session version
     * @param list<AnalyticsVisitSlice> $slices Calculated states in visit sequence and validity order
     * @return bool Whether the stored intervals agree field for field, including the last interval
     * @throws HilosException When the stored intervals cannot be read
     */
    private function slicesMatch(int $snapshotId, array $slices): bool
    {
        $matched = 0;
        foreach (Hilos::$db->analyticsVisitSlices->forSnapshot($snapshotId) as $stored) {
            $slice = $slices[$matched] ?? null;
            if ($slice === null || $stored->visitSeq !== $slice->visitSeq || $stored->startedTs !== $slice->startedTs
                || $stored->validFromTs !== $slice->validFromTs || $stored->validUntilTs !== $slice->validUntilTs
                || $stored->participantGroup !== $slice->participantGroup || $stored->endKind !== $slice->endKind
                || $stored->endedTs !== $slice->endedTs || $stored->lastPresentTs !== $slice->lastPresentTs
                || $stored->endedByTs !== $slice->endedByTs || $stored->incomplete !== $slice->incomplete) {
                return false;
            }
            ++$matched;
        }
        return $matched === count($slices);
    }

    /**
     * @param AnalyticsVisitHead $head Locked build coordinates or the reread unchanged publication
     * @return bool Whether the selected marker still identifies the same input and preparation state
     * @throws HilosException When the marker cannot be read
     */
    private function hasBasis(AnalyticsVisitHead $head): bool
    {
        if ($this->marker === null) {
            return true;
        }
        $current = Hilos::$db->analyticsVisitSnapshots->publishedMarker($head);
        return $current?->id === $this->marker->id && $current->observedInputId === $this->marker->observedInputId
            && $current->cubeSliceCount === $this->marker->cubeSliceCount;
    }

    /**
     * The snapshot of the pass is older than the input guard, so under the guard the links and the
     * proof are read as they are now. A moment the publication does not carry yet must still hold for
     * every node required now; a node that was already unproven at the capture gave the pass no such
     * moment and cannot restart it. The switch installs the three boundaries of the capture together,
     * never anything committed after it.
     *
     * @param bool $publish Whether this pass changes the result or one of its boundaries
     * @return AnalyticsVisitStep Outcome after commit, or Restart if the links or the required nodes need another look
     * @throws Throwable When the switch or its verification fails
     */
    private function finish(bool $publish): AnalyticsVisitStep
    {
        try {
            return Database::transaction(DatabaseNames::PRIMARY, function () use ($publish): AnalyticsVisitStep {
                $head = $this->lock();
                $versions = Hilos::$db->analyticsVisitSnapshots;
                if (!$this->hasBasis($head)) {
                    return AnalyticsVisitStep::Restart;
                }
                if ($versions->marker($this->buildGeneration) !== null) {
                    throw new ValidationException('The new visit generation already has a marker.');
                }
                $old = $this->publishedGeneration > 0 ? $versions->marker($this->publishedGeneration) : null;

                AnalyticsVisitInputBatch::lockGuard();
                if ($this->input->hasLaterTransfer()) {
                    return AnalyticsVisitStep::Restart;
                }
                if (!$publish) {
                    $head->actions->keepPublication();
                    return AnalyticsVisitStep::Finished;
                }
                if ($this->coverageAdvances && !$this->input->isStillCovered($this->coveredThroughTs)) {
                    return AnalyticsVisitStep::Restart;
                }
                $versions->actions->markWhole($this->buildGeneration, $this->input->cutoffId, prepared: true);
                $old?->actions->setUntil($this->buildGeneration);
                $head->actions->publish($this->input->cutoffId, $this->coveredThroughTs, $this->input->throughLossId);
                return AnalyticsVisitStep::Published;
            });
        } catch (GoneAwayException | LostConnectionException $failure) {
            if ($failure->getQuery() !== DatabaseSql::COMMIT || !$this->confirmed($publish)) {
                throw $failure;
            }
            return $publish ? AnalyticsVisitStep::Published : AnalyticsVisitStep::Finished;
        }
    }

    /**
     * @param bool $publish Whether the switch would have installed this generation
     * @return bool Whether the same result, its three boundaries and the marker stand together after a lost commit reply
     * @throws Throwable When PRIMARY cannot establish the outcome
     */
    private function confirmed(bool $publish): bool
    {
        return Database::readSnapshot(DatabaseNames::PRIMARY, function () use ($publish): bool {
            $head = Hilos::$db->analyticsVisitHeads[EntityAnalyticsVisitHead::ROW_ID] ?? null;
            return $head !== null && $head->attempt === $this->attempt && $head->buildGeneration === $this->buildGeneration
                && $head->phase === self::READY && $head->publishedGeneration === ($publish ? $this->buildGeneration : $this->publishedGeneration)
                && $head->throughInputId === $this->input->cutoffId && $head->coveredThroughTs === $this->coveredThroughTs
                && $head->throughLossId === $this->input->throughLossId
                && ($publish ? Hilos::$db->analyticsVisitSnapshots->publishedMarker($head)?->cubeSliceCount === 0 : $this->hasBasis($head));
        });
    }

    /**
     * @return AnalyticsVisitHead Locked row for a still open pass
     * @throws HilosException When the build was superseded or the lock fails
     */
    private function lock(): AnalyticsVisitHead
    {
        $head = $this->owner->lockForBuild($this->attempt, $this->buildGeneration);
        if ($head->phase !== self::BUILDING || ($head->publishedGeneration ?? 0) !== $this->publishedGeneration) {
            throw new WriteNotAllowedException('The visit build is no longer open.');
        }
        return $head;
    }

    /** @throws Throwable When the caller no longer owns this build or the failure cannot be recorded */
    private function fail(): void
    {
        Database::transaction(DatabaseNames::PRIMARY, function (): void {
            $head = $this->owner->lockForBuild($this->attempt, $this->buildGeneration);
            if ($head->phase === self::BUILDING) {
                $head->actions->failBuild();
            }
        });
    }
}
