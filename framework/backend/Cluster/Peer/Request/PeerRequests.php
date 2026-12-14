<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Request;

use Closure;
use Hilos\Cluster\Peer\PeerSendAdmission;
use Hilos\Core\Router\LocalAgentSignalSend;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerPayloadSpan;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Daemon\SignalHoldIndex;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\EventLoop\ReadyWork;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Utils\Logger;
use Random\RandomException;
use SplQueue;
use Throwable;

/** One master's request callbacks belong to the same process and lifetime as its numbered sessions. */
final class PeerRequests
{
    private int $lastId = 0;
    /** @var array<int, array<int, PeerPendingRequest>> Open requests by exact local session and request number */
    private array $open = [];
    /** @var array<int, array<int, Closure(int): PeerSendAdmission>> Return paths addressable while their requests are open */
    private array $workingRelays = [];
    /** @var array<int, SignalHoldIndex> Each session's request IDs with expiry times as positions */
    private array $deadlines = [];
    private SignalHoldIndex $sessionHeads;
    /** @var SplQueue<Closure((Closure(Throwable): void)=): bool> Each turn consumes one position. Retirement collects worker callback failures. */
    private SplQueue $batches;
    private ?ReadyWork $ready = null;
    private ?ReadyWork $deadlineReady = null;
    private ?EventLoopTimer $timer = null;
    private ?int $armedAtMs = null;
    private bool $running = false;
    private bool $checkingDeadlines = false;
    /** @var Closure(): int Sender's UTC request clock */
    private readonly Closure $nowMs;

    /** @param ?Closure(): int $nowMs Testable clock, absent to use the current UTC time */
    public function __construct(?Closure $nowMs = null)
    {
        $this->nowMs = $nowMs ?? TimeHelper::nowMs(...);
        $this->batches = new SplQueue();
        $this->sessionHeads = new SignalHoldIndex();
    }

    /**
     * @param ?PeerNodeSession $session Captured destination, absent when there is no route
     * @param Closure(PeerRequestOutcome): void $onOutcome Sender's callback
     * @param ?LocalAgentSignalSend $workerSend Return path when the outcome is owed to an original worker IPC
     * @param bool $acceptsWorking Whether this confirmed peer signal can extend the wait
     * @param ?Closure(int): PeerSendAdmission $onWorking Return path for work notices on a confirmed relay
     * @return PeerPendingRequest Request identity and future handoff position
     */
    public function open(
        ?PeerNodeSession $session, Closure $onOutcome, ?LocalAgentSignalSend $workerSend = null, bool $acceptsWorking = false,
        ?Closure $onWorking = null,
    ): PeerPendingRequest {
        $request = new PeerPendingRequest(++$this->lastId, $onOutcome, $workerSend, $session?->nodeId, $acceptsWorking);
        if ($session === null) {
            $workerSend?->deferRefusal();
            $this->enqueue([$request], new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
        } else {
            $key = spl_object_id($session);
            $this->open[$key][$request->id] = $request;
            if ($acceptsWorking && $onWorking !== null) {
                $this->workingRelays[$key][$request->id] = $onWorking;
            }
        }
        return $request;
    }

    /**
     * @param PeerNodeSession $session Destination captured at open
     * @param PeerPendingRequest $request Exact open record
     * @param int $expiresAtMs Sender's absolute UTC expiry, including the allowance after the wire deadline
     */
    public function watch(PeerNodeSession $session, PeerPendingRequest $request, int $expiresAtMs): void
    {
        if (!$this->isOpen($session, $request)) {
            return;
        }
        $key = spl_object_id($session);
        $request->expiresAtMs = $expiresAtMs;
        $deadlines = $this->deadlines[$key] ??= new SignalHoldIndex();
        $deadlines->add($request->id, $expiresAtMs);
        $this->sessionHeads->add($key, $deadlines->minimumPosition());
        $this->armNext();
    }

    /**
     * @param PeerNodeSession $session Generation that admitted the working notice
     * @param int $requestId Sender's request number
     * @param int $until Work declaration in UTC milliseconds
     * @param int $expiresAtMs Expiry including the allowance after the work declaration
     * @throws RandomException When the original peer transport cannot obtain entropy
     */
    public function extendWorking(PeerNodeSession $session, int $requestId, int $until, int $expiresAtMs): void
    {
        $key = spl_object_id($session);
        $request = $this->findBeforeExpiry($key, $requestId);
        if ($request === null || !$request->acceptsWorking || $request->expiresAtMs === null
            || ($request->workingUntil !== null && $until <= $request->workingUntil)) {
            return;
        }
        $request->workingUntil = $until;
        if ($expiresAtMs > $request->expiresAtMs) {
            $this->watch($session, $request, $expiresAtMs);
        }
        try {
            ($this->workingRelays[$key][$requestId] ?? null)?->__invoke($until);
        } catch (RandomException $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            Logger::warning("Peer working relay failed: {$failure->getMessage()}");
        }
    }

    /**
     * @param PeerNodeSession $session Destination captured at open
     * @param PeerPendingRequest $request Exact record to check before admitting the frame
     * @return bool Whether that record is still open
     */
    public function isOpen(PeerNodeSession $session, PeerPendingRequest $request): bool
    {
        return ($this->open[spl_object_id($session)][$request->id] ?? null) === $request;
    }

    /**
     * @param PeerNodeSession $session Returning generation
     * @param int $requestId Sender's request number
     * @param PeerRequestOutcome $outcome Decision from the wire
     * @return ?PeerPendingRequest Matched request, absent for a late or unmatched outcome
     */
    public function settle(PeerNodeSession $session, int $requestId, PeerRequestOutcome $outcome): ?PeerPendingRequest
    {
        $key = spl_object_id($session);
        $request = $this->findBeforeExpiry($key, $requestId);
        if ($request !== null) {
            $this->take($key, $request);
            $this->enqueue([$request], $outcome);
            $this->armNext();
        }
        return $request;
    }

    /**
     * @param PeerNodeSession $session Destination of the refused admission
     * @param PeerPendingRequest $request Exact record refused by the local send path
     */
    public function refuseAdmission(PeerNodeSession $session, PeerPendingRequest $request): void
    {
        if (!$this->isOpen($session, $request)) {
            return;
        }
        $this->take(spl_object_id($session), $request);
        $request->workerSend?->deferRefusal();
        $this->enqueue([$request], new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
        $this->armNext();
    }

    /**
     * An incoming frame may be processed before the timer's next portion.
     *
     * @param int $key Exact local session identity
     * @param int $requestId Sender's request number
     * @return ?PeerPendingRequest Open record still within its wait limit
     */
    private function findBeforeExpiry(int $key, int $requestId): ?PeerPendingRequest
    {
        $request = $this->open[$key][$requestId] ?? null;
        $expiresAtMs = $request?->expiresAtMs;
        if ($expiresAtMs !== null && $expiresAtMs <= ($this->nowMs)()) {
            $this->expire($key, $requestId);
            $this->armNext();
            return null;
        }
        return $request;
    }

    /**
     * @param int $key Exact local session identity
     * @param PeerPendingRequest $request Exact open record to remove
     */
    private function take(int $key, PeerPendingRequest $request): void
    {
        $requestId = $request->id;
        unset($this->open[$key][$requestId], $this->workingRelays[$key][$requestId]);
        if ($this->open[$key] === []) {
            unset($this->open[$key], $this->workingRelays[$key]);
        }
        if ($request->expiresAtMs !== null) {
            $deadlines = $this->deadlines[$key];
            $deadlines->remove($requestId);
            $head = $deadlines->minimumPosition();
            if ($head === null) {
                unset($this->deadlines[$key]);
                $this->sessionHeads->remove($key);
            } else {
                $this->sessionHeads->add($key, $head);
            }
        }
    }

    /**
     * @param PeerNodeSession $session Ended session, including requests already acknowledged without an answer
     * @param int $writtenThrough Highest position handed to any writer of this generation
     */
    public function end(PeerNodeSession $session, int $writtenThrough): void
    {
        $key = spl_object_id($session);
        if (isset($this->open[$key])) {
            $this->enqueue(
                $this->open[$key],
                writtenThrough: $writtenThrough,
                deadlines: $this->deadlines[$key] ?? null,
                workingRelays: $this->workingRelays[$key] ?? [],
            );
            unset($this->open[$key], $this->deadlines[$key], $this->workingRelays[$key]);
            $this->sessionHeads->remove($key);
            $this->armNext();
        }
    }

    /**
     * @param array<int, PeerPendingRequest> $requests One settled request or an ended session's entire open set
     * @param ?PeerRequestOutcome $outcome Known answer, absent when classified at session end
     * @param int $writtenThrough Sticky handoff boundary of the ended session
     * @param ?SignalHoldIndex $deadlines Detached session index, released in the same portions as its records
     * @param array<int, Closure(int): PeerSendAdmission> $workingRelays Detached return paths, released with their records
     */
    private function enqueue(
        array $requests, ?PeerRequestOutcome $outcome = null, int $writtenThrough = 0, ?SignalHoldIndex $deadlines = null,
        array $workingRelays = [],
    ): void
    {
        $this->batches->enqueue(
            static function (?Closure $onRetirementFailure = null) use (&$requests, $outcome, $writtenThrough, $deadlines, &$workingRelays): bool {
                $key = key($requests);
                if ($key === null) {
                    return false;
                }
                $request = $requests[$key];
                unset($requests[$key], $workingRelays[$key]);
                $deadlines?->remove($key);
                if ($onRetirementFailure !== null && $request->workerSend === null) {
                    return $requests !== [];
                }
                $result = $outcome ?? new PeerRequestOutcome(
                    $request->sequence !== null && $request->sequence <= $writtenThrough ? DeliveryOutcome::Unknown : DeliveryOutcome::NotDelivered,
                );
                try {
                    ($request->onOutcome)($result);
                } catch (Throwable $failure) {
                    if ($onRetirementFailure !== null) {
                        $onRetirementFailure($failure);
                    } elseif ($failure instanceof RandomException) {
                        throw $failure;
                    } else {
                        Logger::warning("Peer request outcome handler failed: {$failure->getMessage()}");
                    }
                }
                return $requests !== [];
            },
        );
        $this->ready?->markReady();
    }

    /** @param ?EventLoop $loop Current master loop, absent during manual service or between bindings */
    public function bind(?EventLoop $loop): void
    {
        $this->ready?->close();
        $this->deadlineReady?->close();
        $this->timer?->close();
        $this->armedAtMs = null;
        $this->ready = $loop === null ? null : $this->createOutcomeWork($loop);
        $this->deadlineReady = $loop?->createReadyWork($this->advanceDeadlines(...));
        $this->timer = $loop?->createTimer(function (): void {
            $this->armedAtMs = null;
            $this->deadlineReady->cancel();
            $this->advanceDeadlines();
        });
        $this->armNext();
    }

    /** @return bool Whether callbacks or due manual deadlines can advance now */
    public function hasPending(): bool
    {
        $at = $this->sessionHeads->minimumPosition();
        return !$this->batches->isEmpty() || ($this->timer === null && $at !== null && $at <= ($this->nowMs)());
    }

    /** Consume one portion of due requests, then reselect the closest deadline. */
    public function advanceDeadlines(): void
    {
        if ($this->checkingDeadlines) {
            return;
        }
        $this->checkingDeadlines = true;
        try {
            for ($i = 0; $i < PeerPayloadSpan::BLOCK_FRAMES; ++$i) {
                $at = $this->sessionHeads->minimumPosition();
                if ($at === null || $at > ($this->nowMs)()) {
                    break;
                }
                $session = $this->sessionHeads->candidateAfter(null, PHP_INT_MAX, $at);
                $id = $this->deadlines[$session]->candidateAfter(null, PHP_INT_MAX, $at);
                $this->expire($session, $id);
            }
        } finally {
            $this->checkingDeadlines = false;
            $this->armNext();
        }
    }

    /** Arm one native wake. Recheck UTC after a bounded monotonic interval for distant deadlines. */
    private function armNext(): void
    {
        if ($this->timer === null || $this->checkingDeadlines) {
            return;
        }
        $at = $this->sessionHeads->minimumPosition();
        if ($at === $this->armedAtMs) {
            if ($at === null) {
                $this->deadlineReady->cancel();
            }
            return;
        }
        $timer = $this->timer;
        $this->armedAtMs = null;
        $this->deadlineReady->cancel();
        $nowMs = ($this->nowMs)();
        if ($at === null || $at <= $nowMs) {
            $timer->armAt(null);
            if ($at !== null) {
                $this->deadlineReady->markReady();
            }
            return;
        }
        $remaining = min($at - $nowMs, TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND);
        $when = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND + $remaining / TimeConstants::MS_PER_SECOND;
        $session = $this->sessionHeads->candidateAfter(null, PHP_INT_MAX, $at);
        $id = $this->deadlines[$session]->candidateAfter(null, PHP_INT_MAX, $at);
        $this->checkingDeadlines = true;
        try {
            $timer->armAt($when);
            if ($timer === $this->timer) {
                $this->armedAtMs = $at;
            } else {
                $timer->armAt(null);
            }
        } catch (EventLoopException $failure) {
            if ($timer === $this->timer) {
                $this->expire($session, $id, "Could not arm peer request deadline: {$failure->getMessage()}");
            }
        } finally {
            $this->checkingDeadlines = false;
            if ($this->sessionHeads->minimumPosition() !== $this->armedAtMs) {
                $this->deadlineReady?->markReady();
            }
        }
    }

    /**
     * @param int $session Exact local session identity
     * @param int $id Sender's request number
     * @param string $message Explanation of why the sender can no longer wait
     */
    private function expire(int $session, int $id, string $message = 'Peer request deadline elapsed'): void
    {
        $request = $this->open[$session][$id] ?? null;
        if ($request !== null) {
            $this->take($session, $request);
            $this->enqueue([$request], new PeerRequestOutcome(DeliveryOutcome::Unknown));
            Logger::error($message, ['nodeId' => $request->nodeId, 'requestId' => $id, 'expiresAtMs' => $request->expiresAtMs]);
        }
    }

    /**
     * Deliver one bounded portion. Requests opened by a callback wait for the following turn.
     *
     * @throws RandomException When an outcome callback encounters an entropy refusal
     */
    public function advance(): void
    {
        if ($this->running || $this->batches->isEmpty()) {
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
            if (!$this->batches->isEmpty()) {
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
        $this->workingRelays = [];
        $this->deadlines = [];
        $this->sessionHeads = new SignalHoldIndex();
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

    /**
     * Restore the outcome wake on entropy refusal when the callback kept the same binding.
     *
     * @param EventLoop $loop Master loop that owns the outcome wake
     * @return ReadyWork Coalesced outcome work for this binding
     */
    private function createOutcomeWork(EventLoop $loop): ReadyWork
    {
        $ready = $loop->createReadyWork(function () use ($loop): void {
            $handle = $this->ready;
            try {
                $this->advance();
            } catch (RandomException $failure) {
                if ($handle === $this->ready) {
                    // The loop closes the throwing handle and cancels its pending turn.
                    $this->ready = $this->createOutcomeWork($loop);
                }
                throw $failure;
            }
        });
        if (!$this->batches->isEmpty()) {
            $ready->markReady();
        }
        return $ready;
    }
}
