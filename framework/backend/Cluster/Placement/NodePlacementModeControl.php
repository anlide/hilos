<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Closure;
use Hilos\Cluster\ClusterNode;
use Hilos\Cluster\ClusterRegistry;
use Hilos\Cluster\Exception\ClusterConfigurationException;
use Hilos\Cluster\Exception\ClusterDisabledException;
use Hilos\Cluster\LeadershipTerm;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerPlacementModeDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementModeStatusDTO;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Utils\Logger;
use Random\RandomException;
use WeakMap;

/**
 * NodePlacementModeControl - the command of the leader that opens a node to new placed work or blocks it.
 *
 * The node is the owner of its mode ({@see NodePlacementModeStore}), so the leader changes nothing
 * itself: it orders, and the answer of the node after it wrote the mode down is the confirmation.
 * Only a leader that sees a quorum orders, and only a node whose word about its mode it holds on
 * the current session: the order carries the revision after the highest one that node ever stated,
 * and without a statement there is nothing to follow.
 *
 * One order per node travels at a time, and it leaves only on the session it was decided for and
 * only while this node still leads the term it was decided in ({@see NodePlacementModeMesh}).
 * The leader changes its own node by the same carrying-out, with no frame.
 *
 * A node that lost its file states less than this master remembers of it, and the leader orders the
 * remembered mode back by itself ({@see self::restoreLostModes()}): once per session of the node,
 * through the same mark of an order on its way, so a command and a restoring never travel together.
 * It never opens a node that states it is blocked.
 *
 * Framework-first: the order on its way, the sessions already restored and the nodes waiting for
 * their turn are the bookkeeping of the requests of this one process - gone with it, and read by
 * nobody else - not a Hilos::$rt collection, which would replicate them to workers and nodes.
 */
final class NodePlacementModeControl
{
    /** @var array<string, PeerPlacementModeDTO> Order on its way to each node, keyed by node id */
    private array $ordered = [];

    /** @var WeakMap<object, true> Sessions on which the one restoring of a lost mode is spent */
    private WeakMap $restored;

    /**
     * @var array<string, int> Nodes that state less than this leader remembers and wait to be restored, keyed by
     *                         node id, each with the heartbeats this leader had sent when it noticed the node
     */
    private array $lost = [];

    /** @var ?int Term in which the registry was last looked through for such nodes */
    private ?int $reviewedTerm = null;

    /** @var ?int Version of the registry that was last looked through */
    private ?int $reviewedVersion = null;

    /**
     * @param string $localNodeId Id of the node this control runs on
     * @param NodePlacementModeMesh $mesh Port that hands an order to its node
     */
    public function __construct(
        private readonly string $localNodeId,
        private readonly NodePlacementModeMesh $mesh,
    ) {
        $this->restored = new WeakMap();
    }

    /**
     * Brings a node into the given placement mode and tells how it ended, exactly once.
     *
     * A refusal of the leader, a node that already confirms the mode and the leader's own node are
     * answered inside this call; an order to another node is answered on a later master turn. The
     * mark of an order on its way is taken off before the answer is told, so the caller may send the
     * next command from inside it.
     *
     * An entropy refusal takes no answer away. The one met while the leader's own mode is announced is
     * thrown after the caller was told, because the mode has changed by then and the node has to stop.
     *
     * @param string $nodeId Node whose placement mode to change
     * @param NodePlacementMode $mode Mode the node is to be in
     * @param Closure(NodePlacementModeOutcome): void $onOutcome Told how the command ended
     * @param ?Closure(): bool $mayAdmit Additional permission for a change bound to an exact source start
     * @throws ClusterDisabledException When cluster mode is disabled
     * @throws ClusterConfigurationException When the node config is missing or invalid
     * @throws EnvException When a cluster env value cannot be read
     * @throws RandomException When the order, or the announcement of the leader's own mode, cannot obtain entropy
     */
    public function change(string $nodeId, NodePlacementMode $mode, Closure $onOutcome, ?Closure $mayAdmit = null): void
    {
        $registry = Hilos::$cluster->registry();
        $term = $this->leadingTerm();
        $node = $registry->node($nodeId);
        $refusal = match (true) {
            $term === null => NodePlacementModeRefusal::NotLeader,
            !Hilos::$cluster->leadership()->hasQuorum() => NodePlacementModeRefusal::NoQuorum,
            $node === null => NodePlacementModeRefusal::UnknownNode,
            $node->placementStatedRevision === null => NodePlacementModeRefusal::ModeUnconfirmed,
            default => null,
        };
        if ($refusal === null && $node->placementConfirmed() && $node->placementMode === $mode) {
            $onOutcome(self::outcome($registry, $nodeId, NodePlacementModeResult::Applied, null));
            return;
        }
        if ($refusal === null && isset($this->ordered[$nodeId])) {
            $refusal = NodePlacementModeRefusal::Busy;
        }
        if ($refusal !== null) {
            Logger::warning("Placement mode: the change of node '{$nodeId}' to {$mode->value} is refused: {$refusal->value}");
            $onOutcome(self::outcome($registry, $nodeId, NodePlacementModeResult::Refused, $refusal));
            return;
        }

        $order = new PeerPlacementModeDTO($mode, $node->placementRevision + 1, $term);
        $onEnded = fn (PeerRequestOutcome $outcome) => $this->settle($registry, $nodeId, $order, $outcome, $onOutcome);
        if ($nodeId === $this->localNodeId) {
            if ($mayAdmit !== null && !$mayAdmit()) {
                $onEnded(new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
                return;
            }
            $this->mesh->applyPlacementModeOrder($order, $onEnded);
            return;
        }

        $this->send($nodeId, $order, $onEnded, fn (): bool => $this->stillLeads($term) && ($mayAdmit === null || $mayAdmit()));
    }

    /**
     * Orders the remembered mode back to every node that states less than this master remembers of it.
     *
     * Called on every ordinary turn of the master and cheap on it: the registry is looked through only
     * after it changed or this node won another term, and a node that cannot be ordered yet waits here.
     * Only a leader that sees a quorum restores, one order per node at a time, and a master is ordered
     * only after a heartbeat that followed the moment it was noticed: before it the master does not
     * follow this leader yet and would refuse the one order its session gets.
     *
     * The restoring of a session is spent once an order was handed to it, whatever its answer, and when
     * the node is left as it is; not while this node does not lead, sees no quorum or has another order
     * on its way to the node. A node the order did not bring into the mode stays unconfirmed.
     *
     * @throws ClusterDisabledException When cluster mode is disabled
     * @throws ClusterConfigurationException When the node config is missing or invalid
     * @throws EnvException When a cluster env value cannot be read
     * @throws RandomException When an order cannot obtain entropy
     */
    public function restoreLostModes(): void
    {
        $term = $this->leadingTerm();
        if ($term === null || !Hilos::$cluster->leadership()->hasQuorum()) {
            return;
        }
        $registry = Hilos::$cluster->registry();
        if ($term !== $this->reviewedTerm) {
            // A heartbeat of an earlier term told nobody that this node leads now.
            $this->lost = [];
        }
        if ($term !== $this->reviewedTerm || $registry->version() !== $this->reviewedVersion) {
            $this->reviewedTerm = $term;
            $this->reviewedVersion = $registry->version();
            $heartbeats = $this->mesh->leaderHeartbeatsSent();
            $lost = [];
            foreach ($registry->visitNodes() as $node) {
                if ($node->nodeId !== $this->localNodeId && self::statesLess($node)) {
                    $lost[$node->nodeId] = $this->lost[$node->nodeId] ?? $heartbeats;
                }
            }
            $this->lost = $lost;
        }

        foreach ($this->lost as $nodeId => $heartbeats) {
            $node = $registry->node($nodeId);
            $session = $this->mesh->placementModeSession($nodeId);
            if ($node === null || $session === null || isset($this->restored[$session])) {
                unset($this->lost[$nodeId]);
                continue;
            }
            if (isset($this->ordered[$nodeId])
                || ($node->role === NodeRole::Master && $this->mesh->leaderHeartbeatsSent() <= $heartbeats)) {
                continue;
            }
            unset($this->lost[$nodeId]);
            $this->restore($registry, $node, $session, $term);
        }
    }

    /**
     * Decides what the one restoring of this session of the node is, writes its line and orders.
     *
     * A remembered block is ordered as it is remembered. A remembered open mode is never ordered to a
     * node that states it is blocked, and to a node that states it is open it goes in two orders. The
     * statement may be behind the node: an earlier leader may have blocked it since, with its word
     * still on its way here. So the first order opens at the revision after the stated one, which a
     * node blocked meanwhile is already at or past, and answers with its block untouched. A node that
     * took it follows this leader and can be changed by nobody else, and only then is it ordered to
     * the remembered revision.
     *
     * @param ClusterRegistry $registry Registry of this leader
     * @param ClusterNode $node Record of the node, which states less than this leader remembers
     * @param object $session Session this node holds with it now
     * @param int $term Term this node leads
     * @throws RandomException When the order cannot obtain entropy
     */
    private function restore(ClusterRegistry $registry, ClusterNode $node, object $session, int $term): void
    {
        $stated = $node->placementStatement();
        if ($stated === null) {
            return;
        }
        $remembered = new NodePlacementModeState($node->placementMode, $node->placementRevision);
        $says = "node '{$node->nodeId}' states {$stated->mode->value}, revision {$stated->revision}, "
            . "and this leader remembers {$remembered->mode->value}, revision {$remembered->revision}";
        if ($remembered->mode === NodePlacementMode::Open && $stated->mode === NodePlacementMode::Blocked) {
            $this->restored[$session] = true;
            Logger::warning(
                "Placement mode: {$says}: a node that states blocked is not opened, it stays unconfirmed until a command changes its mode",
            );
            return;
        }

        $first = $remembered->mode === NodePlacementMode::Open ? $stated->revision + 1 : $remembered->revision;
        $then = $first === $remembered->revision ? '' : " and then revision {$remembered->revision}";
        Logger::warning("Placement mode: {$says}: ordering it back to {$remembered->mode->value}, revision {$first}{$then}");
        $this->orderBack($registry, $node->nodeId, $session, $remembered, $first, $term);
    }

    /**
     * Sends one order of a restoring and, once the node took the first of two, the second.
     *
     * @param ClusterRegistry $registry Registry of this leader
     * @param string $nodeId Node that lost its mode
     * @param object $session Session the restoring was decided for
     * @param NodePlacementModeState $remembered Mode and revision this leader remembers of the node
     * @param int $revision Revision of this order: the remembered one, or an earlier one for the first of two
     * @param int $term Term the restoring was decided in
     * @throws RandomException When the order cannot obtain entropy
     */
    private function orderBack(
        ClusterRegistry $registry, string $nodeId, object $session, NodePlacementModeState $remembered, int $revision, int $term,
    ): void {
        $order = new PeerPlacementModeDTO($remembered->mode, $revision, $term);
        $this->send(
            $nodeId,
            $order,
            function (PeerRequestOutcome $outcome) use ($registry, $nodeId, $session, $remembered, $order, $term): void {
                if ($outcome->outcome !== DeliveryOutcome::NotDelivered) {
                    $this->restored[$session] = true;
                }
                $this->settle(
                    $registry,
                    $nodeId,
                    $order,
                    $outcome,
                    function (NodePlacementModeOutcome $ended) use ($registry, $nodeId, $session, $remembered, $order, $term): void {
                        if ($ended->result === NodePlacementModeResult::Applied && $order->revision < $remembered->revision
                            && $this->mesh->placementModeSession($nodeId) === $session) {
                            $this->orderBack($registry, $nodeId, $session, $remembered, $remembered->revision, $term);
                        }
                    },
                );
            },
            fn (): bool => $this->stillLeads($term) && self::stillLost($registry->node($nodeId), $remembered),
        );
    }

    /**
     * Hands an order to the mesh under the mark of an order on its way, taken off before its end is told.
     *
     * @param string $nodeId Node the order is for
     * @param PeerPlacementModeDTO $order Order to send
     * @param Closure(PeerRequestOutcome): void $onEnded Told once how the order ended, on a later master turn
     * @param Closure(): bool $mayAdmit Whether the order may still take its place in the session
     * @throws RandomException When the order cannot obtain entropy
     */
    private function send(string $nodeId, PeerPlacementModeDTO $order, Closure $onEnded, Closure $mayAdmit): void
    {
        $this->ordered[$nodeId] = $order;
        $this->mesh->orderPlacementMode(
            $nodeId,
            $order,
            function (PeerRequestOutcome $outcome) use ($nodeId, $order, $onEnded): void {
                if (($this->ordered[$nodeId] ?? null) !== $order) {
                    return;
                }
                unset($this->ordered[$nodeId]);
                $onEnded($outcome);
            },
            $mayAdmit,
        );
    }

    /**
     * @param int $term Term an order was decided in
     * @return bool Whether this node still leads that term; false too when its authority cannot be read
     */
    private function stillLeads(int $term): bool
    {
        try {
            return $this->leadingTerm() === $term;
        } catch (EnvException $failure) {
            Logger::warning("Placement mode: cannot read the authority of an order: {$failure->getMessage()}");
            return false;
        }
    }

    /**
     * @param ClusterNode $node Record of a node
     * @return bool Whether the node states, on its current session, an earlier revision than it once did
     */
    private static function statesLess(ClusterNode $node): bool
    {
        return $node->placementStatedRevision !== null && $node->placementStatedRevision < $node->placementRevision;
    }

    /**
     * @param ?ClusterNode $node Record of the node now, null once the registry has none
     * @param NodePlacementModeState $remembered Mode and revision a restoring was decided to bring back
     * @return bool Whether the node still states less than that very state and, for an open one, still states open
     */
    private static function stillLost(?ClusterNode $node, NodePlacementModeState $remembered): bool
    {
        return $node !== null && self::statesLess($node)
            && $node->placementMode === $remembered->mode && $node->placementRevision === $remembered->revision
            && ($remembered->mode !== NodePlacementMode::Open || $node->placementStatedMode === NodePlacementMode::Open);
    }

    /**
     * @return ?int Term this node leads, null when it does not lead
     * @throws EnvException When the cluster-enabled flag value is invalid
     */
    private function leadingTerm(): ?int
    {
        $leadership = Hilos::$cluster->leadership();

        return $leadership instanceof LeadershipTerm && $leadership->amLeader() ? $leadership->term() : null;
    }

    /**
     * Reads the answer to an order, writes the line of the leader and tells the caller.
     *
     * @param ClusterRegistry $registry Registry of this leader
     * @param string $nodeId Node the order was for
     * @param PeerPlacementModeDTO $order Order that ended
     * @param PeerRequestOutcome $outcome Answer of the node, or how the delivery ended
     * @param Closure(NodePlacementModeOutcome): void $onOutcome Told how the command ended
     */
    private function settle(
        ClusterRegistry $registry, string $nodeId, PeerPlacementModeDTO $order, PeerRequestOutcome $outcome, Closure $onOutcome,
    ): void {
        $ordered = "{$order->mode->value}, revision {$order->revision}, term {$order->authorityTerm}";
        $status = $outcome->reply;
        $answered = $status instanceof PeerPlacementModeStatusDTO;
        if ($outcome->outcome === DeliveryOutcome::Done && $answered && $status->mode === $order->mode && $status->revision === $order->revision) {
            Logger::info("Placement mode: node '{$nodeId}' took the order of {$ordered}");
            $onOutcome(self::outcome($registry, $nodeId, NodePlacementModeResult::Applied, null));
            return;
        }
        if ($outcome->outcome === DeliveryOutcome::Refused || ($outcome->outcome === DeliveryOutcome::Done && $answered)) {
            $said = match (true) {
                $outcome->reason !== null => $outcome->reason->value,
                $answered => "it is {$status->mode->value}, revision {$status->revision}",
                default => 'it answered with no state',
            };
            Logger::warning("Placement mode: node '{$nodeId}' refused the order of {$ordered}: {$said}");
            $onOutcome(self::outcome($registry, $nodeId, NodePlacementModeResult::Refused, NodePlacementModeRefusal::NodeRefused));
            return;
        }

        $ended = $outcome->outcome === DeliveryOutcome::Done ? 'without placement status' : $outcome->outcome->value;
        Logger::warning("Placement mode: the order of {$ordered} to node '{$nodeId}' ended {$ended}, its result is unknown");
        $onOutcome(self::outcome($registry, $nodeId, NodePlacementModeResult::Unknown, null,
            in_array($outcome->outcome, [DeliveryOutcome::NotDelivered, DeliveryOutcome::Expired], true)));
    }

    /**
     * @param ClusterRegistry $registry Registry of this leader
     * @param string $nodeId Node the command was for
     * @param NodePlacementModeResult $result How the command ended
     * @param ?NodePlacementModeRefusal $refusal Why it was refused, null unless the result is a refusal
     * @param bool $orderNotHandled Whether the order could not reach its handler
     * @return NodePlacementModeOutcome The end of the command with what the registry holds of the node now
     */
    private static function outcome(
        ClusterRegistry $registry, string $nodeId, NodePlacementModeResult $result, ?NodePlacementModeRefusal $refusal,
        bool $orderNotHandled = false,
    ): NodePlacementModeOutcome {
        $node = $registry->node($nodeId);

        return new NodePlacementModeOutcome(
            $result, $refusal, $node?->placementMode, $node?->placementRevision, $node?->placementConfirmed() === true, $orderNotHandled,
        );
    }
}
