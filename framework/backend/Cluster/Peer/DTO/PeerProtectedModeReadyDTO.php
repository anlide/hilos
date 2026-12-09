<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerOrderGroup;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;

/** Successful enable reply identifying the generation that closed its barrier. */
final class PeerProtectedModeReadyDTO extends PeerDTO
{
    public const string MESSAGE_TYPE = 'peer_protected_mode_ready';
    public const string FIELD_PAYLOAD = 'payload';
    public const string FIELD_FREEZE_ID = 'freezeId';

    /** @param string $freezeId Generation whose closed target precedes this reply */
    public function __construct(public readonly string $freezeId)
    {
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
     * @return PeerFrameDelivery Delivery of the protected mode ready frame
     */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(DeliveryClass::Request, PeerLane::Control, afterWrites: false, orderGroups: [PeerOrderGroup::ProtectedMode]);
    }

    /**
     * Serializes the ready frame to its wire array.
     *
     * @return array<string, mixed> Frame payload
     */
    public function toArray(): array
    {
        return [
            self::TYPE => self::MESSAGE_TYPE,
            self::FIELD_PAYLOAD => [self::FIELD_FREEZE_ID => $this->freezeId],
        ];
    }

    /**
     * Restores a ready frame from its wire array.
     *
     * @param array<string, mixed> $data Frame payload
     * @return static Restored frame
     * @throws PeerTransportException When the reply does not carry a generation
     */
    public static function fromArray(array $data): static
    {
        try {
            $freezeId = self::requireString(self::requireArray($data, self::FIELD_PAYLOAD), self::FIELD_FREEZE_ID);
        } catch (InvalidFormatException $exception) {
            throw new PeerTransportException('Peer protected-mode ready has no freeze generation', previous: $exception);
        }
        if ($freezeId === '') {
            throw new PeerTransportException('Peer protected-mode ready has an empty freeze generation');
        }
        return new static($freezeId);
    }
}
