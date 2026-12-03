<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

/** One generation of a correlation, connection, or page in the master's cancellation indexes. */
class SignalHoldCancellation
{
    private ?int $endedAt = null;

    /** @param ?self $connection Enclosing connection generation for a page */
    public function __construct(public readonly ?self $connection = null)
    {
    }

    /** @param int $observation First direct-send observation after this generation closed */
    public function close(int $observation): void
    {
        $this->endedAt = $observation;
    }

    /** @return bool Whether this caller or its enclosing connection was canceled */
    public function isClosed(): bool
    {
        return $this->endedAt !== null || $this->connection?->endedAt !== null;
    }

    /**
     * @param int $observation Original direct send
     * @return bool Whether this caller had canceled by that observation
     */
    public function canceledAt(int $observation): bool
    {
        return $this->endedAt !== null && $this->endedAt <= $observation;
    }
}
