<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Hilos\Core\EventLoop\Exception\EventLoopException;
use Closure;
use Generator;
use LogicException;
use Hilos\Cluster\Peer\Topic\FreezePayloadRetirement;
use Hilos\Database\DTO\ReHydrateVerdict;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Fs\Exception\FileDeleteException;
use Hilos\Fs\Exception\FileMoveException;
use Hilos\Fs\Exception\FileWriteException;
use Hilos\Hilos;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\ProtectedMode\DTO\ProtectedModeStateSignalData;
use Hilos\ProtectedMode\Exception\ProtectedModeException;
use Hilos\Runtime\RtPreparedDraft;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\RtRowValues;
use Hilos\Runtime\Exception\Actions\RtActionsCollectionNameNullException;
use Hilos\Runtime\Exception\RtBaseException;
use Hilos\Runtime\Exception\TruthSource\RtTruthSourceWriteNotAllowedException;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\View\Item\ProtectedModeRuntime;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Worker\WorkerCircleWork;
use Hilos\Utils\Logger;
use JsonException;
use Throwable;

/**
 * Daemon-master implementation of {@see ProtectedModeExecutor}: applies the freeze transitions the
 * {@see ClusterProtectedMode} orchestration decides to this node's local runtime row.
 *
 * It writes the {@see ProtectedModeRuntime} singleton through Hilos::$rt — the daemon truth source
 * registered in HIL-267 slice 2a — so every worker on this node sees the current phase and the
 * master's welcome path and the browser page guards can lock connections out. Both the leader
 * (freezing itself) and every follower own one, and both release the same way. A process holding no
 * runtime state writes nothing and says so in the log; entering the mode is refused before it gets
 * this far ({@see ClusterProtectedMode}, {@see StandaloneProtectedMode}), so that branch is defense
 * in depth rather than a state a freeze can normally reach.
 *
 * {@see notifyInitiatorReady()} relays the leader's ready to the initiator agent by addressing the
 * worker hosting it through {@see ProtectedModeInitiatorRelay}, reading the initiator identity back from
 * the runtime row this node wrote on entry. On entry it stops this node's own agents through
 * {@see ProtectedModeAgentFreezer}, leaving the initiator agent running; on exit ({@see enterInactive()})
 * the same freezer brings back exactly the agents it stopped. The freezer does both in portions of up to 64 agents per
 * master pass, so the two transitions that bring agents back are split in two: the phase write, the
 * request and the stub broadcast here, and the frames that send browsers onto pages in
 * {@see finishVerifying()} and {@see finishLift()}, which the switch calls once the roster is back
 * (HIL-1012).
 *
 * The phases a browser can see - entering, which the close back from the verification window is
 * too (HIL-1128), opening that window and lifting - are also pushed to this node's open connections
 * through {@see ProtectedModeClientNotifier} (HIL-268), so a page that was already loaded when the
 * freeze landed learns about it instead of waiting for a refused subscription. `active` and
 * `deactivating` push nothing: the surface is already up and must stay up. The verification frame
 * says `active: true` as well, and differs from the entry frame only in whether the surface may
 * offer a code field - the stub has to stay up for everyone who holds no pass. {@see announcePassIssued()} is
 * the one push that moves no phase: it re-sends the verification frame with the second bit raised
 * when the first pass lands, addressed only to whoever the freeze still holds, so a verifier
 * already looking at the stub gets the field without touching anything.
 *
 * Every phase this class writes is also left on disk through {@see ProtectedModeFreezeStore}.
 * The lift clears the occupied row and retains the node's last visit check, if any.
 */
final class DaemonProtectedModeExecutor implements ProtectedModeExecutor
{
    private readonly ProtectedModeFreezeStore $store;

    /**
     * @param ?ProtectedModeFreezeStore $store Explicit file state, defaulting to this master's bootstrap store
     * @param ?WorkerCircleWork $circleWork The standalone master's owner of photograph effects
     * @param ?Closure(Closure, Closure): void $afterLiftProjection Peer owner of the deferred direct-window notice
     */
    public function __construct(
        ?ProtectedModeFreezeStore $store = null,
        private readonly ?WorkerCircleWork $circleWork = null,
        private readonly ?Closure $afterLiftProjection = null,
    ) {
        $freezer = Hilos::$cluster?->protectedModeAgentFreezer();
        $this->store = $store ?? ($freezer instanceof WorkerServer ? $freezer->protectedModeFreezeStore() : new ProtectedModeFreezeStore());
    }

    /**
     * Persists only the local legacy identity, without replaying a phase transition.
     *
     * @param string $freezeId Locally generated generation
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When caller is not the truth source
     * @throws ProtectedModeException When the legacy identity cannot be persisted
     */
    public function bootstrapFreezeId(string $freezeId): void
    {
        $view = $this->runtimeView();
        if ($view === null) {
            return;
        }
        if ($view->phase === StateProtectedModeRuntime::PHASE_INACTIVE) {
            return;
        }
        $view->actions->bootstrapFreezeId($freezeId);
        // Retry persistence even for an already assigned id: a previous publication attempt may
        // have failed. Nothing can publish a snapshot until this save has completed.
        try {
            $this->store->save($view->toFreezeFileRow());
        } catch (EnvException|FileMoveException|FileWriteException|JsonException $exception) {
            throw new ProtectedModeException('Protected mode: the legacy generation could not be persisted', previous: $exception);
        }
    }

    /**
     * Imports descriptor and rights without starting or replacing a roster walk.
     *
     * @param ?LocalFreezeState $target Locally earned freeze state, or null to leave it untouched
     * @param RtPreparedDraft|PreparedFreezeWrite|null $prepared Checked RT transition and optional prepared v2 payload
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When caller is not the truth source
     */
    public function importLocalFreeze(?LocalFreezeState $target, RtPreparedDraft|PreparedFreezeWrite|null $prepared = null): void
    {
        $view = $this->runtimeView();
        if ($view === null) {
            return;
        }
        $write = $prepared instanceof PreparedFreezeWrite ? $prepared : null;
        $mark = $write === null && $target?->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE
            ? VisitRestoreMark::forTransition($this->store->visitRestore, $view, $target->descriptor, $target) : null;
        $view->actions->importLocalFreeze($target, $write?->draft ?? $prepared);
        if ($target !== null) {
            $this->persistFreeze($view, $write, $mark);
        }
    }

    /**
     * Waits for the existing numbered daemon/worker re-hydrate barrier.
     *
     * @param Closure(ReHydrateVerdict): void $onComplete Result of the local barrier
     */
    public function catchUpLocalDatabase(Closure $onComplete): void
    {
        $sink = Hilos::$cluster?->dbSyncSink();
        if ($sink === null) {
            $onComplete(new ReHydrateVerdict(null, null, false, ['Protected-mode database catch-up has no local DB sink']));
            return;
        }
        $sink->catchUpProtectedModeDatabase($onComplete);
    }

    /**
     * @param ProtectedModeQuiesceData $freeze Operation and initiator identity the freeze protects
     * @param ?string $initiatorAcceptKey Accept key recorded when the leader freezes itself, admitted once the
     *                                    verification window opens and not before; null on a follower
     * @param RtPreparedDraft|PreparedFreezeWrite|null $prepared Checked RT transition and optional prepared v2 payload
     * @param ?LocalFreezeState $import Catch-up decision, absent for a locally issued round
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    public function enterActivating(
        ProtectedModeQuiesceData $freeze,
        ?string $initiatorAcceptKey,
        RtPreparedDraft|PreparedFreezeWrite|null $prepared = null,
        ?LocalFreezeState $import = null,
    ): void {
        $view = $this->runtimeView();
        if ($view === null) {
            return;
        }

        $write = $prepared instanceof PreparedFreezeWrite ? $prepared : null;
        $mark = $write === null ? VisitRestoreMark::forTransition($this->store->visitRestore, $view, $freeze, $import) : null;
        $view->actions->enterActivating($freeze, $initiatorAcceptKey, $write?->draft ?? $prepared);
        $this->persistFreeze($view, $write, $mark);

        // Stop this node's own agents so no application work runs against the destructive
        // operation, leaving the initiator agent running to carry it out (HIL-267 slice 7a).
        $freezer = Hilos::$cluster?->protectedModeAgentFreezer();
        $index = $freeze->initiatorAgentIndex === null ? null : (string)$freeze->initiatorAgentIndex;
        if ($freezer instanceof WorkerServer && $this->store->visitRestore !== null) {
            $freezer->stopAgentsForProtectedMode($freeze->initiatorAgentType, $index, $this->store->visitRestore);
        } else {
            $freezer?->stopAgentsForProtectedMode($freeze->initiatorAgentType, $index);
        }

        // Tell the connections that were already open: the lockdown is total from this phase on,
        // so this is the earliest honest moment. Installing the leader's active target later
        // leaves that browser state in place.
        // Nobody is left out, the initiator's own browser included - there is no application to
        // keep it in, the line above just stopped the agents behind every page. Its tabs go to the
        // same stub as everyone's, and the one the operation was asked from goes with them: what it
        // gets there is the restore panel, which is the only screen still being fed (HIL-718).
        $notifier = Hilos::$cluster?->protectedModeClientNotifier();
        $notifier?->notifyProtectedModeState(
            $this->browserState($notifier, $view->operationValue(), active: true),
            null,
            null,
        );
    }

    /**
     * @param ProtectedModeQuiesceData $freeze Operation and initiator identity
     * @param ?string $initiatorAcceptKey Initiating connection, or null for CLI entry
     * @param ?PreparedFreezeWrite $prepared Checked transition with its v2 bytes
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     */
    public function enterVerificationWindow(
        ProtectedModeQuiesceData $freeze,
        ?string $initiatorAcceptKey,
        ?PreparedFreezeWrite $prepared = null,
    ): void {
        $view = $this->runtimeView();
        if ($view === null) {
            return;
        }

        $view->actions->enterVerificationWindow($freeze, $initiatorAcceptKey, $prepared?->draft);
        $this->persistFreeze($view, $prepared);
    }

    /**
     * @param ?PreparedFreezeWrite $prepared Checked transition with its v2 bytes
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     */
    public function enterActive(?PreparedFreezeWrite $prepared = null): void
    {
        $view = $this->runtimeView();
        if ($view === null) {
            return;
        }

        $view->actions->enterActive($prepared?->draft);
        $this->persistFreeze($view, $prepared);
    }

    /**
     * @param bool $deferCircleAccess Withhold the clustered circle hashes until the roster returns
     * @param ?PreparedFreezeWrite $prepared Checked transition with its v2 bytes
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     */
    public function enterVerifying(bool $deferCircleAccess = false, ?PreparedFreezeWrite $prepared = null): void
    {
        $view = $this->runtimeView();
        if ($view === null) {
            return;
        }

        // The phase moves before the resume, and the order is load-bearing: WorkerServer refuses
        // every agent start while the phase is not inactive, and learns to allow them on verifying.
        // Resuming first would be refused start by start and hand the verifier an empty system.
        $view->actions->enterVerifying($deferCircleAccess, $prepared?->draft);
        $this->persistFreeze($view, $prepared);

        $this->resumeStoppedRoster();

        // The stub stays up for everyone without a pass, so the frame still says active: what it
        // adds is that this surface may now offer a code field. The window opens with nothing
        // minted, so the surface says to wait rather than showing a field that can take nothing.
        // The initiator is left out because it is owed the opposite verdict, and gets it once the
        // roster is back ({@see finishVerifying()}).
        //
        // Sent here, with the phase, and not with the roster: it is addressed to the locked out,
        // who need no agent to read it, and every frame after it assumes it has already landed.
        // Held until the roster was back, it overtook what came after the phase write - the
        // announcement of the first pass minted meanwhile, which it would reset to "nothing
        // minted", and a circle member already let in on a reload, whom it would put back on
        // the stub (HIL-1012).
        $notifier = Hilos::$cluster?->protectedModeClientNotifier();
        $notifier?->notifyProtectedModeState(
            $this->browserState($notifier, $view->operationValue(), active: true, acceptsPass: true, passIssued: $view->hasPasses()),
            $view->initiatorAcceptKey,
            $view->browserInitiatorHash(),
        );
    }

    /** Replays the stopped roster through its existing freezer and completion epoch. */
    public function resumeStoppedRoster(): void
    {
        Hilos::$cluster?->protectedModeAgentFreezer()?->resumeAgentsForProtectedMode();
    }

    /**
     * Completes the window after the ordinary roster resumes or the direct circle photo arrives.
     *
     * Direct entry first tells the locked-out connections about the stub. Clustered callers
     * schedule each admitted session separately. The standalone opening also tells its
     * initiating browser and photographed circle personally, followed by page reassessment.
     *
     * @param ?FreezeWindowNotification $notification One guarded clustered notification, or null for the standalone window
     */
    public function finishVerifying(?FreezeWindowNotification $notification = null): void
    {
        $view = $this->runtimeView();
        $addressed = $notification?->sessionTokenHash !== null;
        if ($view === null || (!$addressed && $notification?->isCurrent->__invoke() === false)) {
            return;
        }
        if ($notification === null) {
            $mode = Hilos::$cluster?->protectedMode();
            $freeze = $mode instanceof StandaloneProtectedMode ? $mode->workerCircleGeneration() : null;
            $startedAt = $view->startedAt;
            $isCurrent = function () use ($view, $mode, $freeze, $startedAt): bool {
                $current = $this->runtimeView();
                return $current?->getState() === $view->getState()
                    && $current->phase === StateProtectedModeRuntime::PHASE_VERIFYING
                    && $current->startedAt === $startedAt
                    && Hilos::$cluster?->protectedMode() === $mode
                    && (!$mode instanceof StandaloneProtectedMode || $mode->workerCircleGeneration() === $freeze);
            };
            $work = $this->notifyStandaloneWindow($view, $isCurrent);
            if ($this->circleWork === null) {
                foreach ($work as $_) {
                }
            } else {
                $this->circleWork->enqueue($work);
            }
            return;
        }
        try {
            $passIssued = $view->hasPasses();
        } catch (LogicException $failure) {
            Logger::error('Protected mode: cannot read the installed pass list: ' . $failure->getMessage());
            return;
        }

        $notifier = Hilos::$cluster?->protectedModeClientNotifier();
        if ($notification->sessionTokenHash === null && $view->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW) {
            $notifier?->notifyProtectedModeLockedOutState(
                $this->browserState($notifier, $view->operationValue(), active: true, acceptsPass: true, passIssued: $passIssued),
            );
        }
        if ($notification->sessionTokenHash === null) {
            return;
        }

        try {
            $notifier?->queueProtectedModeWindowSession(
                $this->browserState($notifier, $view->operationValue(), active: false, acceptsPass: true, passIssued: $passIssued),
                $notification->sessionTokenHash,
                $notification->isCurrent,
                $notification->sessionNotice,
            );
        } catch (InvalidArgumentException $exception) {
            Logger::error('Protected mode: failed to let a verifier into the window: ' . $exception->getMessage());
        }
    }

    /**
     * @param ProtectedModeRuntime $view Installed runtime window
     * @param Closure(): bool $isCurrent Authority of the installed window
     * @return Generator<int, int> Admission preparation and one paid recipient at a time
     */
    private function notifyStandaloneWindow(ProtectedModeRuntime $view, Closure $isCurrent): Generator
    {
        yield 0;
        if (!$isCurrent() || ($notifier = Hilos::$cluster?->protectedModeClientNotifier()) === null) {
            return;
        }
        $direct = $view->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW;
        try {
            do {
                $plan = $view->admissionPlan($this->circleWork?->deferRelease);
                foreach (WorkerCircleWork::paidRtSteps($plan->build()) as $bytes) {
                    yield $bytes;
                    if (!$isCurrent()) {
                        return;
                    }
                }
                yield 0;
                if (!$isCurrent()) {
                    return;
                }
                // Admission can change while the initial stub notice is preparing its recipients.
            } while ($direct && !$plan->hasCurrentPassAdmissions($view));

            $operation = $view->operationValue();
            $passIssued = $view->hasPasses();
            if ($direct) {
                $notifier->notifyProtectedModeLockedOutState(
                    $this->browserState($notifier, $operation, active: true, acceptsPass: true, passIssued: $passIssued),
                    $plan,
                );
            }
            // These tabs leave the stub and then have their pages answered again by the resumed
            // roster. The pass flag distinguishes entry into the window from a full lift.
            $state = $this->browserState($notifier, $operation, active: false, acceptsPass: true, passIssued: $passIssued);
            $operator = $view->browserInitiatorHash();
            if ($operator !== null) {
                yield from $this->notifyStandaloneSession($view, $notifier, $state, $operator, $isCurrent);
            }
            foreach ($plan->circleRecipients() as $hash) {
                if (!$isCurrent()) {
                    return;
                }
                yield 0;
                if ($hash !== $operator) {
                    yield from $this->notifyStandaloneSession($view, $notifier, $state, $hash, $isCurrent);
                }
            }
        } catch (Throwable $failure) {
            Logger::error('Protected mode: cannot release the standalone window: ' . $failure->getMessage());
        }
    }

    /**
     * @param ProtectedModeRuntime $view Installed runtime window
     * @param ProtectedModeClientNotifier $notifier Current local notifier
     * @param ProtectedModeBrowserState|ProtectedModeStateSignalData $state Personal window notice
     * @param string $hash Session to notify and reassess
     * @param Closure(): bool $isCurrent Authority checked at the original tab and its reassessment
     * @return Generator<int, int> Work before scheduling both effects for this session
     * @throws LogicException When an installed list lease has closed
     */
    private function notifyStandaloneSession(
        ProtectedModeRuntime $view, ProtectedModeClientNotifier $notifier, ProtectedModeBrowserState|ProtectedModeStateSignalData $state,
        string $hash, Closure $isCurrent,
    ): Generator {
        yield from FreezePayloadRetirement::portions(strlen($hash));
        if ($isCurrent()) {
            $mode = Hilos::$cluster?->protectedMode();
            if ($mode instanceof StandaloneProtectedMode && $this->circleWork?->transportLoop() !== null
                && !(yield from $mode->claimOpeningSessionNotice($view, $this->circleWork, $hash, $isCurrent))) {
                return;
            }
            try {
                $notifier->queueProtectedModeWindowSession($state, $hash, $isCurrent);
            } catch (InvalidArgumentException $exception) {
                Logger::error('Protected mode: failed to let a verifier into the window: ' . $exception->getMessage());
            }
        }
    }

    /**
     * Pushes the same verification frame again, now saying a pass is standing - to whoever the
     * freeze still holds.
     *
     * The only announcement the mode makes without moving a phase, and it exists because the
     * verifier is normally already staring at the stub when the operator mints: the sentence turns
     * into the field with nothing clicked and nothing reloaded. The copy is the one
     * {@see enterVerifying()} used - the same frame, one bit later. It is addressed to the
     * connections the row still locks out rather than broadcast with the initiator excluded,
     * because since HIL-643 and HIL-912 the operator is not the only one inside the window - the
     * circle and every pass holder are too - and a frame saying active takes a page down under the
     * stub: the shell remounts it, and whatever was open in it is gone. A second frame to repair
     * that would still take the page down and put it back, and sent before the roster is back it
     * would let the circle out early (HIL-1012).
     */
    public function announcePassIssued(): void
    {
        $view = $this->runtimeView();
        if ($view === null) {
            return;
        }

        $notifier = Hilos::$cluster?->protectedModeClientNotifier();
        $notifier?->notifyProtectedModeLockedOutState(
            $this->browserState($notifier, $view->operationValue(), active: true, acceptsPass: true, passIssued: true),
        );
    }

    /**
     * Records a verifier on this master's row, then announces only the first crossing to its tabs.
     *
     * @param string $sessionTokenHash Hash of the admitted browser session
     */
    public function admitVerifier(string $sessionTokenHash): void
    {
        $view = Hilos::$rt?->hilosProtectedModeRuntime;
        if ($view === null) {
            return;
        }

        // Asked before the write, because after it the answer is yes whatever happened. The frame
        // below announces the crossing rather than the state, and a verifier presenting its code
        // from a third tab has crossed nothing: the tabs already inside would be told what they
        // are looking at.
        $wasAdmitted = $view->admits($sessionTokenHash);

        try {
            $view->actions->admitSession($sessionTokenHash);
        } catch (RtBaseException $exception) {
            Logger::error('Protected mode: failed to admit a verifier: ' . $exception->getMessage());

            return;
        }

        if ($wasAdmitted) {
            return;
        }

        // `active: false` is the personalized verdict, the same one the welcome hands a connection
        // that presented the code; `acceptsPass: true` is the row's own bit and is what keeps the
        // client from reading this as a lift - it calls the mode over only when both are false, and
        // would reload the tab out of the window instead of into it. The surface copy stays null
        // because an admitted browser renders no stub - what it does render is the banner over the
        // running application, and that one sentence it gets (HIL-736). `passIssued` is true by the
        // fact that got us here.
        try {
            $notifier = Hilos::$cluster?->protectedModeClientNotifier();
            $notifier?->notifyProtectedModeSessionState(
                $this->browserState($notifier, $view->operationValue(), active: false, acceptsPass: true, passIssued: true),
                $sessionTokenHash,
            );

            // The frame moves the stub, not what stands behind it: the tabs come out onto pages
            // answered before the phase moved (HIL-912). They are answered again, behind the frame
            // and under the same try - the safe reading of a failure is the same one, the verifier
            // stays where they are and presents the code again. A tab opened under the freeze holds
            // no subscription here to answer: its subscribe was refused on the client, and the tab
            // sends it itself on this frame.
            Hilos::$cluster?->protectedModeClientNotifier()?->reassessPagesOfSession($sessionTokenHash);
        } catch (InvalidArgumentException $exception) {
            Logger::error('Protected mode: failed to tell an admitted verifier: ' . $exception->getMessage());
        }
    }

    /**
     * @param ?PreparedFreezeWrite $prepared Checked transition with its v2 bytes
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     */
    public function enterDeactivating(?PreparedFreezeWrite $prepared = null): void
    {
        $view = $this->runtimeView();
        if ($view === null) {
            return;
        }

        $view->actions->enterDeactivating($prepared?->draft);
        $this->persistFreeze($view, $prepared);
    }

    /**
     * @param ?Closure(): bool $canLift Whether this exact local lift still holds authority
     * @param ?Closure(): void $onApplied Continuation after the inactive phase is installed
     * @param ?Closure(): void $onRejected Local continuation when a deferred cleanup lost its authority
     * @param ?Closure(Closure): void $onDeferred Receives cancellation of an unstarted cleanup
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     */
    public function enterInactive(
        ?Closure $canLift = null,
        ?Closure $onApplied = null,
        ?Closure $onRejected = null,
        ?Closure $onDeferred = null,
    ): void {
        $view = $this->runtimeView();
        if ($view === null) {
            $onRejected?->__invoke();
            return;
        }

        $directWindow = $view->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW;

        $view->actions->enterInactive($canLift, function () use ($directWindow, $onApplied): void {
            // A crash before this cleanup still restores the last occupied phase from disk.
            $this->forgetPersistedFreeze();
            $onApplied?->__invoke();
            if (!$directWindow) {
                $this->resumeStoppedRoster();
            }
        }, $onRejected, $onDeferred);
    }

    /**
     * The frame owed once the ordinary roster is back, or immediately after direct lift.
     */
    public function finishLift(): void
    {
        // Tell everyone the mode lifted, the initiator included - both halves of it, the socket
        // that asked and the browser behind it: after a restore its data is as stale as anybody
        // else's, and the frame means "reload". It carries no copy, because nothing renders words
        // on the way out.
        $lifted = new ProtectedModeStateSignalData(active: false);
        Hilos::$cluster?->protectedModeClientNotifier()?->notifyProtectedModeState($lifted, null, null);
    }

    /**
     * Captures the original tabs now and queues their reload after the Nodes projection.
     *
     * @param Closure(): bool $isCurrent Authority of the completed local lift
     * @throws InvalidArgumentException When the protected-mode signal cannot be named
     */
    public function finishDirectLift(Closure $isCurrent): void
    {
        $notifier = Hilos::$cluster?->protectedModeClientNotifier();
        if ($this->afterLiftProjection === null || !$notifier instanceof PreparedProtectedModeClientNotifier) {
            $this->finishLift();
            return;
        }
        ($this->afterLiftProjection)($isCurrent, $notifier->prepareProtectedModeLift(...));
    }

    public function notifyInitiatorReady(?string $freezeId = null): void
    {
        $view = $this->runtimeView();
        if ($view === null) {
            return;
        }

        if ($view->initiatorAgentType === null) {
            Logger::warning('Protected mode: ready arrived but no initiator identity is recorded');
            return;
        }

        Hilos::$cluster?->protectedModeInitiatorRelay()?->deliverProtectedModeReady(
            $view->initiatorAgentType,
            $view->initiatorAgentIndex === null ? null : (string)$view->initiatorAgentIndex,
            $freezeId,
        );
    }

    /**
     * @param Generator<int, RtWork, int, ?RtPreparedDraft> $transition Original item action's RT preparation
     * @param ?LocalFreezeState $import Local proof accompanying a descriptor import
     * @return Generator<int, int, mixed, ?PreparedFreezeWrite> Same transition and its prepared v2 bytes
     */
    public function prepareFreezeWrite(Generator $transition, ?LocalFreezeState $import = null): Generator
    {
        $previous = $this->store->visitRestore;
        $draft = yield from WorkerCircleWork::paidRtSteps($transition);
        if ($draft === null || !$draft->draft instanceof StateProtectedModeRuntime || !$draft->owner instanceof StateProtectedModeRuntime
            || !$draft->isCurrent() || $previous !== $this->store->visitRestore) {
            return null;
        }
        $next = yield from VisitRestoreMark::prepare($previous, $draft->owner, $draft->draft, $import);
        $payload = yield from ProtectedModeFreezeStore::prepare($draft->draft, $next);

        return new PreparedFreezeWrite($draft, $payload, $this->store, $previous, $next);
    }

    /**
     * Leaves the row this node just wrote where a restarting daemon finds it.
     *
     * Written after the row and not before it, so what lands on disk is the phase that actually
     * took effect. The gap between the two writes is a fraction of a millisecond, while the outage
     * this file answers - a daemon killed during a restore - lasts minutes, so the direction of the
     * risk is the cheap one.
     *
     * A failure here is logged and the transition carries on. The freeze is already in the row and
     * already in force; what is lost is the ability to survive a restart, and taking the whole
     * transition down over it would abort a destructive operation that was going fine on a node
     * whose log directory has a problem.
     *
     * @param ProtectedModeRuntime $view Runtime singleton carrying the row just written
     * @param ?PreparedFreezeWrite $prepared Bytes prepared against this exact transition
     * @param ?VisitRestoreMark $mark Check computed before a synchronous descriptor write
     */
    private function persistFreeze(ProtectedModeRuntime $view, ?PreparedFreezeWrite $prepared, ?VisitRestoreMark $mark = null): void
    {
        if ($prepared !== null) {
            if (!$prepared->belongsTo($this->store)) {
                return;
            }
            $mark = $prepared->next;
        }
        if ($mark !== null && $mark !== $this->store->visitRestore) {
            $this->store->recordVisitRestore($mark);
            $freezer = Hilos::$cluster?->protectedModeAgentFreezer();
            if ($freezer instanceof WorkerServer) {
                $freezer->expectVisitRestore($mark);
            }
        }
        try {
            if ($prepared === null) {
                $this->store->save($view->toFreezeFileRow());
            } else {
                $this->store->savePrepared($prepared->payload);
            }
        } catch (EnvException|FileMoveException|FileWriteException|JsonException $e) {
            Logger::error(
                'Protected mode: the freeze could not be left on disk, a restart would reopen this '
                . "node: {$e->getMessage()}",
            );
        }
    }

    /**
     * Clears the freeze on disk, so a restart brings back an open node.
     *
     * Failure is logged rather than raised, as in {@see persistFreeze()} - and it errs the other
     * way: a file that outlives its freeze makes the next startup restore a freeze nobody is under,
     * which the watchdog reports at once and one operator command clears.
     */
    private function forgetPersistedFreeze(): void
    {
        try {
            $this->store->forget();
        } catch (EnvException|FileDeleteException|FileMoveException|FileWriteException|JsonException $e) {
            Logger::error(
                'Protected mode: the lifted freeze could not be cleared on disk, a restart would '
                . "bring it back: {$e->getMessage()}",
            );
        }
    }

    /**
     * @param ProtectedModeClientNotifier $notifier Local browser delivery port
     * @param ?RtRowValues $operation Original immutable operation
     * @param bool $active Whether this audience sees the lockout surface
     * @param bool $acceptsPass Whether the verification window is open
     * @param bool $passIssued Whether the open window has a code
     * @return ProtectedModeStateSignalData|ProtectedModeBrowserState Portable DTO or retained native presentation
     */
    private function browserState(
        ProtectedModeClientNotifier $notifier, ?RtRowValues $operation, bool $active, bool $acceptsPass = false, bool $passIssued = false,
    ): ProtectedModeStateSignalData|ProtectedModeBrowserState {
        $state = ProtectedModeBrowserState::forOperation($operation, $active, $acceptsPass, $passIssued);
        if ($state instanceof ProtectedModeStateSignalData || $notifier instanceof PreparedProtectedModeClientNotifier) {
            return $state;
        }
        try {
            return $state->materialize();
        } catch (InvalidFormatException|LogicException $failure) {
            Logger::error('Protected mode: the installed operation could not be presented: ' . $failure->getMessage());
            return $state->status;
        }
    }

    /**
     * Resolves the protected-mode runtime singleton, or null when this process holds no runtime state.
     *
     * Null is not a project opting out: the framework mounts this row for every project that has an
     * RT context at all, and both entries into the mode refuse before they reach the executor. What
     * is left here is defense in depth - an executor asked to freeze a node it cannot write to says
     * so and leaves the node open, instead of pretending it quiesced.
     *
     * @return ?ProtectedModeRuntime Runtime singleton view, or null when runtime state is unavailable
     */
    private function runtimeView(): ?ProtectedModeRuntime
    {
        $view = Hilos::$rt?->hilosProtectedModeRuntime;
        if ($view !== null) {
            return $view;
        }

        Logger::warning('Protected mode: this process holds no runtime state, this node cannot freeze');

        return null;
    }
}
