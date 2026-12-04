<?php

declare(strict_types=1);

namespace Hilos\Socket\Server;

use Hilos\Core\Daemon\SignalHoldIndex;
use Hilos\Socket\Client\WorkerAgentDeliveries;
use Hilos\Socket\Client\WorkerClient;

/** Unwritten IPC lines in original order for one local address, across channel changes. */
final class WorkerAgentAdmissions
{
    use WorkerAgentRefusals;

    /** @var array<int, WorkerAgentDeliveries> Exact IPC owner of each unwritten line */
    private array $channels = [];

    private readonly SignalHoldIndex $order;

    public function __construct()
    {
        $this->order = new SignalHoldIndex();
    }

    /**
     * @param int $id Original delivery identity
     * @param WorkerAgentDeliveries $channel IPC cohort holding the line
     */
    public function add(int $id, WorkerAgentDeliveries $channel): void
    {
        $this->channels[$id] = $channel;
        $this->order->add($id);
    }

    /**
     * @param int $id Released line
     * @return bool Whether the address has no more unwritten lines on any channel
     */
    public function remove(int $id): bool
    {
        unset($this->channels[$id]);
        $this->order->remove($id);
        $this->releaseRefusal($id);
        return $this->channels === [];
    }

    /**
     * @param int $id Original delivery identity
     * @return ?WorkerAgentDeliveries Exact channel until its first byte, cancellation or loss walk
     */
    public function channel(int $id): ?WorkerAgentDeliveries
    {
        return $this->channels[$id] ?? null;
    }

    /**
     * @param int $id Candidate admission
     * @param ?WorkerClient $writer Live writer whose buffered prefix already preserves order
     * @return bool Whether another IPC owner must release an older line for this address
     */
    public function precedes(int $id, ?WorkerClient $writer = null): bool
    {
        $first = $this->order->successor(null);
        return $first !== null && $first < $id && $writer?->ownsAgentDeliveries($this->channels[$first]) !== true;
    }
}
