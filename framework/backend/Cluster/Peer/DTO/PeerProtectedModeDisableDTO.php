<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerOrderGroup;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\ProtectedMode\DTO\ProtectedModeDisableSignalData;
use Hilos\Socket\DeliveryClass;

/** Numbered request to release a cluster freeze under the named authority. */
final class PeerProtectedModeDisableDTO extends PeerDTO
{
    public const string MESSAGE_TYPE = 'peer_protected_mode_disable';
    public const string FIELD_AUTHORITY_TERM = PeerPlacementRequestDTO::FIELD_AUTHORITY_TERM;

    /**
     * @param ProtectedModeDisableSignalData $data Initiator identity and the release condition
     * @param int $authorityTerm Leadership term under which the initiator requests the release
     */
    public function __construct(
        public readonly ProtectedModeDisableSignalData $data,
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
     * @return PeerFrameDelivery Delivery of the protected mode disable frame
     */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(DeliveryClass::Request, PeerLane::Control, afterWrites: false, orderGroups: [PeerOrderGroup::ProtectedMode]);
    }

    /**
     * Serializes the disable frame to its wire array.
     *
     * @return array<string, mixed> Frame payload
     */
    public function toArray(): array
    {
        return [
            self::TYPE => self::MESSAGE_TYPE,
            self::FIELD_AUTHORITY_TERM => $this->authorityTerm,
        ] + $this->data->toArray();
    }

    /**
     * Restores a disable frame from its wire array.
     *
     * @param array<string, mixed> $data Frame payload
     * @return static Restored frame
     * @throws PeerTransportException When the initiator identity or payload is malformed
     */
    public static function fromArray(array $data): static
    {
        try {
            self::requireString($data, ProtectedModeDisableSignalData::releaseMode);
            return new static(ProtectedModeDisableSignalData::fromArray($data), self::readAuthorityTerm($data));
        } catch (InvalidFormatException $exception) {
            throw new PeerTransportException('Peer protected-mode disable frame is malformed: ' . $exception->getMessage(), previous: $exception);
        }
    }
}
