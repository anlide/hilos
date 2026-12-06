<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use WeakReference;

/** One caller's finite local cancellation debt, containing no completed payload reference. */
final class CommandSignalCancellation
{
    public bool $holdsComplete = false;

    /** Number of physical ends whose admission check is still outstanding. */
    public int $pendingEnds = 0;

    /**
     * @param int $id Owner-local cancellation identity
     * @param string $parkingKey Exact index key of the caller that stopped waiting
     * @param ?WeakReference<SignalDispatchState> $owner Existing guarded phase waiting for the cutoff
     */
    public function __construct(public readonly int $id, public readonly string $parkingKey,
        private readonly ?WeakReference $owner = null)
    {
    }

    /**
     * @param string $correlationId Caller correlation for ordinary waits
     * @param ?string $attemptId Exact parking identity for an agent command
     * @return string Key in the shared cancellation indexes
     */
    public static function key(string $correlationId, ?string $attemptId): string
    {
        return $attemptId === null ? 'caller:' . $correlationId : 'attempt:' . $attemptId;
    }

    /** Releases one finite physical end after the FIFO has checked the canceled range. */
    public function passEnd(): void
    {
        if (--$this->pendingEnds === 0 && $this->holdsComplete) {
            $owner = $this->owner?->get();
            if (($owner?->commandCancellations[$this->id] ?? null) === $this) {
                $owner->wake();
            }
        }
    }
}
