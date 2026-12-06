<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Request;

use Closure;
use Hilos\Core\Router\LocalAgentSignalSend;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerPayloadSpan;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\ReadyWork;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Utils\Logger;
use SplQueue;
use Throwable;

/** One master's request callbacks belong to the same process and lifetime as its numbered sessions. */
final class PeerRequests
{
    private int $lastId = 0;
    /** @var array<int, array<int, PeerPendingRequest>> Open requests by exact local session and request number */
    private array $open = [];
    /** @var SplQueue<Closure((Closure(Throwable): void)=): bool> Each turn consumes one position. Retirement collects worker callback failures. */
    private SplQueue $batches;
    private ?ReadyWork $ready = null;
    private bool $running = false;

    public function __construct()
    {
        $this->batches = new SplQueue();
    }

    /**
     * @param ?PeerNodeSession $session Captured destination, absent when there is no route
     * @param Closure(PeerRequestOutcome): void $onOutcome Sender's callback
     * @param ?LocalAgentSignalSend $workerSend Return path when the outcome is owed to an original worker IPC
     * @return PeerPendingRequest Request identity and future handoff position
     */
    public function open(?PeerNodeSession $session, Closure $onOutcome, ?LocalAgentSignalSend $workerSend = null): PeerPendingRequest
    {
        $request = new PeerPendingRequest(++$this->lastId, $onOutcome, $workerSend);
        if ($session === null) {
            $workerSend?->deferRefusal();
            $this->enqueue([$request], new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
        } else {
            $this->open[spl_object_id($session)][$request->id] = $request;
        }
        return $request;
    }

    /**
     * @param PeerNodeSession $session Session returning the answer or refusing admission
     * @param int $requestId Sender's request number
     * @param PeerRequestOutcome $outcome Decision for the original request
     */
    public function settle(PeerNodeSession $session, int $requestId, PeerRequestOutcome $outcome): void
    {
        $key = spl_object_id($session);
        $request = $this->open[$key][$requestId] ?? null;
        if ($request === null) {
            return;
        }
        unset($this->open[$key][$requestId]);
        if ($this->open[$key] === []) {
            unset($this->open[$key]);
        }
        $this->enqueue([$request], $outcome);
    }

    /**
     * @param PeerNodeSession $session Ended session, including requests already acknowledged without an answer
     * @param int $writtenThrough Highest position handed to any writer of this generation
     */
    public function end(PeerNodeSession $session, int $writtenThrough): void
    {
        $key = spl_object_id($session);
        if (isset($this->open[$key])) {
            $this->enqueue($this->open[$key], writtenThrough: $writtenThrough);
            unset($this->open[$key]);
        }
    }

    /**
     * @param array<int, PeerPendingRequest> $requests One settled request or an ended session's entire open set
     * @param ?PeerRequestOutcome $outcome Known answer, absent when classified at session end
     * @param int $writtenThrough Sticky handoff boundary of the ended session
     */
    private function enqueue(array $requests, ?PeerRequestOutcome $outcome = null, int $writtenThrough = 0): void
    {
        $this->batches->enqueue(static function (?Closure $onRetirementFailure = null) use (&$requests, $outcome, $writtenThrough): bool {
            $key = key($requests);
            if ($key === null) {
                return false;
            }
            $request = $requests[$key];
            unset($requests[$key]);
            if ($onRetirementFailure !== null && $request->workerSend === null) {
                return $requests !== [];
            }
            $result = $outcome ?? new PeerRequestOutcome(
                $request->sequence !== null && $request->sequence <= $writtenThrough ? DeliveryOutcome::Unknown : DeliveryOutcome::NotDelivered,
            );
            try {
                ($request->onOutcome)($result);
            } catch (Throwable $failure) {
                if ($onRetirementFailure === null) {
                    Logger::warning("Peer request outcome handler failed: {$failure->getMessage()}");
                } else {
                    $onRetirementFailure($failure);
                }
            }
            return $requests !== [];
        });
        $this->ready?->markReady();
    }

    /** @param ?EventLoop $loop Current master loop, absent during manual service or between bindings */
    public function bind(?EventLoop $loop): void
    {
        $this->ready?->close();
        $this->ready = $loop?->createReadyWork($this->advance(...));
        if ($this->hasPending()) {
            $this->ready?->markReady();
        }
    }

    /** @return bool Whether any decided requests still need their callbacks */
    public function hasPending(): bool
    {
        return !$this->batches->isEmpty();
    }

    /** Deliver one bounded portion. Requests opened by a callback wait for the following turn. */
    public function advance(): void
    {
        if ($this->running || !$this->hasPending()) {
            return;
        }
        $this->running = true;
        $queue = $this->batches;
        $last = $queue->top();
        $handle = $this->ready;
        try {
            for ($i = 0; $i < PeerPayloadSpan::BLOCK_FRAMES && $queue === $this->batches && $handle === $this->ready; ++$i) {
                $batch = $queue->bottom();
                if (!$batch()) {
                    $queue->dequeue();
                    if ($batch === $last) {
                        break;
                    }
                }
            }
        } finally {
            $this->running = false;
            if ($this->hasPending()) {
                $this->ready?->markReady();
            } else {
                $this->ready?->cancel();
            }
        }
    }

    /** @throws Throwable First failed worker outcome after every remaining worker send has had its attempt */
    public function retire(): void
    {
        $this->bind(null);
        $this->open = [];
        $decided = $this->batches;
        $this->batches = new SplQueue();
        $failure = null;
        $rememberFailure = static function (Throwable $raised) use (&$failure): void {
            $failure ??= $raised;
        };
        foreach ($decided as $batch) {
            while ($batch($rememberFailure)) {
                // Finish only the finite worker obligations captured at retirement.
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }
}
