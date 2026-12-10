<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Closure;
use Generator;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Runtime\RtPreparedDraft;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Socket\Worker\WorkerCircleWork;
use stdClass;
use WeakReference;

/** Keeps a diagnostic publisher on its own share, including after an ordinary RT capacity wake. */
final class ProtectedModeDiagnosticWrite
{
    private ?object $wait = null;

    /**
     * @param Generator<int, int|RtPreparedDraft> $cursor Preparation, with the exact draft yielded on backpressure
     * @param ?WorkerCircleWork $rtWork Shared capacity wake owner, when attached
     * @param Closure(): void $ready Marks the originating owner ready
     */
    public function __construct(
        private readonly Generator $cursor,
        private readonly ?WorkerCircleWork $rtWork,
        private readonly Closure $ready,
    ) {
    }

    /**
     * @param ?RtWorkBudget $budget Current allowance of the originating owner
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     */
    public function advance(?RtWorkBudget $budget): void
    {
        if ($this->wait !== null) {
            if ($this->cursor->current()->isCurrent()) {
                return;
            }
            $this->cancelWait();
        }
        while ($this->cursor->valid()) {
            $step = $this->cursor->current();
            if ($step instanceof RtPreparedDraft) {
                // Skipping this marker only resumes preparation or offers the next paid write.
                $this->cursor->next();
                continue;
            }
            if ($budget?->takeExact($step) === null) {
                return;
            }
            $this->cursor->next();
            if ($this->cursor->current() instanceof RtPreparedDraft) {
                $this->park();
                return;
            }
        }
    }

    /** @return bool Whether the original item action completed */
    public function isComplete(): bool
    {
        return !$this->cursor->valid();
    }

    /** @return bool Whether the RT FIFO owes this draft a capacity event */
    public function isWaiting(): bool
    {
        return $this->wait !== null;
    }

    /** Drops the exact old wait even if a wake is already queued. */
    public function cancelWait(): void
    {
        if ($this->wait !== null) {
            $this->rtWork?->cancelRtCapacityWait($this->wait);
            $this->wait = null;
        }
    }

    private function park(): void
    {
        if ($this->rtWork?->transportLoop() === null) {
            return;
        }
        $this->wait = $wait = new stdClass();
        $owner = WeakReference::create($this);
        $this->rtWork->waitForRtCapacity($wait, static function () use ($owner, $wait): void {
            $write = $owner->get();
            if ($write !== null && $write->wait === $wait) {
                $write->wait = null;
                ($write->ready)();
            }
        });
    }
}
