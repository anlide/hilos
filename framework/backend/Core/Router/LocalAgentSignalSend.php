<?php

declare(strict_types=1);

namespace Hilos\Core\Router;

use Closure;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\Destination\AgentAddressedDestination;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusal;
use Hilos\Socket\Worker\DTO\DaemonAgentSignalOutcomeDTO;
use Hilos\Utils\Logger;
use WeakReference;

/** One local send. The master retains either the originating worker link or its own failure callback. */
final class LocalAgentSignalSend
{
    /** @var ?WeakReference<WorkerClient> The send must not keep a departed process connection alive. */
    private readonly ?WeakReference $origin;

    /** Address being located before the router has returned the first destination. */
    public ?AgentAddressedDestination $placing = null;

    /** The original handle keeps the IPC and the single publication decision across all offers. */
    private ?self $original = null;

    /** Owner identities are local to the original send. Its FIFO starts at zero. */
    private int $sequence = 0;
    private int $owner = 0;

    /** Only the ordinary cursor can accumulate refusals before another candidate accepts. */
    private bool $routing = false;
    private ?int $fallbackOwner = null;
    private ?DaemonAgentSignalOutcomeDTO $fallback = null;

    /** This offer can take the outcome only from the predecessor that issued it. */
    private int $id = 0;
    private int $predecessor = 0;
    private ?string $address = null;
    private bool $deferredRefusal = false;

    /** Whether this particular hold or transport accepted its physical delivery. */
    public private(set) bool $admitted = false;

    /** A guard and the unwritten delivery it withdraws can observe the same terminal fact. */
    public private(set) bool $finished = false {
        get => $this->original?->finished ?? $this->finished;
    }

    /**
     * @param int $sendId Sequence assigned by the sending process
     * @param bool $reportDone Whether this send's origin asked for successful completion
     * @param ?WorkerClient $origin Exact ingress connection on the master
     * @param ?Closure(): void $masterFailure Local continuation for an unsuccessful direct master send
     */
    public function __construct(
        public readonly int $sendId,
        public readonly bool $reportDone = false,
        ?WorkerClient $origin = null,
        private readonly ?Closure $masterFailure = null,
    ) {
        $this->origin = $origin === null ? null : WeakReference::create($origin);
    }

    /** @return bool Whether the master owns this send's terminal outcome */
    public function isMasterSend(): bool
    {
        return ($this->original ?? $this)->masterFailure !== null;
    }

    /** Settle an early failure only if no hold, worker or peer took the original direct send. */
    public function failMasterAdmission(): void
    {
        if ($this->masterFailure !== null && $this->ownsOutcome()) {
            $this->finishMaster(DeliveryOutcome::NotDelivered);
        }
    }

    /** @return bool Whether a worker IPC submitted this send to the master */
    public function hasOrigin(): bool
    {
        return ($this->original ?? $this)->origin !== null;
    }

    /** @param WorkerClient $worker Registered IPC expected to have submitted this send */
    public function cameFrom(WorkerClient $worker): bool
    {
        return ($this->original ?? $this)->origin?->get() === $worker;
    }

    /**
     * @param ?string $address Logical agent of the proposed successor, absent for the ordinary cursor
     * @return self Independent offer sharing only the original send's correlation and verdict
     */
    public function offer(?string $address): self
    {
        $original = $this->original ?? $this;
        $next = new self($this->sendId, $this->reportDone);
        $next->original = $original;
        $next->id = ++$original->sequence;
        $next->predecessor = $this->id;
        $next->address = $address;
        return $next;
    }

    /** @return bool Whether this exact handle still owes the original send an answer */
    public function ownsOutcome(): bool
    {
        $original = $this->original ?? $this;
        return !$original->finished && $original->owner === $this->id;
    }

    /** @param bool $routing Whether the successor is the cursor that can still try another candidate */
    public function admit(bool $routing = false): void
    {
        if ($this->deferredRefusal || $this->admitted) {
            return;
        }
        $this->admitted = true;
        $original = $this->original ?? $this;
        if (!$original->finished && $original->owner === $this->predecessor) {
            $original->owner = $this->id;
            $original->routing = $routing;
            $original->fallback = null;
            $original->fallbackOwner = null;
        }
    }

    /** The peer will report its pre-admission refusal on a later turn. Reserve its route order. */
    public function deferRefusal(): void
    {
        if ($this->admitted) {
            return;
        }
        $this->deferredRefusal = true;
        $original = $this->original ?? $this;
        if ($original->owner === $this->predecessor && !$original->finished) {
            $original->fallbackOwner ??= $this->id;
        }
    }

    /** At exhaustion the first pre-admission refusal becomes final unless an attempt took the send. */
    public function endRoute(): void
    {
        if (!$this->ownsOutcome()) {
            return;
        }
        $original = $this->original ?? $this;
        $original->routing = false;
        if ($original->fallback !== null) {
            $original->publish($original->fallback);
        }
    }

    /**
     * @param string $agentId Sending agent
     * @param string $name Signal name
     * @param ?string $addressee Address selected by the router
     * @param DeliveryOutcome $outcome Terminal outcome of this send
     * @param ?DeliveryRefusal $refusal Details of a refusal
     * @throws InvalidFormatException When the outcome is inconsistent
     */
    public function finish(string $agentId, string $name, ?string $addressee, DeliveryOutcome $outcome, ?DeliveryRefusal $refusal = null): void
    {
        $original = $this->original ?? $this;
        // A refusal before acceptance belongs to the offering owner. After acceptance
        // only the exact successor may publish, including when two attempts name the same agent.
        $owner = $this->admitted ? $this->id : $this->predecessor;
        if ($original->finished || $original->owner !== $owner) {
            return;
        }
        if ($original->fallbackOwner !== null && $original->fallbackOwner !== $this->id) {
            return;
        }
        if ($original->masterFailure !== null) {
            $original->finishMaster($outcome);
            return;
        }
        $frame = new DaemonAgentSignalOutcomeDTO($agentId, $name, $this->address ?? $addressee, $this->sendId, $outcome, $refusal);
        if ($original->routing) {
            $original->fallbackOwner ??= $this->id;
            $original->fallback ??= $frame;
            return;
        }
        $original->publish($frame);
    }

    /** @param DeliveryOutcome $outcome Terminal outcome of a single-address master send, consumed locally without a worker reply */
    private function finishMaster(DeliveryOutcome $outcome): void
    {
        $this->finished = true;
        if ($outcome !== DeliveryOutcome::Done) {
            ($this->masterFailure)();
        }
    }

    /** @param DaemonAgentSignalOutcomeDTO $frame Verdict of the current owner, with its original correlation */
    private function publish(DaemonAgentSignalOutcomeDTO $frame): void
    {
        $this->finished = true;
        $this->fallback = null;
        if ($frame->outcome === DeliveryOutcome::Done && !$this->reportDone) {
            return;
        }
        $agentId = $frame->agentId;
        $worker = $this->origin?->get();
        if ($worker !== null && !$worker->isDeparting()) {
            $worker->sendInTurn($frame->toJson(), $agentId);
            return;
        }
        Logger::warning("Worker send [sendId={$this->sendId}] [agentId={$agentId}] " . $frame->describe());
    }
}
