<?php

declare(strict_types=1);

namespace Hilos\Cluster\Consensus;

/**
 * Answer of the leader about one change of the voter set, true at the moment it was given.
 *
 * The record is the one the answering leader lives by, so a refusal names the voter set and the
 * number a new command starts from. That record is not always accepted yet: a leader that is not
 * confirmed in its term, a change in flight and a refusal because of another change can name one that
 * the next leader cancels. A node that does not lead, or that lost its leadership with the change
 * unfinished, names no record: the voter set is not known from there.
 */
final readonly class VoterChangeOutcome
{
    /**
     * @param VoterChangeResult $result What the leader tells of the change
     * @param ?VoterChangeRefusal $refusal Why it refused, null unless the result is a refusal
     * @param ?VoterSetRecord $record Record of the answering leader, null when it does not lead or the outcome is unknown
     * @param ?int $quorumSize Majority threshold of that record, null together with it
     * @param list<string> $unlinked Masters the candidate is not linked to, in ascending order; empty unless that is the refusal
     */
    public function __construct(
        public VoterChangeResult $result,
        public ?VoterChangeRefusal $refusal = null,
        public ?VoterSetRecord $record = null,
        public ?int $quorumSize = null,
        public array $unlinked = [],
    ) {
    }

    /**
     * @param VoterChangeResult $result What the leader tells of the change
     * @param VoterSetRecord $record Record the answering leader lives by
     * @param ?VoterChangeRefusal $refusal Why it refused, null unless the result is a refusal
     * @param list<string> $unlinked Masters the candidate is not linked to, in ascending order
     * @return self Answer that names the record and its majority threshold
     */
    public static function of(
        VoterChangeResult $result, VoterSetRecord $record, ?VoterChangeRefusal $refusal = null, array $unlinked = [],
    ): self {
        return new self($result, $refusal, $record, $record->quorumSize(), $unlinked);
    }
}
