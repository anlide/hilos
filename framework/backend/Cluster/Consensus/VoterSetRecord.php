<?php

declare(strict_types=1);

namespace Hilos\Cluster\Consensus;

use InvalidArgumentException;
use stdClass;

/**
 * The complete voter list at one term and record number.
 */
final readonly class VoterSetRecord
{
    public const string FIELD_TERM = 'term';
    public const string FIELD_NUMBER = 'number';
    public const string FIELD_VOTERS = 'voters';
    public const string FIELD_CHANGE_ID = 'changeId';
    public const int FIRST_RECORD_NUMBER = 1;

    private const array FIELDS = [self::FIELD_TERM, self::FIELD_NUMBER, self::FIELD_VOTERS, self::FIELD_CHANGE_ID];

    /**
     * @param int $term Term in which this copy was written
     * @param int $number Voter set number, carried forward when a new leader confirms the set
     * @param list<VoterPair> $voters Nonempty voter list in ascending node ID order
     * @param ?string $changeId Identity of the change, null for the first set
     * @throws InvalidArgumentException If the record or its voter list is inconsistent
     */
    public function __construct(
        public int $term,
        public int $number,
        public array $voters,
        public ?string $changeId,
    ) {
        if ($term < 0 || $number < self::FIRST_RECORD_NUMBER) {
            throw new InvalidArgumentException('Voter set term or number is out of range');
        }

        if ($number === self::FIRST_RECORD_NUMBER) {
            if ($changeId !== null) {
                throw new InvalidArgumentException('The first voter set cannot have a change ID');
            }
        } elseif ($term === 0 || $changeId === null || $changeId === '') {
            throw new InvalidArgumentException('A later voter set needs a positive term and a change ID');
        }

        if ($voters === [] || !array_is_list($voters)) {
            throw new InvalidArgumentException('A voter set must carry a nonempty list');
        }

        $previousNodeId = null;
        $fileIds = [];
        foreach ($voters as $voter) {
            if (!$voter instanceof VoterPair) {
                throw new InvalidArgumentException('A voter set can only name voter pairs');
            }
            if ($previousNodeId !== null && strcmp($previousNodeId, $voter->nodeId) >= 0) {
                throw new InvalidArgumentException('Voter node IDs must be unique and in ascending order');
            }
            if (isset($fileIds[$voter->fileId])) {
                throw new InvalidArgumentException('Voter file IDs must be unique');
            }

            $previousNodeId = $voter->nodeId;
            $fileIds[$voter->fileId] = true;
        }
    }

    /**
     * @param int $voters Size of a full voter list
     * @return int Majority of a list of that size
     */
    public static function majorityOf(int $voters): int
    {
        return intdiv($voters, 2) + 1;
    }

    /** @return int Majority of the full voter list */
    public function quorumSize(): int
    {
        return self::majorityOf(count($this->voters));
    }

    /**
     * @param mixed $value A decoded JSON record with its voter array intact
     * @return self The validated record
     * @throws InvalidArgumentException If its shape or values are invalid
     */
    public static function fromObject(mixed $value): self
    {
        if (
            !$value instanceof stdClass
            || count(get_object_vars($value)) !== count(self::FIELDS)
            || !property_exists($value, self::FIELD_CHANGE_ID)
        ) {
            throw new InvalidArgumentException('A voter set record must contain term, number, voters and changeId');
        }

        $term = $value->{self::FIELD_TERM} ?? null;
        $number = $value->{self::FIELD_NUMBER} ?? null;
        $voters = $value->{self::FIELD_VOTERS} ?? null;
        $changeId = $value->{self::FIELD_CHANGE_ID};
        if (!is_int($term) || !is_int($number) || !is_array($voters) || ($changeId !== null && !is_string($changeId))) {
            throw new InvalidArgumentException('A voter set record contains fields of the wrong type');
        }

        return new self($term, $number, array_map(VoterPair::fromObject(...), $voters), $changeId);
    }

    /**
     * @param array<string, mixed> $data Voter record decoded from the peer wire
     * @return self The validated record
     * @throws InvalidArgumentException When the wire record has an invalid shape or values
     */
    public static function fromArray(array $data): self
    {
        $voters = $data[self::FIELD_VOTERS] ?? null;
        if (is_array($voters)) {
            $data[self::FIELD_VOTERS] = array_map(
                static fn (mixed $voter): ?stdClass => is_array($voter) ? (object) $voter : null,
                $voters,
            );
        }
        return self::fromObject((object) $data);
    }

    /**
     * @return array{term: int, number: int, voters: list<array{nodeId: string, fileId: string}>, changeId: ?string} Serialized record
     */
    public function toArray(): array
    {
        return [
            self::FIELD_TERM => $this->term,
            self::FIELD_NUMBER => $this->number,
            self::FIELD_VOTERS => array_map(static fn(VoterPair $voter): array => $voter->toArray(), $this->voters),
            self::FIELD_CHANGE_ID => $this->changeId,
        ];
    }
}
