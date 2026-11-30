<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Socket\DeliveryClass;
use Throwable;

/**
 * Forward frame carrying an agent's command reply to the node holding the parked connection.
 *
 * The command counterpart of {@see PeerHttpReplyDTO}: the sending node resolved
 * the target - the node named as the request's origin - and the receiving node checks
 * {@see $targetNodeId} is its own id, then writes the reply to the connection it parked under
 * the reply's correlation id. It never re-routes, so a reply cannot travel on or loop.
 *
 * The inner {@see SignalDTO} is the COMMAND_REPLY itself, reused verbatim through its own
 * {@see SignalDTO::toArray()} / {@see SignalDTO::fromArray()}. {@see $originNodeId} is carried
 * for logging and tracing only.
 */
final class PeerCommandReplyDTO extends PeerDTO
{
    /** @var string Wire message type for the command reply-forward frame */
    public const string MESSAGE_TYPE = 'peer_command_reply';

    /** @var string Payload key: id of the node the agent answered on */
    public const string FIELD_ORIGIN_NODE_ID = 'originNodeId';

    /** @var string Payload key: id of the node holding the parked connection */
    public const string FIELD_TARGET_NODE_ID = 'targetNodeId';

    /** @var string Payload key: the serialized COMMAND_REPLY signal */
    public const string FIELD_SIGNAL = 'signal';

    /**
     * @param string $originNodeId Id of the node the agent answered on (trace only)
     * @param string $targetNodeId Id of the node holding the parked connection
     * @param SignalDTO $signal COMMAND_REPLY signal to write on the target node
     */
    public function __construct(
        public readonly string $originNodeId,
        public readonly string $targetNodeId,
        public readonly SignalDTO $signal,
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

    /**
     * @return PeerFrameDelivery Delivery of the command reply frame
     */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(DeliveryClass::Reliable, PeerLane::Control, afterWrites: true, orderGroups: []);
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
            self::FIELD_SIGNAL => $this->signal->toArray(),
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
            throw new PeerTransportException('Peer command reply is missing the origin node id');
        }

        $targetNodeId = $data[self::FIELD_TARGET_NODE_ID] ?? null;
        if (!is_string($targetNodeId) || $targetNodeId === '') {
            throw new PeerTransportException('Peer command reply is missing the target node id');
        }

        $signalRaw = $data[self::FIELD_SIGNAL] ?? null;
        if (!is_array($signalRaw)) {
            throw new PeerTransportException('Peer command reply is missing the inner signal payload');
        }

        try {
            $signal = SignalDTO::fromArray($signalRaw);
        } catch (Throwable $e) {
            throw new PeerTransportException('Peer command reply carries a malformed inner signal: ' . $e->getMessage());
        }

        return new static(
            originNodeId: $originNodeId,
            targetNodeId: $targetNodeId,
            signal: $signal,
        );
    }
}
