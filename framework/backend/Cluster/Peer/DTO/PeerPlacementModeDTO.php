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
 * Order a leader sends to change the placement mode of a node.
 *
 * The answer is a {@see PeerPlacementModeStatusDTO} in the request outcome's nested reply.
 */
final class PeerPlacementModeDTO extends PeerDTO
{
    public const string MESSAGE_TYPE = 'peer_placement_mode';
    public const string FIELD_MODE = 'mode';
    public const string FIELD_REVISION = 'revision';
    public const string FIELD_AUTHORITY_TERM = PeerDTO::FIELD_AUTHORITY_TERM;

    /** @var int Revision of the first change; 0 belongs to a node whose mode was never changed */
    private const int FIRST_REVISION = 1;

    /**
     * @param NodePlacementMode $mode Mode the node is to take
     * @param int $revision Number of this change, 1 for the first one
     * @param int $authorityTerm Term when the order was issued
     */
    public function __construct(
        public readonly NodePlacementMode $mode,
        public readonly int $revision,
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
     * @return PeerFrameDelivery Delivery of the placement mode order
     */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(DeliveryClass::Request, PeerLane::Control, afterWrites: true, orderGroups: [PeerOrderGroup::Placement]);
    }

    /**
     * Serializes the placement mode order to its wire array.
     *
     * @return array<string, mixed> Frame payload
     */
    public function toArray(): array
    {
        return [
            self::TYPE => self::MESSAGE_TYPE,
            self::FIELD_MODE => $this->mode->value,
            self::FIELD_REVISION => $this->revision,
            self::FIELD_AUTHORITY_TERM => $this->authorityTerm,
        ];
    }

    /**
     * Restores a placement mode order from its wire array.
     *
     * @param array<string, mixed> $data Frame payload
     * @return static Restored frame
     * @throws PeerTransportException When the mode, revision or authority term is missing or malformed
     */
    public static function fromArray(array $data): static
    {
        try {
            $mode = NodePlacementMode::tryFrom(self::requireString($data, self::FIELD_MODE))
                ?? throw new PeerTransportException('Peer placement mode order names an unknown mode');
            $revision = self::requireInt($data, self::FIELD_REVISION);
        } catch (InvalidFormatException $exception) {
            throw new PeerTransportException('Peer placement mode order is malformed', previous: $exception);
        }
        if ($revision < self::FIRST_REVISION) {
            throw new PeerTransportException('Peer placement mode order requires a positive revision');
        }

        return new static($mode, $revision, self::readAuthorityTerm($data));
    }
}
