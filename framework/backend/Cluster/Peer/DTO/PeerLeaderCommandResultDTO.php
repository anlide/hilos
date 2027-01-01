<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Admission\NodeAdmissionOutcome;
use Hilos\Cluster\Admission\NodeAdmissionRefusal;
use Hilos\Cluster\Admission\NodeAdmissionResult;
use Hilos\Cluster\Admission\NodeWorkReadiness;
use Hilos\Cluster\BrowserEntranceState;
use Hilos\Cluster\ClusterCommandConstants;
use Hilos\Cluster\ClusterLeaderCommands;
use Hilos\Cluster\Consensus\VoterChangeOutcome;
use Hilos\Cluster\Consensus\VoterChangeRefusal;
use Hilos\Cluster\Consensus\VoterChangeResult;
use Hilos\Cluster\Consensus\VoterSetRecord;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerOrderGroup;
use Hilos\Cluster\Placement\NodeDrainReport;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementModeOutcome;
use Hilos\Cluster\Placement\NodePlacementModeRefusal;
use Hilos\Cluster\Placement\NodePlacementModeResult;
use Hilos\Cluster\Placement\NodeUncordonOutcome;
use Hilos\Constants\CliCommands;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;
use InvalidArgumentException;
use ValueError;

/** Leader's result carried in the reply of a completed peer request. */
final class PeerLeaderCommandResultDTO extends PeerDTO
{
    public const string MESSAGE_TYPE = 'peer_leader_command_result';
    public const string FIELD_COMMAND = PeerLeaderCommandDTO::FIELD_COMMAND;
    public const string FIELD_NODE_ID = PeerLeaderCommandDTO::FIELD_NODE_ID;
    public const string FIELD_AUTHORITY_TERM = PeerLeaderCommandDTO::FIELD_AUTHORITY_TERM;
    public const string FIELD_RESULT = ClusterCommandConstants::FIELD_RESULT;
    public const string FIELD_REFUSAL = 'refusal';
    public const string FIELD_MODE = ClusterCommandConstants::FIELD_MODE;
    public const string FIELD_REVISION = ClusterCommandConstants::FIELD_REVISION;
    public const string FIELD_CONFIRMED = ClusterCommandConstants::FIELD_CONFIRMED;
    public const string FIELD_REFUSAL_DETAIL = ClusterCommandConstants::FIELD_REFUSAL_DETAIL;
    public const string FIELD_NODE_NAME = ClusterCommandConstants::FIELD_NODE_NAME;
    public const string FIELD_NODE_ROLE = ClusterCommandConstants::FIELD_NODE_ROLE;
    public const string FIELD_ACCEPTED_START = ClusterCommandConstants::FIELD_ACCEPTED_START;
    public const string FIELD_HAS_VOTE = ClusterCommandConstants::FIELD_HAS_VOTE;
    public const string FIELD_WORK_READINESS = ClusterCommandConstants::FIELD_WORK_READINESS;
    public const string FIELD_DRAIN = ClusterCommandConstants::FIELD_DRAIN;
    public const string FIELD_BROWSER_ENTRANCE = ClusterCommandConstants::FIELD_NODE_BROWSER_ENTRANCE;
    public const string FIELD_VOTER_SET = ClusterCommandConstants::FIELD_VOTER_SET;
    public const string FIELD_UNLINKED = 'unlinked';

    /**
     * @param PeerLeaderCommandDTO $request Command identity echoed by the reply
     * @param NodePlacementModeOutcome|NodeAdmissionOutcome|NodeUncordonOutcome|VoterChangeOutcome $outcome Leader's decision for that command
     * @throws PeerTransportException When the decision is inconsistent or belongs to another command or node
     */
    public function __construct(
        public readonly PeerLeaderCommandDTO $request,
        public readonly NodePlacementModeOutcome|NodeAdmissionOutcome|NodeUncordonOutcome|VoterChangeOutcome $outcome,
    ) {
        $matches = match ($request->command) {
            CliCommands::CLUSTER_JOIN => $outcome instanceof NodeAdmissionOutcome,
            CliCommands::CLUSTER_UNCORDON => $outcome instanceof NodeUncordonOutcome,
            CliCommands::CLUSTER_VOTE_GRANT, CliCommands::CLUSTER_VOTE_REVOKE, ClusterCommandConstants::VOTE_STATUS_COMMAND =>
                $outcome instanceof VoterChangeOutcome,
            default => $outcome instanceof NodePlacementModeOutcome,
        };
        if (!$matches) {
            throw new PeerTransportException('Peer leader command and result disagree');
        }
        if ($outcome instanceof NodeAdmissionOutcome) {
            self::validateAdmission($request, $outcome);
        } elseif ($outcome instanceof NodeUncordonOutcome) {
            self::validatePlacement($outcome->placement);
            self::validateUncordon($request, $outcome);
        } elseif ($outcome instanceof VoterChangeOutcome) {
            self::validateVoterChange($request, $outcome);
        } else {
            self::validatePlacement($outcome);
            if (in_array($outcome->refusal, [NodePlacementModeRefusal::DrainActive, NodePlacementModeRefusal::DrainUnconfirmed], true)) {
                throw new PeerTransportException('Only an uncordon is refused because of a drain');
            }
        }
    }

    /** @return string Message type */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    /** @return PeerFrameDelivery Ordering inherited by the request outcome */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(DeliveryClass::Request, PeerLane::Control, afterWrites: false, orderGroups: [PeerOrderGroup::Placement]);
    }

    /**
     * @param PeerLeaderCommandDTO $request Command sent by the caller
     * @return bool Whether the reply echoes the command, exact node id, term, consent to end a drain, voter set
     *     number and change identifier
     */
    public function matchesRequest(PeerLeaderCommandDTO $request): bool
    {
        return $this->request->command === $request->command
            && $this->request->nodeId === $request->nodeId
            && $this->request->authorityTerm === $request->authorityTerm
            && $this->request->cancelDrain === $request->cancelDrain
            && $this->request->voterSetNumber === $request->voterSetNumber
            && $this->request->changeId === $request->changeId;
    }

    /** @return array<string, mixed> Command identity and result carried in the nested reply */
    public function toArray(): array
    {
        $uncordon = $this->outcome instanceof NodeUncordonOutcome ? $this->outcome : null;
        $decision = $uncordon === null ? $this->outcome : $uncordon->placement;
        $fields = [self::TYPE => self::MESSAGE_TYPE] + $this->request->toArray() + [
            self::FIELD_RESULT => $decision->result->value,
            self::FIELD_REFUSAL => $decision->refusal?->value,
        ];
        if ($decision instanceof VoterChangeOutcome) {
            return $fields + [
                self::FIELD_VOTER_SET => $decision->record?->toArray(),
                self::FIELD_UNLINKED => $decision->unlinked,
            ];
        }
        if ($decision instanceof NodeAdmissionOutcome) {
            return $fields + [
                self::FIELD_REFUSAL_DETAIL => $decision->refusalDetail,
                self::FIELD_NODE_NAME => $decision->nodeName,
                self::FIELD_NODE_ROLE => $decision->role?->value,
                self::FIELD_ACCEPTED_START => $decision->acceptedStart,
                self::FIELD_HAS_VOTE => $decision->hasVote,
                self::FIELD_WORK_READINESS => $decision->workReadiness?->value,
            ];
        }
        $fields += [
            self::FIELD_MODE => $decision->mode?->value,
            self::FIELD_REVISION => $decision->revision,
            self::FIELD_CONFIRMED => $decision->confirmed,
        ];
        return $uncordon === null ? $fields : $fields + [
            self::FIELD_DRAIN => $uncordon->drain,
            self::FIELD_WORK_READINESS => $uncordon->workReadiness?->value,
            self::FIELD_BROWSER_ENTRANCE => $uncordon->browserEntrance?->value,
        ];
    }

    /**
     * @param array<string, mixed> $data Decoded nested reply
     * @return static Restored result
     * @throws PeerTransportException When a reply field is missing, malformed or inconsistent
     */
    public static function fromArray(array $data): static
    {
        $request = PeerLeaderCommandDTO::fromArray($data);
        try {
            $result = self::requireString($data, self::FIELD_RESULT);
            $refusal = self::requireNullableString($data, self::FIELD_REFUSAL);
            if ($request->command === CliCommands::CLUSTER_JOIN) {
                $role = self::requireNullableString($data, self::FIELD_NODE_ROLE);
                $readiness = self::requireNullableString($data, self::FIELD_WORK_READINESS);
                $outcome = new NodeAdmissionOutcome(
                    $request->nodeId,
                    NodeAdmissionResult::from($result),
                    $refusal === null ? null : NodeAdmissionRefusal::from($refusal),
                    self::requireNullableString($data, self::FIELD_REFUSAL_DETAIL),
                    self::requireNullableString($data, self::FIELD_NODE_NAME),
                    $role === null ? null : NodeRole::from($role),
                    self::requireNullableString($data, self::FIELD_ACCEPTED_START),
                    self::requireBool($data, self::FIELD_HAS_VOTE),
                    $readiness === null ? null : NodeWorkReadiness::from($readiness),
                );
            } elseif (in_array($request->command, ClusterLeaderCommands::VOTE_COMMANDS, true)) {
                $outcome = self::readVoterChange(
                    $data, VoterChangeResult::from($result), $refusal === null ? null : VoterChangeRefusal::from($refusal),
                );
            } else {
                $mode = self::requireNullableString($data, self::FIELD_MODE);
                $outcome = new NodePlacementModeOutcome(
                    NodePlacementModeResult::from($result),
                    $refusal === null ? null : NodePlacementModeRefusal::from($refusal),
                    $mode === null ? null : NodePlacementMode::from($mode),
                    self::requireNullableInt($data, self::FIELD_REVISION),
                    self::requireBool($data, self::FIELD_CONFIRMED),
                );
                if ($request->command === CliCommands::CLUSTER_UNCORDON) {
                    $readiness = self::requireNullableString($data, self::FIELD_WORK_READINESS);
                    $entrance = self::requireNullableString($data, self::FIELD_BROWSER_ENTRANCE);
                    $outcome = new NodeUncordonOutcome(
                        $outcome,
                        self::requireNullableString($data, self::FIELD_DRAIN),
                        $readiness === null ? null : NodeWorkReadiness::from($readiness),
                        $entrance === null ? null : BrowserEntranceState::from($entrance),
                    );
                }
            }
        } catch (InvalidFormatException | InvalidArgumentException | ValueError $exception) {
            throw new PeerTransportException('Peer leader command result is malformed', previous: $exception);
        }

        $reply = new static($request, $outcome);
        if (array_diff_key($data, $reply->toArray()) !== []) {
            throw new PeerTransportException('Unexpected fields for ' . $request->command . ' result');
        }
        return $reply;
    }

    /**
     * @param array<string, mixed> $data Decoded reply to a vote command
     * @param VoterChangeResult $result What the leader tells of the change
     * @param ?VoterChangeRefusal $refusal Why it refused
     * @return VoterChangeOutcome Answer with the majority threshold derived from its record
     * @throws InvalidFormatException When the voter set or the list of missing masters is absent or of another type
     * @throws InvalidArgumentException When the voter set is no valid record
     */
    private static function readVoterChange(array $data, VoterChangeResult $result, ?VoterChangeRefusal $refusal): VoterChangeOutcome
    {
        $record = self::requireNullableArray($data, self::FIELD_VOTER_SET);
        $unlinked = self::requireArray($data, self::FIELD_UNLINKED);
        return $record === null
            ? new VoterChangeOutcome($result, $refusal, unlinked: $unlinked)
            : VoterChangeOutcome::of($result, VoterSetRecord::fromArray($record), $refusal, $unlinked);
    }

    /**
     * A repeat is recognized by its identifier alone, so the target of the request is not compared with the record.
     *
     * @param PeerLeaderCommandDTO $request Vote request echoed by the reply
     * @param VoterChangeOutcome $outcome Leader's answer about the change that request names
     * @throws PeerTransportException When the fields contradict each other or the request
     */
    private static function validateVoterChange(PeerLeaderCommandDTO $request, VoterChangeOutcome $outcome): void
    {
        $refusal = $outcome->refusal;
        if (($outcome->result === VoterChangeResult::Refused) !== ($refusal !== null)) {
            throw new PeerTransportException('A refusal reason belongs to a refused vote command');
        }
        [$refused, $commands] = match ($refusal) {
            VoterChangeRefusal::LastVote, VoterChangeRefusal::ActingLeader, VoterChangeRefusal::NotVoter =>
                ['the removal of a vote', [CliCommands::CLUSTER_VOTE_REVOKE]],
            VoterChangeRefusal::AlreadyVoter, VoterChangeRefusal::VoterUnavailable, VoterChangeRefusal::VoterFileReplaced,
            VoterChangeRefusal::CandidateNotReady, VoterChangeRefusal::CandidateNotLinked =>
                ['the grant of a vote', [CliCommands::CLUSTER_VOTE_GRANT]],
            VoterChangeRefusal::NoMajority => ['a change of a vote', [CliCommands::CLUSTER_VOTE_GRANT, CliCommands::CLUSTER_VOTE_REVOKE]],
            default => ['a vote command', ClusterLeaderCommands::VOTE_COMMANDS],
        };
        if (!in_array($request->command, $commands, true)) {
            throw new PeerTransportException("Only {$refused} is refused for that reason");
        }
        $unnamed = $outcome->result === VoterChangeResult::Unknown || $refusal === VoterChangeRefusal::NotLeader;
        if ($unnamed !== ($outcome->record === null)) {
            throw new PeerTransportException('Every answer of a leader names its voter set, and an unknown outcome names none');
        }
        if (($refusal === VoterChangeRefusal::CandidateNotLinked) !== ($outcome->unlinked !== [])) {
            throw new PeerTransportException('The missing masters belong to the refusal of a candidate that is not linked to them');
        }
        if (!array_is_list($outcome->unlinked)
            || array_any($outcome->unlinked, static fn (mixed $nodeId): bool => !is_string($nodeId) || $nodeId === '')) {
            throw new PeerTransportException('A candidate that is not linked to every master requires a list of their ids');
        }
        if ($outcome->result === VoterChangeResult::NotStarted && $request->command !== ClusterCommandConstants::VOTE_STATUS_COMMAND) {
            throw new PeerTransportException('Only a status request is told that its change was not started');
        }
        if ($outcome->result === VoterChangeResult::Accepted && $outcome->record?->changeId !== $request->changeId) {
            throw new PeerTransportException('An accepted change is the one its voter set was written by');
        }
    }

    /**
     * @param NodePlacementModeOutcome $placement How the change of the placement mode ended
     * @throws PeerTransportException When its fields contradict each other
     */
    private static function validatePlacement(NodePlacementModeOutcome $placement): void
    {
        if (($placement->result === NodePlacementModeResult::Refused) !== ($placement->refusal !== null)) {
            throw new PeerTransportException('A refusal reason belongs to a refused leader command');
        }
        if ($placement->revision !== null && $placement->revision < 0) {
            throw new PeerTransportException('Peer leader command result requires a nonnegative revision');
        }
        if ($placement->confirmed && ($placement->mode === null || $placement->revision === null)) {
            throw new PeerTransportException('Confirmed placement mode requires both mode and revision');
        }
    }

    /**
     * The drain is the record's status before the order, so an order that was refused or lost can carry it as well.
     *
     * @param PeerLeaderCommandDTO $request Uncordon request echoed by the reply
     * @param NodeUncordonOutcome $outcome Leader's decision with what its registry held of the node
     * @throws PeerTransportException When the fields contradict the consent or the decision
     */
    private static function validateUncordon(PeerLeaderCommandDTO $request, NodeUncordonOutcome $outcome): void
    {
        $unfinished = match ($outcome->drain) {
            null, NodeDrainReport::NONE, NodeDrainReport::COMPLETE => false,
            NodeDrainReport::IN_PROGRESS, NodeDrainReport::PARTIAL => true,
            default => throw new PeerTransportException('Unknown drain status in an uncordon result'),
        };
        $refusal = $outcome->placement->refusal;
        if (($refusal === NodePlacementModeRefusal::DrainActive) !== ($unfinished && $request->cancelDrain === false)) {
            throw new PeerTransportException('An unfinished drain refuses exactly the uncordon that has no consent to end it');
        }
        if ($refusal === NodePlacementModeRefusal::DrainUnconfirmed && ($outcome->drain !== null || $request->cancelDrain !== false)) {
            throw new PeerTransportException('Only an unread drain refuses an uncordon as unconfirmed, and only without consent');
        }
        $applied = $outcome->placement->result === NodePlacementModeResult::Applied;
        if ($applied && $outcome->drain === null && $request->cancelDrain === false) {
            throw new PeerTransportException('An uncordon without consent is applied only after the drain was read');
        }
        if ($applied !== ($outcome->workReadiness !== null) || (!$applied && $outcome->browserEntrance !== null)) {
            throw new PeerTransportException('Work readiness and the browser entrance belong to an applied uncordon');
        }
    }

    /**
     * @param PeerLeaderCommandDTO $request Join request echoed by the reply
     * @param NodeAdmissionOutcome $outcome Leader's view of the requested node
     * @throws PeerTransportException When the admission fields contradict the request or decision
     */
    private static function validateAdmission(PeerLeaderCommandDTO $request, NodeAdmissionOutcome $outcome): void
    {
        if ($outcome->nodeId !== $request->nodeId) {
            throw new PeerTransportException('Admission result names another node');
        }
        if (($outcome->nodeName === null) !== ($outcome->role === null)
            || ($outcome->nodeName !== null && trim($outcome->nodeName) === '')) {
            throw new PeerTransportException('A known node requires both name and role');
        }
        if ($outcome->isAccepted()) {
            if ($outcome->nodeName === null || $outcome->acceptedStart === null || trim($outcome->acceptedStart) === ''
                || $outcome->workReadiness === null) {
                throw new PeerTransportException('Acceptance requires a known node, its start and work readiness');
            }
        } elseif ($outcome->acceptedStart !== null || $outcome->workReadiness !== null) {
            throw new PeerTransportException('Only an accepted node has an accepted start and work readiness');
        }
        if (($outcome->result === NodeAdmissionResult::Refused) !== ($outcome->refusal !== null)) {
            throw new PeerTransportException('An admission refusal requires a reason and only a refusal carries one');
        }
        if ($outcome->refusal === NodeAdmissionRefusal::HandshakeRefused) {
            if ($outcome->refusalDetail === null || trim($outcome->refusalDetail) === '') {
                throw new PeerTransportException('A refused handshake requires its reason');
            }
        } elseif ($outcome->refusalDetail !== null) {
            throw new PeerTransportException('Only a refused handshake carries a refusal detail');
        }
    }
}
