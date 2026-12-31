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
use Hilos\Hilos;
use Hilos\HilosException;
use Throwable;

/**
 * One pass of the admitted writer. The cursor dies with the instance. Only the head and the
 * committed versions determine what a replacement can use.
 */
final class AnalyticsVisitPublisher
{
    public const int RULE_VERSION = 1;
    public const string BUILDING = 'building';
    public const string READY = 'ready';
    public const string FAILED = 'failed';

    private readonly AnalyticsVisitInput $input;
    private readonly ?int $markerId;
    private bool $ended = false;

    /** @var ?Generator<int, AnalyticsVisitStep, void, AnalyticsVisitStep> Cursor for this instance alone */
    private ?Generator $steps = null;

    /**
     * @param AnalyticsVisitAuthority $owner Installed instance
     * @param int $attempt Definition attempt at the start
     * @param int $buildGeneration Unique generation of this pass
     * @param int $publishedGeneration Comparison generation, zero before publication
     * @param ?int $coveredThroughTs Explicit proof for the new result
     * @param bool $coverageChanged Whether the coverage itself requires a publication
     */
    private function __construct(
        private readonly AnalyticsVisitAuthority $owner,
        public readonly int $attempt,
        public readonly int $buildGeneration,
        public readonly int $publishedGeneration,
        private readonly ?int $coveredThroughTs,
        private readonly bool $coverageChanged,
    ) {
    }

    /**
     * Decide the basis from the current locked row. Capture input separately, without the input guard.
     *
     * @param AnalyticsVisitAuthority $owner Installed instance
     * @param ?int $coveredThroughTs Inclusive time coverage across nodes, null without proof
     * @param int $ruleVersion Version of the definition implemented by this writer
     * @return self Fresh pass, including after a crash or a late transfer
     * @throws WriteNotAllowedException When the agent must stop writing
     * @throws Throwable When the pass cannot be started
     */
    public static function start(AnalyticsVisitAuthority $owner, ?int $coveredThroughTs = null, int $ruleVersion = self::RULE_VERSION): self
    {
        $head = Database::transaction(DatabaseNames::PRIMARY, static function () use ($owner, $ruleVersion): AnalyticsVisitHead {
            $head = $owner->lockForNewAttempt();
            $head->actions->beginBuild($ruleVersion);
            return $head;
        });

        $pass = new self(
            $owner, $head->attempt, $head->buildGeneration, $head->publishedGeneration ?? 0,
            $coveredThroughTs, $head->coveredThroughTs !== $coveredThroughTs,
        );
        try {
            // A loss of coverage can reopen closed visits that have no provisional flag.
            $regressed = $head->coveredThroughTs !== null && ($coveredThroughTs === null || $coveredThroughTs < $head->coveredThroughTs);
            $marker = $regressed ? null : Hilos::$db->analyticsVisitSnapshots->publishedMarker($head);
            $pass->markerId = $marker?->id;
            $pass->input = AnalyticsVisitInput::capture($marker?->observedInputId);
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
        $livenessOnly = $this->markerId !== null && !$this->coverageChanged && $this->input->cutoffId === $this->input->throughInputId;
        foreach ($this->input->candidates($this->publishedGeneration, $this->coverageChanged) as $page) {
            if ($page === []) {
                yield AnalyticsVisitStep::More;
            }
            foreach ($page as $candidate) {
                $staged += $this->process($candidate, $livenessOnly);
                yield AnalyticsVisitStep::More;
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
        $outcome = $this->finish(!$livenessOnly || $staged > 0);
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
     * @param int $candidate Any id on this source page
     * @param bool $livenessOnly No input or definition change requires a publication
     * @return int Newly staged version count
     * @throws Throwable When selection, calculation or the group transaction fails
     */
    private function process(int $candidate, bool $livenessOnly): int
    {
        $versions = Hilos::$db->analyticsVisitSnapshots;
        // A survivor proves the entire transaction committed. Avoid expanding a large move
        // component once per member. An absorbed id must first be resolved to a survivor.
        if ($versions->forSession($candidate, $this->buildGeneration)?->fromGeneration === $this->buildGeneration) {
            return 0;
        }
        $result = (new AnalyticsVisitBuild())->calculate(
            $this->input, $candidate, $this->publishedGeneration, $this->coveredThroughTs, $this->buildGeneration,
        );
        if ($result === null || ($livenessOnly && $this->unchanged($result))) {
            return 0;
        }

        return Database::transaction(DatabaseNames::PRIMARY, function () use ($result, $versions): int {
            $head = $this->lock();
            $previous = [];
            foreach ([...$result->group->sessions, ...array_keys($result->group->absorbed)] as $sessionId) {
                $old = $versions->forSession($sessionId, $this->publishedGeneration);
                if ($old?->id !== ($result->previousSnapshotIds[$sessionId] ?? null)) {
                    throw new ValidationException('The published visit version changed during calculation.');
                }
                if ($old !== null) {
                    $previous[] = $old;
                }
            }
            $first = $head->actions->reserve($result->freshCount);
            $next = $first;
            $ids = $versions->actions->stage($this->buildGeneration, $result);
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
     * @param AnalyticsVisitBuildResult $result Recalculation with no new marks or coverage
     * @return bool Whether flags, participant sets, holds and visits match the publication, ignoring observation ids
     * @throws HilosException When the stored versions cannot be compared
     */
    private function unchanged(AnalyticsVisitBuildResult $result): bool
    {
        foreach ($result->histories as $sessionId => $history) {
            $old = Hilos::$db->analyticsVisitSnapshots->forSession($sessionId, $this->publishedGeneration);
            if ($old === null || $old->incomplete !== $history->incomplete || $old->undecided !== $history->undecided
                || $old->userTraceCount !== $history->userTraceCount()
                || $old->needsLiveness !== $history->needsLiveness || $old->hasProvisional !== $history->hasProvisional) {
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
                $plan = $history->visits[$index];
                if (!$record->matchesPlan($plan)) {
                    return false;
                }
                $anchors = $plan->anchors;
                foreach (Hilos::$db->analyticsVisitAnchors->forRecord($record->id) as $anchor) {
                    $segment = $anchors[$anchor->connectionId] ?? null;
                    if ($segment === null || $segment->startedTs !== $anchor->startedTs || $segment->lastPresentTs !== $anchor->lastPresentTs) {
                        return false;
                    }
                    unset($anchors[$anchor->connectionId]);
                }
                $events = $plan->events();
                foreach (Hilos::$db->analyticsVisitEvents->forRecord($record->id) as $event) {
                    if (!$events->valid() || !$event->matchesEvent($events->key(), $events->current())) {
                        return false;
                    }
                    $events->next();
                }
                if ($anchors !== [] || $events->valid()) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * @param bool $publish Whether this pass changes the result or its cutoff
     * @return AnalyticsVisitStep Outcome after commit, or Restart if the links need another look
     * @throws Throwable When the switch or its verification fails
     */
    private function finish(bool $publish): AnalyticsVisitStep
    {
        try {
            return Database::transaction(DatabaseNames::PRIMARY, function () use ($publish): AnalyticsVisitStep {
                $head = $this->lock();
                $versions = Hilos::$db->analyticsVisitSnapshots;
                if ($this->markerId !== null && $versions->publishedMarker($head)?->id !== $this->markerId) {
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
                $versions->actions->markWhole($this->buildGeneration, $this->input->cutoffId);
                $old?->actions->setUntil($this->buildGeneration);
                $head->actions->publish($this->input->cutoffId, $this->coveredThroughTs);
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
     * @return bool Whether the same result and marker stand together after a lost commit reply
     * @throws Throwable When PRIMARY cannot establish the outcome
     */
    private function confirmed(bool $publish): bool
    {
        return Database::readSnapshot(DatabaseNames::PRIMARY, function () use ($publish): bool {
            $head = Hilos::$db->analyticsVisitHeads[EntityAnalyticsVisitHead::ROW_ID] ?? null;
            return $head !== null && $head->attempt === $this->attempt && $head->buildGeneration === $this->buildGeneration
                && $head->phase === self::READY && $head->publishedGeneration === ($publish ? $this->buildGeneration : $this->publishedGeneration)
                && $head->throughInputId === $this->input->cutoffId && $head->coveredThroughTs === $this->coveredThroughTs
                && Hilos::$db->analyticsVisitSnapshots->publishedMarker($head) !== null;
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
