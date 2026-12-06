<?php

declare(strict_types=1);

namespace Hilos\Cluster;

use Closure;
use Generator;
use Hilos\Cluster\Exception\ClusterException;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Topic\SourceInterestPicture;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Random\RandomException;

/**
 * Outbound peer port a node tells the mesh what it reads through.
 *
 * A port of its own rather than a method on {@see RtSyncMesh}, because the two speak for
 * different sides of the same collection: that one announces a WRITE made here, this one
 * announces that this node would like to hear about writes made elsewhere. Nothing that
 * announces a write has any business knowing who is listening.
 *
 * It exists for the reason every mesh port in this framework does — the announcing side stays
 * logic a test can drive with a fake instead of a listener and a live link. The {@see PeerServer}
 * implements it, the daemon master calls it on the pass where the union of what its workers read
 * has moved ({@see AgentManagerDaemon::consumeChangedReaderInterest()}).
 *
 * There is no addressed form: every peer keeps the same map, so a node that becomes the owner of
 * a collection later already knows who was waiting for it.
 */
interface SourceInterestMesh
{
    /**
     * @param SourceInterestPicture $picture Replacement for both collection lists
     * @param Closure(?int): void $begin Registers the version before addressing begins, null when unchanged
     * @param Closure(int): (void|Generator<int, void>) $complete Releases the barrier after every original recipient was visited
     * @throws ClusterException When the interest topic cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function announceSourceInterest(SourceInterestPicture $picture, Closure $begin, Closure $complete): void;
}
