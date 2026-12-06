<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Random\RandomException;
use Hilos\Core\EventLoop\Exception\EventLoopException;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Topic\FreezeApplied;
use Hilos\Cluster\Peer\Topic\FreezeIntentPosition;
use Hilos\Environment\Exception\EnvException;
use Hilos\ProtectedMode\DTO\ProtectedModeEnableSignalData;
use Hilos\Runtime\Exception\Actions\RtActionsCollectionNameNullException;
use Hilos\Runtime\Exception\TruthSource\RtTruthSourceWriteNotAllowedException;

/**
 * Protected-mode initiator and window action handlers, plus wakes when peer facts change.
 * The freeze topic offers ordered facts. The coordinator decides which local effect they authorize.
 */
interface ProtectedModeCoordinator
{
    /** Cues guarded work after a topic, session, or authority change. */
    public function onFreezeTopicChanged(): void;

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
     */
    public function tickSlaveSync(int $now): void;

    /**
     * Handles an initiator's request to freeze the cluster for a destructive operation.
     *
     * Arrives on the leader; the leader records the carried fields and drives the two-phase freeze.
     *
     * @param string $fromNodeId Node id of the initiator that sent the request
     * @param ProtectedModeEnableSignalData $data Initiator identity and the operation the freeze protects
     * @throws EnvException When the cluster-enabled flag value is invalid during initiator placement lookup
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws PeerTransportException When the cluster descriptor has no barrier generation
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function onEnable(string $fromNodeId, ProtectedModeEnableSignalData $data): void;

    /**
     * @param PeerNodeSession $held Exact owner session that sent the ready
     * @throws EnvException When current leadership cannot be read
     */
    public function onReady(PeerNodeSession $held): void;

    /**
     * Handles the leader's refusal to freeze for this node's initiator (HIL-909).
     *
     * Arrives on the initiator's node; the refusal is relayed to the initiator agent, which stops
     * waiting for a ready that is not coming and reports the reason.
     *
     * @param PeerNodeSession $held Exact session that sent the refusal
     * @param string $reason Human-readable operator-facing refusal reason
     * @throws EnvException When current leadership cannot be read
     */
    public function onRefused(PeerNodeSession $held, string $reason): void;

    /**
     * Handles an initiator's request to lift the freeze once its operation has finished.
     *
     * Arrives on the leader; the leader drives the cluster-wide release.
     *
     * @param string $fromNodeId Node id of the initiator that released the freeze
     * @param string $agentType Initiator agent type
     * @param ?int $agentIndex Initiator index, or null for a singleton
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     */
    public function onDisable(string $fromNodeId, string $agentType, ?int $agentIndex): void;

    /**
     * Handles the move into the verification window.
     *
     * The one frame of the set that travels in both directions, because the verification window
     * is asked for and ordered by the same word: on the leader it arrives from the initiator's
     * node and is fanned onward, on a follower it arrives from the leader and is applied. Which
     * of the two a node is doing is not carried in the frame - it is what that node already knows
     * about itself, exactly as the enable/quiesce pair splits the same knowledge across two names.
     *
     * @param string $fromNodeId Node id the frame came from
     * @param string $agentType Initiator agent type
     * @param ?int $agentIndex Initiator index, or null for a singleton
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws EnvException When the cluster-enabled flag value is invalid during leader lookup
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function onVerify(string $fromNodeId, string $agentType, ?int $agentIndex): void;

    /**
     * Handles a progress mark from the agent that initiated the freeze.
     *
     * Arrives on the leader only, and travels in that one direction: the mark is read by the
     * watchdog, which runs on the leader, so no follower has any use for it. The frame carries
     * nothing but its sender - what the leader records is its own clock reading, so a node whose
     * clock is wrong cannot decide how long another node's freeze may stay silent.
     *
     * @param string $fromNodeId Node id the frame came from
     * @param string $agentType Initiator agent type
     * @param ?int $agentIndex Initiator index, or null for a singleton
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws EnvException When current leadership cannot be read
     */
    public function onProgress(string $fromNodeId, string $agentType, ?int $agentIndex): void;

    /**
     * Handles one minted pass, either asked for by the initiator or fanned out by the leader.
     *
     * Carries the hash only. The admission it later earns travels on its own frame (HIL-1305);
     * an accept key still means something only on the node holding that connection.
     *
     * @param string $fromNodeId Node id the frame came from
     * @param string $agentType Initiator agent type
     * @param ?int $agentIndex Initiator index, or null for a singleton
     * @param string $passHash SHA-256 of the minted pass
     * @throws EnvException When the cluster-enabled flag value is invalid during leader lookup
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function onPass(string $fromNodeId, string $agentType, ?int $agentIndex, string $passHash): void;

    /**
     * Handles a code admission from a 101 master or the leader (HIL-1305).
     *
     * @param string $fromNodeId Node id that sent the admission
     * @param string $passHash Hash of the presented pass
     * @param string $sessionTokenHash Hash of the verifier session
     * @throws EnvException When cluster leader lookup is unavailable
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function onAdmit(string $fromNodeId, string $passHash, string $sessionTokenHash): void;

    /**
     * Handles the verifier circle photographed at the freeze, either sent by the initiator's node
     * or fanned out by the leader.
     *
     * The photograph replaces whatever circle the row held, so a repeat - the sender receiving its
     * own photograph back from the leader - writes the same thing twice and changes nothing.
     *
     * @param string $fromNodeId Node id the frame came from
     * @param string $agentType Initiator agent type
     * @param ?int $agentIndex Initiator index, or null for a singleton
     * @param VerifierCircleSnapshot $snapshot The circle as the initiator's node photographed it
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws EnvException When the cluster-enabled flag value is invalid during leader lookup
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function onCircle(string $fromNodeId, string $agentType, ?int $agentIndex, VerifierCircleSnapshot $snapshot): void;

    /**
     * Handles the close-back out of the verification window, from the initiator's node to the leader.
     *
     * The leader closes the window by running the quiesce round again (HIL-1128); no follower is
     * sent this frame.
     *
     * @param string $fromNodeId Node id the frame came from
     * @param string $agentType Initiator agent type
     * @param ?int $agentIndex Initiator index, or null for a singleton
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws PeerTransportException When the cluster descriptor has no barrier generation
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     */
    public function onRefreeze(string $fromNodeId, string $agentType, ?int $agentIndex): void;
}
