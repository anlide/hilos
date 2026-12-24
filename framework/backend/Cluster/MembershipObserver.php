<?php

declare(strict_types=1);

namespace Hilos\Cluster;

use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;
use Hilos\Core\Exception\InvalidFormatException;

use Hilos\Core\Daemon\DaemonManager;

/**
 * Seam that receives cluster membership transitions as they happen.
 *
 * The peer transport owns the membership side effects (it merges peers into the
 * master registry and gossips the change), while the daemon wants to react to
 * joins, departures and other record changes without polling the registry.
 * {@see ClusterContext} forwards each observation to the registered observer.
 * The {@see DaemonManager} registers at start and exposes project-overridable
 * hooks. The registry remains a data structure with no observer of its own.
 */
interface MembershipObserver
{
    /**
     * @param ClusterNode $node Node that joined (or came back online)
     * @throws EventLoopException When a placement retry deadline cannot be armed
     */
    public function onNodeJoined(ClusterNode $node): void;

    /**
     * @param ClusterNode $node Node that left (went offline)
     * @throws InvalidFormatException When a pending page recovery address is malformed
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    public function onNodeLeft(ClusterNode $node): void;

    /**
     * Reports an accepted new or changed record that is neither a join nor a departure.
     *
     * Two things arrive here: a record of a node that is offline here, and a change in what is
     * known of a node's placement mode - its value or whether the node confirms it - be the
     * node online or not, this node itself included.
     *
     * @param ClusterNode $node Current record from the local registry
     */
    public function onNodeRecordChanged(ClusterNode $node): void;
}
