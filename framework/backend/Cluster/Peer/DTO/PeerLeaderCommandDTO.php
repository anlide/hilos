<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerOrderGroup;
use Hilos\Constants\CliCommands;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;

/** Operator's placement command addressed to the leader in a specific term. */
final class PeerLeaderCommandDTO extends PeerDTO
{
    public const string MESSAGE_TYPE = 'peer_leader_command';
    public const string FIELD_COMMAND = 'command';
    public const string FIELD_NODE_ID = 'nodeId';
    public const string FIELD_AUTHORITY_TERM = PeerDTO::FIELD_AUTHORITY_TERM;

    /**
     * @param string $nodeId Exact id of the node whose placement mode is requested to change
     * @param int $authorityTerm Leadership term the caller addresses
     * @throws PeerTransportException When the node id is empty
     */
    public function __construct(public readonly string $nodeId, public readonly int $authorityTerm)
    {
        if ($nodeId === '') {
            throw new PeerTransportException('Peer leader command requires a nonempty nodeId');
        }
    }

    /** @return string Message type */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    /** @return PeerFrameDelivery Delivery of the operator's request to the leader */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(DeliveryClass::Request, PeerLane::Control, afterWrites: false, orderGroups: [PeerOrderGroup::Placement]);
    }

    /** @return array<string, mixed> Command payload before adding the request envelope */
    public function toArray(): array
    {
        return [
            self::TYPE => self::MESSAGE_TYPE,
            self::FIELD_COMMAND => CliCommands::CLUSTER_CORDON,
            self::FIELD_NODE_ID => $this->nodeId,
            self::FIELD_AUTHORITY_TERM => $this->authorityTerm,
        ];
    }

    /**
     * Reads the command identity shared by the request and its nested reply.
     *
     * @param array<string, mixed> Payload carrying the command identity
     * @return static Restored command
     * @throws PeerTransportException When the command, node id or term is missing or invalid
     */
    public static function fromArray(array $data): static
    {
        try {
            if (self::requireString($data, self::FIELD_COMMAND) !== CliCommands::CLUSTER_CORDON) {
                throw new PeerTransportException('Unknown peer leader command');
            }
            $nodeId = self::requireString($data, self::FIELD_NODE_ID);
        } catch (InvalidFormatException $exception) {
            throw new PeerTransportException('Peer leader command is malformed', previous: $exception);
        }

        return new static($nodeId, self::readAuthorityTerm($data));
    }
}
