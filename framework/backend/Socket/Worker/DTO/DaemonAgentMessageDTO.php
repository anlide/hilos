<?php

declare(strict_types=1);

namespace Hilos\Socket\Worker\DTO;

use Closure;
use Hilos\Constants\AgentConstants;
use Hilos\Constants\WorkerConstants;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\HilosException;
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

    // Message type (daemon -> worker; distinct from WorkerAgentMessageDTO for worker -> daemon)
    public const string MESSAGE_TYPE = WorkerConstants::MESSAGE_DAEMON_AGENT_MESSAGE;

    /**
     * Creates daemon agent message DTO.
     *
     * @param string $agentId Agent ID
     * @param SignalDTO $signal Signal payload
     * @param ?string $uploadReceiptId Raw-byte receipt completed only after binary processing or final drop
     * @param ?Closure(): bool $writePermitted Master-local admission, consumed by the IPC writer and omitted from the wire
     */
    public function __construct(
        public readonly string $agentId,
        public readonly SignalDTO $signal,
        public readonly ?string $uploadReceiptId = null,
        public readonly ?Closure $writePermitted = null,
    ) {
    }

    /**
     * An unconfirmed signal uses unguaranteed delivery (not in the code yet — HIL-2364).
     *
     * @return DeliveryClass Confirmed signal sent to an agent on the worker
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
     * @param array<string, mixed> $data Source data (agentId, signal, optional uploadReceiptId)
     * @return static DTO instance
     * @throws InvalidArgumentException When the signal names an empty signal
     * @throws InvalidFormatException When required fields or the optional receipt have invalid types
     * @throws HilosException When the inner signal payload refuses to be restored
     */
    public static function fromArray(array $data): static
    {
        $signalData = $data[self::SIGNAL] ?? null;
        $signal = $signalData instanceof SignalDTO
            ? $signalData
            : SignalDTO::fromArray(self::requireArray($data, self::SIGNAL));

        return new static(
            agentId: self::requireString($data, AgentConstants::FIELD_AGENT_ID),
            signal: $signal,
            uploadReceiptId: self::optionalString($data, self::UPLOAD_RECEIPT_ID),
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
