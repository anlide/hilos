<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Consensus\VoterPair;
use Hilos\Cluster\Consensus\VoterSetRecord;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;
use InvalidArgumentException;

/**
 * What a master has on disk after it handled a {@see PeerVoterRecordDTO}.
 *
 * The master states its facts and the leader judges them: an answer is a "saved" only for the
 * record and the term it names ({@see self::confirms()}).
 */
final class PeerVoterRecordStatusDTO extends PeerDTO
{
    public const string MESSAGE_TYPE = 'peer_voter_record_status';
    public const string FIELD_FILE_ID = VoterPair::FIELD_FILE_ID;
    public const string FIELD_TERM = 'term';
    public const string FIELD_RECORD_TERM = 'recordTerm';
    public const string FIELD_RECORD_NUMBER = 'recordNumber';
    public const string FIELD_LINKED_MASTERS = 'linkedMasters';

    /**
     * @param string $fileId Identity of the answering master's own file
     * @param int $term Latest term that master knows
     * @param int $recordTerm Author term of its saved record, 0 before the first election is won
     * @param int $recordNumber Number of its saved record, 0 while it has saved none
     * @param list<string> $linkedMasters Other masters it has a live pair with, voters or not, in ascending order
     */
    public function __construct(
        public readonly string $fileId,
        public readonly int $term,
        public readonly int $recordTerm,
        public readonly int $recordNumber,
        public readonly array $linkedMasters,
    ) {
    }

    /**
     * @param string $fileId Identity of the answering master's own file
     * @param int $term Latest term that master knows
     * @param ?VoterSetRecord $saved Record on its disk, if it has saved one
     * @param list<string> $linkedMasters Other masters it has a live pair with, in ascending order
     * @return static Answer naming that record
     */
    public static function of(string $fileId, int $term, ?VoterSetRecord $saved, array $linkedMasters): static
    {
        return new static($fileId, $term, $saved?->term ?? 0, $saved?->number ?? 0, $linkedMasters);
    }

    /**
     * @param VoterSetRecord $record Record a leader wrote in its own term
     * @return bool Whether the master has exactly that record on disk and has not moved to a later term
     */
    public function confirms(VoterSetRecord $record): bool
    {
        return $this->term === $record->term && $this->recordTerm === $record->term && $this->recordNumber === $record->number;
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
     * @return PeerFrameDelivery Delivery of the voter record answer
     */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(DeliveryClass::Request, PeerLane::Control, afterWrites: false, orderGroups: []);
    }

    /**
     * Serializes the voter record answer to its wire array.
     *
     * @return array<string, mixed> Frame payload
     */
    public function toArray(): array
    {
        return [
            self::TYPE => self::MESSAGE_TYPE,
            self::FIELD_FILE_ID => $this->fileId,
            self::FIELD_TERM => $this->term,
            self::FIELD_RECORD_TERM => $this->recordTerm,
            self::FIELD_RECORD_NUMBER => $this->recordNumber,
            self::FIELD_LINKED_MASTERS => $this->linkedMasters,
        ];
    }

    /**
     * Restores a voter record answer from its wire array.
     *
     * @param array<string, mixed> $data Frame payload
     * @return static Restored frame
     * @throws PeerTransportException When a field is missing, the record version is impossible or the masters are not an ordered list
     */
    public static function fromArray(array $data): static
    {
        try {
            $fileId = self::requireString($data, self::FIELD_FILE_ID);
            VoterPair::validateFileId($fileId);
            $term = self::requireInt($data, self::FIELD_TERM);
            $recordTerm = self::requireInt($data, self::FIELD_RECORD_TERM);
            $recordNumber = self::requireInt($data, self::FIELD_RECORD_NUMBER);
            $linkedMasters = self::requireArray($data, self::FIELD_LINKED_MASTERS);
        } catch (InvalidFormatException | InvalidArgumentException $exception) {
            throw new PeerTransportException('Peer voter record status is malformed: ' . $exception->getMessage(), previous: $exception);
        }
        if ($recordTerm < 0 || $recordTerm > $term || $recordNumber < 0 || ($recordNumber === 0 && $recordTerm > 0)) {
            throw new PeerTransportException('Peer voter record status names an impossible record version');
        }
        if (array_any($linkedMasters, static fn (mixed $nodeId): bool => !is_string($nodeId) || $nodeId === '')) {
            throw new PeerTransportException('Peer voter record status names a linked master without an id');
        }
        $ordered = array_unique($linkedMasters);
        sort($ordered, SORT_STRING);
        if ($ordered !== $linkedMasters) {
            throw new PeerTransportException('Peer voter record status must list the linked masters once each in ascending order');
        }

        return new static($fileId, $term, $recordTerm, $recordNumber, $linkedMasters);
    }
}
