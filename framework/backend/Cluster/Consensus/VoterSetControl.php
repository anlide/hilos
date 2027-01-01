<?php

declare(strict_types=1);

namespace Hilos\Cluster\Consensus;

use Closure;
use Hilos\Cluster\Peer\DTO\PeerVoterRecordStatusDTO;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Core\Exception\LogicException;
use Hilos\HilosException;
use Hilos\Utils\Logger;
use InvalidArgumentException;
use Random\RandomException;

/**
 * VoterSetControl - the leader's command that changes the voter set by exactly one vote.
 *
 * A vote is given to a master that is ready for it, or taken from a master the record names. Only a
 * leader whose own record a majority has saved in this term makes a change, one at a time, and the
 * voter set stays as it was whenever the command is refused. The record of the change carries the
 * identifier of its command, so a repeated command is told how that change stands and starts nothing
 * twice. A change is accepted once a majority of the new voter set has answered the leader that it
 * saved the record.
 *
 * The control reads the consensus state of its master through {@see ClusterCoordinator} and leaves
 * the save, the requests and their count to it.
 *
 * Framework-first: the change on its way is the bookkeeping of one leadership inside this one
 * process - gone with it, and read by no worker and no other node - so it is not a Hilos::$rt
 * collection, which would replicate it. What must outlive the process is the record itself, and
 * that is in the voter file of each master.
 */
final class VoterSetControl
{
    /** @var ?VoterChange Change on its way, or one whose leadership ended and whose caller is still owed its answer */
    private ?VoterChange $change = null;

    /**
     * @param string $localNodeId Id of the master this control runs on
     * @param ClusterCoordinator $coordinator Consensus state of that master: its record, its term and the count of saves
     * @param ConsensusMesh $mesh Port to the master peers and their live files
     * @param Closure(): list<string> $linkedMasterIds Other masters this one holds a live pair with now, voters or not
     */
    public function __construct(
        private readonly string $localNodeId,
        private readonly ClusterCoordinator $coordinator,
        private readonly ConsensusMesh $mesh,
        private readonly Closure $linkedMasterIds,
    ) {
        $coordinator->setVoterChangeWake($this->settle(...));
    }

    /**
     * Gives a vote to a master that is ready for it.
     *
     * The leader checks the command, asks the candidate for its state with the current record, checks
     * again and only then writes the record with the exact pair the candidate has now. The candidate
     * must have saved the leader's record in the file it is linked with, and be linked to every voter
     * of that record and to every master the leader is linked to.
     *
     * The caller is told once. A refusal known at once and the answer to a repeated command are told
     * inside this call; every other answer comes on a later turn of the master. A repeat of the change
     * that is on its way is told {@see VoterChangeResult::InFlight}, while the first caller keeps
     * waiting for its own answer. The control sets no deadline: a caller that stops waiting asks
     * {@see self::read()}. A node that a failed save stops answers nobody.
     *
     * @param string $nodeId Master that is to get a vote
     * @param int $baseNumber Number of the voter set the command starts from
     * @param string $changeId Identifier of the command, the same in every repeat of it
     * @param Closure(VoterChangeOutcome): void $onOutcome Told the answer once; it must not throw
     * @throws LogicException When the identifier is empty
     * @throws RandomException When the request to the candidate cannot obtain entropy; nothing has started and the caller is not told
     */
    public function grant(string $nodeId, int $baseNumber, string $changeId, Closure $onOutcome): void
    {
        $change = $this->admit(true, $nodeId, $baseNumber, $changeId, $onOutcome);
        if ($change === null) {
            return;
        }
        try {
            $this->mesh->sendVoterRecord(
                $nodeId,
                $change->count->record,
                fn (PeerRequestOutcome $outcome) => $this->onCandidateState($change, $outcome),
            );
        } catch (RandomException $failure) {
            // No answer will come for a question that was never asked, so it holds no place.
            if ($this->change === $change) {
                $this->change = null;
            }
            throw $failure;
        }
    }

    /**
     * Takes the vote from a master the record names.
     *
     * The leader finds the pair in its own record, so the vote of a master whose file is lost can be
     * taken as well. The record is written inside this call, and its author counts its own save at
     * once. The caller is told as {@see self::grant()} tells it. A publication that fails after the
     * save throws out of this call, yet the change has started, and the caller is still told its answer.
     *
     * SCAFFOLD: no production caller yet — the command that removes a vote (HIL-2793) asks through it.
     *
     * @param string $nodeId Master whose vote is taken
     * @param int $baseNumber Number of the voter set the command starts from
     * @param string $changeId Identifier of the command, the same in every repeat of it
     * @param Closure(VoterChangeOutcome): void $onOutcome Told the answer once; it must not throw
     * @throws LogicException When the identifier is empty or the changed record cannot be authored
     * @throws HilosException When leadership, quorum or the voting fact cannot be published; the change has started
     * @throws RandomException When a publication ends a peer session and entropy is unavailable; the change has started
     */
    public function revoke(string $nodeId, int $baseNumber, string $changeId, Closure $onOutcome): void
    {
        $change = $this->admit(false, $nodeId, $baseNumber, $changeId, $onOutcome);
        if ($change !== null) {
            $this->write($change, array_values(array_filter(
                $change->count->record->voters,
                static fn (VoterPair $pair): bool => $pair->nodeId !== $nodeId,
            )));
        }
    }

    /**
     * Tells how a change stands without sending its command: it starts nothing and tells no caller.
     *
     * A command that has not chosen its number yet reads without one, and learns the current number from the
     * record of the answer. While the record of another change is written and not accepted, no voter set can be
     * named as the current one, so the reading is refused. While the candidate of another change is only being
     * asked, the accepted record still stands, and the reading is answered by it.
     *
     * @param string $changeId Identifier of the command that asked for the change
     * @param ?int $baseNumber Number of the voter set that command starts from, null while it has not chosen one
     * @return VoterChangeOutcome Accepted, in flight or not started; refused when this node does not lead, its own
     *     record is not confirmed in this term, the record of another change is not accepted yet, or the number is
     *     not the current one
     */
    public function read(string $changeId, ?int $baseNumber): VoterChangeOutcome
    {
        $count = $this->leadingCount();
        if ($count === null) {
            return new VoterChangeOutcome(VoterChangeResult::Refused, VoterChangeRefusal::NotLeader);
        }
        return $this->standing($count, $changeId, $baseNumber, false)
            ?? VoterChangeOutcome::of(VoterChangeResult::NotStarted, $count->record);
    }

    /**
     * Refuses the command, reports on the change it repeats, or takes the one place a change has.
     *
     * @param bool $grants Whether the command gives a vote, false when it takes one
     * @param string $nodeId Master whose vote changes
     * @param int $baseNumber Number of the voter set the command starts from
     * @param string $changeId Identifier of the command
     * @param Closure(VoterChangeOutcome): void $onOutcome Caller of the command
     * @return ?VoterChange Change that holds the place now, or null when the caller has been told
     * @throws LogicException When the identifier is empty
     */
    private function admit(bool $grants, string $nodeId, int $baseNumber, string $changeId, Closure $onOutcome): ?VoterChange
    {
        if ($changeId === '') {
            throw new LogicException('A change of the voter set needs the identifier of its command');
        }
        // A change of a former leadership holds no place, and its caller is answered before the next one starts.
        $this->settle();
        $count = $this->leadingCount();
        if ($count === null) {
            $onOutcome(new VoterChangeOutcome(VoterChangeResult::Refused, VoterChangeRefusal::NotLeader));
            return null;
        }
        $outcome = $this->standing($count, $changeId, $baseNumber, true);
        if ($outcome === null) {
            $refusal = $grants ? $this->grantRefusal($count->record, $nodeId) : $this->revokeRefusal($count->record, $nodeId);
            $outcome = $refusal === null ? null : VoterChangeOutcome::of(VoterChangeResult::Refused, $count->record, $refusal);
        }
        if ($outcome !== null) {
            $onOutcome($outcome);
            return null;
        }
        $this->change = new VoterChange($grants, $nodeId, $changeId, $count, $onOutcome);
        return $this->change;
    }

    /**
     * Ends the question to the candidate: checks the command again with the state it answered, and writes the record.
     *
     * A later term in the answer is adopted by the standing rule, and the change ends with this leadership.
     * An answer to a question that is over already changes nothing.
     *
     * @param VoterChange $change Change the question belongs to
     * @param PeerRequestOutcome $outcome State of the candidate, or the transport's verdict
     * @throws LogicException When the changed record cannot be authored
     * @throws HilosException When leadership, quorum or the voting fact cannot be published
     * @throws RandomException When a publication ends a peer session and entropy is unavailable
     */
    private function onCandidateState(VoterChange $change, PeerRequestOutcome $outcome): void
    {
        if ($this->change !== $change) {
            return;
        }
        $state = $outcome->reply instanceof PeerVoterRecordStatusDTO ? $outcome->reply : null;
        if ($state !== null && $state->term > $this->coordinator->voterSetTermFloor()) {
            $this->coordinator->noteTermSeen($state->term, $change->nodeId);
        }
        if ($this->leadingCount() !== $change->count) {
            $this->end($change, new VoterChangeOutcome(VoterChangeResult::Refused, VoterChangeRefusal::NotLeader));
            return;
        }
        $record = $change->count->record;
        $refusal = $this->grantRefusal($record, $change->nodeId);
        $unlinked = [];
        if ($refusal === null) {
            $ready = $state !== null && $state->confirms($record) && $state->fileId === $this->mesh->liveMasterFileId($change->nodeId)
                && !array_any($record->voters, static fn (VoterPair $pair): bool => $pair->fileId === $state->fileId);
            $unlinked = $ready ? $this->unlinked($record, $change->nodeId, $state->linkedMasters) : [];
            $refusal = match (true) {
                !$ready => VoterChangeRefusal::CandidateNotReady,
                $unlinked !== [] => VoterChangeRefusal::CandidateNotLinked,
                default => null,
            };
        }
        if ($refusal !== null) {
            $this->end($change, VoterChangeOutcome::of(VoterChangeResult::Refused, $record, $refusal, $unlinked));
            return;
        }
        try {
            $voters = [...$record->voters, new VoterPair($change->nodeId, $state->fileId)];
        } catch (InvalidArgumentException $failure) {
            throw new LogicException('Could not name the pair of the candidate', previous: $failure);
        }
        usort($voters, static fn (VoterPair $one, VoterPair $other): int => strcmp($one->nodeId, $other->nodeId));
        $this->write($change, $voters);
    }

    /**
     * Writes the record of the change in the term of the leader's record, with the next number, and
     * asks the masters of the former and of the new voter set to save it.
     *
     * The change has started once the record is on disk, and the log says so before the publication,
     * which can end the leadership or fail. A failed save starts nothing.
     *
     * @param VoterChange $change Change that passed every check
     * @param list<VoterPair> $voters New voter set, in ascending order of the names
     * @throws LogicException When the changed record cannot be authored
     * @throws HilosException When leadership, quorum or the voting fact cannot be published; the change has started
     * @throws RandomException When a publication ends a peer session and entropy is unavailable; the change has started
     */
    private function write(VoterChange $change, array $voters): void
    {
        $base = $change->count->record;
        try {
            $record = new VoterSetRecord($base->term, $base->number + 1, $voters, $change->changeId);
        } catch (InvalidArgumentException $failure) {
            throw new LogicException('Could not author the changed voter record', previous: $failure);
        }
        $recipients = array_values(array_unique([...array_column($base->voters, 'nodeId'), ...array_column($voters, 'nodeId')]));
        $change->count = new VoterRecordConfirmation($record, $recipients);
        $change->written = true;
        $this->coordinator->authorVoterRecord($change->count, static function () use ($change, $record): void {
            $what = $change->grants ? 'gives a vote to' : 'takes the vote from';
            Logger::info("Voter set: change '{$change->changeId}' started: set {$record->number} {$what} node '{$change->nodeId}'"
                . " (quorum {$record->quorumSize()})");
        });
    }

    /**
     * Tells the caller of the change on its way how it ended, once that is known: a majority saved its
     * record, or the leadership it belongs to is over. The coordinator cues this outside any transition.
     */
    private function settle(): void
    {
        $change = $this->change;
        if ($change === null) {
            return;
        }
        if ($this->coordinator->voterSetFailed()) {
            // The node stops after a failed save, and nobody is left to answer.
            $this->change = null;
            return;
        }
        $record = $change->count->record;
        if ($this->coordinator->recordConfirmation() !== $change->count) {
            if (!$change->written) {
                $this->end($change, new VoterChangeOutcome(VoterChangeResult::Refused, VoterChangeRefusal::NotLeader));
                return;
            }
            Logger::info("Voter set: change '{$change->changeId}' interrupted: set {$record->number}"
                . " (quorum {$record->quorumSize()}) is left to the next leader");
            $this->end($change, new VoterChangeOutcome(VoterChangeResult::Unknown));
        } elseif ($change->written && $change->count->isAccepted()) {
            Logger::info("Voter set: change '{$change->changeId}' accepted: set {$record->number} (quorum {$record->quorumSize()})");
            $this->end($change, VoterChangeOutcome::of(VoterChangeResult::Accepted, $record));
        }
    }

    /**
     * @param VoterChange $change Change on its way
     * @param VoterChangeOutcome $outcome Terminal answer its caller is owed
     */
    private function end(VoterChange $change, VoterChangeOutcome $outcome): void
    {
        // The place is free first: the caller may send its next command from inside the answer.
        $this->change = null;
        ($change->onOutcome)($outcome);
    }

    /** @return ?VoterRecordConfirmation Count of the record this node leads with now, null while it does not lead with a live majority */
    private function leadingCount(): ?VoterRecordConfirmation
    {
        $count = $this->coordinator->recordConfirmation();
        return $count !== null && $this->coordinator->ownsVoterRecord($count->record) ? $count : null;
    }

    /**
     * What this leader tells of a change before anything new could start: whether its own record is
     * confirmed, then the change its record carries or the one on its way, then the number.
     *
     * @param VoterRecordConfirmation $count Count of the record this node leads with now
     * @param string $changeId Identifier of the command
     * @param ?int $baseNumber Number of the voter set the command starts from, null when it has chosen none
     * @param bool $starting Whether the caller wants to start the change, which another one on its way forbids
     *     from its first question on; a reading is refused only while the record of that other one is not accepted
     * @return ?VoterChangeOutcome Answer, or null when the record does not carry the change and the number is the
     *     current one or is not chosen
     */
    private function standing(VoterRecordConfirmation $count, string $changeId, ?int $baseNumber, bool $starting): ?VoterChangeOutcome
    {
        $record = $count->record;
        $change = $this->change?->count === $count ? $this->change : null;
        // Without a change of its own, an open count is still the one this leader started when it won the term.
        if ($change === null && !$count->isAccepted()) {
            return VoterChangeOutcome::of(VoterChangeResult::Refused, $record, VoterChangeRefusal::LeaderUnconfirmed);
        }
        if ($record->changeId === $changeId) {
            return VoterChangeOutcome::of($count->isAccepted() ? VoterChangeResult::Accepted : VoterChangeResult::InFlight, $record);
        }
        if ($change?->changeId === $changeId) {
            return VoterChangeOutcome::of(VoterChangeResult::InFlight, $record);
        }
        $refusal = match (true) {
            $change !== null && ($starting || !$count->isAccepted()) => VoterChangeRefusal::ChangeInFlight,
            $baseNumber !== null && $baseNumber !== $record->number => VoterChangeRefusal::StaleNumber,
            default => null,
        };
        return $refusal === null ? null : VoterChangeOutcome::of(VoterChangeResult::Refused, $record, $refusal);
    }

    /**
     * @param VoterSetRecord $record Record this node leads with
     * @param string $nodeId Master that is to get a vote
     * @return ?VoterChangeRefusal Why the vote cannot be given by what the leader sees itself, or null
     */
    private function grantRefusal(VoterSetRecord $record, string $nodeId): ?VoterChangeRefusal
    {
        $pair = self::pairOf($record, $nodeId);
        $liveFileId = $this->mesh->liveMasterFileId($nodeId);
        if ($pair !== null) {
            return match (true) {
                $nodeId === $this->localNodeId, $liveFileId === $pair->fileId => VoterChangeRefusal::AlreadyVoter,
                $liveFileId === null => VoterChangeRefusal::VoterUnavailable,
                default => VoterChangeRefusal::VoterFileReplaced,
            };
        }
        $linked = $liveFileId !== null;
        // A candidate without a live pair is left out of the count: its own refusal comes next.
        $live = $this->livePairs($record->voters) + ($linked ? 1 : 0);
        return match (true) {
            $live < VoterSetRecord::majorityOf(count($record->voters) + 1) => VoterChangeRefusal::NoMajority,
            !$linked => VoterChangeRefusal::CandidateNotReady,
            default => null,
        };
    }

    /**
     * @param VoterSetRecord $record Record this node leads with
     * @param string $nodeId Master whose vote is taken
     * @return ?VoterChangeRefusal Why the vote cannot be taken, or null
     */
    private function revokeRefusal(VoterSetRecord $record, string $nodeId): ?VoterChangeRefusal
    {
        $pair = self::pairOf($record, $nodeId);
        $kept = array_filter($record->voters, static fn (VoterPair $other): bool => $other !== $pair);
        return match (true) {
            $pair === null => VoterChangeRefusal::NotVoter,
            $kept === [] => VoterChangeRefusal::LastVote,
            $nodeId === $this->localNodeId => VoterChangeRefusal::ActingLeader,
            $this->livePairs($kept) < VoterSetRecord::majorityOf(count($kept)) => VoterChangeRefusal::NoMajority,
            default => null,
        };
    }

    /**
     * @param VoterSetRecord $record Record this node leads with
     * @param string $nodeId Candidate for a vote
     * @param list<string> $linkedMasters Masters the candidate says it holds a live pair with
     * @return list<string> Voters of the record, on a link or not and the leader among them, and masters linked
     *     to this leader that the candidate misses, in ascending order
     */
    private function unlinked(VoterSetRecord $record, string $nodeId, array $linkedMasters): array
    {
        $owed = array_diff([...array_column($record->voters, 'nodeId'), ...($this->linkedMasterIds)()], [$nodeId]);
        $unlinked = array_values(array_unique(array_diff($owed, $linkedMasters)));
        sort($unlinked, SORT_STRING);
        return $unlinked;
    }

    /**
     * @param array<array-key, VoterPair> $voters Pairs of a voter set that names the leader's own pair exactly
     * @return int How many of them are the leader's own or the live file of a linked master
     */
    private function livePairs(array $voters): int
    {
        return count(array_filter($voters, fn (VoterPair $pair): bool =>
            $pair->nodeId === $this->localNodeId || $this->mesh->liveMasterFileId($pair->nodeId) === $pair->fileId));
    }

    /**
     * @param VoterSetRecord $record Voter record
     * @param string $nodeId Master to look up by name
     * @return ?VoterPair Pair the record holds under that name, whatever its file
     */
    private static function pairOf(VoterSetRecord $record, string $nodeId): ?VoterPair
    {
        return array_find($record->voters, static fn (VoterPair $pair): bool => $pair->nodeId === $nodeId);
    }
}
