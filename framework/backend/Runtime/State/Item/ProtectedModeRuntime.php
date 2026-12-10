<?php

declare(strict_types=1);

namespace Hilos\Runtime\State\Item;

use Generator;
use Hilos\Cluster\ClusterContext;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\ProtectedMode\DTO\ProtectedModeWatchdogSnapshot;
use Hilos\ProtectedMode\ProtectedModeStuckVerdict;
use Hilos\ProtectedMode\VerifierCircleSnapshot;
use Hilos\Runtime\Row\ProtectedModeRuntimeRowCodec;
use Hilos\Runtime\Row\RtRowKind;
use Hilos\Runtime\Row\RtRowRole;
use Hilos\Runtime\RtRowCodec;
use Hilos\Runtime\RtRowReader;
use Hilos\Runtime\RtRowValues;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\Snapshot\RtWork;
use LogicException;
use WeakReference;

/**
 * ProtectedModeRuntime - the singleton runtime state of the protected mode subsystem.
 *
 * Framework-owned runtime state registered by the project as a single item, mirroring
 * {@see BackupRuntime}. It tracks an ordinary freeze for a destructive operation or a
 * direct verification window, so the master's welcome path and browser page guards can
 * keep visitors out while admitting the initiator, circle and code holders in the window.
 *
 * The truth source is the leader daemon: the leader gates every state decision behind
 * {@see ClusterContext::amLeader()} and drives the two-phase freeze
 * (activating -> active). Each node keeps a local writer so the row reaches that node's
 * workers: the leader writes by its own decision, followers write in reaction to the
 * peer QUIESCE/LIFT frames. This foundation defines the row shape only; the writer seam
 * and orchestration land in later slices of HIL-267.
 */
final class ProtectedModeRuntime extends RtState
{
    /** Runtime item alias registered by the project and used for RT sync. */
    public const string RT_ITEM = 'hilosProtectedModeRuntime';

    /** Stable singleton row id. */
    public const string ID = 'runtime';

    /** Phase value: no protected operation in flight. */
    public const string PHASE_INACTIVE = 'inactive';

    /** Phase value: initiator asked, leader is collecting quiesced reports. */
    public const string PHASE_ACTIVATING = 'activating';

    /** Phase value: every node quiesced, the initiator may run its operation. */
    public const string PHASE_ACTIVE = 'active';

    /** Phase value: the operation is over and a hand-picked circle verifies before the mode lifts for all. */
    public const string PHASE_VERIFYING = 'verifying';

    /** Phase value: initiator finished, the leader is lifting the freeze. */
    public const string PHASE_DEACTIVATING = 'deactivating';

    /** Entry through the ordinary two-phase freeze. */
    public const string ENTRY_MODE_FREEZE = 'freeze';

    /** Entry straight into the verification window without stopping agents. */
    public const string ENTRY_MODE_VERIFICATION_WINDOW = 'verification_window';

    /** Operation value for a directly entered manual maintenance window. */
    public const string OPERATION_MANUAL_MAINTENANCE = 'manual_maintenance';

    public const string phase = 'phase';
    public const string entryMode = 'entryMode';
    public const string operation = 'operation';
    public const string freezeId = 'freezeId';
    public const string progressEpoch = 'progressEpoch';
    public const string freezeAttemptId = 'freezeAttemptId';
    public const string initiatorAcceptKey = 'initiatorAcceptKey';
    public const string initiatorSessionTokenHash = 'initiatorSessionTokenHash';
    public const string initiatorAgentType = 'initiatorAgentType';
    public const string initiatorAgentIndex = 'initiatorAgentIndex';
    public const string initiatorNodeId = 'initiatorNodeId';
    public const string startedAt = 'startedAt';
    public const string activatedAt = 'activatedAt';
    public const string progressAt = 'progressAt';
    public const string passHashes = 'passHashes';
    public const string admittedSessionTokenHashes = 'admittedSessionTokenHashes';
    public const string circleSessionTokenHashes = 'circleSessionTokenHashes';
    public const string circleNamedCount = 'circleNamedCount';
    public const string circlePhotographed = 'circlePhotographed';
    public const string enteredFromBrowser = 'enteredFromBrowser';
    public const string diagnosticsNodeId = 'diagnosticsNodeId';
    public const string stoppedAgentCount = 'stoppedAgentCount';
    public const string preservedAgentTypes = 'preservedAgentTypes';
    public const string agentStartGateClosed = 'agentStartGateClosed';
    public const string maintenanceNodes = 'maintenanceNodes';
    public const string watchdogVerdict = 'watchdogVerdict';
    public const string watchdogPendingNodeIds = 'watchdogPendingNodeIds';
    public const string watchdogQuiesceTimeoutSeconds = 'watchdogQuiesceTimeoutSeconds';
    public const string watchdogSilenceTimeoutSeconds = 'watchdogSilenceTimeoutSeconds';
    public const string watchdogAlertIntervalSeconds = 'watchdogAlertIntervalSeconds';
    public const string watchdogAlertEmails = 'watchdogAlertEmails';
    public const string watchdogManualRestartIsNormal = 'watchdogManualRestartIsNormal';

    /** Hash algorithm the initiator's session token is stored and compared under. */
    private const string SESSION_TOKEN_HASH_ALGO = 'sha256';

    /** Width of the hex digest this node derives from a browser session token. */
    public const int BROWSER_SESSION_HASH_LENGTH = 64;

    /** The existing diagnostic record boundary; nullable fields must still be present. */
    private const array MAINTENANCE_NODE_TYPES = [
        'nodeId' => 'text',
        'nodeName' => '?text',
        self::phase => '?text',
        'quiesced' => '?bool',
        'isLeader' => 'bool',
        'isInitiator' => 'bool',
        'reportState' => 'text',
    ];

    /** Fixed row schema; variable values live in segmented pages. */
    private const array FIELD_TYPES = [
        self::phase => 'text',
        self::entryMode => '?text',
        self::operation => '?text',
        self::freezeId => '?text',
        self::progressEpoch => '?text',
        self::freezeAttemptId => '?text',
        self::initiatorAcceptKey => '?text',
        self::initiatorSessionTokenHash => '?text',
        self::initiatorAgentType => '?text',
        self::initiatorAgentIndex => '?int',
        self::initiatorNodeId => '?text',
        self::startedAt => '?int',
        self::activatedAt => '?int',
        self::progressAt => '?int',
        self::passHashes => 'list',
        self::admittedSessionTokenHashes => 'list',
        self::circleSessionTokenHashes => 'list',
        self::circleNamedCount => 'int',
        self::circlePhotographed => 'bool',
        self::enteredFromBrowser => 'bool',
        self::diagnosticsNodeId => '?text',
        self::stoppedAgentCount => '?int',
        self::preservedAgentTypes => '?list',
        self::agentStartGateClosed => '?bool',
        self::maintenanceNodes => '?nodes',
        self::watchdogVerdict => '?text',
        self::watchdogPendingNodeIds => 'list',
        self::watchdogQuiesceTimeoutSeconds => '?int',
        self::watchdogSilenceTimeoutSeconds => '?int',
        self::watchdogAlertIntervalSeconds => '?int',
        self::watchdogAlertEmails => '?list',
        self::watchdogManualRestartIsNormal => '?bool',
    ];

    /** Application property defaults, not defaults for missing required incoming fields. */
    private const array FIELD_DEFAULTS = [
        self::phase => self::PHASE_INACTIVE,
        self::entryMode => null,
        self::operation => null,
        self::freezeId => null,
        self::progressEpoch => null,
        self::freezeAttemptId => null,
        self::initiatorAcceptKey => null,
        self::initiatorSessionTokenHash => null,
        self::initiatorAgentType => null,
        self::initiatorAgentIndex => null,
        self::initiatorNodeId => null,
        self::startedAt => null,
        self::activatedAt => null,
        self::progressAt => null,
        self::passHashes => [],
        self::admittedSessionTokenHashes => [],
        self::circleSessionTokenHashes => [],
        self::circleNamedCount => 0,
        self::circlePhotographed => false,
        self::enteredFromBrowser => false,
        self::diagnosticsNodeId => null,
        self::stoppedAgentCount => null,
        self::preservedAgentTypes => null,
        self::agentStartGateClosed => null,
        self::maintenanceNodes => null,
        self::watchdogVerdict => null,
        self::watchdogPendingNodeIds => [],
        self::watchdogQuiesceTimeoutSeconds => null,
        self::watchdogSilenceTimeoutSeconds => null,
        self::watchdogAlertIntervalSeconds => null,
        self::watchdogAlertEmails => null,
        self::watchdogManualRestartIsNormal => null,
    ];

    /** Exactly the fields accepted by the legacy patch door. */
    private const array PATCH_FIELDS = [
        self::phase => true,
        self::entryMode => true,
        self::operation => true,
        self::freezeId => true,
        self::progressEpoch => true,
        self::freezeAttemptId => true,
        self::initiatorAcceptKey => true,
        self::initiatorSessionTokenHash => true,
        self::initiatorAgentType => true,
        self::initiatorAgentIndex => true,
        self::initiatorNodeId => true,
        self::startedAt => true,
        self::activatedAt => true,
        self::progressAt => true,
        self::passHashes => true,
        self::admittedSessionTokenHashes => true,
        self::circleSessionTokenHashes => true,
        self::circleNamedCount => true,
        self::circlePhotographed => true,
        self::enteredFromBrowser => true,
        self::diagnosticsNodeId => true,
        self::stoppedAgentCount => true,
        self::preservedAgentTypes => true,
        self::agentStartGateClosed => true,
        self::maintenanceNodes => true,
        self::watchdogVerdict => true,
        self::watchdogPendingNodeIds => true,
        self::watchdogQuiesceTimeoutSeconds => true,
        self::watchdogSilenceTimeoutSeconds => true,
        self::watchdogAlertIntervalSeconds => true,
        self::watchdogAlertEmails => true,
        self::watchdogManualRestartIsNormal => true,
    ];

    /** Current lifecycle phase of the protected mode. */
    public string $phase {
        get => isset($this->rowValues()[self::phase])
            ? $this->rowValues()[self::phase]->toNative()
            : self::FIELD_DEFAULTS[self::phase];
        set {
            $this->setRowValue(self::phase, RtRowValues::fromNative($value));
        }
    }

    /** How this window was entered, or null when inactive. */
    public ?string $entryMode {
        get => ($this->rowValues()[self::entryMode] ?? null)?->toNative();
        set {
            $this->setRowValue(self::entryMode, $value === null ? null : RtRowValues::fromNative($value));
        }
    }

    /** Operation name the initiator is running, or null when inactive. */
    public ?string $operation {
        get => ($this->rowValues()[self::operation] ?? null)?->toNative();
        set {
            $this->setRowValue(self::operation, $value === null ? null : RtRowValues::fromNative($value));
        }
    }

    /** Cluster barrier generation; null while inactive, standalone or restored from a legacy file. */
    public ?string $freezeId {
        get => ($this->rowValues()[self::freezeId] ?? null)?->toNative();
        set {
            $this->setRowValue(self::freezeId, $value === null ? null : RtRowValues::fromNative($value));
        }
    }

    /** Progress epoch assigned to this node's current freeze context. */
    public ?string $progressEpoch {
        get => ($this->rowValues()[self::progressEpoch] ?? null)?->toNative();
        set {
            $this->setRowValue(self::progressEpoch, $value === null ? null : RtRowValues::fromNative($value));
        }
    }

    /** Enable attempt recorded for this generation, or null when no attempt was recorded. */
    public ?string $freezeAttemptId {
        get => ($this->rowValues()[self::freezeAttemptId] ?? null)?->toNative();
        set {
            $this->setRowValue(self::freezeAttemptId, $value === null ? null : RtRowValues::fromNative($value));
        }
    }

    /** Accept key of the initiator connection, admitted in the verification window, or null. */
    public ?string $initiatorAcceptKey {
        get => ($this->rowValues()[self::initiatorAcceptKey] ?? null)?->toNative();
        set {
            $this->setRowValue(self::initiatorAcceptKey, $value === null ? null : RtRowValues::fromNative($value));
        }
    }

    /**
     * SHA-256 of the session token of the browser that asked for the operation, or null.
     *
     * The accept key above names one socket; this names the browser behind it, and it is what
     * survives a reload - the accept key is minted on the 101 and a reloaded tab arrives with a
     * new one, which is how the initiator used to lock itself out of its own restore (HIL-655).
     *
     * Only the hash is kept. The row lives in runtime state and travels the cluster, while the
     * token itself is the key to the account: the same reason {@see self::$passHashes} keeps
     * hashes and not the passes they were minted from.
     */
    public ?string $initiatorSessionTokenHash {
        get => ($this->rowValues()[self::initiatorSessionTokenHash] ?? null)?->toNative();
        set {
            $this->setRowValue(self::initiatorSessionTokenHash, $value === null ? null : RtRowValues::fromNative($value));
        }
    }

    /** Agent type of the initiator agent left running during the freeze, or null. */
    public ?string $initiatorAgentType {
        get => ($this->rowValues()[self::initiatorAgentType] ?? null)?->toNative();
        set {
            $this->setRowValue(self::initiatorAgentType, $value === null ? null : RtRowValues::fromNative($value));
        }
    }

    /** Agent index of the initiator agent left running during the freeze, or null. */
    public ?int $initiatorAgentIndex {
        get => $this->rowValues()[self::initiatorAgentIndex] ?? self::FIELD_DEFAULTS[self::initiatorAgentIndex];
        set {
            $this->setRowValue(self::initiatorAgentIndex, $value);
        }
    }

    /** Node id that hosts the initiator agent, or null when inactive. */
    public ?string $initiatorNodeId {
        get => ($this->rowValues()[self::initiatorNodeId] ?? null)?->toNative();
        set {
            $this->setRowValue(self::initiatorNodeId, $value === null ? null : RtRowValues::fromNative($value));
        }
    }

    /** Epoch milliseconds when the leader began activating, or null when inactive. */
    public ?int $startedAt {
        get => $this->rowValues()[self::startedAt] ?? self::FIELD_DEFAULTS[self::startedAt];
        set {
            $this->setRowValue(self::startedAt, $value);
        }
    }

    /** Epoch seconds when the mode reached active, or null before it does. */
    public ?int $activatedAt {
        get => $this->rowValues()[self::activatedAt] ?? self::FIELD_DEFAULTS[self::activatedAt];
        set {
            $this->setRowValue(self::activatedAt, $value);
        }
    }

    /**
     * Epoch seconds of the last progress mark the operation behind the freeze left, or null.
     *
     * What tells a long operation from a hung one: the initiator stamps it whenever its own work
     * moved, so a watchdog reading a stale value knows nothing is happening rather than merely
     * that time has passed. The value is written by the master that owns this row and is never
     * carried on the wire - the mark travels as a bare fact, so a node with a skewed clock cannot
     * push the arithmetic that reads it around.
     */
    public ?int $progressAt {
        get => $this->rowValues()[self::progressAt] ?? self::FIELD_DEFAULTS[self::progressAt];
        set {
            $this->setRowValue(self::progressAt, $value);
        }
    }

    /**
     * SHA-256 of every pass minted for the verification in flight; empty on every other phase.
     *
     * The pass itself is never stored: the clear key exists only in the operator's terminal
     * and in the verifier's browser, so a runtime snapshot that reaches a log leaks nothing
     * that opens the system.
     *
     * @var list<string>
     */
    public array $passHashes {
        get => isset($this->rowValues()[self::passHashes])
            ? $this->rowValues()[self::passHashes]->toNative()
            : self::FIELD_DEFAULTS[self::passHashes];
        set {
            $this->setRowValue(self::passHashes, RtRowValues::fromNative($value));
        }
    }

    /**
     * Session token hashes of the browsers that presented a valid pass; empty on every other phase.
     *
     * @var list<string>
     */
    public array $admittedSessionTokenHashes {
        get => isset($this->rowValues()[self::admittedSessionTokenHashes])
            ? $this->rowValues()[self::admittedSessionTokenHashes]->toNative()
            : self::FIELD_DEFAULTS[self::admittedSessionTokenHashes];
        set {
            $this->setRowValue(self::admittedSessionTokenHashes, RtRowValues::fromNative($value));
        }
    }

    /**
     * Session token hashes of the verifier circle photographed at the freeze; empty on every other phase.
     *
     * The list beside the one above, and the difference is who filled it. That one grows as
     * people spell a code into the placeholder; this one is written once, under the freeze and
     * before the database is replaced, out of the intersection of the named circle with the hall
     * that was actually online ({@see VerifierCircleSnapshot::capture()}). Nobody is added to it
     * afterwards: the circle table is in the database the restore rewrites, so the only honest
     * moment to read it is before the swap.
     *
     * @var list<string>
     */
    public array $circleSessionTokenHashes {
        get => isset($this->rowValues()[self::circleSessionTokenHashes])
            ? $this->rowValues()[self::circleSessionTokenHashes]->toNative()
            : self::FIELD_DEFAULTS[self::circleSessionTokenHashes];
        set {
            $this->setRowValue(self::circleSessionTokenHashes, RtRowValues::fromNative($value));
        }
    }

    /**
     * How many people the circle named when this node froze; zero on every other phase.
     *
     * Carried beside the hashes because it cannot be recovered afterwards: by the time anybody
     * asks, the circle table belongs to the restored database and answers about a different set
     * of people. It is what tells an empty photograph of a named circle apart from a freeze where
     * nobody was named at all - the one distinction the operator's log line and the inspector
     * both turn on.
     */
    public int $circleNamedCount {
        get => $this->rowValues()[self::circleNamedCount] ?? self::FIELD_DEFAULTS[self::circleNamedCount];
        set {
            $this->setRowValue(self::circleNamedCount, $value);
        }
    }

    /** Whether this node has installed a photograph for the current full cluster freeze, even an empty one. */
    public bool $circlePhotographed {
        get => $this->rowValues()[self::circlePhotographed] ?? self::FIELD_DEFAULTS[self::circlePhotographed];
        set {
            $this->setRowValue(self::circlePhotographed, $value);
        }
    }

    /**
     * Whether the request that opened this freeze came from a browser session.
     *
     * This survives restart when a manual window drops its initiating session hash, so the
     * Maintenance section can still say whether the window was opened there or from the CLI.
     */
    public bool $enteredFromBrowser {
        get => $this->rowValues()[self::enteredFromBrowser] ?? self::FIELD_DEFAULTS[self::enteredFromBrowser];
        set {
            $this->setRowValue(self::enteredFromBrowser, $value);
        }
    }

    /**
     * Node these diagnostics describe, or null until this node's master publishes them.
     *
     * Live only. A restart does not treat a value left in the freeze file as current.
     */
    public ?string $diagnosticsNodeId {
        get => ($this->rowValues()[self::diagnosticsNodeId] ?? null)?->toNative();
        set {
            $this->setRowValue(self::diagnosticsNodeId, $value === null ? null : RtRowValues::fromNative($value));
        }
    }

    /**
     * Agents this node is holding stopped, or null until this node's master publishes the count.
     *
     * Null is unpublished, not zero.
     */
    public ?int $stoppedAgentCount {
        get => $this->rowValues()[self::stoppedAgentCount] ?? self::FIELD_DEFAULTS[self::stoppedAgentCount];
        set {
            $this->setRowValue(self::stoppedAgentCount, $value);
        }
    }

    /**
     * Agent types the full-stop policy leaves running, besides the initiator already named above.
     *
     * Null means this node's master has not published the list. An empty list is the published
     * fact that the policy names no exception.
     *
     * @var ?list<string>
     */
    public ?array $preservedAgentTypes {
        get => ($this->rowValues()[self::preservedAgentTypes] ?? null)?->toNative();
        set {
            $this->setRowValue(self::preservedAgentTypes, $value === null ? null : RtRowValues::fromNative($value));
        }
    }

    /**
     * Whether agent start is actually closed on this node, or null until the master publishes it.
     *
     * Null is unpublished, not an open gate.
     */
    public ?bool $agentStartGateClosed {
        get => $this->rowValues()[self::agentStartGateClosed] ?? self::FIELD_DEFAULTS[self::agentStartGateClosed];
        set {
            $this->setRowValue(self::agentStartGateClosed, $value);
        }
    }

    /**
     * Node reports published by the local master, or null while unavailable or unpublished.
     * This diagnostic projection is never restored from the freeze file.
     *
     * @var ?list<array{
     *     nodeId: string,
     *     phase: 'inactive'|'activating'|'active'|'verifying'|'deactivating'|null,
     *     quiesced: ?bool,
     *     isLeader: bool,
     *     isInitiator: bool,
     *     reportState: 'current'|'missing'|'silent'
     * }>
     */
    public ?array $maintenanceNodes {
        get => ($this->rowValues()[self::maintenanceNodes] ?? null)?->toNative();
        set {
            $this->setRowValue(self::maintenanceNodes, $value === null ? null : RtRowValues::fromNative($value));
        }
    }

    /** Current watchdog cause, or null while clear or unpublished. */
    public ?string $watchdogVerdict {
        get => ($this->rowValues()[self::watchdogVerdict] ?? null)?->toNative();
        set {
            $this->setRowValue(self::watchdogVerdict, $value === null ? null : RtRowValues::fromNative($value));
        }
    }

    /** @var list<string> Pending nodes for the current overdue quiesce round, empty otherwise */
    public array $watchdogPendingNodeIds {
        get => isset($this->rowValues()[self::watchdogPendingNodeIds])
            ? $this->rowValues()[self::watchdogPendingNodeIds]->toNative()
            : self::FIELD_DEFAULTS[self::watchdogPendingNodeIds];
        set {
            $this->setRowValue(self::watchdogPendingNodeIds, RtRowValues::fromNative($value));
        }
    }

    /** Effective quiesce threshold in seconds, or null until published. */
    public ?int $watchdogQuiesceTimeoutSeconds {
        get => $this->rowValues()[self::watchdogQuiesceTimeoutSeconds] ?? self::FIELD_DEFAULTS[self::watchdogQuiesceTimeoutSeconds];
        set {
            $this->setRowValue(self::watchdogQuiesceTimeoutSeconds, $value);
        }
    }

    /** Effective silence threshold in seconds, or null until published. */
    public ?int $watchdogSilenceTimeoutSeconds {
        get => $this->rowValues()[self::watchdogSilenceTimeoutSeconds] ?? self::FIELD_DEFAULTS[self::watchdogSilenceTimeoutSeconds];
        set {
            $this->setRowValue(self::watchdogSilenceTimeoutSeconds, $value);
        }
    }

    /** Effective reminder interval in seconds, or null until published. */
    public ?int $watchdogAlertIntervalSeconds {
        get => $this->rowValues()[self::watchdogAlertIntervalSeconds] ?? self::FIELD_DEFAULTS[self::watchdogAlertIntervalSeconds];
        set {
            $this->setRowValue(self::watchdogAlertIntervalSeconds, $value);
        }
    }

    /** @var ?list<string> Effective mail recipients; null until published, empty when configured so */
    public ?array $watchdogAlertEmails {
        get => ($this->rowValues()[self::watchdogAlertEmails] ?? null)?->toNative();
        set {
            $this->setRowValue(self::watchdogAlertEmails, $value === null ? null : RtRowValues::fromNative($value));
        }
    }

    /** Last worker-reported manual restart policy, or null before a report. */
    public ?bool $watchdogManualRestartIsNormal {
        get => $this->rowValues()[self::watchdogManualRestartIsNormal] ?? self::FIELD_DEFAULTS[self::watchdogManualRestartIsNormal];
        set {
            $this->setRowValue(self::watchdogManualRestartIsNormal, $value);
        }
    }

    /**
     * Creates the inactive singleton runtime row.
     *
     * @return static Inactive protected mode runtime state
     */
    public static function create(): static
    {
        $instance = new static();
        $instance->markRtSyncBaseline();

        return $instance;
    }

    /**
     * @param array<string, mixed> $row Serialized runtime row
     * @return static Runtime singleton restored from a sync row
     * @throws InvalidFormatException When the row lost a field the freeze is judged by
     */
    public static function fromRow(array $row): static
    {
        $instance = new static();
        $instance->phase = self::requireString($row, self::phase);
        $instance->entryMode = self::validateEntryMode(
            array_key_exists(self::entryMode, $row)
                ? self::optionalString($row, self::entryMode)
                : ($instance->phase === self::PHASE_INACTIVE ? null : self::ENTRY_MODE_FREEZE),
        );
        $instance->operation = self::optionalString($row, self::operation);
        $instance->freezeId = self::optionalString($row, self::freezeId);
        $instance->progressEpoch = self::optionalString($row, self::progressEpoch);
        $instance->freezeAttemptId = self::optionalString($row, self::freezeAttemptId);
        $instance->initiatorAcceptKey = self::optionalString($row, self::initiatorAcceptKey);
        $instance->initiatorSessionTokenHash = self::optionalString($row, self::initiatorSessionTokenHash);
        $instance->initiatorAgentType = self::optionalString($row, self::initiatorAgentType);
        $instance->initiatorAgentIndex = self::optionalInt($row, self::initiatorAgentIndex);
        $instance->initiatorNodeId = self::optionalString($row, self::initiatorNodeId);
        $instance->startedAt = self::optionalInt($row, self::startedAt);
        $instance->activatedAt = self::optionalInt($row, self::activatedAt);
        $instance->progressAt = self::optionalInt($row, self::progressAt);
        $instance->passHashes = self::requireStringList($row, self::passHashes);
        $instance->admittedSessionTokenHashes = self::requireStringList($row, self::admittedSessionTokenHashes);
        $instance->circleSessionTokenHashes = self::requireStringList($row, self::circleSessionTokenHashes);
        $instance->circleNamedCount = self::requireInt($row, self::circleNamedCount);
        $instance->circlePhotographed = self::optionalBool($row, self::circlePhotographed) ?? self::FIELD_DEFAULTS[self::circlePhotographed];
        $instance->enteredFromBrowser = self::requireBool($row, self::enteredFromBrowser);
        $instance->diagnosticsNodeId = self::optionalString($row, self::diagnosticsNodeId);
        $instance->stoppedAgentCount = self::optionalInt($row, self::stoppedAgentCount);
        $instance->preservedAgentTypes = self::optionalStringList($row, self::preservedAgentTypes);
        $instance->agentStartGateClosed = self::optionalBool($row, self::agentStartGateClosed);
        $instance->maintenanceNodes = self::readMaintenanceNodes($row);
        $instance->watchdogVerdict = self::validateWatchdogVerdict(self::optionalString($row, self::watchdogVerdict));
        $instance->watchdogPendingNodeIds = array_key_exists(self::watchdogPendingNodeIds, $row)
            ? self::requireStringList($row, self::watchdogPendingNodeIds)
            : [];
        $instance->watchdogQuiesceTimeoutSeconds = self::optionalInt($row, self::watchdogQuiesceTimeoutSeconds);
        $instance->watchdogSilenceTimeoutSeconds = self::optionalInt($row, self::watchdogSilenceTimeoutSeconds);
        $instance->watchdogAlertIntervalSeconds = self::optionalInt($row, self::watchdogAlertIntervalSeconds);
        $instance->watchdogAlertEmails = self::optionalStringList($row, self::watchdogAlertEmails);
        $instance->watchdogManualRestartIsNormal = self::optionalBool($row, self::watchdogManualRestartIsNormal);
        $instance->markRtSyncBaseline();

        return $instance;
    }

    /**
     * Applies an inbound RT sync diff to this singleton.
     *
     * The freeze row is delivered as diffs of this item, so without it every worker but
     * the local writer's would keep showing the mode inactive and let connections through.
     *
     * @param array<string, mixed> $diff Changed fields and values from another worker
     * @throws InvalidFormatException When the diff carries a field as the wrong type
     */
    public function applyDiff(array $diff): void
    {
        // Validate the whole presentation before changing any of its fields.
        $updatesMaintenanceNodes = array_key_exists(self::maintenanceNodes, $diff);
        $maintenanceNodes = $updatesMaintenanceNodes ? self::readMaintenanceNodes($diff) : null;
        $updatesWatchdogVerdict = array_key_exists(self::watchdogVerdict, $diff);
        $watchdogVerdict = $updatesWatchdogVerdict
            ? self::validateWatchdogVerdict(self::patchOptionalString($diff, self::watchdogVerdict, null)) : null;
        $updatesWatchdogPending = array_key_exists(self::watchdogPendingNodeIds, $diff);
        $watchdogPendingNodeIds = $updatesWatchdogPending ? self::patchStringList($diff, self::watchdogPendingNodeIds, []) : [];
        $watchdogQuiesceTimeoutSeconds = self::patchOptionalInt(
            $diff, self::watchdogQuiesceTimeoutSeconds, $this->watchdogQuiesceTimeoutSeconds,
        );
        $watchdogSilenceTimeoutSeconds = self::patchOptionalInt(
            $diff, self::watchdogSilenceTimeoutSeconds, $this->watchdogSilenceTimeoutSeconds,
        );
        $watchdogAlertIntervalSeconds = self::patchOptionalInt(
            $diff, self::watchdogAlertIntervalSeconds, $this->watchdogAlertIntervalSeconds,
        );
        $updatesWatchdogEmails = array_key_exists(self::watchdogAlertEmails, $diff);
        $watchdogAlertEmails = $updatesWatchdogEmails ? self::patchOptionalStringList($diff, self::watchdogAlertEmails, null) : null;
        $watchdogManualRestartIsNormal = self::patchOptionalBool(
            $diff, self::watchdogManualRestartIsNormal, $this->watchdogManualRestartIsNormal,
        );
        $progressEpoch = self::patchOptionalString($diff, self::progressEpoch, $this->progressEpoch);

        $this->phase = self::patchString($diff, self::phase, $this->phase);
        $this->entryMode = self::validateEntryMode(self::patchOptionalString($diff, self::entryMode, $this->entryMode));
        $this->operation = self::patchOptionalString($diff, self::operation, $this->operation);
        if (array_key_exists(self::freezeId, $diff)) {
            $this->freezeId = self::patchOptionalString($diff, self::freezeId, null);
        }
        $this->progressEpoch = $progressEpoch;
        if (array_key_exists(self::freezeAttemptId, $diff)) {
            $this->freezeAttemptId = self::patchOptionalString($diff, self::freezeAttemptId, null);
        }
        $this->initiatorAcceptKey = self::patchOptionalString($diff, self::initiatorAcceptKey, $this->initiatorAcceptKey);
        $this->initiatorSessionTokenHash = self::patchOptionalString($diff, self::initiatorSessionTokenHash, $this->initiatorSessionTokenHash);
        $this->initiatorAgentType = self::patchOptionalString($diff, self::initiatorAgentType, $this->initiatorAgentType);
        $this->initiatorAgentIndex = self::patchOptionalInt($diff, self::initiatorAgentIndex, $this->initiatorAgentIndex);
        $this->initiatorNodeId = self::patchOptionalString($diff, self::initiatorNodeId, $this->initiatorNodeId);
        $this->startedAt = self::patchOptionalInt($diff, self::startedAt, $this->startedAt);
        $this->activatedAt = self::patchOptionalInt($diff, self::activatedAt, $this->activatedAt);
        $this->progressAt = self::patchOptionalInt($diff, self::progressAt, $this->progressAt);
        $this->passHashes = self::patchStringList($diff, self::passHashes, $this->passHashes);
        $this->admittedSessionTokenHashes = self::patchStringList($diff, self::admittedSessionTokenHashes, $this->admittedSessionTokenHashes);
        $this->circleSessionTokenHashes = self::patchStringList($diff, self::circleSessionTokenHashes, $this->circleSessionTokenHashes);
        $this->circleNamedCount = self::patchInt($diff, self::circleNamedCount, $this->circleNamedCount);
        $this->circlePhotographed = self::patchBool($diff, self::circlePhotographed, $this->circlePhotographed);
        $this->enteredFromBrowser = self::patchBool($diff, self::enteredFromBrowser, $this->enteredFromBrowser);
        $this->diagnosticsNodeId = self::patchOptionalString($diff, self::diagnosticsNodeId, $this->diagnosticsNodeId);
        $this->stoppedAgentCount = self::patchOptionalInt($diff, self::stoppedAgentCount, $this->stoppedAgentCount);
        if (array_key_exists(self::preservedAgentTypes, $diff)) {
            $this->preservedAgentTypes = self::patchOptionalStringList($diff, self::preservedAgentTypes, null);
        }
        $this->agentStartGateClosed = self::patchOptionalBool($diff, self::agentStartGateClosed, $this->agentStartGateClosed);
        if ($updatesMaintenanceNodes) {
            $this->maintenanceNodes = $maintenanceNodes;
        }
        if ($updatesWatchdogVerdict) {
            $this->watchdogVerdict = $watchdogVerdict;
        }
        if ($updatesWatchdogPending) {
            $this->watchdogPendingNodeIds = $watchdogPendingNodeIds;
        }
        $this->watchdogQuiesceTimeoutSeconds = $watchdogQuiesceTimeoutSeconds;
        $this->watchdogSilenceTimeoutSeconds = $watchdogSilenceTimeoutSeconds;
        $this->watchdogAlertIntervalSeconds = $watchdogAlertIntervalSeconds;
        if ($updatesWatchdogEmails) {
            $this->watchdogAlertEmails = $watchdogAlertEmails;
        }
        $this->watchdogManualRestartIsNormal = $watchdogManualRestartIsNormal;
    }

    /**
     * @internal Identifies the immutable field without reading its rows or retaining its storage.
     * @return ?WeakReference<object> Installed projection root identity, or null when unpublished
     */
    public function maintenanceNodesVersion(): ?WeakReference
    {
        return ($this->rowValues()[self::maintenanceNodes] ?? null)?->rootIdentity();
    }

    /**
     * @internal Identifies the watchdog fields without materializing either ordered list.
     * @return array{?WeakReference, ?WeakReference, ?int, ?int, ?int, ?WeakReference, ?bool} Current publication basis
     */
    public function watchdogPublicationBasis(): array
    {
        $fields = $this->rowValues();
        return [
            ($fields[self::watchdogVerdict] ?? null)?->rootIdentity(),
            ($fields[self::watchdogPendingNodeIds] ?? null)?->rootIdentity(),
            $this->watchdogQuiesceTimeoutSeconds,
            $this->watchdogSilenceTimeoutSeconds,
            $this->watchdogAlertIntervalSeconds,
            ($fields[self::watchdogAlertEmails] ?? null)?->rootIdentity(),
            $this->watchdogManualRestartIsNormal,
        ];
    }

    /**
     * @return string Runtime collection key for the protected mode runtime singleton
     */
    public static function getRtCollectionKey(): string
    {
        return self::RT_ITEM;
    }

    /**
     * @return string Stable singleton row id
     */
    public function getId(): string
    {
        return self::ID;
    }

    /**
     * Whether this phase silences the writers the roster walk leaves running.
     *
     * The freeze stops every agent of the node but the initiator and the mail pool, and a writer
     * that is no agent at all - the analytics collector - is never stopped by it. Those writers ask
     * this question and write nothing to the database while it answers yes: the mail pool's
     * durable half and the analytics collector.
     *
     * The answer is yes under {@see self::PHASE_ACTIVATING} and {@see self::PHASE_ACTIVE}.
     * `active` is where the initiator runs its operation on the leader or on a single node; a
     * follower quiesces to `activating` and advances to `active` only on its leader's word that
     * every node has stopped (HIL-1128) - the fact {@see locksOut()} states too - so on a follower
     * `activating` is a phase in which the database may change under it. {@see self::PHASE_VERIFYING},
     * {@see self::PHASE_DEACTIVATING} and {@see self::PHASE_INACTIVE} do not silence anyone.
     *
     * @return bool Whether the unstopped writers must write nothing right now
     */
    public function silencesUnstoppedWriters(): bool
    {
        return $this->phase === self::PHASE_ACTIVATING || $this->phase === self::PHASE_ACTIVE;
    }

    /**
     * The operation name alone also names a full freeze started by a project agent. Only the
     * operation and entry mode together identify the manual maintenance window; its phase does not.
     *
     * @return bool Whether this row is a manual maintenance verification window
     */
    public function isManualMaintenanceWindow(): bool
    {
        return $this->entryMode === self::ENTRY_MODE_VERIFICATION_WINDOW
            && $this->operationValue()?->shortText(strlen(self::OPERATION_MANUAL_MAINTENANCE)) === self::OPERATION_MANUAL_MAINTENANCE;
    }

    /**
     * Whether a connection holding this accept key is locked out of everything but
     * authentication while the freeze is up.
     *
     * The lockdown is total while the node is frozen: under {@see self::PHASE_ACTIVATING} and
     * {@see self::PHASE_ACTIVE} no browser is let through, the initiator's own included. There is
     * nowhere to let it - the executor stops every agent but the one driving the operation, so no
     * page subscription is answered - and the operator watches the operation from the restore
     * panel on the maintenance surface instead, which is the one screen that keeps being fed while
     * the freeze holds. It engages the moment this node leaves {@see self::PHASE_INACTIVE} —
     * not only at {@see self::PHASE_ACTIVE} — because a follower node quiesces to
     * `activating` and advances to `active` only once its leader says every node has quiesced
     * (HIL-1128), so a lockdown gated on `active` would leave followers open for the whole round
     * and for good wherever that word is lost.
     *
     * {@see self::PHASE_VERIFYING} is the one phase that lets anyone through, and it opens three
     * doors at once: the initiator by its own identity ({@see admitsInitiator()}), a holder of a
     * pass ({@see admits()}), and a member of the verifier circle ({@see admitsCircle()}). All
     * three are worth opening only there, for one reason - by then the executor has the agents
     * back up and there is a live system behind the door.
     *
     * The third door differs from the other two in what opens it: nothing is presented at it. A
     * circle member is let in by a photograph taken before the database was replaced, so the tab
     * that was already open simply keeps working - which is the whole point of naming people in
     * advance instead of reading a code to them over the phone.
     *
     * The initiator is recognized by either half of its identity: the accept key of the socket
     * that asked, and the session token hash of the browser behind it ({@see belongsToInitiator()}).
     * The second is what a reload and a second tab arrive with - they carry the same cookie and a
     * brand new accept key - and without it the person who asked would come back from an F5 as a
     * stranger once the window opened (HIL-655). The accept key stays on the node of its socket;
     * the operator session hash and code admissions stand on every master's row (HIL-1305).
     *
     * @param ?string $acceptKey Connection accept key to test, or null when none is known
     * @param ?string $sessionTokenHash Hash of the connection's session token, or null when it carries no session
     * @return bool Whether the connection is locked out right now
     */
    public function locksOut(?string $acceptKey, ?string $sessionTokenHash): bool
    {
        return $this->phase !== self::PHASE_INACTIVE
            && !$this->admitsInitiator($acceptKey, $sessionTokenHash)
            && !$this->admits($sessionTokenHash)
            && !$this->admitsCircle($sessionTokenHash);
    }

    /**
     * Whether this connection belongs to the browser session that asked for the operation.
     *
     * Both nulls are refusals rather than matches: a freeze entered without a session (a CLI or a
     * scheduled restore) leaves the row's hash null, and a connection carrying no session hashes to
     * null too - letting those two meet would open the whole node to every cookieless visitor.
     *
     * The comparison is {@see hash_equals()} because the left side is derived from a secret; the
     * right side is derived on this node from a cookie the client presented, which is exactly the
     * shape a timing comparison is worth removing from.
     *
     * @param ?string $sessionTokenHash Hash of the connection's session token, or null when it carries no session
     * @return bool Whether the session behind this connection is the initiator's
     */
    public function belongsToInitiator(?string $sessionTokenHash): bool
    {
        return $sessionTokenHash !== null
            && $this->initiatorSessionTokenHash !== null
            && hash_equals($this->initiatorSessionTokenHash, $sessionTokenHash);
    }

    /**
     * Hashes a session token into the form this row stores and compares it in.
     *
     * The one door to the algorithm, so the three places that need it - the agent recording the
     * initiator, the master gating a handshake and the row comparing them - cannot drift apart by
     * spelling it separately.
     *
     * @param string $sessionToken Session cookie token of a browser
     * @return string Hash of that token in the row's storage form
     */
    public static function hashSessionToken(string $sessionToken): string
    {
        return hash(self::SESSION_TOKEN_HASH_ALGO, $sessionToken);
    }

    /**
     * Whether this browser session presented a valid pass and was let in for the verification.
     *
     * Only {@see self::PHASE_VERIFYING} consults the admitted list at all. The frozen phases
     * do carry an empty list — the actions clear it on the way in and on the way out — but an
     * emptiness that is enforced by the phase beats one that is merely assumed of the row.
     *
     * The pass is held by the browser rather than by the socket that spelled the code: a second
     * tab arrives with the same cookie and a brand new accept key, and the verifier who opens one
     * would otherwise stand behind the placeholder holding a code the node already accepted.
     *
     * The comparison is {@see hash_equals()} in a loop rather than {@see in_array()} for the
     * reason {@see belongsToInitiator()} compares that way: both sides are derived from a secret.
     *
     * @param ?string $sessionTokenHash Hash of the connection's session token, or null when it carries no session
     * @return bool Whether the session behind this connection holds a pass admitted right now
     */
    public function admits(?string $sessionTokenHash): bool
    {
        if ($this->phase !== self::PHASE_VERIFYING || $sessionTokenHash === null) {
            return false;
        }

        foreach ($this->admittedSessionTokenHashes as $admittedSessionTokenHash) {
            if (hash_equals($admittedSessionTokenHash, $sessionTokenHash)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether this browser session was photographed into the verifier circle at the freeze.
     *
     * The twin of {@see admits()}, and it is deliberately a twin rather than a second list read
     * by the same method: the two answer the same question from different evidence, and keeping
     * them apart is what lets the freeze say how many got in by a code and how many by being
     * named. Only {@see self::PHASE_VERIFYING} consults the list, for the reason spelled there -
     * an emptiness enforced by the phase beats one merely assumed of the row.
     *
     * The circle is held by the browser rather than by the socket for the reason a pass is: a
     * reload arrives with the same cookie and a brand new accept key, and a member who reloaded
     * would otherwise be thrown back behind the placeholder mid-verification.
     *
     * The comparison is {@see hash_equals()} in a loop rather than {@see in_array()} for the
     * reason {@see admits()} compares that way: both sides are derived from a secret.
     *
     * @param ?string $sessionTokenHash Hash of the connection's session token, or null when it carries no session
     * @return bool Whether the session behind this connection is a circle member let in right now
     */
    public function admitsCircle(?string $sessionTokenHash): bool
    {
        if ($this->phase !== self::PHASE_VERIFYING || $sessionTokenHash === null) {
            return false;
        }

        foreach ($this->circleSessionTokenHashes as $circleSessionTokenHash) {
            if (hash_equals($circleSessionTokenHash, $sessionTokenHash)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed> Row suitable for runtime sync
     */
    public function toArray(): array
    {
        return $this->exportRow(true);
    }

    /** @return array<string, mixed> Fields of the current freeze file, read without expanding live diagnostics */
    public function toFreezeFileRow(): array
    {
        return $this->exportRow(false);
    }

    /**
     * @internal Reads exactly the retained fields, in the v2 descriptor's order.
     * @return array<string, RtRowValues|array|int|bool|null|string> Fixed scalars and immutable segmented fields
     */
    public function freezeFileValues(): array
    {
        $fields = $this->rowValues();
        $row = [];
        foreach (self::FIELD_DEFAULTS as $field => $default) {
            if ($field === self::diagnosticsNodeId) {
                break;
            }
            if ($field !== self::progressEpoch && $field !== self::circlePhotographed) {
                $row[$field] = $fields[$field] ?? $default;
            }
        }

        return $row;
    }

    /**
     * @param bool $includeLive Whether to read process-local and diagnostic fields for RT
     * @return array<string, mixed> Existing ordered row fields for the selected destination
     */
    private function exportRow(bool $includeLive): array
    {
        $row = [
            self::phase => $this->phase,
            self::entryMode => $this->entryMode,
            self::operation => $this->operation,
            self::freezeId => $this->freezeId,
            ...($includeLive ? [self::progressEpoch => $this->progressEpoch] : []),
            self::freezeAttemptId => $this->freezeAttemptId,
            self::initiatorAcceptKey => $this->initiatorAcceptKey,
            self::initiatorSessionTokenHash => $this->initiatorSessionTokenHash,
            self::initiatorAgentType => $this->initiatorAgentType,
            self::initiatorAgentIndex => $this->initiatorAgentIndex,
            self::initiatorNodeId => $this->initiatorNodeId,
            self::startedAt => $this->startedAt,
            self::activatedAt => $this->activatedAt,
            self::progressAt => $this->progressAt,
            self::passHashes => $this->passHashes,
            self::admittedSessionTokenHashes => $this->admittedSessionTokenHashes,
            self::circleSessionTokenHashes => $this->circleSessionTokenHashes,
            self::circleNamedCount => $this->circleNamedCount,
            ...($includeLive ? [self::circlePhotographed => $this->circlePhotographed] : []),
            self::enteredFromBrowser => $this->enteredFromBrowser,
        ];
        if (!$includeLive) {
            return $row;
        }

        return $row + [
            self::diagnosticsNodeId => $this->diagnosticsNodeId,
            self::stoppedAgentCount => $this->stoppedAgentCount,
            self::preservedAgentTypes => $this->preservedAgentTypes,
            self::agentStartGateClosed => $this->agentStartGateClosed,
            self::maintenanceNodes => $this->maintenanceNodes,
            self::watchdogVerdict => $this->watchdogVerdict,
            self::watchdogPendingNodeIds => $this->watchdogPendingNodeIds,
            self::watchdogQuiesceTimeoutSeconds => $this->watchdogQuiesceTimeoutSeconds,
            self::watchdogSilenceTimeoutSeconds => $this->watchdogSilenceTimeoutSeconds,
            self::watchdogAlertIntervalSeconds => $this->watchdogAlertIntervalSeconds,
            self::watchdogAlertEmails => $this->watchdogAlertEmails,
            self::watchdogManualRestartIsNormal => $this->watchdogManualRestartIsNormal,
        ];
    }

    /** @return ?string Initiator hash usable in a local browser lookup */
    public function browserInitiatorHash(): ?string
    {
        return ($this->rowValues()[self::initiatorSessionTokenHash] ?? null)?->shortText(self::BROWSER_SESSION_HASH_LENGTH);
    }

    /** @return ?RtRowValues Immutable initiator session hash from the installed row */
    public function initiatorSessionHashValue(): ?RtRowValues
    {
        return $this->rowValues()[self::initiatorSessionTokenHash] ?? null;
    }

    /** @return ?RtRowValues Immutable operation text from the installed row */
    public function operationValue(): ?RtRowValues
    {
        return $this->rowValues()[self::operation] ?? null;
    }

    /**
     * @internal Reads the two textual parts of the watchdog's initiator label.
     * @return array{?RtRowValues, ?RtRowValues} Immutable agent type and node id
     */
    public function watchdogInitiatorValues(): array
    {
        $fields = $this->rowValues();

        return [$fields[self::initiatorAgentType] ?? null, $fields[self::initiatorNodeId] ?? null];
    }

    /** @return ?RtRowValues Immutable generation identity, absent while the row is inactive */
    public function generationValue(): ?RtRowValues
    {
        return $this->rowValues()[self::freezeId] ?? null;
    }

    /**
     * @internal The freeze coordinator advances a reader over the immutable list.
     * @param bool $passes Whether to read codes or admitted sessions
     * @return ?RtRowValues Current list lease, absent for the empty default
     */
    public function windowHashValues(bool $passes): ?RtRowValues
    {
        return $this->rowValues()[$passes ? self::passHashes : self::admittedSessionTokenHashes] ?? null;
    }

    /** @return ?RtRowValues Immutable photograph list, absent while the row holds the empty default */
    public function circleHashValues(): ?RtRowValues
    {
        return $this->rowValues()[self::circleSessionTokenHashes] ?? null;
    }

    /**
     * @internal The protected-mode action uses this on its unpublished draft.
     * @param bool $passes Whether this is the code list or the session admission list
     * @param RtRowValues $hashes Immutable list extended by the accepted hash
     */
    public function patchPreparedWindowHashes(bool $passes, RtRowValues $hashes): void
    {
        $this->setRowValue($passes ? self::passHashes : self::admittedSessionTokenHashes, $hashes);
    }

    /**
     * @internal The diagnostic writer uses this on its unpublished draft.
     * @param RtRowValues $nodes Prepared rows of the existing maintenance projection
     */
    public function patchPreparedMaintenanceNodes(RtRowValues $nodes): void
    {
        $this->setRowValue(self::maintenanceNodes, $nodes);
    }

    /**
     * @internal The diagnostic writer uses this on its unpublished draft.
     * @param ProtectedModeWatchdogSnapshot $snapshot Judgment and effective configuration
     * @param RtRowValues $pending Prepared list of ids from the same observation
     * @param RtRowValues $recipients Prepared list of configured alert recipients
     */
    public function patchPreparedWatchdog(ProtectedModeWatchdogSnapshot $snapshot, RtRowValues $pending, RtRowValues $recipients): void
    {
        $this->watchdogVerdict = $snapshot->watchdogVerdict;
        $this->setRowValue(self::watchdogPendingNodeIds, $pending);
        $this->watchdogQuiesceTimeoutSeconds = $snapshot->watchdogQuiesceTimeoutSeconds;
        $this->watchdogSilenceTimeoutSeconds = $snapshot->watchdogSilenceTimeoutSeconds;
        $this->watchdogAlertIntervalSeconds = $snapshot->watchdogAlertIntervalSeconds;
        $this->setRowValue(self::watchdogAlertEmails, $recipients);
        $this->watchdogManualRestartIsNormal = $snapshot->watchdogManualRestartIsNormal;
    }

    /**
     * @internal The protected-mode action uses this on its unpublished draft.
     * @param int $namedCount Number of named verifiers already checked by the photograph reader
     * @param RtRowValues $hashes Immutable list prepared from the same validated photograph
     */
    public function patchPreparedCircle(int $namedCount, RtRowValues $hashes): void
    {
        $this->setRowValue(self::circleSessionTokenHashes, $hashes);
        $this->setRowValue(self::circleNamedCount, $namedCount);
        $this->setRowValue(self::circlePhotographed, $this->freezeId !== null && $this->entryMode === self::ENTRY_MODE_FREEZE);
    }

    /** @return RtRowCodec Segmented codec preserving this row's nested-value contract */
    public function rowCodec(): RtRowCodec
    {
        return new ProtectedModeRuntimeRowCodec();
    }

    /**
     * Prepares an unpublished row; the committed-root layer supplies its baseline later.
     *
     * @param RtRowReader $in Segmented full row
     * @return Generator<int, RtWork, int, static> Fully validated candidate
     * @throws InvalidFormatException When a field violates the existing row contract
     * @throws LogicException When segmented preparation violates writer lifetime
     */
    public static function fromValues(RtRowReader $in): Generator
    {
        $prepared = yield from self::prepareValues($in, null);
        yield new RtWork();
        $instance = new static();
        $instance->replaceRowValues($prepared);

        return $instance;
    }

    /**
     * Every accepted field is validated before the fixed descriptor is replaced.
     *
     * @param RtRowReader $diff Segmented changed fields
     * @return Generator<int, RtWork, int, void> Atomic candidate patch
     * @throws InvalidFormatException When a changed field violates the existing contract
     * @throws LogicException When segmented preparation violates writer lifetime
     */
    public function patchValues(RtRowReader $diff): Generator
    {
        $prepared = yield from self::prepareValues($diff, $this->rowValues());
        yield new RtWork();
        $this->replaceRowValues($prepared);
    }

    /**
     * @param RtRowWriter $out Unpublished output in any Runtime arena
     * @return Generator<int, RtWork, int, void> Bounded nested-value export
     * @throws InvalidFormatException When a stored segmented value is malformed
     * @throws LogicException When the output has already closed
     */
    public function exportValues(RtRowWriter $out): Generator
    {
        return $this->frozenValues()->export($out);
    }

    /** @return array<string, mixed> Fixed property defaults in codec export order */
    protected function rowFieldDefaults(): array
    {
        return self::FIELD_DEFAULTS;
    }

    /**
     * Reads the diagnostic serialization boundary without inventing unknown facts.
     *
     * @param array<string, mixed> $row Runtime row or diff carrying the projection
     * @return ?list<array<string, string|bool|null>> Validated node reports, or null while unpublished
     * @throws InvalidFormatException When the projection is not a list of valid node reports
     */
    private static function readMaintenanceNodes(array $row): ?array
    {
        if (!isset($row[self::maintenanceNodes])) {
            return null;
        }

        $nodes = self::requireArray($row, self::maintenanceNodes);
        if (!array_is_list($nodes)) {
            throw new InvalidFormatException('Maintenance nodes must be a list');
        }

        $reports = [];
        foreach ($nodes as $node) {
            if (!is_array($node) || !array_key_exists('phase', $node) || !array_key_exists('quiesced', $node)
                || !array_key_exists('nodeName', $node)) {
                throw new InvalidFormatException('Maintenance node report must carry its nullable phase, quiesced and nodeName fields');
            }
            $phase = self::optionalString($node, 'phase');
            if ($phase !== null && !in_array($phase, [
                self::PHASE_INACTIVE,
                self::PHASE_ACTIVATING,
                self::PHASE_ACTIVE,
                self::PHASE_VERIFYING,
                self::PHASE_DEACTIVATING,
            ], true)) {
                throw new InvalidFormatException('Maintenance node report carries an unknown phase');
            }
            $reportState = self::requireString($node, 'reportState');
            if (!in_array($reportState, ['current', 'missing', 'silent'], true)) {
                throw new InvalidFormatException('Maintenance node report carries an unknown report state');
            }
            $reports[] = [
                'nodeId' => self::requireString($node, 'nodeId'),
                'nodeName' => self::optionalString($node, 'nodeName'),
                'phase' => $phase,
                'quiesced' => self::optionalBool($node, 'quiesced'),
                'isLeader' => self::requireBool($node, 'isLeader'),
                'isInitiator' => self::requireBool($node, 'isInitiator'),
                'reportState' => $reportState,
            ];
        }

        return $reports;
    }

    /**
     * @param ?string $verdict Serialized current watchdog cause
     * @return ?string Known cause, or null while clear
     * @throws InvalidFormatException When the serialized verdict is unknown
     */
    private static function validateWatchdogVerdict(?string $verdict): ?string
    {
        if ($verdict !== null && ProtectedModeStuckVerdict::tryFrom($verdict) === null) {
            throw new InvalidFormatException('Runtime row carries an unknown watchdog verdict');
        }

        return $verdict;
    }

    /**
     * @param ?string $entryMode Serialized entry mode
     * @return ?string Valid entry mode
     * @throws InvalidFormatException When the serialized entry mode is unknown
     */
    private static function validateEntryMode(?string $entryMode): ?string
    {
        if ($entryMode !== null && !in_array($entryMode, [
            self::ENTRY_MODE_FREEZE,
            self::ENTRY_MODE_VERIFICATION_WINDOW,
        ], true)) {
            throw new InvalidFormatException("Unknown protected-mode entry mode '{$entryMode}'");
        }

        return $entryMode;
    }

    /**
     * Whether the browser that asked for the operation is let in right now.
     *
     * Carries the phase beside both halves of the identity on purpose, so that the one sentence
     * worth saying about the initiator has somewhere to be said: it is let in only inside
     * {@see self::PHASE_VERIFYING}, because that is the phase where being inside means anything.
     * Under the frozen phases there is no application to hold - the agents are down and the page
     * subscription goes unanswered - so admitting the initiator there would hand it the same dead
     * screen every other browser is being spared, and take away the restore panel that is being
     * fed to the maintenance surface in its place.
     *
     * The phase is what enforces this rather than an assumption about the row: the accept key and
     * the session hash are recorded on the way into the freeze and outlive it until the lift, the
     * way {@see admits()} is enforced by the phase rather than by the emptiness of its list.
     *
     * @param ?string $acceptKey Connection accept key to test, or null when none is known
     * @param ?string $sessionTokenHash Hash of the connection's session token, or null when it carries no session
     * @return bool Whether this connection is the initiator's and the phase lets it through
     */
    private function admitsInitiator(?string $acceptKey, ?string $sessionTokenHash): bool
    {
        return $this->phase === self::PHASE_VERIFYING
            && ($acceptKey === $this->initiatorAcceptKey || $this->belongsToInitiator($sessionTokenHash));
    }

    /**
     * @param RtRowReader $input Segmented full row or diff
     * @param ?array<string, RtRowValues|int|float|bool|null> $current Fixed descriptor, null for restore
     * @return Generator<int, RtWork, int, array<string, RtRowValues|int|float|bool|null>> Validated fixed descriptor
     * @throws InvalidFormatException When a field violates its existing contract
     * @throws LogicException When a writer lifetime is violated
     */
    private static function prepareValues(RtRowReader $input, ?array $current): Generator
    {
        $prepared = $current ?? [];
        foreach (self::FIELD_TYPES as $key => $type) {
            yield new RtWork();
            if ($current !== null && !isset(self::PATCH_FIELDS[$key])) {
                continue;
            }
            $value = yield from $input->field($key);
            if ($value === null) {
                if ($current !== null) {
                    continue;
                }
                if ($key === self::entryMode) {
                    $prepared[$key] = (yield from $prepared[self::phase]->reader()->equals(self::PHASE_INACTIVE))
                        ? null : yield from RtRowWriter::encode(self::ENTRY_MODE_FREEZE, $input->arena(), RtRowRole::Candidate);
                    continue;
                }
                if ($key === self::watchdogPendingNodeIds) {
                    $prepared[$key] = yield from RtRowWriter::encode([], $input->arena(), RtRowRole::Candidate);
                    continue;
                }
                if (str_starts_with($type, '?')) {
                    $prepared[$key] = null;
                    continue;
                }
                throw new InvalidFormatException('Runtime row is missing required key ' . $key);
            }
            $reader = $value->reader();
            if ($reader->kind() === RtRowKind::Scalar) {
                $scalar = yield from $reader->scalar();
                if ($scalar === null && str_starts_with($type, '?')) {
                    $prepared[$key] = null;
                    continue;
                }
                $scalarType = ltrim($type, '?');
                if (($scalarType === 'int' && is_int($scalar)) || ($scalarType === 'bool' && is_bool($scalar))) {
                    $prepared[$key] = $scalar;
                    continue;
                }
                if ($scalarType === 'float' && (is_int($scalar) || is_float($scalar))) {
                    $prepared[$key] = (float)$scalar;
                    continue;
                }
            }
            if (in_array($type, ['list', '?list', 'array'], true)) {
                $prepared[$key] = yield from self::prepareList($reader);
                continue;
            }
            if ($type === '?nodes') {
                $prepared[$key] = yield from self::prepareMaintenanceNodes($reader);
                continue;
            }
            if ($reader->kind() !== RtRowKind::Text || !in_array($type, ['text', '?text', 'moment', '?moment'], true)) {
                throw new InvalidFormatException('Runtime row carries the wrong type under key ' . $key);
            }
            $prepared[$key] = yield from RtRowWriter::copy($reader, $input->arena(), RtRowRole::Candidate);
        }

        foreach ([self::entryMode, self::watchdogVerdict] as $key) {
            yield new RtWork();
            if (isset($prepared[$key])) {
                $allowed = $key === self::entryMode
                    ? [self::ENTRY_MODE_FREEZE, self::ENTRY_MODE_VERIFICATION_WINDOW]
                    : array_map(static fn (ProtectedModeStuckVerdict $verdict): string => $verdict->value, ProtectedModeStuckVerdict::cases());
                yield from self::validateChoice($prepared[$key]->reader(), $allowed);
            }
        }

        return $prepared;
    }

    /**
     * Strict string lists retain their order and duplicates without a native list.
     *
     * @param RtRowReader $input Incoming array
     * @return Generator<int, RtWork, int, RtRowValues> Validated segmented list
     * @throws InvalidFormatException When a list key or element violates the existing contract
     * @throws LogicException When segmented preparation violates writer lifetime
     */
    private static function prepareList(RtRowReader $input): Generator
    {
        $cursor = $input->entries();
        $writer = new RtRowWriter($input->arena(), RtRowRole::Candidate);
        $position = 0;
        while (($entry = yield from $cursor->advance()) !== null) {
            if ($entry->key->reader()->kind() !== RtRowKind::Scalar
                || (yield from $entry->key->reader()->scalar()) !== $position
                || $entry->value->reader()->kind() !== RtRowKind::Text) {
                throw new InvalidFormatException('Runtime row carries no list of strings');
            }
            $value = yield from RtRowWriter::copy($entry->value->reader(), $input->arena());
            yield from $writer->write($position++, $value);
        }

        return yield from $writer->finish();
    }

    /**
     * @param RtRowReader $input Serialized non-null node reports
     * @return Generator<int, RtWork, int, RtRowValues> Canonical reports, with unknown record fields omitted
     * @throws InvalidFormatException When a list or report field is malformed
     * @throws LogicException When segmented preparation violates writer lifetime
     */
    private static function prepareMaintenanceNodes(RtRowReader $input): Generator
    {
        $cursor = $input->entries();
        $writer = new RtRowWriter($input->arena(), RtRowRole::Candidate);
        $position = 0;
        while (($entry = yield from $cursor->advance()) !== null) {
            if ($entry->key->reader()->kind() !== RtRowKind::Scalar
                || (yield from $entry->key->reader()->scalar()) !== $position) {
                throw new InvalidFormatException('Maintenance nodes must be a list');
            }
            $node = $entry->value->reader();
            $record = new RtRowWriter($input->arena());
            foreach (self::MAINTENANCE_NODE_TYPES as $key => $type) {
                yield new RtWork();
                $value = yield from $node->field($key);
                if ($value === null) {
                    throw new InvalidFormatException('Maintenance node report is missing ' . $key);
                }
                $reader = $value->reader();
                if ($reader->kind() === RtRowKind::Scalar) {
                    $scalar = yield from $reader->scalar();
                    if (($scalar === null && str_starts_with($type, '?'))
                        || (is_bool($scalar) && ltrim($type, '?') === 'bool')) {
                        yield from $record->write($key, yield from RtRowWriter::encode($scalar, $input->arena()));
                        continue;
                    }
                }
                if ($reader->kind() !== RtRowKind::Text || ltrim($type, '?') !== 'text') {
                    throw new InvalidFormatException('Maintenance node report carries the wrong type under key ' . $key);
                }
                if ($key === self::phase) {
                    yield from self::validateChoice($reader, [
                        self::PHASE_INACTIVE, self::PHASE_ACTIVATING, self::PHASE_ACTIVE,
                        self::PHASE_VERIFYING, self::PHASE_DEACTIVATING,
                    ]);
                } elseif ($key === 'reportState') {
                    yield from self::validateChoice($reader, ['current', 'missing', 'silent']);
                }
                yield from $record->write($key, yield from RtRowWriter::copy($reader, $input->arena()));
            }
            yield from $writer->write($position++, yield from $record->finish());
        }

        return yield from $writer->finish();
    }

    /**
     * @param RtRowReader $input Segmented text, possibly arbitrarily long and invalid
     * @param list<string> $allowed Fixed domain vocabulary
     * @return Generator<int, RtWork, int, void> Byte-budgeted exact membership check
     * @throws InvalidFormatException When the value is not a known choice
     */
    private static function validateChoice(RtRowReader $input, array $allowed): Generator
    {
        foreach ($allowed as $choice) {
            if (yield from $input->equals($choice)) {
                return;
            }
        }

        throw new InvalidFormatException('Runtime row carries an unknown protected-mode choice');
    }
}
