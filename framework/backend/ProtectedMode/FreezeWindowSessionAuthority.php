<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Closure;

/** Authority shared by the browser cursor and reassessments still owned by transport queues. */
final class FreezeWindowSessionAuthority
{
    /** @var ?Closure(): FreezeReassessmentDecision Accepted basis, including a newer target awaiting application */
    public ?Closure $accepted = null;

    /** @var ?Closure(): bool Exact initial decision, only while the browser cursor owns a frame */
    public ?Closure $original = null;

    /** @var ?Closure(): bool Independent basis earned at this node's 101 */
    public ?Closure $local = null;

    /**
     * @param Closure(): bool $isCurrent Installed generation is still live
     * @param Closure(): bool $hasAccess Installed row lets the session through
     * @param Closure(Closure(): void, int): void $wait Parks a transport visit until the window changes
     */
    public function __construct(private readonly Closure $isCurrent, private readonly Closure $hasAccess, public readonly Closure $wait)
    {
    }

    /**
     * @param bool $reassessment Whether the check follows the personal frame
     * @return FreezeReassessmentDecision Disposition for a still-unreleased effect
     */
    public function decide(bool $reassessment): FreezeReassessmentDecision
    {
        if (!$this->isWindowCurrent()) {
            return FreezeReassessmentDecision::Revoke;
        }
        if ($this->local?->__invoke() === true || (!$reassessment && $this->original?->__invoke() === true)) {
            return ($this->hasAccess)() ? FreezeReassessmentDecision::Release : FreezeReassessmentDecision::Revoke;
        }
        if (!$reassessment) {
            return FreezeReassessmentDecision::Revoke;
        }
        $accepted = $this->accepted?->__invoke() ?? FreezeReassessmentDecision::Revoke;
        if ($accepted === FreezeReassessmentDecision::Revoke) {
            $this->accepted = null;
        } elseif ($accepted === FreezeReassessmentDecision::Release && !($this->hasAccess)()) {
            return FreezeReassessmentDecision::Revoke;
        }
        return $accepted;
    }

    /** @return bool Whether the original window can still carry a reassessment */
    public function isWindowCurrent(): bool
    {
        return ($this->isCurrent)();
    }
}
