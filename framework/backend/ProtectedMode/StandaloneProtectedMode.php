<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Closure;
use Generator;
use Hilos\Constants\TimeConstants;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\HilosException;
use Hilos\Runtime\Exception\RtWriteBackpressureException;
use Hilos\Runtime\Exception\State\RtRowCodecNotSupportedException;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\Worker\WorkerCircleWork;
use Hilos\Runtime\RtPreparedDraft;
use Hilos\Runtime\RtRowValues;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Hilos;
use Hilos\ProtectedMode\DTO\ProtectedModeCircleSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeDisableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeEnableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModePassSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeProgressSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\ProtectedMode\DTO\ProtectedModeRefreezeSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeVerifySignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeWindowSignalData;
use Hilos\ProtectedMode\ProtectedModeRefusalCopy;
use Hilos\Runtime\Exception\Actions\RtActionsCollectionNameNullException;
use Hilos\Runtime\Exception\TruthSource\RtTruthSourceWriteNotAllowedException;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\View\Actions\Item\ProtectedModeRuntimeActions;
use Hilos\Runtime\View\Item\ProtectedModeRuntime;
use Hilos\Utils\Logger;
use LogicException;
use stdClass;
use Throwable;
use WeakReference;

/**
 * The single-node protected mode: ordinary freeze and direct verification window.
 *
 * It is the {@see ClusterProtectedMode} state machine with everything peer-shaped removed. With no
 * followers there is no quiesce round to wait for and no pendingNodes to track, and with no
 * leadership there is nothing to gate on, so an ordinary entry collapses into one walk: freeze the
 * node, and once its roster has stopped ({@see onRosterStopped()}) mark it active and tell the
 * initiator to go. The local half is shared verbatim with the clustered path - the same
 * {@see ProtectedModeExecutor} writes the same {@see ProtectedModeRuntime} row and stops the same
 * agents. Direct entry is single-node only: it writes verifying immediately, leaves agents running,
 * and completes its visitor and personal frames after the worker's circle photograph arrives.
 *
 * Two guards mirror the cluster's for the same reasons. A repeat enable is never re-run while the
 * roster is still standing, because re-entering the freeze re-rolls the stopped-agent roster the
 * release resumes against and would strand agents. From the verification window, where that roster
 * has been returned, a repeat enable is an entry again under the initiator the enable names, and
 * ready comes from {@see onRosterStopped()} (HIL-1057). The initiator of a freeze that already
 * stands on active is answered ready instead of dropped, and anyone else is refused with a reason
 * ({@see answerFreezeAlreadyHeld()}, HIL-909). That ready is honest because active is written only
 * at the end of a walk, the close back from the window included (HIL-1128).
 * A release is honored only for the agent recorded as the initiator: on one node the cluster's
 * node-id check compares a node against itself and authorizes nothing, so the agent identity is
 * the only thing left that distinguishes the initiator from any other agent that might resume the
 * system mid-restore.
 *
 * The verification window adds three more requests - open it, mint a pass into it, close back out
 * of it - and they authorize by that same recorded agent identity. Each also refuses from the wrong
 * phase, which the enable and disable pair never had to: those two are the ends of the ladder, while
 * a verify raised twice or a pass minted for a window nobody opened would move the phase behind the
 * operator's back.
 *
 * Entering without a mounted runtime row is refused loudly instead of silently doing nothing: the
 * initiator waits for ready before it starts destroying anything, so a refusal - delivered to it
 * with its reason since HIL-909 - ends that wait with nothing destroyed, while a silent no-op that
 * still reported ready would run a restore over a live system.
 *
 * A switch built over a freeze that is already standing takes it over ({@see adoptStandingFreeze()}).
 * The freeze held in memory dies with the master, while the row comes back from disk, so a node
 * restarted under a freeze would otherwise drop every request of the initiator the row records and
 * open to nothing but a hand on the freeze file. It is this node's counterpart of a cluster leader
 * change, where the successor takes over the freeze its node is under (HIL-1510).
 */
final class StandaloneProtectedMode implements ProtectedModeSwitch
{
    /** @var ProtectedModeExecutor Local-node port that writes the phase and stops or resumes agents */
    private ProtectedModeExecutor $executor;

    /** @var ?ProtectedModeQuiesceData Freeze this node is holding, or null when idle */
    private ?ProtectedModeQuiesceData $activeFreeze = null;

    /**
     * @var bool Whether the walk in flight owes the initiator a ready - an entry does, the close
     *     back from the window does not (HIL-1128)
     */
    private bool $readyOwed = false;

    private ?PeerRequestReply $readyReply = null;

    /** Whether the direct window has accepted its one verifier-circle photograph. */
    private bool $directCircleReceived = false;

    private ?StandaloneWindowAccess $windowAccess = null;

    private ?WorkerCircleWork $windowWork = null;

    private ?object $freezeWriteAttempt = null;

    /** The current transition is an accepted release waiting to leave the occupied phase. */
    private bool $freezeWriteDisabling = false;

    /** A completed stop may still owe its active write if a prepared disable is withdrawn. */
    private bool $rosterStopped = false;

    /** @var ?Closure(): void Marks a superseded transition runnable to release its own held draft */
    private ?Closure $wakeFreezeWrite = null;

    /**
     * @param ProtectedModeExecutor $executor Local-node port that writes the phase and stops agents
     * @param ?WorkerCircleWork $freezeWork Existing owner of native local freeze writes
     */
    public function __construct(ProtectedModeExecutor $executor, private readonly ?WorkerCircleWork $freezeWork = null)
    {
        $this->executor = $executor;
    }

    /**
     * Takes over the freeze this node came up under, so the initiator the row records can drive it.
     *
     * Called once, right where the switch is built: the row is already back by then, put there by
     * the restore at the end of {@see DaemonManager::boot()}, and from that moment this node answers
     * for the freeze. Adopting lazily on the first request would spread the state over every entry
     * point and still miss the progress mark, which is dropped silently under no freeze.
     *
     * Read off the runtime row rather than the file, because the row is what the restore decided to
     * keep ({@see ProtectedModeRuntimeActions::restoreFromDisk()}): anything that rule burns at a
     * restart is burned here too, without a line of this method knowing about it. A row that names
     * no operation or no initiator agent cannot be driven - there is nobody to authorize a request
     * against - so it is reported and left alone, and the watchdog reports the freeze as stuck.
     *
     * Nobody is owed a ready, whatever the phase. A ready answers an operation waiting to start, and
     * the operation behind this freeze did not survive the restart; neither did any walk of the
     * roster, which lived in the memory of the process that is gone. A row left on activating is
     * therefore not an entry to finish: its way out is the release, which passes from any phase. This
     * is where the node parts with the cluster on purpose: a promoted leader collects the round again
     * because its followers are still alive, and a restarted node has nobody to collect it from.
     *
     * The direct window's one photograph of the circle counts as taken. The restore burned the circle
     * it admitted, so the window comes back empty, and a second photograph would re-send window frames
     * to browsers that read the state anew on their handshake anyway. A repeat enable from the same
     * initiator is answered ready, and a code is the way in again.
     */
    public function adoptStandingFreeze(): void
    {
        $view = $this->runtimeView();
        if ($view === null || $view->phase === StateProtectedModeRuntime::PHASE_INACTIVE) {
            return;
        }

        $operation = $view->operation;
        $initiatorAgentType = $view->initiatorAgentType;
        if ($operation === null || $initiatorAgentType === null) {
            Logger::error(
                "Protected mode: this node came up under a freeze on phase '{$view->phase}' that names "
                . 'no operation or initiator, and cannot drive it'
            );
            return;
        }

        $this->activeFreeze = new ProtectedModeQuiesceData(
            $operation,
            $initiatorAgentType,
            $view->initiatorAgentIndex,
            $view->initiatorNodeId,
            $view->initiatorSessionTokenHash,
            $view->freezeId,
        );
        $this->readyOwed = false;
        $this->directCircleReceived = $view->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW;

        Logger::warning(
            "Protected mode: this node holds the '{$operation}' freeze it came up under on phase "
            . "'{$view->phase}'; agent '{$initiatorAgentType}' (index " . ($view->initiatorAgentIndex ?? 'none')
            . ') drives it'
        );
    }

    /**
     * Freezes this node for a destructive operation; the initiator is told it may run once the
     * roster has stopped ({@see onRosterStopped()}).
     *
     * @param ProtectedModeEnableSignalData $data Initiator identity and the operation the freeze protects
     * @param ?int $deadlineAtMs Recipient deadline in UTC milliseconds
     * @param ?PeerRequestReply $reply Exact originating request's response
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws PeerTransportException When the ready reply declares an invalid delivery class
     */
    public function requestEnable(ProtectedModeEnableSignalData $data, ?int $deadlineAtMs = null, ?PeerRequestReply $reply = null): void
    {
        $deadlineAtMs ??= $reply?->deadlineAtMs;
        if (self::requestExpired($deadlineAtMs, $reply)) {
            $reply?->expired();
            return;
        }
        if ($data->expectedFreezeId !== null) {
            $this->deliverRefusal($data, ProtectedModeRefusalCopy::ENABLE_FREEZE_MISMATCH, $reply);
            return;
        }
        if ($this->activeFreeze !== null) {
            $this->answerFreezeAlreadyHeld($this->activeFreeze, $data, $reply, $deadlineAtMs);
            return;
        }
        $view = $this->runtimeView();
        if ($view === null) {
            Logger::error(
                "Protected mode: cannot enter for '{$data->operation}' requested by agent "
                . "'{$data->initiatorAgentType}' — this process holds no protected mode runtime state"
            );
            $this->deliverRefusal($data, ProtectedModeRefusalCopy::NO_RUNTIME_ROW, $reply);
            return;
        }
        if ($view->phase !== StateProtectedModeRuntime::PHASE_INACTIVE) {
            $this->deliverRefusal($data, ProtectedModeRefusalCopy::ANOTHER_OPERATION, $reply);
            return;
        }

        $this->activeFreeze = new ProtectedModeQuiesceData(
            $data->operation,
            $data->initiatorAgentType,
            $data->initiatorAgentIndex,
            null,
            $data->initiatorSessionTokenHash,
            freezeAttemptId: $data->freezeAttemptId,
        );

        $freeze = $this->activeFreeze;
        $this->readyReply = $reply;
        $key = $data->initiatorAcceptKey;
        if ($data->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW) {
            $this->queueFreezeWrite(
                static fn (ProtectedModeRuntime $row): Generator => $row->actions->prepareVerificationWindow($freeze, $key),
                function (?PreparedFreezeWrite $prepared) use ($freeze, $key): void {
                    $this->directCircleReceived = false;
                    $this->executor->enterVerificationWindow($freeze, $key, $prepared);
                    $reply = $this->readyReply;
                    $this->readyReply = null;
                    $this->answerReady($reply, StateProtectedModeRuntime::PHASE_VERIFYING);
                },
                isExpired: static fn (): bool => self::requestExpired($deadlineAtMs, $reply),
                reply: $reply,
            );
            return;
        }

        $this->queueFreezeWrite(
            static fn (ProtectedModeRuntime $row): Generator => $row->actions->prepareFreezeActivation($freeze, $key),
            function (?PreparedFreezeWrite $prepared) use ($freeze, $key): void {
                $this->readyOwed = true;
                $this->executor->enterActivating($freeze, $key, $prepared);
            },
            isExpired: static fn (): bool => self::requestExpired($deadlineAtMs, $reply),
            reply: $reply,
        );
    }

    /**
     * Releases this node once the initiator that froze it says its operation has finished.
     *
     * @param ProtectedModeDisableSignalData $data Identity of the agent asking for the release
     * @param ?int $deadlineAtMs Recipient deadline in UTC milliseconds
     * @param ?PeerRequestReply $reply Exact originating request's response
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws EventLoopException When the pending release deadline cannot be armed
     */
    public function requestDisable(ProtectedModeDisableSignalData $data, ?int $deadlineAtMs = null, ?PeerRequestReply $reply = null): void
    {
        $deadlineAtMs ??= $reply?->deadlineAtMs;
        if (self::requestExpired($deadlineAtMs, $reply)) {
            $reply?->expired();
            return;
        }
        $view = $this->runtimeView();
        if ($this->freezeWriteAttempt !== null && $view?->phase === StateProtectedModeRuntime::PHASE_INACTIVE
            && $data->hasReleaseCondition(clustered: false)
            && $this->activeFreeze?->initiatorAgentType === $data->initiatorAgentType
            && $this->activeFreeze->initiatorAgentIndex === $data->initiatorAgentIndex
            && ($data->expectedFreezeAttemptId === null || $data->expectedFreezeAttemptId === $this->activeFreeze->freezeAttemptId)
            && ($data->expectedFreezeId === null || $data->expectedFreezeId === $this->activeFreeze->freezeId)) {
            $this->freezeWriteAttempt = null;
            $this->freezeWriteDisabling = false;
            $this->wakeFreezeWrite?->__invoke();
            $this->wakeFreezeWrite = null;
            $this->activeFreeze = null;
            $this->cancelReady(DeliveryRefusalReason::FreezeCanceledByDisable);
            $reply?->relay(new PeerRequestOutcome(DeliveryOutcome::Done));
            return;
        }
        if (!$this->initiatorMayDrive($data->initiatorAgentType, $data->initiatorAgentIndex, 'disable')
            || !$this->matchesRelease($data, $view) || $this->freezeWriteDisabling) {
            $reply?->refuse(DeliveryRefusalReason::FreezeMismatch);
            return;
        }

        if ($view->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW) {
            $this->finishDisable($data, true, $reply, $deadlineAtMs);
            return;
        }

        $wake = null;
        $current = null;
        $isExpired = self::disableExpiry($deadlineAtMs, $reply);
        $timer = $deadlineAtMs === null || !$this->executor instanceof DaemonProtectedModeExecutor
            ? null
            : $this->armDisableDeadline(
                $deadlineAtMs,
                $reply,
                $isExpired,
                static function () use (&$wake): void {
                    $wake?->__invoke();
                },
                static function () use (&$current): bool {
                    return $current !== null && $current();
                },
            );
        $wake = $this->queueFreezeWrite(
            static fn (ProtectedModeRuntime $row): Generator => $row->actions->prepareDeactivating(),
            function (?PreparedFreezeWrite $prepared) use ($data, $reply): void {
                $this->executor->enterDeactivating($prepared);
                $this->rosterStopped = false;
                $this->finishDisable($data, false, $reply, null);
            },
            disabling: true,
            onRejected: static function () use ($reply, $isExpired): void {
                if ($isExpired(checkClock: false)) {
                    $reply?->expired();
                } else {
                    $reply?->refuse(DeliveryRefusalReason::FreezeMismatch);
                }
            },
            isExpired: $isExpired,
            reply: $reply,
            timer: $timer,
            current: $current,
        );
    }

    /**
     * @param ?int $deadlineAtMs Original deadline in recipient UTC milliseconds
     * @param ?PeerRequestReply $reply Transport that admitted the request
     * @return bool Whether an unstarted request has exhausted its time
     */
    private static function requestExpired(?int $deadlineAtMs, ?PeerRequestReply $reply): bool
    {
        return $deadlineAtMs !== null && $deadlineAtMs <= ($reply?->nowMs() ?? TimeHelper::nowMs());
    }

    /**
     * @param ?int $deadlineAtMs Deadline before this disable's first effect
     * @param ?PeerRequestReply $reply Original request carrying the recipient clock
     * @return Closure(bool=): bool The retained expiry, with an optional fresh clock check
     */
    private static function disableExpiry(?int $deadlineAtMs, ?PeerRequestReply $reply): Closure
    {
        $expired = false;
        return static function (bool $checkClock = true) use ($deadlineAtMs, $reply, &$expired): bool {
            if ($checkClock) {
                $expired = $expired || self::requestExpired($deadlineAtMs, $reply);
            }
            return $expired;
        };
    }

    /**
     * @param int $deadlineAtMs Original deadline in recipient UTC milliseconds
     * @param ?PeerRequestReply $reply Reply supplying the recipient's clock
     * @param Closure(): bool $isExpired Records whether this disable is already due
     * @param Closure(): void $wake Exact unstarted operation to revisit when due
     * @param ?Closure(): bool $current Whether the full disable still owns its write
     * @return ?EventLoopTimer The operation's one-shot wake, closed when it settles
     * @throws EventLoopException When the original deadline cannot be armed
     */
    private function armDisableDeadline(
        int $deadlineAtMs, ?PeerRequestReply $reply, Closure $isExpired, Closure $wake, ?Closure $current = null,
    ): ?EventLoopTimer {
        $loop = $this->freezeWork?->transportLoop();
        if ($loop === null) {
            return null;
        }
        $arm = static function (EventLoopTimer $timer) use ($deadlineAtMs, $reply): void {
            $remaining = max(0, $deadlineAtMs - ($reply?->nowMs() ?? TimeHelper::nowMs()));
            $timer->armAt(hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND
                + $remaining / TimeConstants::MS_PER_SECOND);
        };
        $timer = $loop->createTimer(static function () use ($isExpired, $wake, $current, $arm, &$timer): void {
            if (($current !== null && !$current()) || $isExpired()) {
                $timer->close();
                $wake();
            } else {
                $arm($timer);
            }
        });
        try {
            $arm($timer);
        } catch (Throwable $failure) {
            $timer->close();
            throw $failure;
        }
        return $timer;
    }

    /**
     * @param ProtectedModeDisableSignalData $data Original release condition
     * @param bool $directWindow Whether the release owes a direct window's immediate opening
     * @param ?PeerRequestReply $reply Original IPC for the release result
     * @param ?int $deadlineAtMs Deadline before an unstarted direct release
     * @throws EventLoopException When the pending cleanup deadline cannot be armed
     */
    private function finishDisable(
        ProtectedModeDisableSignalData $data, bool $directWindow, ?PeerRequestReply $reply, ?int $deadlineAtMs,
    ): void {
        $freeze = $this->activeFreeze;
        $cancel = null;
        $isExpired = self::disableExpiry($deadlineAtMs, $reply);
        $timer = $deadlineAtMs === null
            ? null
            : $this->armDisableDeadline($deadlineAtMs, $reply, $isExpired, static function () use (&$cancel): void {
                $cancel?->__invoke();
            });
        $canLift = function () use ($freeze, $data, $isExpired): bool {
            if ($this->activeFreeze !== $freeze) {
                return false;
            }
            $current = $this->runtimeView();
            if ($current?->phase === StateProtectedModeRuntime::PHASE_INACTIVE) {
                return true;
            }
            return !$isExpired() && $this->matchesRelease($data, $current);
        };
        $onApplied = function () use ($directWindow, $reply, $timer): void {
            $timer?->close();
            $this->activeFreeze = null;
            $this->retireWindowAccess();
            $this->directCircleReceived = false;
            $this->cancelReady(DeliveryRefusalReason::FreezeCanceledByDisable);
            if ($directWindow) {
                $this->executor->finishLift();
            }
            $reply?->relay(new PeerRequestOutcome(DeliveryOutcome::Done));
        };
        $onRejected = static function () use ($reply, $isExpired, $timer): void {
            $timer?->close();
            if ($isExpired()) {
                $reply?->expired();
            } else {
                $reply?->refuse(DeliveryRefusalReason::FreezeMismatch);
            }
        };
        try {
            if ($timer !== null && $this->executor instanceof DaemonProtectedModeExecutor) {
                $this->executor->enterInactive($canLift, $onApplied, $onRejected, static function (Closure $withdraw) use (&$cancel): void {
                    $cancel = $withdraw;
                });
            } else {
                $this->executor->enterInactive($canLift, $onApplied, $onRejected);
            }
        } catch (Throwable $failure) {
            $timer?->close();
            throw $failure;
        }
    }

    /** @param DeliveryRefusalReason $reason Why the old ready can no longer be delivered */
    private function cancelReady(DeliveryRefusalReason $reason): void
    {
        $reply = $this->readyReply;
        $this->readyReply = null;
        $this->readyOwed = false;
        $reply?->refuse($reason);
    }

    /**
     * @param ProtectedModeDisableSignalData $data Owner and conditions of the original request
     * @param ?ProtectedModeRuntime $view Local row at the point of applying the release
     * @return bool Whether the original request still names this live freeze
     */
    private function matchesRelease(ProtectedModeDisableSignalData $data, ?ProtectedModeRuntime $view): bool
    {
        return $data->hasReleaseCondition(clustered: false)
            && $view !== null
            && $view->initiatorAgentType === $data->initiatorAgentType
            && $view->initiatorAgentIndex === $data->initiatorAgentIndex
            && ($data->expectedFreezeAttemptId === null || $data->expectedFreezeAttemptId === $view->freezeAttemptId)
            // Disk restores the row for operators. Automatic cleanup also needs the live descriptor.
            && ($data->releaseMode === ProtectedModeDisableSignalData::RELEASE_OPERATOR
                || $data->expectedFreezeAttemptId === $this->activeFreeze?->freezeAttemptId)
            && ($data->expectedFreezeId === null || $data->expectedFreezeId === $view->freezeId);
    }


    /**
     * Accepts a generation-bound contribution on the master's local request path.
     *
     * @param ProtectedModeWindowSignalData $data Window contribution captured on the initiator's worker
     * @return bool Whether the requested local operation ran
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    public function acceptWindowContribution(ProtectedModeWindowSignalData $data): bool
    {
        if ($data->freezeId !== $this->activeFreeze?->freezeId) {
            return false;
        }

        return match (true) {
            $data instanceof ProtectedModeVerifySignalData => $this->applyVerify($data),
            $data instanceof ProtectedModeProgressSignalData => $this->applyProgress($data),
            $data instanceof ProtectedModePassSignalData => $this->applyPass($data),
            $data instanceof ProtectedModeCircleSignalData => $this->applyCircle($data),
            $data instanceof ProtectedModeRefreezeSignalData => $this->applyRefreeze($data),
            default => false,
        };
    }

    /**
     * Opens the verification window once the initiator that froze this node says its operation is over.
     *
     * @param ProtectedModeVerifySignalData $data Identity of the agent asking for the window
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     */
    public function requestVerify(ProtectedModeVerifySignalData $data): void
    {
        $this->applyVerify($data);
    }

    /**
     * @param ProtectedModeVerifySignalData $data Identity of the agent asking for the window
     * @return bool Whether the local handler accepted the contribution
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     */
    private function applyVerify(ProtectedModeVerifySignalData $data): bool
    {
        if (!$this->initiatorMayDrive($data->initiatorAgentType, $data->initiatorAgentIndex, 'verify')) {
            return false;
        }
        if (!$this->phaseIs(StateProtectedModeRuntime::PHASE_ACTIVE, 'verify')) {
            return false;
        }

        $this->queueFreezeWrite(
            static fn (ProtectedModeRuntime $row): Generator => $row->actions->prepareVerifying(deferCircleAccess: false),
            fn (?PreparedFreezeWrite $prepared) => $this->executor->enterVerifying(false, $prepared),
        );

        return true;
    }

    /**
     * Stamps the freeze row with the moment the initiator's operation last moved.
     *
     * Two things separate it from every other request here. It writes no phase, so there is no
     * wrong phase to refuse from: a restore marks its acceptance before the freeze exists and its
     * outcome after the freeze has lifted, and both are honest reports about work that did move.
     * And a mark arriving under no freeze at all is dropped without a word - it is a report to
     * nobody rather than an anomaly, and this frame repeats for every line the operation prints,
     * so a log line per stray mark would bury the ones that mean something.
     *
     * What is still refused loudly is the case that means something: another agent stamping the
     * freeze this one is holding. That is the same authorization the release is given, and for the
     * same reason - on a single node the recorded agent identity is all that tells the initiator
     * from anyone else, and a stranger able to refresh the mark could keep a hung operation
     * looking alive for as long as it liked.
     *
     * @param ProtectedModeProgressSignalData $data Identity of the agent reporting the progress
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     */
    public function requestProgress(ProtectedModeProgressSignalData $data): void
    {
        $this->applyProgress($data);
    }

    /**
     * @param ProtectedModeProgressSignalData $data Identity of the agent reporting the progress
     * @return bool Whether the local handler accepted the contribution
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     */
    private function applyProgress(ProtectedModeProgressSignalData $data): bool
    {
        if ($this->activeFreeze === null) {
            return false;
        }
        if (!$this->initiatorMayDrive($data->initiatorAgentType, $data->initiatorAgentIndex, 'progress')) {
            return false;
        }

        $view = $this->runtimeView();
        if ($view === null) {
            return false;
        }
        $view->actions->markProgress();

        return true;
    }

    /**
     * Records one more pass for the verification window this node is holding.
     *
     * @param ProtectedModePassSignalData $data Minting agent identity and the hash of the pass
     */
    public function requestPass(ProtectedModePassSignalData $data): void
    {
        $this->applyPass($data);
    }

    /**
     * @param ProtectedModePassSignalData $data Minting agent identity and the hash of the pass
     * @return bool Whether the local handler accepted the contribution
     */
    private function applyPass(ProtectedModePassSignalData $data): bool
    {
        if (!$this->initiatorMayDrive($data->initiatorAgentType, $data->initiatorAgentIndex, 'pass')) {
            return false;
        }
        if (!$this->phaseIs(StateProtectedModeRuntime::PHASE_VERIFYING, 'pass')) {
            return false;
        }

        $view = $this->runtimeView();
        if ($view === null) {
            return false;
        }

        $first = !$view->hasPasses();
        $view->actions->issuePass($data->passHash);

        if ($first) {
            $this->executor->announcePassIssued();
        }

        return true;
    }

    /**
     * @param string $passHash Hash of the presented pass, checked at 101
     * @param string $sessionTokenHash Hash of the verifier session
     */
    public function requestAdmit(string $passHash, string $sessionTokenHash): void
    {
        $this->executor->admitVerifier($sessionTokenHash);
    }

    /**
     * @return ?Closure(?string, ?string): bool Original rule for the first-code or opening announcement
     * @throws LogicException When an installed list lease has closed
     */
    public function captureWindowLockoutRule(): ?Closure
    {
        $window = $this->windowAccess;
        return $window !== null && $this->isInstalledWindow($window) ? $window->captureLockoutRule() : null;
    }

    /**
     * @param WorkerCircleWork $work Shared native allowance
     * @param string $acceptKey Minted key of the waiting socket
     * @param string $sessionHash Session resolved from the upgrade
     * @param ?string $passHash Hash presented in this window
     * @param Closure(): bool $isLive Whether the original upgrade is still waiting
     * @param Closure(Closure(): ?bool): void $ready Releases the socket with a live verdict
     * @return ?Closure(): void Cancellation wake for the original upgrade, or null without a native window
     * @throws LogicException When an installed code list cannot be prepared
     */
    public function prepareWindowWelcome(
        WorkerCircleWork $work, string $acceptKey, string $sessionHash, ?string $passHash, Closure $isLive, Closure $ready,
    ): ?Closure {
        $view = $this->runtimeView();
        if ($work->transportLoop() === null || $view?->phase !== StateProtectedModeRuntime::PHASE_VERIFYING) {
            return null;
        }
        $access = $this->installedWindowAccess($view, $work);
        $current = fn (): bool => $this->isInstalledWindow($access);

        return $work->startWindowWrite($this->walkWindowWelcome(
            $access, $acceptKey, $sessionHash, $passHash, $current, $isLive, $ready,
        ));
    }

    /**
     * @internal Captures the local period when IPC first accepts the request, before any RT hold.
     * @param ProtectedModePassSignalData $data Pass accepted on the original worker
     * @param WorkerCircleWork $work Shared native allowance
     * @return ?StandaloneWindowAccess Exact installed window, if the request describes one
     */
    public function captureWindowPass(ProtectedModePassSignalData $data, WorkerCircleWork $work): ?StandaloneWindowAccess
    {
        $view = $this->runtimeView();
        if ($this->activeFreeze === null || $view?->phase !== StateProtectedModeRuntime::PHASE_VERIFYING
            || $data->freezeId !== $this->activeFreeze->freezeId) {
            return null;
        }

        try {
            return $this->installedWindowAccess($view, $work);
        } catch (LogicException $failure) {
            Logger::error('Protected mode: failed to capture the local verifier window: ' . $failure->getMessage());
            return null;
        }
    }

    /**
     * @param ?StandaloneWindowAccess $window Original window before the IPC waited for RT
     * @param ProtectedModePassSignalData $data Exact pass request taken from the worker FIFO
     * @param WorkerCircleWork $work Shared native allowance
     * @param Closure(): bool $isLive Original worker request and its deadline
     * @param Closure(DeliveryOutcome): void $finish Completes the original IPC request
     * @return Closure(): void Cancellation wake for this pass request
     */
    public function queueWindowPass(
        ?StandaloneWindowAccess $window, ProtectedModePassSignalData $data, WorkerCircleWork $work, Closure $isLive, Closure $finish,
    ): Closure {
        return $work->startWindowWrite($this->walkWindowPass($window, $data, $isLive, $finish));
    }

    /**
     * @param ?StandaloneWindowAccess $window Exact window at worker ingress
     * @param ProtectedModePassSignalData $data Exact pass request taken from the worker FIFO
     * @param Closure(): bool $isLive Original worker request and its deadline
     * @param Closure(DeliveryOutcome): void $finish Completes the original IPC request
     * @return Generator<int, int|FreezeWindowWritePause> Paid steps through the local RT publication
     */
    private function walkWindowPass(
        ?StandaloneWindowAccess $window, ProtectedModePassSignalData $data, Closure $isLive, Closure $finish,
    ): Generator {
        yield 0;
        $outcome = DeliveryOutcome::Refused;
        try {
            $current = fn (): bool => $window !== null && $isLive() && $this->isInstalledWindow($window);
            if ($current() && $this->initiatorMayDrive($data->initiatorAgentType, $data->initiatorAgentIndex, 'pass')) {
                $count = yield from $this->writeWindowHash($window, true, $data->passHash, $current);
                if ($count !== null || $current()) {
                    $outcome = DeliveryOutcome::Done;
                    if ($count === 1 && $current()) {
                        $this->executor->announcePassIssued();
                    }
                }
            }
        } catch (Throwable $failure) {
            Logger::error('Protected mode: failed to issue a local verifier code: ' . $failure->getMessage());
        }
        $finish($outcome);
    }

    /**
     * @param StandaloneWindowAccess $window Original window and its prepared membership
     * @param string $acceptKey Original accept key
     * @param string $sessionHash Session resolved once at upgrade
     * @param ?string $passHash Code presented for this window
     * @param Closure(): bool $current Whether the same window is installed
     * @param Closure(): bool $isLive Whether the exact socket still waits
     * @param Closure(Closure(): ?bool): void $ready Releases the socket with a live verdict
     * @return Generator<int, int|FreezeWindowWritePause> Paid membership, publication and verdict preparation
     */
    private function walkWindowWelcome(
        StandaloneWindowAccess $window, string $acceptKey, string $sessionHash, ?string $passHash,
        Closure $current, Closure $isLive, Closure $ready,
    ): Generator {
        yield strlen($sessionHash) + ($passHash === null ? 0 : strlen($passHash));
        $mayWrite = static fn (): bool => $isLive() && $current();
        try {
            if ($mayWrite()) {
                yield from $window->admissions->seedFor($mayWrite);
                if ($passHash !== null) {
                    yield from $window->passes->seedFor($mayWrite);
                    if ($mayWrite() && $window->passes->contains($passHash)
                        && (yield from $this->writeWindowHash($window, false, $sessionHash, $mayWrite)) !== null) {
                        if (yield from $window->claimNotice($sessionHash, $current)) {
                            $this->notifyNativeAdmission($window, $sessionHash, $current);
                        }
                    }
                }
                if ($mayWrite() && $window->locksOut($acceptKey, $sessionHash) === null) {
                    yield from $window->prepareCircle($mayWrite);
                }
            }
        } catch (Throwable $failure) {
            Logger::error('Protected mode: failed to prepare a local verifier welcome: ' . $failure->getMessage());
        }
        $ready(static fn (): ?bool => $current() ? $window->locksOut($acceptKey, $sessionHash) : null);
    }

    /**
     * @param ProtectedModeRuntime $view Window whose opening admits the operator and photographed circle
     * @param WorkerCircleWork $work Shared allowance of the opening notice
     * @param string $hash Session receiving the original personalized frame
     * @param Closure(): bool $isCurrent Whether that window still owes its opening
     * @return Generator<int, int, mixed, bool> First notice ownership, shared with the code admission path
     * @throws LogicException When an installed list lease has closed
     */
    public function claimOpeningSessionNotice(ProtectedModeRuntime $view, WorkerCircleWork $work, string $hash, Closure $isCurrent): Generator
    {
        return yield from $this->installedWindowAccess($view, $work)->claimNotice($hash, $isCurrent);
    }

    /**
     * @param ProtectedModeRuntime $view Local verification row
     * @param WorkerCircleWork $work Owner of the current native preparation
     * @return StandaloneWindowAccess Reusable index for the installed window
     * @throws LogicException When an installed list lease has closed
     */
    private function installedWindowAccess(ProtectedModeRuntime $view, WorkerCircleWork $work): StandaloneWindowAccess
    {
        if ($this->windowAccess?->describes($view) !== true) {
            $this->retireWindowAccess();
            $this->windowAccess = new StandaloneWindowAccess($view, $work->deferRelease);
            $this->windowWork = $work;
        }

        return $this->windowAccess;
    }

    /** Touches held writes only on the next paid step after the installed window ends. */
    private function retireWindowAccess(): void
    {
        $this->windowAccess = null;
        $this->windowWork?->wakeWindowWrites();
        $this->windowWork = null;
    }

    /**
     * @param StandaloneWindowAccess $window Exact window as captured for a deferred effect
     * @return bool Whether that window still owns the installed row
     * @throws LogicException When an installed list lease has closed
     */
    private function isInstalledWindow(StandaloneWindowAccess $window): bool
    {
        return $this->windowAccess === $window && Hilos::$cluster?->protectedMode() === $this && $window->describes($this->runtimeView());
    }

    /**
     * @param StandaloneWindowAccess $window Original writer's index
     * @param bool $passes Whether the hash is a code or an admitted session
     * @param string $hash Validated local fact
     * @param Closure(): bool $current Whether publication is still owed to this caller
     * @return Generator<int, int|FreezeWindowWritePause, mixed, ?int> Paid append and the count after a new right
     */
    private function writeWindowHash(StandaloneWindowAccess $window, bool $passes, string $hash, Closure $current): Generator
    {
        $index = $passes ? $window->passes : $window->admissions;
        yield from $index->seedFor($current);
        if (!$current()) {
            return null;
        }
        $writer = new stdClass();
        try {
            return yield from $index->install($window->view, $passes, $hash, $writer, $current, retainOnBackpressure: true);
        } finally {
            $index->cancelAppend($writer);
        }
    }

    /**
     * @param StandaloneWindowAccess $window Window that installed the new local right
     * @param string $sessionHash Newly admitted session
     * @param Closure(): bool $current Whether the installed right is from the same window
     */
    private function notifyNativeAdmission(StandaloneWindowAccess $window, string $sessionHash, Closure $current): void
    {
        $authority = new FreezeWindowSessionAuthority(
            $current,
            static fn (): bool => $window->admissions->contains($sessionHash),
            static function (): void {},
        );
        $authority->local = $current;
        $notice = new FreezeWindowSessionNotice();
        $notice->authority = WeakReference::create($authority);
        $this->executor->finishVerifying(new FreezeWindowNotification($current, $sessionHash, $notice));
    }

    /**
     * Records the verifier circle photographed for this node's initiator (HIL-643).
     *
     * Authorized by the recorded initiator like every other request here, and for a sharper reason
     * than most: the payload is a list of session hashes that the verification window will let in
     * unasked, so a stranger agent able to send one could name whoever it liked.
     *
     * An ordinary freeze accepts the photograph only in active, after the roster stopped. Direct
     * entry accepts it in verifying and finishes the window on the first photograph, including an
     * empty one. Later photographs cannot replace the admitted circle or resend browser frames.
     *
     * @param ProtectedModeCircleSignalData $data Initiator identity and the circle photographed for it
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     */
    public function requestCircle(ProtectedModeCircleSignalData $data): void
    {
        $this->applyCircle($data);
    }

    /**
     * @param ProtectedModeCircleSignalData $data Initiator identity and the circle photographed for it
     * @return bool Whether the local handler accepted the contribution
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     */
    private function applyCircle(ProtectedModeCircleSignalData $data): bool
    {
        $view = $this->circleReceiver($data->initiatorAgentType, $data->initiatorAgentIndex);
        if ($view === null) {
            return false;
        }
        $view->actions->admitCircle(
            new VerifierCircleSnapshot($data->namedCount, $data->sessionTokenHashes),
        );
        $this->finishCircle($view);
        return true;
    }

    /** @return ?ProtectedModeQuiesceData Current local freeze, even when its wire generation is null */
    public function workerCircleGeneration(): ?ProtectedModeQuiesceData
    {
        return $this->activeFreeze;
    }

    /**
     * @param WorkerCirclePhoto $photo Photograph checked on the original IPC
     * @param RtRowValues $hashes Prepared segmented session list
     * @param ?ProtectedModeQuiesceData $freeze Exact local freeze at the first IPC part
     * @return Generator<int, RtWork, int, ?RtPreparedDraft> Preparation for the still-current receiver, if any
     * @throws HilosException When the draft cannot be prepared
     * @throws LogicException When an internal backing lease has closed
     */
    public function prepareWorkerCircle(WorkerCirclePhoto $photo, RtRowValues $hashes, ?ProtectedModeQuiesceData $freeze): Generator
    {
        $view = $this->workerCircleReceiver($photo, $freeze);

        return $view === null ? null : yield from $view->actions->prepareCircleDraft($photo->circle->namedCount, $hashes);
    }

    /**
     * @param WorkerCirclePhoto $photo Photograph checked on the initiator's IPC
     * @param ?RtPreparedDraft $draft Prepared update of the current row, absent for an empty circle
     * @param ?ProtectedModeQuiesceData $freeze Exact local freeze at the first IPC part
     * @return ?DeliveryOutcome Local result, or null when the ordinary FIFO refused before publication
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws RtRowCodecNotSupportedException Never: the protected-mode row is bound
     * @throws HilosException When the draft cannot be published
     * @throws InvalidArgumentException When the queued RT-sync signal cannot be named
     */
    public function acceptWorkerCircle(
        WorkerCirclePhoto $photo,
        ?RtPreparedDraft $draft,
        ?ProtectedModeQuiesceData $freeze,
    ): ?DeliveryOutcome {
        $view = $this->workerCircleReceiver($photo, $freeze);
        if ($view === null || ($photo->circle->namedCount > 0 && $draft === null)) {
            return DeliveryOutcome::Refused;
        }

        try {
            $view->actions->admitPreparedCircle($photo->circle->namedCount, $draft);
        } catch (RtWriteBackpressureException) {
            return null;
        }
        $this->finishCircle($view);
        return DeliveryOutcome::Done;
    }

    /**
     * @param WorkerCirclePhoto $photo Identity and generation checked on the IPC
     * @param ?ProtectedModeQuiesceData $freeze Exact local freeze at the first IPC part
     * @return ?ProtectedModeRuntime Receiver of a contribution to that freeze, if it still accepts one
     */
    private function workerCircleReceiver(WorkerCirclePhoto $photo, ?ProtectedModeQuiesceData $freeze): ?ProtectedModeRuntime
    {
        if ($freeze === null || $freeze !== $this->activeFreeze || $photo->freezeId !== $freeze->freezeId) {
            return null;
        }
        $view = $this->circleReceiver($photo->initiatorAgentType, $photo->initiatorAgentIndex);

        return $view?->freezeId === $photo->freezeId ? $view : null;
    }

    /**
     * @param string $agentType Declared initiator type
     * @param ?int $agentIndex Declared instance, if any
     * @return ?ProtectedModeRuntime Current row if this initiator can submit a photograph
     */
    private function circleReceiver(string $agentType, ?int $agentIndex): ?ProtectedModeRuntime
    {
        if (!$this->initiatorMayDrive($agentType, $agentIndex, 'circle')) {
            return null;
        }
        $view = $this->runtimeView();
        if ($view === null || !in_array($view->phase, [
            StateProtectedModeRuntime::PHASE_ACTIVE,
            StateProtectedModeRuntime::PHASE_VERIFYING,
        ], true)) {
            Logger::warning("Protected mode: dropping circle — the mode is '{$view?->phase}', not active or a direct window");
            return null;
        }
        if (
            $view->phase === StateProtectedModeRuntime::PHASE_VERIFYING
            && $view->entryMode !== StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW
        ) {
            return null;
        }
        if ($view->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW && $this->directCircleReceived) {
            return null;
        }

        return $view;
    }

    /** @param ProtectedModeRuntime $view Exact row that received the photograph */
    private function finishCircle(ProtectedModeRuntime $view): void
    {
        if ($view->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW) {
            $this->directCircleReceived = true;
            $this->executor->finishVerifying();
        }
    }

    /**
     * Closes this node back from the verification window, voiding every pass.
     *
     * The close is an entry like any other (HIL-1128): the row goes back to activating on the freeze
     * already held and active is written only once the walk has stopped the roster again. The accept
     * key and the session hash come off the row, so the next window lets the same operator in.
     *
     * @param ProtectedModeRefreezeSignalData $data Identity of the agent asking to close back
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    public function requestRefreeze(ProtectedModeRefreezeSignalData $data): void
    {
        $this->applyRefreeze($data);
    }

    /**
     * @param ProtectedModeRefreezeSignalData $data Identity of the agent asking to close back
     * @return bool Whether the local handler accepted the contribution
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    private function applyRefreeze(ProtectedModeRefreezeSignalData $data): bool
    {
        if (!$this->initiatorMayDrive($data->initiatorAgentType, $data->initiatorAgentIndex, 'refreeze')) {
            return false;
        }
        if (!$this->phaseIs(StateProtectedModeRuntime::PHASE_VERIFYING, 'refreeze')) {
            return false;
        }
        if ($this->runtimeView()?->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW) {
            Logger::warning('Protected mode: dropping refreeze — a direct verification window cannot be frozen');
            return false;
        }

        // Both are already vouched for by the two guards above; the check is for the type system.
        $view = $this->runtimeView();
        if ($view === null || $this->activeFreeze === null) {
            return false;
        }

        $this->queueRosterStop(
            $this->activeFreeze->withInitiatorSessionTokenHash($view->initiatorSessionTokenHash)->withFreezeAttemptId(null),
            $view->initiatorAcceptKey,
            false,
        );

        return true;
    }

    /**
     * Marks the freeze active now that the roster has stopped, and tells the initiator it may run
     * when the walk owes it that.
     *
     * Every walk that enters the freeze sits on activating - the first entry, a repeat from the
     * verification window (HIL-1057) and the close back from it (HIL-1128) - and each writes active
     * at its end. Only an entry owes the initiator a ready; the close is answered by the row reaching
     * active. An accepted disable owns the transition while its draft is prepared or waits for RT
     * capacity. Its lift then resumes the agents stopped by this walk.
     *
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws PeerTransportException When the ready reply declares an invalid delivery class
     */
    public function onRosterStopped(): void
    {
        if ($this->activeFreeze === null || $this->runtimeView()?->phase !== StateProtectedModeRuntime::PHASE_ACTIVATING) {
            return;
        }
        $this->rosterStopped = true;
        if ($this->freezeWriteDisabling) {
            return;
        }

        $this->queueFreezeWrite(
            static fn (ProtectedModeRuntime $row): Generator => $row->actions->prepareActive(),
            function (?PreparedFreezeWrite $prepared): void {
                try {
                    $this->executor->enterActive($prepared);
                } catch (RtWriteBackpressureException $failure) {
                    throw $failure;
                } catch (Throwable $failure) {
                    $reply = $this->readyReply;
                    $this->readyReply = null;
                    $this->readyOwed = false;
                    $reply?->unknown();
                    throw $failure;
                }
                $this->rosterStopped = false;
                if ($this->readyOwed) {
                    $reply = $this->readyReply;
                    $this->readyReply = null;
                    $this->readyOwed = false;
                    $this->answerReady($reply, StateProtectedModeRuntime::PHASE_ACTIVE);
                }
            },
        );
    }

    /**
     * Finishes whichever lift brought the roster back, told apart by the phase already on the row.
     */
    public function onRosterResumed(): void
    {
        $view = $this->runtimeView();
        if ($view?->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW) {
            return;
        }

        $phase = $view?->phase;
        if ($phase === StateProtectedModeRuntime::PHASE_VERIFYING) {
            $this->executor->finishVerifying();
        } elseif ($phase === StateProtectedModeRuntime::PHASE_INACTIVE) {
            $this->executor->finishLift();
        }
    }

    /**
     * Answers an enable raised against the freeze this node is already holding.
     *
     * Closing the verification window is how an operator gets to run another attempt, and it
     * deliberately leaves the node frozen on active: the next operation therefore finds nothing
     * left to enter, and a plain refusal left its initiator waiting for a ready that could never
     * come. So the initiator the row records is told ready once more - the node is quiesced, which
     * is all a ready ever asserted. That holds by construction: active is written only at the end
     * of a walk, and since HIL-1128 the close back from the window walks too.
     *
     * An enable arriving from inside the verification window is an entry again under the initiator
     * the enable names (HIL-1057): the row goes back to activating on the freeze already held, and
     * ready is told from {@see onRosterStopped()} once that walk has finished.
     *
     * Any other phase, or an enable naming another initiator agent, is refused immediately with an
     * operator-facing reason so the caller does not wait out the 60-second freeze timeout.
     *
     * The operation named on the row is left alone; a request naming another one says so in the
     * log, because the freeze it would rename is the one every locked-out client is already
     * reading a stub about.
     *
     * @param ProtectedModeQuiesceData $freeze Freeze this node is holding
     * @param ProtectedModeEnableSignalData $data Initiator identity and the operation the enable names
     * @param ?PeerRequestReply $reply Exact originating IPC reply
     * @param ?int $deadlineAtMs Deadline before another stop can start
     * @throws PeerTransportException When the ready reply declares an invalid delivery class
     */
    private function answerFreezeAlreadyHeld(
        ProtectedModeQuiesceData $freeze,
        ProtectedModeEnableSignalData $data,
        ?PeerRequestReply $reply,
        ?int $deadlineAtMs,
    ): void {
        $view = $this->runtimeView();
        if ($view === null) {
            Logger::warning("Protected mode: dropping enable — a '{$freeze->operation}' freeze is already in flight");
            $this->deliverRefusal($data, ProtectedModeRefusalCopy::NO_RUNTIME_ROW, $reply);
            return;
        }

        if (
            $view->initiatorAgentType !== $data->initiatorAgentType
            || $view->initiatorAgentIndex !== $data->initiatorAgentIndex
        ) {
            Logger::warning("Protected mode: dropping enable — a '{$freeze->operation}' freeze is already in flight");
            $this->deliverRefusal($data, ProtectedModeRefusalCopy::FOREIGN_FREEZE, $reply);
            return;
        }

        if ($view->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW) {
            if (
                $data->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW
                && $data->operation === $freeze->operation
                && ($data->freezeAttemptId === null || $data->freezeAttemptId === $freeze->freezeAttemptId)
            ) {
                $this->answerReady($reply, StateProtectedModeRuntime::PHASE_VERIFYING);
            } else {
                $this->deliverRefusal($data, ProtectedModeRefusalCopy::ANOTHER_OPERATION, $reply);
            }

            return;
        }
        if ($data->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW) {
            $this->deliverRefusal($data, ProtectedModeRefusalCopy::ANOTHER_OPERATION, $reply);
            return;
        }

        // The worker matches typed recipients to their own attempt after the ordered RT read.
        // The legacy hook can use the standing full round without changing its attempt.
        if ($view->phase === StateProtectedModeRuntime::PHASE_ACTIVE) {
            if ($data->operation !== $freeze->operation) {
                Logger::warning(
                    "Protected mode: enable for '{$data->operation}' arrived under the standing "
                    . "'{$freeze->operation}' freeze — the stub keeps naming the operation it was entered for"
                );
            }
            $this->answerReady($reply, StateProtectedModeRuntime::PHASE_ACTIVE);
            return;
        }

        if ($view->phase === StateProtectedModeRuntime::PHASE_VERIFYING) {
            if ($data->operation !== $freeze->operation) {
                Logger::warning(
                    "Protected mode: enable for '{$data->operation}' arrived under the standing "
                    . "'{$freeze->operation}' freeze — the stub keeps naming the operation it was entered for"
                );
            }
            $this->queueRosterStop(
                $freeze->withInitiatorSessionTokenHash($data->initiatorSessionTokenHash)->withFreezeAttemptId($data->freezeAttemptId),
                $data->initiatorAcceptKey,
                true,
                $reply,
                $deadlineAtMs,
            );
            return;
        }

        Logger::warning("Protected mode: dropping enable — a '{$freeze->operation}' freeze is already in flight");
        $this->deliverRefusal($data, ProtectedModeRefusalCopy::ANOTHER_OPERATION, $reply);
    }

    /**
     * @param ProtectedModeQuiesceData $freeze Descriptor authorized by the current operator
     * @param ?string $key Local initiating connection, if carried into this freeze
     * @param bool $readyOwed Whether this stop owes an initiator ready
     * @param ?PeerRequestReply $reply Original response for a new enable
     * @param ?int $deadlineAtMs Deadline before this stop's first write
     */
    private function queueRosterStop(
        ProtectedModeQuiesceData $freeze, ?string $key, bool $readyOwed, ?PeerRequestReply $reply = null, ?int $deadlineAtMs = null,
    ): void {
        $this->queueFreezeWrite(
            static fn (ProtectedModeRuntime $row): Generator => $row->actions->prepareFreezeActivation($freeze, $key),
            function (?PreparedFreezeWrite $prepared) use ($freeze, $key, $readyOwed, $reply): void {
                $previous = $this->activeFreeze;
                $previousReady = $this->readyOwed;
                $this->readyOwed = $readyOwed;
                $this->activeFreeze = $freeze;
                try {
                    $this->executor->enterActivating($freeze, $key, $prepared);
                } catch (RtWriteBackpressureException $failure) {
                    $this->activeFreeze = $previous;
                    $this->readyOwed = $previousReady;
                    throw $failure;
                }
                $this->readyReply = $reply;
                $this->retireWindowAccess();
            },
            onRejected: static fn () => $reply?->refuse(DeliveryRefusalReason::FreezeConflict),
            isExpired: static fn (): bool => self::requestExpired($deadlineAtMs, $reply),
            reply: $reply,
        );
    }

    /**
     * @param Closure(ProtectedModeRuntime): Generator<int, RtWork, int, ?RtPreparedDraft> $prepare Original item action
     * @param Closure(?PreparedFreezeWrite): void $apply Transition and its dependent effects
     * @param bool $disabling Whether the transition takes precedence over completing the stop
     * @param ?Closure(): void $onRejected Original response when this transition loses its basis
     * @param ?Closure(): bool $isExpired Whether this transition has run out of time
     * @param ?PeerRequestReply $reply Original response, also used to settle expiry
     * @param ?EventLoopTimer $timer Timer bound to this transition's own work
     * @param ?Closure(): bool $current Receives the native cursor's ownership check for its timer
     * @return ?Closure(): void Exact wake while a native cursor may wait for RT
     */
    private function queueFreezeWrite(
        Closure $prepare,
        Closure $apply,
        bool $disabling = false,
        ?Closure $onRejected = null,
        ?Closure $isExpired = null,
        ?PeerRequestReply $reply = null,
        ?EventLoopTimer $timer = null,
        ?Closure &$current = null,
    ): ?Closure {
        $isExpired ??= static fn (): bool => false;
        if ($this->freezeWork?->transportLoop() === null || !$this->executor instanceof DaemonProtectedModeExecutor) {
            $timer?->close();
            if ($isExpired()) {
                if ($this->runtimeView()?->phase === StateProtectedModeRuntime::PHASE_INACTIVE && $this->readyReply === $reply) {
                    $this->activeFreeze = null;
                    $this->readyReply = null;
                    $this->readyOwed = false;
                }
                $reply?->expired();
                return null;
            }
            $apply(null);
            return null;
        }
        $view = $this->runtimeView();
        if ($view === null) {
            $timer?->close();
            $onRejected?->__invoke();
            return null;
        }
        $attempt = new stdClass();
        $this->freezeWriteAttempt = $attempt;
        $this->freezeWriteDisabling = $disabling;
        $this->wakeFreezeWrite?->__invoke();
        $basis = $view->freezeGenerationBasis();
        $phase = $view->phase;
        $freeze = $this->activeFreeze;
        $current = function () use ($attempt, $basis, $phase, $freeze): bool {
            $view = $this->runtimeView();
            return $this->freezeWriteAttempt === $attempt && $this->activeFreeze === $freeze
                && Hilos::$cluster?->protectedMode() === $this && $view?->phase === $phase && $view->freezeGenerationBasis() === $basis;
        };
        $wake = $this->freezeWork->startWindowWrite(
            $this->walkFreezeWrite($view, $attempt, $current, $prepare, $apply, $onRejected, $isExpired, $reply, $timer),
        );
        $this->wakeFreezeWrite = $wake;

        return $wake;
    }

    /**
     * @param ProtectedModeRuntime $view Exact mounted row at request
     * @param object $attempt Identity of this local transition
     * @param Closure(): bool $current Whether the request still owns its operation, generation and phase
     * @param Closure(ProtectedModeRuntime): Generator<int, RtWork, int, ?RtPreparedDraft> $prepare Scoped RT action
     * @param Closure(?PreparedFreezeWrite): void $apply Same transition and its dependent effects
     * @param ?Closure(): void $onRejected Original response when this transition loses its basis
     * @param Closure(): bool $isExpired Whether this transition has run out of time
     * @param ?PeerRequestReply $reply Original response, also used to settle expiry
     * @param ?EventLoopTimer $timer Timer waking this exact unstarted release
     * @return Generator<int, int|FreezeWindowWritePause> Work on the local owner's native share
     */
    private function walkFreezeWrite(
        ProtectedModeRuntime $view,
        object $attempt,
        Closure $current,
        Closure $prepare,
        Closure $apply,
        ?Closure $onRejected,
        Closure $isExpired,
        ?PeerRequestReply $reply,
        ?EventLoopTimer $timer,
    ): Generator {
        $applied = false;
        $expired = false;
        $entering = $view->phase === StateProtectedModeRuntime::PHASE_INACTIVE;
        yield 0;
        try {
            while ($current() && !($expired = $isExpired())) {
                $work = DaemonProtectedModeExecutor::prepareFreezeWrite($prepare($view));
                while ($work->valid()) {
                    yield $work->current();
                    if (!$current() || ($expired = $isExpired())) {
                        return;
                    }
                    $work->next();
                }
                $prepared = $work->getReturn();
                while ($prepared?->isCurrent($view)) {
                    yield 0;
                    if (!$current() || ($expired = $isExpired())) {
                        return;
                    }
                    if (!$prepared->isCurrent($view)) {
                        break;
                    }
                    try {
                        $apply($prepared);
                        $applied = true;
                        return;
                    } catch (RtWriteBackpressureException) {
                        yield FreezeWindowWritePause::RtCapacity;
                    }
                }
            }
        } finally {
            $timer?->close();
            if ($this->freezeWriteAttempt === $attempt) {
                $continueStop = !$applied && $this->freezeWriteDisabling && $this->rosterStopped && $current();
                $this->freezeWriteAttempt = null;
                $this->freezeWriteDisabling = false;
                $this->wakeFreezeWrite = null;
                if ($entering && $view->phase === StateProtectedModeRuntime::PHASE_INACTIVE) {
                    $this->activeFreeze = null;
                    if ($expired) {
                        $this->readyReply = null;
                        $this->readyOwed = false;
                    } else {
                        $this->cancelReady(DeliveryRefusalReason::FreezeConflict);
                    }
                }
                if ($continueStop) {
                    try {
                        $this->onRosterStopped();
                    } catch (Throwable $failure) {
                        Logger::warning("Protected mode: the stopped roster's active write could not resume: {$failure->getMessage()}");
                    }
                }
            }
            if ($expired) {
                $reply?->expired();
            } elseif (!$applied) {
                $onRejected?->__invoke();
            }
        }
    }

    /**
     * @param ?PeerRequestReply $reply Exact originating IPC reply
     * @param string $phase Locally installed phase that earned ready
     * @throws PeerTransportException When the ready reply declares an invalid delivery class
     */
    private function answerReady(?PeerRequestReply $reply, string $phase): void
    {
        if ($reply === null) {
            $this->executor->notifyInitiatorReady();
        } else {
            $freeze = $this->activeFreeze;
            $attempt = $this->runtimeView()?->freezeAttemptId;
            $reply->done(mayAdmit: function () use ($freeze, $phase, $attempt): bool {
                $view = $this->runtimeView();
                return $freeze !== null && $this->activeFreeze === $freeze
                    && $view?->phase === $phase && $view->freezeAttemptId === $attempt;
            });
        }
    }

    /**
     * @param ProtectedModeEnableSignalData $data Rejected enable
     * @param string $reason Explanation for the legacy local relay
     * @param ?PeerRequestReply $reply Exact originating IPC reply
     */
    private function deliverRefusal(ProtectedModeEnableSignalData $data, string $reason, ?PeerRequestReply $reply): void
    {
        if ($reply !== null) {
            $reply->refuse(match ($reason) {
                ProtectedModeRefusalCopy::NO_RUNTIME_ROW => DeliveryRefusalReason::FreezeUnavailable,
                ProtectedModeRefusalCopy::ENABLE_FREEZE_MISMATCH => DeliveryRefusalReason::FreezeMismatch,
                default => DeliveryRefusalReason::FreezeConflict,
            });
            return;
        }
        Hilos::$cluster?->protectedModeInitiatorRelay()?->deliverProtectedModeRefused(
            $data->initiatorAgentType,
            $data->initiatorAgentIndex === null ? null : (string)$data->initiatorAgentIndex,
            $reason,
        );
    }

    /**
     * Whether this agent is the initiator recorded on the freeze row and may drive it.
     *
     * The same authorization {@see requestDisable()} applies, lifted into one place because three
     * more requests now need it: on a single node the recorded agent identity is all that
     * distinguishes the initiator from any other agent that might open the system mid-operation.
     *
     * @param string $agentType Agent type making the request
     * @param ?int $agentIndex Agent index making the request, or null for a singleton agent
     * @param string $request Request name for the refusal log line
     * @return bool Whether the request may proceed
     */
    private function initiatorMayDrive(string $agentType, ?int $agentIndex, string $request): bool
    {
        if ($this->activeFreeze === null) {
            Logger::warning("Protected mode: dropping {$request} from agent '{$agentType}' — no freeze is active here");
            return false;
        }

        $view = $this->runtimeView();
        if (
            $view === null
            || $view->initiatorAgentType !== $agentType
            || $view->initiatorAgentIndex !== $agentIndex
        ) {
            Logger::warning("Protected mode: dropping {$request} from agent '{$agentType}' — the freeze was initiated by another agent");
            return false;
        }

        return true;
    }

    /**
     * Whether the freeze row is on the phase a request is only meaningful from.
     *
     * Fail-closed and separate from the identity check above: a verify raised twice, or a pass
     * minted for a window nobody opened, is a request against a system in a state it does not
     * describe, and running it would move the phase behind the operator's back.
     *
     * @param string $expected Phase the request requires
     * @param string $request Request name for the refusal log line
     * @return bool Whether the row is on that phase
     */
    private function phaseIs(string $expected, string $request): bool
    {
        $phase = $this->runtimeView()?->phase;
        if ($phase === $expected) {
            return true;
        }

        Logger::warning("Protected mode: dropping {$request} — the mode is '{$phase}', not '{$expected}'");

        return false;
    }

    /**
     * Resolves the protected-mode runtime singleton, or null when this process holds no runtime state.
     *
     * Read here as well as in {@see DaemonProtectedModeExecutor} because the two ask different
     * questions of the same row: the executor asks where to write, this asks whether entering the
     * mode is possible at all and who the recorded initiator is. Null never means a project turned
     * the mode off - the framework mounts this row for every project that has an RT context.
     *
     * @return ?ProtectedModeRuntime Runtime singleton view, or null when runtime state is unavailable
     */
    private function runtimeView(): ?ProtectedModeRuntime
    {
        return Hilos::$rt?->hilosProtectedModeRuntime;
    }
}
