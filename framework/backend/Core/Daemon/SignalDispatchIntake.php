<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\LocalClientSignalBatch;
use Hilos\Core\Router\SignalRouter;
use WeakReference;

/**
 * Exact router incarnation and consumed position, without another signal queue.
 * Retained master intake keeps replaced routers until their captured tail is consumed.
 */
final class SignalDispatchIntake
{
    /** Physical position of the envelope last admitted through this incarnation. */
    public int $consumed = 0;

    public ?int $retiredTail = null;

    /** First physical position accepted under this assignment for caller cancellation. */
    public readonly int $assignedFrom;

    /**
     * @param int $id Owner-local incarnation identity
     * @param SignalRouter $router Exact existing FIFO owner
     */
    public function __construct(public readonly int $id, public readonly SignalRouter $router)
    {
        $this->assignedFrom = $router->firstUnassignedPosition();
    }

    /** Captures only already queued input; later enqueues on a detached router cannot extend it. */
    public function retire(): void
    {
        $this->retiredTail ??= $this->getWatermark();
    }

    /** @return int Last input currently owed by this incarnation, without consuming it */
    public function getWatermark(): int
    {
        return $this->retiredTail ?? $this->router->dispatchTail;
    }

    /** @return array{SignalDispatchOriginIndex, WeakReference<SignalRouter>, int} Last accepted physical position and its live obligations */
    public function physicalBoundary(): array
    {
        return [$this->router->dispatchOrigins(), WeakReference::create($this->router), $this->getWatermark()];
    }

    /** @return bool Whether this incarnation still owes dispatchable input */
    public function hasQueuedSignals(): bool
    {
        return $this->router->dispatchHead <= $this->getWatermark();
    }

    /**
     * @param ?SignalDispatch $dispatch Guarded cursor accepting the head, absent for synchronous reads
     * @return SignalDTO|LocalClientSignalBatch|null Next original FIFO obligation, absent at its finite end
     */
    public function consumeSignal(?SignalDispatch $dispatch = null): SignalDTO|LocalClientSignalBatch|null
    {
        if (!$this->hasQueuedSignals()) {
            return null;
        }
        $this->consumed = $this->router->dispatchHead;
        return $this->router->consumeDispatchEntry($dispatch);
    }
}
