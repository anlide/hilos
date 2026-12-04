<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;

/** Coverage kept by a live admission, independently of its owning effect or held payload. */
final readonly class PlacementRefusalCoverage
{
    /**
     * @param int $through Last hold in the accepted cohort
     * @param Closure(): bool $current Ordinary placement proof
     * @param ?Closure(): bool $signalCurrent Separate proof for an IPC recovery verdict
     */
    public function __construct(private int $through, private Closure $current, private ?Closure $signalCurrent)
    {
    }

    /**
     * @param int $id Live hold being checked
     * @param bool $agentSignal Whether this hold uses an available IPC proof
     * @return bool Whether this verdict currently covers the hold
     */
    public function covers(int $id, bool $agentSignal): bool
    {
        return $id <= $this->through && ($agentSignal ? ($this->signalCurrent ?? $this->current) : $this->current)();
    }
}
