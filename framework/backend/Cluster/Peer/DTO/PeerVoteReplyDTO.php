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

/**
 * Consensus frame a master sends back to a candidate in reply to a request-vote.
 *
 * Carries the latest term the answering master knows, whether it consents, and its node
 * id so the candidate can count distinct grants toward a majority. The stage, the term and
 * the record version of the request come back unchanged and bind the reply to the one
 * attempt it answers. Consent to a poll is a readiness to vote and commits nobody;
 * at the other stages it is a saved vote. A reply whose term is newer than the
 * candidate's makes the candidate adopt that term.
 */
final class PeerVoteReplyDTO extends PeerDTO
{
    /** @var string Wire message type for the vote-reply frame */
    public const string MESSAGE_TYPE = 'peer_vote_reply';

    /** @var string Payload key: latest term known to the answering master */
    public const string FIELD_TERM = 'term';

    /** @var string Payload key: whether the master consents to what was asked */
    public const string FIELD_VOTE_GRANTED = 'voteGranted';

    /** @var string Payload key: node id of the answering master */
    public const string FIELD_VOTER_ID = 'voterId';

    /** @var string Payload key: stage of the request answered */
    public const string FIELD_STAGE = 'stage';

    /** @var string Payload key: term of the request answered */
    public const string FIELD_ASKED_TERM = 'askedTerm';

    /** @var string Payload key: author term of the record in the request answered */
    public const string FIELD_RECORD_TERM = 'recordTerm';

    /** @var string Payload key: number of the record in the request answered */
    public const string FIELD_RECORD_NUMBER = 'recordNumber';

    /**
     * @param int $term Latest term known to the answering master, which a poll leaves where it was
     * @param bool $voteGranted Whether that master consents to what the request asked for
     * @param string $voterId Node id of the answering master
     * @param VoteStage $stage Stage of the request answered
     * @param int $askedTerm Term of the request answered
     * @param int $recordTerm Author term of the record in the request answered
     * @param int $recordNumber Number of the record in the request answered
     */
    public function __construct(
        public readonly int $term,
        public readonly bool $voteGranted,
        public readonly string $voterId,
        public readonly VoteStage $stage,
        public readonly int $askedTerm,
        public readonly int $recordTerm,
        public readonly int $recordNumber,
    ) {
    }

    /**
     * @param PeerRequestVoteDTO $request Request being answered
     * @param int $term Latest term known to the answering master
     * @param bool $voteGranted Whether that master consents
     * @param string $voterId Node id of the answering master
     * @return static Reply bound to that request
     */
    public static function to(PeerRequestVoteDTO $request, int $term, bool $voteGranted, string $voterId): static
    {
        return new static(
            $term, $voteGranted, $voterId, $request->stage, $request->term, $request->record->term, $request->record->number,
        );
    }

    /**
     * @param PeerRequestVoteDTO $request Request whose answers are being counted
     * @return bool Whether this reply answers exactly that attempt: its stage, its term and its record
     */
    public function answers(PeerRequestVoteDTO $request): bool
    {
        return $this->stage === $request->stage && $this->askedTerm === $request->term
            && $this->recordTerm === $request->record->term && $this->recordNumber === $request->record->number;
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
            self::FIELD_STAGE => $this->stage->value,
            self::FIELD_ASKED_TERM => $this->askedTerm,
            self::FIELD_RECORD_TERM => $this->recordTerm,
            self::FIELD_RECORD_NUMBER => $this->recordNumber,
        ];
    }

    /**
     * Restores a vote-reply frame from its wire array.
     *
     * The grant is required, and that is the whole point of reading it as a
     * boolean: a reply that lost the field used to arrive as a refusal, so a vote
     * the voter did give was counted as one it withheld and an elected leader
     * could fail to see its own majority. The term is required for the same
     * reason, and so are the four fields that name the attempt: without them a
     * grant could be counted for a campaign it was not given to. The refusal is
     * re-thrown as the exception {@see PeerLink} drops the link on, and a blank
     * id stays a check of its own.
     *
     * @param array<string, mixed> $data Frame payload
     * @return static Restored frame
     * @throws PeerTransportException When a field is missing, the stage is unknown or the record version is out of range
     */
    public static function fromArray(array $data): static
    {
        try {
            $term = self::requireInt($data, self::FIELD_TERM);
            $voteGranted = self::requireBool($data, self::FIELD_VOTE_GRANTED);
            $voterId = trim(self::requireString($data, self::FIELD_VOTER_ID));
            $stage = VoteStage::tryFrom(self::requireString($data, self::FIELD_STAGE))
                ?? throw new PeerTransportException('Peer vote-reply frame names an unknown stage');
            $askedTerm = self::requireInt($data, self::FIELD_ASKED_TERM);
            $recordTerm = self::requireInt($data, self::FIELD_RECORD_TERM);
            $recordNumber = self::requireInt($data, self::FIELD_RECORD_NUMBER);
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
        if ($recordTerm < 0 || $recordNumber < VoterSetRecord::FIRST_RECORD_NUMBER) {
            throw new PeerTransportException('Peer vote-reply frame names an impossible record version');
        }

        return new static(
            term: $term,
            voteGranted: $voteGranted,
            voterId: $voterId,
            stage: $stage,
            askedTerm: $askedTerm,
            recordTerm: $recordTerm,
            recordNumber: $recordNumber,
        );
    }
}
