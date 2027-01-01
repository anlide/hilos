<?php

declare(strict_types=1);

namespace Hilos\Cluster;

use Closure;
use Hilos\Cluster\Admission\NodeAdmissionOutcome;
use Hilos\Cluster\Consensus\VoterChangeOutcome;
use Hilos\Cluster\Consensus\VoterSetControl;
use Hilos\Cluster\Exception\ClusterConfigurationException;
use Hilos\Cluster\Exception\ClusterDisabledException;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerLeaderCommandDTO;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementModeControl;
use Hilos\Cluster\Placement\NodePlacementModeOutcome;
use Hilos\Cluster\Placement\NodeUncordonOutcome;
use Hilos\Constants\CliCommands;
use Hilos\Core\Exception\LogicException;
use Hilos\Environment\Exception\EnvException;
use Hilos\HilosException;
use Hilos\Utils\Logger;
use Random\RandomException;
use Throwable;

/** Routes one operator command to the leader known when the daemon accepts it. */
final readonly class ClusterLeaderCommands
{
    /** @var list<string> Commands about one change of the voter set: each names the change and the number it starts from */
    public const array VOTE_COMMANDS = [
        CliCommands::CLUSTER_VOTE_GRANT, CliCommands::CLUSTER_VOTE_REVOKE, ClusterCommandConstants::VOTE_STATUS_COMMAND,
    ];

    /** @var list<string> Operator commands that only the current leader decides */
    public const array COMMANDS = [
        CliCommands::CLUSTER_CORDON, CliCommands::CLUSTER_UNCORDON, CliCommands::CLUSTER_JOIN, ...self::VOTE_COMMANDS,
    ];

    /**
     * @param ClusterContext $cluster Source of this node's leadership knowledge
     * @param string $localNodeId Local identity
     * @param PeerServer $peer Transport for one request to the selected leader
     * @param NodePlacementModeControl $placement Local owner of the placement mode decision
     */
    public function __construct(
        private ClusterContext $cluster,
        private string $localNodeId,
        private PeerServer $peer,
        private NodePlacementModeControl $placement,
    ) {
    }

    /**
     * @internal A refusal before admission, a placement order or a change of the voter set remains conclusive
     *     even if authority changes later.
     *
     * @param NodeAdmissionOutcome|NodePlacementModeOutcome|NodeUncordonOutcome|VoterChangeOutcome $outcome Decision from the addressed leader
     * @return bool Whether the command was refused before it could have an effect
     */
    public static function refusedBeforeEffect(
        NodeAdmissionOutcome|NodePlacementModeOutcome|NodeUncordonOutcome|VoterChangeOutcome $outcome,
    ): bool {
        return match (true) {
            $outcome instanceof NodeAdmissionOutcome, $outcome instanceof VoterChangeOutcome => $outcome->refusal !== null,
            $outcome instanceof NodeUncordonOutcome => $outcome->placement->refusedBeforeOrder(),
            default => $outcome->refusedBeforeOrder(),
        };
    }

    /**
     * Blocks new placements on the named node, with one terminal callback.
     *
     * Local execution may answer inline. A forwarded request or an order to another node can
     * answer on a later master turn. The caller can stop waiting independently of the operation.
     *
     * @param string $nodeId Validated, nonempty id of the node to cordon
     * @param int $deadlineAtMs Absolute UTC deadline for entering the decision
     * @param Closure(NodePlacementModeOutcome|ClusterLeaderCommandEnd): void $onOutcome Terminal callback
     * @throws PeerTransportException When the node id is empty
     * @throws ClusterDisabledException When cluster mode is disabled
     * @throws ClusterConfigurationException When the node config is missing or invalid
     * @throws EnvException When a cluster env value cannot be read
     * @throws RandomException When the peer transport cannot obtain entropy
     */
    public function cordon(string $nodeId, int $deadlineAtMs, Closure $onOutcome): void
    {
        $this->route(CliCommands::CLUSTER_CORDON, $nodeId, $deadlineAtMs, $onOutcome);
    }

    /**
     * Lifts the block of new placements on the named node, with one terminal callback.
     *
     * An unfinished drain of the node, and a drain record that could not be read, are given up only with consent.
     * The answer comes as it does for {@see cordon()}, and after a read of the drain record on the node.
     *
     * @param string $nodeId Validated, nonempty id of the node to reopen
     * @param bool $cancelDrain Consent to end a drain that is unfinished or whose record cannot be read
     * @param int $deadlineAtMs Absolute UTC deadline for entering the decision
     * @param Closure(NodeUncordonOutcome|ClusterLeaderCommandEnd): void $onOutcome Terminal callback
     * @throws PeerTransportException When the node id is empty
     * @throws ClusterDisabledException When cluster mode is disabled
     * @throws ClusterConfigurationException When the node config is missing or invalid
     * @throws EnvException When a cluster env value cannot be read
     * @throws RandomException When the peer transport cannot obtain entropy
     */
    public function uncordon(string $nodeId, bool $cancelDrain, int $deadlineAtMs, Closure $onOutcome): void
    {
        $this->route(CliCommands::CLUSTER_UNCORDON, $nodeId, $deadlineAtMs, $onOutcome, $cancelDrain);
    }

    /**
     * Asks the current leader to admit the prepared node. Pending ends this attempt.
     *
     * @param string $nodeId Validated, nonempty id of the node to admit
     * @param int $deadlineAtMs Absolute UTC deadline for entering the decision
     * @param Closure(NodeAdmissionOutcome|ClusterLeaderCommandEnd): void $onOutcome Terminal callback
     * @throws PeerTransportException When the node id is empty
     * @throws ClusterDisabledException When cluster mode is disabled
     * @throws ClusterConfigurationException When the node config is missing or invalid
     * @throws EnvException When a cluster env value cannot be read
     * @throws RandomException When the peer transport cannot obtain entropy
     */
    public function join(string $nodeId, int $deadlineAtMs, Closure $onOutcome): void
    {
        $this->route(CliCommands::CLUSTER_JOIN, $nodeId, $deadlineAtMs, $onOutcome);
    }

    /**
     * Asks the current leader to give the named master a vote.
     *
     * The answer comes once the change is refused or accepted. It can come earlier: a repeat of a change the leader
     * still has on its way is answered as in flight at once, and a leader that loses its leadership after it has
     * written the record answers unknown. The deadline limits the wait of the caller and not the change: a leader
     * that has started it goes on after the caller is gone, and {@see voteStatus()} with the same identifier tells
     * how it ended.
     *
     * @param string $nodeId Validated, nonempty id of the master that is to get a vote
     * @param int $voterSetNumber Number of the voter set the change starts from
     * @param string $changeId Identifier of the change, the same in every repeat of the command
     * @param int $deadlineAtMs Absolute UTC deadline for entering the decision and for its answer
     * @param Closure(VoterChangeOutcome|ClusterLeaderCommandEnd): void $onOutcome Terminal callback
     * @throws PeerTransportException When the node id or the identifier is empty, or the number is out of range
     * @throws ClusterDisabledException When cluster mode is disabled
     * @throws ClusterConfigurationException When the node config is missing or invalid
     * @throws EnvException When a cluster env value cannot be read
     * @throws RandomException When the peer transport cannot obtain entropy
     */
    public function grantVote(string $nodeId, int $voterSetNumber, string $changeId, int $deadlineAtMs, Closure $onOutcome): void
    {
        $this->route(CliCommands::CLUSTER_VOTE_GRANT, $nodeId, $deadlineAtMs, $onOutcome, voterSetNumber: $voterSetNumber, changeId: $changeId);
    }

    /**
     * Asks the current leader to remove the vote of the named master.
     *
     * The answer comes as it does for {@see grantVote()}, and a caller that has lost it reads the change the same
     * way. The leader writes the record inside its decision, so entropy that runs out in that turn stops a leader
     * whose change has started already: the next leader completes or cancels it.
     *
     * @param string $nodeId Validated, nonempty id of the master that is to lose its vote
     * @param int $voterSetNumber Number of the voter set the change starts from
     * @param string $changeId Identifier of the change, the same in every repeat of the command
     * @param int $deadlineAtMs Absolute UTC deadline for entering the decision and for its answer
     * @param Closure(VoterChangeOutcome|ClusterLeaderCommandEnd): void $onOutcome Terminal callback
     * @throws PeerTransportException When the node id or the identifier is empty, or the number is out of range
     * @throws ClusterDisabledException When cluster mode is disabled
     * @throws ClusterConfigurationException When the node config is missing or invalid
     * @throws EnvException When a cluster env value cannot be read
     * @throws RandomException When the peer transport cannot obtain entropy
     */
    public function revokeVote(string $nodeId, int $voterSetNumber, string $changeId, int $deadlineAtMs, Closure $onOutcome): void
    {
        $this->route(CliCommands::CLUSTER_VOTE_REVOKE, $nodeId, $deadlineAtMs, $onOutcome, voterSetNumber: $voterSetNumber, changeId: $changeId);
    }

    /**
     * Asks the current leader how a change of the voter set stands. It starts nothing.
     *
     * @param string $nodeId Validated, nonempty id of the master the change is about, echoed in the answer and not compared
     * @param ?int $voterSetNumber Number of the voter set the change starts from, null while the caller has chosen none
     * @param string $changeId Identifier of the change
     * @param int $deadlineAtMs Absolute UTC deadline for reading the change
     * @param Closure(VoterChangeOutcome|ClusterLeaderCommandEnd): void $onOutcome Terminal callback
     * @throws PeerTransportException When the node id or the identifier is empty, or the number is out of range
     * @throws ClusterDisabledException When cluster mode is disabled
     * @throws ClusterConfigurationException When the node config is missing or invalid
     * @throws EnvException When a cluster env value cannot be read
     * @throws RandomException When the peer transport cannot obtain entropy
     */
    public function voteStatus(string $nodeId, ?int $voterSetNumber, string $changeId, int $deadlineAtMs, Closure $onOutcome): void
    {
        $this->route(
            ClusterCommandConstants::VOTE_STATUS_COMMAND, $nodeId, $deadlineAtMs, $onOutcome, voterSetNumber: $voterSetNumber, changeId: $changeId,
        );
    }

    /**
     * @internal The common decision entry for local calls and requests addressed to this node.
     *
     * @param PeerLeaderCommandDTO $request Command for a specific term
     * @param int $deadlineAtMs Absolute UTC deadline for entering the decision
     * @param Closure(NodeAdmissionOutcome|NodePlacementModeOutcome|NodeUncordonOutcome|VoterChangeOutcome|ClusterLeaderCommandEnd): void $onOutcome
     *        Terminal callback
     * @throws PeerTransportException When a grant names no change
     * @throws ClusterDisabledException When cluster mode is disabled
     * @throws ClusterConfigurationException When the node config is missing or invalid
     * @throws EnvException When a cluster env value cannot be read
     * @throws RandomException When the peer transport cannot obtain entropy; a removal of a vote can have started
     */
    public function execute(PeerLeaderCommandDTO $request, int $deadlineAtMs, Closure $onOutcome): void
    {
        if ($this->peer->requestTimeMs() >= $deadlineAtMs) {
            $onOutcome(ClusterLeaderCommandEnd::Expired);
            return;
        }
        if (!$this->peer->leadsCommandTerm($request->authorityTerm)) {
            $onOutcome(ClusterLeaderCommandEnd::NotLeader);
            return;
        }

        $complete = function (
            NodeAdmissionOutcome|NodePlacementModeOutcome|NodeUncordonOutcome|VoterChangeOutcome $outcome,
        ) use ($request, $deadlineAtMs, $onOutcome): void {
            $onOutcome(
                self::refusedBeforeEffect($outcome)
                    || ($this->peer->requestTimeMs() < $deadlineAtMs && $this->peer->leadsCommandTerm($request->authorityTerm))
                    ? $outcome : ClusterLeaderCommandEnd::Unknown,
            );
        };
        if ($request->command === CliCommands::CLUSTER_JOIN) {
            $admission = $this->cluster->nodeAdmissionControl();
            if ($admission === null) {
                $onOutcome(ClusterLeaderCommandEnd::NotLeader);
                return;
            }
            $complete($admission->admit($request->nodeId));
            return;
        }
        if ($request->command === CliCommands::CLUSTER_UNCORDON) {
            $drains = $this->cluster->nodeDrainControl();
            if ($drains === null) {
                $onOutcome(ClusterLeaderCommandEnd::NotLeader);
                return;
            }
            $drains->open($request->nodeId, $request->cancelDrain === true, $complete);
            return;
        }
        if (in_array($request->command, self::VOTE_COMMANDS, true)) {
            $voters = $this->cluster->voterSetControl();
            if ($voters === null) {
                $onOutcome(ClusterLeaderCommandEnd::NotLeader);
            } elseif ($request->command === ClusterCommandConstants::VOTE_STATUS_COMMAND) {
                $complete($voters->read($request->changeId, $request->voterSetNumber));
            } else {
                $this->startVoterChange($voters, $request, $complete, $onOutcome);
            }
            return;
        }

        $this->placement->change($request->nodeId, NodePlacementMode::Blocked, $complete);
    }

    /**
     * Starts a grant or a removal with a callback that never throws, as {@see VoterSetControl} demands: it is called
     * from the consensus turn of the master. An answer that could not be built or handed over ends as unknown,
     * because the change itself stands whatever became of its answer.
     *
     * A removal writes its record inside the call, so a failure that comes out of it finds the change started. It
     * goes to the log and no further: the control tells the caller the answer on a later turn.
     *
     * Entropy that runs out goes on for both and stops this node. A grant has started nothing by then. A started
     * removal is completed or canceled by the next leader, and the caller, left without an answer or told unknown,
     * reads how it ended.
     *
     * @param VoterSetControl $voters Control of this master
     * @param PeerLeaderCommandDTO $request Command that gives or removes a vote
     * @param Closure(VoterChangeOutcome): void $complete Judges the outcome by the deadline and the term, and tells the caller
     * @param Closure(ClusterLeaderCommandEnd): void $onOutcome Terminal callback
     * @throws PeerTransportException When a grant names no change
     * @throws RandomException When the request to the candidate, or the publication of a removal, cannot obtain entropy
     */
    private function startVoterChange(VoterSetControl $voters, PeerLeaderCommandDTO $request, Closure $complete, Closure $onOutcome): void
    {
        $answer = static function (VoterChangeOutcome $outcome) use ($request, $complete, $onOutcome): void {
            foreach ([static fn () => $complete($outcome), static fn () => $onOutcome(ClusterLeaderCommandEnd::Unknown)] as $tell) {
                try {
                    $tell();
                    return;
                } catch (Throwable $failure) {
                    Logger::error("Leader command {$request->command} for node {$request->nodeId}, change '{$request->changeId}':"
                        . " could not tell its outcome: {$failure->getMessage()}");
                }
            }
        };
        if ($request->command === CliCommands::CLUSTER_VOTE_REVOKE) {
            try {
                $voters->revoke($request->nodeId, $request->voterSetNumber, $request->changeId, $answer);
            } catch (HilosException $failure) {
                Logger::error("Leader command {$request->command} for node {$request->nodeId}, change '{$request->changeId}':"
                    . " failed after its record was saved: {$failure->getMessage()}");
            }
            return;
        }
        try {
            $voters->grant($request->nodeId, $request->voterSetNumber, $request->changeId, $answer);
        } catch (LogicException $failure) {
            throw new PeerTransportException('A vote command names no change of the voter set', previous: $failure);
        }
    }

    /**
     * @param string $command One of the commands supported by the leader
     * @param string $nodeId Validated target id
     * @param int $deadlineAtMs Absolute UTC deadline for entering the decision
     * @param Closure $onOutcome Terminal callback for the chosen command
     * @param ?bool $cancelDrain Consent to end a drain, given for an uncordon alone
     * @param ?int $voterSetNumber Number a change of the voter set starts from, given for a vote command alone
     * @param ?string $changeId Identifier of that change, given for every vote command
     * @throws PeerTransportException When the node id is empty, the command is unsupported or its own fields do not fit it
     * @throws ClusterDisabledException When cluster mode is disabled
     * @throws ClusterConfigurationException When the node config is missing or invalid
     * @throws EnvException When a cluster env value cannot be read
     * @throws RandomException When the peer transport cannot obtain entropy
     */
    private function route(
        string $command, string $nodeId, int $deadlineAtMs, Closure $onOutcome, ?bool $cancelDrain = null,
        ?int $voterSetNumber = null, ?string $changeId = null,
    ): void {
        $leadership = $this->cluster->leadership();
        $leaderId = $leadership->leaderId();
        if ($leaderId === null || !$leadership instanceof LeadershipTerm) {
            $onOutcome(ClusterLeaderCommandEnd::NoLeader);
            return;
        }

        $request = new PeerLeaderCommandDTO($nodeId, $leadership->term(), $command, $cancelDrain, $voterSetNumber, $changeId);
        if ($leaderId === $this->localNodeId) {
            $this->execute($request, $deadlineAtMs, $onOutcome);
        } else {
            $this->peer->forwardLeaderCommand($leaderId, $request, $deadlineAtMs, $onOutcome);
        }
    }
}
