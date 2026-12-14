<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\Session\PeerFrameReply;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Daemon\PageHandoffIdentity;
use Hilos\Core\Page\DTO\PageResubscribeSignalData;
use Hilos\Core\Page\DTO\PageSubscriptionErrorSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalDelivery;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\WebSocket\DTO\DeliveryCompleteSignalData;
use Throwable;

/**
 * Forward frame carrying one signal to a browser attached to another node.
 *
 * The browser-side twin of {@see PeerSignalDTO}, and built on the same rule: the sending node
 * resolves the final target — here the {@see $acceptKey} of the connection — and the receiving
 * node checks {@see $targetNodeId} matches its own id, then writes to that socket. It never
 * re-routes, which structurally rules out a forward loop or a second fan-out. Routing is one
 * hop: the sender resolves, the receiver executes.
 *
 * The inner {@see SignalDTO} is reused verbatim through its own {@see SignalDTO::toArray()} /
 * {@see SignalDTO::fromArray()}, so the receiving node encodes the very frame its own local
 * path would have encoded, and the application signal contract is unchanged by this transport.
 *
 * The receiver checks the origin of page completions against the peer session. Other signals
 * carry the origin for tracing.
 */
final class PeerClientSignalDTO extends PeerDTO
{
    /** @var string Wire message type for the client signal-forward frame */
    public const string MESSAGE_TYPE = 'peer_client_signal';

    /** @var string Payload key: id of the node that resolved and sent the signal */
    public const string FIELD_ORIGIN_NODE_ID = 'originNodeId';

    /** @var string Payload key: id of the node holding the connection */
    public const string FIELD_TARGET_NODE_ID = 'targetNodeId';

    /** @var string Payload key: accept key of the connection to deliver to */
    public const string FIELD_ACCEPT_KEY = 'acceptKey';

    /** @var string Payload key: the serialized application signal */
    public const string FIELD_SIGNAL = 'signal';

    /** @var string Optional peer-only delivery id for a terminal page recovery */
    public const string FIELD_PAGE_RECOVERY_DELIVERY_ID = 'pageRecoveryDeliveryId';

    /** @var string Peer-only admission echoed by an addressed page recovery or refusal */
    public const string FIELD_PAGE_ADMISSION_ID = 'pageAdmissionId';

    /** @var string Peer-only execution generation for a successful ordinary FULL */
    public const string FIELD_PAGE_MIRROR_GENERATION = 'pageMirrorGeneration';

    /**
     * @param string $originNodeId Id of the node that resolved and sent the signal
     * @param string $targetNodeId Id of the node holding the connection
     * @param string $acceptKey Accept key of the connection to deliver to
     * @param SignalDTO $signal Application signal to deliver on the target node
     * @param ?string $pageRecoveryDeliveryId Original socket token when recovering a terminal page attempt
     * @param ?PeerFrameReply $localReply Application outcome owned by the sending session
     * @param ?string $pageAdmissionId Original socket admission echoed by the serving master
     * @param ?string $pageMirrorGeneration Actual serving execution of a completed FULL
     * @throws PeerTransportException When the page metadata is invalid for this addressed signal
     */
    public function __construct(
        public readonly string $originNodeId,
        public readonly string $targetNodeId,
        public readonly string $acceptKey,
        public readonly SignalDTO $signal,
        public readonly ?string $pageRecoveryDeliveryId = null,
        public readonly ?PeerFrameReply $localReply = null,
        public readonly ?string $pageAdmissionId = null,
        public readonly ?string $pageMirrorGeneration = null,
    ) {
        if ($pageRecoveryDeliveryId !== null && ($pageRecoveryDeliveryId === ''
            || $signal->signalSource->getSource() !== SignalSource::DAEMON
            || $signal->signalType->getType() !== SignalTypeConstants::WS_USER
            || $signal->signalName->getName() !== SignalConstants::PAGE_RESUBSCRIBE
            || !$signal->data instanceof WebSocketSignalData
            || !$signal->data->data instanceof PageResubscribeSignalData
            || $signal->data->targetAcceptKey !== $acceptKey)) {
            throw new PeerTransportException('Peer client signal has invalid page recovery metadata');
        }
        if ($pageAdmissionId !== null && ($pageAdmissionId === '' || !self::admitsPageCorrelation($signal, $acceptKey))) {
            throw new PeerTransportException('Peer client signal has invalid page admission metadata');
        }
        if ($pageMirrorGeneration !== null && (preg_match('/\A[0-9a-f]{32}\z/', $pageMirrorGeneration) !== 1
            || $signal->signalSource->getSource() !== SignalSource::AGENT
            || $signal->signalType->getType() !== SignalTypeConstants::WS_USER
            || $signal->signalName->getName() !== SignalConstants::DELIVERY_COMPLETE
            || isset($signal->meta[PageHandoffIdentity::META_TERMINAL_REFUSAL]) || isset($signal->meta[PageHandoffIdentity::META_PROOF])
            || !$signal->data instanceof WebSocketSignalData || $signal->data->targetAcceptKey !== $acceptKey
            || !$signal->data->data instanceof DeliveryCompleteSignalData)) {
            throw new PeerTransportException('Peer client signal has invalid page mirror generation metadata');
        }
    }

    /**
     * @param SignalDTO $signal Inner signal of an addressed return
     * @param string $acceptKey Connection named by the peer wrapper
     * @return bool Whether this is an addressed daemon page control or refusal
     */
    public static function admitsPageCorrelation(SignalDTO $signal, string $acceptKey): bool
    {
        if ($signal->signalSource->getSource() !== SignalSource::DAEMON
            || $signal->signalType->getType() !== SignalTypeConstants::WS_USER
            || isset($signal->meta[PageHandoffIdentity::META_TERMINAL_REFUSAL])
            || !$signal->data instanceof WebSocketSignalData || $signal->data->targetAcceptKey !== $acceptKey) {
            return false;
        }
        $name = $signal->signalName->getName();
        return ($name === SignalConstants::PAGE_RESUBSCRIBE && $signal->data->data instanceof PageResubscribeSignalData)
            || $signal->data->data instanceof PageSubscriptionErrorSignalData;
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

    /** @return PeerFrameDelivery Delivery of a confirmed signal to a browser */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(DeliveryClass::Reliable, PeerLane::Control, afterWrites: false, orderGroups: []);
    }

    /** @return PeerFrameDelivery Delivery selected by the browser signal declaration */
    public function frameDelivery(): PeerFrameDelivery
    {
        return SignalDelivery::of($this->signal) === SignalDelivery::Unconfirmed
            ? new PeerFrameDelivery(DeliveryClass::Unguaranteed, PeerLane::Control, afterWrites: false, orderGroups: [])
            : self::delivery();
    }

    /**
     * Serializes the forward frame to its wire array.
     *
     * @return array<string, mixed> Frame payload
     */
    public function toArray(): array
    {
        $data = [
            self::TYPE => self::MESSAGE_TYPE,
            self::FIELD_ORIGIN_NODE_ID => $this->originNodeId,
            self::FIELD_TARGET_NODE_ID => $this->targetNodeId,
            self::FIELD_ACCEPT_KEY => $this->acceptKey,
            self::FIELD_SIGNAL => $this->signal->toArray(),
        ];
        if ($this->pageRecoveryDeliveryId !== null) {
            $data[self::FIELD_PAGE_RECOVERY_DELIVERY_ID] = $this->pageRecoveryDeliveryId;
        }
        if ($this->pageAdmissionId !== null) {
            $data[self::FIELD_PAGE_ADMISSION_ID] = $this->pageAdmissionId;
        }
        if ($this->pageMirrorGeneration !== null) {
            $data[self::FIELD_PAGE_MIRROR_GENERATION] = $this->pageMirrorGeneration;
        }
        return $data;
    }

    /**
     * Restores a forward frame from its wire array.
     *
     * @param array<string, mixed> $data Frame payload
     * @return static Restored forward frame
     * @throws PeerTransportException When an id, the inner signal or the recovery metadata is invalid
     */
    public static function fromArray(array $data): static
    {
        $originNodeId = $data[self::FIELD_ORIGIN_NODE_ID] ?? null;
        if (!is_string($originNodeId) || $originNodeId === '') {
            throw new PeerTransportException('Peer client signal is missing the origin node id');
        }

        $targetNodeId = $data[self::FIELD_TARGET_NODE_ID] ?? null;
        if (!is_string($targetNodeId) || $targetNodeId === '') {
            throw new PeerTransportException('Peer client signal is missing the target node id');
        }

        $acceptKey = $data[self::FIELD_ACCEPT_KEY] ?? null;
        if (!is_string($acceptKey) || $acceptKey === '') {
            throw new PeerTransportException('Peer client signal is missing the target accept key');
        }

        $signalRaw = $data[self::FIELD_SIGNAL] ?? null;
        if (!is_array($signalRaw)) {
            throw new PeerTransportException('Peer client signal is missing the inner signal payload');
        }

        try {
            $signal = SignalDTO::fromArray($signalRaw);
        } catch (Throwable $e) {
            throw new PeerTransportException('Peer client signal carries a malformed inner signal: ' . $e->getMessage());
        }

        $pageRecoveryDeliveryId = null;
        if (array_key_exists(self::FIELD_PAGE_RECOVERY_DELIVERY_ID, $data)) {
            $pageRecoveryDeliveryId = $data[self::FIELD_PAGE_RECOVERY_DELIVERY_ID];
            if (!is_string($pageRecoveryDeliveryId)) {
                throw new PeerTransportException('Peer client signal page recovery delivery id must be a string');
            }
        }

        $pageAdmissionId = null;
        if (array_key_exists(self::FIELD_PAGE_ADMISSION_ID, $data)) {
            $pageAdmissionId = $data[self::FIELD_PAGE_ADMISSION_ID];
            if (!is_string($pageAdmissionId)) {
                throw new PeerTransportException('Peer client signal page admission id must be a string');
            }
        }

        $pageMirrorGeneration = null;
        if (array_key_exists(self::FIELD_PAGE_MIRROR_GENERATION, $data)) {
            $pageMirrorGeneration = $data[self::FIELD_PAGE_MIRROR_GENERATION];
            if (!is_string($pageMirrorGeneration)) {
                throw new PeerTransportException('Peer client signal page mirror generation must be a string');
            }
        }

        return new static(
            originNodeId: $originNodeId,
            targetNodeId: $targetNodeId,
            acceptKey: $acceptKey,
            signal: $signal,
            pageRecoveryDeliveryId: $pageRecoveryDeliveryId,
            pageAdmissionId: $pageAdmissionId,
            pageMirrorGeneration: $pageMirrorGeneration,
        );
    }
}
