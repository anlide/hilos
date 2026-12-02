<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

/** Scalar lifetime of a hold. An address observation can retain this after the envelope settles. */
final class SignalHoldPresence
{
    public ?int $settledAt = null;

    /** Cancellation generation of the original correlation or connection. */
    public ?SignalHoldCancellation $caller = null;

    /** Navigation generation within that connection. */
    public ?SignalHoldCancellation $page = null;

    /** @param ?DirectSignalDecision $direct Original predecessor decision of a conditional startup hold */
    public function __construct(public readonly ?DirectSignalDecision $direct = null)
    {
    }

    /**
     * @param int $observation Direct send observing the original address prefix
     * @return ?bool Whether the hold was live then, pending only for an unresolved earlier direct
     */
    public function liveAt(int $observation): ?bool
    {
        if (($this->settledAt !== null && $this->settledAt <= $observation)
            || $this->caller?->canceledAt($observation)
            || $this->page?->canceledAt($observation)) {
            return false;
        }
        return $this->direct === null ? true : $this->direct->held;
    }
}
