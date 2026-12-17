<?php

declare(strict_types=1);

namespace Hilos\Runtime\Stream;

use Hilos\Core\Daemon\RtMetadataMap;
use Hilos\Core\Daemon\RtNativeRetirement;
use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Core\Daemon\SignalHoldIndex;
use Hilos\Core\Daemon\RtStalenessBacking;
use Hilos\Core\Daemon\RtStalenessRead;
use Closure;
use Generator;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\ReadyWork;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Sync\DTO\RtSyncSignalDataInterface;
use Hilos\Runtime\RtStaleness;
use Hilos\Runtime\Snapshot\RtSnapshotScope;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Utils\Helpers\RandomHelper;
use Hilos\Utils\Logger;
use LogicException;
use Random\RandomException;
use SplQueue;
use Throwable;
use WeakReference;

/**
 * Both directions of the ordinary RT stream on one channel instance - a worker's link to its
 * master, or one node session, whichever link carries it - and the acknowledgement automaton of each.
 *
 * Sending: an operation is cut into parts of at most {@see RtSyncStreamFrame::MAX_PART_BYTES}
 * bytes, and a non-final part is followed by the next only after the receiver answered it
 * `next` - one part of credit, never more. A new operation starts once the previous one's final
 * part is out, while its position is fewer than {@see self::WINDOW_OPERATIONS} past the earliest
 * one still waiting for its closing answer: the window is measured as a distance between positions,
 * not as a count of the ones waiting, so the sending end never runs further ahead of a position it
 * waits for than the receiving end remembers. Writing to the socket is not an acknowledgement: an
 * operation is done when the receiver answers `applied`, and `refused` or `gap` is logged as the
 * loss it is.
 *
 * An operation's position in the stream is the revision it was taken under - one count for writes
 * and snapshots, spent only once the operation is built - so the positions run in the order the host
 * gave the operations in, and the receiver hears of every one of them: an operation that cannot be
 * written before its first part leaves a skip in its position. The skip takes a place of the window
 * until it is answered `skipped`, as an operation's final part does.
 *
 * What went out and is not answered is kept as bytes: the last part of every operation waiting for
 * its closing answer, a skip waiting for its own, and the part waiting for its `next` - at most
 * {@see self::WINDOW_OPERATIONS} frames, each with the mark the host gave when it was written
 * ({@see RtSyncStreamKeptFrame}). An answer frees its frame. The host may say it has no writer for
 * a while: then the channel cuts no new part - a part cut into nothing could not be cut again, a
 * snapshot is read out of its cut once - and writes no answer, nor a skip: an operation is dropped
 * only once it is cut. Once the host has a writer again it goes on through
 * {@see self::resumeOnWriter()}: the frames kept are handed to it to be written again, and the
 * stream goes on where it stood - a write or a snapshot already begun is not begun again.
 *
 * The link carries other frames too, and the host says which of them keep their order against
 * the operations - the signals to agents and other frames the far end reads against its RT copy:
 * such a frame, written while an operation the host gave the channel before is not out to its
 * final part, waits here, and goes right behind that final part - ahead of any operation given
 * after it ({@see self::writeInTurn()}). Without that, a signal written after a write would reach
 * the other end between the write's parts, or ahead of its first one while the pass had no time
 * to cut it. The channel's own parts and answers are written at once.
 *
 * The host may wait for the answers ({@see self::afterAnswered()}). A wait counts the operations
 * taken before it, whatever their kind - they share one revision - and holds until each of them is
 * answered: `applied`, `refused` or `gap`, before its end or to its final part; one closed with an
 * empty final part counts once that part is answered, and one dropped before its first part counts
 * at once, whatever becomes of the skip written in its place. Writing a part is no answer, and an
 * operation taken after the wait holds nothing. A host whose channel is over - a worker's link closed, a node session ended - ends its waits
 * ({@see self::endAnswerWaits()}). A change of writer ends none: the channel and its waits go on on the
 * next writer. The channel keeps no timer of its own - its host's own end bounds a wait.
 *
 * Receiving: only the expected part of the expected sequence moves the position, and a stream opens
 * at the first one - part zero of sequence one, or a skip there. An old
 * generation (another stream id), a repeated or earlier part, a part from ahead and an answer
 * nobody waits for leave it where it is; a repeated final is never applied again. A repeat is
 * answered all the same, as its first answer may have been lost on the way: the last part taken of
 * the operation being received with `next` once it is read, a part or a skip of a position already
 * closed with the closing answer that position got - the answers of the last
 * {@see self::CLOSED_POSITIONS} positions this end went past are remembered, by position and
 * whatever order they closed in, and `gap` is not among them, as it answers a position ahead and
 * closes none - and the last part of an operation not answered yet with nothing, its answer coming
 * once it is applied. Any other repeat is logged and left. A part that
 * does not read is refused and closes its sequence. A skip in the expected position - the place of
 * an operation its sender dropped before its first part - closes that position with nothing to
 * apply and is answered `skipped`, in its turn among the parts received: its answer is written
 * once it is read, as a part's is, never ahead of the reading of what came before it. A skip
 * anywhere else is judged as a part there is. A final part is answered once the host has
 * applied its operation and queued its further delivery, through the settle callback. A host that
 * applies in portions hands the apply back as work: the channel advances it on the budget of its
 * pumps, the host answers at its end, and the next operation is read only after it.
 *
 * A snapshot of a collection is an operation of the same stream ({@see self::sendSnapshot()}): cut
 * when the channel takes it, it is read on the other end behind every write taken before it and
 * ahead of every write taken after it. The receiving host is handed it at its head, before its
 * rows, and hands its staging back as work; each row reaches it once the part holding it is read,
 * and the next part is read only once the host has taken the rows before it, so neither end holds
 * the snapshot whole. The host answers once it has published or refused the snapshot; a refusal
 * before the end gives up the rest of it, and the next operation is read only after the answer.
 * A master streams them to its workers, and a node hands the areas it owns of a collection to a
 * linked node's master through them.
 *
 * A refused operation holds its row: the row's later operations would land on a base that missed
 * it, so they are refused unread until the row has a base again - a snapshot of its collection
 * published on this end ({@see self::recover()}) or a new channel instance. Operations of other
 * rows go on. Meanwhile this end's copy of the row is frozen, and says so: the hold marks it stale
 * from the moment it began, and the recovery lifts the mark - in this process ({@see RtStaleness}),
 * or through the host where others read this end's copy: a master tells the workers that read it.
 *
 * Framework-first: the positions, credit and queues - the frames of another kind waiting for their
 * turn and the waits for answers among them - the frames kept for another writer and the closing
 * answers remembered for a repeat are process-local state of this channel instance, as
 * a socket's write buffer is - not a Hilos::$rt collection. Only the local host reads this bookkeeping.
 * The stream id is minted per instance: a channel that outlives its writer keeps its id, positions and
 * credit, and a new channel - a new node session, a new worker link - is a new epoch. The id only has
 * to not collide with the previous epoch of the same host - nobody gains anything by guessing it - so
 * it is drawn from the tolerant random axis.
 */
final class RtSyncStreamChannel
{
    /**
     * @var int Positions the sending direction may be out to past the earliest one whose closing answer is still
     *      awaited, that one counted: no more operations than this wait for their final answer
     */
    public const int WINDOW_OPERATIONS = 64;
    /** @var int Operations taken but not begun, beyond which the channel has no room for more */
    public const int OUTBOX_OPERATIONS = 128;
    /** Positions the receiving direction remembers for repeats from the sender's window. */
    private const int CLOSED_POSITIONS = self::WINDOW_OPERATIONS;

    /** @var int A single detached thaw-ledger visit under process retirement */
    private const int RETIRE_THAW_STEPS = 1;

    /** Stream id of this instance's sending direction */
    public readonly string $streamId;

    /** @var SplQueue<RtSyncStreamOperation|RtSyncStreamSnapshot> Operations taken and not begun */
    private SplQueue $outbox;
    /** @var SplQueue<RtSyncStreamFrame> Answers owed by this channel while its writer is busy */
    private SplQueue $pendingAnswers;

    /** @var array<int, RtSyncStreamSnapshot> Cuts still open to metadata changes, by outgoing revision */
    private array $unstartedSnapshots = [];

    /** @var ?Closure(self): void Seals applicable replica loss cuts before an outgoing change */
    private ?Closure $replicaFreezePreparation = null;

    /** @var ?SplQueue<Closure(self): bool> Captured finite ranges awaiting loss reservation on this transport */
    private ?SplQueue $replicaFreezeAdmissions = null;
    private int $replicaFreezeAdmissionTail = 0;
    private int $replicaFreezeAdmitted = 0;
    private ?int $replicaFreezePumpTail = null;

    /** @var ?RtMetadataMap<Closure(RtSyncStreamOperation|RtSyncStreamSnapshot): bool> Gates by loss position */
    private ?RtMetadataMap $snapshotFreezeGuards = null;
    private ?SignalHoldIndex $snapshotFreezePositions = null;
    private ?int $lastCheckedFreeze = null;
    private ?int $blockingFreeze = null;

    /** @var ?SplQueue<Generator<int, void>> Unpacked worker notices blocking their original outgoing positions */
    private ?SplQueue $freezeTurnPreparations = null;

    /** Original worker's positions, allocated only on a master-to-worker link. */
    private ?RtWorkerThawTurns $workerThawTurns = null;

    private bool $workerOutgoingRetired = false;

    /** Revision of the last operation taken, which is that operation's position in the stream */
    private int $revision = 0;
    private ?RtSyncStreamEncoder $encoder = null;
    /** Operation the encoder cuts, until its final part: a snapshot's stale rows may still change before its first */
    private RtSyncStreamOperation|RtSyncStreamSnapshot|null $sending = null;
    /** Revision of the operation the encoder cuts: the position its parts, or the skip in its place, go out under */
    private int $sendingRevision = 0;
    /**
     * @var SplQueue<array{
     *     0: int,
     *     1: Closure,
     *     2?: ?Closure(): bool,
     *     3?: bool,
     *     4?: ?SplQueue<array{Closure(): void, ?Closure(): void}>,
     *     5?: ?Closure(): void,
     * }>
     *      Ordinary host writes in turn order, including the physical boundary of a peer continuation.
     */
    private SplQueue $behind;
    /** Number of ordinary host writes already taken, used to merge the two queues at release. */
    private int $behindTaken = 0;
    /** Peer continuations still behind a physical boundary in $behind. */
    private int $waitingPeerFollowers = 0;
    /** @var ?SplQueue<SplQueue<array{Closure(): void, ?Closure(): void}>> Logical continuations past their physical boundary */
    private ?SplQueue $readyPeerFollowers = null;
    /** @var ?SplQueue<RtWindowTurn> Reassessments and publications ordered by RT revision and preceding ordinary writes */
    private ?SplQueue $windowTurns = null;
    private ?ReadyWork $windowTurnWake = null;
    private ?EventLoop $windowTurnLoop = null;
    private ?int $windowTurnBlockedAt = null;
    private int $sentPart = -1;
    private bool $awaitingNext = false;
    /** Refused worker freeze notices owed before the current snapshot can send another part. */
    private int $startedSnapshotHolds = 0;
    /**
     * @var array<int, int> Part each position written to its end waits an answer to, by revision, until it is
     *      answered: the final part of an operation sent whole, part zero of a skip
     */
    private array $awaiting = [];
    /**
     * @var array<int, true> The operations sent whole among them, by revision, until each is answered: the ones a
     *      wait for answers holds for. A skip is not among them - the operation it stands for counted when it was dropped
     */
    private array $awaitingOperations = [];
    /**
     * @var array<int, RtSyncStreamKeptFrame> Last frame written of each position the receiver has not answered to
     *      it, by revision: a final part or a skip until its closing answer, any other part until its `next`
     */
    private array $kept = [];
    /**
     * @var SplQueue<array{int, Closure(): void}> Waits for answers, each with the revision of the last operation taken
     *      before it, in the order the host asked
     */
    private SplQueue $answerWaits;

    private ?string $incomingStreamId = null;
    private int $expectedSequence = 1;
    private int $expectedPart = 0;
    /** Terminal prefix of this channel's incoming sequence. It lives with the channel across writers. */
    private int $incomingCompletedThrough = 0;
    private int $lastRevision = 0;
    /** @var array<string, array<string, true>> Rows of a refused operation, by collection and state id, until recovery */
    private array $heldRows = [];
    /** @var array<int, ?object> Host receipts of final parts accepted and not yet settled, by sequence */
    private array $receipts = [];
    /** @var array<int, true> Open positions the receiver went past, in ascending sequence order */
    private array $unanswered = [];
    /** @var array<int, array<string, RtStalenessBacking<float>>> Worker freeze notices received after accepted parts, by position */
    private array $receivedFreezes = [];
    /**
     * @var array<int, RtSyncStreamFrame> Closing answer of each closed position among the last
     *      {@see self::CLOSED_POSITIONS} this end went past, by sequence
     */
    private array $closingAnswers = [];
    /** @var SplQueue<RtSyncStreamFrame> Parts and skips accepted and not yet read */
    private SplQueue $incoming;
    private ?RtSyncStreamDecoder $decoder = null;
    /** @var ?Generator<int, RtWork, int, mixed> Reading of the part at the head of the incoming queue */
    private ?Generator $step = null;
    /** @var ?Generator<int, RtWork, int, mixed> A whole operation's apply the host handed back, until it ends */
    private ?Generator $delivering = null;
    /** @var ?Closure(bool): void Answer of the operation being applied, for an apply that raised */
    private ?Closure $deliveringAnswer = null;
    /** Snapshot handed to the host at its head, until it is answered or given up */
    private ?RtSyncStreamSnapshot $receiving = null;
    /** The host's answer to that snapshot, null until it gave one */
    private ?bool $receivingVerdict = null;
    /** Final part of that snapshot once it was read, null while its parts are still read */
    private ?RtSyncStreamFrame $receivingFinal = null;

    private bool $pumping = false;
    private bool $pumpAgain = false;
    /**
     * Whether the host's channel is over - a worker's link closed, a node session ended - so no part comes any more
     * ({@see self::close()}). Framework-first: state of this channel instance, as {@see $pumping} and {@see $emitting}
     * are; only the channel reads it, and it ends with the channel - the worker link or the node session that owns it.
     */
    private bool $closed = false;
    /** Whether the channel is writing a frame of its own */
    private bool $emitting = false;

    /**
     * @param Closure(RtSyncStreamFrame): void $write Writes one frame to the channel
     * @param Closure(RtSyncStreamOperation|RtSyncStreamSnapshot, Closure(bool, ?SignalDispatch): void, ?object, ?SignalDispatch): ?Generator $deliver
     *        Applies a received operation and queues its further delivery, then settles it: true once applied, false when
     *        refused; a host applying in portions returns that work, yielding RtWork, and settles at its end. The third
     *        argument is the host's receipt of the operation's final part, null without one. A snapshot comes at its
     *        head with no receipt yet ({@see RtSyncStreamSnapshot::receipt()}); its rows follow as they are read, so
     *        its host returns its staging as work, and one that returns none refuses a snapshot not read whole
     * @param ?Closure(self, ?SignalDispatch): void $wake Schedules {@see self::pump()} on the host's RT pass; null pumps at once
     * @param ?Closure(): void $readAll Told when a pump has read every part received and handed on their operations,
     *        for a host that holds its other input behind them ({@see self::isReading()})
     * @param ?Closure(): ?object $receipt Takes the host's receipt of a final part when it is accepted, before it
     *        waits to be read: what the host must know as of the operation's arrival rather than of its apply
     * @param ?Closure(string, list<string>, ?float, ?SignalDispatch): void $staleness Marks this end's copy of held rows of a
     *        collection frozen since the given moment, or current again with null; null marks them in this
     *        process alone ({@see RtStaleness})
     * @param ?Closure(): bool $hasWriter Whether the host has a writer for this channel's frames now; without one no
     *        new part is cut and no answer is written, until the host goes on through {@see self::resumeOnWriter()}.
     *        Null always has one: a worker's link to its master lives as long as the channel
     * @param ?Closure(): int $mark What the host says of its own writing as a part is written, kept with the part
     *        ({@see RtSyncStreamKeptFrame::$mark}): on a link that carries other frames it must send again, the place
     *        among them the part went out at. Null gives no mark
     * @param ?Closure(): bool $hasWriteSlot Whether the writer can take one whole frame now
     * @param ?Closure(self): void $wakeAfterIncomingAdvance Schedules a host pass when the incoming terminal prefix
     *        advances. The host processes work waiting on that prefix in its own pass.
     * @param ?Closure(): void $onGap Ends the owning session on a gap for an awaited part or skip. The channel
     *        leaves the outgoing position and its waits to the owner. Null settles the answer locally.
     */
    public function __construct(
        private readonly Closure $write,
        private readonly Closure $deliver,
        private readonly ?Closure $wake = null,
        private readonly ?Closure $readAll = null,
        private readonly ?Closure $receipt = null,
        private readonly ?Closure $staleness = null,
        private readonly ?Closure $hasWriter = null,
        private readonly ?Closure $mark = null,
        private readonly ?Closure $hasWriteSlot = null,
        private readonly ?Closure $wakeAfterIncomingAdvance = null,
        private readonly ?Closure $onGap = null,
    ) {
        $this->streamId = RandomHelper::hex(RtSyncStreamFrame::STREAM_ID_BYTES);
        $this->outbox = new SplQueue();
        $this->pendingAnswers = new SplQueue();
        $this->behind = new SplQueue();
        $this->answerWaits = new SplQueue();
        $this->incoming = new SplQueue();
    }

    /**
     * Takes one committed RT write for this channel's sending direction.
     *
     * @param RtSyncSignalDataInterface $data RT sync carrier
     * @param ?string $originNodeId Peer node the write happened on, or null on worker IPC
     * @param bool $partialOwner Whether the origin holds only part of the right over the collection
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @throws InvalidFormatException When the carrier is no RT sync one, or its row holds a value a runtime row cannot
     *     carry; the write then takes no revision, so no position of the stream is left without a frame
     * @throws LogicException When a segmented lease already closed; no revision is taken either
     * @throws InvalidArgumentException Never: a fresh allowance is valid
     */
    public function send(
        RtSyncSignalDataInterface $data,
        ?string $originNodeId = null,
        bool $partialOwner = false,
        ?SignalDispatch $origin = null,
    ): void
    {
        if ($this->workerOutgoingRetired) {
            return;
        }
        $this->observeReplicaFreezePreparation();
        // The revision is spent once the operation is built: the receiver waits for every position in turn.
        $this->outbox->enqueue(RtSyncStreamOperation::fromSignalData($data, $this->revision + 1, $originNodeId, $partialOwner));
        ++$this->revision;
        $this->wakeUp($origin);
    }

    /**
     * Takes one snapshot of a collection for this channel's sending direction, cut here and now: every
     * write taken before it reaches the other end ahead of it, and every write taken after it is read
     * there only behind it. Its rows are read out of the cut as its parts are written.
     *
     * @param string $collectionKey Collection to cut
     * @param RtSnapshotScope $scope Rows the snapshot covers
     * @param ?string $originNodeId Peer node the rows come from, or null on worker IPC
     * @param bool $partialOwner Whether the origin holds only part of the right over the collection
     * @param array<string, float>|RtStalenessRead $staleRows Moments this end's copy of rows froze, by id; only a master's stream to its
     *     worker carries any
     * @param ?int $announcement Number of the worker's interest report the snapshot answers; only a master's stream
     *     to its worker carries one
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @return ?RtSyncStreamSnapshot Exact queued cut, absent after worker output retirement
     * @throws InvalidFormatException When a standalone row's set field is malformed; the snapshot then takes no
     *     revision, so no position of the stream is left without a frame
     * @throws LogicException When the source's version pages have closed; no revision is taken either
     * @throws InvalidArgumentException Never: a fresh allowance is valid
     */
    public function sendSnapshot(
        string $collectionKey,
        RtSnapshotScope $scope,
        ?string $originNodeId = null,
        bool $partialOwner = false,
        array|RtStalenessRead $staleRows = [],
        ?int $announcement = null,
        ?SignalDispatch $origin = null,
    ): ?RtSyncStreamSnapshot {
        if ($this->closed || $this->workerOutgoingRetired) {
            return null;
        }
        $this->observeReplicaFreezePreparation();
        // The revision is spent once the snapshot is cut: the receiver waits for every position in turn.
        $snapshot = RtSyncStreamSnapshot::cut(
            $this->revision + 1, $collectionKey, $scope, $originNodeId, $partialOwner, $staleRows, $announcement,
        );
        $this->outbox->enqueue($snapshot);
        ++$this->revision;
        $this->unstartedSnapshots[$this->revision] = $snapshot;
        $this->wakeUp($origin);

        return $snapshot;
    }

    /** @return int Last position taken in this direction, whether written or still queued */
    public function outgoingRevision(): int
    {
        return $this->revision;
    }

    /** @return int Last position in the contiguous prefix of applied, refused or skipped incoming positions, initially zero */
    public function incomingCompletedThrough(): int
    {
        return $this->incomingCompletedThrough;
    }

    /**
     * Includes a freeze in snapshots whose first part has not left this link, without changing their row cuts.
     *
     * @internal Only the master-to-worker sender carries freshness metadata.
     *
     * @param string $collectionKey Collection whose rows froze
     * @param array<string, float> $staleRows Effective moments of the announced rows, by id
     * @param int $afterRevision Last position before these rows' thaw, or zero when no thaw separates the cut from the freeze
     * @throws LogicException When a queued snapshot has no sending cut
     */
    public function includeStalenessInUnstartedSnapshots(string $collectionKey, array $staleRows, int $afterRevision = 0): void
    {
        if ($staleRows === []) {
            return;
        }
        foreach ($this->outbox as $operation) {
            if ($operation instanceof RtSyncStreamSnapshot && $operation->collectionKey === $collectionKey
                && $operation->revision > $afterRevision) {
                $operation->includeStaleRows($staleRows);
            }
        }
        if ($this->sentPart < 0 && $this->sending instanceof RtSyncStreamSnapshot && $this->sending->collectionKey === $collectionKey
            && $this->sending->revision > $afterRevision) {
            $this->sending->includeStaleRows($staleRows);
        }
    }

    /** @param ?Closure(self): void $prepare Original worker slot's outstanding replica loss preparations */
    public function setReplicaFreezePreparation(?Closure $prepare): void
    {
        $this->replicaFreezePreparation = $prepare;
    }

    /** Seals original loss positions before an outgoing admission or continuation can move them. */
    public function observeReplicaFreezePreparation(): void
    {
        $this->replicaFreezePreparation?->__invoke($this);
    }

    /** @param Closure(self): bool $advance One visit within the captured tail, true when it is exhausted */
    public function queueReplicaFreezeAdmission(Closure $advance): void
    {
        ($this->replicaFreezeAdmissions ??= new SplQueue())->enqueue($advance);
        ++$this->replicaFreezeAdmissionTail;
    }

    /** Advances the same captured admission whether the stream or the departure needs it next. */
    public function advanceReplicaFreezeAdmission(): void
    {
        $admissions = $this->replicaFreezeAdmissions;
        if ($admissions !== null && !$admissions->isEmpty() && $admissions->bottom()($this)) {
            $admissions->dequeue();
            ++$this->replicaFreezeAdmitted;
        }
    }

    /**
     * @param int $loss Exact loss reservation on this link
     * @param Closure(RtSyncStreamOperation|RtSyncStreamSnapshot): bool $blocked Whether the part still owes preparation
     */
    public function holdFreezePreparation(int $loss, Closure $blocked): void
    {
        ($this->snapshotFreezeGuards ??= new RtMetadataMap())->put((string)$loss, $blocked);
        ($this->snapshotFreezePositions ??= new SignalHoldIndex())->add($loss);
    }

    /** @param int $loss Exact loss whose snapshot preparation has finished */
    public function releaseFreezePreparation(int $loss): void
    {
        $this->snapshotFreezeGuards?->forget((string)$loss);
        $this->snapshotFreezePositions?->remove($loss);
    }

    /**
     * @param string $collectionKey Collection affected by the original loss
     * @param int $throughRevision Last cut already taken when the loss was recorded
     * @param array<string, float> $marks Bounded batch of effective freeze times
     * @param array<string, int> $afterThaw Positions preceding the thaw, when the freeze is for a newer episode
     * @return Generator<int, void> One cut position per preparation step
     * @throws LogicException When an outgoing snapshot has no sending cut
     */
    public function prepareFreezeMetadata(string $collectionKey, int $throughRevision, array $marks, array $afterThaw): Generator
    {
        $first = $this->sending instanceof RtSyncStreamSnapshot && $this->sentPart < 0
            ? $this->sendingRevision : ($this->outbox->isEmpty() ? $this->revision + 1 : $this->outbox->bottom()->revision);
        for ($position = $first; $position <= $throughRevision; ++$position) {
            $snapshot = $this->unstartedSnapshots[$position] ?? null;
            if ($snapshot !== null && $snapshot->collectionKey === $collectionKey) {
                $applicable = [];
                foreach ($marks as $stateId => $since) {
                    if ($position > ($afterThaw[$stateId] ?? 0)) {
                        $applicable[$stateId] = $since;
                    }
                }
                $snapshot->includeStaleRows($applicable);
            }
            yield;
        }
    }

    /**
     * Reserve a freshness notice in the existing write turn. The preparation owner wakes the link when it is ready.
     *
     * @param Closure(): bool $ready Whether the visit has prepared all its notices for this turn
     * @param Closure(): bool $write Writes one prepared notice and answers whether it was the last
     */
    public function reserveFreezeTurn(Closure $ready, Closure $write): void
    {
        $this->behind->enqueue([$this->revision, $write, $ready]);
    }

    /**
     * Records the peer publication in the same FIFO, opening it immediately on an idle stream.
     *
     * @param object $owner Exact turn receipt kept by the peer cursor
     * @param Closure(): bool $ready Whether the visit can release or open the turn
     * @param Closure(): bool $write Visits the turn after the preceding writes
     */
    public function reservePeerFreezeTurn(object $owner, Closure $ready, Closure $write): void
    {
        $idle = !$this->emitting && !$this->hasBehindWrites() && !$this->hasPeerFreezeFollowers()
            && $this->encoder === null && $this->outbox->isEmpty();
        ($this->windowTurns ??= new SplQueue())->enqueue(new RtWindowTurn(
            $this->revision, $this->behindTaken + $this->behind->count(), $write, $ready, 0, $owner,
        ));
        if ($idle) {
            $write();
        }
    }

    /**
     * @param object $owner Exact peer turn whose final part took a position
     * @param ?SplQueue<array{Closure(): void, ?Closure(): void}> $followers Logical work tied to this exact publication
     * @throws LogicException When a segmented lease closed or a work protocol broke
     * @throws InvalidFormatException When an RT preparation cannot be packed
     * @throws InvalidArgumentException Never: a fresh allowance is valid
     */
    public function releasePeerFreezeTurn(object $owner, ?SplQueue $followers = null): void
    {
        if ($this->firstWindowTurn()?->peerOwner === $owner) {
            $this->windowTurns->dequeue();
            if ($followers !== null && !$followers->isEmpty()) {
                $this->readyPeerFreezeFollowers($followers);
            } elseif ($this->hasBehindWrites() || $this->hasWritableFrame()) {
                $this->wakeUp();
            }
        }
    }

    /**
     * The ordinary worker notice takes its turn before preparation yields. Incoming parts and
     * answers can still advance. The outgoing encoder waits for the bounded metadata visits.
     *
     * @param Generator<int, void> $preparation Effect-free initial yield followed by bounded work
     * @param Closure(): bool $write Writes one prepared notice and answers whether it was the last
     * @throws LogicException When a segmented lease closed or a work protocol broke
     * @throws InvalidFormatException When an RT preparation cannot be packed
     * @throws InvalidArgumentException Never: a fresh allowance is valid
     */
    public function prepareFreezeTurn(Generator $preparation, Closure $write): void
    {
        if ($this->closed) {
            return;
        }
        $finished = false;
        $tracked = (static function () use ($preparation, &$finished): Generator {
            yield from $preparation;
            $finished = true;
        })();
        // The preparation queue keeps the captures. The reserved write can also be discarded after it.
        $pending = WeakReference::create($tracked);
        $this->reserveFreezeTurn(
            static fn (): bool => $pending->get()?->valid() !== true,
            static function () use (&$finished, $write): bool {
                return !$finished || $write();
            },
        );
        $this->freezeTurnPreparations ??= new SplQueue();
        $this->freezeTurnPreparations->enqueue($tracked);
        $this->wakeUp();
    }

    /**
     * @internal
     * @return RtWorkerThawTurns Queued positions and issued thaws of the original worker
     */
    public function workerThawTurns(): RtWorkerThawTurns
    {
        if ($this->workerThawTurns === null) {
            $this->workerThawTurns = new RtWorkerThawTurns();
            if ($this->closed) {
                $this->workerThawTurns->close();
            }
        }

        return $this->workerThawTurns;
    }

    /** @internal Ends worker positions with the physical link, allowing incoming work to finish separately. */
    public function retireWorkerThawTurns(): void
    {
        $this->cancelFreezePreparations();
        if ($this->workerThawTurns !== null) {
            $this->workerThawTurns->close();
            ($this->wake)?->__invoke($this, null);
        }
    }

    /**
     * Ends outgoing work on the original worker link and transfers its cuts and positions to the process.
     *
     * @param ?Closure(Generator<int, int>): void $retireWindows Owner of the original window turns
     */
    public function retireWorkerOutgoing(?Closure $retireWindows = null): void
    {
        if ($this->workerOutgoingRetired) {
            return;
        }
        $this->workerOutgoingRetired = true;
        $this->replicaFreezePreparation = null;
        $discard = $this->takeUnsentWrites($retireWindows);
        RtNativeRetirement::retireQueue($this->outbox);
        $this->outbox = new SplQueue();
        if ($discard !== null) {
            RtNativeRetirement::schedule($discard);
        }
        RtNativeRetirement::retireQueue($this->answerWaits);
        $this->answerWaits = new SplQueue();
        RtNativeRetirement::detach($this->unstartedSnapshots);
        $this->snapshotFreezeGuards = null;
        $positions = $this->snapshotFreezePositions;
        $this->snapshotFreezePositions = null;
        if ($positions !== null && !$positions->isEmpty()) {
            RtNativeRetirement::schedule(static function () use ($positions): bool {
                $position = $positions->successor(null);
                if ($position !== null) {
                    $positions->remove($position);
                }
                return !$positions->isEmpty();
            });
        }
        RtNativeRetirement::detach($this->kept);
        RtNativeRetirement::detach($this->awaiting);
        RtNativeRetirement::detach($this->awaitingOperations);
        $cut = $this->sending === null ? [] : [$this->sending];
        $encoder = $this->encoder;
        $this->sending = null;
        $this->encoder = null;
        RtNativeRetirement::detach($cut);
        if ($encoder !== null) {
            RtNativeRetirement::schedule(static function () use ($encoder): bool {
                $encoder->cancel();
                return false;
            });
        }
        $turns = $this->workerThawTurns;
        if ($turns !== null) {
            $turns->close();
            RtNativeRetirement::schedule(static fn (): bool => $turns->retire(new RtWorkBudget(self::RETIRE_THAW_STEPS)));
        }
        $this->close();
    }

    /**
     * The receiving worker has lost its daemon link. Transfer the import and unread input to
     * the process release pass, including the last reader of an unpublished candidate.
     */
    public function retireWorkerInput(): void
    {
        $this->closed = true;
        $this->receiving?->lose();
        $input = [$this->delivering, $this->step, $this->receiving, $this->decoder];
        $this->delivering = null;
        $this->deliveringAnswer = null;
        $this->step = null;
        $this->decoder = null;
        $this->endSnapshot();
        RtNativeRetirement::detach($input);
        RtNativeRetirement::detach($this->receivedFreezes);
        RtNativeRetirement::retireQueue($this->incoming);
        $this->incoming = new SplQueue();
    }

    /** @internal Releases unfinished ordinary freeze preparations when their host writes are abandoned. */
    public function cancelFreezePreparations(): void
    {
        if ($this->replicaFreezeAdmissions !== null) {
            RtNativeRetirement::retireQueue($this->replicaFreezeAdmissions);
            $this->replicaFreezeAdmissions = null;
            $this->replicaFreezeAdmitted = $this->replicaFreezeAdmissionTail;
            $this->replicaFreezePumpTail = null;
        }
        if ($this->freezeTurnPreparations !== null) {
            RtNativeRetirement::retireQueue($this->freezeTurnPreparations);
            $this->freezeTurnPreparations = null;
        }
    }

    /**
     * @internal Only the master-to-worker sender holds a started cut for a separate freeze notice.
     * @param string $collectionKey Collection whose freeze notice was refused
     * @return ?int Exact position held, if its first part has left and its final part has yet to leave
     */
    public function holdStartedSnapshot(string $collectionKey): ?int
    {
        if ($this->sentPart < 0 || !$this->sending instanceof RtSyncStreamSnapshot || $this->sending->collectionKey !== $collectionKey) {
            return null;
        }
        ++$this->startedSnapshotHolds;

        return $this->sendingRevision;
    }

    /**
     * @param int $position Position whose continuation needed the notice
     * @return bool Whether that position can still send more parts
     */
    public function continuesHeldSnapshot(int $position): bool
    {
        return $this->sendingRevision === $position && $this->startedSnapshotHolds > 0 && $this->sending instanceof RtSyncStreamSnapshot;
    }

    /** @param int $position Exact position of a freeze notice delivered by the owner */
    public function releaseStartedSnapshot(int $position): void
    {
        if ($this->continuesHeldSnapshot($position)) {
            --$this->startedSnapshotHolds;
        }
    }

    /**
     * A standalone worker notice can arrive after a cut starts on the wire and before its head is decoded.
     *
     * @internal Worker IPC only.
     * @param string $collectionKey Collection the notice freezes
     * @param list<string> $stateIds Rows named by the notice
     * @param float $since Moment the rows froze at the master
     */
    public function noteReceivedFreeze(string $collectionKey, array $stateIds, float $since): void
    {
        $positions = $this->unanswered;
        if ($this->expectedPart > 0) {
            $positions[$this->expectedSequence] = true;
        }
        foreach (array_keys($positions) as $position) {
            $marks = $this->receivedFreezes[$position][$collectionKey] ??= new RtStalenessBacking();
            foreach ($stateIds as $stateId) {
                $current = $marks->current($stateId);
                if ($current === null || $since < $current) {
                    $marks->write($stateId, $since);
                }
            }
        }
    }

    /**
     * @param RtSyncStreamSnapshot $snapshot Worker snapshot about to publish at its IPC revision
     * @return ?RtStalenessBacking<float> Original position's freezes, with a revision for publication recheck
     */
    public function receivedFreezesAfterCut(RtSyncStreamSnapshot $snapshot): ?RtStalenessBacking
    {
        return $this->receivedFreezes[$snapshot->revision][$snapshot->collectionKey] ?? null;
    }

    /**
     * Writes a frame of another kind to this channel's link in its turn: at once when every
     * operation taken before it is out to its final part, otherwise right behind the final part of
     * the last of them, before any operation taken after it - the frame never waits for those. An
     * operation dropped or answered before its end is out as far as it goes. A host writes through
     * here every frame of its own the other end must read behind the writes sent before it - the
     * signals to agents, the access re-decisions of pages, a worker's word that an agent's work is
     * done, the response to a browser's handshake - so the other
     * end reads a write whole before them; its other frames it writes at once, and a tail of one
     * agent's writes never holds them back. A host may route this channel's own writer through here as well: a part or
     * an answer the channel is writing goes at once.
     *
     * @param Closure(): void $write Writes the frame
     * @param bool $budgeted Whether this worker notice must spend an outgoing step, even at an empty turn
     * @param ?Closure(): void $unwritten Optional callback invoked if outgoing work retires before this turn runs
     */
    public function writeInTurn(Closure $write, bool $budgeted = false, ?Closure $unwritten = null): void
    {
        if (!$this->emitting) {
            if ($this->workerOutgoingRetired) {
                $unwritten?->__invoke();

                return;
            }
            $this->observeReplicaFreezePreparation();
        }
        if ($this->emitting || (!$budgeted && !$this->hasBehindWrites() && $this->encoder === null && $this->outbox->isEmpty())) {
            $write();

            return;
        }
        $this->behind->enqueue(match (true) {
            $unwritten !== null => [$this->revision, $write, null, $budgeted, null, $unwritten],
            $budgeted => [$this->revision, $write, null, true],
            default => [$this->revision, $write],
        });
    }

    /**
     * @internal
     * @param SplQueue<array{Closure(): void, ?Closure(): void}> $followers Logical writes anchored at this physical position
     */
    public function writePeerFreezeFollower(SplQueue $followers): void
    {
        if (!$this->closed) {
            ++$this->waitingPeerFollowers;
            $this->behind->enqueue([$this->revision, function () use ($followers): void {
                --$this->waitingPeerFollowers;
                ($this->readyPeerFollowers ??= new SplQueue())->enqueue($followers);
            }, null, false, $followers]);
        }
    }

    /**
     * @internal
     * @param SplQueue<array{Closure(): void, ?Closure(): void}> $followers Writes whose own predecessor has finished
     * @throws LogicException When a segmented lease closed or a work protocol broke
     * @throws InvalidFormatException When an RT preparation cannot be packed
     * @throws InvalidArgumentException Never: a fresh allowance is valid
     */
    public function readyPeerFreezeFollowers(SplQueue $followers): void
    {
        if (!$this->closed) {
            ($this->readyPeerFollowers ??= new SplQueue())->enqueue($followers);
            $this->wakeUp();
        }
    }

    /** @return bool Whether a peer continuation still awaits or is taking admission */
    public function hasPeerFreezeFollowers(): bool
    {
        return $this->waitingPeerFollowers > 0 || $this->readyPeerFollowers?->isEmpty() === false;
    }

    /**
     * Keeps a window reassessment at its original RT revision until the shared freeze allowance can release it.
     *
     * @param Closure(): void $write Check exact authority and release the turn
     * @param ?EventLoop $loop Master dispatch owning this link, absent on the unbound path
     * @param Closure(): bool $reserve Reserve the complete physical step before checking authority
     * @param int $bytes Wire bytes held until the turn is written or retired
     * @param ?Closure(): void $unwritten Optional continuation for a lost peer publication turn
     */
    public function writeWindowInTurn(Closure $write, ?EventLoop $loop, Closure $reserve, int $bytes, ?Closure $unwritten = null): void
    {
        if ($this->closed || $this->workerOutgoingRetired) {
            return;
        }
        $this->observeReplicaFreezePreparation();
        $reservation = $loop === null ? $reserve : fn (): bool => $this->reserveWindowTurn($loop, $reserve);
        if (!$this->hasBehindWrites() && $this->encoder === null && $this->outbox->isEmpty() && $reservation()) {
            $write();
            return;
        }
        ($this->windowTurns ??= new SplQueue())->enqueue(new RtWindowTurn(
            $this->revision, $this->behindTaken + $this->behind->count(), $write, $reservation, $bytes, unwritten: $unwritten,
        ));
    }

    /**
     * @param EventLoop $loop Exact master dispatch owning the pending turn
     * @param Closure(): bool $reserve Reservation of the pending turn
     * @return bool Whether the turn can proceed in this dispatch
     */
    private function reserveWindowTurn(EventLoop $loop, Closure $reserve): bool
    {
        if ($this->windowTurnLoop === $loop && $this->windowTurnBlockedAt === $loop->dispatchNumber()) {
            // An earlier RT wake may have spent this dispatch before the queued budget wake runs.
            $this->windowTurnWake?->markReady();
            return false;
        }
        if ($reserve()) {
            return true;
        }
        if ($this->windowTurnLoop !== $loop || $this->windowTurnWake?->isClosed() !== false) {
            $this->windowTurnWake?->close();
            $channel = WeakReference::create($this);
            $this->windowTurnWake = $loop->createReadyWork(static fn () => $channel->get()?->wakeUp());
            $this->windowTurnLoop = $loop;
        }
        $this->windowTurnBlockedAt = $loop->dispatchNumber();
        $this->windowTurnWake->markReady();
        return false;
    }

    /**
     * Writes at once every frame of another kind still waiting for its turn, in the order the host
     * wrote them: the host's link carries no more of this channel's parts and nothing will carry its
     * unfinished work. A change of writer releases none - the frames keep their turn here and go to
     * the writer the host has when it comes.
     */
    public function releaseWaiting(): void
    {
        $this->cancelFreezePreparations();
        while ($this->hasBehindWrites()) {
            if ($this->firstWindowTurn() !== null) {
                $this->windowTurns->dequeue();
                continue;
            }
            $entry = $this->behind->dequeue();
            ++$this->behindTaken;
            if (!isset($entry[2])) {
                $entry[1]();
            }
        }
    }

    /**
     * Takes away every frame of another kind still waiting for its turn, unwritten: the host's channel
     * is over - a worker's link closed, a node session ended - and no writer will carry them. The host
     * calls this before anything can pump the channel again, and discards what it took in portions.
     *
     * @internal
     * @param ?Closure(Generator<int, int>): void $retireWindows Optional owner of the finished channel's freeze turns
     * @return ?Closure(): bool Discards one unsent host write per call until empty
     */
    public function takeUnsentWrites(?Closure $retireWindows = null): ?Closure
    {
        $this->cancelFreezePreparations();
        $this->waitingPeerFollowers = 0;
        $ready = $this->readyPeerFollowers;
        $this->readyPeerFollowers = null;
        if (!$this->hasBehindWrites() && ($ready?->isEmpty() ?? true)) {
            return null;
        }
        $writes = $this->behind;
        $taken = $this->behindTaken;
        $windows = $this->windowTurns;
        $this->behind = new SplQueue();
        $this->behindTaken = 0;
        $this->windowTurns = null;
        if ($retireWindows !== null && $windows !== null && !$windows->isEmpty()) {
            $retireWindows(self::releaseWindowTurns($windows));
            $windows = null;
        }
        if ($writes->isEmpty() && ($windows?->isEmpty() ?? true) && ($ready?->isEmpty() ?? true)) {
            return null;
        }
        return static function () use ($writes, $windows, $ready, &$taken): bool {
            $unwritten = null;
            if ($ready !== null && !$ready->isEmpty()) {
                $followers = $ready->bottom();
                if (!$followers->isEmpty()) {
                    [, $unwritten] = $followers->dequeue();
                }
                if ($followers->isEmpty()) {
                    $ready->dequeue();
                }
            } elseif ($windows !== null && !$windows->isEmpty() && $windows->bottom()->afterWrites <= $taken) {
                $unwritten = $windows->dequeue()->unwritten;
            } else {
                $entry = $writes->bottom();
                $followers = $entry[4] ?? null;
                if ($followers !== null && !$followers->isEmpty()) {
                    [, $unwritten] = $followers->dequeue();
                } elseif ($followers === null) {
                    $unwritten = $entry[5] ?? null;
                }
                if ($followers?->isEmpty() ?? true) {
                    $writes->dequeue();
                    ++$taken;
                }
            }
            $unwritten?->__invoke();
            return !$writes->isEmpty() || $windows?->isEmpty() === false || $ready?->isEmpty() === false;
        };
    }

    /**
     * @param SplQueue<RtWindowTurn> $windows Detached freeze turns with no callable route
     * @return Generator<int, int> Byte cost before each turn is physically released
     */
    private static function releaseWindowTurns(SplQueue $windows): Generator
    {
        while (!$windows->isEmpty()) {
            yield $windows->bottom()->bytes;
            $windows->dequeue()->unwritten?->__invoke();
        }
    }

    /** @return bool Whether a host write of either kind awaits its RT turn */
    private function hasBehindWrites(): bool
    {
        return !$this->behind->isEmpty() || $this->windowTurns?->isEmpty() === false;
    }

    /** @return ?RtWindowTurn Freeze turn at the head of the original combined order */
    private function firstWindowTurn(): ?RtWindowTurn
    {
        if ($this->windowTurns === null || $this->windowTurns->isEmpty()) {
            return null;
        }
        $turn = $this->windowTurns->bottom();
        return $turn->afterWrites <= $this->behindTaken ? $turn : null;
    }

    /**
     * Goes on with the sending direction on the writer the host has now - another link, or the same one after
     * a cut. The frames kept unanswered are handed to the host first, in ascending position, each with the mark
     * it was written under: what went out to the old writer may not have arrived, and only these bytes can be
     * sent again - a part already cut is not cut twice. The host writes them, in their place among the frames of
     * its own it sends again, before it returns; then the pump is woken and the stream goes on where it stood:
     * the operation being cut continues with its next part once the part kept is answered `next`, and nothing
     * begins again. The frames stay kept until they are answered, so another change of writer hands them over
     * again. The receiver answers each one it had taken already as a repeat.
     *
     * @param Closure(list<RtSyncStreamKeptFrame>): void $resend Writes the kept frames again on the host's writer
     * @throws LogicException When a segmented lease closed or a work protocol broke
     * @throws InvalidFormatException Never: the parts and answers this end writes are valid
     * @throws InvalidArgumentException Never: a fresh allowance is valid
     */
    public function resumeOnWriter(Closure $resend): void
    {
        $kept = $this->kept;
        ksort($kept);
        $resend(array_values($kept));
        $this->wakeUp();
    }

    /**
     * Takes the end of the host's channel - a worker's link closed, a node session ended: no part comes any more.
     * A change of a node session's link is no such end. A snapshot whose parts are still
     * being read is given up once the parts that did arrive are read and its staging waits for the
     * next one: the snapshot is lost, and the staging the host handed back runs on to its end and
     * cancels what it staged, instead of standing until the stream is let go of. A snapshot read
     * whole goes on to its answer, and so does an operation whose final part arrived. The host's RT
     * pass is woken for it; a host that pumps the stream at once, with no pass to wake, reads on at
     * its next pump.
     */
    public function close(): void
    {
        $this->closed = true;
        $this->windowTurnWake?->close();
        $this->retireWorkerThawTurns();
        if ($this->workerThawTurns === null && $this->readsSnapshot() && $this->wake !== null) {
            ($this->wake)($this, null);
        }
    }

    /**
     * Tells the host once every operation this channel took before the call is answered or dropped before
     * its first part, at once when none is left. With a gap handler, a matching `gap` leaves the wait for
     * the owner's cleanup. Operations are bounded by the revision captured when this wait is enqueued.
     * Later operations hold nothing.
     * A change of writer leaves a wait where it is. Waits end in the order the host asked for them. $then may
     * raise: what it raises reaches whoever ended the wait - this call when nothing is left, the
     * answer read, or the end of every wait ({@see self::endAnswerWaits()}) - once the other waits ready
     * on that same answer or at that end are told all the same.
     *
     * @param Closure(): void $then Told the operations are answered
     */
    public function afterAnswered(Closure $then): void
    {
        $this->answerWaits->enqueue([$this->revision, $then]);
        $this->endAnswered();
    }

    /**
     * Ends the remaining answer waits in request order when the node session ends. The session owns
     * these waits across link closures and writer queue drains. Completion runs the callbacks without
     * writing frames, including callbacks added during completion. The first failure reaches the caller
     * once the queue is empty.
     */
    public function endAnswerWaits(): void
    {
        $failure = null;
        while (!$this->answerWaits->isEmpty()) {
            [, $then] = $this->answerWaits->dequeue();
            try {
                $then();
            } catch (Throwable $raised) {
                $failure ??= $raised;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Hands the waits for answers still held here over to the host, for a host whose channel is ending on a
     * stack that is not its own - inside somebody's send, read or timer - to end them on its own time.
     * The channel holds none of them afterwards, so its end tells nobody. What is returned tells every wait
     * taken, in the order the host asked for them, as {@see self::endAnswerWaits()} would have: a wait that
     * raises does not keep the others from being told, and the first failure is raised once all are.
     *
     * @return ?Closure(): void Ends the waits taken, or null when none was held
     */
    public function takeAnswerWaits(): ?Closure
    {
        if ($this->answerWaits->isEmpty()) {
            return null;
        }
        $waits = $this->answerWaits;
        $this->answerWaits = new SplQueue();

        return static function () use ($waits): void {
            $failure = null;
            while (!$waits->isEmpty()) {
                [, $then] = $waits->dequeue();
                try {
                    $then();
                } catch (Throwable $raised) {
                    $failure ??= $raised;
                }
            }
            if ($failure !== null) {
                throw $failure;
            }
        };
    }

    /**
     * Takes one frame the other end wrote: a part or a skip for this end to read, or an answer to
     * one this end sent.
     *
     * @param RtSyncStreamFrame $frame Received frame
     * @throws InvalidFormatException Never: the answers this end writes are within their domain
     * @throws LogicException When a segmented lease closed or a work protocol broke
     * @throws InvalidArgumentException Never: a fresh allowance is valid
     */
    public function receive(RtSyncStreamFrame $frame): void
    {
        if ($frame->isAnswer()) {
            $this->answered($frame);
        } else {
            $this->accept($frame);
        }
    }

    /**
     * Advances reading and sending as far as the budget and the credit allow.
     *
     * @param RtWorkBudget $budget Allowance of the current RT pass
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @return bool Whether work is left that only a next allowance can advance
     * @throws InvalidFormatException Never: the answers this end writes are within their domain
     * @throws LogicException When a segmented lease closed or a work protocol broke
     * @throws InvalidArgumentException Never: a work request is never negative
     */
    public function pump(RtWorkBudget $budget, ?SignalDispatch $origin = null): bool
    {
        return $this->pumpIncoming($budget, $origin)
            || $this->pumpOutgoing($budget)
            || (!$this->workerOutgoingRetired && ($this->workerThawTurns?->retire($budget) ?? false));
    }

    /**
     * Lifts the hold of a collection's rows: a snapshot of the collection published on this end
     * gave each of them a base again, so their later operations are applied and their copy here is
     * no longer frozen by the hold.
     *
     * @param string $collectionKey Collection whose snapshot was published
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     */
    public function recover(string $collectionKey, ?SignalDispatch $origin = null): void
    {
        $held = $this->heldRows($collectionKey);
        unset($this->heldRows[$collectionKey]);
        $this->markHeld($collectionKey, $held, null, $origin);
    }

    /** @param string $collectionKey Published worker snapshot whose replacement marks already account for the release */
    public function releaseSnapshotHold(string $collectionKey): void
    {
        if (isset($this->heldRows[$collectionKey])) {
            RtNativeRetirement::detach($this->heldRows[$collectionKey]);
            unset($this->heldRows[$collectionKey]);
        }
    }

    /**
     * @param string $collectionKey Collection to ask about
     * @return list<string> Rows of it this end holds after a refused operation, until a recovery
     */
    public function heldRows(string $collectionKey): array
    {
        return array_map(strval(...), array_keys($this->heldRows[$collectionKey] ?? []));
    }

    /** @return bool Whether this channel takes more operations without growing past its bound */
    public function hasRoom(): bool
    {
        return $this->outbox->count() < self::OUTBOX_OPERATIONS;
    }

    /**
     * @return bool Whether a received part still waits to be read, its operation to be applied, or a
     *     snapshot handed to the host its later parts: a host reading other frames from the same link
     *     holds them back meanwhile, so the operation the part closes is handed on ahead of what the
     *     other end sent after it
     */
    public function isReading(): bool
    {
        return !$this->incoming->isEmpty() || $this->delivering !== null || $this->readsSnapshot();
    }

    /**
     * @return bool Whether an operation this channel took is not out to its final part yet: queued, or being cut.
     *     One whose final part went out and that waits for its answer is not among them - it is on the wire
     */
    public function isWriting(): bool
    {
        return $this->encoder !== null || !$this->outbox->isEmpty();
    }

    /** @return bool Whether a prepared answer still needs a turn on the session writer */
    public function hasPendingAnswer(): bool
    {
        return !$this->pendingAnswers->isEmpty();
    }

    /** @return bool Whether an empty writer can advance an answer or a sending position with credit */
    public function hasWritableFrame(): bool
    {
        return $this->hasPendingAnswer() || (!$this->peerFreezeBlocksWrite() && !$this->awaitingNext && ($this->encoder !== null
            || (!$this->outbox->isEmpty() && $this->windowAdmits($this->outbox->bottom()->revision))));
    }

    /**
     * Schedule the ordinary RT pass once the host has room for a waiting frame.
     *
     * @throws LogicException When a segmented lease closed or a work protocol broke
     * @throws InvalidFormatException Never: the parts and answers this end writes are valid
     * @throws InvalidArgumentException Never: a fresh allowance is valid
     */
    public function writerReady(): void
    {
        if ($this->hasWritableFrame()) {
            $this->wakeUp();
        }
    }

    /** @return bool Whether nothing is queued, in flight, being applied or awaiting an answer in either direction */
    public function isIdle(): bool
    {
        return $this->pendingAnswers->isEmpty() && $this->outbox->isEmpty() && $this->encoder === null && $this->awaiting === []
            && $this->incoming->isEmpty() && $this->delivering === null && $this->receiving === null;
    }

    /**
     * @param RtSyncStreamFrame $part Received part or skip
     * @throws InvalidFormatException Never: the answers this end writes are within their domain
     * @throws LogicException When a segmented lease closed or a work protocol broke
     * @throws InvalidArgumentException Never: a fresh allowance is valid
     */
    private function accept(RtSyncStreamFrame $part): void
    {
        if ($this->incomingStreamId === null) {
            if ($part->sequence !== 1 || $part->part !== 0) {
                $this->answerGap($part, 'a stream must open at its first part');

                return;
            }
            $this->incomingStreamId = $part->streamId;
        }
        if ($part->streamId !== $this->incomingStreamId) {
            Logger::warning("Ignoring an RT stream part of another generation [stream={$part->streamId}]");

            return;
        }
        if ($part->sequence < $this->expectedSequence
            || ($part->sequence === $this->expectedSequence && $part->part < $this->expectedPart)) {
            $this->answerRepeated($part);

            return;
        }
        if ($part->sequence !== $this->expectedSequence || $part->part !== $this->expectedPart) {
            $this->answerGap($part, "expected sequence {$this->expectedSequence} part {$this->expectedPart}");

            return;
        }
        if ($part->isSkip()) {
            $this->passPosition();
        } elseif ($part->final) {
            $this->passPosition();
            if ($this->receipt !== null) {
                $this->receipts[$part->sequence] = ($this->receipt)();
            }
        } else {
            ++$this->expectedPart;
        }
        $this->incoming->enqueue($part);
        $this->wakeUp();
    }

    /**
     * @param RtSyncStreamFrame $answer Received answer
     * @throws InvalidFormatException Never: the answers this end writes are within their domain
     * @throws LogicException When a segmented lease closed or a work protocol broke
     * @throws InvalidArgumentException Never: a fresh allowance is valid
     */
    private function answered(RtSyncStreamFrame $answer): void
    {
        $status = $answer->status;
        if ($answer->streamId === $this->streamId && $this->encoder !== null && $this->awaitingNext
            && $answer->sequence === $this->sendingRevision && $answer->part === $this->sentPart
            && $status !== RtSyncStreamStatus::Applied) {
            if ($status === RtSyncStreamStatus::Gap && $this->onGap !== null) {
                ($this->onGap)();
                return;
            }
            $this->observeReplicaFreezePreparation();
            $this->awaitingNext = false;
            unset($this->kept[$answer->sequence]);
            if ($status !== RtSyncStreamStatus::Next) {
                if ($this->sending instanceof RtSyncStreamSnapshot) {
                    $this->sending->lose();
                }
                $this->encoder = null;
                $this->sending = null;
                Logger::warning("An RT stream operation was answered {$status->value} before its end [sequence={$answer->sequence}]");
                $this->endAnsweredAndWake();
            } else {
                $this->wakeUp();
            }

            return;
        }
        if ($answer->streamId === $this->streamId && ($this->awaiting[$answer->sequence] ?? null) === $answer->part
            && $status !== RtSyncStreamStatus::Next) {
            if ($status === RtSyncStreamStatus::Gap && $this->onGap !== null) {
                ($this->onGap)();
                return;
            }
            $this->observeReplicaFreezePreparation();
            unset($this->awaiting[$answer->sequence], $this->awaitingOperations[$answer->sequence], $this->kept[$answer->sequence]);
            if ($status !== RtSyncStreamStatus::Applied && $status !== RtSyncStreamStatus::Skipped) {
                Logger::warning("An RT stream operation was not applied: {$status->value} [sequence={$answer->sequence}]");
            }
            $this->endAnsweredAndWake();

            return;
        }
        // Ordinary once a writer changed: a frame sent again is answered again, and the first answer may have arrived too.
        Logger::debug("Ignoring an RT stream answer nobody awaits [sequence={$answer->sequence}] [part={$answer->part}]");
    }

    /**
     * @param RtWorkBudget $budget Allowance of the current RT pass
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @return bool Whether the budget ran out with parts left to read
     * @throws InvalidFormatException Never: the answers this end writes are within their domain
     * @throws LogicException When a segmented lease closed or a work protocol broke
     * @throws InvalidArgumentException Never: a work request is never negative
     */
    private function pumpIncoming(RtWorkBudget $budget, ?SignalDispatch $origin = null): bool
    {
        if (!$this->isReading()) {
            return false;
        }
        while ($this->isReading()) {
            if ($this->step === null) {
                if ($this->readsSnapshot() && $this->receivingVerdict === false && !$this->incoming->isEmpty()) {
                    $this->giveUp($this->incoming->dequeue(), 'its snapshot was refused before its end');
                    continue;
                }
                if ($this->delivering !== null && !$this->waitsForSnapshotPart()) {
                    if (!$this->advanceDelivery($budget)) {
                        return true;
                    }
                    continue;
                }
                if ($this->closed && $this->incoming->isEmpty() && $this->readsSnapshot()) {
                    // The rest of the snapshot will never come: its staging cancels what it staged.
                    $this->receiving->lose();
                    $this->retireReceivedFreezes($this->receiving->revision);
                    $this->endSnapshot();
                    continue;
                }
                if ($this->incoming->isEmpty() || ($this->readsSnapshot() && $this->receiving->hasRows())) {
                    return false;
                }
            }
            $part = $this->incoming->bottom();
            if ($part->isSkip()) {
                // Nothing to decode. The skip closes at its turn, after the parts ahead of it were read.
                $this->incoming->dequeue();
                $this->answerClosing($part, RtSyncStreamStatus::Skipped);
                continue;
            }
            try {
                $this->step ??= $this->read($part);
                if (!self::advance($this->step, $budget)) {
                    return true;
                }
                $read = $this->step->getReturn();
            } catch (InvalidFormatException $malformed) {
                $this->giveUp($this->incoming->dequeue(), $malformed->getMessage());
                continue;
            }
            $this->incoming->dequeue();
            $this->step = null;
            if ($read instanceof RtSyncStreamSnapshot) {
                $this->deliverSnapshot($read, $origin);
            }
            if ($this->readsSnapshot()) {
                $this->answerSnapshotPart($part);
                continue;
            }
            if (!$part->final) {
                $this->emit(RtSyncStreamFrame::ack($part->streamId, $part->sequence, $part->part, RtSyncStreamStatus::Next));
                continue;
            }
            $this->decoder = null;
            $this->settle($part, $read, $origin);
        }
        if ($this->readAll !== null) {
            ($this->readAll)();
        }

        return false;
    }

    /**
     * Cuts and writes the parts of the operations taken, one position at a time, each under the
     * revision it was taken with. An operation that cannot be written before its first part leaves a
     * skip in its position, as the receiver waits for every position in turn; one that fails after
     * parts went out closes its position with an empty final part, which the receiver cannot read and
     * refuses. Either way the stream goes on. Frames of another kind whose operations are out go
     * between two operations. While the host has no writer nothing is cut: the operations wait where
     * they are, a snapshot's cut unread.
     *
     * @param RtWorkBudget $budget Allowance of the current RT pass
     * @return bool Whether the budget ran out before a part was whole
     * @throws LogicException When a segmented lease closed or a work protocol broke
     * @throws InvalidFormatException Never: the parts this end writes are within their domain
     * @throws InvalidArgumentException Never: a work request is never negative
     */
    private function pumpOutgoing(RtWorkBudget $budget): bool
    {
        if ($this->workerOutgoingRetired || $this->workerThawTurns?->isClosed() === true) {
            return false;
        }
        if ($this->replicaFreezePumpTail === null) {
            $this->observeReplicaFreezePreparation();
            $this->replicaFreezePumpTail = $this->replicaFreezeAdmissionTail;
        }
        while ($this->replicaFreezeAdmitted < $this->replicaFreezePumpTail) {
            if ($budget->take() === null) {
                return true;
            }
            $this->advanceReplicaFreezeAdmission();
        }
        $this->replicaFreezePumpTail = null;
        while (($preparations = $this->freezeTurnPreparations) !== null && !$preparations->isEmpty()) {
            if ($this->closed) {
                return false;
            }
            if ($budget->take() === null) {
                return true;
            }
            $preparation = $preparations->bottom();
            $preparation->next();
            if (!$preparation->valid()) {
                $preparations->dequeue();
            }
            unset($preparation);
        }
        while (true) {
            if ($this->replicaFreezeAdmitted < $this->replicaFreezeAdmissionTail) {
                return true;
            }
            // Reverse answers have their own slot even when a peer continuation waits for credit or budget.
            if (($this->hasPeerFreezeFollowers() || $this->peerFreezeBlocksWrite()) && $this->hasPendingAnswer() && $this->canWrite()
                && ($this->hasWriteSlot === null || ($this->hasWriteSlot)())) {
                $this->writeFrame($this->pendingAnswers->dequeue());
                continue;
            }
            $behind = $this->writeBehind($budget);
            if ($behind !== null) {
                return $behind;
            }
            if (!$this->canWrite() || ($this->hasWriteSlot !== null && !($this->hasWriteSlot)())) {
                return false;
            }
            if (!$this->pendingAnswers->isEmpty()) {
                $this->writeFrame($this->pendingAnswers->dequeue());
                continue;
            }
            if ($this->encoder === null) {
                if ($this->outbox->isEmpty() || !$this->windowAdmits($this->outbox->bottom()->revision)) {
                    return false;
                }
                $operation = $this->outbox->dequeue();
                $this->sending = $operation;
                $this->sendingRevision = $operation->revision;
                $this->encoder = new RtSyncStreamEncoder($operation);
                $this->sentPart = -1;
                $this->startedSnapshotHolds = 0;
                $this->lastCheckedFreeze = null;
                $this->blockingFreeze = null;
            }
            if ($this->awaitingNext || $this->startedSnapshotHolds > 0) {
                return false;
            }
            while (($loss = $this->snapshotFreezePositions?->successor($this->lastCheckedFreeze)) !== null) {
                if ($loss === $this->blockingFreeze) {
                    return false;
                }
                if ($budget->take() === null) {
                    return true;
                }
                if ($this->snapshotFreezeGuards->get((string)$loss)($this->sending)) {
                    $this->blockingFreeze = $loss;
                    return false;
                }
                $this->lastCheckedFreeze = $loss;
            }
            try {
                $bytes = $this->encoder->nextPart($budget);
            } catch (InvalidFormatException $unwritable) {
                if ($this->sending instanceof RtSyncStreamSnapshot) {
                    $this->sending->lose();
                }
                $this->encoder = null;
                $this->sending = null;
                if ($this->sentPart < 0) {
                    unset($this->unstartedSnapshots[$this->sendingRevision]);
                    Logger::warning('An RT stream operation cannot be written and is dropped before its first part; a skip takes'
                        . " its sequence {$this->sendingRevision}: " . $unwritable->getMessage());
                    $this->writeSkip();
                    $this->endAnswered();
                    continue;
                }
                Logger::warning("An RT stream operation cannot be written past part {$this->sentPart}; its sequence"
                    . " {$this->sendingRevision} closes with a final part the receiver refuses: " . $unwritable->getMessage());
                $this->writePart(true, '');
                continue;
            }
            if ($bytes === null) {
                return true;
            }
            $this->writePart($this->encoder->isFinished(), $bytes);
        }
    }

    /**
     * Writes the next part of the operation being sent, in the position of its revision: a final one
     * waits for its answer in the window, any other for the credit of its `next`. Either is kept, with
     * the host's mark as of now, until that answer comes, in place of the part of its operation kept
     * before it.
     *
     * @param bool $final Whether the part closes its position
     * @param string $bytes Bytes of the part
     * @throws InvalidFormatException Never: the part names a taken revision and bounded bytes
     */
    private function writePart(bool $final, string $bytes): void
    {
        $part = ++$this->sentPart;
        if ($part === 0) {
            unset($this->unstartedSnapshots[$this->sendingRevision]);
        }
        $frame = RtSyncStreamFrame::part($this->streamId, $this->sendingRevision, $part, $final, $bytes);
        $this->kept[$this->sendingRevision] = new RtSyncStreamKeptFrame($frame, $this->mark === null ? null : ($this->mark)());
        if ($final) {
            $this->awaiting[$this->sendingRevision] = $part;
            $this->awaitingOperations[$this->sendingRevision] = true;
            $this->encoder = null;
            $this->sending = null;
        } else {
            $this->awaitingNext = true;
        }
        $this->emit($frame);
    }

    /**
     * Writes a skip in the position of the operation just dropped before its first part. As a final
     * part does, it takes a place of the window and is kept, with the host's mark as of now, until its
     * answer comes; unlike one it stands for no operation a wait for answers holds for - the dropped
     * operation counts at once.
     *
     * @throws InvalidFormatException Never: the skip names a taken revision
     */
    private function writeSkip(): void
    {
        $frame = RtSyncStreamFrame::skip($this->streamId, $this->sendingRevision);
        $this->kept[$this->sendingRevision] = new RtSyncStreamKeptFrame($frame, $this->mark === null ? null : ($this->mark)());
        $this->awaiting[$this->sendingRevision] = $frame->part;
        $this->emit($frame);
    }

    /**
     * Writes one frame of this channel's own, a part or an answer: never in the turn the frames of
     * another kind keep, even when the host's writer comes back through {@see self::writeInTurn()}.
     * A live writer without a free slot owes its answers at the next pull.
     * Without a writer nothing is written, and nothing is lost by it: a part is kept for the next
     * writer, and an answer is given again to the repeat the other end sends for want of it.
     *
     * @param RtSyncStreamFrame $frame Frame to write
     */
    private function emit(RtSyncStreamFrame $frame): void
    {
        if (!$this->canWrite()) {
            return;
        }
        if ($frame->isAnswer() && $this->hasWriteSlot !== null
            && (!$this->pendingAnswers->isEmpty() || !($this->hasWriteSlot)())) {
            $this->pendingAnswers->enqueue($frame);
            return;
        }
        $this->writeFrame($frame);
    }

    /** @param RtSyncStreamFrame $frame Part or answer admitted by the current writer */
    private function writeFrame(RtSyncStreamFrame $frame): void
    {
        $this->emitting = true;
        try {
            ($this->write)($frame);
        } finally {
            $this->emitting = false;
        }
    }

    /** @return bool Whether the host has a writer for this channel's own frames now */
    private function canWrite(): bool
    {
        return $this->hasWriter === null || ($this->hasWriter)();
    }

    /** @return bool Whether a peer turn is holding subsequent outgoing writes */
    private function peerFreezeBlocksWrite(): bool
    {
        if ($this->encoder !== null) {
            return false;
        }
        $turn = $this->firstWindowTurn();
        return $turn?->peerOwner !== null
            && ($this->outbox->isEmpty() || $turn->revision < $this->outbox->bottom()->revision)
            && !($turn->reserve)();
    }

    /**
     * Writes ready callbacks in order. A prepared freeze packs its notices before entering this half of the pass.
     *
     * @param RtWorkBudget $budget Structural allowance of this outgoing pass
     * @return ?bool True for more budget, false for a parked freeze, null when ready callbacks are complete
     * @throws Throwable The first callback failure, with entropy failures taking priority
     */
    private function writeBehind(RtWorkBudget $budget): ?bool
    {
        $unsent = match (true) {
            $this->encoder !== null => $this->sendingRevision,
            !$this->outbox->isEmpty() => $this->outbox->bottom()->revision,
            default => $this->revision + 1,
        };
        $failure = null;
        $randomFailure = null;
        $wait = null;
        while ($this->hasBehindWrites() || $this->readyPeerFollowers?->isEmpty() === false) {
            $logical = $this->readyPeerFollowers?->isEmpty() === false ? $this->readyPeerFollowers->bottom() : null;
            if ($logical?->isEmpty() === true) {
                $this->readyPeerFollowers->dequeue();
                continue;
            }
            $window = $this->firstWindowTurn();
            // A logical follower keeps the already passed revision of its own predecessor.
            $entry = match (true) {
                $logical !== null => [0, $logical->bottom()[0], null, true],
                $window !== null => [$window->revision, $window->write],
                default => $this->behind->bottom(),
            };
            if ($logical === null && $entry[0] >= $unsent) {
                break;
            }
            $window = $logical === null ? $window : null;
            $peerTurn = $window?->peerOwner !== null;
            $ready = $peerTurn ? $window->reserve : ($entry[2] ?? null);
            if ($window !== null && !$peerTurn && !($window->reserve)()) {
                $wait = false;
                break;
            }
            if ($ready !== null && !$ready()) {
                $wait = false;
                break;
            }
            if (($ready !== null || ($entry[3] ?? false)) && $budget->take() === null) {
                $wait = true;
                break;
            }
            if ($logical !== null && $logical->bottom()[1] !== null) {
                // A reentrant session end can discard this queue while the admission is on the stack.
                $logical->offsetSet(0, [$entry[1], null]);
            }
            if ($ready === null) {
                if ($window !== null) {
                    $this->windowTurns->dequeue();
                } elseif ($logical === null) {
                    $this->behind->dequeue();
                    ++$this->behindTaken;
                }
            }
            try {
                if ($entry[1]() === true && $ready !== null) {
                    if ($peerTurn) {
                        $this->windowTurns->dequeue();
                    } else {
                        $this->behind->dequeue();
                        ++$this->behindTaken;
                    }
                }
            } catch (RandomException $raised) {
                $randomFailure ??= $raised;
            } catch (Throwable $raised) {
                $failure ??= $raised;
            } finally {
                if ($logical !== null && $this->readyPeerFollowers !== null && !$logical->isEmpty()) {
                    $logical->dequeue();
                }
            }
        }
        $failure = $randomFailure ?? $failure;
        if ($failure !== null) {
            throw $failure;
        }
        return $wait;
    }

    /**
     * Ends the waits for answers whose operations are all answered, in the order the host asked for
     * them. Each leaves the queue before it is told, so a host that asks again from inside, or takes
     * or answers through this channel, never meets it a second time. A wait that raises does not
     * keep the ready ones behind it from being told on this same answer: the first failure is
     * raised once none is ready.
     */
    private function endAnswered(): void
    {
        $failure = null;
        while (!$this->answerWaits->isEmpty() && $this->answerWaits->bottom()[0] < $this->unansweredRevision()) {
            [, $then] = $this->answerWaits->dequeue();
            try {
                $then();
            } catch (Throwable $raised) {
                $failure ??= $raised;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * A ready wait may raise after an answer freed credit. Wake the remaining work all the same,
     * then return the first failure, so a full sending window cannot strand its queued tail.
     *
     * @throws LogicException When a segmented lease closed or a work protocol broke
     * @throws InvalidFormatException Never: the parts and answers this end writes are valid
     * @throws InvalidArgumentException Never: a fresh allowance is valid
     */
    private function endAnsweredAndWake(): void
    {
        $failure = null;
        try {
            $this->endAnswered();
        } catch (Throwable $raised) {
            $failure = $raised;
        }
        try {
            $this->wakeUp();
        } catch (Throwable $raised) {
            $failure ??= $raised;
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param int $position Position of the next operation to cut
     * @return bool Whether it lies within the window: fewer than {@see self::WINDOW_OPERATIONS} past the earliest
     *     position still waiting for its closing answer - an operation's final part or a skip alike - however few
     *     wait beside that one. The receiver remembers the closing answers of as many positions behind the one it
     *     expects, so the answer of a position waited for here is still there to be given to its repeat
     */
    private function windowAdmits(int $position): bool
    {
        return $this->awaiting === [] || $position < min(array_keys($this->awaiting)) + self::WINDOW_OPERATIONS;
    }

    /** @return int Revision of the earliest operation taken and not answered, or the next one when none is left */
    private function unansweredRevision(): int
    {
        return match (true) {
            $this->awaitingOperations !== [] => min(array_keys($this->awaitingOperations)),
            $this->encoder !== null => $this->sendingRevision,
            !$this->outbox->isEmpty() => $this->outbox->bottom()->revision,
            default => $this->revision + 1,
        };
    }

    /**
     * @param Generator<int, RtWork, int, mixed> $operation Suspended reading
     * @param RtWorkBudget $budget Allowance of the current RT pass
     * @param ?Closure(): bool $pauses Tells, before each request is granted, that the work is to wait for input
     *     instead; null never
     * @return bool Whether the reading completed within the allowance, or paused
     * @throws InvalidFormatException When the bytes or the object do not read
     * @throws LogicException When a page preparation breaks a writer's lifetime or a step is no work request
     * @throws InvalidArgumentException Never: a work request is never negative
     */
    private static function advance(Generator $operation, RtWorkBudget $budget, ?Closure $pauses = null): bool
    {
        while ($operation->valid()) {
            if ($pauses !== null && $pauses()) {
                return true;
            }
            $request = $operation->current();
            if (!$request instanceof RtWork) {
                throw new LogicException('An RT stream reading yields RtWork requests only');
            }
            $granted = $budget->take($request->bytes);
            if ($granted === null) {
                return false;
            }
            $operation->send($granted);
        }

        return true;
    }

    /**
     * Hands a whole operation to the host and answers it once the host settles it. An apply the
     * host hands back as work is kept and advanced before anything else is read. An operation of a
     * held row is refused without reaching the host, and a refusal holds the row it names.
     *
     * @param RtSyncStreamFrame $final Final part of the operation
     * @param RtSyncStreamOperation $operation Operation read from its parts
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @throws InvalidFormatException Never: the answers this end writes are within their domain
     */
    private function settle(RtSyncStreamFrame $final, RtSyncStreamOperation $operation, ?SignalDispatch $origin = null): void
    {
        $receipt = $this->receipts[$final->sequence] ?? null;
        unset($this->receipts[$final->sequence]);
        if ($operation->revision <= $this->lastRevision) {
            $this->hold($operation, $origin);
            $this->refuse($final, 'its revision does not follow the last one');

            return;
        }
        $this->lastRevision = $operation->revision;
        if (isset($this->heldRows[$operation->collectionKey][$operation->stateId])) {
            $this->refuse($final, 'an earlier operation of its row was refused and the row waits for recovery');

            return;
        }
        $settled = false;
        $answer = function (bool $applied, ?SignalDispatch $origin = null) use (&$settled, $final, $operation): void {
            if ($settled) {
                return;
            }
            $settled = true;
            if (!$applied) {
                $this->hold($operation, $origin);
            }
            $this->answerClosing($final, $applied ? RtSyncStreamStatus::Applied : RtSyncStreamStatus::Refused);
        };
        $work = ($this->deliver)($operation, $answer, $receipt, $origin);
        if ($work instanceof Generator) {
            $this->delivering = $work;
            $this->deliveringAnswer = static fn(bool $applied) => $answer($applied, $origin);
        }
    }

    /**
     * Reads one part: an ordinary operation closes with its final part; a snapshot's head is read as
     * soon as its rows begin, and what follows its rows with its final part.
     *
     * @param RtSyncStreamFrame $part Part at the head of the incoming queue
     * @return Generator<int, RtWork, int, RtSyncStreamOperation|RtSyncStreamSnapshot|null> The operation the part
     *     closes, the snapshot whose head it read, or nothing yet
     * @throws InvalidFormatException When the bytes or the object do not read
     * @throws LogicException When a page preparation breaks a writer's lifetime
     */
    private function read(RtSyncStreamFrame $part): Generator
    {
        if ($part->part === 0) {
            $this->decoder = new RtSyncStreamDecoder();
        }
        $decoder = $this->decoder;
        yield from $decoder->feed($part->data);
        $snapshot = $this->readsSnapshot() ? $this->receiving : null;
        $head = null;
        if ($snapshot === null && $decoder->head() !== null) {
            $snapshot = $head = yield from RtSyncStreamSnapshot::read($decoder);
        }
        if ($part->final) {
            if ($snapshot === null) {
                return yield from RtSyncStreamOperation::read($decoder->finish());
            }
            yield from $snapshot->finishReading($this->receipts[$part->sequence] ?? null);
            unset($this->receipts[$part->sequence]);
        }

        return $head;
    }

    /**
     * Hands a snapshot to the host at its head, its rows to follow as they are read. The host's answer
     * settles it once its final part is read; a refusal given before gives up the rest of it. One whose
     * revision does not follow the last one is refused without reaching the host, which is not told:
     * no row is held for it, as it names none, so nothing here asks for another - the next event of
     * its collection does (a hold, a new interest).
     *
     * @param RtSyncStreamSnapshot $snapshot Snapshot whose head was read
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @throws InvalidFormatException Never: the answers this end writes are within their domain
     */
    private function deliverSnapshot(RtSyncStreamSnapshot $snapshot, ?SignalDispatch $origin = null): void
    {
        $this->receiving = $snapshot;
        $this->receivingVerdict = null;
        $this->receivingFinal = null;
        if ($snapshot->revision <= $this->lastRevision) {
            Logger::warning("Refusing an RT stream snapshot whose revision does not follow the last one [revision={$snapshot->revision}]");
            $this->receivingVerdict = false;

            return;
        }
        $this->lastRevision = $snapshot->revision;
        $settled = false;
        $answer = function (bool $applied) use (&$settled, $snapshot): void {
            if ($settled || $this->receiving !== $snapshot || $this->receivingVerdict === false) {
                return;
            }
            $settled = true;
            $this->receivingVerdict = $applied;
            $this->answerSnapshot();
        };
        $work = ($this->deliver)($snapshot, $answer, null, $origin);
        if ($work instanceof Generator) {
            $this->delivering = $work;
            $this->deliveringAnswer = $answer;
        } elseif (!$snapshot->isWhole() && $this->receiving === $snapshot && $this->receivingVerdict !== false) {
            Logger::warning('An RT stream snapshot is staged as its rows arrive; a host handing back no work for it refuses it');
            $this->receivingVerdict = false;
        }
    }

    /**
     * Answers a part of the snapshot handed to the host: a non-final one with the credit for the
     * next, the final one with the host's answer once there is one. A part read after the host
     * refused the snapshot carries that refusal, and the rest of the snapshot is given up.
     *
     * @param RtSyncStreamFrame $part Part just read
     * @throws InvalidFormatException Never: the answers this end writes are within their domain
     */
    private function answerSnapshotPart(RtSyncStreamFrame $part): void
    {
        if ($this->receivingVerdict === false) {
            $this->giveUp($part, 'its snapshot was refused before its end');

            return;
        }
        if (!$part->final) {
            $this->emit(RtSyncStreamFrame::ack($part->streamId, $part->sequence, $part->part, RtSyncStreamStatus::Next));

            return;
        }
        $this->decoder = null;
        $this->receivingFinal = $part;
        $this->answerSnapshot();
    }

    /**
     * Writes the host's answer to the snapshot once both the answer and the snapshot's final part are in.
     *
     * @throws InvalidFormatException Never: the answer names a received, valid position
     */
    private function answerSnapshot(): void
    {
        $final = $this->receivingFinal;
        $applied = $this->receivingVerdict;
        if ($final === null || $applied === null) {
            return;
        }
        $this->endSnapshot();
        $this->answerClosing($final, $applied ? RtSyncStreamStatus::Applied : RtSyncStreamStatus::Refused);
    }

    /**
     * Refuses a part that does not read, or need not be read, and gives up the rest of its sequence; a
     * snapshot whose parts were still being read is lost with it.
     *
     * @param RtSyncStreamFrame $part Part taken off the incoming queue
     * @param string $reason Why, for the log
     * @throws InvalidFormatException Never: the answer names a received, valid position
     */
    private function giveUp(RtSyncStreamFrame $part, string $reason): void
    {
        $this->step = null;
        $this->decoder = null;
        if (!$part->final && $part->sequence === $this->expectedSequence) {
            $this->passPosition();
        }
        unset($this->receipts[$part->sequence]);
        $this->retireReceivedFreezes($part->sequence);
        if ($this->readsSnapshot()) {
            $this->receiving->lose();
            $this->endSnapshot();
        }
        $this->refuse($part, $reason);
    }

    /** Lets go of the snapshot handed to the host: answered, or given up. */
    private function endSnapshot(): void
    {
        $this->receiving = null;
        $this->receivingVerdict = null;
        $this->receivingFinal = null;
    }

    /** @return bool Whether a snapshot was handed to the host and its later parts are still read */
    private function readsSnapshot(): bool
    {
        return $this->receiving !== null && $this->receivingFinal === null;
    }

    /**
     * @return bool Whether the host's staging of a snapshot waits for its next part: it asked for rows and found
     *     every row read so far taken, and more are to come. It is not advanced meanwhile, so the wait spends
     *     no pass; the part's arrival wakes the pump
     */
    private function waitsForSnapshotPart(): bool
    {
        return $this->readsSnapshot() && $this->receivingVerdict !== false && $this->receiving->awaitsRows();
    }

    /**
     * Holds the row of a refused operation, and marks this end's copy of it frozen since now. A row
     * held already keeps the moment it first froze ({@see RtStaleness::mark()}).
     *
     * @param RtSyncStreamOperation $operation Operation refused
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     */
    private function hold(RtSyncStreamOperation $operation, ?SignalDispatch $origin = null): void
    {
        $this->heldRows[$operation->collectionKey][$operation->stateId] = true;
        $this->markHeld($operation->collectionKey, [$operation->stateId], microtime(true), $origin);
    }

    /**
     * Marks this end's copy of held rows, through the host when it has a say.
     *
     * @param string $collectionKey Collection of the rows
     * @param list<string> $stateIds Rows the hold froze, or let go of
     * @param ?float $since Microtime the hold began, or null when the rows have a base again
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     */
    private function markHeld(string $collectionKey, array $stateIds, ?float $since, ?SignalDispatch $origin = null): void
    {
        if ($this->staleness !== null) {
            ($this->staleness)($collectionKey, $stateIds, $since, $origin);
        } elseif ($since === null) {
            RtStaleness::clear($collectionKey, $stateIds);
        } else {
            RtStaleness::mark($collectionKey, $stateIds, $since);
        }
    }

    /**
     * Advances the apply the host handed back. An apply that raises instead of answering is
     * answered refused here, so its window slot comes back and the stream does not stall. A
     * snapshot's staging that waits for the next part is left where it stands until the part is
     * read ({@see self::waitsForSnapshotPart()}).
     *
     * @param RtWorkBudget $budget Allowance of the current RT pass
     * @return bool Whether the apply ended within the allowance, or waits for the next part of its snapshot
     * @throws InvalidFormatException Never: the answers this end writes are within their domain
     */
    private function advanceDelivery(RtWorkBudget $budget): bool
    {
        try {
            if (!self::advance($this->delivering, $budget, $this->waitsForSnapshotPart(...))) {
                return false;
            }
            if ($this->delivering->valid() && $this->waitsForSnapshotPart()) {
                return true;
            }
        } catch (Throwable $raised) {
            Logger::warning('An RT stream operation\'s apply raised instead of answering: ' . $raised->getMessage());
            ($this->deliveringAnswer)(false);
        }
        $this->delivering = null;
        $this->deliveringAnswer = null;

        return true;
    }

    /**
     * Answers a part `refused`, which closes its position.
     *
     * @param RtSyncStreamFrame $part Part refused
     * @param string $reason What was wrong with it, for the log
     * @throws InvalidFormatException Never: the answer names a received, valid position
     */
    private function refuse(RtSyncStreamFrame $part, string $reason): void
    {
        $status = RtSyncStreamStatus::Refused;
        Logger::warning("Answering an RT stream part {$status->value} [sequence={$part->sequence}] [part={$part->part}]: {$reason}");
        $this->answerClosing($part, $status);
    }

    /**
     * Answers a part or a skip from ahead `gap`. This end's position does not move and nothing closes, so the
     * answer is not remembered: the position gets its own answer once it is reached.
     *
     * @param RtSyncStreamFrame $part Part or skip that is not the expected one
     * @param string $reason What was expected, for the log
     * @throws InvalidFormatException Never: the answer names a received, valid position
     */
    private function answerGap(RtSyncStreamFrame $part, string $reason): void
    {
        $status = RtSyncStreamStatus::Gap;
        Logger::warning("Answering an RT stream part {$status->value} [sequence={$part->sequence}] [part={$part->part}]: {$reason}");
        $this->emit(RtSyncStreamFrame::ack($part->streamId, $part->sequence, $part->part, $status));
    }

    /**
     * Writes the closing answer of a position - `applied`, `refused` or `skipped` - and remembers it for a
     * repeat of the position: every closing answer of the receiving direction leaves through here. It is
     * remembered by the number of its position while that position is among the last
     * {@see self::CLOSED_POSITIONS} this end went past ({@see self::passPosition()}), not by its turn among
     * the closings: positions do not close in their order where the host settles them on its own time.
     *
     * @param RtSyncStreamFrame $part Part or skip the position closes at
     * @param RtSyncStreamStatus $status Closing answer
     * @throws InvalidFormatException Never: the answer names a received, valid position
     */
    private function answerClosing(RtSyncStreamFrame $part, RtSyncStreamStatus $status): void
    {
        $answer = RtSyncStreamFrame::ack($part->streamId, $part->sequence, $part->part, $status);
        unset($this->unanswered[$part->sequence]);
        $this->retireReceivedFreezes($part->sequence);
        if ($part->sequence >= $this->expectedSequence - self::CLOSED_POSITIONS) {
            $this->closingAnswers[$part->sequence] = $answer;
        }
        if ($part->sequence === $this->incomingCompletedThrough + 1) {
            // Passed positions absent from the open set have closed, even when their answers have aged out.
            $this->incomingCompletedThrough = (array_key_first($this->unanswered) ?? $this->expectedSequence) - 1;
            if ($this->wakeAfterIncomingAdvance !== null) {
                ($this->wakeAfterIncomingAdvance)($this);
            }
        }
        $this->emit($answer);
    }

    /** @param int $position Incoming position whose post-cut notices ended */
    private function retireReceivedFreezes(int $position): void
    {
        if (isset($this->receivedFreezes[$position])) {
            RtNativeRetirement::detach($this->receivedFreezes[$position]);
            unset($this->receivedFreezes[$position]);
        }
    }

    /**
     * Moves the receiving direction past the position it expected - accepted to its end, or given up - to the
     * first part of the next one. The position stays open until its terminal outcome is recorded. The closing
     * answer of the position {@see self::CLOSED_POSITIONS} behind the one passed falls out of the ones remembered.
     */
    private function passPosition(): void
    {
        unset($this->closingAnswers[$this->expectedSequence - self::CLOSED_POSITIONS]);
        $this->unanswered[$this->expectedSequence] = true;
        ++$this->expectedSequence;
        $this->expectedPart = 0;
    }

    /**
     * Answers a part or a skip of a position this end is past already. Its sender writes it again when the
     * answer did not reach it, so it is given the answer again and the position does not move: the closing
     * answer of a closed position while it is remembered; `next` for the last part taken of the operation being
     * received, once that part is read. A position accepted to its end and not answered yet, and a part not read
     * yet, get nothing here: their answer is written when it is due, on the writer the host has then. Any other
     * repeat is logged and left.
     *
     * @param RtSyncStreamFrame $part Part or skip received again
     * @throws InvalidFormatException Never: the answer names a received, valid position
     */
    private function answerRepeated(RtSyncStreamFrame $part): void
    {
        $closing = $this->closingAnswers[$part->sequence] ?? null;
        if ($closing !== null) {
            $this->emit($closing);

            return;
        }
        if (isset($this->unanswered[$part->sequence])) {
            return;
        }
        if ($part->sequence === $this->expectedSequence && $part->part === $this->expectedPart - 1 && $part->isPart() && !$part->final) {
            // It is the last frame accepted, so the queue holds it until it is read, and its `next` is written then.
            if ($this->incoming->isEmpty()) {
                $this->emit(RtSyncStreamFrame::ack($part->streamId, $part->sequence, $part->part, RtSyncStreamStatus::Next));
            }

            return;
        }
        Logger::warning("Ignoring a repeated RT stream part [sequence={$part->sequence}] [part={$part->part}]");
    }

    /**
     * Runs the pump on the host's pass, or at once until it is out of work; a wake from inside a
     * running pump asks for one more round instead of nesting.
     *
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @throws LogicException When a segmented lease closed or a work protocol broke
     * @throws InvalidFormatException Never: the answers this end writes are within their domain
     * @throws InvalidArgumentException Never: a fresh allowance is valid
     */
    private function wakeUp(?SignalDispatch $origin = null): void
    {
        if ($this->wake !== null) {
            ($this->wake)($this, $origin);

            return;
        }
        if ($this->pumping) {
            $this->pumpAgain = true;

            return;
        }
        $this->pumping = true;
        try {
            do {
                $this->pumpAgain = false;
                while ($this->pump(new RtWorkBudget(), $origin)) {
                }
            } while ($this->pumpAgain);
        } finally {
            $this->pumping = false;
        }
    }
}
