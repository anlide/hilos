<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;

/** The recipient's outcome for one peer request, with its typed reply when available. */
final class PeerRequestOutcomeDTO extends PeerDTO
{
    public const string MESSAGE_TYPE = 'peer_request_outcome';
    public const string FIELD_REQUEST_ID = PeerRequestWire::FIELD_REQUEST_ID;
    public const string FIELD_OUTCOME = 'outcome';
    public const string FIELD_REASON = 'reason';
    public const string FIELD_REPLY = 'reply';

    /**
     * @param int $requestId Number assigned by the sender
     * @param DeliveryOutcome $outcome Outcome reported by the recipient
     * @param ?DeliveryRefusalReason $reason Reason for a refused request
     * @param ?PeerDTO $reply Frame returned by a completed request
     * @throws PeerTransportException When the number or the combination of outcome fields is invalid
     */
    public function __construct(
        public readonly int $requestId,
        public readonly DeliveryOutcome $outcome,
        public readonly ?DeliveryRefusalReason $reason = null,
        public readonly ?PeerDTO $reply = null,
    ) {
        if ($requestId < 1) {
            throw new PeerTransportException('Peer request outcome requires a positive requestId');
        }
        if (!in_array($outcome, [DeliveryOutcome::Done, DeliveryOutcome::Refused, DeliveryOutcome::Expired], true)) {
            throw new PeerTransportException('Only a recipient outcome can be sent in a peer frame');
        }
        if (($outcome === DeliveryOutcome::Refused) !== ($reason !== null)) {
            throw new PeerTransportException('A refusal reason belongs to every refused peer request and only to a refusal');
        }
        if ($reason !== null && !in_array($reason, [DeliveryRefusalReason::HandlerFailed, DeliveryRefusalReason::NotLeader], true)) {
            throw new PeerTransportException('The peer request outcome does not support this refusal reason');
        }
        if ($reply !== null && $outcome !== DeliveryOutcome::Done) {
            throw new PeerTransportException('Only a completed peer request can carry a reply');
        }
        $reply?->frameDelivery()->requireControlReply();
    }

    /** @return string Message type */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    /** @return PeerFrameDelivery Delivery of an outcome without a reply */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(DeliveryClass::Reliable, PeerLane::Control, afterWrites: false, orderGroups: []);
    }

    /** @return PeerFrameDelivery Reliable control delivery with the nested reply's ordering */
    public function frameDelivery(): PeerFrameDelivery
    {
        if ($this->reply === null) {
            return self::delivery();
        }
        $delivery = $this->reply->frameDelivery();
        return new PeerFrameDelivery(DeliveryClass::Reliable, PeerLane::Control, $delivery->afterWrites, $delivery->orderGroups);
    }

    /** @return array<string, mixed> Outcome frame with the fields belonging to its outcome */
    public function toArray(): array
    {
        $data = [
            self::TYPE => self::MESSAGE_TYPE,
            self::FIELD_REQUEST_ID => $this->requestId,
            self::FIELD_OUTCOME => $this->outcome->value,
        ];
        if ($this->reason !== null) {
            $data[self::FIELD_REASON] = $this->reason->value;
        }
        if ($this->reply !== null) {
            $data[self::FIELD_REPLY] = $this->reply->toArray();
        }
        return $data;
    }

    /**
     * @param array<string, mixed> $data Decoded outcome frame
     * @param ?string $json Original frame when received from the wire, preserving object/list shapes in its reply
     * @return static Restored outcome
     * @throws PeerTransportException When the outcome or its reply is malformed
     */
    public static function fromArray(array $data, ?string $json = null): static
    {
        try {
            $requestId = self::requireInt($data, self::FIELD_REQUEST_ID);
            $outcome = DeliveryOutcome::tryFrom(self::requireString($data, self::FIELD_OUTCOME))
                ?? throw new PeerTransportException('Unknown peer request outcome');
            $reason = null;
            if (array_key_exists(self::FIELD_REASON, $data)) {
                $reason = DeliveryRefusalReason::tryFrom(self::requireString($data, self::FIELD_REASON))
                    ?? throw new PeerTransportException('Unknown peer request refusal reason');
            }
            $reply = null;
            if (array_key_exists(self::FIELD_REPLY, $data)) {
                $fields = self::requireArray($data, self::FIELD_REPLY);
                $replyPayload = $json === null ? $fields : (json_decode($json)->{self::FIELD_REPLY} ?? $fields);
                $replyJson = json_encode($replyPayload, JSON_PRESERVE_ZERO_FRACTION);
                if ($replyJson === false) {
                    throw new PeerTransportException('Cannot encode nested peer reply');
                }
                $reply = PeerDTO::fromWireData($fields, $replyJson);
            }
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
        return new static($requestId, $outcome, $reason, $reply);
    }

    /** @return bool Whether the reply distinguishes whole floats from integers */
    protected function shouldPreserveJsonZeroFraction(): bool
    {
        return $this->reply?->shouldPreserveJsonZeroFraction() ?? false;
    }
}
