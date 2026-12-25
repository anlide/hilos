<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;

/**
 * Consensus frame a master sends back to a candidate in reply to a request-vote.
 *
 * Carries the answering master's current term, whether it granted its vote, and its
 * node id so the candidate can count distinct grants toward a majority. A master
 * without a vote answers too, and always refuses. A reply whose term is newer than
 * the candidate's makes the candidate step down.
 */
final class PeerVoteReplyDTO extends PeerDTO
{
    /** @var string Wire message type for the vote-reply frame */
    public const string MESSAGE_TYPE = 'peer_vote_reply';

    /** @var string Payload key: current term of the answering master */
    public const string FIELD_TERM = 'term';

    /** @var string Payload key: whether the vote was granted */
    public const string FIELD_VOTE_GRANTED = 'voteGranted';

    /** @var string Payload key: node id of the answering master, with a vote or without */
    public const string FIELD_VOTER_ID = 'voterId';

    /**
     * @param int $term Current term of the answering master
     * @param bool $voteGranted Whether that master granted its vote; always false from a master without one
     * @param string $voterId Node id of the answering master, with a vote or without
     */
    public function __construct(
        public readonly int $term,
        public readonly bool $voteGranted,
        public readonly string $voterId,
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
     * @return PeerFrameDelivery Delivery of the vote reply frame
     */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(DeliveryClass::Unguaranteed, PeerLane::Control, afterWrites: false, orderGroups: []);
    }

    /**
     * Serializes the vote-reply frame to its wire array.
     *
     * @return array<string, mixed> Frame payload
     */
    public function toArray(): array
    {
        return [
            self::TYPE => self::MESSAGE_TYPE,
            self::FIELD_TERM => $this->term,
            self::FIELD_VOTE_GRANTED => $this->voteGranted,
            self::FIELD_VOTER_ID => $this->voterId,
        ];
    }

    /**
     * Restores a vote-reply frame from its wire array.
     *
     * The grant is required, and that is the whole point of reading it as a
     * boolean: a reply that lost the field used to arrive as a refusal, so a vote
     * the voter did give was counted as one it withheld and an elected leader
     * could fail to see its own majority. The term is required for the same
     * reason. The refusal is re-thrown as the exception {@see PeerLink} drops the
     * link on, and a blank id stays a check of its own.
     *
     * @param array<string, mixed> $data Frame payload
     * @return static Restored frame
     * @throws PeerTransportException When the term, the grant or the voter id is missing
     */
    public static function fromArray(array $data): static
    {
        try {
            $term = self::requireInt($data, self::FIELD_TERM);
            $voteGranted = self::requireBool($data, self::FIELD_VOTE_GRANTED);
            $voterId = trim(self::requireString($data, self::FIELD_VOTER_ID));
        } catch (InvalidFormatException $exception) {
            throw new PeerTransportException(
                'Peer vote-reply frame is malformed: ' . $exception->getMessage(),
                0,
                $exception,
            );
        }

        if ($voterId === '') {
            throw new PeerTransportException('Peer vote-reply frame is missing the voter id');
        }

        return new static(
            term: $term,
            voteGranted: $voteGranted,
            voterId: $voterId,
        );
    }
}
