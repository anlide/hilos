<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

use Closure;
use Generator;
use Hilos\Cluster\Peer\DTO\PeerAgentRestartDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Core\Daemon\SignalHoldIndex;

/** Dependent orders of one leave generation, with admission cutoffs for each FIFO entry. */
final class RtClaimRefusalWork
{
    /** @var array<int, array{PeerStopAgentDTO|PeerAgentRestartDTO, PeerRequestReply, ?Closure(): bool}> Orders and both return paths */
    public array $orders = [];
    public readonly SignalHoldIndex $orderIndex;
    public private(set) int $lastOrder = 0;
    public ?RtClaimRefusalVersion $applied = null;

    /**
     * @param int $term Authority recorded at admission
     * @param int $announcedLeaves Leave generation that owns these orders
     * @param RtClaimRefusalVersion $version Latest accepted version of the generation
     */
    public function __construct(
        public readonly int $term,
        public readonly int $announcedLeaves,
        public RtClaimRefusalVersion $version,
    ) {
        $this->orderIndex = new SignalHoldIndex();
    }

    /**
     * @param PeerStopAgentDTO|PeerAgentRestartDTO $order Dependent order in receipt order
     * @param PeerRequestReply $reply Outcome before and at handoff
     * @param ?Closure(): bool $route Original restart return route, or null for a local caller
     * @return int Original position of this order
     */
    public function hold(PeerStopAgentDTO|PeerAgentRestartDTO $order, PeerRequestReply $reply, ?Closure $route): int
    {
        $index = ++$this->lastOrder;
        $this->orderIndex->add($index);
        $this->orders[$index] = [$order, $reply, $route];
        return $index;
    }

    /** @param int $index Settled order's position */
    public function remove(int $index): void
    {
        unset($this->orders[$index]);
        $this->orderIndex->remove($index);
    }

    /** @return Generator<int, void> Effect-free admission, then one retained order and its reply released per step */
    public function release(): Generator
    {
        yield;
        while (($index = $this->orderIndex->successor(null)) !== null) {
            $this->remove($index);
            yield;
        }
    }

    /** @param RtClaimRefusalVersion $version New version in the same term and generation */
    public function replace(RtClaimRefusalVersion $version): void
    {
        $this->version = $version;
        $this->applied = null;
    }
}
