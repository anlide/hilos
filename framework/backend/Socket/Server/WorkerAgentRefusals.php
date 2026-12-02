<?php

declare(strict_types=1);

namespace Hilos\Socket\Server;

use Closure;

/** Refusals cover only admissions present at the decision. Placement owns the validity of its latest verdict. */
trait WorkerAgentRefusals
{
    private int $refusedThrough = 0;

    private int $verdictThrough = 0;

    /** @var ?Closure(): bool Exact basis supplied by the placing authority */
    private ?Closure $verdictCurrent = null;

    /**
     * @param int $cutoff Last admission present at the stop or verdict
     * @param ?Closure(): bool $current Placement verdict validity, absent for a terminal lifecycle fact
     */
    public function refuseThrough(int $cutoff, ?Closure $current): void
    {
        if ($current === null) {
            $this->refusedThrough = $cutoff;
        }
        $this->verdictThrough = $cutoff;
        $this->verdictCurrent = $current;
    }

    /**
     * @param int $id Original worker delivery identity
     * @return bool Whether a lifecycle fact or a still-current placement decision ends this admission
     */
    public function refuses(int $id): bool
    {
        return $id <= $this->refusedThrough || ($id <= $this->verdictThrough && $this->verdictCurrent?->__invoke() === true);
    }
}
