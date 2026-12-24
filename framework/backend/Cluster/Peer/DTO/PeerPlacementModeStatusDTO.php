<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerOrderGroup;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;

/**
 * Placement mode a node is in after it handled a {@see PeerPlacementModeDTO}.
 *
 * It shares the placement group with membership, so the node's own announcement of the mode is
 * applied before this answer to the order.
 */
final class PeerPlacementModeStatusDTO extends PeerDTO
{
    public const string MESSAGE_TYPE = 'peer_placement_mode_status';
    public const string FIELD_MODE = 'mode';
    public const string FIELD_REVISION = 'revision';

    /**
     * @param NodePlacementMode $mode Mode the node is in
     * @param int $revision Number of the change that set the mode, 0 before the first one
     */
    public function __construct(public readonly NodePlacementMode $mode, public readonly int $revision)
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
     * @return PeerFrameDelivery Delivery of the placement mode answer
     */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(DeliveryClass::Request, PeerLane::Control, afterWrites: false, orderGroups: [PeerOrderGroup::Placement]);
    }

    /**
     * Serializes the placement mode answer to its wire array.
     *
     * @return array<string, mixed> Frame payload
     */
    public function toArray(): array
    {
        return [
            self::TYPE => self::MESSAGE_TYPE,
            self::FIELD_MODE => $this->mode->value,
            self::FIELD_REVISION => $this->revision,
        ];
    }

    /**
     * Restores a placement mode answer from its wire array.
     *
     * @param array<string, mixed> $data Frame payload
     * @return static Restored frame
     * @throws PeerTransportException When the mode or revision is missing or malformed
     */
    public static function fromArray(array $data): static
    {
        try {
            $mode = NodePlacementMode::tryFrom(self::requireString($data, self::FIELD_MODE))
                ?? throw new PeerTransportException('Peer placement mode status names an unknown mode');
            $revision = self::requireInt($data, self::FIELD_REVISION);
        } catch (InvalidFormatException $exception) {
            throw new PeerTransportException('Peer placement mode status is malformed', previous: $exception);
        }
        if ($revision < 0) {
            throw new PeerTransportException('Peer placement mode status revision cannot be negative');
        }

        return new static($mode, $revision);
    }
}
