<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Event;
use EventBase;
use Hilos\Core\Exception\ProcessException;
use Throwable;

/**
 * Process-local wait for the container watchdog. Callbacks only remember signals;
 * the watchdog applies them outside libevent and observes its child through Process.
 */
final class WatchdogWait
{
    /** Local test request for an in-place daemon restart. */
    public const int TEST_RESTART_SIGNAL = SIGWINCH;

    /** @var list<int> Signals watched even while there is no eligible child */
    private const array SIGNALS = [SIGCHLD, SIGTERM, SIGINT, SIGHUP, SIGUSR1, SIGUSR2];

    /** @var ?EventBase Watchdog's event base, absent after close */
    private ?EventBase $base = null;

    /** @var list<Event> Persistent signal watches, including any partial installation */
    private array $signalEvents = [];

    private ?Event $testRestartEvent = null;

    /** @var ?Event One-shot bound for the current wait */
    private ?Event $timer = null;

    /** @var array<int, true> Signals delivered since the last consumption */
    private array $pendingSignals = [];

    private ?Event $heartbeatEvent = null;

    private bool $heartbeatReady = false;

    /**
     * Installs the persistent receivers before any child is started. The original mask
     * is restored even when installation fails, so a child never inherits our block.
     *
     * @throws ProcessException If the mask or a signal watch cannot be installed or restored
     */
    public function __construct()
    {
        if (!pcntl_sigprocmask(SIG_BLOCK, self::SIGNALS, $originalMask)) {
            throw new ProcessException('Cannot block signals while installing the watchdog wait.');
        }

        try {
            $this->base = new EventBase();
            foreach (self::SIGNALS as $signal) {
                $event = Event::signal($this->base, $signal, function (int $receivedSignal): void {
                    $this->pendingSignals[$receivedSignal] = true;
                });
                if ($event === false) {
                    throw new ProcessException("Cannot create watchdog signal event for signal $signal.");
                }
                $this->signalEvents[] = $event;
                if (!$event->add()) {
                    throw new ProcessException("Cannot install watchdog signal event for signal $signal.");
                }
            }
            $this->timer = new Event($this->base, -1, Event::TIMEOUT, static function (): void {
            });
        } catch (Throwable $failure) {
            $this->close();
            throw $failure;
        } finally {
            if (!pcntl_sigprocmask(SIG_SETMASK, $originalMask)) {
                $this->close();
                throw new ProcessException('Cannot restore the signal mask after installing the watchdog wait.');
            }
        }
    }

    /**
     * Dispatches already delivered events without waiting, then clears their marks.
     *
     * @return list<int> Signals to apply in ordinary watchdog code
     * @throws ProcessException If the wait is closed or pending events cannot be dispatched
     */
    public function consumeSignals(): array
    {
        $this->dispatchPending();
        $signals = array_keys($this->pendingSignals);
        $this->pendingSignals = [];
        return $signals;
    }

    /**
     * Opens admission once the replacement's process and watchdog state are ready.
     * Drain libevent's signal pipe while SIGWINCH is still ignored by the kernel.
     * A repeat from the previous child can be queued there even after its watch was removed.
     *
     * @throws ProcessException If pending events cannot be dispatched or the watch cannot be installed
     */
    public function admitTestRestart(): void
    {
        $this->dispatchPending();
        $event = Event::signal($this->base, self::TEST_RESTART_SIGNAL, function (int $signal): void {
            $this->pendingSignals[$signal] = true;
        });
        if ($event === false) {
            throw new ProcessException('Cannot create watchdog test restart signal event.');
        }
        $this->testRestartEvent = $event;
        if (!$event->add()) {
            throw new ProcessException('Cannot install watchdog test restart signal event.');
        }
    }

    /** Removes the current child's watch, restoring SIGWINCH's default ignore disposition. */
    public function suspendTestRestart(): void
    {
        $this->testRestartEvent?->del();
        $this->testRestartEvent?->free();
        $this->testRestartEvent = null;
        unset($this->pendingSignals[self::TEST_RESTART_SIGNAL]);
    }

    /**
     * Replaces the one-shot READ before the owner reads or closes the pipe.
     * A delivered readiness mark survives consumeSignals() until explicit removal.
     *
     * @param resource|null $pipe Current child's heartbeat reader, absent to detach and clear readiness
     * @throws ProcessException When the read watch cannot be installed
     */
    public function watchHeartbeat(mixed $pipe): void
    {
        $this->clearHeartbeatWatch();
        if ($pipe === null) {
            return;
        }
        if ($this->base === null || !is_resource($pipe)) {
            throw new ProcessException('Cannot watch a heartbeat without an open reader and event base.');
        }
        $this->heartbeatEvent = new Event($this->base, $pipe, Event::READ, function (): void {
            $this->heartbeatReady = true;
        });
        if (!$this->heartbeatEvent->add()) {
            throw new ProcessException('Cannot install the watchdog heartbeat read event.');
        }
    }

    /**
     * Returns immediately for a delivered signal or an already due deadline.
     * Signals stay marked until consumeSignals(), including those delivered here.
     *
     * @param float $timeoutSeconds Maximum wait in seconds, zero when work is already due
     * @throws ProcessException If the timer cannot be armed or the event loop fails
     */
    public function wait(float $timeoutSeconds): void
    {
        $this->dispatchPending();
        if ($this->pendingSignals !== [] || $this->heartbeatReady || $timeoutSeconds <= 0) {
            return;
        }

        try {
            if ($this->timer === null || !$this->timer->add($timeoutSeconds)) {
                throw new ProcessException('Cannot arm the watchdog wait timer.');
            }
            if (!$this->base->loop(EventBase::LOOP_ONCE)) {
                throw new ProcessException('Cannot wait for watchdog events.');
            }
        } finally {
            $this->timer?->del();
        }
    }

    /** Releases the timer, signal watches and base, including partial installation. */
    public function close(): void
    {
        $this->clearHeartbeatWatch();
        $this->suspendTestRestart();
        $this->timer?->del();
        $this->timer?->free();
        $this->timer = null;
        foreach ($this->signalEvents as $event) {
            $event->del();
            $event->free();
        }
        $this->signalEvents = [];
        $this->base?->free();
        $this->base = null;
    }

    /** Releases watches if their owner leaves without an explicit close. */
    public function __destruct()
    {
        $this->close();
    }

    /** Releases only the read event and its readiness mark, without registering a new watch. */
    private function clearHeartbeatWatch(): void
    {
        $this->heartbeatEvent?->del();
        $this->heartbeatEvent?->free();
        $this->heartbeatEvent = null;
        $this->heartbeatReady = false;
    }

    /** @throws ProcessException If the wait is closed or pending events cannot be dispatched */
    private function dispatchPending(): void
    {
        if ($this->base === null || !$this->base->loop(EventBase::LOOP_NONBLOCK)) {
            throw new ProcessException('Cannot dispatch pending watchdog events.');
        }
    }
}
