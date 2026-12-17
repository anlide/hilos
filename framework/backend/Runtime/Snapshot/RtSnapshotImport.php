<?php

declare(strict_types=1);

namespace Hilos\Runtime\Snapshot;

use Closure;
use Generator;
use Hilos\Core\Daemon\RtMetadataMap;
use Hilos\Core\Daemon\RtMetadataRead;
use Hilos\Core\Daemon\RtNativeRetirement;
use Hilos\Core\Daemon\RtStalenessBacking;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\LogicException as FrameworkLogicException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Database\Database;
use Hilos\Database\Exception\TestRollbackRefusedException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Runtime\Exception\State\RtRowCodecNotSupportedException;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Runtime\Row\RtRowBinding;
use Hilos\Runtime\Row\RtRowDescriptor;
use Hilos\Runtime\Row\RtRowPage;
use Hilos\Runtime\Row\RtRowRole;
use Hilos\Runtime\Row\RtRowRoot;
use Hilos\Runtime\RtMutation;
use Hilos\Runtime\RtRowCodec;
use Hilos\Runtime\RtRowValues;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\RtSnapshot;
use Hilos\Runtime\RtSnapshotBasis;
use Hilos\Runtime\RtStaleness;
use Hilos\Runtime\State\Collection\RtStates;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Runtime\State\Item\RtState;
use LogicException;
use SplQueue;
use Throwable;
use WeakMap;
use WeakReference;

/**
 * One snapshot generation staged into a collection or standalone item of this process, hidden
 * until it is published whole.
 *
 * The rows come in portions of one cut ({@see self::append()}), then the source's later changes
 * in their order ({@see self::appendDelta()}). Each pass ({@see self::advance()}) restores and
 * validates rows within its allowance, then builds a candidate beside the live source: the rows
 * as they will stand, a detached selector branched from the committed one, and for every row
 * that keeps its identity the values its handle will read. Until publication every reader sees
 * the last whole version. Committed changes of the live source meanwhile are handed to the
 * generation; those within its scope are superseded by it, the others are carried into the
 * candidate. They are its history, and a history outgrowing its allowance cancels this generation
 * alone - writes and ordinary delivery go on, and a retry takes a new cut.
 *
 * The caller may narrow what the generation answers for ({@see self::__construct()}): rows of the
 * scope it leaves out stand as rows outside the scope do - never replaced or swept, their live
 * changes carried - and a row of the scope missing from the cut is swept only where the caller
 * allows it; one it may not sweep stays as it lives, its live changes carried as well. A caller
 * may also have a live change within the scope cancel the generation instead of being superseded:
 * the source then changed under a cut that no longer describes it, and a retry takes a new one.
 * Such a generation hears of the source's changes from its start, while the cut still arrives in
 * portions; one before the candidate is begun cancels it or is passed over, as the rows the
 * candidate begins at hold it already. A refusal stays a refusal - the cut itself is broken, and
 * taking it again would refuse again.
 *
 * The stale marks of the source are prepared beside the candidate as well, last: the live marks
 * less those of the rows the generation sweeps, prepared again when either changes.
 *
 * Publication ({@see self::publish()}) checks the generation is still current and switches the
 * roots in one step without visiting a row - the stale marks of the collection by one assignment
 * among them; the announcements, read straight off the generation's own maps of swept and arrived
 * rows, and the settling of the kept rows' handles follow in portions, applied-remote and with the
 * context the staging began in.
 *
 * Generations, candidates and their history are process-local copy machinery of one source, not
 * a replicated collection of Hilos::$rt (docs/agents/framework-first.md,
 * docs/agents/runtime/rt-context.md).
 * A worker stages the snapshots its master streams to it through here, and drops the copy of a
 * collection nobody reads there any more with an empty one; a master stages through here the
 * snapshots a linked node streams of the areas it owns.
 */
final class RtSnapshotImport
{
    /** Logical bytes of appended portions this generation holds unprepared at most */
    public const int DEFAULT_RESERVE_BYTES = 262144;

    /** Logical bytes of later changes and live history this generation retains at most */
    public const int DEFAULT_HISTORY_BYTES = 4194304;

    private RtSnapshotStatus $status = RtSnapshotStatus::Building;

    private readonly RtSnapshotBasis $basis;

    /** @var ?WeakReference<RtStates<RtState>> Collection staged into, null for a standalone item */
    private ?WeakReference $collection = null;

    /** @var ?WeakReference<RtState> Standalone item staged into, null for a collection */
    private ?WeakReference $item = null;

    private ?int $epoch = null;

    private ?RtRowCodec $codec = null;

    private readonly ?string $acceptKey;

    private readonly ?string $requestId;

    private bool $inputFinished = false;

    /** @var SplQueue<array{string, RtRowValues, int}> Appended rows not prepared yet, with the reserve each frees */
    private SplQueue $input;

    private int $reserved = 0;

    /** @var SplQueue<RtMutation> Later changes not applied yet */
    private SplQueue $deltas;

    /** @var SplQueue<array{string, ?RtState, ?RtState, ?RtRowValues, int}> Committed live changes not carried yet */
    private SplQueue $history;

    private int $historyBytes = 0;

    /** @var RtStalenessBacking<array{?RtState, ?RtRowValues}> Restored rows in input order, including deletions */
    private RtStalenessBacking $staged;

    /** @var RtMetadataMap<true> Rows of the scope missing from the cut that may not be swept */
    private RtMetadataMap $unswept;

    private ?RtWorkDriver $step = null;

    /** @var ?RtMetadataRead<RtState> Rows of the source at the staging point, null until the candidate is begun */
    private ?RtMetadataRead $live = null;

    private bool $merged = false;

    /** @var RtStalenessBacking<RtState> Rows of the candidate, in their order */
    private RtStalenessBacking $candidate;

    private ?RtVersionStore $versions = null;

    private ?RtPreparedBatch $batch = null;

    private bool $versionChanged = false;

    private ?RtRowRoot $root = null;

    /** @var ?WeakMap<RtRowBinding, array{RtRowDescriptor, RtRowDescriptor}> Values and baselines of kept rows */
    private ?WeakMap $generation = null;

    /** Draft of a standalone item, null for a collection or nothing to publish */
    private ?RtState $draft = null;

    /** @var RtStalenessBacking<RtRowValues> Rows that arrived, by id; after publication, those not announced yet */
    private RtStalenessBacking $arrived;

    /** @var RtStalenessBacking<RtRowValues> Rows swept, with their former values; after publication, those not announced yet */
    private RtStalenessBacking $swept;

    /** Marks prepared beside the staged rows. */
    private ?RtStalenessBacking $stale = null;

    /** Revision of the source's marks {@see self::$stale} was prepared at, null when it is to be prepared */
    private ?int $staleRevision = null;

    /** Last logical loss already included in the prepared marks or checked against them */
    private ?int $staleLossRevision = null;

    private ?Closure $whenPublished = null;

    /** @var ?Closure(string): void Observation of the live row before preparing its staged replacement */
    private ?Closure $beforeRowReplacement = null;

    /** @var ?Closure(string, bool, RtRowValues): void Callback on the published row's announcement turn */
    private ?Closure $afterRowPublication = null;

    private bool $canceledByLiveChange = false;

    /**
     * @param string $collectionKey Collection or standalone item to stage into
     * @param RtSnapshotScope $scope Rows the generation replaces
     * @param int $cutRevision Source revision the portions were cut at; later changes follow it in order
     * @param int $reserveBytes Unprepared portion bytes this generation accepts at most
     * @param int $historyLimit Later-change and live-history bytes it retains before it cancels itself
     * @param ?Closure(string, ?string): bool $leavesOut Tells, by row id and set, a row of the scope the generation
     *     leaves out: it is never replaced or swept, and its live changes are carried; null leaves out none
     * @param ?Closure(string, ?string): bool $maySweep Tells, by row id and set, a row of the scope missing from the
     *     cut the generation may sweep; any other stays as it lives, its live changes carried; null sweeps every one
     * @param bool $liveChangeCancels Whether a live change of a row within the scope cancels the generation rather
     *     than being superseded by it, from the generation's start on
     */
    public function __construct(
        public readonly string $collectionKey,
        public readonly RtSnapshotScope $scope,
        public readonly int $cutRevision,
        private readonly int $reserveBytes = self::DEFAULT_RESERVE_BYTES,
        private readonly int $historyLimit = self::DEFAULT_HISTORY_BYTES,
        private readonly ?Closure $leavesOut = null,
        private readonly ?Closure $maySweep = null,
        private readonly bool $liveChangeCancels = false,
    ) {
        $this->input = new SplQueue();
        $this->deltas = new SplQueue();
        $this->history = new SplQueue();
        $this->staged = new RtStalenessBacking();
        $this->candidate = new RtStalenessBacking();
        $this->arrived = new RtStalenessBacking();
        $this->swept = new RtStalenessBacking();
        $this->unswept = new RtMetadataMap();
        $this->basis = new RtSnapshotBasis();
        $this->acceptKey = ExecutionContext::currentAcceptKey();
        $this->requestId = ExecutionContext::currentRequestId();
        $collection = Hilos::$rt?->getStateCollection($collectionKey);
        if ($collection !== null) {
            $this->collection = WeakReference::create($collection);
            $this->epoch = $collection->snapshotEpoch();
            if ($liveChangeCancels) {
                $collection->watchStaging($this);
            }

            return;
        }
        $item = Hilos::$rt?->getStateItem($collectionKey);
        if ($item === null) {
            $this->status = RtSnapshotStatus::Canceled;

            return;
        }
        $this->item = WeakReference::create($item);
    }

    /** An abandoned generation releases what it holds; one already published leaves its handles to settle on their own. */
    public function __destruct()
    {
        $this->cancel();
    }

    /**
     * Takes one portion of the cut in, within the generation's reserve. A closed generation ignores it.
     *
     * @param RtSnapshotPortion $portion Rows of the cut, in its order
     * @throws FrameworkLogicException When the input was finished or the reserve is still full
     */
    public function append(RtSnapshotPortion $portion): void
    {
        if ($this->isClosed()) {
            return;
        }
        if ($this->inputFinished) {
            throw new FrameworkLogicException('An RT snapshot generation takes no portion after its input finished');
        }
        if ($this->reserved > 0 && $this->reserved + $portion->bytes > $this->reserveBytes) {
            throw new FrameworkLogicException('An RT snapshot portion arrived beyond the reserve of its generation');
        }
        $this->reserved += $portion->bytes;
        $last = count($portion->ids) - 1;
        foreach ($portion->ids as $position => $id) {
            $this->input->enqueue([$id, $portion->values[$position]->retain(RtRowRole::Candidate), $position === $last ? $portion->bytes : 0]);
        }
    }

    /** The cut is complete: nothing more of it will be appended. */
    public function finishInput(): void
    {
        $this->inputFinished = true;
    }

    /**
     * Takes one later change of the source in, after the ones before it. A ready generation is
     * building again until the change is applied; a closed one ignores it, and one that would
     * retain more history than it may is canceled.
     *
     * @param RtMutation $delta Committed change of the source after the cut
     * @throws LogicException When the change's lease has closed
     */
    public function appendDelta(RtMutation $delta): void
    {
        if ($this->isClosed() || $this->status === RtSnapshotStatus::Published) {
            return;
        }
        if ($this->retainHistory(RtRowPage::OVERHEAD_BYTES + $delta->values()->rootIn($delta->arena)->logicalBytes)) {
            $this->deltas->enqueue($delta);
            $this->status = RtSnapshotStatus::Building;
        }
    }

    /**
     * @internal A committed change of the live source while this generation stages into it, handed
     * over by the source itself; carried into the candidate unless the generation supersedes it. A
     * generation built to be canceled by a live change within its scope is canceled by it instead,
     * and hears of the changes from its start: one before its candidate is begun is not retained, as
     * the rows the candidate begins at hold it already.
     *
     * @param string $id Row id
     * @param ?RtState $previous Row before the change
     * @param ?RtState $next Row after it, null for a removal
     * @param ?RtRowValues $values Committed values after it
     * @throws LogicException When the values' lease has closed
     */
    public function noteLive(string $id, ?RtState $previous, ?RtState $next, ?RtRowValues $values): void
    {
        if ($this->isClosed() || $this->status === RtSnapshotStatus::Published) {
            return;
        }
        if ($this->liveChangeCancels && $this->covers($id, self::setKeyOf($next ?? $previous))) {
            $this->close(RtSnapshotStatus::Canceled);
            $this->canceledByLiveChange = true;

            return;
        }
        if ($this->live === null) {
            return;
        }
        $bytes = RtRowPage::OVERHEAD_BYTES + ($values?->rootIn(RtRowArena::process())->logicalBytes ?? 0);
        if ($this->retainHistory($bytes)) {
            $this->history->enqueue([$id, $previous, $next, $values?->retain(RtRowRole::Ordinary), $bytes]);
            $this->status = RtSnapshotStatus::Building;
        }
    }

    /**
     * @internal Runs on the usual preparation budget for a row this import replaces or sweeps.
     * @param Closure(string): void $observe Reads the still-published row
     */
    public function beforeRowReplacement(Closure $observe): void
    {
        $this->beforeRowReplacement = $observe;
    }

    /**
     * @internal The caller's own bookkeeping of this generation, run inside publication once the
     * roots are switched and before anybody hears of it - the origin of the rows that arrived and
     * of those swept, for one. It is handed the generation's own maps of them, prepared during the
     * passes, not a copy or a list built at publication: publication visits no row, and a caller
     * that walks or keeps them does so on its own account. Not run for a generation that is never
     * published.
     *
     * @param Closure(iterable<string, RtRowValues>, iterable<string, RtRowValues>): void $settle Reads the rows
     *     that arrived and those swept by id, finishing both walks before it returns
     */
    public function whenPublished(Closure $settle): void
    {
        $this->whenPublished = $settle;
    }

    /**
     * @internal Runs before each row's announcement, on the ordinary RT budget after the switch.
     * @param Closure(string, bool, RtRowValues): void $observe Row id, whether it arrived, and its values or the values swept
     */
    public function afterRowPublication(Closure $observe): void
    {
        $this->afterRowPublication = $observe;
    }

    /**
     * Prepares within the allowance: rows, later changes, the candidate and the history first,
     * the announcements and the settling of kept rows after publication.
     *
     * @param RtWorkBudget $budget Allowance of this pass
     * @return RtSnapshotStatus Where the generation stands after this pass
     * @throws LogicException When a page lease or the selector broke under the generation
     * @throws InvalidArgumentException When the allowance refuses a request
     * @throws HilosException Whatever a subscriber raises on a published announcement
     */
    public function advance(RtWorkBudget $budget): RtSnapshotStatus
    {
        if ($this->isClosed()) {
            return $this->status;
        }
        if ($this->status !== RtSnapshotStatus::Published && !$this->isCurrent()) {
            $this->close(RtSnapshotStatus::Canceled);

            return $this->status;
        }
        try {
            while (true) {
                if ($this->step === null) {
                    $unit = $this->nextUnit();
                    if ($unit === null) {
                        break;
                    }
                    $this->step = new RtWorkDriver($unit);
                }
                $this->step->advance($budget);
                if (!$this->step->isFinished()) {
                    return $this->status;
                }
                $this->step = null;
            }
        } catch (InvalidFormatException | RtRowCodecNotSupportedException $refused) {
            $this->fail(RtSnapshotStatus::Refused);

            return $this->status;
        } catch (HilosException | LogicException $broken) {
            $this->fail(RtSnapshotStatus::Canceled);
            throw $broken;
        } catch (Throwable $unexpected) {
            $this->fail(RtSnapshotStatus::Canceled);
            throw new LogicException('The RT snapshot generation failed: ' . $unexpected->getMessage(), 0, $unexpected);
        }
        if ($this->status === RtSnapshotStatus::Building && $this->isComplete()) {
            $this->status = RtSnapshotStatus::Ready;
        }

        return $this->status;
    }

    /**
     * Switches the source to this generation in one step, visiting no row: rows, selector, the
     * values of kept rows, the view cache and the stale marks prepared beside them, then the
     * caller's own bookkeeping. A
     * generation no longer current - its runtime, mount or whole-source incarnation changed - is
     * canceled instead, and one that took a change since it was ready is building again; the next
     * {@see self::advance()} tells which.
     *
     * @param ?RtStalenessBacking<float> $receivedMarks Prepared worker IPC marks already rechecked at this publication
     * @throws FrameworkLogicException When the generation is not ready, or a transaction is open
     * @throws LogicException When a lease or the previous generation's settling broke
     * @throws TestRollbackRefusedException When a test rollback scope is closing
     */
    public function publish(?RtStalenessBacking $receivedMarks = null): void
    {
        if ($this->status !== RtSnapshotStatus::Ready) {
            throw new FrameworkLogicException('Only a ready RT snapshot generation can be published');
        }
        if (Database::runtimeTransactionLevel() !== null) {
            throw new FrameworkLogicException('An RT snapshot generation is published outside any transaction');
        }
        if (!$this->isCurrent()) {
            $this->close(RtSnapshotStatus::Canceled);

            return;
        }
        if (!$this->isComplete()) {
            $this->status = RtSnapshotStatus::Building;

            return;
        }
        $collection = $this->collection?->get();
        if ($collection !== null) {
            if ($this->versionChanged) {
                $this->versions->apply($this->batch);
            }
            $this->batch?->cancel();
            $collection->closeStaging($this);
            $collection->installStaged($this->candidate, $this->versions, $this->generation, $this->scope->isWhole());
            Hilos::$rt?->getRtCollection($this->collectionKey)?->clearCache();
            RtStaleness::install(
                $this->collectionKey, $receivedMarks ?? $this->stale, preservesFreshness: $receivedMarks === null && !$this->scope->isWhole(),
            );
        } else {
            if ($this->collectionKey === ProtectedModeRuntime::RT_ITEM && $receivedMarks !== null && $this->draft === null) {
                $this->close(RtSnapshotStatus::Refused);

                return;
            }
            $this->publishItem();
            if ($receivedMarks !== null) {
                RtStaleness::install($this->collectionKey, $receivedMarks);
            }
        }
        $this->status = RtSnapshotStatus::Published;
        if ($this->whenPublished !== null) {
            ($this->whenPublished)($this->arrived->currentEntries(), $this->swept->currentEntries());
        }
        $this->releaseCandidate();
    }

    /**
     * @return bool Whether a live change within the scope canceled the generation: a writer of its
     *     area the cut did not see, rather than a lost cut, an outgrown history or a changed source
     */
    public function wasCanceledByLiveChange(): bool
    {
        return $this->canceledByLiveChange;
    }

    /** Ends an unpublished generation at once; what it held retires with its last reference. */
    public function cancel(): void
    {
        if (!$this->isClosed() && $this->status !== RtSnapshotStatus::Published) {
            $this->close(RtSnapshotStatus::Canceled);
        }
    }

    /** Ends the host's reading pass, releasing announcements still held after publication. */
    public function retire(): void
    {
        if ($this->status !== RtSnapshotStatus::Published) {
            $this->cancel();
            return;
        }
        $this->step?->cancel();
        $this->step = null;
        $this->arrived = new RtStalenessBacking();
        $this->swept = new RtStalenessBacking();
        $this->afterRowPublication = null;
    }

    /**
     * @return ?Generator<int, RtWork, int, void> Next bounded unit of work, null when this pass has none
     * @throws LogicException When the selector's lease has closed
     * @throws RtRowCodecNotSupportedException When the source's rows have not migrated
     * @throws TestRollbackRefusedException When a test rollback scope is closing
     */
    private function nextUnit(): ?Generator
    {
        $collection = $this->collection?->get();
        if ($this->status === RtSnapshotStatus::Published) {
            $announced = $this->announceNext($this->swept, false) ?? $this->announceNext($this->arrived, true);
            if ($announced !== null) {
                return $announced;
            }
            if ($collection !== null && !$collection->isSettled()) {
                return self::settleOne($collection);
            }

            return null;
        }
        if (!$this->input->isEmpty()) {
            return $this->prepareInput(...$this->input->dequeue());
        }
        if (!$this->inputFinished) {
            return null;
        }
        if ($this->item !== null) {
            if (!$this->deltas->isEmpty()) {
                return $this->prepareDelta($this->deltas->dequeue());
            }

            return $this->draft === null && !$this->merged ? $this->prepareItem() : null;
        }
        if (!$this->merged) {
            if (!$this->deltas->isEmpty()) {
                return $this->prepareDelta($this->deltas->dequeue());
            }

            return $this->merge($collection);
        }
        if (!$this->deltas->isEmpty()) {
            return $this->prepareDelta($this->deltas->dequeue());
        }
        if (!$this->history->isEmpty()) {
            return $this->carry(...$this->history->dequeue());
        }
        if (!$collection->isSettled()) {
            return self::settleOne($collection);
        }
        if ($this->staleRevision !== RtStaleness::materializedRevision($this->collectionKey)) {
            return $this->prepareStale();
        }
        if ($this->staleLossRevision !== RtStaleness::lossRevision()) {
            return $this->checkLaterReplicaLosses();
        }

        return null;
    }

    /**
     * Takes the next row off one of the generation's maps, in the map's own order, and announces
     * it; the map lets go of it as it does.
     *
     * @param RtStalenessBacking<RtRowValues> $rows Swept or arrived rows not announced yet
     * @param bool $created Whether they arrived rather than were swept
     * @return ?Generator<int, RtWork, int, void> Its announcement, null when the map is done
     */
    private function announceNext(RtStalenessBacking $rows, bool $created): ?Generator
    {
        $entry = $rows->takeFirst();
        if ($entry === null) {
            return null;
        }

        return $this->announce($created, ...$entry);
    }

    /**
     * Prepares the source's stale marks as they will stand once published: the live marks of the
     * collection, less those of the rows the generation sweeps - a row that no longer exists cannot
     * be out of date. Marks or sweeps changing after it make it due again.
     *
     * @return Generator<int, RtWork, int, void> One live mark per step, one step at least
     */
    private function prepareStale(): Generator
    {
        yield new RtWork();
        $this->staleRevision = RtStaleness::materializedRevision($this->collectionKey);
        $this->staleLossRevision = RtStaleness::lossRevision();
        $stale = new RtStalenessBacking();
        yield from RtStaleness::cut($this->collectionKey)->visit(function (string $id, float $since) use ($stale): void {
            if ($this->swept->current($id) === null) {
                $stale->write($id, $since);
            }
        });
        $this->stale = $stale;
    }

    /** @return Generator<int, RtWork, int, void> One later loss checked per step without rebuilding for unrelated collections */
    private function checkLaterReplicaLosses(): Generator
    {
        $through = RtStaleness::lossRevision();
        if (yield from RtStaleness::hasUnmaterializedLossSince($this->collectionKey, $this->staleLossRevision, $through)) {
            $this->staleRevision = null;
        } else {
            $this->staleLossRevision = $through;
        }
    }

    /**
     * @param string $id Row id of the cut
     * @param RtRowValues $values Its values
     * @param int $reserve Reserve the row frees once prepared
     * @return Generator<int, RtWork, int, void> Restore and validation of the row
     * @throws InvalidFormatException When the row's validator refuses it
     * @throws RtRowCodecNotSupportedException When the source's rows have not migrated
     */
    private function prepareInput(string $id, RtRowValues $values, int $reserve): Generator
    {
        $restored = yield from $this->restore($values);
        $this->reserved -= $reserve;
        if ($this->covers($id, self::setKeyOf($restored))) {
            $this->stage($id, $restored, $values);
        }
    }

    /**
     * @param RtMutation $delta Later change of the source
     * @return Generator<int, RtWork, int, void> Its row restored, then staged or carried into the candidate
     * @throws InvalidFormatException When the row's validator refuses it or its identity is malformed
     * @throws RtRowCodecNotSupportedException When the source's rows have not migrated
     * @throws LogicException When a lease has closed
     */
    private function prepareDelta(RtMutation $delta): Generator
    {
        $this->historyBytes -= RtRowPage::OVERHEAD_BYTES + $delta->values()->rootIn($delta->arena)->logicalBytes;
        $record = $delta->after() ?? $delta->before();
        $id = yield from self::text($record->identity()->id());
        $restored = null;
        $values = null;
        if ($delta->type() !== TableMutationType::Delete) {
            $values = $record->values()->retain(RtRowRole::Candidate);
            $restored = yield from $this->restore($values);
            $setKey = self::setKeyOf($restored);
        } else {
            yield new RtWork();
            $setKey = $this->setKeyIn($record->values());
        }
        if (!$this->covers($id, $setKey)) {
            return;
        }
        if ($this->item !== null) {
            $this->draft = null;
            $this->merged = false;
        }
        if (!$this->merged) {
            $this->stage($id, $restored, $values);

            return;
        }
        yield from $this->place($id, $restored, $values);
    }

    /**
     * @param string $id Row id
     * @param ?RtState $restored Restored row, null for a deletion
     * @param ?RtRowValues $values Its values
     */
    private function stage(string $id, ?RtState $restored, ?RtRowValues $values): void
    {
        $previous = $this->staged->current($id);
        if ($previous !== null && $previous[0] === null) {
            // A row created again after its removal goes to the end, as it does at the source.
            $this->staged->write($id, null);
        }
        $this->staged->write($id, [$restored, $values]);
    }

    /**
     * Begins the candidate at one committed point and walks the source's rows of that point once:
     * rows outside the scope or left out of it stay, rows inside it are kept, replaced or swept -
     * or stay as well where the caller does not allow the sweep - then the rows that are new follow.
     *
     * @param RtStates<RtState> $collection Source staged into
     * @return Generator<int, RtWork, int, void> Candidate preparation, one row per step at least
     * @throws FrameworkLogicException When a transaction is open
     * @throws LogicException When the selector's lease has closed
     * @throws TestRollbackRefusedException When a test rollback scope is closing
     */
    private function merge(RtStates $collection): Generator
    {
        if (Database::runtimeTransactionLevel() !== null) {
            throw new FrameworkLogicException('An RT snapshot generation is prepared outside any transaction');
        }
        [$this->live, $this->versions, $this->root] = $collection->openStaging($this);
        $this->batch = $this->versions->begin();
        $this->generation = new WeakMap();
        foreach ($this->live->entries() as $entry) {
            yield new RtWork();
            if ($entry === null) {
                continue;
            }
            [$id, $row] = $entry;
            $this->candidate->write($id, $row);
            $setKey = self::setKeyOf($row);
            if (!$this->covers($id, $setKey)) {
                continue;
            }
            $staged = $this->staged->current($id);
            if ($staged !== null) {
                [$restored, $values] = $staged;
                $this->staged->write($id, null);
                yield from $this->place($id, $restored, $values);
            } elseif ($this->maySweep === null || ($this->maySweep)($id, $setKey)) {
                yield from $this->place($id, null, null);
            } else {
                $this->unswept->put($id, true);
            }
        }
        foreach ($this->staged->capture()->entries() as $staged) {
            yield new RtWork();
            if ($staged !== null) {
                [$id, [$restored, $values]] = $staged;
                yield from $this->place($id, $restored, $values);
            }
        }
        $this->staged = new RtStalenessBacking();
        $this->merged = true;
    }

    /**
     * Puts one row of the generation into the candidate: a row standing there since the staging
     * point keeps its identity and reads the new values through its handle once published;
     * anything else stands as the restored row itself; a deletion sweeps the id.
     *
     * @param string $id Row id within the scope
     * @param ?RtState $restored Restored and validated row, null to sweep the id
     * @param ?RtRowValues $values Its values
     * @return Generator<int, RtWork, int, void> Candidate and selector change
     * @throws InvalidFormatException When a stored identity is malformed
     * @throws LogicException When a lease has closed or the selector refuses the change
     */
    private function place(string $id, ?RtState $restored, ?RtRowValues $values): Generator
    {
        if ($this->beforeRowReplacement !== null) {
            yield new RtWork();
            ($this->beforeRowReplacement)($id);
        }
        $collection = $this->collection?->get();
        $current = $this->candidate->current($id);
        $this->arrived->write($id, null);
        $this->unswept->forget($id);
        $this->staleRevision = null;
        if ($restored === null) {
            if ($current !== null) {
                $this->candidate->write($id, null);
                $previous = yield from $this->changeVersion($id, null, null, false);
                if ($previous !== null && $current === $this->live?->value($id)) {
                    $this->swept->write($id, $previous);
                }
            }

            return;
        }
        $kept = $current !== null && $current === $this->live?->value($id) && $current::class === $restored::class;
        if ($kept) {
            $current->stageSnapshotValues($restored, $this->root, $this->generation);
        } else {
            // A row standing as itself reads its resident values through the root too, until settled.
            $restored->stageSnapshotValues($restored, $this->root, $this->generation);
            $collection?->holdStaged($restored);
            $this->candidate->write($id, $restored);
        }
        $this->swept->write($id, null);
        $this->arrived->write($id, $values);
        yield from $this->changeVersion($id, self::setKeyOf($restored), $values, $kept);
    }

    /**
     * Carries one committed live change into the candidate, unless the generation supersedes it: a
     * row of the scope it neither brought nor swept is not superseded.
     *
     * @param string $id Row id
     * @param ?RtState $previous Row before the change
     * @param ?RtState $next Row after it, null for a removal
     * @param ?RtRowValues $values Committed values after it
     * @param int $bytes History it retained
     * @return Generator<int, RtWork, int, void> Candidate and selector change
     * @throws InvalidFormatException When a stored identity is malformed
     * @throws LogicException When a lease has closed or the selector refuses the change
     */
    private function carry(string $id, ?RtState $previous, ?RtState $next, ?RtRowValues $values, int $bytes): Generator
    {
        yield new RtWork();
        $this->historyBytes -= $bytes;
        if ($this->covers($id, self::setKeyOf($next ?? $previous)) && $this->unswept->get($id) === null) {
            return;
        }
        $this->candidate->write($id, $next);
        yield from $this->changeVersion($id, $next === null ? null : self::setKeyOf($next), $values, $previous !== null && $previous === $next);
    }

    /**
     * Writes one row change into the candidate selector, as the source writes its own.
     *
     * @param string $id Row id
     * @param ?string $setKey Set the row stands in after the change
     * @param ?RtRowValues $values Values after the change, null for a removal
     * @param bool $kept Whether the same row object stays under the id
     * @return Generator<int, RtWork, int, ?RtRowValues> Values the id held in the candidate before, null for none
     * @throws InvalidFormatException When a stored identity is malformed
     * @throws LogicException When a lease has closed or the selector refuses the change
     */
    private function changeVersion(string $id, ?string $setKey, ?RtRowValues $values, bool $kept): Generator
    {
        $arena = $this->versions->arena;
        $set = $values === null || $setKey === null ? null : yield from RtRowWriter::encode($setKey, $arena);
        $identity = yield from RtPreparedIdentity::prepare(yield from RtRowWriter::encode($id, $arena), $set);
        $existing = yield from $this->batch->find($identity);
        $before = $existing?->values()->retain(RtRowRole::Ordinary);
        if ($existing !== null && !$kept) {
            yield from $this->batch->change(TableMutationType::Delete, $existing);
            $this->versionChanged = true;
            $existing = null;
        }
        if ($values !== null) {
            $incarnation = $existing?->incarnation() ?? $this->collection?->get()?->nextIncarnation() ?? 0;
            $record = yield from RtPreparedRow::prepare($identity, $values, $values, $incarnation);
            yield from $this->batch->change($existing === null ? TableMutationType::Create : TableMutationType::Update, $record);
            $this->versionChanged = true;
        }

        return $before;
    }

    /**
     * @return Generator<int, RtWork, int, void> The standalone item's draft, patched with the one
     *     row the generation brought for it and validated whole; nothing to draft for no row
     * @throws InvalidFormatException When the row's validator refuses it
     * @throws RtRowCodecNotSupportedException When the item's row has not migrated
     */
    private function prepareItem(): Generator
    {
        yield new RtWork();
        $this->merged = true;
        $item = $this->item?->get();
        if ($item === null) {
            return;
        }
        [$restored, $values] = $this->staged->current($item->getId()) ?? [null, null];
        if ($restored === null) {
            return;
        }
        $codec = $item->rowCodec();
        $draft = $item->draftRow();
        yield from $codec->patch($draft, $values->reader());
        $out = new RtRowWriter(RtRowArena::process(), RtRowRole::Transient);
        yield from $codec->export($draft, $out);
        $full = yield from $out->finish();
        yield from $codec->restore($full->reader());
        $this->draft = $draft;
        $this->arrived->write($item->getId(), $values);
    }

    /**
     * Publishes the standalone item's draft in one descriptor swap; no row, no change.
     *
     * @throws FrameworkLogicException When the draft is not one of the item's own
     * @throws LogicException When a lease has closed
     */
    private function publishItem(): void
    {
        $item = $this->item?->get();
        if ($item === null || $this->draft === null) {
            return;
        }
        if ($this->collectionKey === ProtectedModeRuntime::RT_ITEM) {
            Hilos::$ac?->invalidateProtectedMode();
            Hilos::$rt?->noteProtectedModeChanged();
        }
        try {
            $item->publishDraft($this->draft);
            $item->adoptSnapshotBaseline();
        } catch (InvalidFormatException $malformed) {
            throw new LogicException('A published RT item lost its upload identities: ' . $malformed->getMessage(), 0, $malformed);
        }
    }

    /**
     * @param bool $created Whether the row arrived rather than was swept
     * @param string $id Row id
     * @param RtRowValues $values Its values, or the values it had
     * @return Generator<int, RtWork, int, void> One announcement, applied-remote, in the staging's context
     * @throws HilosException Whatever a subscriber raises
     */
    private function announce(bool $created, string $id, RtRowValues $values): Generator
    {
        if ($this->afterRowPublication !== null) {
            yield new RtWork();
            ($this->afterRowPublication)($id, $created, $values);
        }
        yield new RtWork();
        $change = $created
            ? SourceChange::rtCreated($this->collectionKey, $id, $values, $this->acceptKey, $this->requestId)
            : SourceChange::rtDeleted($this->collectionKey, $id, $values, $this->acceptKey, $this->requestId);
        SourceChangeBus::whileApplyingRemote(static function () use ($change): void {
            SourceChangeBus::publish($change);
        });
    }

    /**
     * @param RtStates<RtState> $collection Source whose kept handles settle
     * @return Generator<int, RtWork, int, void> One handle settled
     */
    private static function settleOne(RtStates $collection): Generator
    {
        yield new RtWork();
        $collection->settleOne();
    }

    /**
     * @param RtRowValues $values Whole row
     * @return Generator<int, RtWork, int, RtState> Restored, validated, unpublished row
     * @throws InvalidFormatException When the row's validator refuses it
     * @throws RtRowCodecNotSupportedException When the rows have not migrated
     */
    private function restore(RtRowValues $values): Generator
    {
        if ($this->codec === null) {
            $collection = $this->collection?->get();
            $item = $this->item?->get();
            $stateClass = $collection === null ? null : $collection::STATE_CLASS;
            if ($item !== null) {
                $this->codec = $item->rowCodec();
            } elseif ($stateClass !== null && is_subclass_of($stateClass, RtState::class)) {
                $this->codec = $stateClass::rowCodecOfClass();
            } else {
                throw new RtRowCodecNotSupportedException('The RT source of a snapshot generation has no row class to restore');
            }
        }

        return yield from $this->codec->restore($values->reader());
    }

    /**
     * @param int $bytes History about to be retained
     * @return bool Whether it fits; when it does not, this generation is canceled
     */
    private function retainHistory(int $bytes): bool
    {
        if ($this->historyBytes + $bytes > $this->historyLimit) {
            $this->close(RtSnapshotStatus::Canceled);

            return false;
        }
        $this->historyBytes += $bytes;

        return true;
    }

    /**
     * @param string $id Row id
     * @param ?string $setKey Set the row stands in, null for nobody's set
     * @return bool Whether the generation answers for the row: within its scope and not left out of it
     */
    private function covers(string $id, ?string $setKey): bool
    {
        return $this->scope->admits($id, $setKey) && ($this->leavesOut === null || !($this->leavesOut)($id, $setKey));
    }

    /** @return bool Whether everything up to publication is done and nothing is pending */
    private function isComplete(): bool
    {
        return $this->inputFinished && $this->input->isEmpty() && $this->deltas->isEmpty() && $this->history->isEmpty() && $this->step === null
            && ($this->item !== null ? $this->merged : $this->merged && ($this->collection?->get()?->isSettled() ?? false)
                && $this->staleRevision === RtStaleness::materializedRevision($this->collectionKey)
                && $this->staleLossRevision === RtStaleness::lossRevision());
    }

    /** @return bool Whether the runtime, the mount and the whole-source incarnation staged into still answer */
    private function isCurrent(): bool
    {
        if (!$this->basis->isCurrent()) {
            return false;
        }
        $collection = $this->collection?->get();
        $source = Hilos::$rt?->getStateCollection($this->collectionKey) ?? Hilos::$rt?->getStateItem($this->collectionKey);

        return $source !== null && $source === ($collection ?? $this->item?->get())
            && ($collection === null || $collection->snapshotEpoch() === $this->epoch);
    }

    /**
     * A failure before publication closes the generation; one after it - a subscriber refusing an
     * announcement - costs that unit alone, and the published generation goes on with the rest.
     *
     * @param RtSnapshotStatus $status Canceled or Refused
     */
    private function fail(RtSnapshotStatus $status): void
    {
        if ($this->status === RtSnapshotStatus::Published) {
            $this->step = null;

            return;
        }
        $this->close($status);
    }

    /** @return bool Whether the generation was canceled or refused */
    private function isClosed(): bool
    {
        return $this->status === RtSnapshotStatus::Canceled || $this->status === RtSnapshotStatus::Refused;
    }

    /**
     * @param RtSnapshotStatus $status Canceled or Refused
     */
    private function close(RtSnapshotStatus $status): void
    {
        $this->status = $status;
        $this->step?->cancel();
        $this->step = null;
        RtNativeRetirement::retireQueue($this->input);
        $this->input = new SplQueue();
        $this->reserved = 0;
        RtNativeRetirement::retireQueue($this->deltas);
        $this->deltas = new SplQueue();
        RtNativeRetirement::retireQueue($this->history);
        $this->history = new SplQueue();
        $this->historyBytes = 0;
        $this->arrived = new RtStalenessBacking();
        $this->swept = new RtStalenessBacking();
        $this->afterRowPublication = null;
        $this->draft = null;
        $this->batch?->cancel();
        $this->collection?->get()?->closeStaging($this);
        $this->releaseCandidate();
    }

    /**
     * Lets go of the candidate's rows, selector, generation and stale marks; their leases retire with
     * their last reference. The maps of swept and arrived rows go as they are announced.
     */
    private function releaseCandidate(): void
    {
        $this->live = null;
        $this->staged = new RtStalenessBacking();
        $this->candidate = new RtStalenessBacking();
        $this->unswept = new RtMetadataMap();
        $this->batch = null;
        $this->versions = null;
        $this->generation = null;
        $this->stale = null;
        $this->staleRevision = null;
        $this->staleLossRevision = null;
        $this->draft = null;
        $this->beforeRowReplacement = null;
    }

    /**
     * @param ?RtState $row Row to read
     * @return ?string Set the row stands in, as {@see RtState::touchedSetKeys()} reads it; null for none
     */
    private static function setKeyOf(?RtState $row): ?string
    {
        if ($row === null || $row::SET_VIA === '') {
            return null;
        }
        $value = $row->{$row::SET_VIA};

        return is_scalar($value) ? (string)$value : null;
    }

    /**
     * @param RtRowValues $values Whole row of the source
     * @return ?string Set the row stands in, read on the field its class names; null for none
     * @throws InvalidFormatException When the values are not a field map
     * @throws LogicException When the lease closed
     */
    private function setKeyIn(RtRowValues $values): ?string
    {
        $collection = $this->collection?->get();
        $stateClass = $collection === null ? null : $collection::STATE_CLASS;
        if ($stateClass === null || !is_subclass_of($stateClass, RtState::class) || $stateClass::SET_VIA === '') {
            return null;
        }
        $value = $values->field($stateClass::SET_VIA)?->toNative();

        return is_scalar($value) ? (string)$value : null;
    }

    /**
     * @param RtRowValues $text Segmented key
     * @return Generator<int, RtWork, int, string> The key, its bytes charged as they are read
     * @throws InvalidFormatException When the value is not text
     * @throws LogicException When the lease closed
     */
    private static function text(RtRowValues $text): Generator
    {
        $out = '';
        $cursor = $text->reader()->text();
        while (($part = yield from $cursor->advance()) !== null) {
            $left = strlen($part);
            while ($left > 0) {
                $left -= yield new RtWork($left);
            }
            $out .= $part;
        }

        return $out;
    }
}
