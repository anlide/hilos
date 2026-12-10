<?php

declare(strict_types=1);

namespace Hilos\Socket\Worker;

use Closure;
use Generator;
use Hilos\Cluster\Peer\Topic\FreezeJsonScan;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\ReadyWork;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\ProtectedMode\FreezeDispatchBudget;
use Hilos\ProtectedMode\FreezeWindowWritePause;
use Hilos\Runtime\Ordinary\RtOrdinaryAdmission;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use SplQueue;
use Throwable;
use WeakReference;

/** Ready IPC photographs and deferred storage, in dispatch order across all workers. */
final class WorkerCircleWork
{
    /** @var Closure(Generator<int, ?int>): void Stable owner of storage released after its last reader */
    public readonly Closure $deferRelease;

    private ?EventLoop $loop = null;
    private ?ReadyWork $ready = null;
    private ?int $transportDemandThrough = null;
    /** @var SplQueue<Generator<int, FreezeJsonScan|FreezeWindowWritePause|int|null>> Runnable cursors waiting before their next paid step */
    private readonly SplQueue $queue;
    /** @var array<int, Generator<int, int>> Prepared photographs waiting for actual FIFO room */
    private array $waitingForRt = [];

    /** @var array<int, Closure(): void> Owners with a prepared write on another dispatch share */
    private array $rtCapacityWaiters = [];

    /** @var array<int, Generator<int, int|FreezeWindowWritePause>> Local writes at their original publication point */
    private array $windowWritesWaitingForRt = [];

    public function __construct(private FreezeDispatchBudget $budget = new FreezeDispatchBudget())
    {
        $this->queue = new SplQueue();
        $owner = WeakReference::create($this);
        $this->deferRelease = static fn (Generator $release) => $owner->get()?->enqueue($release);
        $this->share($budget);
    }

    /** @param FreezeDispatchBudget $budget Shared allowance for the owning master */
    public function share(FreezeDispatchBudget $budget): void
    {
        $this->budget = $budget;
        $owner = WeakReference::create($this);
        $budget->workerDemand = static fn (): bool => $owner->get()?->hasDemand() === true;
    }

    /** @param ?EventLoop $loop Master dispatch, or null during detach */
    public function bind(?EventLoop $loop): void
    {
        $this->ready?->close();
        $this->loop = $loop;
        $this->transportDemandThrough = null;
        $owner = WeakReference::create($this);
        $this->ready = $loop?->createReadyWork(static fn () => $owner->get()?->dispatch());
        if ($this->hasWork()) {
            $this->ready?->markReady();
        }
    }

    /** @param Generator<int, FreezeJsonScan|FreezeWindowWritePause|int|null> $work Cursor suspended before each actual operation */
    public function enqueue(Generator $work): void
    {
        $this->queue->enqueue($work);
        $this->ready?->markReady();
    }

    /**
     * @param WorkerCircleInput $input Exact request whose publication was refused before effect
     * @param Generator<int, int> $retry Publication with its already prepared photograph and draft
     */
    public function waitForRt(WorkerCircleInput $input, Generator $retry): void
    {
        $this->waitingForRt[spl_object_id($input)] = $retry;
        $this->armRtWaitWake();
    }

    /**
     * @internal Keeps the original publication on its owner's dispatch share.
     * @param object $attempt Exact local effect waiting for ordinary RT room
     * @param Closure(): void $wake Marks the original owner ready
     */
    public function waitForRtCapacity(object $attempt, Closure $wake): void
    {
        $this->rtCapacityWaiters[spl_object_id($attempt)] = $wake;
        $this->armRtWaitWake();
    }

    /** @param object $attempt Exact local effect that is no longer current */
    public function cancelRtCapacityWait(object $attempt): void
    {
        unset($this->rtCapacityWaiters[spl_object_id($attempt)]);
    }

    /**
     * @param Generator<int, int|FreezeWindowWritePause> $cursor Original local publication
     * @return Closure(): void Wakes this exact cursor on cancellation or deadline
     */
    public function startWindowWrite(Generator $cursor): Closure
    {
        $this->enqueue($cursor);
        $owner = WeakReference::create($this);
        $weak = WeakReference::create($cursor);
        return static function () use ($owner, $weak): void {
            $work = $weak->get();
            if ($work !== null) {
                $owner->get()?->wakeWindowWrite($work);
            }
        };
    }

    /** Rechecks held writes when the original standalone window ends. */
    public function wakeWindowWrites(): void
    {
        $waiting = $this->windowWritesWaitingForRt;
        $this->windowWritesWaitingForRt = [];
        $this->releaseWaitCohort($waiting);
    }

    /** @param Generator<int, int|FreezeWindowWritePause> $cursor Exact departing caller's write */
    private function wakeWindowWrite(Generator $cursor): void
    {
        $key = spl_object_id($cursor);
        if (isset($this->windowWritesWaitingForRt[$key])) {
            unset($this->windowWritesWaitingForRt[$key]);
            $this->enqueue($cursor);
        }
    }

    /** Arms the single owner wake for the ordinary RT FIFO. */
    private function armRtWaitWake(): void
    {
        $owner = WeakReference::create($this);
        RtOrdinaryAdmission::wakeOnUnattendedCapacityRelease(static fn () => $owner->get()?->releaseRtWaits());
    }

    /** @param WorkerCircleInput $input Request whose original deadline or IPC has ended */
    public function cancelRtWait(WorkerCircleInput $input): void
    {
        unset($this->waitingForRt[spl_object_id($input)]);
    }

    /** @return bool Whether a cursor can advance without another input frame */
    public function hasWork(): bool
    {
        return !$this->queue->isEmpty();
    }

    /** @return ?EventLoop Master dispatch owning the current IPC links */
    public function transportLoop(): ?EventLoop
    {
        return $this->loop;
    }

    /**
     * @param int $bytes Complete line about to be queued or offered
     * @return bool Whether the shared IPC allowance can fund this visit
     * @throws InvalidArgumentException When the requested byte cost is negative
     */
    public function reserveTransport(int $bytes): bool
    {
        $budget = $this->transportBudget();

        return $budget === null || $budget->takeExact($bytes) !== null;
    }

    /**
     * @return ?RtWorkBudget The shared worker allowance of the live master dispatch
     * @throws InvalidArgumentException Never: the dispatch shares have fixed positive limits
     */
    public function transportBudget(): ?RtWorkBudget
    {
        if ($this->loop === null) {
            return null;
        }
        $this->transportDemandThrough = $this->loop->dispatchNumber() + 1;

        return $this->budget->worker($this->loop);
    }

    /** Moves the wait cohorts to the same budget as other worker cursors. */
    private function releaseRtWaits(): void
    {
        $waiting = $this->waitingForRt;
        $this->waitingForRt = [];
        $this->releaseWaitCohort($waiting);
        $this->wakeWindowWrites();
        $waiters = $this->rtCapacityWaiters;
        $this->rtCapacityWaiters = [];
        if ($waiters !== []) {
            $this->enqueue((static function () use ($waiters): Generator {
                foreach ($waiters as $wake) {
                    yield 0;
                    $wake();
                }
            })());
        }
    }

    /** @param array<int, Generator<int, int|FreezeWindowWritePause>> $waiting Original wait positions */
    private function releaseWaitCohort(array $waiting): void
    {
        if ($waiting === []) {
            return;
        }
        $this->enqueue((function () use ($waiting): Generator {
            while ($waiting !== []) {
                yield 0;
                $first = array_key_first($waiting);
                $this->enqueue($waiting[$first]);
                unset($waiting[$first]);
            }
        })());
    }

    /** @return bool Whether IPC work competes for the next dispatch */
    private function hasDemand(): bool
    {
        return $this->hasWork() || ($this->loop !== null && $this->transportDemandThrough !== null
            && $this->loop->dispatchNumber() <= $this->transportDemandThrough);
    }

    /**
     * @template Result
     * @param Generator<int, RtWork, int, Result> $operation RT cursor offering steps that fit a freeze dispatch
     * @return Generator<int, int, mixed, Result> The same cursor in freeze work units
     */
    public static function paidRtSteps(Generator $operation): Generator
    {
        while ($operation->valid()) {
            $bytes = $operation->current()->bytes;
            yield $bytes;
            $operation->send($bytes);
        }

        return $operation->getReturn();
    }

    /**
     * @param RtWorkBudget $budget Remainder of the current master dispatch
     * @throws Throwable When an IPC cursor cannot finish its work
     */
    public function advance(RtWorkBudget $budget): void
    {
        while ($this->hasWork()) {
            $work = $this->queue->bottom();
            $step = $work->current();
            // The marker is reached only after an already paid, refused publication.
            $granted = FreezeJsonScan::reserve($budget, $step instanceof FreezeWindowWritePause ? 0 : $step);
            if ($granted === null) {
                break;
            }

            $this->queue->dequeue();
            FreezeJsonScan::resume($work, $budget, $step instanceof FreezeWindowWritePause ? 0 : $step, $granted);
            if ($work->valid()) {
                if ($work->current() === FreezeWindowWritePause::RtCapacity) {
                    $this->windowWritesWaitingForRt[spl_object_id($work)] = $work;
                    $this->armRtWaitWake();
                } else {
                    $this->queue->enqueue($work);
                }
            }
            unset($work);
        }
    }

    /**
     * @throws InvalidArgumentException Never: dispatch reservations fit the fixed allowance
     * @throws Throwable When a ready cursor cannot finish its work
     */
    private function dispatch(): void
    {
        if ($this->loop === null) {
            return;
        }
        try {
            $this->advance($this->budget->worker($this->loop));
        } finally {
            if ($this->hasWork()) {
                $this->ready?->markReady();
            }
        }
    }
}
