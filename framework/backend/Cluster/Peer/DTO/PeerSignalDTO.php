<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Closure;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\Session\PeerFrameReply;
use Hilos\Cluster\Peer\PeerOrderGroup;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Daemon\PageDeliveryRefusal;
use Hilos\Core\Daemon\PageHandoffIdentity;
use Hilos\Core\Daemon\PageReturnAdmission;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalDelivery;
use Hilos\Core\Router\SignalSource;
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
 * Delivery uses the target. An addressed application return can check the reported origin
 * against the ingress session.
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

    /** @var string Peer-only admission for an original addressed page request */
    public const string FIELD_PAGE_ADMISSION_ID = 'pageAdmissionId';

    /** @var string Peer-only permission for an ordinary browser action's known refusal */
    public const string FIELD_ACTION_REFUSAL_ALLOWED = 'actionRefusalAllowed';

    /** @var string Peer-only token of the ordinary page attempt preceding an action */
    public const string FIELD_ACTION_PAGE_DELIVERY_ID = 'actionPageDeliveryId';

    /**
     * @param string $originNodeId Reported id of the node that resolved and sent the signal
     * @param string $targetNodeId Id of the node the signal is addressed to
     * @param string $agentType Resolved target agent type
     * @param ?string $agentIndex Resolved target agent index, or null for a singleton agent
     * @param SignalDTO $signal Application signal to deliver on the target node
     * @param ?UploadMemoryReservationData $uploadReservation Pre-granted receiver window, omitted for ordinary signals
     * @param bool $placementRecoveryRelay Whether a prior receiver relayed this frame after recovery
     * @param ?PeerFrameReply $localReply Application outcome owned by the sending session
     * @param ?string $pageAdmissionId Socket admission of this original page request
     * @param bool $actionRefusalAllowed Original route's permission for a synthetic action refusal
     * @param ?Closure(): bool $windowAdmissionCurrent Local window and authority of a Maintenance request, omitted from the wire
     * @param ?PageReturnAdmission $windowSubscribeReturn Original local return address of that subscription, omitted from the wire
     * @param ?string $actionPageDeliveryId Ordinary page attempt in flight on the original peer hop
     */
    public function __construct(
        public readonly string $originNodeId,
        public readonly string $targetNodeId,
        public readonly string $agentType,
        public readonly ?string $agentIndex,
        public readonly SignalDTO $signal,
        public readonly ?UploadMemoryReservationData $uploadReservation = null,
        public readonly bool $placementRecoveryRelay = false,
        public readonly ?PeerFrameReply $localReply = null,
        public readonly ?string $pageAdmissionId = null,
        public readonly bool $actionRefusalAllowed = false,
        public readonly ?Closure $windowAdmissionCurrent = null,
        public readonly ?PageReturnAdmission $windowSubscribeReturn = null,
        public readonly ?string $actionPageDeliveryId = null,
    ) {
    }

    /**
     * @param SignalDTO $signal Inner signal of the addressed request
     * @return bool Whether it can carry the original socket's page admission
     */
    public static function admitsPageCorrelation(SignalDTO $signal): bool
    {
        $page = PageDeliveryRefusal::forSignal($signal);
        return $page !== null && $page->identity === null && !isset($signal->meta[PageHandoffIdentity::META_PROOF]);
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
            ...($this->pageAdmissionId === null ? [] : [self::FIELD_PAGE_ADMISSION_ID => $this->pageAdmissionId]),
            ...($this->actionRefusalAllowed ? [self::FIELD_ACTION_REFUSAL_ALLOWED => true] : []),
            ...($this->actionPageDeliveryId === null ? [] : [self::FIELD_ACTION_PAGE_DELIVERY_ID => $this->actionPageDeliveryId]),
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
            $actionRefusalAllowed = array_key_exists(self::FIELD_ACTION_REFUSAL_ALLOWED, $data)
                && self::requireBool($data, self::FIELD_ACTION_REFUSAL_ALLOWED);
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException('Peer signal has an invalid action refusal flag: ' . $e->getMessage());
        }

        try {
            $signal = SignalDTO::fromArray($signalRaw);
            $uploadReservation = array_key_exists('uploadReservation', $data)
                ? UploadMemoryReservationData::fromArray(self::requireArray($data, 'uploadReservation'))
                : null;
        } catch (Throwable $e) {
            throw new PeerTransportException('Peer signal carries a malformed inner signal: ' . $e->getMessage());
        }

        $pageAdmissionId = null;
        if (array_key_exists(self::FIELD_PAGE_ADMISSION_ID, $data)) {
            $pageAdmissionId = $data[self::FIELD_PAGE_ADMISSION_ID];
            if (!is_string($pageAdmissionId) || $pageAdmissionId === '' || $uploadReservation !== null
                || $placementRecoveryRelay || !self::admitsPageCorrelation($signal)) {
                throw new PeerTransportException('Peer signal has invalid page admission metadata');
            }
        }
        $actionPageDeliveryId = null;
        if (array_key_exists(self::FIELD_ACTION_PAGE_DELIVERY_ID, $data)) {
            try {
                $actionPageDeliveryId = self::requireString($data, self::FIELD_ACTION_PAGE_DELIVERY_ID);
            } catch (InvalidFormatException $e) {
                throw new PeerTransportException('Peer signal has invalid action page delivery metadata: ' . $e->getMessage());
            }
            if ($actionPageDeliveryId === '' || $pageAdmissionId !== null
                || $uploadReservation !== null || $placementRecoveryRelay
                || !$signal->data instanceof WebSocketActionSignalDTO || $signal->signalType->getType() !== SignalTypeConstants::ACTION
                || $signal->signalSource->getSource() !== SignalSource::WEBSOCKET) {
                throw new PeerTransportException('Peer signal has invalid action page delivery metadata');
            }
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
            pageAdmissionId: $pageAdmissionId,
            actionRefusalAllowed: $actionRefusalAllowed,
            actionPageDeliveryId: $actionPageDeliveryId,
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
