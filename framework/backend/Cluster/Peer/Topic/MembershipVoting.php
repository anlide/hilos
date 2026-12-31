<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\BaseDTO;
use Hilos\Cluster\Consensus\LocalVoterSet;
use Hilos\Cluster\Consensus\VoterPair;
use Hilos\Cluster\Consensus\VoterSetRecord;
use Hilos\Cluster\Consensus\VoterSetState;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\NodeRole;
use Hilos\Core\Exception\InvalidFormatException;
use InvalidArgumentException;

/** A master's own file identity and the voter state it can attest to. */
final class MembershipVoting extends BaseDTO
{
    public const string FIELD_FILE_ID = VoterPair::FIELD_FILE_ID;
    public const string FIELD_INITIAL_VOTERS = 'initialVoters';
    public const string FIELD_STATE = 'state';
    public const string FIELD_INITIAL_PAIRS = 'initialPairs';
    public const string FIELD_RECORD = VoterSetState::FIELD_RECORD;
    public const string FIELD_QUORUM_SIZE = 'quorumSize';

    public const string STATE_EMPTY = 'empty';
    public const string STATE_INITIAL = 'initial';
    public const string STATE_ACTIVE = 'active';
    public const string STATE_CONFLICT = 'conflict';

    private const array FIELDS = [
        self::FIELD_FILE_ID, self::FIELD_INITIAL_VOTERS, self::FIELD_STATE, self::FIELD_INITIAL_PAIRS,
        self::FIELD_RECORD, self::FIELD_QUORUM_SIZE,
    ];

    /**
     * @param string $fileId Sender's own file identity, minted before its first save
     * @param list<string> $initialVoters Configured names for first assembly
     * @param string $state Progress of the sender's saved state or a local conflict
     * @param ?list<VoterPair> $initialPairs Comparison evidence from a saved term-zero record
     * @param ?VoterSetRecord $record Transferable record with a positive author term
     * @param ?int $quorumSize Majority of the full saved voter list, absent before a save
     */
    private function __construct(
        public readonly string $fileId,
        public readonly array $initialVoters,
        public readonly string $state,
        public readonly ?array $initialPairs,
        public readonly ?VoterSetRecord $record,
        public readonly ?int $quorumSize,
    ) {
    }

    /**
     * @param LocalVoterSet $local Local identity and last confirmed snapshot
     * @param list<string> $initialVoters Configured names for first assembly
     * @param bool $conflict Whether a conflict blocks local participation
     * @return self The fact the local master can publish
     */
    public static function fromLocal(LocalVoterSet $local, array $initialVoters, bool $conflict = false): self
    {
        sort($initialVoters, SORT_STRING);
        $saved = $local->state();
        $record = $saved?->record;

        return new self(
            $local->fileId,
            $initialVoters,
            self::stateOf($saved, $conflict),
            $record?->term === 0 ? $record->voters : null,
            $record?->term > 0 ? $record : null,
            $record?->quorumSize(),
        );
    }

    /**
     * @internal Shared by the advertised voting fact and the local command inspection.
     * @param ?VoterSetState $saved Last confirmed local snapshot, if any
     * @param bool $conflict Whether a conflict blocks local participation
     * @return string Progress of the saved state or the local conflict
     */
    public static function stateOf(?VoterSetState $saved, bool $conflict): string
    {
        return match (true) {
            $conflict => self::STATE_CONFLICT,
            $saved === null => self::STATE_EMPTY,
            $saved->currentTerm === 0 => self::STATE_INITIAL,
            default => self::STATE_ACTIVE,
        };
    }

    /**
     * @param array<string, mixed> $data Own voter fact from a master
     * @return static Validated voting fact
     * @throws PeerTransportException When the shape or the combination of fields is inconsistent
     */
    public static function fromArray(array $data): static
    {
        try {
            if (count($data) !== count(self::FIELDS)) {
                throw new PeerTransportException('Membership voting requires six fields');
            }
            $fileId = self::requireString($data, self::FIELD_FILE_ID);
            VoterPair::validateFileId($fileId);
            $initialVoters = self::requireArray($data, self::FIELD_INITIAL_VOTERS);
            if (!array_is_list($initialVoters) || $initialVoters === []
                || array_any($initialVoters, static fn (mixed $name): bool => !is_string($name) || trim($name) !== $name || $name === '')
                || count(array_unique($initialVoters)) !== count($initialVoters)) {
                throw new PeerTransportException('Membership voting needs distinct initial voter names');
            }
            $state = self::requireString($data, self::FIELD_STATE);
            $initial = self::requireNullableArray($data, self::FIELD_INITIAL_PAIRS);
            $record = self::requireNullableArray($data, self::FIELD_RECORD);
            if ($initial !== null && $record !== null) {
                throw new PeerTransportException('Membership voting cannot carry two records');
            }
            $initialRecord = $initial === null ? null : new VoterSetRecord(
                0, VoterSetRecord::FIRST_RECORD_NUMBER, array_map(VoterPair::fromArray(...), $initial), null,
            );
            $initialPairs = $initialRecord?->voters;
            $record = $record === null ? null : VoterSetRecord::fromArray($record);
            $voters = $initialPairs ?? $record?->voters;
            $valid = match ($state) {
                self::STATE_EMPTY => $voters === null,
                self::STATE_INITIAL => $initialPairs !== null,
                self::STATE_ACTIVE => $voters !== null,
                self::STATE_CONFLICT => true,
                default => false,
            };
            if (!$valid || $record?->term === 0) {
                throw new PeerTransportException('Membership voting state does not match its saved record');
            }

            $quorumSize = self::requireNullableInt($data, self::FIELD_QUORUM_SIZE);
            if ($quorumSize !== ($record ?? $initialRecord)?->quorumSize()) {
                throw new PeerTransportException('Membership voting quorum does not match the saved voter list');
            }

            return new static($fileId, $initialVoters, $state, $initialPairs, $record, $quorumSize);
        } catch (InvalidFormatException | InvalidArgumentException $failure) {
            throw new PeerTransportException($failure->getMessage(), previous: $failure);
        }
    }

    /**
     * @param NodeRole $role Authenticated source role
     * @param ?self $voting Voting field supplied by that source
     * @throws PeerTransportException When the field disagrees with the source role
     */
    public static function requireRole(NodeRole $role, ?self $voting): void
    {
        if (($role === NodeRole::Master) !== ($voting !== null)) {
            throw new PeerTransportException('Membership voting requires an object for a master and null for a slave');
        }
    }

    /** @return array<string, mixed> Sender's voting fact without its current term or its vote */
    public function toArray(): array
    {
        return [
            self::FIELD_FILE_ID => $this->fileId,
            self::FIELD_INITIAL_VOTERS => $this->initialVoters,
            self::FIELD_STATE => $this->state,
            self::FIELD_INITIAL_PAIRS => $this->initialPairs === null
                ? null : array_map(static fn (VoterPair $pair): array => $pair->toArray(), $this->initialPairs),
            self::FIELD_RECORD => $this->record?->toArray(),
            self::FIELD_QUORUM_SIZE => $this->quorumSize,
        ];
    }
}
