<?php

declare(strict_types=1);

namespace Hilos\Socket\Client;

use Generator;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Daemon\SignalHoldIndex;
use Hilos\Core\Exception\LogicException;
use Hilos\HilosException;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Utils\Logger;
use SplQueue;
use Throwable;

/** Outstanding agent signals on one worker connection. Its writer alone observes which frames can still be recovered. */
final class WorkerAgentDeliveries
{
    private const int WORKING_VISITS_PER_PORTION = 16;

    /** @var array<int, DaemonAgentMessageDTO> Original envelopes in admission order, including waits behind RT */
    private array $unwritten = [];

    /** @var array<int, DaemonAgentMessageDTO> Unconfirmed positions bound here, including waits before writer admission */
    public array $boundSignals = [];

    /** @var array<int, string> Packed at dispatch admission and consumed at the RT turn */
    private array $lines = [];

    /** @var array<string, array<int, true>> Unwritten identities in admission order for each address */
    private array $byAgent = [];

    /** @var array<string, int> Last admission whose instance was intentionally stopped or whose replacement failed */
    private array $refusedThrough = [];

    /** @var array<int, int> Address position to first byte offset, in byte-buffer order */
    private array $offsets = [];

    /** @var array<int, WorkerAgentDelivery> Started signals awaiting a report from this connection */
    private array $started = [];

    /** The physical first-byte order of the peer deliveries that still await this worker's report. */
    private ?SignalHoldIndex $startedPeer = null;
    private int $peerStarts = 0;

    /** @var ?SplQueue<array{int, Generator<int, int>}> Declaration times and finite live cursors on this IPC */
    private ?SplQueue $workingNotices = null;

    /** The loss walk now owns the cohort; its former writer cannot accept another byte. */
    public bool $detached = false;

    /** @param WorkerServer $server Master owning the address index across IPC connections */
    public function __construct(private readonly WorkerServer $server)
    {
    }

    /**
     * @param DaemonAgentMessageDTO $message Addressed signal with its local position and optional report identity
     * @return int Identifier to carry through the RT turn
     * @throws LogicException When the frame cannot be admitted at this position on this IPC
     * @throws WorkerDeliveryPackingException When packing failed before any IPC state changed
     */
    public function admit(DaemonAgentMessageDTO $message): int
    {
        $id = $message->addressPosition;
        if ($id === null || ($message->deliveryId === null && $message->boundChannel !== $this)
            || $message->signal->signalType->getType() !== SignalTypeConstants::AGENT_SIGNAL
            || $message->uploadReceiptId !== null) {
            throw new LogicException('Worker delivery requires an ordered agent signal with a report identity or its original IPC.');
        }
        if (isset($this->unwritten[$id]) || ($message->deliveryId !== null && isset($this->started[$message->deliveryId]))) {
            throw new LogicException("Worker delivery {$id} is already outstanding.");
        }
        try {
            $line = $message->toJson();
        } catch (Throwable $failure) {
            throw new WorkerDeliveryPackingException($message->deliveryId ?? $id, $failure);
        }
        if ($line === DaemonAgentMessageDTO::JSON_ENCODING_FAILURE) {
            throw new WorkerDeliveryPackingException($message->deliveryId ?? $id);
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

    /**
     * All crossed lines lose recovery before a release callback runs. The first failing
     * callback reaches the connection's guard after the remaining releases have run.
     *
     * @param int $end Exclusive end of a prefix actually written to the transport
     * @throws HilosException When the worker server cannot finish a started line
     */
    public function startBefore(int $end): void
    {
        $crossed = [];
        while (($id = key($this->offsets)) !== null && $this->offsets[$id] < $end) {
            $message = $this->unwritten[$id];
            if ($message->deliveryId !== null) {
                $this->started[$message->deliveryId] = new WorkerAgentDelivery(
                    $message->deliveryId, $message->signal->signalName->getName(), $message->agentId, $message->senderAgentId,
                    $message->peerReply, $message->localSend,
                );
                if ($message->peerReply !== null) {
                    ($this->startedPeer ??= new SignalHoldIndex())->add($message->deliveryId, ++$this->peerStarts);
                }
            }
            $this->removeUnwritten($message);
            $crossed[] = $message;
        }
        $failure = null;
        foreach ($crossed as $message) {
            try {
                $this->server->agentLineStarted($message);
            } catch (Throwable $releaseFailure) {
                $failure ??= $releaseFailure;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * The IPC first-byte tail cuts out later writes whose delivery IDs may already have been assigned.
     *
     * @param int $until End of this fresh declaration in UTC epoch milliseconds
     */
    public function queueWorking(int $until): void
    {
        if ($this->startedPeer !== null && !$this->startedPeer->isEmpty()) {
            ($this->workingNotices ??= new SplQueue())->enqueue([$until, $this->startedPeer->candidates(tail: $this->peerStarts)]);
        }
    }

    /** @return bool Whether a declaration still has a cursor to advance on this IPC */
    public function hasWorkingNotices(): bool
    {
        return $this->workingNotices !== null && !$this->workingNotices->isEmpty();
    }

    /**
     * Offers a bounded portion of working notices, with each failed offer logged separately.
     *
     * @param WorkerClient $client Writer claiming this delivery cohort
     */
    public function sendWorkingPortion(WorkerClient $client): void
    {
        for ($visit = 0; $visit < self::WORKING_VISITS_PER_PORTION && $this->hasWorkingNotices(); ++$visit) {
            if ($this->detached || !$client->ownsAgentDeliveries($this) || $client->isDeparting()) {
                return;
            }
            [$until, $candidates] = $this->workingNotices->bottom();
            $id = $candidates->current();
            $candidates->next();
            if (!$candidates->valid()) {
                $this->workingNotices->dequeue();
            }
            if ($id !== null) {
                try {
                    ($this->started[$id] ?? null)?->peerReply?->working($until);
                } catch (Throwable $failure) {
                    Logger::warning("Working notice for worker delivery {$id} failed: {$failure->getMessage()}");
                }
            }
        }
    }

    /** Drops the outgoing notices before the detached delivery loss walk. */
    public function cancelWorkingNotices(): void
    {
        $this->workingNotices = null;
    }

    /**
     * @param int $id Delivery named in this connection's report
     * @return ?WorkerAgentDelivery Started delivery, consumed exactly once
     */
    public function takeReported(int $id): ?WorkerAgentDelivery
    {
        $delivery = $this->started[$id] ?? null;
        unset($this->started[$id]);
        if ($delivery?->peerReply !== null) {
            $this->startedPeer->remove($id);
        }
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
        return $message->addressPosition > ($this->refusedThrough[$message->agentId] ?? 0);
    }

    /** @param DaemonAgentMessageDTO $message Admission consumed by its first byte or detached walk */
    public function removeUnwritten(DaemonAgentMessageDTO $message): void
    {
        $id = $message->addressPosition;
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
            unset($this->boundSignals[$id]);
            $this->removeUnwritten($message);
            yield [$message, $allowed && $message->deliveryId !== null];
        }
        while (($id = key($this->boundSignals)) !== null) {
            $message = $this->boundSignals[$id];
            unset($this->boundSignals[$id]);
            yield [$message, false];
        }
    }
}
