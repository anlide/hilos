<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Random\RandomException;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\Exception\InvalidArgumentException;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Environment\Exception\EnvException;
use Hilos\HilosException;
use Hilos\ProtectedMode\DTO\ProtectedModeCircleSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeDisableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeEnableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModePassSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeProgressSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeRefreezeSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeVerifySignalData;
use Hilos\Runtime\Exception\Actions\RtActionsCollectionNameNullException;
use Hilos\Runtime\Exception\TruthSource\RtTruthSourceWriteNotAllowedException;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Socket\Client\WorkerClient;

/**
 * The initiator side of protected mode: what an initiator's own daemon can ask for.
 *
 * An initiator agent never talks to this seam directly - it queues its request as a signal,
 * its worker forwards the frame to its own master daemon, and the daemon hands the payload
 * here ({@see WorkerClient}). What happens next is a topology decision the agent must not know
 * about: {@see ClusterProtectedMode} routes the request to the leader and drives the peer rounds,
 * while {@see StandaloneProtectedMode} freezes the single node on the spot. Both live behind this
 * interface so the request path above it is one path.
 */
interface ProtectedModeSwitch
{
    /**
     * Asks for the freeze that protects a destructive operation.
     *
     * @param ProtectedModeEnableSignalData $data Initiator identity and the operation the freeze protects
     * @param ?int $deadlineAtMs Recipient deadline in UTC milliseconds
     * @param ?PeerRequestReply $reply Exact originating request's response
     * @throws EnvException When the cluster-enabled flag value is invalid
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws PeerTransportException When the cluster descriptor has no barrier generation
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     */
    public function requestEnable(ProtectedModeEnableSignalData $data, ?int $deadlineAtMs = null, ?PeerRequestReply $reply = null): void;

    /**
     * Asks to lift the freeze once the destructive operation has finished.
     *
     * Both the single-node and clustered implementations authorize the release by the carried
     * agent type and index. The cluster uses the same identity after the agent changes nodes.
     *
     * @param ProtectedModeDisableSignalData $data Identity of the agent asking for the release
     * @param ?int $deadlineAtMs Recipient deadline in UTC milliseconds
     * @param ?PeerRequestReply $reply Exact originating request's response
     * @throws EnvException When the cluster-enabled flag value is invalid
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     * @throws EventLoopException When the local work deadline cannot be scheduled
     */
    public function requestDisable(ProtectedModeDisableSignalData $data, ?int $deadlineAtMs = null, ?PeerRequestReply $reply = null): void;

    /**
     * Asks to open the verification window once the destructive operation has finished.
     *
     * The step {@see requestDisable()} used to be reached in: the operation is over, the system
     * stays closed to everyone, and a hand-picked circle is let in by pass to confirm it came
     * back. Authorized exactly like the release, and fail-closed on the phase - only a freeze
     * that reached {@see ProtectedModeRuntime::PHASE_ACTIVE} has an operation to verify.
     *
     * @param ProtectedModeVerifySignalData $data Identity of the agent asking for the window
     * @throws EnvException When the cluster-enabled flag value is invalid
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function requestVerify(ProtectedModeVerifySignalData $data): void;

    /**
     * Reports that the operation the freeze protects has moved.
     *
     * The proof of life a stuck-freeze watchdog reads, and the one request here that changes no
     * phase and answers nobody: it stamps {@see ProtectedModeRuntime::$progressAt} and stops. The
     * moment is taken by the master that owns the row rather than from this payload, so the mark
     * travels as a bare fact and a node with a skewed clock cannot push another node's silence
     * threshold around.
     *
     * Unlike every other request here it is not fail-closed on a phase: a mark that arrives under
     * no freeze, or one phase later than the sender thought, is dropped or written harmlessly.
     * The cost of a lost mark is a false alarm on an honest long operation, which is a message;
     * the cost of a refused freeze is a system nobody can get back.
     *
     * @param ProtectedModeProgressSignalData $data Identity of the agent reporting the progress
     * @throws EnvException When the cluster-enabled flag value is invalid
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     */
    public function requestProgress(ProtectedModeProgressSignalData $data): void;

    /**
     * Asks to record one more pass for the verification window in flight.
     *
     * Only the hash reaches this seam; the clear key stays in the operator's terminal. Refused
     * unless the mode is on {@see ProtectedModeRuntime::PHASE_VERIFYING}: a pass minted for a
     * window that is not open would sit on the row waiting for one.
     *
     * @param ProtectedModePassSignalData $data Minting agent identity and the hash of the pass
     * @throws EnvException When the cluster-enabled flag value is invalid
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function requestPass(ProtectedModePassSignalData $data): void;

    /**
     * Requests the admission earned by a pass presented on this master's 101 path (HIL-1305).
     *
     * @param string $passHash Hash of the presented pass
     * @param string $sessionTokenHash Hash of the verifier session
     * @throws EnvException When cluster leader lookup is unavailable
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function requestAdmit(string $passHash, string $sessionTokenHash): void;

    /**
     * Hands over the verifier circle photographed under the freeze, whole (HIL-643).
     *
     * The one request here that carries a reading rather than a decision: the circle table and the
     * live connections are both readable only from a worker, and the row they answer onto is the
     * master's. What arrives is hashes and a count, never an address.
     *
     * The photograph is written whole after the mode settles. A full cluster freeze accepts the
     * first photograph of its exact generation, including an empty one.
     *
     * @param ProtectedModeCircleSignalData $data Initiator identity and the circle photographed for it
     * @throws EnvException When the cluster-enabled flag value is invalid
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws HilosException When the photograph cannot be committed to local runtime
     */
    public function requestCircle(ProtectedModeCircleSignalData $data): void;

    /**
     * Asks to close the system again from the verification window, voiding every pass.
     *
     * The other exit from the window, and the reason the operator can act on what the verifiers
     * found without first opening the system to real users. Refused unless the mode is on
     * {@see ProtectedModeRuntime::PHASE_VERIFYING}. The close is an entry like any other
     * (HIL-1128): the row goes back to activating, and the close is answered by the row reaching
     * active once the agents have stopped again.
     *
     * @param ProtectedModeRefreezeSignalData $data Identity of the agent asking to close back
     * @throws EnvException When the cluster-enabled flag value is invalid
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws PeerTransportException When the cluster descriptor has no barrier generation
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function requestRefreeze(ProtectedModeRefreezeSignalData $data): void;

    /**
     * Hears that this node's roster has stopped for the freeze being entered (HIL-1012).
     *
     * The roster is stopped in portions of up to 64 agents per master pass ({@see ProtectedModeAgentFreezer}), so the
     * moment the node may say "frozen" is no longer the moment the stop was asked for: it is this
     * one. Whatever a switch says about the freeze taking hold - ready to the initiator, quiesced
     * to the leader, the leader counting itself - is said from here, including a repeat enable from
     * the verification window whose row is activating again (HIL-1057). Heard for every stop walk,
     * and every one of them runs on activating, the one that closes the verification window back
     * included (HIL-1128). The phase no longer tells them apart: the switch remembers whether the
     * walk in flight owes the initiator a ready, and a walk that closes a window back owes nobody.
     *
     * @throws EnvException When the cluster-enabled flag value is invalid during initiator placement lookup
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws PeerTransportException When the slave acknowledgement is invalid
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    public function onRosterStopped(): void;

    /**
     * Hears that this node's roster is back for the lift in flight (HIL-1012).
     *
     * The mirror of {@see onRosterStopped()}. Two lifts end here - the verification window and the
     * final one - and the phase on the row says which: what a switch finishes is
     * {@see ProtectedModeExecutor::finishVerifying()} for the first and
     * {@see ProtectedModeExecutor::finishLift()} for the second. "Back" means every remembered agent
     * has been asked for, not that every worker has reported it: the lift never waited for those
     * reports, and waiting for them here would be a second wait of the kind this step removes.
     *
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master is not the truth source
     * @throws EnvException When leadership configuration is invalid
     * @throws PeerTransportException When the slave acknowledgement is invalid
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    public function onRosterResumed(): void;
}
