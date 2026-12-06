<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Environment\Exception\EnvException;
use Hilos\ProtectedMode\Exception\ProtectedModeException;
use Hilos\Runtime\Exception\Actions\RtActionsCollectionNameNullException;
use Hilos\Runtime\Exception\TruthSource\RtTruthSourceWriteNotAllowedException;

/**
 * The leadership hooks of protected mode: a node taking up or dropping the leader-side role.
 *
 * Split away from {@see ProtectedModeSwitch} because only the clustered coordinator has this
 * role at all - a single node leads nothing. The daemon drives these hooks from its own
 * leadership transitions and must not reach for them through the request seam, or every
 * standalone installation would need a pair of no-op methods to satisfy a contract that
 * means nothing there.
 */
interface ProtectedModeLeadership
{
    /**
     * Marks this node the leader; it now owns the freeze orchestration.
     *
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master is not the truth source
     * @throws EnvException When leadership configuration is invalid
     * @throws PeerTransportException When the local snapshot is invalid
     * @throws ProtectedModeException When the legacy identity cannot be persisted
     */
    public function onBecameLeader(): void;

    /**
     * Marks this node no longer the leader and drops any orchestration it was driving.
     */
    public function onLostLeadership(): void;

    /** Revokes pending local effects and ready when this master loses its quorum. */
    public function onFreezeAuthorityLost(): void;
}
