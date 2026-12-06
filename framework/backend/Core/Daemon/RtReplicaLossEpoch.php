<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

/** @internal One origin's open freshness episode, sealed once by its exact peer departure. */
final class RtReplicaLossEpoch
{
    public ?float $at = null;
    private int $revision = PHP_INT_MAX;

    /**
     * @param float $at Local moment when the exact session ended
     * @param int $revision Process staleness revision of this loss
     */
    public function seal(float $at, int $revision): void
    {
        $this->at = $at;
        $this->revision = $revision;
    }

    /**
     * @param int $throughLoss Last loss visible at the reading's original cut
     * @return ?float Original loss, absent before this episode ended
     */
    public function since(int $throughLoss): ?float
    {
        return $this->revision <= $throughLoss ? $this->at : null;
    }
}
