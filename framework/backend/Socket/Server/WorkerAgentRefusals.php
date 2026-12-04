<?php

declare(strict_types=1);

namespace Hilos\Socket\Server;

use Closure;
use Generator;

/** Placement refusals cover finite prefixes of this address's original delivery IDs. */
trait WorkerAgentRefusals
{
    private int $refusedThrough = 0;

    private int $verdictThrough = 0;

    /** @var array<int, Closure(): bool> First applicable request for each occupied Fenwick interval, keyed by its inclusive end */
    private array $verdicts = [];

    /**
     * @param int $cutoff Last admission present at the stop or verdict
     * @param ?Closure(): bool $current Placement verdict validity, absent for a terminal lifecycle fact
     */
    public function refuseThrough(int $cutoff, ?Closure $current): void
    {
        if ($current === null) {
            $this->refusedThrough = $cutoff;
            $this->verdicts = [];
            $this->verdictThrough = 0;
            return;
        }
        // Split the prefix into aligned intervals. Clearing the lowest set bit walks to the preceding interval.
        // This takes at most one probe per bit, even when a refusal arrives between every two admissions.
        $this->verdictThrough = $cutoff;
        for ($end = $cutoff; $end > $this->refusedThrough; $end = $before) {
            $before = $end & ($end - 1);
            $first = $this->order->successor(max($before, $this->refusedThrough));
            if ($first !== null && $first <= $end && ($this->verdicts[$end] ?? null)?->__invoke() !== true) {
                $this->verdicts[$end] = $current;
            }
        }
    }

    /**
     * @param int $id Original worker delivery identity
     * @return bool Whether a lifecycle fact or a still-current request covers this admission
     */
    public function refuses(int $id): bool
    {
        if ($id <= $this->refusedThrough) {
            return true;
        }
        foreach ($this->coveringVerdicts($id) as $guard) {
            if ($guard()) {
                return true;
            }
        }
        return false;
    }

    /** @param int $id Admission just removed from the live order */
    private function releaseRefusal(int $id): void
    {
        foreach ($this->coveringVerdicts($id) as $end => $guard) {
            $before = $end & ($end - 1);
            $first = $this->order->successor(max($before, $this->refusedThrough));
            if ($first === null || $first > $end) {
                unset($this->verdicts[$end]);
            }
        }
    }

    /**
     * @param int $id Original admission being tested or released
     * @return Generator<int, Closure> Occupied intervals containing exactly this position, from the smallest to the largest
     */
    private function coveringVerdicts(int $id): Generator
    {
        for ($end = $id; $end > 0 && $end <= $this->verdictThrough; $end += $width) {
            if (isset($this->verdicts[$end])) {
                yield $end => $this->verdicts[$end];
            }
            $width = $end & -$end;
            if ($width > $this->verdictThrough - $end) {
                return;
            }
        }
    }
}
