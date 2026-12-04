<?php

declare(strict_types=1);

namespace Hilos\Socket\Server;

use Hilos\Cluster\Placement\PlacementId;
use Hilos\Core\Daemon\DirectSignalDecision;
use Hilos\Core\Daemon\SignalHoldIndex;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;

/** Unwritten IPC obligations for one address, ordered across loss walks and later local sends. */
final class WorkerAgentRecovery
{
    use WorkerAgentRefusals;

    /** @var array<int, DaemonAgentMessageDTO> Original envelopes indexed by the master's delivery identity */
    private array $messages = [];

    private readonly SignalHoldIndex $order;

    /** @var array<int, DirectSignalDecision> Positions reserved until their original predecessor observation finishes */
    public array $directDecisions = [];

    /** Last worker-confirmed local admission, retained through detachment to date the remote view. */
    public ?PlacementId $admittedOrder = null;

    /** Distinguishes retries of the same unwritten ID on the same connection. */
    public int $writeSlot = 0;

    /** Head whose RT or socket slot observed a terminal refusal. */
    public ?int $rejectedWrite = null;

    /** Live IPC whose declaration keeps the head unwritten. */
    public ?WorkerClient $busyWorker = null;

    /** Last common wake seen by this exact placement wait, absent until its FIFO enrolls. */
    public ?int $placementWakeSeen = null;

    /** Latest fact addressed to this waiting FIFO, pending its guarded placement decision. */
    public ?int $addressedPlacementFact = null;

    public bool $scheduled = false;

    public ?EventLoopTimer $timer = null;

    public function __construct()
    {
        $this->order = new SignalHoldIndex();
    }

    /** @param DaemonAgentMessageDTO $message Original envelope transferred from a worker or blocked by a predecessor */
    public function add(DaemonAgentMessageDTO $message): void
    {
        $this->messages[$message->deliveryId] = $message;
        $this->order->add($message->deliveryId);
    }

    /** @return ?DaemonAgentMessageDTO Oldest pending admission for this address */
    public function head(): ?DaemonAgentMessageDTO
    {
        $id = $this->order->successor(null);
        return $id === null ? null : $this->messages[$id];
    }

    /**
     * @param int $id Original delivery identity, including positions behind the head
     * @return ?DaemonAgentMessageDTO Exact unwritten obligation still in this FIFO
     */
    public function get(int $id): ?DaemonAgentMessageDTO
    {
        return $this->messages[$id] ?? null;
    }

    /** @param int $id Admission whose ownership has ended here */
    public function remove(int $id): void
    {
        unset($this->messages[$id], $this->directDecisions[$id]);
        $this->order->remove($id);
        $this->releaseRefusal($id);
        if ($this->messages === []) {
            $this->placementWakeSeen = null;
            $this->addressedPlacementFact = null;
        }
    }
}
