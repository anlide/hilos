<?php

declare(strict_types=1);

namespace Hilos\Runtime\View\Item;

use Closure;
use Generator;
use Hilos\Runtime\Exception\Item\RtItemActionsClassException;
use Hilos\Runtime\Exception\Item\RtItemPropertyNotFoundException;
use Hilos\Runtime\ProtectedModeAdmission;
use Hilos\Runtime\RtRowValues;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\View\Actions\Item\ProtectedModeRuntimeActions;
use Hilos\HilosException;
use LogicException;
use WeakReference;

/**
 * Read-only view of the protected-mode runtime singleton.
 *
 * The row carries the freeze this node is under: which phase it is in, whose agent is
 * allowed to keep working through it, and whose connection the verification window
 * lets back in once the operation is over. Both lockdown checks — the master welcome
 * path and the browser page guards — read it through {@see locksOut()}. Writing goes
 * through {@see ProtectedModeRuntimeActions}, so each phase change reaches the other
 * workers on this node.
 *
 * @extends RtItem<StateProtectedModeRuntime>
 *
 * @property-read string $phase Current lifecycle phase of the protected mode
 * @property-read ?string $entryMode How the mode was entered; null when inactive
 * @property-read ?string $operation Operation the initiator is running; null when inactive
 * @property-read ?string $freezeId Cluster barrier generation; null for inactive, standalone or legacy freezes
 * @property-read ?string $progressEpoch Epoch assigned to the local freeze context, if any
 * @property-read ?string $freezeAttemptId Enable attempt recorded for this generation; null when none was recorded
 * @property-read ?string $initiatorAcceptKey Accept key admitted in the verification window; null when none
 * @property-read ?string $initiatorSessionTokenHash Hash of the initiator browser's session token; null when none
 * @property-read ?string $initiatorAgentType Agent type of the initiator agent; null when inactive
 * @property-read ?int $initiatorAgentIndex Agent index of the initiator agent; null when inactive
 * @property-read ?string $initiatorNodeId Node hosting the initiator agent; null when inactive
 * @property-read ?int $startedAt Epoch milliseconds the freeze began; null when inactive
 * @property-read ?int $activatedAt Epoch seconds the freeze reached active; null before it does
 * @property-read ?int $progressAt Epoch seconds of the last progress mark behind the freeze; null when none
 * @property-read list<string> $passHashes Hashes of the passes minted for the verification; empty otherwise
 * @property-read list<string> $admittedSessionTokenHashes Session token hashes let in by a pass; empty otherwise
 * @property-read list<string> $circleSessionTokenHashes Session token hashes of the circle photographed at the freeze; empty otherwise
 * @property-read int $circleNamedCount How many people the circle named at the freeze; zero otherwise
 * @property-read bool $circlePhotographed Whether the current full cluster freeze has an installed photograph
 * @property-read bool $enteredFromBrowser Whether the freeze was opened from a browser session
 * @property-read ?string $diagnosticsNodeId Node these diagnostics describe; null until the master publishes them
 * @property-read ?int $stoppedAgentCount Agents this node is holding stopped; null until published
 * @property-read ?list<string> $preservedAgentTypes Agent types the full-stop policy leaves running; null until published
 * @property-read ?bool $agentStartGateClosed Whether agent start is actually closed; null until published
 * @property-read ?list<array<string, string|bool|null>> $maintenanceNodes Node reports; null while unavailable or unpublished
 * @property-read ?string $watchdogVerdict Current watchdog cause; null while clear or unpublished
 * @property-read list<string> $watchdogPendingNodeIds Pending nodes for the current overdue quiesce round; empty otherwise
 * @property-read ?int $watchdogQuiesceTimeoutSeconds Effective quiesce threshold in seconds; null until published
 * @property-read ?int $watchdogSilenceTimeoutSeconds Effective silence threshold in seconds; null until published
 * @property-read ?int $watchdogAlertIntervalSeconds Effective reminder interval in seconds; null until published
 * @property-read ?list<string> $watchdogAlertEmails Effective mail recipients; null until published, empty when configured so
 * @property-read ?bool $watchdogManualRestartIsNormal Last worker-reported manual restart policy; null before a report
 * @property-read ProtectedModeRuntimeActions $actions Write operations for the runtime singleton
 */
final class ProtectedModeRuntime extends RtItem
{
    /**
     * @param StateProtectedModeRuntime $state Backing runtime state
     */
    public function __construct(StateProtectedModeRuntime $state)
    {
        parent::__construct($state);
    }

    /**
     * @param string $name Property name
     * @return string|int|bool|array<array-key, mixed>|ProtectedModeRuntimeActions|null Property value
     * @throws RtItemActionsClassException When item actions class is missing or invalid
     * @throws RtItemPropertyNotFoundException When $name is not a declared property
     * @throws HilosException When an inherited getter or an implementation's relation read fails
     */
    public function __get(string $name): string|int|bool|array|ProtectedModeRuntimeActions|null
    {
        return match ($name) {
            StateProtectedModeRuntime::phase => $this->_state->phase,
            StateProtectedModeRuntime::entryMode => $this->_state->entryMode,
            StateProtectedModeRuntime::operation => $this->_state->operation,
            StateProtectedModeRuntime::freezeId => $this->_state->freezeId,
            StateProtectedModeRuntime::progressEpoch => $this->_state->progressEpoch,
            StateProtectedModeRuntime::freezeAttemptId => $this->_state->freezeAttemptId,
            StateProtectedModeRuntime::initiatorAcceptKey => $this->_state->initiatorAcceptKey,
            StateProtectedModeRuntime::initiatorSessionTokenHash => $this->_state->initiatorSessionTokenHash,
            StateProtectedModeRuntime::initiatorAgentType => $this->_state->initiatorAgentType,
            StateProtectedModeRuntime::initiatorAgentIndex => $this->_state->initiatorAgentIndex,
            StateProtectedModeRuntime::initiatorNodeId => $this->_state->initiatorNodeId,
            StateProtectedModeRuntime::startedAt => $this->_state->startedAt,
            StateProtectedModeRuntime::activatedAt => $this->_state->activatedAt,
            StateProtectedModeRuntime::progressAt => $this->_state->progressAt,
            StateProtectedModeRuntime::passHashes => $this->_state->passHashes,
            StateProtectedModeRuntime::admittedSessionTokenHashes => $this->_state->admittedSessionTokenHashes,
            StateProtectedModeRuntime::circleSessionTokenHashes => $this->_state->circleSessionTokenHashes,
            StateProtectedModeRuntime::circleNamedCount => $this->_state->circleNamedCount,
            StateProtectedModeRuntime::circlePhotographed => $this->_state->circlePhotographed,
            StateProtectedModeRuntime::enteredFromBrowser => $this->_state->enteredFromBrowser,
            StateProtectedModeRuntime::diagnosticsNodeId => $this->_state->diagnosticsNodeId,
            StateProtectedModeRuntime::stoppedAgentCount => $this->_state->stoppedAgentCount,
            StateProtectedModeRuntime::preservedAgentTypes => $this->_state->preservedAgentTypes,
            StateProtectedModeRuntime::agentStartGateClosed => $this->_state->agentStartGateClosed,
            StateProtectedModeRuntime::maintenanceNodes => $this->_state->maintenanceNodes,
            StateProtectedModeRuntime::watchdogVerdict => $this->_state->watchdogVerdict,
            StateProtectedModeRuntime::watchdogPendingNodeIds => $this->_state->watchdogPendingNodeIds,
            StateProtectedModeRuntime::watchdogQuiesceTimeoutSeconds => $this->_state->watchdogQuiesceTimeoutSeconds,
            StateProtectedModeRuntime::watchdogSilenceTimeoutSeconds => $this->_state->watchdogSilenceTimeoutSeconds,
            StateProtectedModeRuntime::watchdogAlertIntervalSeconds => $this->_state->watchdogAlertIntervalSeconds,
            StateProtectedModeRuntime::watchdogAlertEmails => $this->_state->watchdogAlertEmails,
            StateProtectedModeRuntime::watchdogManualRestartIsNormal => $this->_state->watchdogManualRestartIsNormal,
            RtItem::actions => $this->getItemActions(),
            default => parent::__get($name),
        };
    }

    /**
     * Whether a connection holding this accept key is locked out while the freeze is up.
     *
     * The rule itself lives on the state row ({@see StateProtectedModeRuntime::locksOut()})
     * together with the phase semantics it depends on; this delegate is what lets a caller
     * outside the runtime ask the question without holding the backing row.
     *
     * @param ?string $acceptKey Connection accept key to test, or null when none is known
     * @param ?string $sessionTokenHash Hash of the connection's session token, or null when it carries no session
     * @return bool Whether the connection is locked out right now
     */
    public function locksOut(?string $acceptKey, ?string $sessionTokenHash): bool
    {
        return $this->_state->locksOut($acceptKey, $sessionTokenHash);
    }

    /**
     * Detached admission rules for a notification already queued. Later phase and admission
     * writes must not choose its recipients again. No diagnostics or sync baseline is copied.
     *
     * @return self Read-only original admission rule, using the same locksOut() implementation
     */
    public function admissionSnapshot(): self
    {
        $copy = StateProtectedModeRuntime::create();
        $copy->phase = $this->_state->phase;
        $copy->initiatorAcceptKey = $this->_state->initiatorAcceptKey;
        $copy->initiatorSessionTokenHash = $this->_state->initiatorSessionTokenHash;
        $copy->admittedSessionTokenHashes = $this->_state->admittedSessionTokenHashes;
        $copy->circleSessionTokenHashes = $this->_state->circleSessionTokenHashes;
        return new self($copy);
    }

    /**
     * @return ?string Initiator hash usable in a local browser lookup
     */
    public function browserInitiatorHash(): ?string
    {
        return $this->_state->browserInitiatorHash();
    }

    /** @return ?RtRowValues Immutable initiator session hash from the installed row */
    public function initiatorSessionHashValue(): ?RtRowValues
    {
        return $this->_state->initiatorSessionHashValue();
    }

    /** @return ?RtRowValues Immutable operation text from the installed row */
    public function operationValue(): ?RtRowValues
    {
        return $this->_state->operationValue();
    }

    /**
     * @internal Reads the two textual parts of the watchdog's initiator label.
     * @return array{?RtRowValues, ?RtRowValues} Immutable agent type and node id
     */
    public function watchdogInitiatorValues(): array
    {
        return $this->_state->watchdogInitiatorValues();
    }

    /** @return ?RtRowValues Immutable generation identity, absent while the row is inactive */
    public function generationValue(): ?RtRowValues
    {
        return $this->_state->generationValue();
    }

    /** @return ?RtRowValues Immutable photograph list, absent for the empty default */
    public function circleHashValues(): ?RtRowValues
    {
        return $this->_state->circleHashValues();
    }

    /**
     * @internal The freeze coordinator reads existing rights without materializing the list.
     * @param bool $passes Whether to read codes or admitted sessions
     * @return ?RtRowValues Current immutable list
     */
    public function windowHashValues(bool $passes): ?RtRowValues
    {
        return $this->_state->windowHashValues($passes);
    }

    /**
     * @return bool Whether the installed window has issued a code
     * @throws LogicException When the installed list's lease is unavailable
     */
    public function hasPasses(): bool
    {
        return $this->windowHashValues(passes: true)?->isEmptyMap() === false;
    }

    /**
     * @param ?Closure(Generator<int, ?int>): void $retire Budget owner for any index that outlives the cursor
     * @return ProtectedModeAdmission Original rule whose large admission lists are indexed over retained portions
     */
    public function admissionPlan(?Closure $retire = null): ProtectedModeAdmission
    {
        return new ProtectedModeAdmission($this, $this->_state->circleHashValues(), $retire);
    }

    /**
     * Whether this connection belongs to the browser session that asked for the operation.
     *
     * The rule lives on the state row ({@see StateProtectedModeRuntime::belongsToInitiator()});
     * this delegate is what lets a caller outside the runtime - the backup page deciding whether
     * to offer the reopen block, and the action recomputing that decision on the click - ask the
     * question without holding the backing row.
     *
     * @param ?string $sessionTokenHash Hash of the connection's session token, or null when it carries no session
     * @return bool Whether the session behind this connection is the initiator's
     */
    public function belongsToInitiator(?string $sessionTokenHash): bool
    {
        return $this->_state->belongsToInitiator($sessionTokenHash);
    }

    /**
     * Whether this browser session presented a valid pass and was let in for the verification.
     *
     * The rule lives on the state row ({@see StateProtectedModeRuntime::admits()}); this
     * delegate is what lets the admission path ask whether a session is already recorded
     * without holding the backing row.
     *
     * @param ?string $sessionTokenHash Hash of the connection's session token, or null when it carries no session
     * @return bool Whether the session behind this connection holds a pass admitted right now
     */
    public function admits(?string $sessionTokenHash): bool
    {
        return $this->_state->admits($sessionTokenHash);
    }

    /**
     * Whether this browser session was photographed into the verifier circle at the freeze.
     *
     * The rule lives on the state row ({@see StateProtectedModeRuntime::admitsCircle()}); this
     * delegate is what lets the admission path ask whether a session was named in advance
     * without holding the backing row.
     *
     * @param ?string $sessionTokenHash Hash of the connection's session token, or null when it carries no session
     * @return bool Whether the session behind this connection is a circle member let in right now
     */
    public function admitsCircle(?string $sessionTokenHash): bool
    {
        return $this->_state->admitsCircle($sessionTokenHash);
    }

    /**
     * Whether this phase silences the writers the roster walk leaves running.
     *
     * The rule lives on the state row ({@see StateProtectedModeRuntime::silencesUnstoppedWriters()})
     * together with the phase set it depends on; this delegate is what lets the mail pool's durable
     * half and the analytics collector ask the question without holding the backing row.
     *
     * @return bool Whether the unstopped writers must write nothing right now
     */
    public function silencesUnstoppedWriters(): bool
    {
        return $this->_state->silencesUnstoppedWriters();
    }

    /**
     * @return bool Whether this row is a manual maintenance verification window
     */
    public function isManualMaintenanceWindow(): bool
    {
        return $this->_state->isManualMaintenanceWindow();
    }

    /**
     * @internal Identifies the installed diagnostic projection in constant work.
     * @return array{WeakReference<object>, ?WeakReference<object>} Row and field identities
     */
    public function maintenanceNodesBasis(): array
    {
        return [WeakReference::create($this->_state), $this->_state->maintenanceNodesVersion()];
    }

    /** @return array{WeakReference, ?WeakReference} Mounted row and freeze generation identities */
    public function freezeGenerationBasis(): array
    {
        return [WeakReference::create($this->_state), $this->_state->generationValue()?->rootIdentity()];
    }

    /** @return array{?WeakReference, ?WeakReference, ?int, ?int, ?int, ?WeakReference, ?bool} Current watchdog publication basis */
    public function watchdogPublicationBasis(): array
    {
        return $this->_state->watchdogPublicationBasis();
    }

    /**
     * @return array<string, mixed> Full state row
     */
    public function toArray(): array
    {
        return $this->_state->toArray();
    }

    /** @return array<string, mixed> Existing freeze-file projection of this row */
    public function toFreezeFileRow(): array
    {
        return $this->_state->toFreezeFileRow();
    }
}
