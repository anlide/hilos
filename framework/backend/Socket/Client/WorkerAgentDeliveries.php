<?php

declare(strict_types=1);

namespace Hilos\Socket\Client;

use Generator;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Exception\LogicException;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Throwable;

/** Outstanding agent signals on one worker connection. Its writer alone observes which frames can still be recovered. */
final class WorkerAgentDeliveries
{
    /** @var array<int, DaemonAgentMessageDTO> Original envelopes in admission order, including waits behind RT */
    private array $unwritten = [];

    /** @var array<int, string> Packed at dispatch admission and consumed at the RT turn */
    private array $lines = [];

    /** @var array<string, array<int, true>> Unwritten identities in admission order for each address */
    private array $byAgent = [];

    /** @var array<string, int> Last admission whose instance was intentionally stopped or whose replacement failed */
    private array $refusedThrough = [];

    /** @var array<int, int> Delivery ID to first byte offset, in byte-buffer order */
    private array $offsets = [];

    /** @var array<int, WorkerAgentDelivery> Started signals awaiting a report from this connection */
    private array $started = [];

    /** The loss walk now owns the cohort; its former writer cannot accept another byte. */
    public bool $detached = false;

    /** @param WorkerServer $server Master owning the address index across IPC connections */
    public function __construct(private readonly WorkerServer $server)
    {
    }

    /**
     * @param DaemonAgentMessageDTO $message Addressed signal with its original delivery pair
     * @return int Identifier to carry through the RT turn
     * @throws LogicException When the frame cannot be admitted under its delivery ID
     * @throws WorkerDeliveryPackingException When packing failed before any IPC state changed
     */
    public function admit(DaemonAgentMessageDTO $message): int
    {
        $id = $message->deliveryId;
        if ($id === null || $message->signal->signalType->getType() !== SignalTypeConstants::AGENT_SIGNAL
            || $message->uploadReceiptId !== null) {
            throw new LogicException('A tracked worker delivery requires an addressed agent signal with its delivery pair.');
        }
        if (isset($this->unwritten[$id]) || isset($this->started[$id])) {
            throw new LogicException("Worker delivery {$id} is already outstanding.");
        }
        try {
            $line = $message->toJson();
        } catch (Throwable $failure) {
            throw new WorkerDeliveryPackingException($id, $failure);
        }
        if ($line === DaemonAgentMessageDTO::JSON_ENCODING_FAILURE) {
            throw new WorkerDeliveryPackingException($id);
        }
        $this->lines[$id] = $line;
        $this->unwritten[$id] = $message;
        $this->server->trackUnwrittenAgentLine($message, $this);
        $this->byAgent[$message->agentId][$id] = true;
        return $id;
    }

    /**
     * @param int $id Original delivery identity
     * @return ?DaemonAgentMessageDTO Envelope still owned by this writer before its first byte
     */
    public function unwritten(int $id): ?DaemonAgentMessageDTO
    {
        return $this->unwritten[$id] ?? null;
    }

    /**
     * @param int $id Admitted delivery whose RT turn has come
     * @param int $offset Position immediately after the already buffered prefix
     * @return ?string Prepared line without its delimiter, absent after cancellation
     */
    public function lineAt(int $id, int $offset): ?string
    {
        $line = $this->lines[$id] ?? null;
        if ($line === null) {
            return null;
        }
        unset($this->lines[$id]);
        $this->offsets[$id] = $offset;
        return $line;
    }

    /** @param int $id Slot discarded on the departing writer; the close walk still owns the envelope */
    public function withdrawOffset(int $id): void
    {
        unset($this->offsets[$id]);
    }

    /** @param int $end Exclusive end of a prefix actually written to the transport */
    public function startBefore(int $end): void
    {
        while (($id = key($this->offsets)) !== null && $this->offsets[$id] < $end) {
            $message = $this->unwritten[$id];
            $this->started[$id] = new WorkerAgentDelivery(
                $id, $message->signal->signalName->getName(), $message->agentId, $message->senderAgentId, $message->peerReply,
            );
            $this->removeUnwritten($message);
            $this->server->agentLineStarted($message);
        }
    }

    /**
     * @param int $id Delivery named in this connection's report
     * @return ?WorkerAgentDelivery Started delivery, consumed exactly once
     */
    public function takeReported(int $id): ?WorkerAgentDelivery
    {
        $delivery = $this->started[$id] ?? null;
        unset($this->started[$id]);
        return $delivery;
    }

    /** @param string $agentId Addressee whose current admissions may no longer be replayed */
    public function refuseRecovery(string $agentId): void
    {
        $last = array_key_last($this->byAgent[$agentId] ?? []);
        if ($last !== null) {
            $this->refusedThrough[$agentId] = $last;
        }
    }

    /**
     * @param DaemonAgentMessageDTO $message One unwritten admission from this connection
     * @return bool Whether its original instance still allows recovery
     */
    public function allowsRecovery(DaemonAgentMessageDTO $message): bool
    {
        return $message->deliveryId > ($this->refusedThrough[$message->agentId] ?? 0);
    }

    /** @param DaemonAgentMessageDTO $message Admission consumed by its first byte or detached walk */
    public function removeUnwritten(DaemonAgentMessageDTO $message): void
    {
        $id = $message->deliveryId;
        unset($this->unwritten[$id], $this->lines[$id], $this->offsets[$id], $this->byAgent[$message->agentId][$id]);
        if ($this->byAgent[$message->agentId] === []) {
            unset($this->byAgent[$message->agentId], $this->refusedThrough[$message->agentId]);
        }
    }

    /** @return Generator<int, array{WorkerAgentDelivery|DaemonAgentMessageDTO, bool}> Lost entry and its remaining recovery permission */
    public function takeLost(): Generator
    {
        while (($id = key($this->started)) !== null) {
            yield [$this->takeReported($id), false];
        }
        while (($id = key($this->unwritten)) !== null) {
            $message = $this->unwritten[$id];
            $allowed = $this->allowsRecovery($message);
            $this->removeUnwritten($message);
            yield [$message, $allowed];
        }
    }
}
