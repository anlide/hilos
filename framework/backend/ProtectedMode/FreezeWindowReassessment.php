<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Closure;

/** An original tab's guard, shared by its worker and peer visits. */
final readonly class FreezeWindowReassessment
{
    /**
     * @param Closure(): FreezeReassessmentDecision $decide Current verdict for the exact tab
     * @param Closure(Closure(): void, int): void $wait Parks a transport visit on the applied window
     */
    public function __construct(private Closure $decide, private Closure $wait)
    {
    }

    /**
     * @param Closure(): void $resume Reenters the original recipient's ordinary RT turn
     * @param int $bytes Encoded reassessment retained by this visit
     * @return bool Whether the visit may take its transport position now
     */
    public function allows(Closure $resume, int $bytes): bool
    {
        $decision = ($this->decide)();
        if ($decision === FreezeReassessmentDecision::Wait) {
            ($this->wait)($resume, $bytes);
        }
        return $decision === FreezeReassessmentDecision::Release;
    }
}
