<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Closure;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Runtime\Snapshot\RtWorkBudget;

/** One dispatch allowance for freeze publications, worker photographs and window reduction. */
final class FreezeDispatchBudget
{
    public const int STEPS = 32;
    public const int BYTES = 32 * 1024;

    private const int RESERVED_STEPS = 8;
    private const int RESERVED_BYTES = 8 * 1024;

    /** @var ?Closure(): bool Pending publications on this master */
    public ?Closure $peerDemand = null;
    /** @var ?Closure(): bool Pending IPC input and retirement on this master */
    public ?Closure $workerDemand = null;
    /** @var ?Closure(): bool Pending window reduction on this master */
    public ?Closure $reductionDemand = null;
    /** @var ?Closure(): bool Pending preparation of the master's watchdog diagnostics */
    public ?Closure $watchdogDemand = null;

    private ?EventLoop $loop = null;
    private ?int $dispatch = null;
    private ?RtWorkBudget $peer = null;
    private ?RtWorkBudget $worker = null;
    private ?RtWorkBudget $reduction = null;
    private ?RtWorkBudget $watchdog = null;

    /**
     * @param EventLoop $loop Master's current event loop
     * @return RtWorkBudget Portion for peer publications, including unused shared capacity
     * @throws InvalidArgumentException Never: dispatch reservations fit the fixed allowance
     */
    public function peer(EventLoop $loop): RtWorkBudget
    {
        $this->open($loop);

        return $this->peer;
    }

    /**
     * @param EventLoop $loop Master's current event loop
     * @return RtWorkBudget Portion shared by all worker photographs on this master
     * @throws InvalidArgumentException Never: dispatch reservations fit the fixed allowance
     */
    public function worker(EventLoop $loop): RtWorkBudget
    {
        $this->open($loop);

        return $this->worker;
    }

    /**
     * @param EventLoop $loop Master's current event loop
     * @return RtWorkBudget Portion for the coordinator, including unused shared capacity
     * @throws InvalidArgumentException Never: dispatch reservations fit the fixed allowance
     */
    public function reduction(EventLoop $loop): RtWorkBudget
    {
        $this->open($loop);

        return $this->reduction;
    }

    /**
     * @param EventLoop $loop Master's current event loop
     * @return RtWorkBudget Portion for watchdog judgment and publication
     * @throws InvalidArgumentException Never: dispatch reservations fit the fixed allowance
     */
    public function watchdog(EventLoop $loop): RtWorkBudget
    {
        $this->open($loop);

        return $this->watchdog;
    }

    /**
     * @param EventLoop $loop Master's current event loop
     * @throws InvalidArgumentException Never: dispatch reservations fit the fixed allowance
     */
    private function open(EventLoop $loop): void
    {
        $dispatch = $loop->dispatchNumber();
        if ($this->loop === $loop && $this->dispatch === $dispatch) {
            return;
        }

        $this->loop = $loop;
        $this->dispatch = $dispatch;
        $peers = $this->peerDemand?->__invoke() === true;
        $workers = $this->workerDemand?->__invoke() === true;
        $reduction = $this->reductionDemand?->__invoke() === true;
        $watchdog = $this->watchdogDemand?->__invoke() === true;
        $reserveForWorker = $peers && $workers;
        $reserveForReduction = ($peers || $workers) && $reduction;
        $reserveForWatchdog = $watchdog && ($peers || $workers || $reduction);
        $reserved = (int)$reserveForWorker + (int)$reserveForReduction + (int)$reserveForWatchdog;
        $shared = new RtWorkBudget(self::STEPS - $reserved * self::RESERVED_STEPS, self::BYTES - $reserved * self::RESERVED_BYTES);
        $this->peer = $peers ? $shared : new RtWorkBudget(0, 0, $shared);
        $this->worker = $workers && !$peers
            ? $shared
            : new RtWorkBudget($reserveForWorker ? self::RESERVED_STEPS : 0, $reserveForWorker ? self::RESERVED_BYTES : 0, $shared);
        $this->reduction = new RtWorkBudget(
            $reserveForReduction ? self::RESERVED_STEPS : 0,
            $reserveForReduction ? self::RESERVED_BYTES : 0,
            $shared,
        );
        $this->watchdog = new RtWorkBudget(
            $reserveForWatchdog ? self::RESERVED_STEPS : 0,
            $reserveForWatchdog ? self::RESERVED_BYTES : 0,
            $shared,
        );
    }
}
