<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Generator;
use Random\RandomException;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Environment\Exception\EnvException;
use Hilos\HilosException;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Runtime\Exception\Actions\RtActionsCollectionNameNullException;
use Hilos\Runtime\Exception\TruthSource\RtTruthSourceWriteNotAllowedException;
use Hilos\Runtime\Snapshot\RtWorkBudget;

/** The clustered freeze owner's process-local scheduling port. */
interface ProtectedModeSyncScheduler
{
    /** @param EventLoop $loop Existing master loop, shared with peer transport */
    public function attachSlaveSyncEventLoop(EventLoop $loop): void;

    /** Releases native and queued handles before the peer base closes. */
    public function detachSlaveSyncEventLoop(): void;

    /** Stops catch-up while the live loop continues to pay for accepted diagnostic work. */
    public function prepareSlaveSyncShutdown(): void;

    /** @return ?Generator<int, ?int> Already accepted diagnostic work from the retired owner */
    public function retireSlaveSync(): ?Generator;

    /** @return bool Whether a bound coordinator still owes diagnostic work */
    public function hasSlaveSyncDiagnosticWork(): bool;

    /** Records an actual source, role or installed-link change without applying effects. */
    public function noteSlaveSyncChanged(): void;

    /**
     * @param bool $includeQueued Whether a continuation in the native FIFO counts toward budget demand
     * @return bool Whether the guarded peer phase is ready to run
     */
    public function hasSlaveSyncReadyWork(bool $includeQueued = false): bool;

    /**
     * @param ?float $monotonicNow Process time in seconds, current clock by default
     * @param ?RtWorkBudget $budget Shared freeze allowance from the guarded peer phase
     * @throws EventLoopException When the original request deadline cannot be armed
     * @throws EnvException When leadership or timeout configuration is invalid
     * @throws PeerTransportException When a snapshot or acknowledgement is invalid
     * @throws RtActionsCollectionNameNullException When the collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the freeze row
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws HilosException When an accepted window's runtime update cannot be prepared
     * @throws InvalidArgumentException When an accepted window's runtime sync cannot be named
     */
    public function dispatchSlaveSyncReady(?float $monotonicNow = null, ?RtWorkBudget $budget = null): void;
}
