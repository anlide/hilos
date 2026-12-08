<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

use Closure;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\ReadyWork;
use Hilos\Core\Exception\LogicException;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Utils\Logger;
use Random\RandomException;
use SplQueue;
use Throwable;

/** One master's continuation across all ended peer generations, independent of their replacement writers. */
final class PeerSessionOutcomes
{
    /** @var SplQueue<PeerOutcomeCursor> Each generation owns its original sequence and handoff boundary */
    private readonly SplQueue $cursors;
    /** @var list<Closure(PeerSessionEnd, PeerFrameOutcome): void> */
    private array $listeners = [];
    private ?EventLoop $loop = null;
    private ?ReadyWork $ready = null;
    private bool $running = false;
    private bool $terminal = false;

    public function __construct()
    {
        $this->cursors = new SplQueue();
    }

    /** @param Closure(PeerSessionEnd, PeerFrameOutcome): void $listener Observer in registration order */
    public function listen(Closure $listener): void
    {
        $this->listeners[] = $listener;
    }

    /** @param ?EventLoop $loop Current master loop, null between bindings */
    public function bind(?EventLoop $loop): void
    {
        $this->ready?->close();
        $this->loop = $this->terminal ? null : $loop;
        $this->ready = $this->loop?->createReadyWork($this->advance(...));
        if ($this->hasPending()) {
            $this->ready?->markReady();
        }
    }

    /** @param PeerOutcomeCursor $cursor Metadata surrendered by one ended session */
    public function enqueue(PeerOutcomeCursor $cursor): void
    {
        if (!$cursor->hasNext()) {
            $cursor->report();
            return;
        }
        $this->cursors->enqueue($cursor);
        $this->ready?->markReady();
    }

    /** @return bool Whether outcomes still need a turn during normal service or shutdown drain */
    public function hasPending(): bool
    {
        return !$this->cursors->isEmpty();
    }

    /**
     * Spend one shared allowance. A listener may replace the loop or stop the master from inside its callback.
     *
     * @throws RandomException When an unwritten upload cannot return its refusal
     * @throws LogicException If the packer omitted a numbered position's type
     */
    public function advance(): void
    {
        if ($this->running) {
            return;
        }
        $this->running = true;
        $handle = $this->ready;
        try {
            $this->runPortion();
        } catch (RandomException $failure) {
            if ($handle !== null && $this->ready === $handle) {
                $this->bind($this->loop);
            }
            throw $failure;
        } finally {
            $this->running = false;
            if ($this->hasPending()) {
                $this->ready?->markReady();
            } else {
                $this->ready?->cancel();
            }
        }
    }

    /**
     * @throws LogicException If a numbered position has no type
     * @throws RandomException After the observers of the failed upload position have been notified
     */
    private function runPortion(): void
    {
        $handle = $this->ready;
        for ($i = 0; $i < PeerPayloadSpan::BLOCK_FRAMES && $this->hasPending() && $this->ready === $handle; ++$i) {
            $cursor = $this->cursors->bottom();
            $frame = $cursor->take($reply);
            $last = !$cursor->hasNext();
            if ($last) {
                $this->cursors->dequeue();
            }
            $failure = null;
            if (!$this->terminal && $reply !== null && $frame->outcome === DeliveryOutcome::NotDelivered) {
                try {
                    $reply->reportUnwritten($cursor->end->nodeId, $cursor->leaderId);
                } catch (RandomException $fatal) {
                    $failure = $fatal;
                }
            }
            foreach ($this->listeners as $listener) {
                if ($this->terminal) {
                    break;
                }
                try {
                    $listener($cursor->end, $frame);
                } catch (Throwable $observerFailure) {
                    Logger::warning("Peer session frame outcome listener failed for {$cursor->end->nodeId}: {$observerFailure->getMessage()}");
                }
            }
            if ($last) {
                $cursor->report();
            }
            if ($failure !== null) {
                throw $failure;
            }
        }
    }

    /** Terminal retirement closes the handle before any remaining positions are released. */
    public function retire(): void
    {
        $this->terminal = true;
        $this->listeners = [];
        $this->bind(null);
    }

    /**
     * Finish local disposal after the last recipient has retired. No later dispatch is available.
     *
     * @throws LogicException If a numbered position has no type
     */
    public function finish(): void
    {
        $this->retire();
        while ($this->hasPending()) {
            $this->runPortion();
        }
    }
}
