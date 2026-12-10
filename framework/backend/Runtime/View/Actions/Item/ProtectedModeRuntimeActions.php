<?php

declare(strict_types=1);

namespace Hilos\Runtime\View\Actions\Item;

use Closure;
use Generator;
use Hilos\Cluster\Peer\Topic\FreezeCircle;
use Hilos\Cluster\Peer\Topic\FreezeScannedText;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Hilos;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\ProtectedMode\DTO\ProtectedModeWatchdogSnapshot;
use Hilos\ProtectedMode\LocalFreezeState;
use Hilos\ProtectedMode\VerifierCircleSnapshot;
use Hilos\Runtime\Exception\Actions\RtActionsCollectionNameNullException;
use Hilos\Runtime\Exception\TruthSource\RtTruthSourceWriteNotAllowedException;
use Hilos\Runtime\Ordinary\RtOrdinaryAdmission;
use Hilos\Runtime\RtPreparedDraft;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Runtime\RtRowValues;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\Exception\State\RtRowCodecNotSupportedException;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\View\Item\ProtectedModeRuntime as ViewProtectedModeRuntime;
use Hilos\HilosException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Runtime\Exception\RtWriteBackpressureException;
use Hilos\Utils\Helpers\TimeHelper;
use LogicException;

/**
 * Write operations for the protected-mode runtime singleton.
 *
 * One method per phase of the freeze, mirroring the transitions the cluster orchestration
 * decides: the executor says which phase this node entered, and the row plus the RT sync
 * that carries it are this class's business. The daemon master of each node is the
 * registered truth source; {@see RtActions::ensureCanWrite()} enforces that.
 *
 * @extends RtActions<ViewProtectedModeRuntime, StateProtectedModeRuntime>
 * @property-read StateProtectedModeRuntime $state
 */
final class ProtectedModeRuntimeActions extends RtActions
{
    /**
     * Puts back the freeze this node went down under, read off the disk it was left on.
     *
     * The one write that establishes a freeze without a transition deciding it: the row is memory
     * only, so without this a restart under a freeze comes back open and serves clients over a
     * database whose restore never finished. It runs during startup, before any server binds, so
     * the first handshake after the restart is already locked out.
     *
     * **The browser the freeze was started from is carried; everything else a connection was
     * recognized by is dropped.** The accept key cannot be anything but dropped: it is minted on
     * the 101 and does not outlive the process that minted it. The passes and the sessions they
     * admitted are a decision rather than a consequence - a pass lasts minutes and is read out to
     * a verifier by voice, so one who was already inside asks for another instead of keeping the
     * run of a node over a cookie that outlived the daemon.
     *
     * The initiator's session hash stays for the reason the other three go: the exit from the
     * verification window stopped being terminal-only. Since HIL-676 it is a button on the backup
     * page, gated on {@see StateProtectedModeRuntime::belongsToInitiator()}, which refuses null -
     * so dropping the hash locked out no stranger, it locked out the one operator who started the
     * operation and left them a terminal as their only door. What comes back is therefore a row
     * that locks out everybody except that browser, and the operator lifts it either by the
     * button or by the ladder ({@see enterInactive()}) once they have looked at the data.
     * A manual maintenance window is different: its initiator has no browser exit button, so its
     * session hash is dropped too. After a restart an operator enters with a new maintenance pass
     * or opens the node from the console. This exception follows the operation and entry mode,
     * not the phase; a restore verification window still keeps its initiating browser. The
     * separate entered-from-browser fact survives either kind of restart for Maintenance's source label.
     * Live agent diagnostics, node reports and watchdog presentation are discarded even if the descriptor carries
     * them. They stay unpublished until this node's master publishes its current values again.
     *
     * TODO(HIL-93): the right to enter a frozen node belongs to the roles subsystem (HIL-93
     * anchors it, HIL-97 enforces it); until it exists this half of the decision is a session
     * hash, which names a browser rather than a person.
     *
     * @param StateProtectedModeRuntime $row Freeze row as it was left on disk
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When caller is not the truth source
     * @throws RtWriteBackpressureException When the source's ordinary RT FIFO has no room; nothing was written
     * @throws HilosException Whatever the row's read of the diff or the preparation of its RT operation raises
     * @throws InvalidArgumentException When the queued RT-sync signal cannot be named
     */
    public function restoreFromDisk(StateProtectedModeRuntime $row): void
    {
        $this->ensureCanWrite();

        $this->applyDiffWithSync([
            StateProtectedModeRuntime::phase => $row->phase,
            StateProtectedModeRuntime::entryMode => $row->entryMode,
            StateProtectedModeRuntime::operation => $row->operation,
            StateProtectedModeRuntime::freezeId => $row->freezeId,
            StateProtectedModeRuntime::progressEpoch => null,
            StateProtectedModeRuntime::freezeAttemptId => $row->freezeAttemptId,
            StateProtectedModeRuntime::initiatorAcceptKey => null,
            StateProtectedModeRuntime::initiatorSessionTokenHash => $row->isManualMaintenanceWindow()
                ? null
                : $row->initiatorSessionTokenHash,
            StateProtectedModeRuntime::initiatorAgentType => $row->initiatorAgentType,
            StateProtectedModeRuntime::initiatorAgentIndex => $row->initiatorAgentIndex,
            StateProtectedModeRuntime::initiatorNodeId => $row->initiatorNodeId,
            StateProtectedModeRuntime::startedAt => $row->startedAt,
            StateProtectedModeRuntime::activatedAt => $row->activatedAt,
            StateProtectedModeRuntime::progressAt => $row->progressAt,
            StateProtectedModeRuntime::passHashes => [],
            StateProtectedModeRuntime::admittedSessionTokenHashes => [],
            StateProtectedModeRuntime::circleSessionTokenHashes => [],
            StateProtectedModeRuntime::circleNamedCount => 0,
            StateProtectedModeRuntime::circlePhotographed => false,
            StateProtectedModeRuntime::enteredFromBrowser => $row->enteredFromBrowser,
            StateProtectedModeRuntime::diagnosticsNodeId => null,
            StateProtectedModeRuntime::stoppedAgentCount => null,
            StateProtectedModeRuntime::preservedAgentTypes => null,
            StateProtectedModeRuntime::agentStartGateClosed => null,
            StateProtectedModeRuntime::maintenanceNodes => null,
            StateProtectedModeRuntime::watchdogVerdict => null,
            StateProtectedModeRuntime::watchdogPendingNodeIds => [],
            StateProtectedModeRuntime::watchdogQuiesceTimeoutSeconds => null,
            StateProtectedModeRuntime::watchdogSilenceTimeoutSeconds => null,
            StateProtectedModeRuntime::watchdogAlertIntervalSeconds => null,
            StateProtectedModeRuntime::watchdogAlertEmails => null,
            StateProtectedModeRuntime::watchdogManualRestartIsNormal => null,
        ]);
    }

    /**
     * Assigns only a legacy generation; phase, rights, clocks and roster diagnostics stay intact.
     *
     * @param string $freezeId Locally generated nonempty correlation
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When caller is not the truth source
     * @throws RtWriteBackpressureException When the source's ordinary RT FIFO has no room; nothing was written
     * @throws HilosException Whatever the row's read of the diff or the preparation of its RT operation raises
     * @throws InvalidArgumentException When the queued RT-sync signal cannot be named
     */
    public function bootstrapFreezeId(string $freezeId): void
    {
        $this->ensureCanWrite();
        if ($this->state->phase === StateProtectedModeRuntime::PHASE_INACTIVE || $this->state->freezeId !== null) {
            return;
        }
        $this->applyDiffWithSync([
            StateProtectedModeRuntime::freezeId => $freezeId,
            StateProtectedModeRuntime::progressEpoch => null,
        ]);
    }

    /**
     * Imports the descriptor and existing rights in one write at the locally earned phase.
     *
     * @param ?LocalFreezeState $target Locally earned freeze state, or null to leave it untouched
     * @param ?RtPreparedDraft $prepared Checked row update and operation, if prepared in portions
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When caller is not the truth source
     * @throws RtWriteBackpressureException When the source's ordinary RT FIFO has no room; nothing was written
     * @throws HilosException Whatever the row's read of the diff or the preparation of its RT operation raises
     * @throws InvalidArgumentException When the queued RT-sync signal cannot be named
     */
    public function importLocalFreeze(?LocalFreezeState $target, ?RtPreparedDraft $prepared = null): void
    {
        $this->ensureCanWrite();
        if ($target === null) {
            return;
        }
        if ($prepared !== null) {
            $this->publishPreparedDraftWithSync($prepared);
            return;
        }
        $this->applyDiffWithSync($this->importDiff($target, $this->state->freezeId === $target->descriptor->freezeId));
    }

    /**
     * @param LocalFreezeState $target Locally earned freeze state
     * @return Generator<int, RtWork, int, ?RtPreparedDraft> Prepared import, absent if its live row changed
     * @throws HilosException When the draft or ordinary operation cannot be prepared
     * @throws LogicException When an internal backing lease has closed
     */
    public function prepareFreezeImport(LocalFreezeState $target): Generator
    {
        yield new RtWork();
        $hasBasis = $this->state->draftBasisGuard();
        $installed = $this->state->generationValue();
        $expected = $target->descriptor->freezeId;
        $sameGeneration = $installed === null || $expected === null
            ? $installed === null && $expected === null
            : (yield from FreezeScannedText::matchesRow($installed->reader(), $expected));

        return $hasBasis() ? yield from $this->prepareFreezeDiff($this->importDiff($target, $sameGeneration)) : null;
    }

    /**
     * @param LocalFreezeState $target Locally earned freeze state
     * @param bool $sameGeneration Whether the live generation carries the same exact identity
     * @return array<string, mixed> Fields the accepted transition writes through its ordinary action
     */
    private function importDiff(LocalFreezeState $target, bool $sameGeneration): array
    {
        $freeze = $target->descriptor;
        $diff = [
            StateProtectedModeRuntime::phase => $target->phase,
            StateProtectedModeRuntime::entryMode => $target->entryMode,
            StateProtectedModeRuntime::operation => $freeze->operation,
            StateProtectedModeRuntime::freezeAttemptId => $freeze->freezeAttemptId,
            StateProtectedModeRuntime::initiatorSessionTokenHash => $freeze->initiatorSessionTokenHash,
            StateProtectedModeRuntime::enteredFromBrowser => $freeze->initiatorSessionTokenHash !== null
                || ($sameGeneration && $this->state->enteredFromBrowser),
            StateProtectedModeRuntime::initiatorAgentType => $freeze->initiatorAgentType,
            StateProtectedModeRuntime::initiatorAgentIndex => $freeze->initiatorAgentIndex,
            StateProtectedModeRuntime::initiatorNodeId => $freeze->initiatorNodeId,
        ];
        if (!$sameGeneration) {
            $diff[StateProtectedModeRuntime::freezeId] = $freeze->freezeId;
            $diff[StateProtectedModeRuntime::passHashes] = [];
            $diff[StateProtectedModeRuntime::admittedSessionTokenHashes] = [];
            $diff[StateProtectedModeRuntime::circleNamedCount] = 0;
            $diff[StateProtectedModeRuntime::circleSessionTokenHashes] = [];
            $diff[StateProtectedModeRuntime::circlePhotographed] = false;
            $diff[StateProtectedModeRuntime::progressEpoch] = null;
            $diff[StateProtectedModeRuntime::initiatorAcceptKey] = null;
            $diff[StateProtectedModeRuntime::startedAt] = TimeHelper::nowMs();
            $diff[StateProtectedModeRuntime::activatedAt] = null;
            $diff[StateProtectedModeRuntime::progressAt] = null;
        }
        if (!$sameGeneration || $target->phase !== $this->state->phase) {
            if ($target->phase === StateProtectedModeRuntime::PHASE_ACTIVE) {
                $diff[StateProtectedModeRuntime::activatedAt] = time();
            } elseif ($target->phase === StateProtectedModeRuntime::PHASE_VERIFYING) {
                $diff[StateProtectedModeRuntime::progressAt] = time();
            }
        }
        return $diff;
    }

    /**
     * Publishes the local master's progress epoch to this node's workers.
     * Protected-mode orchestration calls this when it assigns or revokes the source path's epoch.
     *
     * @param ?string $epoch Epoch for the current source path, or null when it is cleared
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When caller is not the truth source
     * @throws RtWriteBackpressureException When the source's ordinary RT FIFO has no room; nothing was written
     * @throws HilosException Whatever the row's read of the diff or the preparation of its RT operation raises
     * @throws InvalidArgumentException When the queued RT-sync signal cannot be named
     */
    public function updateProgressEpoch(?string $epoch): void
    {
        $this->ensureCanWrite();

        $this->applyDiffWithSync([
            StateProtectedModeRuntime::progressEpoch => $epoch,
        ]);
    }

    /**
     * Publishes the local master's diagnostic node projection to this node's workers on change.
     * The array is the six-field runtime serialization boundary, not a freeze control payload.
     *
     * @param ?list<array<string, string|bool|null>> $nodes Node reports, or null while unavailable or unpublished
     * @throws InvalidFormatException When a report does not match the projection shape
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When caller is not the truth source
     * @throws RtWriteBackpressureException When the source's ordinary RT FIFO has no room; nothing was written
     * @throws HilosException Whatever the row's read of the diff or the preparation of its RT operation raises
     * @throws InvalidArgumentException When the queued RT-sync signal cannot be named
     */
    public function updateMaintenanceNodes(?array $nodes): void
    {
        $this->ensureCanWrite();

        $this->applyDiffWithSync([
            StateProtectedModeRuntime::maintenanceNodes => $nodes,
        ]);
    }

    /**
     * @internal Prepares the usual RT write on the diagnostic owner's budget.
     * @param RtRowValues $nodes Checked immutable projection with its existing row layout
     * @return Generator<int, RtWork, int, RtPreparedDraft> Prepared ordinary update owning the exact row basis
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When caller is not the truth source
     * @throws RtRowCodecNotSupportedException Never: the protected-mode row is bound
     * @throws InvalidFormatException When stored pages are malformed
     * @throws LogicException When a backing lease is inconsistent
     * @throws HilosException When the ordinary update cannot be prepared
     */
    public function prepareMaintenanceNodes(RtRowValues $nodes): Generator
    {
        $this->ensureCanWrite();
        $draft = $this->state->draftRow();
        $draft->patchPreparedMaintenanceNodes($nodes);
        return yield from $this->prepareDraftWithSync($draft);
    }

    /**
     * @internal The diagnostic owner rechecks its source basis before publishing.
     * @param RtPreparedDraft $draft Complete existing RT update to the current runtime row
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When caller is not the truth source
     * @throws RtWriteBackpressureException When the ordinary RT FIFO has no room
     * @throws HilosException When the draft or its sync cannot be published
     * @throws InvalidArgumentException When the prepared row basis has changed
     */
    public function publishDiagnostics(RtPreparedDraft $draft): void
    {
        $this->publishPreparedDraftWithSync($draft);
    }

    /**
     * Publishes one validated watchdog judgment and configuration to this node's workers.
     * The freeze descriptor is untouched; none of these values survives a restart.
     *
     * @param ProtectedModeWatchdogSnapshot $snapshot Current judgment and effective configuration
     * @throws InvalidFormatException When a verdict or string list is malformed
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When caller is not the truth source
     * @throws RtWriteBackpressureException When the source's ordinary RT FIFO has no room; nothing was written
     * @throws HilosException Whatever the row's read of the diff or the preparation of its RT operation raises
     * @throws InvalidArgumentException When the queued RT-sync signal cannot be named
     */
    public function updateWatchdog(ProtectedModeWatchdogSnapshot $snapshot): void
    {
        $this->ensureCanWrite();
        $validated = ProtectedModeWatchdogSnapshot::fromArray($snapshot->toArray());

        $this->applyDiffWithSync([
            StateProtectedModeRuntime::watchdogVerdict => $validated->watchdogVerdict,
            StateProtectedModeRuntime::watchdogPendingNodeIds => $validated->watchdogPendingNodeIds,
            StateProtectedModeRuntime::watchdogQuiesceTimeoutSeconds => $validated->watchdogQuiesceTimeoutSeconds,
            StateProtectedModeRuntime::watchdogSilenceTimeoutSeconds => $validated->watchdogSilenceTimeoutSeconds,
            StateProtectedModeRuntime::watchdogAlertIntervalSeconds => $validated->watchdogAlertIntervalSeconds,
            StateProtectedModeRuntime::watchdogAlertEmails => $validated->watchdogAlertEmails,
            StateProtectedModeRuntime::watchdogManualRestartIsNormal => $validated->watchdogManualRestartIsNormal,
        ]);
    }

    /**
     * @internal Prepares the usual watchdog update without expanding the pending list.
     * @param ProtectedModeWatchdogSnapshot $snapshot Judgment and effective configuration
     * @param RtRowValues $pending Prepared list of ids from the same observation
     * @return Generator<int, RtWork, int, RtPreparedDraft> Ordinary update owning the exact row basis
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When caller is not the truth source
     * @throws RtRowCodecNotSupportedException Never: the protected-mode row is bound
     * @throws InvalidFormatException When stored pages are malformed
     * @throws LogicException When a backing lease is inconsistent
     * @throws HilosException When the ordinary update cannot be prepared
     */
    public function prepareWatchdog(ProtectedModeWatchdogSnapshot $snapshot, RtRowValues $pending): Generator
    {
        $this->ensureCanWrite();
        $recipients = yield from RtRowWriter::encode($snapshot->watchdogAlertEmails, RtRowArena::process());
        $draft = $this->state->draftRow();
        $draft->patchPreparedWatchdog($snapshot, $pending, $recipients);
        return yield from $this->prepareDraftWithSync($draft);
    }

    /**
     * Publishes this node's agent-stop diagnostics onto the runtime row.
     *
     * The four values are a live fact this node's master holds. The write goes through this
     * mounted item action and syncs to the node's workers; the freeze file is not touched.
     * An empty preserved-type list is a published fact that the full-stop policy names no
     * exception. A list that is not a list of strings is refused by the same row reader the
     * freeze uses, before any field is written and before the sync.
     *
     * @param string $nodeId Node the counts describe
     * @param int $stoppedAgentCount Agents this node is holding stopped
     * @param array<mixed> $preservedAgentTypes Agent types the full-stop policy leaves running
     * @param bool $agentStartGateClosed Whether agent start is actually closed on this node
     * @throws InvalidFormatException When the preserved agent types are not a list of strings
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When caller is not the truth source
     * @throws RtWriteBackpressureException When the source's ordinary RT FIFO has no room; nothing was written
     * @throws HilosException Whatever the row's read of the diff or the preparation of its RT operation raises
     * @throws InvalidArgumentException When the queued RT-sync signal cannot be named
     */
    public function updateAgentDiagnostics(
        string $nodeId,
        int $stoppedAgentCount,
        array $preservedAgentTypes,
        bool $agentStartGateClosed,
    ): void {
        $this->ensureCanWrite();

        $this->applyDiffWithSync([
            StateProtectedModeRuntime::preservedAgentTypes => $preservedAgentTypes,
            StateProtectedModeRuntime::diagnosticsNodeId => $nodeId,
            StateProtectedModeRuntime::stoppedAgentCount => $stoppedAgentCount,
            StateProtectedModeRuntime::agentStartGateClosed => $agentStartGateClosed,
        ]);
    }

    /**
     * Records the freeze this node is entering and the identity allowed through it.
     *
     * The descriptor carries the operator's session hash to every master (HIL-1305), while the
     * accept key stays on the node of its socket. Neither admits anyone during frozen phases.
     *
     * A new freeze starts with no passes, admitted sessions or photograph. Catch-up can reinstall
     * the same generation under another authority, and keeps any photograph already accepted for it.
     *
     * @param ProtectedModeQuiesceData $freeze Operation and initiator identity the freeze protects
     * @param ?string $initiatorAcceptKey Accept key recorded here and admitted once the verification
     *                                    window opens; null on a follower node
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When caller is not the truth source
     * @throws RtWriteBackpressureException When the source's ordinary RT FIFO has no room; nothing was written
     * @throws HilosException Whatever the row's read of the diff or the preparation of its RT operation raises
     * @param ?RtPreparedDraft $prepared Checked row update and operation, if prepared in portions
     * @throws InvalidArgumentException When the queued RT-sync signal cannot be named
     */
    public function enterActivating(
        ProtectedModeQuiesceData $freeze,
        ?string $initiatorAcceptKey,
        ?RtPreparedDraft $prepared = null,
    ): void {
        $this->ensureCanWrite();

        if ($prepared !== null) {
            $this->publishPreparedDraftWithSync($prepared);
            return;
        }
        $this->applyDiffWithSync($this->activatingDiff($freeze, $initiatorAcceptKey));
    }

    /**
     * @param ProtectedModeQuiesceData $freeze Accepted generation and initiator
     * @param ?string $initiatorAcceptKey Local accept key carried into the stop
     * @return Generator<int, RtWork, int, ?RtPreparedDraft> Prepared activation, absent if its live row changed
     * @throws HilosException When the draft or ordinary operation cannot be prepared
     * @throws LogicException When an internal backing lease has closed
     */
    public function prepareFreezeActivation(ProtectedModeQuiesceData $freeze, ?string $initiatorAcceptKey): Generator
    {
        yield new RtWork();

        return yield from $this->prepareFreezeDiff($this->activatingDiff($freeze, $initiatorAcceptKey));
    }

    /**
     * @param ProtectedModeQuiesceData $freeze Accepted generation and initiator
     * @param ?string $initiatorAcceptKey Local accept key carried into the stop
     * @return array<string, mixed> Fields written before the roster stop
     */
    private function activatingDiff(ProtectedModeQuiesceData $freeze, ?string $initiatorAcceptKey): array
    {
        return [
            StateProtectedModeRuntime::phase => StateProtectedModeRuntime::PHASE_ACTIVATING,
            StateProtectedModeRuntime::entryMode => StateProtectedModeRuntime::ENTRY_MODE_FREEZE,
            StateProtectedModeRuntime::operation => $freeze->operation,
            StateProtectedModeRuntime::freezeId => $freeze->freezeId,
            StateProtectedModeRuntime::progressEpoch => null,
            StateProtectedModeRuntime::freezeAttemptId => $freeze->freezeAttemptId,
            StateProtectedModeRuntime::initiatorAcceptKey => $initiatorAcceptKey,
            StateProtectedModeRuntime::initiatorSessionTokenHash => $freeze->initiatorSessionTokenHash,
            StateProtectedModeRuntime::enteredFromBrowser => $freeze->initiatorSessionTokenHash !== null,
            StateProtectedModeRuntime::initiatorAgentType => $freeze->initiatorAgentType,
            StateProtectedModeRuntime::initiatorAgentIndex => $freeze->initiatorAgentIndex,
            StateProtectedModeRuntime::initiatorNodeId => $freeze->initiatorNodeId,
            StateProtectedModeRuntime::startedAt => TimeHelper::nowMs(),
            StateProtectedModeRuntime::activatedAt => null,
            StateProtectedModeRuntime::progressAt => null,
            StateProtectedModeRuntime::passHashes => [],
            StateProtectedModeRuntime::admittedSessionTokenHashes => [],
            StateProtectedModeRuntime::watchdogVerdict => null,
            StateProtectedModeRuntime::watchdogPendingNodeIds => [],
            StateProtectedModeRuntime::circleSessionTokenHashes => [],
            StateProtectedModeRuntime::circleNamedCount => 0,
            StateProtectedModeRuntime::circlePhotographed => false,
        ];
    }

    /**
     * @param array<string, mixed> Changed fields supplied by this row's action
     * @return Generator<int, RtWork, int, ?RtPreparedDraft> Ordinary mutation and diff against the original row version
     * @throws HilosException When the draft or ordinary operation cannot be prepared
     * @throws LogicException When an internal backing lease has closed
     */
    private function prepareFreezeDiff(array $diff): Generator
    {
        $draft = $this->state->draftRow();
        $hasBasis = $this->state->draftBasisGuard();
        $values = yield from RtRowWriter::encode($diff, RtRowArena::process());
        yield from $this->state->rowCodec()->patch($draft, $values->reader());

        return $hasBasis() ? yield from $this->prepareDraftWithSync($draft) : null;
    }

    /**
     * Opens a window directly while leaving the node's agents running.
     *
     * @param ProtectedModeQuiesceData $freeze Operation and initiator identity
     * @param ?string $initiatorAcceptKey Initiating connection, or null for CLI entry
     * @param ?RtPreparedDraft $prepared Existing update with prepared sync
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When caller is not the truth source
     * @throws RtWriteBackpressureException When the source's ordinary RT FIFO has no room; nothing was written
     * @throws HilosException Whatever the row's read of the diff or the preparation of its RT operation raises
     * @throws InvalidArgumentException When the queued RT-sync signal cannot be named
     */
    public function enterVerificationWindow(
        ProtectedModeQuiesceData $freeze,
        ?string $initiatorAcceptKey,
        ?RtPreparedDraft $prepared = null,
    ): void {
        $this->ensureCanWrite();
        if ($prepared !== null) {
            $this->publishPreparedDraftWithSync($prepared);
            return;
        }
        $this->applyDiffWithSync($this->verificationWindowDiff($freeze, $initiatorAcceptKey));
    }

    /**
     * @param ProtectedModeQuiesceData $freeze Accepted generation and initiator
     * @param ?string $initiatorAcceptKey Initiating connection, if present
     * @return Generator<int, RtWork, int, ?RtPreparedDraft> Phase update prepared against the original row version
     * @throws HilosException When the draft or ordinary operation cannot be prepared
     * @throws LogicException When an internal backing lease has closed
     */
    public function prepareVerificationWindow(ProtectedModeQuiesceData $freeze, ?string $initiatorAcceptKey): Generator
    {
        yield new RtWork();

        return yield from $this->prepareFreezeDiff($this->verificationWindowDiff($freeze, $initiatorAcceptKey));
    }

    /**
     * @param ProtectedModeQuiesceData $freeze Accepted generation and initiator
     * @param ?string $initiatorAcceptKey Initiating connection, if present
     * @return array<string, mixed> Exact phase update fields
     */
    private function verificationWindowDiff(ProtectedModeQuiesceData $freeze, ?string $initiatorAcceptKey): array
    {
        $nowMs = TimeHelper::nowMs();
        return [
            StateProtectedModeRuntime::phase => StateProtectedModeRuntime::PHASE_VERIFYING,
            StateProtectedModeRuntime::entryMode => StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW,
            StateProtectedModeRuntime::operation => $freeze->operation,
            StateProtectedModeRuntime::freezeId => $freeze->freezeId,
            StateProtectedModeRuntime::progressEpoch => null,
            StateProtectedModeRuntime::freezeAttemptId => $freeze->freezeAttemptId,
            StateProtectedModeRuntime::initiatorAcceptKey => $initiatorAcceptKey,
            StateProtectedModeRuntime::initiatorSessionTokenHash => $freeze->initiatorSessionTokenHash,
            StateProtectedModeRuntime::enteredFromBrowser => $freeze->initiatorSessionTokenHash !== null,
            StateProtectedModeRuntime::initiatorAgentType => $freeze->initiatorAgentType,
            StateProtectedModeRuntime::initiatorAgentIndex => $freeze->initiatorAgentIndex,
            StateProtectedModeRuntime::initiatorNodeId => $freeze->initiatorNodeId,
            StateProtectedModeRuntime::startedAt => $nowMs,
            StateProtectedModeRuntime::activatedAt => null,
            StateProtectedModeRuntime::progressAt => intdiv($nowMs, TimeConstants::MS_PER_SECOND),
            StateProtectedModeRuntime::passHashes => [],
            StateProtectedModeRuntime::admittedSessionTokenHashes => [],
            StateProtectedModeRuntime::circleSessionTokenHashes => [],
            StateProtectedModeRuntime::circleNamedCount => 0,
            StateProtectedModeRuntime::circlePhotographed => false,
            StateProtectedModeRuntime::watchdogVerdict => null,
            StateProtectedModeRuntime::watchdogPendingNodeIds => [],
        ];
    }

    /**
     * Marks the freeze fully established: every node has quiesced.
     *
     * Every new generation clears the verification rights in {@see enterActivating()}.
     * The photograph of a reinstalled full cluster generation can already be present.
     *
     * @param ?RtPreparedDraft $prepared Existing update with prepared sync
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When caller is not the truth source
     * @throws RtWriteBackpressureException When the source's ordinary RT FIFO has no room; nothing was written
     * @throws HilosException Whatever the row's read of the diff or the preparation of its RT operation raises
     * @throws InvalidArgumentException When the queued RT-sync signal cannot be named
     */
    public function enterActive(?RtPreparedDraft $prepared = null): void
    {
        $this->ensureCanWrite();
        if ($prepared !== null) {
            $this->publishPreparedDraftWithSync($prepared);
            return;
        }
        $this->applyDiffWithSync($this->activeDiff());
    }

    /**
     * @return Generator<int, RtWork, int, ?RtPreparedDraft> Phase update prepared against the original row version
     * @throws HilosException When the draft or ordinary operation cannot be prepared
     * @throws LogicException When an internal backing lease has closed
     */
    public function prepareActive(): Generator
    {
        yield new RtWork();

        return yield from $this->prepareFreezeDiff($this->activeDiff());
    }

    /**
     * @return array<string, mixed> Exact phase update fields
     */
    private function activeDiff(): array
    {
        $diff = [
            StateProtectedModeRuntime::phase => StateProtectedModeRuntime::PHASE_ACTIVE,
            StateProtectedModeRuntime::activatedAt => time(),
            StateProtectedModeRuntime::passHashes => [],
            StateProtectedModeRuntime::admittedSessionTokenHashes => [],
        ];
        if (!$this->state->circlePhotographed || $this->state->phase === StateProtectedModeRuntime::PHASE_VERIFYING) {
            $diff[StateProtectedModeRuntime::circleSessionTokenHashes] = [];
            $diff[StateProtectedModeRuntime::circleNamedCount] = 0;
            $diff[StateProtectedModeRuntime::circlePhotographed] = false;
        }

        return $diff;
    }

    /**
     * Opens the verification window: the operation is over, but the mode is not lifted yet.
     *
     * The operation and the whole initiator identity stay on the row - the initiator still
     * drives, and it is the only one that may end this phase in either direction.
     *
     * Reaching the window is itself progress, so it is stamped as one: the operation that just
     * finished may well have been silent for longer than the watchdog's threshold, and without
     * this stamp the window would be reported stuck the moment it opened, for the silence of the
     * step before it. What it is instead given is a full threshold of its own - a window nobody
     * ever ends is a real condition, and it has to be reported on its own account.
     *
     * @param bool $deferCircleAccess Withhold the installed circle hashes until the clustered roster returns
     * @param ?RtPreparedDraft $prepared Existing update with prepared sync
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When caller is not the truth source
     * @throws RtWriteBackpressureException When the source's ordinary RT FIFO has no room; nothing was written
     * @throws HilosException Whatever the row's read of the diff or the preparation of its RT operation raises
     * @throws InvalidArgumentException When the queued RT-sync signal cannot be named
     */
    public function enterVerifying(bool $deferCircleAccess = false, ?RtPreparedDraft $prepared = null): void
    {
        $this->ensureCanWrite();
        if ($prepared !== null) {
            $this->publishPreparedDraftWithSync($prepared);
            return;
        }
        $this->applyDiffWithSync($this->verifyingDiff($deferCircleAccess));
    }

    /**
     * @param bool $deferCircleAccess Withhold the installed circle hashes until the clustered roster returns
     * @return Generator<int, RtWork, int, ?RtPreparedDraft> Phase update prepared against the original row version
     * @throws HilosException When the draft or ordinary operation cannot be prepared
     * @throws LogicException When an internal backing lease has closed
     */
    public function prepareVerifying(bool $deferCircleAccess): Generator
    {
        yield new RtWork();

        return yield from $this->prepareFreezeDiff($this->verifyingDiff($deferCircleAccess));
    }

    /**
     * @param bool $deferCircleAccess Withhold the installed circle hashes until the clustered roster returns
     * @return array<string, mixed> Exact phase update fields
     */
    private function verifyingDiff(bool $deferCircleAccess): array
    {
        $diff = [
            StateProtectedModeRuntime::phase => StateProtectedModeRuntime::PHASE_VERIFYING,
            StateProtectedModeRuntime::progressAt => time(),
        ];
        if ($deferCircleAccess) {
            $diff[StateProtectedModeRuntime::circleSessionTokenHashes] = [];
        }
        return $diff;
    }

    /**
     * Stamps the row with the moment the operation behind the freeze last moved.
     *
     * The one write on this class that changes no phase: it records life, not a transition. The
     * value is taken here, on the master that owns the row, and never from the request that asked
     * for it - a mark carried on the wire would let a node with a skewed clock decide how long
     * another node's freeze may stay silent.
     *
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When caller is not the truth source
     * @throws RtWriteBackpressureException When the source's ordinary RT FIFO has no room; nothing was written
     * @throws HilosException Whatever the row's read of the diff or the preparation of its RT operation raises
     * @throws InvalidArgumentException When the queued RT-sync signal cannot be named
     */
    public function markProgress(): void
    {
        $this->ensureCanWrite();

        $this->applyDiffWithSync([
            StateProtectedModeRuntime::progressAt => time(),
        ]);
    }

    /**
     * Records one more pass minted for the verification in flight.
     *
     * Only the hash is stored; the clear key travels from the operator's terminal to the
     * verifier's browser and exists nowhere on this row.
     *
     * @param string $passHash SHA-256 of the minted pass
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When caller is not the truth source
     * @throws RtWriteBackpressureException When the source's ordinary RT FIFO has no room; nothing was written
     * @throws HilosException Whatever the row's read of the diff or the preparation of its RT operation raises
     * @throws InvalidArgumentException When the queued RT-sync signal cannot be named
     */
    public function issuePass(string $passHash): void
    {
        $this->ensureCanWrite();

        $this->applyDiffWithSync($this->state->appendedListDiff(StateProtectedModeRuntime::passHashes, $passHash));
    }

    /**
     * Records a browser session that presented a valid pass as let in.
     *
     * One entry per admitted session, and presenting the same pass again from a second tab of the
     * same browser adds nothing: the row is keyed by the session behind the connection, so one
     * browser is one entry however many sockets it opens. Without the guard the list would grow
     * by one on every reconnect of every tab of a verifier who is already inside. What bounds it
     * beyond that is the window rather than the count - both ways out of it ({@see enterActive()},
     * {@see enterInactive()}) clear the lists, and it is open for as long as an operator is
     * looking at the system.
     *
     * Membership is tested with {@see hash_equals()} rather than {@see in_array()} for the reason
     * {@see StateProtectedModeRuntime::admits()} compares that way: both sides are derived from a
     * secret.
     *
     * @param string $sessionTokenHash Hash of the admitted browser's session token
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When caller is not the truth source
     * @throws RtWriteBackpressureException When the source's ordinary RT FIFO has no room; nothing was written
     * @throws HilosException Whatever the row's read of the diff or the preparation of its RT operation raises
     * @throws InvalidArgumentException When the queued RT-sync signal cannot be named
     */
    public function admitSession(string $sessionTokenHash): void
    {
        $this->ensureCanWrite();

        foreach ($this->state->admittedSessionTokenHashes as $admittedSessionTokenHash) {
            if (hash_equals($admittedSessionTokenHash, $sessionTokenHash)) {
                return;
            }
        }

        $this->applyDiffWithSync(
            $this->state->appendedListDiff(StateProtectedModeRuntime::admittedSessionTokenHashes, $sessionTokenHash),
        );
    }

    /**
     * Publishes the validated list through the same RT admission as a single code or session.
     *
     * @internal The coordinator checks the window and list basis again before calling.
     * @param bool $passes Whether this list holds minted codes or admitted sessions
     * @param RtRowValues|RtPreparedDraft $hashes Segmented list or complete prepared update
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When caller is not the truth source
     * @throws RtWriteBackpressureException When the source's ordinary FIFO has no room
     * @throws RtRowCodecNotSupportedException Never: the protected-mode row is bound
     * @throws HilosException When the draft cannot be published
     * @throws InvalidArgumentException When the queued RT-sync signal cannot be named
     */
    public function applyPreparedWindowHashes(bool $passes, RtRowValues|RtPreparedDraft $hashes): void
    {
        $this->ensureCanWrite();
        if ($hashes instanceof RtRowValues) {
            $draft = $this->state->draftRow();
            $draft->patchPreparedWindowHashes($passes, $hashes);
            $hashes = $draft;
        }
        $this->publishPreparedDraftWithSync($hashes);
    }

    /**
     * @param bool $passes Whether this list holds minted codes or admitted sessions
     * @param RtRowValues $hashes Immutable list with the new accepted prefix
     * @return Generator<int, RtWork, int, RtPreparedDraft> Prepared installation against the current row
     * @throws HilosException When the draft or ordinary operation cannot be prepared
     * @throws LogicException When an internal backing lease has closed
     */
    public function prepareWindowHashesDraft(bool $passes, RtRowValues $hashes): Generator
    {
        yield new RtWork();
        $draft = $this->state->draftRow();
        $draft->patchPreparedWindowHashes($passes, $hashes);

        return yield from $this->prepareDraftWithSync($draft);
    }

    /**
     * Writes the verifier circle photographed on the initiator's ready relay, whole.
     *
     * Whole rather than one hash at a time, which is what tells it apart from
     * {@see admitSession()}: for a restore it is read under the freeze and before the database is
     * replaced; for direct entry it is read at closing. The standalone switch accepts only the
     * first direct photograph, so a repeat ready cannot replace who was admitted.
     *
     * A full cluster freeze records the first photograph with its generation, including an
     * empty one. The worker needs this proof when it relays a repeat ready. Standalone and
     * direct entries keep their existing empty-row behavior.
     *
     * @param VerifierCircleSnapshot|FreezeCircle $snapshot Circle photographed on the initiator's ready relay
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When caller is not the truth source
     * @throws RtWriteBackpressureException When the source's ordinary RT FIFO has no room; nothing was written
     * @throws HilosException Whatever the row's read of the diff or the preparation of its RT operation raises
     * @throws InvalidArgumentException When the queued RT-sync signal cannot be named
     */
    public function admitCircle(VerifierCircleSnapshot|FreezeCircle $snapshot): void
    {
        $this->ensureCanWrite();

        if ($snapshot instanceof VerifierCircleSnapshot && $snapshot->freezeId !== null
            && ($snapshot->freezeId !== $this->state->freezeId || $this->state->circlePhotographed)) {
            return;
        }

        $this->applyDiffWithSync([
            StateProtectedModeRuntime::circleSessionTokenHashes => $snapshot->sessionTokenHashes,
            StateProtectedModeRuntime::circleNamedCount => $snapshot->namedCount,
            StateProtectedModeRuntime::circlePhotographed => $this->state->freezeId !== null
                && $this->state->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE,
        ]);
    }

    /**
     * @param int $namedCount Number of named verifiers already checked on the IPC
     * @param RtRowValues $hashes Immutable list segmented from the original IPC input
     * @return Generator<int, RtWork, int, RtPreparedDraft> Prepared installation against the current row
     * @throws HilosException When the draft or ordinary operation cannot be prepared
     * @throws LogicException When an internal backing lease has closed
     */
    public function prepareCircleDraft(int $namedCount, RtRowValues $hashes): Generator
    {
        yield new RtWork();
        $draft = $this->state->draftRow();
        $draft->patchPreparedCircle($namedCount, $hashes);

        return yield from $this->prepareDraftWithSync($draft);
    }

    /**
     * @param int $namedCount Number of named verifiers already checked on the IPC
     * @param RtRowValues|RtPreparedDraft|null $prepared Segmented peer list or complete draft, absent for an empty standalone or direct window
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When caller is not the truth source
     * @throws RtWriteBackpressureException When the source's ordinary FIFO has no room
     * @throws RtRowCodecNotSupportedException Never: the protected-mode row is bound
     * @throws HilosException When the draft cannot be published
     * @throws InvalidArgumentException When the queued RT-sync signal cannot be named
     */
    public function admitPreparedCircle(int $namedCount, RtRowValues|RtPreparedDraft|null $prepared): void
    {
        $this->ensureCanWrite();
        if ($prepared === null) {
            if ($namedCount === 0) {
                return;
            }
            throw new InvalidArgumentException('A named circle requires a prepared row update');
        }
        if ($prepared instanceof RtRowValues) {
            $draft = $this->state->draftRow();
            $draft->patchPreparedCircle($namedCount, $prepared);
            $prepared = $draft;
        }

        $this->publishPreparedDraftWithSync($prepared);
    }

    /**
     * Marks the freeze as lifting; the lockdown stays up until it is inactive.
     *
     * @param ?RtPreparedDraft $prepared Existing update with prepared sync
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When caller is not the truth source
     * @throws RtWriteBackpressureException When the source's ordinary RT FIFO has no room; nothing was written
     * @throws HilosException Whatever the row's read of the diff or the preparation of its RT operation raises
     * @throws InvalidArgumentException When the queued RT-sync signal cannot be named
     */
    public function enterDeactivating(?RtPreparedDraft $prepared = null): void
    {
        $this->ensureCanWrite();
        if ($prepared !== null) {
            $this->publishPreparedDraftWithSync($prepared);
            return;
        }
        $this->applyDiffWithSync($this->deactivatingDiff());
    }

    /**
     * @return Generator<int, RtWork, int, ?RtPreparedDraft> Phase update prepared against the original row version
     * @throws HilosException When the draft or ordinary operation cannot be prepared
     * @throws LogicException When an internal backing lease has closed
     */
    public function prepareDeactivating(): Generator
    {
        yield new RtWork();

        return yield from $this->prepareFreezeDiff($this->deactivatingDiff());
    }

    /**
     * @return array<string, mixed> Exact phase update fields
     */
    private function deactivatingDiff(): array
    {
        return [
            StateProtectedModeRuntime::phase => StateProtectedModeRuntime::PHASE_DEACTIVATING,
        ];
    }

    /**
     * Lifts the freeze and forgets the initiator.
     *
     * The whole identity is cleared with the phase: a stale accept key left on the row would hand
     * one connection a privilege after the operation that earned it is over, and a stale session
     * hash would hand it to a whole browser, for as long as its cookie lives. The passes, the
     * sessions they admitted and the photographed circle go the same way and for the same reason.
     *
     * A terminal transition: it takes the service reserve of the source's FIFO and is never refused
     * for want of room - one the reserve cannot take now is owed and retried as the FIFO frees.
     *
     * @param ?Closure(): bool $canLift Authority check on each attempt, including a reserve retry
     * @param ?Closure(): void $onApplied Local continuation once this row has reached inactive
     * @param ?Closure(): void $onRejected Local continuation when a deferred cleanup lost its authority
     * @param ?Closure(Closure): void $onDeferred Receives cancellation of this exact owed transition
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When caller is not the truth source
     * @throws HilosException Whatever the row's read of the diff or the preparation of its RT operation raises
     * @throws InvalidArgumentException When the queued RT-sync signal cannot be named
     */
    public function enterInactive(
        ?Closure $canLift = null,
        ?Closure $onApplied = null,
        ?Closure $onRejected = null,
        ?Closure $onDeferred = null,
    ): void {
        $this->ensureCanWrite();
        $basis = $this->state->generationValue();
        $diff = [
            StateProtectedModeRuntime::phase => StateProtectedModeRuntime::PHASE_INACTIVE,
            StateProtectedModeRuntime::entryMode => null,
            StateProtectedModeRuntime::operation => null,
            StateProtectedModeRuntime::freezeId => null,
            StateProtectedModeRuntime::progressEpoch => null,
            StateProtectedModeRuntime::freezeAttemptId => null,
            StateProtectedModeRuntime::initiatorAcceptKey => null,
            StateProtectedModeRuntime::initiatorSessionTokenHash => null,
            StateProtectedModeRuntime::enteredFromBrowser => false,
            StateProtectedModeRuntime::initiatorAgentType => null,
            StateProtectedModeRuntime::initiatorAgentIndex => null,
            StateProtectedModeRuntime::initiatorNodeId => null,
            StateProtectedModeRuntime::startedAt => null,
            StateProtectedModeRuntime::activatedAt => null,
            StateProtectedModeRuntime::progressAt => null,
            StateProtectedModeRuntime::passHashes => [],
            StateProtectedModeRuntime::admittedSessionTokenHashes => [],
            StateProtectedModeRuntime::circleSessionTokenHashes => [],
            StateProtectedModeRuntime::circleNamedCount => 0,
            StateProtectedModeRuntime::circlePhotographed => false,
            StateProtectedModeRuntime::watchdogVerdict => null,
            StateProtectedModeRuntime::watchdogPendingNodeIds => [],
        ];
        if ($canLift === null && $onApplied === null && $onRejected === null && $onDeferred === null) {
            $this->applyDiffAsCleanup($diff);
            return;
        }
        $generation = $basis?->rootIdentity();
        $pending = true;
        $reject = static function () use (&$pending, $onRejected): void {
            if ($pending) {
                $pending = false;
                $onRejected?->__invoke();
            }
        };
        RtOrdinaryAdmission::updateAsCleanup(StateProtectedModeRuntime::RT_ITEM, $this->state,
            function () use ($generation, $diff, $canLift, $onApplied, $reject, &$pending): void {
                $current = $this->state->generationValue();
                if ($this->state->phase === StateProtectedModeRuntime::PHASE_INACTIVE
                    || ($generation === null ? $current !== null : $generation->get() === null
                        || $generation->get() !== $current?->rootIdentity()->get())
                    || ($canLift !== null && !$canLift())) {
                    $reject();
                    return;
                }
                $this->applyDiffWithSync($diff);
                if ($this->state->phase === StateProtectedModeRuntime::PHASE_INACTIVE && ($canLift === null || $canLift())) {
                    $pending = false;
                    $onApplied?->__invoke();
                } else {
                    $reject();
                }
            },
            $onRejected === null && $onDeferred === null ? null : $reject,
        );
        if ($pending && $onDeferred !== null) {
            // The singleton's transition calls reject on displacement. Also check the row
            // identity before acting on the queue's key, since a remount can replace the row.
            $onDeferred(function () use (&$pending, $reject): void {
                if (!$pending) {
                    return;
                }
                if (RtOrdinaryAdmission::owesUpdate(StateProtectedModeRuntime::RT_ITEM, $this->state)) {
                    RtOrdinaryAdmission::supersedeOwed(StateProtectedModeRuntime::RT_ITEM, $this->state->getId());
                } else {
                    $reject();
                }
            });
        }
    }

    /**
     * Invalidates analytics and cues the native consumer before a potentially refused sync.
     *
     * @throws RtTruthSourceWriteNotAllowedException When caller is not the truth source
     */
    protected function sync(): void
    {
        Hilos::$ac?->invalidateProtectedMode();
        Hilos::$rt?->noteProtectedModeChanged();
        parent::sync();
    }
}
