<?php

declare(strict_types=1);

namespace Hilos\Socket\Worker\DTO;

use Closure;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Constants\AgentConstants;
use Hilos\Constants\WorkerConstants;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Daemon\AgentSignalHoldSlot;
use Hilos\Core\Daemon\MaintenanceSubscribeHold;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\LocalAgentSignalSend;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\HilosException;
use Hilos\Socket\Client\WorkerAgentDeliveries;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\Worker\WorkerDTO;

/**
 * DaemonAgentMessageDTO - DTO for agent message signal from daemon to worker.
 *
 * Used when daemon sends agent_message signal to worker.
 * This is for messages from daemon to worker agent.
 */
class DaemonAgentMessageDTO extends WorkerDTO
{
    public const string SIGNAL = 'signal';
    public const string UPLOAD_RECEIPT_ID = 'uploadReceiptId';
    public const string DEADLINE_AT_MS = 'deadlineAtMs';

    // Message type (daemon -> worker; distinct from WorkerAgentMessageDTO for worker -> daemon)
    public const string MESSAGE_TYPE = WorkerConstants::MESSAGE_DAEMON_AGENT_MESSAGE;

    /** Position in the master's unwritten address order, omitted from the wire. */
    public readonly ?int $addressPosition;

    /**
     * Creates daemon agent message DTO.
     *
     * @param string $agentId Agent ID
     * @param SignalDTO $signal Signal payload
     * @param ?string $uploadReceiptId Raw-byte receipt completed only after binary processing or final drop
     * @param ?Closure(): bool $writePermitted Master-local admission, consumed by the IPC writer and omitted from the wire
     * @param ?int $deliveryId Master-assigned identifier for a delivery that needs a worker report
     * @param ?int $deadlineAtMs Original delivery deadline in Unix epoch milliseconds
     * @param ?string $senderAgentId Originating agent on this node, kept by the master and omitted from the wire
     * @param ?AgentSignalHoldSlot $holdSlot Master-local place carried through unwritten IPC attempts
     * @param ?PeerRequestReply $peerReply Session-bound answer retained only on the master
     * @param ?LocalAgentSignalSend $localSend Original IPC number, subscription and return link retained only on the master
     * @param ?int $addressPosition Local admission order, also for a signal without a worker report
     * @param ?WorkerAgentDeliveries $boundChannel Exact IPC lifetime of an unconfirmed admission
     * @param ?Closure(): void $writeRevoked Settles a verification-window subscribe refused before its first IPC byte
     * @param ?MaintenanceSubscribeHold $maintenanceSubscribe Addressed cancellation before the physical IPC queue
     * @param ?Closure(AgentDaemonInterface, WorkerClient): void $onWriteStarted Observation of the first accepted IPC byte
     * @throws InvalidFormatException When the delivery identifier and deadline are incomplete or nonpositive
     */
    public function __construct(
        public readonly string $agentId,
        public readonly SignalDTO $signal,
        public readonly ?string $uploadReceiptId = null,
        public readonly ?Closure $writePermitted = null,
        public readonly ?int $deliveryId = null,
        public readonly ?int $deadlineAtMs = null,
        public readonly ?string $senderAgentId = null,
        public readonly ?AgentSignalHoldSlot $holdSlot = null,
        public readonly ?PeerRequestReply $peerReply = null,
        public readonly ?LocalAgentSignalSend $localSend = null,
        ?int $addressPosition = null,
        public readonly ?WorkerAgentDeliveries $boundChannel = null,
        public readonly ?Closure $writeRevoked = null,
        public readonly ?MaintenanceSubscribeHold $maintenanceSubscribe = null,
        public readonly ?Closure $onWriteStarted = null,
    ) {
        $this->addressPosition = $addressPosition ?? $deliveryId;
        if ($deliveryId === null && $deadlineAtMs === null) {
            return;
        }
        if ($deliveryId === null || $deliveryId <= 0 || $deadlineAtMs === null || $deadlineAtMs <= 0) {
            throw new InvalidFormatException('Agent signal delivery requires a positive deliveryId and deadlineAtMs');
        }
    }

    /**
     * Confirmed agent signals request a worker delivery report; unconfirmed ones have no deliveryId.
     *
     * @return DeliveryClass Request delivery for a confirmed agent signal
     */
    public static function delivery(): DeliveryClass
    {
        return DeliveryClass::Request;
    }

    /**
     * Get message type.
     *
     * @return string Message type
     */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    /**
     * Converts DTO to array for transport.
     *
     * @return array<string, mixed> DTO data as array
     */
    public function toArray(): array
    {
        $data = [
            self::TYPE => $this->getType(),
            AgentConstants::FIELD_AGENT_ID => $this->agentId,
            self::SIGNAL => $this->signal->toArray(),
        ];
        if ($this->uploadReceiptId !== null) {
            $data[self::UPLOAD_RECEIPT_ID] = $this->uploadReceiptId;
        }
        if ($this->deliveryId !== null) {
            $data[WorkerConstants::FIELD_DELIVERY_ID] = $this->deliveryId;
            $data[self::DEADLINE_AT_MS] = $this->deadlineAtMs;
        }

        return $data;
    }

    /**
     * Creates DTO from array.
     *
     * The signal is required and read as an array of its own, so a message that
     * arrives without one is refused under that name instead of reaching
     * {@see SignalDTO::fromArray()} as an empty payload and being refused there
     * under the name of a field nested inside it. A signal handed over in
     * process, without a serialization round trip, arrives as the object and is
     * taken as it is.
     *
     * @param array<string, mixed> $data Agent envelope with optional upload receipt and delivery metadata
     * @return static DTO instance
     * @throws InvalidArgumentException When the signal names an empty signal
     * @throws InvalidFormatException When an envelope field is malformed or the delivery pair is incomplete
     * @throws HilosException When the inner signal payload refuses to be restored
     */
    public static function fromArray(array $data): static
    {
        $signalData = $data[self::SIGNAL] ?? null;
        $signal = $signalData instanceof SignalDTO
            ? $signalData
            : SignalDTO::fromArray(self::requireArray($data, self::SIGNAL));
        $hasDelivery = array_key_exists(WorkerConstants::FIELD_DELIVERY_ID, $data) || array_key_exists(self::DEADLINE_AT_MS, $data);

        return new static(
            agentId: self::requireString($data, AgentConstants::FIELD_AGENT_ID),
            signal: $signal,
            uploadReceiptId: self::optionalString($data, self::UPLOAD_RECEIPT_ID),
            deliveryId: $hasDelivery ? self::requireInt($data, WorkerConstants::FIELD_DELIVERY_ID) : null,
            deadlineAtMs: $hasDelivery ? self::requireInt($data, self::DEADLINE_AT_MS) : null,
        );
    }

    /**
     * Keeps browser action numeric types intact until the worker validates the payload.
     *
     * @return bool True when this message carries a browser action
     */
    protected function shouldPreserveJsonZeroFraction(): bool
    {
        return $this->signal->data instanceof WebSocketActionSignalDTO;
    }
}
