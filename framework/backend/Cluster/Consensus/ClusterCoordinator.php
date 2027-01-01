<?php

declare(strict_types=1);

namespace Hilos\Cluster\Consensus;

use Closure;
use Hilos\Cluster\Exception\ClusterException;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\EventLoop\ReadyWork;
use Hilos\Core\Exception\LogicException;
use WeakReference;
use Hilos\Cluster\Leadership;
use Hilos\Cluster\LeadershipObserver;
use Hilos\Cluster\Peer\DTO\PeerHeartbeatDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestVoteDTO;
use Hilos\Cluster\Peer\DTO\PeerVoteReplyDTO;
use Hilos\Cluster\Peer\DTO\PeerVoterRecordStatusDTO;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Topic\MembershipVoting;
use Hilos\Constants\TimeConstants;
use Hilos\Environment\Exception\EnvException;
use Hilos\Fs\Exception\FileMoveException;
use Hilos\Fs\Exception\FileWriteException;
use Hilos\HilosException;
use Hilos\Utils\Logger;
use InvalidArgumentException;
use Random\RandomException;
use Throwable;

/**
 * Leader election over the last saved voter record, with a randomized deadline
 * for each follower and a live majority required for candidacy and leadership.
 * A follower whose deadline expires first polls the voters and opens a term only
 * once a majority would vote for it, so a master that merely lost its own link to
 * a working leader disturbs nobody.
 *
 * The daemon master owns the state machine and its durable votes. Native
 * deadlines cue guarded work; accepted direct sessions supply the peers' file
 * identities. Leadership and quorum transitions reach the project through
 * {@see LeadershipObserver}.
 *
 * Framework-first: the state of an election and of a poll - the role, the attempt with the answers
 * to it, the timers and the leader this node follows - is the memory of this one process, and no
 * other node reads it. It is not in Hilos::$rt: a runtime collection has one owner in the cluster
 * that writes it for all, and it takes no part in elections. What must outlive the process, the
 * term, the vote and the record, is in the voter file.
 */
final class ClusterCoordinator implements Leadership, ConsensusInspection
{
    /** @var ClusterConsensusConfig Captured consensus configuration for the local node */
    private ClusterConsensusConfig $config;

    /** @var ConsensusMesh Outbound port to the master peers and their liveness */
    private ConsensusMesh $mesh;

    /** @var LeadershipObserver Sink for the four leadership/quorum transitions */
    private LeadershipObserver $observer;

    /** @var ConsensusRole Current consensus role of the local node */
    private ConsensusRole $role = ConsensusRole::Follower;

    /** Retired local leadership whose synchronous loss observer has yet to run. */
    private ?int $pendingLeadershipLossTerm = null;

    /** @var int Current election term, restored before serving peers */
    private int $currentTerm = 0;

    /** @var ?string Node id this node currently recognises as leader, or null when none */
    private ?string $currentLeaderId = null;

    /** @var ?string Former leader whose session may still end and expire the election timer */
    private ?string $unreachableLeaderId = null;

    /** @var ?string Leader whose open WebSocket this node last heard about */
    private ?string $webSocketOpenLeaderId = null;

    /** @var bool Whether this node has opened its WebSocket; never reset after opening */
    private bool $webSocketOpen = false;

    /** @var float Process-clock seconds after which a follower or candidate polls the voters, and a named successor campaigns */
    private float $electionDeadline = 0.0;

    /** @var float Process-clock seconds after which a leader sends its next heartbeat */
    private float $heartbeatDueAt = 0.0;

    /** @var int Heartbeats this node has sent as a leader, in every term it led */
    private int $heartbeatsSent = 0;

    /** @var array<string, ?Closure(): bool> Current grants by voter, with a session check for wire replies */
    private array $votesReceived = [];

    /** @var ?PeerRequestVoteDTO Request whose replies are counted, a follower's poll or a candidate's campaign */
    private ?PeerRequestVoteDTO $attempt = null;

    /** @var ?VoterRecordConfirmation Masters that saved the record of this leadership, null while this node does not lead */
    private ?VoterRecordConfirmation $confirmation = null;

    /** @var array<string, ?Closure(): bool> Consents to the running poll by voter; they are no votes and never decide leadership */
    private array $pollConsents = [];

    /** @var ?string Why the running poll started, carried into the campaign it permits */
    private ?string $pollReason = null;

    /** @var bool Whether the log already tells of the polls since the last accepted heartbeat or campaign */
    private bool $pollReported = false;

    /** @var array<string, string> Reason last written to the log for refusing a poll, by candidate */
    private array $reportedPollRefusals = [];

    /** @var bool Whether the leaving leader named this node and the campaign it asked for has yet to start */
    private bool $handoverNamed = false;

    /** @var float Process-clock seconds of the last heartbeat accepted from the current leader */
    private float $leaderHeardAt = 0.0;

    /** @var float Process-clock seconds of the last role portion, the clock of a coordinator driven by tick() alone */
    private float $observedAt = 0.0;

    /** @var bool Last computed quorum state, used to fire quorum transitions on the edge */
    private bool $lastQuorum = false;

    /** Identifies the current quorum edge across reentrant transition observers. */
    private int $quorumRevision = 0;

    /** @var int Live pairs of the saved set at the last count */
    private int $lastOnlineMasterCount = 0;

    /** @var bool Whether the election timer should be refreshed on the next tick */
    private bool $deferElectionReset = true;

    /** @var ?string Why the next poll or a named successor's campaign starts, left by whoever forced the timer; null when nobody did */
    private ?string $pendingElectionReason = null;

    /** Local notification only; the daemon evaluates its gate in its own guarded portion. */
    private ?Closure $readinessWake = null;

    /** Independent process-local cue for effective leader, term and quorum changes. */
    private ?Closure $epochWake = null;

    /** Cue of the voter set control: a role portion ended, or a master was counted as having saved the record. */
    private ?Closure $voterChangeWake = null;

    private int $epochRevision = 0;

    private ?EventLoop $eventLoop = null;

    private ?EventLoopTimer $roleTimer = null;

    private ?ReadyWork $roleWork = null;

    private int $bindingGeneration = 0;

    private bool $roleReady = true;

    private bool $membershipDirty = true;

    /** The first failed publication permanently closes this process's participation. */
    private bool $voterSetFailed = false;

    private bool $voterSetConflicted = false;

    private bool $voterElectionsObserved = false;

    private bool $firstAssemblyComplete = false;

    private int $voterSetTermFloor = 0;

    private ?string $voterSetWait = null;

    /**
     * @param ClusterConsensusConfig $config Consensus configuration for the local node
     * @param ConsensusMesh $mesh Outbound port to the master peers and their liveness
     * @param LeadershipObserver $observer Sink for the leadership and quorum transitions
     * @param LocalVoterSet $localVoterSet File identity and snapshot prepared before bind
     * @param Closure(HilosException): void $stopAfterVoterSetFailure Requests the daemon's failed departure
     */
    public function __construct(
        ClusterConsensusConfig $config,
        ConsensusMesh $mesh,
        LeadershipObserver $observer,
        private readonly LocalVoterSet $localVoterSet,
        private readonly Closure $stopAfterVoterSetFailure,
    ) {
        $this->config = $config;
        $this->mesh = $mesh;
        $this->observer = $observer;
        $this->voterSetTermFloor = $localVoterSet->state()?->currentTerm ?? 0;
        $this->currentTerm = $this->voterSetTermFloor;
        $this->voterElectionsObserved = $this->voterSetTermFloor > 0;
    }

    /**
     * Publishes before the caller can apply a transition. The caller must check
     * voterSetFailed() before continuing with any effect that depends on the save.
     *
     * @internal
     * @param int $term Current term to save
     * @param ?VoterPair $vote Vote to save in this term
     * @param VoterSetRecord $record Voter record to save
     * @param ?Closure(string, string, Closure): mixed $run Replacement filesystem operation runner for tests
     */
    public function persistVoterSet(int $term, ?VoterPair $vote, VoterSetRecord $record, ?Closure $run = null): void
    {
        if ($this->voterSetFailed) {
            return;
        }
        try {
            $this->localVoterSet->save($term, $vote, $record, $run);
        } catch (FileWriteException | FileMoveException | EnvException | InvalidArgumentException $failure) {
            $this->voterSetFailed = true;
            $this->role = ConsensusRole::Follower;
            $this->pendingLeadershipLossTerm = null;
            $this->currentLeaderId = null;
            $this->lastQuorum = false;
            $this->lastOnlineMasterCount = 0;
            $this->votesReceived = [];
            $this->confirmation = null;
            $this->roleReady = false;
            ++$this->epochRevision;

            try {
                ($this->stopAfterVoterSetFailure)($failure instanceof HilosException
                    ? $failure : new LogicException('Invalid voter set publication', previous: $failure));
            } finally {
                $this->detachEventLoop();
            }
        }
    }

    /** @return bool Whether a publication failed and this master can no longer participate */
    public function voterSetFailed(): bool
    {
        return $this->voterSetFailed;
    }

    /**
     * Reconciles the local file using facts of accepted direct sessions. A worker can name a term floor.
     *
     * @internal
     * @param array<string, list<MembershipVoting>> $peers Separate usable handshake and topic facts from each master
     * @param int $knownTerm Highest usable handshake term, including terms remembered by workers
     * @param Closure(bool): void $publish Publishes the confirmed snapshot or the local conflict
     * @param ?Closure(string, string, Closure): mixed $run Replacement filesystem operation runner for tests
     * @throws InvalidArgumentException When an observation cannot form a consistent snapshot
     * @throws HilosException When leadership, quorum or the voting fact cannot be published
     * @throws RandomException When a publication ends a peer session and entropy is unavailable
     */
    public function reconcileVoterSet(array $peers, int $knownTerm, Closure $publish, ?Closure $run = null): void
    {
        if ($this->voterSetFailed || $this->voterSetConflicted) {
            return;
        }

        $saved = $this->localVoterSet->state();
        $record = $this->newestVoterRecord($saved?->record, $peers);
        if ($this->voterSetConflicted) {
            $publish(true);
            return;
        }
        $term = max($this->voterSetTermFloor, $saved?->currentTerm ?? 0, $knownTerm, $record?->term ?? 0);
        if ($record !== null && ($saved?->currentTerm > 0 || $record->term > 0)) {
            $this->adoptVoterRecord($term, $record, 'voter set reconciliation', $publish, $run);
            return;
        }

        $this->voterSetTermFloor = $term;
        if ($this->voterElectionsObserved || !in_array($this->config->selfNodeId, $this->config->masterSet, true)) {
            $this->noteMembershipChanged();
            $this->reportVoterSetWait($saved === null ? 'waiting for a voter record with a positive author term' : null);
            return;
        }

        $assembly = VoterAssembly::inspect(
            $this->config->selfNodeId,
            MembershipVoting::fromLocal($this->localVoterSet, $this->config->masterSet),
            $peers,
        );
        if ($assembly->mismatched !== []) {
            $this->conflictVoterSet('first assembly disagrees at masters ' . implode(', ', $assembly->mismatched));
            $publish(true);
            return;
        }
        $this->firstAssemblyComplete = false;
        if ($assembly->record === null) {
            $this->noteMembershipChanged();
            $this->reportVoterSetWait('first assembly is waiting for direct links to ' . implode(', ', $assembly->missing));
            return;
        }

        if ($saved === null) {
            $this->persistVoterSet(0, null, $assembly->record, $run);
            if ($this->voterSetFailed()) {
                return;
            }
        }
        $unsaved = array_diff($assembly->unsaved, [$this->config->selfNodeId]);
        $this->firstAssemblyComplete = $unsaved === [];
        $this->noteMembershipChanged();
        $this->reportVoterSetWait($unsaved === [] ? null : 'first assembly is waiting for saved records from ' . implode(', ', $unsaved));
        if ($saved === null && !$this->voterSetFailed && !$this->voterSetConflicted) {
            $publish(false);
        }
    }

    /**
     * The sender need not be the leader known here: its first heartbeat may still be on the way.
     *
     * @param string $leaderId Direct master that asks to save its record
     * @param VoterSetRecord $record Record it wrote in its own term
     * @return bool Whether this master can save records and that one names the live pair of its author
     */
    public function acceptsVoterRecord(string $leaderId, VoterSetRecord $record): bool
    {
        return !$this->voterSetFailed && !$this->voterSetConflicted && $this->pairIn($record, $leaderId) !== null;
    }

    /**
     * Saves the record a leader asks to confirm. Afterwards the caller answers with what is on disk,
     * unless the save failed or the record conflicts with the saved one.
     *
     * Only a newer record is written, by the same path as one brought by catch-up, and a vote of this
     * term outlives it. Exactly the saved record needs no second write. An older one, or any record
     * while this master knows a later term, changes nothing. A master without a vote saves it too.
     *
     * @param string $leaderId Direct master whose record passed {@see self::acceptsVoterRecord()}
     * @param VoterSetRecord $record Record it wrote in its own term
     * @param Closure(bool): void $publish Publishes the confirmed snapshot or the local conflict
     * @throws HilosException When leadership, quorum or the voting fact cannot be published
     * @throws RandomException When a publication ends a peer session and entropy is unavailable
     */
    public function onVoterRecord(string $leaderId, VoterSetRecord $record, Closure $publish): void
    {
        $saved = $this->voterRecord();
        if ($record->term < $this->voterSetTermFloor
            || ($saved !== null && [$record->term, $record->number] < [$saved->term, $saved->number])) {
            return;
        }
        if ($saved === null || [$record->term, $record->number] > [$saved->term, $saved->number]) {
            $this->adoptVoterRecord($record->term, $record, "the record of node '{$leaderId}'", $publish);
        } elseif ($record->toArray() !== $saved->toArray()) {
            $this->conflictVoterSet(self::disagreement($this->config->selfNodeId, $leaderId, $record));
            $publish(true);
        }
    }

    /**
     * @param list<string> $linkedMasters Other masters with a live pair here, in ascending order
     * @return PeerVoterRecordStatusDTO What this master has on disk and the latest term it knows
     */
    public function voterRecordStatus(array $linkedMasters): PeerVoterRecordStatusDTO
    {
        return PeerVoterRecordStatusDTO::of($this->localVoterSet->fileId, $this->voterSetTermFloor, $this->voterRecord(), $linkedMasters);
    }

    /**
     * @return bool Whether a file is ready past the first-assembly barrier and local participation is permitted
     */
    public function voterSetReady(): bool
    {
        return !$this->voterSetFailed && !$this->voterSetConflicted
            && ($this->firstAssemblyComplete || ($this->voterElectionsObserved && $this->localVoterSet->state() !== null));
    }

    /**
     * @return int Highest observed term, including terms kept in memory during assembly
     */
    public function voterSetTermFloor(): int
    {
        return $this->voterSetTermFloor;
    }

    /** @return bool Whether a conflicting observation permanently closed participation */
    public function voterSetConflicted(): bool
    {
        return $this->voterSetConflicted;
    }

    /** @return ?VoterSetRecord Last confirmed local record, including before the initial barrier */
    public function voterRecord(): ?VoterSetRecord
    {
        return $this->localVoterSet->state()?->record;
    }

    /** @return string Local voting state, with conflict taking precedence over the saved state */
    public function votingState(): string
    {
        return MembershipVoting::stateOf($this->localVoterSet->state(), $this->voterSetConflicted);
    }

    /** @return ?string Reason local participation is unavailable, or null once it is ready */
    public function voterSetWait(): ?string
    {
        return match (true) {
            $this->voterSetFailed => 'voter set publication failed',
            $this->voterSetConflicted => $this->voterSetWait,
            !$this->voterSetReady() => $this->voterSetWait ?? 'waiting for the initial voter set',
            !$this->hasVote() => 'the local file is outside the saved voter set',
            !$this->hasQuorum() => 'waiting for a live voter quorum',
            default => null,
        };
    }

    /**
     * Equal-version disagreements are evaluated before any of the competing records can be saved.
     *
     * @param ?VoterSetRecord $saved Last locally confirmed record
     * @param array<string, list<MembershipVoting>> $peers Observations from current direct masters
     * @return ?VoterSetRecord Newest record including the local one, or null if absent or conflicted
     */
    private function newestVoterRecord(?VoterSetRecord $saved, array $peers): ?VoterSetRecord
    {
        $newest = $saved;
        $seen = [];
        if ($saved !== null) {
            $seen[$saved->term][$saved->number] = [$this->config->selfNodeId, $saved];
        }
        foreach ($peers as $nodeId => $reports) {
            foreach ($reports as $report) {
                $record = $report->record;
                $this->voterElectionsObserved = $this->voterElectionsObserved
                    || $report->state === MembershipVoting::STATE_ACTIVE || $record !== null;
                if ($record === null || ($saved !== null && [$record->term, $record->number] < [$saved->term, $saved->number])) {
                    continue;
                }
                [$source, $other] = $seen[$record->term][$record->number] ?? [$nodeId, $record];
                if ($record->toArray() !== $other->toArray()) {
                    $this->conflictVoterSet(self::disagreement($source, $nodeId, $record));
                    return null;
                }
                $seen[$record->term][$record->number] = [$source, $other];
                if ($newest === null || [$record->term, $record->number] > [$newest->term, $newest->number]) {
                    $newest = $record;
                }
            }
        }
        return $newest;
    }

    /**
     * Saves the term with the record, unless both are on disk already, and only then lives by them.
     *
     * @param int $term Highest term known here, at least the author term of the record
     * @param VoterSetRecord $record The saved record or a newer one
     * @param string $source Origin of the term for diagnostics
     * @param Closure(bool): void $publish Publishes the confirmed snapshot
     * @param ?Closure(string, string, Closure): mixed $run Replacement filesystem operation runner for tests
     * @throws HilosException When leadership, quorum or the voting fact cannot be published
     * @throws RandomException When a publication ends a peer session and entropy is unavailable
     */
    private function adoptVoterRecord(int $term, VoterSetRecord $record, string $source, Closure $publish, ?Closure $run = null): void
    {
        $saved = $this->localVoterSet->state();
        $vote = $saved?->currentTerm === $term ? $saved->votedFor : null;
        if ($saved?->record !== $record || $saved?->currentTerm !== $term) {
            $this->persistVoterSet($term, $vote, $record, $run);
            if ($this->voterSetFailed()) {
                return;
            }
        }
        $this->voterSetTermFloor = $term;
        $this->voterElectionsObserved = true;
        $this->reportVoterSetWait(null);
        $failure = null;
        try {
            if ($term > $this->currentTerm) {
                $this->applySavedTerm($term, $source, reconcileQuorum: true);
            } else {
                $this->refreshQuorum(true, recordChanged: $saved?->record !== $record);
            }
        } catch (Throwable $failure) {
            // The saved voting fact still needs publication.
        }
        if ($saved !== $this->localVoterSet->state() && !$this->voterSetFailed && !$this->voterSetConflicted
            && $this->voterRecord() === $record) {
            self::attemptTransitionDuty($failure, static fn () => $publish(false));
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param string $source Master that reported the version first, or this one
     * @param string $nodeId Master whose record has other contents
     * @param VoterSetRecord $record Version at which they disagree
     * @return string Reason of the conflict
     */
    private static function disagreement(string $source, string $nodeId, VoterSetRecord $record): string
    {
        return "masters {$source} and {$nodeId} disagree at term {$record->term}, set {$record->number}";
    }

    /** @param string $reason Cluster participants or record version that disagree */
    private function conflictVoterSet(string $reason): void
    {
        $this->voterSetConflicted = true;
        $this->voterSetWait = $reason;
        $this->noteMembershipChanged();
        Logger::error("Voter set conflict: {$reason}");
    }

    /** @param ?string $reason Current reason for waiting, absent when progress is possible */
    private function reportVoterSetWait(?string $reason): void
    {
        if ($this->voterSetFailed || $this->voterSetConflicted || $this->voterSetWait === $reason) {
            return;
        }
        $this->voterSetWait = $reason;
        if ($reason !== null) {
            Logger::info("Voter set: {$reason}");
        }
    }

    /**
     * @return bool True when the local node currently holds cluster leadership
     */
    public function amLeader(): bool
    {
        return $this->role === ConsensusRole::Leader && $this->hasQuorum() && $this->hasVote()
            && ($this->votesReceived === [] || $this->hasElectionMajority());
    }

    /**
     * @return ?string Node id of the current leader, or null when none is known
     */
    public function leaderId(): ?string
    {
        $leader = $this->currentLeaderId;
        if ($leader === null || !$this->voterSetReady() || ($this->role === ConsensusRole::Leader && !$this->amLeader())) {
            return null;
        }
        return $this->membershipDirty && !$this->isVoter($leader) ? null : $leader;
    }

    /**
     * @return bool True when the current remote leader reported its WebSocket open
     */
    public function leaderWebSocketOpen(): bool
    {
        return $this->role !== ConsensusRole::Leader
            && $this->leaderId() !== null
            && $this->webSocketOpenLeaderId === $this->currentLeaderId;
    }

    /**
     * @param ?Closure(): void $wake Local readiness fact sink, null to release its binding
     */
    public function setReadinessWake(?Closure $wake): void
    {
        $this->readinessWake = $wake;
        if (!$this->voterSetFailed) {
            $this->readinessWake?->__invoke();
        }
    }

    /**
     * Supplies one initial fact; later callbacks only cue guarded work, never deliver it.
     * This binding survives the separate startup readiness binding's departure.
     *
     * @param Closure(): void $wake Process-local epoch fact sink
     */
    public function setEpochWake(Closure $wake): void
    {
        $this->epochWake = $wake;
        if (!$this->voterSetFailed) {
            $wake();
        }
    }

    /**
     * @param Closure(): void $wake Exact binding to release, leaving a replacement intact
     */
    public function removeEpochWake(Closure $wake): void
    {
        if ($this->epochWake === $wake) {
            $this->epochWake = null;
        }
    }

    /** @return int Effective tuple changes, including availability lost and regained between guarded portions */
    public function epochRevision(): int
    {
        return $this->epochRevision;
    }

    /** Records the local WebSocket opening for every later leader heartbeat. */
    public function noteWebSocketOpen(): void
    {
        $this->webSocketOpen = true;
    }

    /**
     * @return bool Whether the saved set has a live quorum, including a writer closing within the current turn
     */
    public function hasQuorum(): bool
    {
        return $this->lastQuorum && $this->voterSetReady()
            && (!$this->membershipDirty || count($this->liveVoterIds()) >= $this->quorumSize());
    }

    /**
     * @return int Current saved election term
     */
    public function term(): int
    {
        return $this->currentTerm;
    }

    /**
     * Counts the heartbeats of this node as a leader, so that a caller can tell a heartbeat sent after a
     * moment it remembers: a master follows a leader, and takes its orders, only once it heard one.
     *
     * @return int Heartbeats sent so far, in every term this node led
     */
    public function heartbeatsSent(): int
    {
        return $this->heartbeatsSent;
    }

    /**
     * @return ConsensusRole Current consensus role of the local node
     */
    public function consensusRole(): ConsensusRole
    {
        return $this->role;
    }

    /** @return ?int Live saved pairs at the last count, absent until participation is possible */
    public function onlineMasterCount(): ?int
    {
        return $this->voterSetReady() ? $this->lastOnlineMasterCount : null;
    }

    /** @return ?int Size of the saved set, absent until participation is possible */
    public function masterSetSize(): ?int
    {
        return $this->voterSetReady() ? count($this->localVoterSet->state()->record->voters) : null;
    }

    /** @return ?int Majority of the full saved set, absent until participation is possible */
    public function quorumSize(): ?int
    {
        return $this->voterSetReady() ? $this->voterRecord()->quorumSize() : null;
    }

    /**
     * @param string $nodeId Name to check against first-assembly configuration
     * @return bool Whether the initial list names the node
     */
    public function isInitialVoter(string $nodeId): bool
    {
        return $this->config->isInitialVoter($nodeId);
    }

    /** @return bool Whether this master's own file holds a vote */
    public function hasVote(): bool
    {
        return $this->isVoter($this->config->selfNodeId);
    }

    /**
     * @param string $nodeId Local or directly observed master
     * @return bool Whether the saved set names that master's live pair
     */
    public function isVoter(string $nodeId): bool
    {
        return $this->voterPair($nodeId) !== null;
    }

    /**
     * @param PeerRequestVoteDTO $request Request waiting for transport admission
     * @return bool Whether its replies would still be counted: the same poll or campaign runs over a live quorum
     */
    public function ownsVoteRequest(PeerRequestVoteDTO $request): bool
    {
        return $request === $this->runningAttempt() && $this->hasQuorum() && $this->hasVote();
    }

    /**
     * Consent depends on the candidate's record alone, so a master outside its own record may send one.
     *
     * @param PeerVoteReplyDTO $reply Reply waiting for transport admission
     * @return bool Whether it still tells the latest term known here and its stage can be answered
     */
    public function ownsVoteReply(PeerVoteReplyDTO $reply): bool
    {
        return $reply->term === $this->voterSetTermFloor && $this->canAnswer($reply->stage);
    }

    /**
     * @param VoterSetRecord $record Record waiting for transport admission
     * @return bool Whether this node still leads with exactly that record, in the term that wrote it
     */
    public function ownsVoterRecord(VoterSetRecord $record): bool
    {
        return $record === $this->confirmation?->record && $record === $this->voterRecord()
            && $record->term === $this->currentTerm && $this->amLeader();
    }

    /** @return list<string> Voters that told this leader they saved its record, itself included; empty while it does not lead */
    public function confirmedVoterIds(): array
    {
        return $this->confirmation !== null && $this->ownsVoterRecord($this->confirmation->record)
            ? $this->confirmation->savedVoterIds() : [];
    }

    /**
     * One leadership has one count at a time, and a role that ends drops it: the same object read
     * again means that the leadership went on and its record did not change.
     *
     * @internal For {@see VoterSetControl}
     * @return ?VoterRecordConfirmation Count of the record of this leadership, null while this node holds no leader role
     */
    public function recordConfirmation(): ?VoterRecordConfirmation
    {
        return $this->confirmation;
    }

    /**
     * The cue comes at the end of every role portion and after each master counted as having saved the
     * record, never from inside a role transition or a save.
     *
     * @internal For {@see VoterSetControl}
     * @param ?Closure(): void $wake Sink of the cue, null to release its binding
     */
    public function setVoterChangeWake(?Closure $wake): void
    {
        $this->voterChangeWake = $wake;
    }

    /**
     * Saves a record this leader changed by one vote and makes its count the count of this leadership.
     *
     * The order is that of a win: the save, the voting fact, the live count. This leader lives by the
     * record as soon as it is saved, so its threshold moves before any other master has the record.
     * Its own save is counted when the record names its pair, and the next heartbeat carries the
     * first requests. A failed save stops the node. A publication or a count that ends the leadership
     * drops the count with it, which the caller reads from {@see self::recordConfirmation()}. An
     * exception of either finds the record saved, and a publication that throws leaves no live count
     * of the former voter set behind.
     *
     * @internal For {@see VoterSetControl}, which has checked that the change is allowed
     * @param VoterRecordConfirmation $confirmation Count of the changed record, which carries the current term
     * @param Closure(): void $onSaved Told once the record is on disk, before a publication can fail or end the leadership
     * @throws LogicException When this node does not lead with its current record in the term of the changed one
     * @throws HilosException When leadership, quorum or the voting fact cannot be published
     * @throws RandomException When a publication ends a peer session and entropy is unavailable
     */
    public function authorVoterRecord(VoterRecordConfirmation $confirmation, Closure $onSaved): void
    {
        if ($this->confirmation === null || !$this->ownsVoterRecord($this->confirmation->record)
            || $confirmation->record->term !== $this->currentTerm) {
            throw new LogicException('Only the leader of the current term changes its voter record');
        }
        $this->persistVoterSet($this->currentTerm, $this->localVoterSet->state()->votedFor, $confirmation->record);
        if ($this->voterSetFailed) {
            return;
        }
        if ($this->pairIn($confirmation->record, $this->config->selfNodeId) !== null) {
            $confirmation->noteSaved($this->config->selfNodeId, $this->localVoterSet->fileId);
        }
        $this->confirmation = $confirmation;
        $this->heartbeatDueAt = 0.0;
        $this->markRoleReady();
        $onSaved();
        $failure = null;
        self::attemptTransitionDuty($failure, $this->mesh->publishLocalVoting(...));
        if (!$this->voterSetFailed) {
            self::attemptTransitionDuty($failure, fn () => $this->refreshQuorum(true));
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param string $nodeId Local or directly observed master
     * @return ?VoterPair Its exact pair if eligible in the saved set
     */
    private function voterPair(string $nodeId): ?VoterPair
    {
        return $this->voterSetReady() ? $this->pairIn($this->voterRecord(), $nodeId) : null;
    }

    /**
     * @param VoterSetRecord $record Local record or the one a candidate stands on
     * @param string $nodeId Local or directly observed master
     * @return ?VoterPair The pair of its live file if that record names it
     */
    private function pairIn(VoterSetRecord $record, string $nodeId): ?VoterPair
    {
        $fileId = $nodeId === $this->config->selfNodeId ? $this->localVoterSet->fileId : $this->mesh->liveMasterFileId($nodeId);
        return array_find($record->voters, static fn (VoterPair $pair): bool => $pair->nodeId === $nodeId && $pair->fileId === $fileId);
    }

    /**
     * Native callbacks only cue this owner; the peer server dispatches under its guard.
     * Rebinding retains the original role deadline and any unfinished reset.
     *
     * @param EventLoop $loop Master's existing native base
     */
    public function attachEventLoop(EventLoop $loop): void
    {
        if ($this->voterSetFailed || $this->eventLoop === $loop) {
            return;
        }
        $this->detachEventLoop();
        $this->eventLoop = $loop;
        $generation = $this->bindingGeneration;
        $owner = WeakReference::create($this);
        $cue = static function () use ($owner, $generation): void {
            $coordinator = $owner->get();
            if ($coordinator !== null && !$coordinator->voterSetFailed && $coordinator->bindingGeneration === $generation) {
                $coordinator->roleReady = true;
            }
        };
        $this->roleTimer = $loop->createTimer($cue);
        $this->roleWork = $loop->createReadyWork($cue);
        $this->membershipDirty = true;
        $this->markRoleReady();
    }

    /** Releases exact native and queued generations without renewing the domain deadline. */
    public function detachEventLoop(): void
    {
        ++$this->bindingGeneration;
        $this->roleTimer?->close();
        $this->roleTimer = null;
        $this->roleWork?->close();
        $this->roleWork = null;
        $this->eventLoop = null;
    }

    /** @return bool Initial/reset work or a due role, never a waiting follower or pending vote */
    public function hasReadyWork(): bool
    {
        return !$this->voterSetFailed && $this->eventLoop !== null && $this->roleReady;
    }

    /**
     * @throws HilosException When native arming or the project's leadership duties fail
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    public function dispatchReady(): void
    {
        if (!$this->hasReadyWork()) {
            return;
        }
        $this->advanceRole(self::monotonicNow(), $this->membershipDirty);
    }

    /** A closing writer loses its eligibility before the guarded departure observers run. */
    public function noteWorkingLinkClosing(): void
    {
        if (!$this->voterSetFailed) {
            $this->membershipDirty = true;
            $this->markRoleReady();
        }
    }

    /**
     * Records each actual registry mutation inside the peer input guard, before its
     * membership observer and before subsequent frames. Observing loss immediately
     * preserves loss/return edges even when the next role dispatch sees the same tuple.
     * No election or heartbeat is sent here; quorum loss can only retire a role.
     *
     * @throws HilosException When a quorum or leadership-loss observer fails
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    public function noteMembershipChanged(): void
    {
        if ($this->voterSetFailed) {
            return;
        }
        $this->refreshQuorum(true);
    }

    /**
     * Explicit state-machine observation for deterministic callers. Production uses
     * dispatchReady() and monotonic seconds; persisted and wire moments stay epoch.
     *
     * @param float $now Caller-selected process-clock seconds
     * @throws HilosException When native arming or the project's leadership duties fail
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    public function tick(float $now): void
    {
        $this->advanceRole($now, true);
    }

    /**
     * Handles a poll or a vote request from a candidate.
     *
     * The candidate's record decides, not this master's own: it must be at least as new and name
     * the live (nodeId, fileId) pairs of both, so a master that fell behind can still vote. While a
     * leader is alive here, the master refuses without raising its term. Only the successor that
     * the leaving leader named passes that refusal, since word of the leave may not have come yet.
     *
     * A poll is answered by the same conditions and changes nothing: no term, vote, file or timer.
     * A vote is saved before its term is adopted or the grant is sent, and a grant schedules an
     * election timer reset. A failed save ends the handler before a reply. A vote needs a ready
     * voter set; a poll needs only a saved record. The handler replies while that still holds
     * and any supplied check still identifies the current writer.
     *
     * @param PeerRequestVoteDTO $frame Incoming request-vote frame
     * @param ?Closure(): bool $sourceIsCurrent Whether the exact writer may still receive a reply
     * @throws HilosException When the term or its observers cannot be updated
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    public function onRequestVote(PeerRequestVoteDTO $frame, ?Closure $sourceIsCurrent = null): void
    {
        if (!$this->canAnswer($frame->stage)) {
            return;
        }

        $candidate = $this->pairIn($frame->record, $frame->candidateId);
        $refusal = $this->voteRefusal($frame, $candidate);
        $granted = $refusal === null;
        if (!$granted) {
            $this->reportVoteRefusal($frame, $refusal);
        } elseif ($frame->stage === VoteStage::Poll) {
            unset($this->reportedPollRefusals[$frame->candidateId]);
        } else {
            $this->saveVote($frame, $candidate);
            // The effects of a newer term can close the candidate's session or bring a still newer one.
            $granted = $this->voterSetReady() && $this->currentTerm === $frame->term
                && $this->pairIn($frame->record, $frame->candidateId) == $candidate;
            if ($granted) {
                $this->attempt = null;
                $this->handoverNamed = false;
                $this->deferElectionReset = true;
                $this->markRoleReady();
                Logger::info("Consensus: granted the vote to node '{$frame->candidateId}' in term {$frame->term}");
            }
        }

        if ($this->canAnswer($frame->stage) && ($sourceIsCurrent === null || $sourceIsCurrent())) {
            $this->mesh->sendToMaster(
                $frame->candidateId,
                PeerVoteReplyDTO::to($frame, $this->voterSetTermFloor, $granted, $this->config->selfNodeId),
            );
        }
    }

    /**
     * Considers a reply from an exact live (nodeId, fileId) pair in the saved voter set.
     * The source session must pass its check if supplied. A newer term is adopted, whatever
     * was asked. Otherwise a consent counts once per voter and only for the attempt it names
     * by stage, term and record, while that attempt runs over a live quorum.
     *
     * A majority of consents to a poll starts the campaign at once. The voter's own term does
     * not matter there: a master behind this one keeps its term until it votes.
     *
     * Leadership requires a majority of still-valid grants for the same campaign.
     * The winner saves its record with the winning term first.
     * The tally is checked again after publications that may close a deciding route.
     *
     * @param PeerVoteReplyDTO $frame Incoming vote-reply frame
     * @param ?Closure(): bool $sourceIsCurrent Whether the reply's direct session still has an accepted writer
     * @throws HilosException When this node's leadership duties fail while gaining or losing a term
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    public function onVoteReply(PeerVoteReplyDTO $frame, ?Closure $sourceIsCurrent = null): void
    {
        if (!$this->isVoter($frame->voterId) || ($sourceIsCurrent !== null && !$sourceIsCurrent())) {
            return;
        }
        if ($frame->term > $this->voterSetTermFloor) {
            $this->noteTermSeen($frame->term, $frame->voterId);
            return;
        }

        $attempt = $this->runningAttempt();
        if ($attempt === null || !$frame->voteGranted || !$frame->answers($attempt) || !$this->hasQuorum()) {
            return;
        }

        if ($attempt->stage !== VoteStage::Poll) {
            $this->votesReceived[$frame->voterId] = $sourceIsCurrent;
            $this->becomeLeader();
            return;
        }
        $this->pollConsents[$frame->voterId] = $sourceIsCurrent;
        if ($this->hasPollMajority()) {
            $this->startElection($this->processNow(), VoteStage::Election);
            $this->markRoleReady();
        }
    }

    /**
     * Considers a heartbeat from another master's exact live (nodeId, fileId) pair
     * in the saved voter set. Its term must be positive and at least the current
     * term and the observed term floor.
     *
     * A newer term is saved before stepping down. In the current term, a candidate
     * or leader yields. After any transition, the coordinator accepts the sender as
     * leader and schedules an election timer reset only if the term is still current,
     * the pair is still eligible and the exact writer passes its check if supplied.
     * A ready master can follow without holding a vote.
     *
     * @param PeerHeartbeatDTO $frame Incoming heartbeat frame
     * @param ?Closure(): bool $sourceIsCurrent Whether the exact writer still presents the leader
     * @throws HilosException When the term or its observers cannot be updated
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    public function onHeartbeat(PeerHeartbeatDTO $frame, ?Closure $sourceIsCurrent = null): void
    {
        if ($frame->leaderId === $this->config->selfNodeId || $frame->term < max($this->currentTerm, $this->voterSetTermFloor)
            || $frame->term === 0 || !$this->isVoter($frame->leaderId)) {
            return;
        }

        $previousLeader = $this->currentLeaderId;
        $previousTerm = $this->currentTerm;
        $previousOpen = $this->leaderWebSocketOpen();
        $wasLeader = $this->amLeader();
        if ($frame->term > $this->currentTerm) {
            $this->stepDownToFollower($frame->term, $frame->leaderId);
        } elseif ($this->role !== ConsensusRole::Follower) {
            $role = $this->role;
            $this->resetToFollower();
            $this->reportRoleLoss($role, $frame->term, "another leader '{$frame->leaderId}' heartbeats in the same term");
        }

        if ($frame->term !== $this->currentTerm || !$this->isVoter($frame->leaderId)
            || ($sourceIsCurrent !== null && !$sourceIsCurrent())) {
            return;
        }
        $this->currentLeaderId = $frame->leaderId;
        $this->leaderHeardAt = $this->processNow();
        $this->attempt = null;
        $this->pollReported = false;
        $this->handoverNamed = false;
        $this->unreachableLeaderId = null;
        $this->webSocketOpenLeaderId = $frame->webSocketOpen ? $frame->leaderId : null;
        $this->deferElectionReset = true;
        $this->markRoleReady();
        if ($previousLeader !== $this->currentLeaderId || $previousOpen !== $this->leaderWebSocketOpen() || $wasLeader) {
            $this->readinessWake?->__invoke();
        }
        if ($previousLeader !== $this->currentLeaderId || $previousTerm !== $this->currentTerm) {
            $this->publishEpochChange();
        }
    }

    /**
     * Raises the election term floor to a later term that a direct master names: in its leadership
     * claim, in its vote reply or in its answer to a record request. The term only sets a floor and
     * conveys no vote or leadership. A claim is how a former leader learns of its successor from a
     * neighbor they share while their own link is cut. The terms of handshakes, a slave's included,
     * come through {@see self::reconcileVoterSet()}.
     *
     * @param int $term Highest term the peer knows
     * @param string $fromNodeId Id of the peer reporting the term
     * @throws HilosException When leadership, quorum or the voting fact cannot be published
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    public function noteTermSeen(int $term, string $fromNodeId): void
    {
        if ($this->voterSetFailed || $this->voterSetConflicted || $term <= $this->voterSetTermFloor) {
            return;
        }
        $this->voterSetTermFloor = $term;
        if ($this->currentTerm > 0) {
            $this->stepDownToFollower($term, $fromNodeId);
        }
    }

    /**
     * Fast-path leader-loss signal from the transport at the end of a peer node's session.
     *
     * A cut link sends no such signal: a follower that stops hearing the leader's heartbeat
     * polls the voters on its ordinary timer. When the node whose session ended is the leader,
     * even one already out of reach, a follower expires its election timer at once so the next
     * tick starts a poll (still gated on a quorum and a vote), rather than waiting out the timeout.
     *
     * @param string $nodeId Node id the transport just marked offline
     * @throws ClusterException When the local leadership claim cannot be published
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    public function noteNodeOffline(string $nodeId): void
    {
        if ($this->role === ConsensusRole::Follower && ($nodeId === $this->currentLeaderId || $nodeId === $this->unreachableLeaderId)) {
            Logger::info("Consensus: leader '{$nodeId}' went offline; election timer expired at once");
            $this->currentLeaderId = null;
            $this->unreachableLeaderId = null;
            $this->webSocketOpenLeaderId = null;
            $this->electionDeadline = 0.0;
            $this->deferElectionReset = false;
            $this->pendingElectionReason = "leader '{$nodeId}' went offline";
            $this->markRoleReady();
            $this->readinessWake?->__invoke();
            $this->publishEpochChange();
        }
    }

    /**
     * Immediate-election trigger for a designated successor (raft TimeoutNow-style).
     *
     * A gracefully-leaving leader names one online voter in the membership leaving change: the
     * most-recently-heard of those that confirmed its record, or of all when none did. That follower
     * calls this to campaign at once, bypassing its randomized election timeout and the poll, while the
     * other followers keep waiting theirs. Only the successor short-circuits its timer, so it
     * wins cleanly with no split vote — the delay a broadcast-and-race would reintroduce.
     * Its request says it is a handover, and voters grant it even before they hear of the leave.
     * Still gated on a live quorum by {@see tickFollower()}, so a successor stranded in a
     * minority never inflates the term; the naming is spent there, and the node later stands
     * by the ordinary way. A no-op unless this node is a follower with a vote.
     *
     * @throws ClusterException When the local leadership claim cannot be published
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    public function triggerDesignatedElection(): void
    {
        if ($this->role !== ConsensusRole::Follower || !$this->hasVote()) {
            return;
        }

        Logger::info('Consensus: named successor by the leaving leader; campaigning at once');
        $hadLeader = $this->currentLeaderId !== null;
        $this->currentLeaderId = null;
        $this->attempt = null;
        $this->handoverNamed = true;
        $this->electionDeadline = 0.0;
        $this->deferElectionReset = false;
        $this->pendingElectionReason = 'named successor by the leaving leader';
        $this->markRoleReady();
        $this->readinessWake?->__invoke();
        if ($hadLeader) {
            $this->publishEpochChange();
        }
    }

    /**
     * A poll asks for nothing that the first-assembly barrier protects, and the campaign it
     * permits is what opens that barrier on masters whose link to each other is cut.
     *
     * @param VoteStage $stage What a candidate asks for
     * @return bool Whether this master takes part in that stage
     */
    private function canAnswer(VoteStage $stage): bool
    {
        return $stage === VoteStage::Poll
            ? !$this->voterSetFailed && !$this->voterSetConflicted && $this->localVoterSet->state() !== null
            : $this->voterSetReady();
    }

    /**
     * An attempt ends with the record it started on, a campaign also with the candidacy and a poll with
     * the term it would follow. An accepted heartbeat, a vote given, a lost quorum or a handover named drops it outright.
     *
     * @return ?PeerRequestVoteDTO Poll or campaign whose replies count now, or null
     */
    private function runningAttempt(): ?PeerRequestVoteDTO
    {
        if ($this->attempt === null || $this->attempt->record !== $this->voterRecord()) {
            return null;
        }
        $lasts = $this->attempt->stage === VoteStage::Poll
            ? $this->attempt->term === $this->voterSetTermFloor + 1 : $this->role === ConsensusRole::Candidate;
        return $lasts ? $this->attempt : null;
    }

    /**
     * The bound is the shortest time after which any master may doubt its leader.
     *
     * @return bool Whether this node leads with a live majority, or heard the leader it follows within that bound
     */
    private function hasLiveLeader(): bool
    {
        return $this->amLeader() || ($this->leaderId() !== null
            && $this->processNow() - $this->leaderHeardAt < $this->config->electionTimeoutMinMs / TimeConstants::MS_PER_SECOND);
    }

    /**
     * @param PeerRequestVoteDTO $frame Poll or vote request
     * @param ?VoterPair $candidate Live pair of the candidate in its own record
     * @return ?string Why this master refuses, or null when it consents
     */
    private function voteRefusal(PeerRequestVoteDTO $frame, ?VoterPair $candidate): ?string
    {
        $state = $this->localVoterSet->state();
        $vote = $frame->term === $this->currentTerm ? $state->votedFor : null;
        return match (true) {
            $frame->stage !== VoteStage::Handover && $this->hasLiveLeader() => "leader '{$this->leaderId()}' is alive",
            [$frame->record->term, $frame->record->number] < [$state->record->term, $state->record->number] =>
                "its record, term {$frame->record->term}, set {$frame->record->number}, is older than the saved one",
            $candidate === null => 'candidate is not in the master set',
            $this->pairIn($frame->record, $this->config->selfNodeId) === null => 'this master has no vote',
            $frame->term < $this->voterSetTermFloor || $frame->term === 0 => "stale, this node is in term {$this->voterSetTermFloor}",
            $vote !== null && $vote != $candidate => "already voted for '{$vote->nodeId}' this term",
            default => null,
        };
    }

    /**
     * A master cut off from a working leader polls again on every timeout, so an unchanged
     * answer to the same candidate is written once.
     *
     * @param PeerRequestVoteDTO $frame Poll or vote request
     * @param string $refusal Why this master refuses
     */
    private function reportVoteRefusal(PeerRequestVoteDTO $frame, string $refusal): void
    {
        if ($frame->stage !== VoteStage::Poll) {
            Logger::info("Consensus: refused the vote to node '{$frame->candidateId}' in term {$frame->term}: {$refusal}");
        } elseif (($this->reportedPollRefusals[$frame->candidateId] ?? null) !== $refusal) {
            $this->reportedPollRefusals[$frame->candidateId] = $refusal;
            Logger::info("Consensus: node '{$frame->candidateId}' would get no vote in term {$frame->term}: {$refusal}");
        }
    }

    /**
     * Saves the vote and adopts its term, unless this very vote is on disk already.
     *
     * @param PeerRequestVoteDTO $frame Vote request this master has no reason to refuse
     * @param VoterPair $candidate Live pair of the candidate in its own record
     * @throws HilosException When the term or its observers cannot be updated
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    private function saveVote(PeerRequestVoteDTO $frame, VoterPair $candidate): void
    {
        $state = $this->localVoterSet->state();
        if ($frame->term === $this->currentTerm && $state->votedFor !== null) {
            return;
        }
        $this->persistVoterSet($frame->term, $candidate, $state->record);
        if (!$this->voterSetFailed && $frame->term > $this->currentTerm) {
            $this->applySavedTerm($frame->term, "node '{$frame->candidateId}'");
        }
    }

    /**
     * @param float $now Process-clock seconds for this role portion
     * @param bool $observeMembership Initial binding or explicit deterministic observation
     * @throws HilosException When native arming or the project's leadership duties fail
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    private function advanceRole(float $now, bool $observeMembership): void
    {
        if ($this->voterSetFailed) {
            return;
        }
        $this->observedAt = $now;
        $this->roleReady = false;
        $this->roleWork?->cancel();
        if ($this->deferElectionReset) {
            $this->electionDeadline = $now + $this->randomElectionTimeout();
            $this->deferElectionReset = false;
            $this->pendingElectionReason = null;
        }
        if ($observeMembership) {
            $this->refreshQuorum(now: $now);
        }
        if ($this->voterSetFailed) {
            return;
        }
        match ($this->role) {
            ConsensusRole::Follower => $this->tickFollower($now, $this->lastQuorum),
            ConsensusRole::Candidate => $this->tickCandidate($now, $this->lastQuorum),
            ConsensusRole::Leader => $this->tickLeader($now, $this->lastQuorum),
        };
        $this->roleTimer?->armAt($this->role === ConsensusRole::Leader ? $this->heartbeatDueAt : $this->electionDeadline);
        $this->voterChangeWake?->__invoke();
    }

    /**
     * @param bool $cueRole True for a source mutation, before invoking reentrant observers
     * @param ?float $now Clock of an explicit consensus tick, or null for a native observation
     * @param bool $recordChanged Whether reconciliation replaced the record on which votes were gathered
     * @throws HilosException When the quorum observer fails
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    private function refreshQuorum(bool $cueRole = false, ?float $now = null, bool $recordChanged = false): void
    {
        $online = $this->liveVoterIds();
        $previousQuorum = $this->lastQuorum;
        $this->updateQuorum($online, $cueRole);
        $hasQuorum = $this->lastQuorum;
        $quorumRevision = $this->quorumRevision;
        $pendingWin = $this->votesReceived !== [];
        $this->votesReceived = self::usableGrants($this->votesReceived, $online);
        if (!$hasQuorum) {
            $this->attempt = null;
        }

        $reason = match (true) {
            !$hasQuorum => 'quorum lost',
            !isset($online[$this->config->selfNodeId]) => 'local voter pair was removed',
            $pendingWin && $recordChanged => 'voter record changed',
            $pendingWin && $this->role === ConsensusRole::Leader && !$this->hasElectionMajority() => 'deciding grant lost',
            default => null,
        };
        $retired = $this->role !== ConsensusRole::Follower && $reason !== null ? $this->role : null;
        $term = $this->currentTerm;
        $lostContact = $this->currentLeaderId !== null && !isset($online[$this->currentLeaderId]);
        if ($retired !== null) {
            $this->resetToFollower();
            if ($reason !== 'voter record changed') {
                $this->electionDeadline = ($now ?? self::monotonicNow()) + $this->randomElectionTimeout();
                $this->deferElectionReset = false;
            }
        } elseif ($lostContact) {
            $this->unreachableLeaderId = $this->currentLeaderId;
            $this->currentLeaderId = null;
            $this->webSocketOpenLeaderId = null;
        }
        $failure = null;
        try {
            if ($previousQuorum !== $hasQuorum) {
                $this->applyQuorumTransition($quorumRevision, $retired === ConsensusRole::Leader);
            } elseif ($lostContact && $retired === null) {
                $this->readinessWake?->__invoke();
                $this->publishEpochChange();
            } elseif ($retired === ConsensusRole::Candidate && $reason === 'voter record changed') {
                $this->readinessWake?->__invoke();
            }
        } catch (Throwable $failure) {
            // Role retirement was committed before the quorum notification.
        }
        if ($retired !== null && ($retired === ConsensusRole::Leader || $this->isCurrentRoleEpoch($term))) {
            self::attemptTransitionDuty($failure, fn () => $this->reportRoleLoss($retired, $term, $reason));
            if ($retired === ConsensusRole::Leader && $this->isCurrentRoleEpoch($term)) {
                self::attemptTransitionDuty(
                    $failure,
                    fn () => $this->publishEpochChange(isCurrent: fn (): bool => $this->isCurrentRoleEpoch($term)),
                );
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param array<string, true> Exact current pairs from the saved record
     * @param bool $cueRole Whether a count change cues native consensus work
     */
    private function updateQuorum(array $online, bool $cueRole): void
    {
        $count = count($online);
        $quorum = $this->quorumSize();
        $hasQuorum = $quorum !== null && $count >= $quorum;
        if ($cueRole && ($count !== $this->lastOnlineMasterCount || $hasQuorum !== $this->lastQuorum)) {
            $this->markRoleReady();
        }
        $this->membershipDirty = false;
        $this->lastOnlineMasterCount = $count;
        if ($hasQuorum !== $this->lastQuorum) {
            $this->lastQuorum = $hasQuorum;
            ++$this->quorumRevision;
        }
    }

    /**
     * @param array<string, ?Closure(): bool> $grants Votes or poll consents collected by voter
     * @param array<string, true> $online Exact current pairs from the saved record
     * @return array<string, ?Closure(): bool> Those whose voter still holds the session that delivered them
     */
    private static function usableGrants(array $grants, array $online): array
    {
        return array_filter(
            array_intersect_key($grants, $online),
            static fn (?Closure $current): bool => $current === null || $current(),
        );
    }

    /** @return bool Whether a majority of the saved set still supplies grants for this campaign */
    private function hasElectionMajority(): bool
    {
        $quorum = $this->quorumSize();
        if ($quorum === null) {
            return false;
        }
        $online = $this->liveVoterIds();
        $this->votesReceived = self::usableGrants($this->votesReceived, $online);
        return isset($online[$this->config->selfNodeId]) && count($this->votesReceived) >= $quorum;
    }

    /** @return bool Whether a majority of the saved set, this node included, would vote for it in the next term */
    private function hasPollMajority(): bool
    {
        $this->pollConsents = self::usableGrants($this->pollConsents, $this->liveVoterIds());
        return count($this->pollConsents) >= $this->quorumSize();
    }

    /** @return array<string, true> Exact pairs eligible on the current direct routes, indexed by node ID */
    private function liveVoterIds(): array
    {
        $online = [];
        if ($this->voterSetReady()) {
            foreach ($this->localVoterSet->state()->record->voters as $pair) {
                $fileId = $pair->nodeId === $this->config->selfNodeId
                    ? $this->localVoterSet->fileId : $this->mesh->liveMasterFileId($pair->nodeId);
                if ($pair->fileId === $fileId) {
                    $online[$pair->nodeId] = true;
                }
            }
        }
        return $online;
    }

    private function markRoleReady(): void
    {
        $this->roleReady = true;
        $this->roleWork?->markReady();
    }

    /**
     * A waiting follower takes no role portion between the events that wake it, so with an event
     * loop the last portion is no clock: only the process clock tells how long a leader is silent.
     *
     * @return float Process-clock seconds on the clock that drives the election timer
     */
    private function processNow(): float
    {
        return $this->eventLoop === null ? $this->observedAt : self::monotonicNow();
    }

    /** @return float Monotonic seconds for process-local consensus waits */
    private static function monotonicNow(): float
    {
        return hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
    }

    /**
     * Fires the quorum transition when the quorum state flipped since the last tick.
     *
     * @param int $revision Quorum edge installed by the caller before invoking observers
     * @param bool $withdrawingLeadership Whether the leadership observer still needs to see the loss
     * @throws HilosException When the quorum observer fails
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    private function applyQuorumTransition(int $revision, bool $withdrawingLeadership): void
    {
        $term = $this->currentTerm;
        $isCurrent = fn (): bool => !$this->voterSetFailed && $this->quorumRevision === $revision;
        $failure = null;
        $this->publishTransitionEpoch($failure, fn (): bool => $isCurrent() && $this->currentTerm === $term, !$withdrawingLeadership);
        if ($isCurrent()) {
            self::attemptTransitionDuty($failure, fn () => $this->reportQuorumTransition($this->lastQuorum, $isCurrent));
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param bool $hasQuorum Quorum edge being reported
     * @param Closure(): bool $isCurrent Whether the quorum edge still applies
     * @throws HilosException When the quorum observer fails
     */
    private function reportQuorumTransition(bool $hasQuorum, Closure $isCurrent): void
    {
        $edge = $hasQuorum ? 'gained' : 'lost';
        $failure = null;
        self::attemptTransitionDuty($failure, fn () => Logger::info(
            "Consensus: quorum {$edge}: {$this->lastOnlineMasterCount} of the " . count($this->voterRecord()?->voters ?? [])
                . '-node master set online (quorum ' . $this->quorumSize() . ')',
        ));
        if ($isCurrent()) {
            self::attemptTransitionDuty(
                $failure,
                $hasQuorum ? $this->observer->onQuorumGained(...) : $this->observer->onQuorumLost(...),
            );
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Follower tick: poll the voters once the timer expires, but only with quorum and a vote.
     * The successor a leaving leader named skips the poll and campaigns.
     *
     * Without a quorum, or on a master without a vote, an expired deadline rolls to another
     * randomized timeout, without changing the term, and spends the naming of a successor.
     * Quorum return keeps that original deadline.
     *
     * @param float $now Current process-clock seconds
     * @param bool $hasQuorum Whether the master set forms a quorum this tick
     * @throws HilosException When publishing leadership or the election winner's duties fail
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    private function tickFollower(float $now, bool $hasQuorum): void
    {
        if (!$hasQuorum || !$this->hasVote()) {
            if ($now >= $this->electionDeadline) {
                $this->electionDeadline = $now + $this->randomElectionTimeout();
                if ($this->handoverNamed) {
                    $this->handoverNamed = false;
                    $this->pendingElectionReason = null;
                }
            }
            return;
        }

        if ($now < $this->electionDeadline) {
            return;
        }
        if ($this->handoverNamed) {
            $this->startElection($now, VoteStage::Handover);
        } else {
            $this->startPoll($now, 'election timeout expired');
        }
    }

    /**
     * Candidate tick: abandon the campaign on quorum loss, else return to a poll on timeout.
     *
     * @param float $now Current process-clock seconds
     * @param bool $hasQuorum Whether the master set forms a quorum this tick
     * @throws HilosException When publishing leadership or the election winner's duties fail
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    private function tickCandidate(float $now, bool $hasQuorum): void
    {
        if (!$hasQuorum) {
            $this->retireRole('quorum lost');
            return;
        }

        if ($now >= $this->electionDeadline) {
            $this->startPoll($now, "no majority in term {$this->currentTerm}, retrying");
        }
    }

    /**
     * Leader tick: step down on quorum loss, else heartbeat on the interval. Each heartbeat also asks
     * again for the record that a majority has yet to save.
     *
     * @param float $now Current process-clock seconds
     * @param bool $hasQuorum Whether the master set forms a quorum this tick
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws ClusterException When the local leadership claim cannot be published
     * @throws RandomException When a session end or the admission of a request encounters an entropy refusal
     */
    private function tickLeader(float $now, bool $hasQuorum): void
    {
        if (!$hasQuorum) {
            $this->retireRole('quorum lost');
            return;
        }

        if ($now >= $this->heartbeatDueAt) {
            $this->mesh->broadcastToMasters(new PeerHeartbeatDTO(
                $this->currentTerm,
                $this->config->selfNodeId,
                $this->webSocketOpen,
            ));
            if ($this->voterSetFailed) {
                return;
            }
            $this->heartbeatDueAt = $now + $this->config->heartbeatIntervalMs / TimeConstants::MS_PER_SECOND;
            ++$this->heartbeatsSent;
            $this->askToSaveRecord();
        }
    }

    /**
     * Asks every linked recipient that has neither saved the record nor an open request, until a
     * majority has saved it. Catch-up by the membership topic brings the record to the others.
     *
     * @throws RandomException When the admission of a request or writer cleanup cannot obtain entropy
     */
    private function askToSaveRecord(): void
    {
        $confirmation = $this->confirmation;
        foreach ($confirmation?->recipients ?? [] as $nodeId) {
            // Sending can close a link, and its observers can end this leadership.
            if (!$this->ownsVoterRecord($confirmation->record) || $confirmation->isAccepted()) {
                return;
            }
            $fileId = $this->mesh->liveMasterFileId($nodeId);
            if ($fileId === null || !$confirmation->owes($nodeId, $fileId)) {
                continue;
            }
            $confirmation->noteAsked($nodeId);
            $this->mesh->sendVoterRecord(
                $nodeId,
                $confirmation->record,
                fn (PeerRequestOutcome $outcome) => $this->onVoterRecordOutcome($confirmation, $nodeId, $outcome),
            );
        }
    }

    /**
     * Ends one request and counts the master if it has exactly this record on disk, in this term and in
     * the file it is linked with now. Any other end leaves it to be asked again at the next heartbeat.
     * A later term in the answer is adopted, even when the request outlived its leadership. A counted
     * master cues the voter set control, which tells the caller of a change once a majority has saved it.
     *
     * @param VoterRecordConfirmation $confirmation Count the request belongs to, which may be over
     * @param string $nodeId Master that was asked
     * @param PeerRequestOutcome $outcome Its answer or the transport's verdict
     * @throws HilosException When leadership, quorum or the voting fact cannot be published
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    private function onVoterRecordOutcome(VoterRecordConfirmation $confirmation, string $nodeId, PeerRequestOutcome $outcome): void
    {
        $confirmation->noteEnded($nodeId);
        $status = $outcome->reply;
        if (!$status instanceof PeerVoterRecordStatusDTO) {
            return;
        }
        if ($status->term > $this->voterSetTermFloor) {
            $this->noteTermSeen($status->term, $nodeId);
        } elseif ($status->confirms($confirmation->record) && $status->fileId === $this->mesh->liveMasterFileId($nodeId)) {
            $confirmation->noteSaved($nodeId, $status->fileId);
            $this->voterChangeWake?->__invoke();
        }
    }

    /**
     * Asks the voters of the saved record whether they would vote for this node in the next term.
     *
     * A poll changes no term, vote or file anywhere, and the node stays, or becomes again, a
     * follower that waits another randomized timeout before it asks once more. Its own consent is
     * counted first, so a set of one voter goes straight to the campaign and nothing is sent.
     * A reason left by a path that forced the timer wins over the caller's own, and is spent here.
     *
     * @param float $now Current process-clock seconds
     * @param string $reason Why this poll starts when no forcing path left a reason of its own
     * @throws HilosException When publishing leadership or the election winner's duties fail
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    private function startPoll(float $now, string $reason): void
    {
        if ($this->voterSetTermFloor === PHP_INT_MAX) {
            $this->standDownAtLastTerm($now);
            return;
        }

        $this->role = ConsensusRole::Follower;
        $this->votesReceived = [];
        $this->electionDeadline = $now + $this->randomElectionTimeout();
        $this->pollReason = $this->pendingElectionReason ?? $reason;
        $this->pendingElectionReason = null;
        $this->pollConsents = [$this->config->selfNodeId => null];
        if ($this->hasPollMajority()) {
            $this->startElection($now, VoteStage::Election);
            return;
        }

        $poll = new PeerRequestVoteDTO($this->voterSetTermFloor + 1, $this->config->selfNodeId, VoteStage::Poll, $this->voterRecord());
        $this->attempt = $poll;
        if (!$this->pollReported) {
            $this->pollReported = true;
            Logger::info("Consensus: asking the voters about term {$poll->term} before standing in it: {$this->pollReason}");
        }
        $this->mesh->broadcastToMasters($poll);
    }

    /**
     * At the last representable term (PHP_INT_MAX), the node logs the refusal, sets its role to
     * follower in that term, keeps any vote it granted in that term, and starts a fresh election
     * timeout.
     *
     * @param float $now Current process-clock seconds
     */
    private function standDownAtLastTerm(float $now): void
    {
        Logger::error("Consensus: candidacy refused in term {$this->voterSetTermFloor}: no higher term exists");
        $this->role = ConsensusRole::Follower;
        $this->votesReceived = [];
        $this->pendingElectionReason = null;
        $this->electionDeadline = $now + $this->randomElectionTimeout();
        $this->readinessWake?->__invoke();
    }

    /**
     * Opens a new election term: vote for self and solicit the master set.
     *
     * A single-master set (quorum of one) elects the node immediately from its own
     * vote; otherwise it awaits replies. A handover takes the reason its naming left;
     * an ordinary campaign, the reason of the poll that permitted it. A master without
     * a vote opens no term, whichever path asked for the election.
     *
     * @param float $now Current process-clock seconds
     * @param VoteStage $stage Ordinary campaign, or the first one of a named successor
     * @throws HilosException When publishing leadership or the election winner's duties fail
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    private function startElection(float $now, VoteStage $stage): void
    {
        $self = $this->voterPair($this->config->selfNodeId);
        if ($self === null) {
            return;
        }
        if ($this->voterSetTermFloor === PHP_INT_MAX) {
            $this->standDownAtLastTerm($now);
            return;
        }

        $previousTerm = $this->currentTerm;
        $campaignTerm = max($this->voterSetTermFloor, $previousTerm) + 1;
        $this->persistVoterSet($campaignTerm, $self, $this->localVoterSet->state()->record);
        if ($this->voterSetFailed) {
            return;
        }
        $this->currentTerm = $campaignTerm;
        $this->voterSetTermFloor = $campaignTerm;
        $this->voterElectionsObserved = true;
        $reason = $stage === VoteStage::Handover ? $this->pendingElectionReason : $this->pollReason;
        $this->pendingElectionReason = null;
        $this->pollReported = false;
        $this->handoverNamed = false;
        $this->role = ConsensusRole::Candidate;
        $this->votesReceived = [$this->config->selfNodeId => null];
        $this->currentLeaderId = null;
        $this->unreachableLeaderId = null;
        $this->webSocketOpenLeaderId = null;
        $this->electionDeadline = $now + $this->randomElectionTimeout();
        $this->publishFirstElection($previousTerm);
        if ($this->voterSetFailed || $this->currentTerm !== $campaignTerm) {
            return;
        }
        Logger::info("Consensus: becoming candidate in term {$campaignTerm} (was {$previousTerm}): {$reason}");
        $this->readinessWake?->__invoke();
        $this->publishEpochChange();

        // Admitting the candidacy can end a voting session or let a newer campaign take over.
        if ($this->role !== ConsensusRole::Candidate || $this->currentTerm !== $campaignTerm || !$this->hasQuorum()) {
            return;
        }
        $this->attempt = new PeerRequestVoteDTO($campaignTerm, $this->config->selfNodeId, $stage, $this->voterRecord());
        $this->mesh->broadcastToMasters($this->attempt);

        if ($this->currentTerm === $campaignTerm) {
            $this->becomeLeader();
        }
    }

    /**
     * Saves the record of this node in the won term, with the same number, voters and change, then
     * promotes the node to leader and schedules an immediate heartbeat. The rewrite settles a change the
     * former leader left unfinished, and the count of the masters that saved it starts with this node.
     *
     * @throws HilosException When publishing leadership or the election winner's duties fail
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    private function becomeLeader(): void
    {
        if ($this->role !== ConsensusRole::Candidate || !$this->hasElectionMajority()) {
            return;
        }
        $wonTerm = $this->currentTerm;
        $state = $this->localVoterSet->state();
        if ($state->record->term !== $wonTerm) {
            try {
                $record = new VoterSetRecord($wonTerm, $state->record->number, $state->record->voters, $state->record->changeId);
            } catch (InvalidArgumentException $failure) {
                throw new LogicException('Could not author the voter record in the winning term', previous: $failure);
            }
            $this->persistVoterSet($wonTerm, $state->votedFor, $record);
            if ($this->voterSetFailed) {
                return;
            }
            $this->mesh->publishLocalVoting();
            if ($this->voterSetFailed) {
                return;
            }
            $this->refreshQuorum(true);
        }
        if ($this->role !== ConsensusRole::Candidate || $this->currentTerm !== $wonTerm || !$this->hasElectionMajority()) {
            return;
        }
        $this->pendingLeadershipLossTerm = null;
        $this->role = ConsensusRole::Leader;
        $this->currentLeaderId = $this->config->selfNodeId;
        $record = $this->voterRecord();
        $this->confirmation = new VoterRecordConfirmation($record, array_column($record->voters, 'nodeId'));
        $this->confirmation->noteSaved($this->config->selfNodeId, $this->localVoterSet->fileId);
        $this->heartbeatDueAt = 0.0;
        $this->markRoleReady();
        $winningVotes = null;
        try {
            $this->readinessWake?->__invoke();
            $this->publishEpochChange();
        } finally {
            // Publishing the claim can close a deciding route, even with other voters still online.
            if ($this->role === ConsensusRole::Leader && $this->currentTerm === $wonTerm) {
                if ($this->amLeader()) {
                    $winningVotes = count($this->votesReceived);
                    $this->votesReceived = [];
                } else {
                    $this->refreshQuorum(true);
                }
            }
        }
        if ($winningVotes !== null) {
            Logger::info("Consensus: won term {$wonTerm} with {$winningVotes} votes of the "
                . $this->masterSetSize() . '-node master set (quorum ' . $this->quorumSize() . '), now leader');
            if ($this->currentTerm === $wonTerm && $this->amLeader()) {
                $this->observer->onBecameLeader($wonTerm);
            }
        }
    }

    /**
     * Steps down to follower and adopts a newer observed term.
     *
     * Saves the newer term and clears the old vote. The loss observer receives
     * the term in which leadership ended and reads the newly installed state.
     *
     * @param int $newTerm Newer term observed on the wire
     * @param string $fromNodeId Node id of the frame that carried the newer term
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws ClusterException When the local leadership claim cannot be published
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    private function stepDownToFollower(int $newTerm, string $fromNodeId): void
    {
        $this->persistVoterSet($newTerm, null, $this->localVoterSet->state()->record);
        if (!$this->voterSetFailed) {
            $this->applySavedTerm($newTerm, "node '{$fromNodeId}'");
        }
    }

    /**
     * @param int $newTerm Newly saved term
     * @param string $source Origin of the term for diagnostics
     * @param bool $reconcileQuorum Whether reconciliation also changed the basis for the live quorum
     * @throws HilosException When leadership or its observer cannot be updated
     * @throws RandomException When a publication ends a session and entropy is unavailable
     */
    private function applySavedTerm(int $newTerm, string $source, bool $reconcileQuorum = false): void
    {
        $oldTerm = $this->currentTerm;
        $oldRole = $this->role;
        $this->resetToFollower();
        $this->currentTerm = $newTerm;
        $this->voterSetTermFloor = max($newTerm, $this->voterSetTermFloor);
        $this->voterElectionsObserved = true;
        $adopted = "Consensus: term {$newTerm} adopted from {$source} (was {$oldTerm})";
        if ($oldRole !== ConsensusRole::Follower) {
            $adopted .= ", role follower (was {$oldRole->value})";
        }
        $previousQuorum = $this->lastQuorum;
        if ($reconcileQuorum) {
            $this->updateQuorum($this->liveVoterIds(), false);
        }
        $hasQuorum = $this->lastQuorum;
        $quorumRevision = $this->quorumRevision;
        $isCurrent = fn (): bool => !$this->voterSetFailed && $this->currentTerm === $newTerm;
        $failure = null;
        self::attemptTransitionDuty($failure, function () use ($oldTerm, $adopted, $isCurrent): void {
            $this->publishFirstElection($oldTerm);
            if ($isCurrent()) {
                Logger::info($adopted);
            }
        });
        if ($oldRole === ConsensusRole::Leader) {
            self::attemptTransitionDuty(
                $failure,
                fn () => $this->reportRoleLoss($oldRole, $oldTerm, "term {$newTerm} seen from {$source}"),
            );
        }
        $this->publishTransitionEpoch($failure, $isCurrent);
        if ($previousQuorum !== $hasQuorum) {
            self::attemptTransitionDuty($failure, fn () => $this->applyQuorumTransition($quorumRevision, false));
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param int $previousTerm Current term before the confirmed save
     * @throws ClusterException When the active voting fact cannot be published
     * @throws RandomException When a publication ends a session and entropy is unavailable
     */
    private function publishFirstElection(int $previousTerm): void
    {
        if ($previousTerm === 0 && $this->voterRecord()?->term === 0) {
            $this->mesh->publishLocalVoting();
        }
    }

    /**
     * @param string $reason Why the current campaign or leadership ended
     * @throws HilosException When leadership or its observer cannot be updated
     * @throws RandomException When a publication ends a session and entropy is unavailable
     */
    private function retireRole(string $reason): void
    {
        $role = $this->role;
        $term = $this->currentTerm;
        $this->resetToFollower();
        $failure = null;
        self::attemptTransitionDuty($failure, fn () => $this->reportRoleLoss($role, $term, $reason));
        if ($role === ConsensusRole::Leader) {
            $this->publishTransitionEpoch($failure, fn (): bool => $this->isCurrentRoleEpoch($term));
        } elseif ($this->isCurrentRoleEpoch($term)) {
            self::attemptTransitionDuty($failure, fn () => $this->readinessWake?->__invoke());
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param ConsensusRole $role Role that was already retired
     * @param int $term Term of the retired role
     * @param string $reason Why the current campaign or leadership ended
     * @throws HilosException When the leadership observer fails
     */
    private function reportRoleLoss(ConsensusRole $role, int $term, string $reason): void
    {
        if ($role !== ConsensusRole::Leader) {
            Logger::info("Consensus: abandoning candidacy in term {$term}: {$reason}");
            return;
        }
        if ($this->pendingLeadershipLossTerm !== $term) {
            return;
        }
        $failure = null;
        self::attemptTransitionDuty($failure, static fn () => Logger::info("Consensus: lost leadership held in term {$term}: {$reason}"));
        if ($this->pendingLeadershipLossTerm === $term) {
            $this->pendingLeadershipLossTerm = null;
            self::attemptTransitionDuty($failure, fn () => $this->observer->onLostLeadership($term));
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param int $currentTerm Term of the follower state to be published
     * @return bool Whether that follower state still owns publication
     */
    private function isCurrentRoleEpoch(int $currentTerm): bool
    {
        return !$this->voterSetFailed && $this->currentTerm === $currentTerm && $this->role === ConsensusRole::Follower;
    }

    private function resetToFollower(): void
    {
        if ($this->role === ConsensusRole::Leader) {
            $this->pendingLeadershipLossTerm = $this->currentTerm;
        }
        $this->role = ConsensusRole::Follower;
        $this->votesReceived = [];
        $this->confirmation = null;
        $this->handoverNamed = false;
        $this->currentLeaderId = null;
        $this->unreachableLeaderId = null;
        $this->webSocketOpenLeaderId = null;
        $this->deferElectionReset = true;
        $this->markRoleReady();
    }

    /**
     * @param ?Throwable $failure Earliest failure so far, with entropy refusals taking priority
     * @param Closure(): void $duty One due effect of an already applied transition
     */
    private static function attemptTransitionDuty(?Throwable &$failure, Closure $duty): void
    {
        try {
            $duty();
        } catch (Throwable $raised) {
            if ($failure === null || ($raised instanceof RandomException && !$failure instanceof RandomException)) {
                $failure = $raised;
            }
        }
    }

    /**
     * @param ?Throwable $failure Failure retained across the transition's effects
     * @param Closure(): bool $isCurrent Whether the transition still owns these effects
     * @param bool $publishClaim Whether to update the wire leadership claim
     */
    private function publishTransitionEpoch(?Throwable &$failure, Closure $isCurrent, bool $publishClaim = true): void
    {
        if ($isCurrent()) {
            self::attemptTransitionDuty($failure, fn () => $this->readinessWake?->__invoke());
        }
        if ($isCurrent()) {
            self::attemptTransitionDuty($failure, fn () => $this->publishEpochChange($publishClaim, $isCurrent));
        }
    }

    /**
     * Publishes only mutations of leader, term or quorum; ordinary heartbeat activity is silent.
     *
     * @param bool $publishClaim Whether to update the wire claim in this observation
     * @param ?Closure(): bool $isCurrent Whether the transition still owns the claim after the epoch wake
     * @throws ClusterException When the local leadership claim cannot be published
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    private function publishEpochChange(bool $publishClaim = true, ?Closure $isCurrent = null): void
    {
        if ($this->voterSetFailed) {
            return;
        }
        ++$this->epochRevision;
        $this->epochWake?->__invoke();
        if ($publishClaim && !$this->voterSetFailed && ($isCurrent === null || $isCurrent())) {
            $this->mesh->publishLeadership($this->currentTerm, $this->amLeader());
        }
    }

    /**
     * Draws a randomized election timeout in seconds from the configured window.
     *
     * The jitter spreads simultaneous bootstraps so nodes do not all become
     * candidates in the same instant and split the vote.
     *
     * @return float Election timeout in seconds
     */
    private function randomElectionTimeout(): float
    {
        return mt_rand($this->config->electionTimeoutMinMs, $this->config->electionTimeoutMaxMs) / TimeConstants::MS_PER_SECOND;
    }
}
