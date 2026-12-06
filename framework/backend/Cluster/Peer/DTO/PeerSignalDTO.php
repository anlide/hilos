<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerOrderGroup;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalDelivery;
use Hilos\Files\Upload\DTO\UploadMemoryReservationData;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Throwable;

/**
 * Forward frame carrying one signal to an agent hosted on another node.
 *
 * The sending node resolves the final target ({@see $agentType} + {@see $agentIndex}) and
 * puts it in the frame alongside the serialized application {@see SignalDTO}; the receiving
 * node checks {@see $targetNodeId} matches its own id, then delivers the resolved target
 * directly. A held frame can make one addressed placement recovery relay after the new
 * host is confirmed. The receiver of that relay can only deliver locally.
 * The inner {@see SignalDTO} is reused verbatim through its own
 * {@see SignalDTO::toArray()} / {@see SignalDTO::fromArray()}, so the application signal
 * contract is unchanged by this transport.
 *
 * {@see $originNodeId} is carried for logging and tracing only; delivery keys off the target.
 */
final class PeerSignalDTO extends PeerDTO
{
    /** @var string Wire message type for the signal-forward frame */
    public const string MESSAGE_TYPE = 'peer_signal';

    /** @var string Payload key: id of the node that resolved and sent the signal */
    public const string FIELD_ORIGIN_NODE_ID = 'originNodeId';

    /** @var string Payload key: id of the node the signal is addressed to */
    public const string FIELD_TARGET_NODE_ID = 'targetNodeId';

    /** @var string Payload key: resolved target agent type */
    public const string FIELD_AGENT_TYPE = 'agentType';

    /** @var string Payload key: resolved target agent index, or null for a singleton agent */
    public const string FIELD_AGENT_INDEX = 'agentIndex';

    /** @var string Payload key: the serialized application signal */
    public const string FIELD_SIGNAL = 'signal';

    /** @var string Payload key for the single addressed recovery relay */
    public const string FIELD_PLACEMENT_RECOVERY_RELAY = 'placementRecoveryRelay';

    /**
     * @param string $originNodeId Id of the node that resolved and sent the signal (trace only)
     * @param string $targetNodeId Id of the node the signal is addressed to
     * @param string $agentType Resolved target agent type
     * @param ?string $agentIndex Resolved target agent index, or null for a singleton agent
     * @param SignalDTO $signal Application signal to deliver on the target node
     * @param ?UploadMemoryReservationData $uploadReservation Pre-granted receiver window, omitted for ordinary signals
     * @param bool $placementRecoveryRelay Whether a prior receiver relayed this frame after recovery
     */
    public function __construct(
        public readonly string $originNodeId,
        public readonly string $targetNodeId,
        public readonly string $agentType,
        public readonly ?string $agentIndex,
        public readonly SignalDTO $signal,
        public readonly ?UploadMemoryReservationData $uploadReservation = null,
        public readonly bool $placementRecoveryRelay = false,
    ) {
    }

    /**
     * Returns the wire message type of this frame.
     *
     * @return string Message type
     */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    /** @return PeerFrameDelivery Delivery of a confirmed signal to an agent */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(
            DeliveryClass::Request,
            PeerLane::Control,
            afterWrites: true,
            orderGroups: [PeerOrderGroup::Agent],
        );
    }

    /**
     * @return PeerFrameDelivery Delivery of a signal carrying an upload reservation
     */
    public static function uploadPortionDelivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(DeliveryClass::Reliable, PeerLane::Data, afterWrites: false, orderGroups: []);
    }

    /** @return PeerFrameDelivery Delivery selected by the upload reservation or the signal declaration */
    public function frameDelivery(): PeerFrameDelivery
    {
        if ($this->uploadReservation !== null) {
            return self::uploadPortionDelivery();
        }

        return SignalDelivery::of($this->signal) === SignalDelivery::Unconfirmed
            ? new PeerFrameDelivery(DeliveryClass::Unguaranteed, PeerLane::Control, afterWrites: true, orderGroups: [PeerOrderGroup::Agent])
            : self::delivery();
    }

    /**
     * Serializes the forward frame to its wire array.
     *
     * @return array<string, mixed> Frame payload
     */
    public function toArray(): array
    {
        return [
            self::TYPE => self::MESSAGE_TYPE,
            self::FIELD_ORIGIN_NODE_ID => $this->originNodeId,
            self::FIELD_TARGET_NODE_ID => $this->targetNodeId,
            self::FIELD_AGENT_TYPE => $this->agentType,
            self::FIELD_AGENT_INDEX => $this->agentIndex,
            self::FIELD_SIGNAL => $this->signal->toArray(),
            ...($this->uploadReservation === null ? [] : ['uploadReservation' => $this->uploadReservation->toArray()]),
            ...($this->placementRecoveryRelay ? [self::FIELD_PLACEMENT_RECOVERY_RELAY => true] : []),
        ];
    }

    /**
     * Restores a forward frame from its wire array.
     *
     * @param array<string, mixed> $data Frame payload
     * @return static Restored forward frame
     * @throws PeerTransportException When an id is missing or the inner signal is malformed
     */
    public static function fromArray(array $data): static
    {
        $originNodeId = $data[self::FIELD_ORIGIN_NODE_ID] ?? null;
        if (!is_string($originNodeId) || $originNodeId === '') {
            throw new PeerTransportException('Peer signal is missing the origin node id');
        }

        $targetNodeId = $data[self::FIELD_TARGET_NODE_ID] ?? null;
        if (!is_string($targetNodeId) || $targetNodeId === '') {
            throw new PeerTransportException('Peer signal is missing the target node id');
        }

        $agentType = $data[self::FIELD_AGENT_TYPE] ?? null;
        if (!is_string($agentType) || $agentType === '') {
            throw new PeerTransportException('Peer signal is missing the target agent type');
        }

        $signalRaw = $data[self::FIELD_SIGNAL] ?? null;
        if (!is_array($signalRaw)) {
            throw new PeerTransportException('Peer signal is missing the inner signal payload');
        }

        try {
            $placementRecoveryRelay = array_key_exists(self::FIELD_PLACEMENT_RECOVERY_RELAY, $data)
                && self::requireBool($data, self::FIELD_PLACEMENT_RECOVERY_RELAY);
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException('Peer signal has an invalid placement recovery relay flag: ' . $e->getMessage());
        }

        try {
            $signal = SignalDTO::fromArray($signalRaw);
            $uploadReservation = array_key_exists('uploadReservation', $data)
                ? UploadMemoryReservationData::fromArray(self::requireArray($data, 'uploadReservation'))
                : null;
        } catch (Throwable $e) {
            throw new PeerTransportException('Peer signal carries a malformed inner signal: ' . $e->getMessage());
        }

        $agentIndex = $data[self::FIELD_AGENT_INDEX] ?? null;

        return new static(
            originNodeId: $originNodeId,
            targetNodeId: $targetNodeId,
            agentType: $agentType,
            agentIndex: is_string($agentIndex) && $agentIndex !== '' ? $agentIndex : null,
            signal: $signal,
            uploadReservation: $uploadReservation,
            placementRecoveryRelay: $placementRecoveryRelay,
        );
    }

    /**
     * Keeps browser action numeric types intact across the peer hop before worker validation.
     *
     * @return bool True when this frame carries a browser action
     */
    protected function shouldPreserveJsonZeroFraction(): bool
    {
        return $this->signal->data instanceof WebSocketActionSignalDTO;
    }
}
