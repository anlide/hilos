<?php

declare(strict_types=1);

namespace Hilos\Cluster\Admission;

use Hilos\Cluster\ClusterNode;
use Hilos\Cluster\ClusterRegistry;
use Hilos\Cluster\Exception\ClusterConfigurationException;
use Hilos\Cluster\Exception\ClusterDisabledException;
use Hilos\Cluster\Placement\NodeCapacities;
use Hilos\Cluster\Placement\NodePlacementReading;
use Hilos\Cluster\Placement\ResourceProfile;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;

/**
 * NodeAdmissionControl - the answer of the leader whether a prepared node is in the cluster, and with which run.
 *
 * A node comes in by itself: it dials the cluster, and the handshake judges its certificate, its markers
 * and its limits. An admission lets nobody past that check and gives no vote. It reads what the handshake
 * ended with and names the run of the node it accepts, so whoever prepared the node learns that this run
 * is in, that it is still on its way, or why it is refused - with no restart of any other node.
 *
 * Only a leader that sees a quorum answers, and only by its own link with the node: a node known from
 * gossip alone, or one whose link was cut, is not accepted. Being ready for placed work is told beside the
 * acceptance and is no condition of it ({@see NodeWorkReadiness}).
 *
 * Framework-first: the starts accepted so far tell a repeated admission from a new one inside this one
 * process - gone with it, read by no worker and no other node - so they are not a Hilos::$rt collection,
 * which would replicate them. They are no second list of who is in the cluster either: that is
 * {@see ClusterRegistry}, and every answer reads it anew.
 */
final class NodeAdmissionControl
{
    /** @var float Slots a node declares at least when it has room for one placed agent */
    private const float MIN_SLOTS = 1.0;

    /** @var array<string, string> Start each node was last accepted with here, keyed by node id */
    private array $admittedStarts = [];

    /**
     * @param string $localNodeId Id of the node this control runs on
     * @param NodeAdmissionMesh $mesh Port that answers for the links and the startup configuration
     */
    public function __construct(
        private readonly string $localNodeId,
        private readonly NodeAdmissionMesh $mesh,
    ) {
    }

    /**
     * Answers whether a node is in the cluster now, and accepts its present run when it is.
     *
     * The answer is given inside this call from what the master already holds: nothing is sent and
     * nothing is waited for. A pending answer is final for this call, and the caller asks again.
     *
     * SCAFFOLD: no caller yet - the command that reaches the leader from any node calls here (HIL-2791).
     *
     * @param string $nodeId Node to admit
     * @return NodeAdmissionOutcome Answer, with the accepted run when the node is in
     * @throws ClusterDisabledException When cluster mode is disabled
     * @throws ClusterConfigurationException When the node config is missing or invalid
     * @throws EnvException When a cluster env value cannot be read
     */
    public function admit(string $nodeId): NodeAdmissionOutcome
    {
        $leadership = Hilos::$cluster->leadership();
        if (!$leadership->amLeader()) {
            return $this->outcome($nodeId, null, NodeAdmissionResult::Refused, NodeAdmissionRefusal::NotLeader);
        }
        if (!$leadership->hasQuorum()) {
            return $this->outcome($nodeId, null, NodeAdmissionResult::Refused, NodeAdmissionRefusal::NoQuorum);
        }

        $registry = Hilos::$cluster->registry();
        $node = $registry->node($nodeId);
        // The route is asked first: a second link to a node that already works is no reason to wait.
        $activeRoute = $nodeId === $this->localNodeId || $this->mesh->hasActiveRoute($nodeId);
        if (!$activeRoute && $this->mesh->hasHandshakeInProgress($nodeId)) {
            return $this->outcome($nodeId, $node, NodeAdmissionResult::Pending);
        }
        // The registry holds a start only while the node is online.
        if ($node === null || $node->start === null || !$activeRoute) {
            $detail = $this->mesh->lastHandshakeRefusal($nodeId);

            return $this->outcome($nodeId, $node, NodeAdmissionResult::Refused, match (true) {
                $detail !== null => NodeAdmissionRefusal::HandshakeRefused,
                $node !== null => NodeAdmissionRefusal::NodeOffline,
                default => NodeAdmissionRefusal::UnknownNode,
            }, $detail);
        }

        $result = match (true) {
            ($this->admittedStarts[$nodeId] ?? null) === $node->start => NodeAdmissionResult::AlreadyAdmitted,
            $node->previousStart !== null => NodeAdmissionResult::Rejoined,
            $this->mesh->isStartupKnownNode($nodeId) => NodeAdmissionResult::AlreadyAdmitted,
            default => NodeAdmissionResult::Admitted,
        };
        $this->admittedStarts[$nodeId] = $node->start;

        return $this->outcome(
            $nodeId, $node, $result, acceptedStart: $node->start, workReadiness: self::workReadiness($registry, $node),
        );
    }

    /**
     * @param ClusterRegistry $registry Registry of this leader
     * @param ClusterNode $node Record of the accepted node
     * @return NodeWorkReadiness Whether the node can take placed work now
     */
    private static function workReadiness(ClusterRegistry $registry, ClusterNode $node): NodeWorkReadiness
    {
        return match ($registry->placementReading($node->nodeId)) {
            NodePlacementReading::Unknown => NodeWorkReadiness::WaitingPlacementMode,
            NodePlacementReading::Blocked => NodeWorkReadiness::PlacementBlocked,
            NodePlacementReading::Open =>
                NodeCapacities::fromTags($node->capabilities)->capacity(ResourceProfile::RESOURCE_SLOTS) >= self::MIN_SLOTS
                    ? NodeWorkReadiness::Ready
                    : NodeWorkReadiness::NoDeclaredCapacity,
        };
    }

    /**
     * @param string $nodeId Node the admission was asked for
     * @param ?ClusterNode $node Record of the node, null when there is none or it was not looked up
     * @param NodeAdmissionResult $result How the leader answers
     * @param ?NodeAdmissionRefusal $refusal Why it refuses, null unless the result is a refusal
     * @param ?string $refusalDetail Reason the handshake was refused with
     * @param ?string $acceptedStart Run of the node that is accepted
     * @param ?NodeWorkReadiness $workReadiness Whether the accepted node can take placed work
     * @return NodeAdmissionOutcome The answer with what is known of the node
     */
    private function outcome(
        string $nodeId,
        ?ClusterNode $node,
        NodeAdmissionResult $result,
        ?NodeAdmissionRefusal $refusal = null,
        ?string $refusalDetail = null,
        ?string $acceptedStart = null,
        ?NodeWorkReadiness $workReadiness = null,
    ): NodeAdmissionOutcome {
        return new NodeAdmissionOutcome(
            nodeId: $nodeId,
            result: $result,
            refusal: $refusal,
            refusalDetail: $refusalDetail,
            nodeName: $node?->name,
            role: $node?->role,
            acceptedStart: $acceptedStart,
            hasVote: $this->mesh->isVoter($nodeId),
            workReadiness: $workReadiness,
        );
    }
}
