<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Hilos\Core\Router\DTO\SignalDTO;

/** Local ownership of one peer Maintenance subscribe before its physical worker write. */
final class MaintenanceSubscribeHold
{
    /** @var ?Closure(): void Removes the serialized line from its worker RT turn */
    private ?Closure $withdrawWorkerTurn = null;

    /** @var ?Closure(): void Removes the cursor's admission or revocation watch */
    private ?Closure $withdrawWindowWatch = null;

    /** @var ?Closure(SignalDispatch): void Worker dispatch while the original request is still charged here */
    private ?Closure $dispatch = null;

    /**
     * @param ?SignalDTO $signal Original request still waiting to reach its worker
     * @param Closure(): void $releasePayload Releases the original ingress charge
     * @param ?Closure(bool): void $releaseRegistration Releases the exact coordinate, with true if its payload became obsolete
     */
    public function __construct(
        private ?SignalDTO $signal,
        private readonly Closure $releasePayload,
        private ?Closure $releaseRegistration,
    ) {
    }

    /** @return ?SignalDTO Original payload, with its previous charge released */
    public function takeSignal(): ?SignalDTO
    {
        $signal = $this->signal;
        if ($signal !== null) {
            $this->signal = null;
            ($this->releasePayload)();
        }

        return $signal;
    }

    /** @return bool Whether the original registration still owns pre-IPC delivery */
    public function isActive(): bool
    {
        return $this->releaseRegistration !== null;
    }

    /** @param Closure(SignalDispatch): void $dispatch Worker handoff at the original dispatcher position */
    public function defer(Closure $dispatch): void
    {
        $this->dispatch = $dispatch;
    }

    /** @param SignalDispatch $delivery Addressed continuation reaching its original dispatcher position */
    public function dispatch(SignalDispatch $delivery): void
    {
        $dispatch = $this->dispatch;
        $this->dispatch = null;
        $dispatch?->__invoke($delivery);
    }

    /** @param Closure(): void $withdraw Removes the registration from its exact admission window */
    public function watchWindow(Closure $withdraw): void
    {
        $this->withdrawWindowWatch = $withdraw;
    }

    /** @param Closure(): void $withdraw Releases the serialized bytes still waiting behind worker RT */
    public function watchWorkerTurn(Closure $withdraw): void
    {
        $this->withdrawWorkerTurn = $withdraw;
    }

    /** Retire an unchanged address once the worker's byte queue owns its line. */
    public function finish(): void
    {
        $this->release(false);
    }

    /** Release the current stage without giving a replaced address the old result. */
    public function cancel(): void
    {
        $turn = $this->withdrawWorkerTurn;
        $this->release(true);
        $turn?->__invoke();
    }

    /** @param bool $withdrawn Whether the source payload has become obsolete before handoff */
    private function release(bool $withdrawn): void
    {
        $this->takeSignal();
        $this->dispatch = null;
        $registration = $this->releaseRegistration;
        $window = $this->withdrawWindowWatch;
        $this->releaseRegistration = $this->withdrawWindowWatch = $this->withdrawWorkerTurn = null;
        $registration?->__invoke($withdrawn);
        $window?->__invoke();
    }
}
