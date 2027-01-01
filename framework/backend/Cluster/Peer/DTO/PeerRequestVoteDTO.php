<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Consensus\VoterSetRecord;
use Hilos\Cluster\Consensus\VoteStage;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;
use InvalidArgumentException;

/**
 * Consensus frame a master broadcasts to the voters of its record before and during its election.
 *
 * Names what is asked for ({@see VoteStage}), the term of the election, the master
 * asking and the voter record it stands on. A poll names the term the master would
 * open; the other stages name the one it has saved. The recipient decides by that
 * record: it must be at least as new as the recipient's own and name the exact pairs
 * of both. There is no other recency check — this raft-like consensus keeps
 * leader-election and anti-split-brain only, without a replicated log.
 */
final class PeerRequestVoteDTO extends PeerDTO
{
    /** @var string Wire message type for the request-vote frame */
    public const string MESSAGE_TYPE = 'peer_request_vote';

    /** @var string Payload key: election term asked about */
    public const string FIELD_TERM = 'term';

    /** @var string Payload key: candidate node id */
    public const string FIELD_CANDIDATE_ID = 'candidateId';

    /** @var string Payload key: what the candidate asks for */
    public const string FIELD_STAGE = 'stage';

    /** @var string Payload key: voter record the attempt started with */
    public const string FIELD_RECORD = 'record';

    /**
     * @param int $term Term the candidate would open in a poll, or has opened at the other stages
     * @param string $candidateId Candidate node id requesting the vote
     * @param VoteStage $stage What the candidate asks for
     * @param VoterSetRecord $record Voter record the attempt started with; its author term is 0 before the first election is won
     */
    public function __construct(
        public readonly int $term,
        public readonly string $candidateId,
        public readonly VoteStage $stage,
        public readonly VoterSetRecord $record,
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
     * @return PeerFrameDelivery Delivery of the request vote frame
     */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(DeliveryClass::Unguaranteed, PeerLane::Control, afterWrites: false, orderGroups: []);
    }

    /**
     * Serializes the request-vote frame to its wire array.
     *
     * @return array<string, mixed> Frame payload
     */
    public function toArray(): array
    {
        return [
            self::TYPE => self::MESSAGE_TYPE,
            self::FIELD_TERM => $this->term,
            self::FIELD_CANDIDATE_ID => $this->candidateId,
            self::FIELD_STAGE => $this->stage->value,
            self::FIELD_RECORD => $this->record->toArray(),
        ];
    }

    /**
     * Restores a request-vote frame from its wire array.
     *
     * The term is required rather than defaulted: it is what the vote is decided
     * by, and a missing one read as 0 would solicit votes for an election nobody
     * is holding. The refusal is re-thrown as the exception {@see PeerLink} drops
     * the link on, and a blank id stays a check of its own.
     *
     * @param array<string, mixed> $data Frame payload
     * @return static Restored frame
     * @throws PeerTransportException When a field is missing, the stage is unknown or the record is inconsistent
     */
    public static function fromArray(array $data): static
    {
        try {
            $term = self::requireInt($data, self::FIELD_TERM);
            $candidateId = trim(self::requireString($data, self::FIELD_CANDIDATE_ID));
            $stage = VoteStage::tryFrom(self::requireString($data, self::FIELD_STAGE))
                ?? throw new PeerTransportException('Peer request-vote frame names an unknown stage');
            $record = VoterSetRecord::fromArray(self::requireArray($data, self::FIELD_RECORD));
        } catch (InvalidFormatException | InvalidArgumentException $exception) {
            throw new PeerTransportException(
                'Peer request-vote frame is malformed: ' . $exception->getMessage(),
                0,
                $exception,
            );
        }

        if ($candidateId === '') {
            throw new PeerTransportException('Peer request-vote frame is missing the candidate id');
        }

        return new static(
            term: $term,
            candidateId: $candidateId,
            stage: $stage,
            record: $record,
        );
    }
}
