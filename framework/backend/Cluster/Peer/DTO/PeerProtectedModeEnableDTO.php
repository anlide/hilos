<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerOrderGroup;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\ProtectedMode\DTO\ProtectedModeEnableSignalData;
use Hilos\Socket\DeliveryClass;

/** Numbered request to start a cluster freeze or confirm an observed generation under the named authority. */
final class PeerProtectedModeEnableDTO extends PeerDTO
{
    /** @var string Wire message type for the protected-mode enable frame */
    public const string MESSAGE_TYPE = 'peer_protected_mode_enable';

    /** @var string Envelope key carrying the enable payload */
    public const string FIELD_PAYLOAD = 'payload';
    public const string FIELD_AUTHORITY_TERM = PeerPlacementRequestDTO::FIELD_AUTHORITY_TERM;

    /**
     * @param ProtectedModeEnableSignalData $data Initiator identity and operation the freeze protects
     * @param int $authorityTerm Leadership term under which the initiator requests the freeze
     */
    public function __construct(
        public readonly ProtectedModeEnableSignalData $data,
        public readonly int $authorityTerm,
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
     * @return PeerFrameDelivery Delivery of the protected mode enable frame
     */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(DeliveryClass::Request, PeerLane::Control, afterWrites: false, orderGroups: [PeerOrderGroup::ProtectedMode]);
    }

    /**
     * Serializes the enable frame to its wire array.
     *
     * @return array<string, mixed> Frame payload
     */
    public function toArray(): array
    {
        return [
            self::TYPE => self::MESSAGE_TYPE,
            self::FIELD_AUTHORITY_TERM => $this->authorityTerm,
            self::FIELD_PAYLOAD => $this->data->toArray(),
        ];
    }

    /**
     * Restores an enable frame from its wire array.
     *
     * @param array<string, mixed> $data Frame payload
     * @return static Restored frame
     * @throws PeerTransportException When the authority term or enable payload is malformed
     */
    public static function fromArray(array $data): static
    {
        $payload = $data[self::FIELD_PAYLOAD] ?? [];
        if (!is_array($payload)) {
            throw new PeerTransportException('Peer protected-mode enable frame carries a non-object payload');
        }

        try {
            return new static(ProtectedModeEnableSignalData::fromArray($payload), self::readAuthorityTerm($data));
        } catch (InvalidFormatException $exception) {
            throw new PeerTransportException(
                'Peer protected-mode enable frame is malformed: ' . $exception->getMessage(),
                0,
                $exception,
            );
        }
    }
}
