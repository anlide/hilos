<?php

declare(strict_types=1);

namespace Hilos\Core\Router;

use Closure;
use Generator;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Daemon\BrowserDeliveryTarget;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Hilos;
use Hilos\Socket\WebSocket\Delivery\DeliveryFrame;
use Hilos\Socket\Worker\WorkerCircleWork;
use Throwable;

/** One local FIFO obligation; its transport candidates are private to the accepting master. */
final class LocalClientSignalBatch
{
    public readonly SignalDTO $signal;

    private bool $started = false;

    private bool $complete = false;

    /** @var ?Closure(): bool Decision checked before each physical step */
    public private(set) ?Closure $isCurrent = null;

    /** @var ?Closure(BrowserDeliveryTarget, DeliveryFrame): Generator<int, void> Paired delivery for one target */
    public private(set) ?Closure $deliverTarget = null;

    /** @var ?Closure(): void Completion of the original cohort */
    public private(set) ?Closure $onComplete = null;

    /** @var ?Generator<int, void> Physical steps retained if the batch's authority is withdrawn */
    public ?Generator $targetDelivery = null;

    public private(set) ?WorkerCircleWork $freezeWork = null;

    public private(set) int $freezePayloadBytes = 0;

    public ?BrowserDeliveryTarget $freezeTarget = null;

    public ?DeliveryFrame $freezeFrame = null;

    /** @var ?Generator<int, int, mixed, ?DeliveryFrame> Paid frame preparation spanning the usual encoding portion */
    public private(set) ?Generator $freezeFrameWork = null;

    public bool $freezeFramePrepared = false;

    /**
     * @param SignalName $name Shared browser signal name
     * @param SignalDataInterface $data Shared application payload
     * @param Generator<int, ?int> $targets Finite scalar transport slots, never socket objects
     * @param Closure(int): ?BrowserDeliveryTarget $resolve Weak transport owner and original admission rule
     * @param ?Generator<int, void> $preparation Original rule's private preparation, completed before any target visit
     * @throws InvalidArgumentException When the shared name is empty
     */
    public function __construct(
        SignalName $name,
        private readonly SignalDataInterface $data,
        private Generator $targets,
        private readonly Closure $resolve,
        private ?Generator $preparation = null,
    ) {
        $this->signal = new SignalDTO(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::WS_USER),
            $name, new WebSocketSignalData($data), Hilos::$ac?->captureSignalMeta() ?? []);
    }

    /**
     * @param WorkerCircleWork $work Shared freeze allowance for the original cohort
     * @param int $payloadBytes Useful bytes inspected when packing its shared frame
     * @param ?Closure(): bool $isCurrent Authority of an announcement from an installed window
     * @param ?Generator<int, int, mixed, ?DeliveryFrame> $frameWork Original cursor for text spanning an encoding portion
     */
    public function useFreezeWork(WorkerCircleWork $work, int $payloadBytes, ?Closure $isCurrent, ?Generator $frameWork): void
    {
        $this->freezeWork = $work;
        $this->freezePayloadBytes = $payloadBytes;
        $this->isCurrent = $isCurrent;
        $this->freezeFrameWork = $frameWork;
    }

    /** @return ?Generator<int, int> Original rule preparation to advance by its actual byte cost */
    public function takeFreezePreparation(): ?Generator
    {
        $preparation = $this->preparation;
        $this->preparation = null;

        return $preparation;
    }

    /**
     * Keeps a target's paired effects in the same FIFO entry and retains progress on cancellation.
     *
     * @param Closure(): bool $isCurrent Decision checked before each physical step
     * @param Closure(BrowserDeliveryTarget, DeliveryFrame): Generator<int, void> $deliverTarget Effect-free initial yield, then physical visits
     * @param ?Closure(): void $onComplete Called once the original cohort is exhausted
     */
    public function guardTargetDelivery(Closure $isCurrent, Closure $deliverTarget, ?Closure $onComplete): void
    {
        $this->isCurrent = $isCurrent;
        $this->deliverTarget = $deliverTarget;
        $this->onComplete = $onComplete;
    }

    /** @return bool Whether the finite cohort has been consumed, without advancing its cursor */
    public function isComplete(): bool
    {
        return $this->complete;
    }

    /**
     * @return ?BrowserDeliveryTarget One original admitted target, absent for a preparation step or empty/filtered slot
     * @throws Throwable When original preparation, candidate source or admission callback fails
     */
    public function consumeTarget(): ?BrowserDeliveryTarget
    {
        if ($this->complete) {
            return null;
        }
        if ($this->preparation !== null) {
            if ($this->preparation->valid()) {
                $this->preparation->next();
            } else {
                $this->preparation = null;
            }
            return null;
        }
        if ($this->started) {
            $this->targets->next();
        } else {
            $this->started = true;
        }
        if (!$this->targets->valid()) {
            $this->complete = true;
            return null;
        }
        $slot = $this->targets->current();
        return $slot === null ? null : ($this->resolve)($slot);
    }

    /**
     * Synchronous consuming compatibility only. The master consumes the batch itself instead,
     * retaining its finite FIFO slot until every physical visit and send has settled.
     *
     * @return ?SignalDTO Next original addressed notification, absent at the finite end
     * @throws InvalidArgumentException When the shared signal name is empty
     * @throws Throwable When original preparation, candidate source or admission callback fails
     */
    public function consumeSignal(): ?SignalDTO
    {
        while (!$this->complete) {
            $client = $this->consumeTarget()?->getClient();
            if ($client !== null) {
                return new SignalDTO($this->signal->signalSource, $this->signal->signalType, $this->signal->signalName,
                    new WebSocketSignalData($this->data, targetAcceptKey: $client->acceptKey), $this->signal->meta);
            }
        }
        return null;
    }
}
