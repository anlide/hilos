<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Random\RandomException;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\Exception\InvalidArgumentException;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Topic\FreezeApplied;
use Hilos\Cluster\Peer\Topic\FreezeIntent;
use Hilos\Cluster\Peer\Topic\FreezeIntentPosition;
use Hilos\Environment\Exception\EnvException;
use Hilos\HilosException;
use Hilos\ProtectedMode\DTO\ProtectedModeDisableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeEnableSignalData;
use Hilos\Runtime\Exception\Actions\RtActionsCollectionNameNullException;
use Hilos\Runtime\Exception\TruthSource\RtTruthSourceWriteNotAllowedException;

/**
 * Protected-mode initiator and window action handlers, plus wakes when peer facts change.
 * The freeze topic offers ordered facts. The coordinator decides which local effect they authorize.
 */
interface ProtectedModeCoordinator
{
    /**
     * @param bool $windowChanged Only the source's window input changed
     * @param bool $revoked A source snapshot replaced its previous copy or the copy lost freshness
     */
    public function onFreezeTopicChanged(bool $windowChanged = false, bool $revoked = false): void;

    /**
     * @param PeerNodeSession $held Exact source of the accepted snapshot or change
     * @param FreezeIntent $intent Complete intent installed in the fresh peer copy
     * @throws EnvException When current leadership cannot be read
     */
    public function onFreezeIntentAccepted(PeerNodeSession $held, FreezeIntent $intent): void;

    /**
     * @param PeerNodeSession $held Exact source of the accepted snapshot or change
     * @param FreezeApplied $fact Applied fact just accepted into the fresh copy
     * @throws EnvException When current leadership cannot be read
     */
    public function onFreezeAppliedAccepted(PeerNodeSession $held, FreezeApplied $fact): void;

    /**
     * @param PeerNodeSession $held Exact recipient when the position was assigned
     * @param ?FreezeIntentPosition $intent Decision identity and generation carried by that position
     */
    public function onFreezeIntentPositioned(PeerNodeSession $held, ?FreezeIntentPosition $intent): void;

    /** @param PeerNodeSession $held Ready peer session whose owner may join an open full barrier */
    public function onFreezeSessionReady(PeerNodeSession $held): void;

    /**
     * @param int $now Monotonic observation time in seconds
     * @throws EnvException When the leadership or timeout configuration is invalid
     * @throws PeerTransportException When a snapshot or acknowledgement is invalid
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master is not the truth source
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws HilosException When an accepted window's runtime update cannot be prepared
     * @throws InvalidArgumentException When an accepted window's runtime sync cannot be named
     */
    public function tickSlaveSync(int $now): void;

    /**
     * Handles an initiator's request to freeze the cluster for a destructive operation.
     *
     * Arrives on the leader; the leader records the carried fields and drives the two-phase freeze.
     *
     * @param string $fromNodeId Node id of the initiator that sent the request
     * @param ProtectedModeEnableSignalData $data Initiator identity and the operation the freeze protects
     * @param ?PeerNodeSession $held Exact session of a peer caller
     * @param ?PeerRequestReply $reply Original peer request's answer
     * @throws EnvException When the cluster-enabled flag value is invalid during initiator placement lookup
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws PeerTransportException When the cluster descriptor has no barrier generation
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     */
    public function onEnable(
        string $fromNodeId, ProtectedModeEnableSignalData $data, ?PeerNodeSession $held = null, ?PeerRequestReply $reply = null,
    ): void;

    /**
     * @param PeerNodeSession $held Exact session of the requesting node
     * @param int $term Authority named by the request
     * @param ProtectedModeDisableSignalData $data Initiator identity and release condition
     * @param PeerRequestReply $reply Original session response after release publication
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     * @throws EventLoopException When the local work deadline cannot be scheduled
     */
    public function onPeerDisable(PeerNodeSession $held, int $term, ProtectedModeDisableSignalData $data, PeerRequestReply $reply): void;
}
