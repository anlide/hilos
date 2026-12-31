<?php

declare(strict_types=1);

namespace Hilos\Cluster\Consensus;

use InvalidArgumentException;
use stdClass;

/**
 * A master's local election state and the last record it saved.
 */
final readonly class VoterSetState
{
    public const string FIELD_VERSION = 'version';
    public const string FIELD_CURRENT_TERM = 'currentTerm';
    public const string FIELD_VOTED_FOR = 'votedFor';
    public const string FIELD_RECORD = 'record';

    private const array FIELDS = [
        self::FIELD_VERSION,
        VoterPair::FIELD_FILE_ID,
        self::FIELD_CURRENT_TERM,
        self::FIELD_VOTED_FOR,
        self::FIELD_RECORD,
    ];

    /**
     * The local identity and the saved vote may each be outside the current voter list.
     *
     * @param string $fileId Identity of this master's file
     * @param int $currentTerm Latest term saved by this master
     * @param ?VoterPair $votedFor Candidate given this master's vote in the current term
     * @param VoterSetRecord $record Last saved voter set
     * @throws InvalidArgumentException If the file identity, term or vote is inconsistent
     */
    public function __construct(
        public string $fileId,
        public int $currentTerm,
        public ?VoterPair $votedFor,
        public VoterSetRecord $record,
    ) {
        VoterPair::validateFileId($fileId);

        if ($currentTerm < $record->term) {
            throw new InvalidArgumentException('The current term precedes the saved voter set term');
        }
        if ($currentTerm === 0 && $votedFor !== null) {
            throw new InvalidArgumentException('Term zero cannot carry a vote');
        }
    }

    /**
     * @param mixed $value The state decoded as JSON objects and arrays
     * @return self The validated state
     * @throws InvalidArgumentException If the file version, shape or values are invalid
     */
    public static function fromObject(mixed $value): self
    {
        if (
            !$value instanceof stdClass
            || count(get_object_vars($value)) !== count(self::FIELDS)
            || !property_exists($value, self::FIELD_VOTED_FOR)
        ) {
            throw new InvalidArgumentException('The voter set state must contain version, fileId, currentTerm, votedFor and record');
        }

        if (($value->{self::FIELD_VERSION} ?? null) !== VoterSetStore::FORMAT_VERSION) {
            throw new InvalidArgumentException('Unsupported voter set state version');
        }

        $fileId = $value->{VoterPair::FIELD_FILE_ID} ?? null;
        $currentTerm = $value->{self::FIELD_CURRENT_TERM} ?? null;
        if (!is_string($fileId) || !is_int($currentTerm)) {
            throw new InvalidArgumentException('The voter set state needs a string file ID and an integer current term');
        }

        $vote = $value->{self::FIELD_VOTED_FOR};

        return new self(
            $fileId,
            $currentTerm,
            $vote === null ? null : VoterPair::fromObject($vote),
            VoterSetRecord::fromObject($value->{self::FIELD_RECORD} ?? null),
        );
    }

    /**
     * @return array<string, mixed> Complete versioned file body
     */
    public function toArray(): array
    {
        return [
            self::FIELD_VERSION => VoterSetStore::FORMAT_VERSION,
            VoterPair::FIELD_FILE_ID => $this->fileId,
            self::FIELD_CURRENT_TERM => $this->currentTerm,
            self::FIELD_VOTED_FOR => $this->votedFor?->toArray(),
            self::FIELD_RECORD => $this->record->toArray(),
        ];
    }
}
