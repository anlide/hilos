<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Hilos\Core\Router\SignalRouter;
use WeakReference;

/** Live work inherited from physical FIFO positions. Its indexes retain scalar memberships and weak work references. */
final class SignalDispatchOrigins
{
    /** @var array<int, array{SignalDispatchOriginIndex, int, int}> Index, earliest position and membership id */
    private array $inputs = [];

    /** @var WeakReference<SignalDispatch|AgentSignalHold|SignalRouter> Cursor, hold, or FIFO of an unadmitted child */
    private WeakReference $work;

    /**
     * @param SignalDispatch|AgentSignalHold|SignalRouter $work Current physical obligation
     * @param ?int $queuedPosition Exact position while the child is queued
     */
    public function __construct(SignalDispatch|AgentSignalHold|SignalRouter $work, private readonly ?int $queuedPosition = null)
    {
        $this->work = WeakReference::create($work);
    }

    /** @param SignalDispatch|AgentSignalHold $parent Work handing this obligation to its successor */
    public function inherit(SignalDispatch|AgentSignalHold $parent): void
    {
        foreach ($parent->origins?->inputs ?? [] as [$index, $position]) {
            $this->record($index, $position);
        }
        if ($parent instanceof SignalDispatch && $parent->successorIndex !== null) {
            $this->record($parent->successorIndex, 1);
        }
    }

    /** @param SignalDispatch $dispatch Cursor accepting the exact queued child before its FIFO advances */
    public function admit(SignalDispatch $dispatch): void
    {
        $this->work = WeakReference::create($dispatch);
        $dispatch->origins = $this;
    }

    /** @param SignalDispatchPrefix $prefix Observer of at least one of the contributing positions */
    public function capture(SignalDispatchPrefix $prefix): void
    {
        $work = $this->work->get();
        if ($work instanceof SignalDispatch) {
            $prefix->captureActive($work, false);
        } elseif ($work instanceof AgentSignalHold) {
            $prefix->captureHold($work);
        } elseif ($work instanceof SignalRouter) {
            $prefix->addChildren($work, $this->queuedPosition, $this->queuedPosition);
        }
    }

    /**
     * @param SignalDispatchOriginIndex $index Live obligations of the original input
     * @param int $position Earliest contributing position in that input
     */
    public function record(SignalDispatchOriginIndex $index, int $position): void
    {
        $key = spl_object_id($index);
        $previous = $this->inputs[$key] ?? null;
        if ($previous === null || $position < $previous[1]) {
            $id = $index->record($this, $position, $previous[2] ?? null);
            $this->inputs[$key] = [$index, $position, $id];
        }
    }

    /** Enrolls a terminal cursor in boundaries whose discovery has not reached it yet. */
    public function observeTransition(): void
    {
        foreach ($this->inputs as [$index, $position]) {
            $index->observeTransition($this, $position);
        }
    }

    /** Each membership ends with the original physical work. */
    public function __destruct()
    {
        foreach ($this->inputs as [$index, , $id]) {
            $index->remove($id);
        }
    }
}
