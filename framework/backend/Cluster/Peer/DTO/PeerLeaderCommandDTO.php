<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\ClusterCommandConstants;
use Hilos\Cluster\ClusterLeaderCommands;
use Hilos\Cluster\Consensus\VoterSetRecord;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerOrderGroup;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;

/** Operator's cordon, uncordon, join or vote request addressed to the leader in a specific term. */
final class PeerLeaderCommandDTO extends PeerDTO
{
    public const string MESSAGE_TYPE = 'peer_leader_command';
    public const string FIELD_COMMAND = CommandConstants::FIELD_COMMAND;
    public const string FIELD_NODE_ID = CommandConstants::FIELD_NODE_ID;
    public const string FIELD_AUTHORITY_TERM = PeerDTO::FIELD_AUTHORITY_TERM;
    public const string FIELD_CANCEL_DRAIN = ClusterCommandConstants::FIELD_CANCEL_DRAIN;
    public const string FIELD_VOTER_SET_NUMBER = ClusterCommandConstants::FIELD_VOTER_SET_NUMBER;
    public const string FIELD_CHANGE_ID = ClusterCommandConstants::FIELD_CHANGE_ID;

    /**
     * @param string $nodeId Exact id of the target node
     * @param int $authorityTerm Leadership term the caller addresses
     * @param string $command Operator command to run on the leader
     * @param ?bool $cancelDrain Consent of an uncordon to end a drain, null for every other command
     * @param ?int $voterSetNumber Number of the voter set a change starts from; null for a status request that has
     *     chosen none, and for every command that is not about a vote
     * @param ?string $changeId Identifier of the change a vote command is about, null for every other command
     * @throws PeerTransportException When the node id is empty, the command is unsupported, or the consent, the number
     *     or the identifier does not belong to it
     */
    public function __construct(
        public readonly string $nodeId,
        public readonly int $authorityTerm,
        public readonly string $command = CliCommands::CLUSTER_CORDON,
        public readonly ?bool $cancelDrain = null,
        public readonly ?int $voterSetNumber = null,
        public readonly ?string $changeId = null,
    ) {
        if (!in_array($command, ClusterLeaderCommands::COMMANDS, true)) {
            throw new PeerTransportException('Unknown peer leader command');
        }
        if (($command === CliCommands::CLUSTER_UNCORDON) !== ($cancelDrain !== null)) {
            throw new PeerTransportException('An uncordon states its consent to end a drain, and no other command does');
        }
        if (in_array($command, ClusterLeaderCommands::VOTE_COMMANDS, true) !== ($changeId !== null) || $changeId === '') {
            throw new PeerTransportException('A vote command names its change, and no other command does');
        }
        $numbered = $voterSetNumber === null
            ? $changeId === null || $command === ClusterCommandConstants::VOTE_STATUS_COMMAND
            : $changeId !== null && $voterSetNumber >= VoterSetRecord::FIRST_RECORD_NUMBER;
        if (!$numbered) {
            throw new PeerTransportException('A change of a vote names the voter set number it starts from, and only a vote command carries one');
        }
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
        $fields = [
            self::TYPE => self::MESSAGE_TYPE,
            self::FIELD_COMMAND => $this->command,
            self::FIELD_NODE_ID => $this->nodeId,
            self::FIELD_AUTHORITY_TERM => $this->authorityTerm,
        ];
        if ($this->changeId !== null) {
            return $fields + [self::FIELD_VOTER_SET_NUMBER => $this->voterSetNumber, self::FIELD_CHANGE_ID => $this->changeId];
        }
        return $this->cancelDrain === null ? $fields : $fields + [self::FIELD_CANCEL_DRAIN => $this->cancelDrain];
    }

    /**
     * Reads the command identity shared by the request and its nested reply.
     *
     * @param array<string, mixed> $data Payload carrying the command identity
     * @return static Restored command
     * @throws PeerTransportException When the command, node id, term, consent, voter set number or change identifier is
     *     missing, invalid or out of place
     */
    public static function fromArray(array $data): static
    {
        // Either key of a change brings both: a number that is not chosen is said by null, never by a missing key.
        $votes = array_key_exists(self::FIELD_VOTER_SET_NUMBER, $data) || array_key_exists(self::FIELD_CHANGE_ID, $data);
        try {
            return new static(
                self::requireString($data, self::FIELD_NODE_ID),
                self::readAuthorityTerm($data),
                self::requireString($data, self::FIELD_COMMAND),
                array_key_exists(self::FIELD_CANCEL_DRAIN, $data) ? self::requireBool($data, self::FIELD_CANCEL_DRAIN) : null,
                $votes ? self::requireNullableInt($data, self::FIELD_VOTER_SET_NUMBER) : null,
                $votes ? self::requireString($data, self::FIELD_CHANGE_ID) : null,
            );
        } catch (InvalidFormatException $exception) {
            throw new PeerTransportException('Peer leader command is malformed', previous: $exception);
        }
    }
}
