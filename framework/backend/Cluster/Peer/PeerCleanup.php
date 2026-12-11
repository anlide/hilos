<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

use Closure;
use Generator;
use Hilos\Cluster\Peer\Session\PeerMarkedPayload;
use Hilos\Cluster\Peer\Session\PeerPayloadSpan;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\ReadyWork;
use SplQueue;
use Throwable;

/** The master's peer server outlives a closed socket and owns the remaining local release work. */
final class PeerCleanup
{
    public const int STEPS_PER_TURN = 64;

    /** @var SplQueue<Closure(): bool> Each step releases one item and reports whether more work remains */
    private SplQueue $work;
    /** @var array<int, SplQueue<PeerPayloadSpan>> At most one bucket per bit of a payload byte count */
    private array $retired = [];
    private ?EventLoop $loop = null;
    private ?ReadyWork $ready = null;
    private int $remaining = self::STEPS_PER_TURN;
    private bool $running = false;
    public private(set) bool $terminal = false;
    private int $reusedBytes = 0;
    private int $retiredBytes = 0;
    private int $arrivals = 0;
    /** @var ?Closure(): void Last receipt settlement after terminal release */
    private ?Closure $settle = null;

    /** @param ?Closure(Generator<int, int>): void $retireFreeze Retirement on the master's shared freeze allowance */
    public function __construct(private readonly ?Closure $retireFreeze = null)
    {
        $this->work = new SplQueue();
    }

    /** @param ?EventLoop $loop Event loop of the live peer server, or null while detached */
    public function bind(?EventLoop $loop): void
    {
        $this->ready?->close();
        $this->loop = $this->terminal ? null : $loop;
        $this->ready = $this->loop?->createReadyWork($this->advance(...));
        if ($this->hasPending()) {
            $this->ready?->markReady();
        }
    }

    /** @param Closure(): bool $step One bounded step, true while another is runnable */
    public function schedule(Closure $step): void
    {
        if (!$this->terminal || $this->running) {
            $this->work->enqueue($step);
            $this->ready?->markReady();
        }
    }

    /** @param Closure(): bool $step Physical disposal owed even by the last reader after shutdown */
    public function discard(Closure $step): void
    {
        if ($this->terminal && !$this->running) {
            while ($step()) {
                // A terminal master has no later dispatch.
            }
            return;
        }
        $this->schedule($step);
    }

    /** @param ?PeerPayloadSpan $span Acknowledged or abandoned payloads */
    public function retire(?PeerPayloadSpan $span): void
    {
        if ($span !== null) {
            $this->retiredBytes += $span->bytes;
            $this->enqueueSpan($span);
            if ($this->terminal && !$this->running) {
                while ($this->retired !== []) {
                    $this->releaseBlock();
                }
            } else {
                $this->ready?->markReady();
            }
        }
    }

    /**
     * @param PeerPayloadSpan $span Acknowledged or abandoned leaf containing freeze positions
     * @return Generator<int, int> Each freeze position surrendered after its own storage cost is reserved
     */
    private function releaseFreezeSpan(PeerPayloadSpan $span): Generator
    {
        while ($span->frames > 1) {
            yield 0;
            [$first, $span] = $span->split(1);
            if ($first->frameIndex->hasFreezeWork) {
                yield PeerMarkedPayload::retainedLength($first->retainedPayload(0));
            } else {
                $this->retire($first);
            }
            unset($first);
            if (!$span->frameIndex->hasFreezeWork) {
                $this->retire($span);
                return;
            }
        }
        yield PeerMarkedPayload::retainedLength($span->retainedPayload(0));
    }

    /** @param Closure(): bool $step Start a close with the unspent portion of this owner */
    public function start(Closure $step): void
    {
        if ($this->running) {
            $this->schedule($step);
            return;
        }
        if ($this->remaining === 0 || $this->terminal) {
            $this->discard($step);
            return;
        }
        $this->deferReadyTicket();
        $this->running = true;
        $failure = null;
        try {
            while ($this->remaining > 0) {
                --$this->remaining;
                if (!$step()) {
                    break;
                }
                if ($this->remaining === 0 || $this->terminal) {
                    $this->schedule($step);
                    break;
                }
            }
        } catch (Throwable $raised) {
            $failure = $raised;
        } finally {
            $this->running = false;
        }
        if ($this->terminal) {
            $late = $this->runPortion();
            $failure ??= $late;
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param int $bytes Size of the incoming payload
     * @param int $window Session capacity being reused
     */
    public function reuse(int $bytes, int $window): void
    {
        if ($this->retired === []) {
            return;
        }
        $this->arrivals = min($window, $this->arrivals + $bytes);
        $this->reusedBytes += $bytes;
        if ($this->running || $this->remaining === 0) {
            return;
        }
        $threshold = max(1, intdiv($window, self::STEPS_PER_TURN));
        $class = max(array_keys($this->retired));
        $cost = $this->retired[$class]->bottom()->largestBlockBytes;
        if ($cost < $threshold && ($this->retiredBytes < $window || $this->arrivals < $window)) {
            return;
        }
        if ($this->reusedBytes >= $cost) {
            $this->deferReadyTicket();
            --$this->remaining;
            $this->releaseBlock();
        }
    }

    /** Inline work spends this dispatch's allowance. Only a ticket past its frozen prefix may replenish it. */
    private function deferReadyTicket(): void
    {
        $this->ready?->cancel();
        if ($this->hasPending()) {
            $this->ready?->markReady();
        }
    }

    /** @param PeerPayloadSpan $span Root whose largest leaf determines its release bucket */
    private function enqueueSpan(PeerPayloadSpan $span): void
    {
        $class = strlen(decbin($span->largestBlockBytes));
        $this->retired[$class] ??= new SplQueue();
        $this->retired[$class]->enqueue($span);
    }

    /**
     * Release one whole leaf. Small acknowledged frames cannot trap multiple refills of large payloads behind them.
     * Only a single tree path is detached, and its depth is bounded by the width of a frame position.
     */
    private function releaseBlock(): void
    {
        if ($this->retired === []) {
            return;
        }
        $class = max(array_keys($this->retired));
        $bucket = $this->retired[$class];
        $span = $bucket->dequeue();
        if ($bucket->isEmpty()) {
            unset($this->retired[$class]);
        }
        while ($span->left !== null) {
            if ($span->left->largestBlockBytes >= $span->right->largestBlockBytes) {
                $this->enqueueSpan($span->right);
                $span = $span->left;
            } else {
                $this->enqueueSpan($span->left);
                $span = $span->right;
            }
        }
        if ($span->frameIndex->hasFreezeWork && $this->retireFreeze !== null && !$this->terminal) {
            ($this->retireFreeze)($this->releaseFreezeSpan($span));
        }
        $this->retiredBytes -= $span->bytes;
        $this->reusedBytes = max(0, $this->reusedBytes - $span->bytes);
        if ($this->retired === []) {
            $this->reusedBytes = 0;
            $this->arrivals = 0;
        }
        if (!$this->hasPending()) {
            $this->ready?->cancel();
        }
    }

    /** @return bool Whether any release can advance without another socket event */
    public function hasPending(): bool
    {
        return $this->retired !== [] || !$this->work->isEmpty();
    }

    /**
     * Service the remaining callbacks and payload blocks in one shared portion.
     *
     * @throws Throwable First failed step, after arranging progress for independent work
     */
    public function advance(): void
    {
        $failure = $this->runPortion();
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** Open the manual tick's allowance before its socket callbacks can start a close. */
    public function beginTurn(): void
    {
        if (!$this->running) {
            $this->remaining = self::STEPS_PER_TURN;
        }
    }

    /**
     * @param bool $newTurn Whether this entrance opens a new allowance
     * @return ?Throwable First failed step for the enclosing tick or terminal exit to report
     */
    public function runPortion(bool $newTurn = true): ?Throwable
    {
        if ($this->running) {
            return null;
        }
        if ($newTurn) {
            $this->beginTurn();
        }
        $this->running = true;
        try {
            $failure = $this->spendPortion();
        } finally {
            $this->running = false;
        }
        if ($this->terminal && $this->settle !== null) {
            $settle = $this->settle;
            $this->settle = null;
            try {
                $settle();
            } catch (Throwable $raised) {
                $failure ??= $raised;
            }
        }
        if ($failure !== null) {
            // ReadyWork retires the throwing handle. The next callback belongs to a fresh handle.
            $this->bind($this->loop);
            return $failure;
        }
        if ($this->hasPending()) {
            $this->ready?->markReady();
        } else {
            $this->ready?->cancel();
        }
        return null;
    }

    /** @return ?Throwable First failed step, with unstarted or explicitly continued work still owned */
    private function spendPortion(): ?Throwable
    {
        $failure = null;
        do {
            if ($this->terminal) {
                $this->remaining = self::STEPS_PER_TURN;
            }
            while ($this->remaining > 0 && $this->hasPending()) {
                --$this->remaining;
                try {
                    if (!$this->work->isEmpty() && ($this->retired === [] || $this->remaining % 2 === 1)) {
                        $step = $this->work->dequeue();
                        if ($step()) {
                            $this->work->enqueue($step);
                        }
                    } else {
                        $this->releaseBlock();
                    }
                } catch (Throwable $raised) {
                    $failure ??= $raised;
                }
                try {
                    unset($step);
                } catch (Throwable $raised) {
                    $failure ??= $raised;
                }
                if ($failure !== null && !$this->terminal) {
                    break;
                }
            }
        } while ($this->terminal && $this->hasPending());
        return $failure;
    }

    /**
     * Release all surrendered ownership, including work returned by a step that called finish itself.
     *
     * @param ?Closure(): void $settle Check outstanding source receipts after the physical FIFO is gone
     * @throws Throwable First release failure after the other steps have run
     */
    public function finish(?Closure $settle = null): void
    {
        $nested = $this->running && !$this->terminal;
        $this->settle ??= $settle;
        $this->terminal = true;
        $this->bind(null);
        if ($nested) {
            // The active step will return its own continuation to the outer portion.
            $failure = $this->spendPortion();
            if ($failure !== null) {
                throw $failure;
            }
        } else {
            $this->advance();
        }
    }
}
