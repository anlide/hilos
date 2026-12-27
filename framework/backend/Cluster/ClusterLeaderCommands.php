<?php

declare(strict_types=1);

namespace Hilos\Cluster;

use Closure;
use Hilos\Cluster\Admission\NodeAdmissionOutcome;
use Hilos\Cluster\Exception\ClusterConfigurationException;
use Hilos\Cluster\Exception\ClusterDisabledException;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerLeaderCommandDTO;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementModeControl;
use Hilos\Cluster\Placement\NodePlacementModeOutcome;
use Hilos\Constants\CliCommands;
use Hilos\Environment\Exception\EnvException;
use Random\RandomException;

/** Routes one operator command to the leader known when the daemon accepts it. */
final readonly class ClusterLeaderCommands
{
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
     * @internal A refusal before admission or a placement order remains conclusive even if authority changes later.
     *
     * @param NodeAdmissionOutcome|NodePlacementModeOutcome $outcome Decision from the addressed leader
     * @return bool Whether the command was refused before it could have an effect
     */
    public static function refusedBeforeEffect(NodeAdmissionOutcome|NodePlacementModeOutcome $outcome): bool
    {
        return $outcome instanceof NodeAdmissionOutcome ? $outcome->refusal !== null : $outcome->refusedBeforeOrder();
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
     * @internal The common decision entry for local calls and requests addressed to this node.
     *
     * @param PeerLeaderCommandDTO $request Command for a specific term
     * @param int $deadlineAtMs Absolute UTC deadline for entering the decision
     * @param Closure(NodeAdmissionOutcome|NodePlacementModeOutcome|ClusterLeaderCommandEnd): void $onOutcome Terminal callback
     * @throws ClusterDisabledException When cluster mode is disabled
     * @throws ClusterConfigurationException When the node config is missing or invalid
     * @throws EnvException When a cluster env value cannot be read
     * @throws RandomException When the peer transport cannot obtain entropy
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

        $complete = function (NodeAdmissionOutcome|NodePlacementModeOutcome $outcome) use ($request, $deadlineAtMs, $onOutcome): void {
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

        $this->placement->change($request->nodeId, NodePlacementMode::Blocked, $complete);
    }

    /**
     * @param string $command One of the commands supported by the leader
     * @param string $nodeId Validated target id
     * @param int $deadlineAtMs Absolute UTC deadline for entering the decision
     * @param Closure $onOutcome Terminal callback for the chosen command
     * @throws PeerTransportException When the node id is empty or the command is unsupported
     * @throws ClusterDisabledException When cluster mode is disabled
     * @throws ClusterConfigurationException When the node config is missing or invalid
     * @throws EnvException When a cluster env value cannot be read
     * @throws RandomException When the peer transport cannot obtain entropy
     */
    private function route(string $command, string $nodeId, int $deadlineAtMs, Closure $onOutcome): void
    {
        $leadership = $this->cluster->leadership();
        $leaderId = $leadership->leaderId();
        if ($leaderId === null || !$leadership instanceof LeadershipTerm) {
            $onOutcome(ClusterLeaderCommandEnd::NoLeader);
            return;
        }

        $request = new PeerLeaderCommandDTO($nodeId, $leadership->term(), $command);
        if ($leaderId === $this->localNodeId) {
            $this->execute($request, $deadlineAtMs, $onOutcome);
        } else {
            $this->peer->forwardLeaderCommand($leaderId, $request, $deadlineAtMs, $onOutcome);
        }
    }
}
