<?php

declare(strict_types=1);

namespace Hilos\Backup\Agent;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Auth\Session\DTO\RaiseSessionToastSignalData;
use Hilos\Auth\Session\DeferredSessionCarryoverQueue;
use Hilos\Auth\Session\SessionCarrier;
use Hilos\Auth\Session\SessionCarryover;
use Hilos\Auth\Session\SessionIdentityRef;
use Hilos\Auth\Session\SessionToastSeverity;
use Hilos\Backup\Agent\DTO\BackupCreateSignalData;
use Hilos\Backup\Agent\DTO\BackupDeleteDoneSignalData;
use Hilos\Backup\Agent\DTO\BackupDeleteSignalData;
use Hilos\Backup\Agent\DTO\BackupJournalSnapshotPreparedSignalData;
use Hilos\Backup\Agent\DTO\BackupRestoreProgressSignalData;
use Hilos\Backup\Agent\DTO\BackupRestoreSignalData;
use Hilos\Backup\Agent\DTO\BackupSetKeepSignalData;
use Hilos\Backup\Agent\DTO\BackupVisitCheckSignalData;
use Hilos\Backup\Agent\DTO\ChangeLogArchiverPrepareBackupSignalData;
use Hilos\Backup\Agent\DTO\DeferredNoticesSentSignalData;
use Hilos\Backup\Agent\DTO\DeferredSessionsCarriedSignalData;
use Hilos\Backup\BackupCeilingSpare;
use Hilos\Backup\BackupConstants;
use Hilos\Backup\BackupCreationFailure;
use Hilos\Backup\BackupCreator;
use Hilos\Backup\BackupDeletionMarker;
use Hilos\Backup\BackupDump;
use Hilos\Backup\BackupEstimator;
use Hilos\Backup\BackupHistoryScanner;
use Hilos\Backup\BackupJournalArchive;
use Hilos\Backup\BackupJournalArchiveMonthOmission;
use Hilos\Backup\BackupJournalArchivePlacer;
use Hilos\Backup\BackupPhase;
use Hilos\Backup\BackupProgress;
use Hilos\Backup\BackupProgressMarker;
use Hilos\Backup\BackupPruner;
use Hilos\Backup\BackupRetentionPolicy;
use Hilos\Backup\BackupRunStage;
use Hilos\Backup\BackupScanResult;
use Hilos\Backup\BackupSchedule;
use Hilos\Backup\BackupScope;
use Hilos\Backup\BackupShipOutcome;
use Hilos\Backup\BackupSidecarRetimer;
use Hilos\Backup\BackupSpaceDecision;
use Hilos\Backup\BackupSpaceGuard;
use Hilos\Backup\BackupSpacePolicy;
use Hilos\Backup\BackupStatus;
use Hilos\Backup\DeferredQueueHandover;
use Hilos\Backup\DeferredQueueHandoverSink;
use Hilos\Backup\Ship\BackupArchiveEncryptor;
use Hilos\Backup\Ship\BackupShipCommand;
use Hilos\Backup\Ship\BackupShipEncryption;
use Hilos\Backup\Ship\BackupShipEncryptionState;
use Hilos\Backup\Ship\BackupShipPlan;
use Hilos\Backup\Ship\BackupShipPlanner;
use Hilos\Backup\Ship\BackupShipStep;
use Hilos\Backup\Ship\BackupShipTarget;
use Hilos\Backup\Ship\BackupShipperFactory;
use Hilos\Backup\Ship\BackupShipperInterface;
use Hilos\Backup\Exception\BackupException;
use Hilos\Backup\Exception\BackupScheduleException;
use Hilos\Backup\RestoreEnvDecision;
use Hilos\Backup\RestoreNotifier;
use Hilos\Backup\RestorePhase;
use Hilos\Backup\RestoreReleaseGate;
use Hilos\Cluster\Exception\ClusterConfigurationException;
use Hilos\Constants\CliCommands;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\DirectoryWatchTrait;
use Hilos\Core\Action\ActionRefusal;
use Hilos\Core\Agent\Exception\AgentException;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Agent\ProtectedModeOperatorTrait;
use Hilos\Core\Agent\ProtectedModeTestDriverTrait;
use Hilos\Core\Analytics\DTO\AnalyticsVisitsRestoreCheckedSignalData;
use Hilos\Core\Analytics\VisitRestore;
use Hilos\Core\Analytics\VisitRestoreResult;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Exception\Process\CouldNotStartException;
use Hilos\Core\Exception\Process\FailedToClosePipeException;
use Hilos\Core\Exception\Process\FailedToGetStatusException;
use Hilos\Core\Exception\Process\FailedToReadStdOutException;
use Hilos\Core\Exception\Process\FailedToSetStdErrException;
use Hilos\Core\Exception\Process\FailedToTerminateProcessException;
use Hilos\Core\Exception\Process\FailedToWriteStdInException;
use Hilos\Core\Exception\ProcessException;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\DatabaseException;
use Hilos\Database\ChangeLog\JournalReceiptData;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Socket\Worker\DTO\CronSignalDTO;
use Hilos\Database\DTO\DbReHydrateOutcome;
use Hilos\Environment\Exception\EnvException;
use Hilos\Fs\FsException;
use Hilos\Fs\FsPath;
use Hilos\Runtime\Exception\Actions\RtActionsCollectionNameNullException;
use Hilos\Runtime\Exception\TruthSource\RtTruthSourceWriteNotAllowedException;
use Hilos\Runtime\RtStaleness;
use Hilos\Core\Daemon\Cron\CronRule;
use Hilos\Core\Daemon\Cron\Exception\CronRuleNameException;
use Hilos\Core\Execution\Exception\FramePopOrderException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Page\DTO\PageActionErrorSignalData;
use Hilos\Core\Page\Exception\ActionViewModeException;
use Hilos\Core\Page\Exception\PageAccountFrozenException;
use Hilos\Core\Page\Exception\PageForbiddenException;
use Hilos\Core\Page\Exception\PageUnauthorizedException;
use Hilos\Core\Page\PageAccessGate;
use Hilos\Core\Process;
use Hilos\Core\Table\Exception\TableActionException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Pages\Maintenance\AbstractHilosMaintenancePage;
use Hilos\ProtectedMode\DTO\MaintenanceRestoreControlSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeDisableSignalData;
use Hilos\ProtectedMode\ProtectedModeRefusalCopy;
use Hilos\ProtectedMode\ProtectedModeRequestOutcome;
use Hilos\Runtime\State\Item\BackupHistory as StateBackupHistory;
use Hilos\Runtime\State\Item\BackupRuntime as StateBackupRuntime;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\State\Item\RestoreRuntime as StateRestoreRuntime;
use Hilos\Runtime\View\Actions\Item\BackupRuntimeActions;
use Hilos\Runtime\View\Actions\Item\RestoreRuntimeActions;
use Hilos\Runtime\View\Collection\BackupHistories;
use Hilos\Runtime\View\Item\BackupHistory;
use Hilos\Runtime\View\Item\BackupRuntime;
use Hilos\Runtime\View\Item\ProtectedModeRuntime;
use Hilos\Runtime\View\Item\RestoreRuntime;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Worker\DTO\WorkerLongOperationDTO;
use Hilos\Utils\Helpers\RandomHelper;
use Hilos\Utils\Helpers\UtcMoment;
use Hilos\WiringRefusal;
use Throwable;

/**
 * BackupAgent - the monopoly backup subsystem agent (framework-owned, concrete).
 *
 * Projects activate it by registering it in Hilos::AGENTS under
 * {@see HilosAgentType::HILOS_BACKUP}; it needs no subclass because all behavior
 * is driven by env and the backup catalog.
 *
 * It owns two paths. The read path (HIL-269): on start it scans the backup storage tree
 * and rebuilds the runtime backup index (files=truth, RT=index). The create path (HIL-270,
 * this class as supervisor): {@see startBackup()} spawns the short-lived `backup:run` child
 * over {@see Process} — never blocking the daemon loop — and {@see onTick()} polls it,
 * enforces the timeout, and finalizes the run. Being a singleton monopoly agent is the
 * concurrency lock itself: only one child runs at a time, and a second create request while
 * one is in flight is skipped. A full copy with the journal's archive window runs as two
 * children - a dump and a pack ({@see BackupRunStage}) - and between them this agent places the
 * archived batches' files itself, one per tick under a declaration (HIL-2393).
 *
 * It also owns backup scheduling (HIL-273). The schedule ({@see BackupSchedule}) is loaded on
 * start; its agent-mechanism entries become cron rules this agent evaluates in {@see onTick()},
 * and its daemon-mechanism entries fire named DAEMON/CRON signals handled by
 * {@see onSignalCron()}. Both, plus the list action (HIL-333) and the manual CLI backup, funnel
 * through the single guarded {@see startBackup()}; this class owns the launch path and the lock.
 *
 * And it supervises the hot restore path (HIL-274). A `backup:restore` CLI asks over the
 * command channel ({@see handleRestoreRequest()}) and the backup page asks over an agent signal
 * ({@see handleRestoreSignal()}, HIL-276) - both through the one admission
 * ({@see admitRestore()}); the agent freezes the node through
 * protected mode, spawns the `backup:restore-run` child on that attempt's confirmed readiness
 * ({@see handleRestoreFreezeOutcome()}), then polls it under {@see EnvConstants::BACKUP_RESTORE_TIMEOUT}.
 * After the child, the re-hydration barrier precedes verification and operator release. Create and restore share
 * the one child slot, so the monopoly lock keeps them mutually exclusive by construction;
 * {@see BackupRunKind} routes the poll's finish.
 *
 * And it holds what a restore leaves for owners it could not ask (HIL-846): the photographed
 * logins and the outcome letter stay in this agent's backup directory, and
 * {@see DeferredQueueHandover} offers them to their libraries from {@see onTick()} until each
 * library answers - over a signal, because in a cluster the library may run on another node.
 */
final class BackupAgent extends AbstractAgent implements DeferredQueueHandoverSink
{
    use DirectoryWatchTrait;
    use ProtectedModeOperatorTrait;
    use ProtectedModeTestDriverTrait {
        onProtectedModeReady as private onProtectedModeTestReady;
        onProtectedModeRefused as private onProtectedModeTestRefused;
    }

    /**
     * The three runtime records the backup section is read from: the index of what is on disk,
     * the state of a create in flight and the state of a restore in flight.
     *
     * Declared without the condition the claim used to carry. It used to be laid inside
     * {@see onStart()}, past the early return that leaves when {@see EnvConstants::BACKUP_ENABLED}
     * is off, so a node with backups disabled owned none of the three. A constant has no
     * environment to ask, so the claim now stands whether backups are enabled or not, and on a
     * node with them off the agent owns three records nobody writes. That costs nothing and
     * splits nothing: this agent is cluster-scope and exists in one instance, so there is no
     * second owner for the claim to collide with. The early return itself stays where it is and
     * goes on sparing the rest of the start - the storage watch, the history scan and the
     * schedule.
     *
     * @var array<string, list<TruthSourceOperation>>
     */
    public const array OWNS_RT = [
        StateBackupHistory::RT_COLLECTION => TruthSourceOperation::BY_KIND,
        StateBackupRuntime::RT_ITEM => TruthSourceOperation::BY_KIND,
        StateRestoreRuntime::RT_ITEM => TruthSourceOperation::BY_KIND,
    ];

    public const string AGENT_TYPE = HilosAgentType::HILOS_BACKUP;

    /**
     * Page → agent routes for the list-page actions (HIL-333, restore HIL-276),
     * the maintenance restore controls (HIL-1679), the two receipts the libraries send back
     * for a deferred restore batch (HIL-846), the visits check and the archive owner's answer
     * about the journal snapshot of a full copy (HIL-2393). Each is a singleton signal (the agent is
     * monopolistic), so each maps straight to its payload DTO.
     */
    public const array AGENT_SIGNALS = [
        HilosSignalConstants::BACKUP_AGENT_CREATE => BackupCreateSignalData::class,
        HilosSignalConstants::BACKUP_AGENT_DELETE => BackupDeleteSignalData::class,
        HilosSignalConstants::BACKUP_AGENT_SET_KEEP => BackupSetKeepSignalData::class,
        HilosSignalConstants::BACKUP_AGENT_RESTORE => BackupRestoreSignalData::class,
        HilosSignalConstants::BACKUP_AGENT_VISIT_CHECK => BackupVisitCheckSignalData::class,
        HilosSignalConstants::MAINTENANCE_AGENT_RESTORE_CONTROL => MaintenanceRestoreControlSignalData::class,
        HilosSignalConstants::BACKUP_AGENT_SESSIONS_CARRIED => DeferredSessionsCarriedSignalData::class,
        HilosSignalConstants::BACKUP_AGENT_NOTICES_SENT => DeferredNoticesSentSignalData::class,
        HilosSignalConstants::BACKUP_AGENT_JOURNAL_SNAPSHOT_PREPARED => BackupJournalSnapshotPreparedSignalData::class,
    ];

    /**
     * Command-channel commands a CLI routes here, each driving the live agent so the runtime
     * index stays the mirror of storage (files=truth): a forced retention prune, a forced
     * shipping pass and a forced scheduled backup, all three test-only by the `test:` prefix
     * their names carry (HIL-320, HIL-742). The restore pair (HIL-274) is
     * operator-facing: request admits a run under protected mode, status snapshots the
     * restore runtime row for the CLI monitor. All carry plain payloads, so none declares an
     * inner DTO.
     *
     * **No command asks this agent to re-read storage, and that is deliberate (HIL-528).** It
     * watches the storage tree itself ({@see DirectoryWatchTrait}), so a writer that rewrites
     * a sidecar - `backup:verify`, an operator's own hand, a future job - is noticed whether
     * or not it knows how to reach the daemon. A per-writer poke would be a second path to
     * the same place, correct only for the writers that remembered to use it.
     *
     * The protected-mode trio (HIL-481) is operator-facing as well, and lands here rather than
     * anywhere else for one reason: a restore is the destructive operation this framework
     * actually has, so this agent is the initiator the freeze row records - and only that agent
     * may drive it ({@see ProtectedModeOperatorTrait}).
     */
    public const array AGENT_COMMANDS = [
        CliCommands::BACKUP_TEST_AGE,
        BackupConstants::PRUNE_COMMAND,
        BackupConstants::SHIP_COMMAND,
        BackupConstants::RUN_SCHEDULE_COMMAND,
        BackupConstants::RESTORE_REQUEST_COMMAND,
        BackupConstants::RESTORE_STATUS_COMMAND,
        CliCommands::PROTECTED_MODE_PASS,
        CliCommands::PROTECTED_MODE_OPEN,
        CliCommands::PROTECTED_MODE_CLOSE,
        CliCommands::BACKUP_TEST_FREEZE_ENTER,
        CliCommands::BACKUP_TEST_FREEZE_LEAVE,
        CliCommands::BACKUP_TEST_FREEZE_OPEN,
    ];

    /** Protected-mode operation name a restore freeze is requested under. */
    public const string RESTORE_OPERATION = 'restore';

    /**
     * Seconds between two requests to the archive owner while an attempt waits for its answer.
     *
     * The owner answers only when the archive is whole or a month cannot be finished; a month that
     * is still settling gets no answer, so the waiting attempt asks again at this pace. Not the
     * attempt's limit: {@see EnvConstants::BACKUP_TIMEOUT} still ends the wait. Public because the
     * owner reads it too: a month still settling when the next request would come too late to hear
     * an answer is one it cannot bring to rest in time.
     */
    public const int JOURNAL_SNAPSHOT_REASK_SECONDS = 30;

    /** Child interpreter; matches the worker spine's binary ({@see WorkerServer}). */
    private const string PHP_BINARY = 'php';

    /** Longest failure detail kept in a user-facing notice ({@see failureNotice()}). */
    private const int NOTICE_DETAIL_LIMIT = 200;

    /**
     * Random bytes behind the id of one journal snapshot request.
     *
     * Drawn from the tolerant source: the id only has to differ from the previous attempt's, so an
     * answer to that one is never taken for this one; nobody has to be kept from guessing it.
     */
    private const int JOURNAL_SNAPSHOT_REQUEST_BYTES = 8;

    /**
     * How long the test-only synchronous shipping pass sleeps between polls of its transfer.
     *
     * Only that pass blocks; the production path polls once per tick and never sleeps at all.
     */
    private const int SHIP_POLL_MICROSECONDS = 20_000;

    /**
     * Why an archive step sent nothing: the pass's snapshot owes a ciphertext and there is none,
     * or it allows no copy at all. Written into the copy's record, so the Copy column says it.
     */
    private const string SHIP_UNSTAGED_REFUSAL = 'the encrypted copy of this archive is not staged; the stored archive is never sent in its place';

    /**
     * Seconds an accepted restore may wait for its freeze before the wait is expired.
     * Generous against a real cluster quiesce (workers drain in well under a minute), tiny
     * against the alternative: a dropped enable wedging the subsystem until agent restart.
     */
    private const int RESTORE_FREEZE_WAIT_SECONDS = 60;

    /** Bytes of entropy distinguishing repeated restores of the same archive. */
    private const int RESTORE_FREEZE_ATTEMPT_BYTES = 16;

    /** Bytes distinguishing announcements across instances. Only collision resistance matters here. */
    private const int REHYDRATE_ID_BYTES = 16;

    /**
     * @var string Where the "your backup is ready" card leads (HIL-768)
     *
     * The path is declared on the frontend, which owns the routing table
     * (`framework/frontend/core/src/routing/hilosPages.ts`); it is spelled here because a
     * toast carries a path rather than a page key, and there is no backend route registry to
     * ask. The two are kept byte-equal by hand, as every other wire value is.
     */
    private const string BACKUP_PAGE_PATH = '/hilos/backup';

    /**
     * The in-flight backup child, or null when none runs.
     *
     * Not the whole single-flight lock: an accepted full copy waits for the archive owner before
     * its child exists, and places the archive files between its two children; both take the slot
     * as well ({@see runSlotTaken()}).
     */
    private ?Process $childProcess = null;

    /** Stage the in-flight create child runs, or null for a child that runs the whole copy or a restore. */
    private ?BackupRunStage $childStage = null;

    /**
     * Placer of the archived batches' files of the full copy between its dump child and its pack child, or null.
     *
     * Set when the dump child exits and cleared when the pack child is spawned, so its presence is
     * the placing phase of the attempt. One batch is placed per tick ({@see pollPlacement()}). A field
     * and not a runtime row, like {@see self::$journalSnapshotRequestId}: one attempt of one instance
     * of a monopolistic agent, read by nobody else.
     */
    private ?BackupJournalArchivePlacer $placer = null;

    /** What the dump child of the copy being placed produced, written back with the placed list; null otherwise. */
    private ?BackupDump $placementDump = null;

    /**
     * Id of the journal snapshot request the accepted create waits on, or null when it waits on nothing.
     *
     * Drawn when a full copy of an installation with the journal is accepted, and sent with the
     * request to the archive owner. Only an answer naming this id and the copy in flight is taken;
     * cleared the moment the wait ends, so an answer that arrives after it - late, repeated, or for
     * an attempt that already failed - finds nothing to match.
     *
     * A field and not a runtime row: one attempt of one instance of a monopolistic agent, and
     * nobody else reads it, exactly like {@see self::$currentBackupId}.
     */
    private ?string $journalSnapshotRequestId = null;

    /**
     * What the archive owner answered for {@see self::$journalSnapshotRequestId}, or null while no answer has come.
     *
     * The handler only records it; the tick acts on it ({@see pollJournalSnapshotWait()}), under
     * the receipt of a scheduled attempt, the way it acts on a child that exited.
     */
    private ?BackupJournalSnapshotPreparedSignalData $journalSnapshotAnswer = null;

    /** Moment (microtime) the archive owner was last asked for {@see self::$journalSnapshotRequestId}; 0 when idle. */
    private float $journalSnapshotAskedAt = 0.0;

    /**
     * The in-flight transfer child, or null when nothing is being copied off the machine.
     *
     * Its own slot, separate from {@see childProcess}: a slow link must not delay the next backup,
     * and a transfer must not occupy the lock a restore needs. The two never contend for anything
     * but the tick that polls them both.
     */
    private ?Process $shipProcess = null;

    /** What that transfer is doing, or null when none is in flight. */
    private ?BackupShipPlan $shipPlan = null;

    /**
     * Absolute path of the staged ciphertext the pass in flight is sending, or null when the copy
     * leaves in the clear.
     *
     * It lives exactly one pass. Holding it until the transfer succeeds would be worse than
     * re-encrypting on a retry: a full-size second copy of the archive would sit in the store for
     * as long as the link is down, quietly eating the headroom rotation exists to protect. Age
     * ciphertext differs on every run anyway, so a resumed transfer of an old one is worthless.
     */
    private ?string $shipStagedPath = null;

    /**
     * Encryption snapshot the pass in flight was planned under, or null before the first pass.
     *
     * Read once when the pass is planned, and every step of its chain - the driver it asks for,
     * the archive the push step sends, the shape the copy is recorded in - comes from it, so a
     * recipients file rewritten mid-pass cannot make one copy a mixture of two readings. Null is
     * never read as "off": a chain step that finds no snapshot ends the pass, the way a missing
     * driver does. A value of one pass, held in the field that already carries the pass rather
     * than in RT: nothing outside this pass reads it, and it never travels between processes.
     */
    private ?BackupShipEncryption $shipEncryption = null;

    /** Instant (microtime) the in-flight transfer was spawned; 0.0 when none is. */
    private float $shipStartedAt = 0.0;

    /**
     * @var array<string, float> When the last transfer of each backup id - and of each mirror
     *     scope, under {@see BackupShipPlanner::MIRROR_ATTEMPT_PREFIX} - was SPAWNED. Held in
     *     memory rather than stored: it throttles retries, and after a restart the first pass may
     *     as well try everything again.
     */
    private array $shipAttemptAt = [];

    /** Whether an unusable shipping destination has already been reported; it is a standing state. */
    private bool $shipTargetReported = false;

    /**
     * Whether an unusable encryption recipient set has already been reported; a standing state of
     * its own, so the operator is told which of the two values is the one that stopped shipping.
     */
    private bool $shipEncryptionReported = false;

    /**
     * The part of the child's last stdout chunk that had no line break yet.
     *
     * A pipe hands over whatever happened to be written by the time the tick read it, so a phase
     * announcement routinely arrives in two pieces. Kept here, the second piece finds the first.
     */
    private string $childProgressTail = '';

    /**
     * `microtime(true)` of the last progress beat TAKEN for the run in flight, or 0.0 when none.
     *
     * Taken and not written: a beat that finds nothing to move — a run with no estimate, a run
     * whose first phase has not been announced — still spends its slot, which is what keeps the
     * row from being read once per tick. Kept rather than derived from the run's own start,
     * because the beat is throttled against the previous beat and a run whose first tick was
     * late must not owe the missed ones.
     */
    private float $lastProgressBeat = 0.0;

    /** What the in-flight child is doing, or null when idle. */
    private ?BackupRunKind $runKind = null;

    /** Id of a restore accepted but not yet spawned (waiting for the freeze), or null. */
    private ?string $pendingRestoreId = null;

    /** Attempt entitled to start the child on a valid ready outcome, or null once that right ends. */
    private ?string $pendingRestoreFreezeAttemptId = null;

    /** Only this initiator can answer after resetRun(), until it accepts another restore. */
    private ?VisitRestore $visitRestore = null;
    private VisitRestoreResult $visitRestoreResult = VisitRestoreResult::Unknown;

    /** A closed launch may first observe its own generation during conditional release. */
    private ?string $unstartedVisitAttempt = null;

    /**
     * @var array<string, string> Archive ID by closed attempt whose freeze may still appear.
     *     Only this instance can act on its waits. The master-owned RT row carries the shared evidence.
     */
    private array $restoreFreezeCleanup = [];

    /** Scope of the accepted restore, or null when none is pending. */
    private ?BackupScope $pendingRestoreScope = null;

    /** Recorded ENV guard verdict of the accepted restore, or null when none is pending. */
    private ?RestoreEnvDecision $pendingRestoreDecision = null;

    /**
     * Migration level the operator named for the accepted restore, or null when they named none.
     *
     * Null is not a level here but the absence of one, and it stays that way all the way into the
     * child's argv: a schema archive that declares its own level needs nothing, and one that does
     * not is refused by the engine unless this carries the answer.
     */
    private ?int $pendingRestoreMigrationIndex = null;

    /**
     * Accept key of the connection that asked for the restore, or null when nobody is watching.
     *
     * It outlives the admission for the length of the run, because it is the only address the
     * operation has: protected mode keeps this one connection alive through the freeze
     * ({@see ProtectedModeOperatorTrait}), the progress frames are sent to it, and so is the
     * refusal when the agent turns the run away after the page accepted it. A CLI or scheduled
     * restore leaves it null and is watched by nobody.
     */
    private ?string $pendingRestoreInitiator = null;

    /**
     * Hash of the session token behind that connection, or null when nobody with a browser asked.
     *
     * The accept key above is one socket and dies with a reload; this is the browser it belonged to,
     * and it is what protected mode keeps knowing the operator by for the length of the run - the
     * address its progress frames are sent to while every tab of it waits on the stub, and the half
     * that carries them all back in when the verification window opens (HIL-655, HIL-718). Only
     * the hash is held, here and on the freeze row: the token itself is the key to the account.
     */
    private ?string $pendingRestoreInitiatorSessionTokenHash = null;

    /**
     * @var ?list<SessionIdentityRef> Identity pairs of the person who asked for the restore, read at
     *     admission; null when no restore is in flight, empty when nobody asked or they could not be
     *     read. Photographed for the same reason the sessions are, and kept in memory beside them:
     *     the numeric user id does not survive the swap ({@see SessionIdentityRef}), so this is the
     *     only thing left to recognize the initiator by once the announcement is due (HIL-279).
     */
    private ?array $pendingRestoreInitiatorIdentities = null;

    /** @var list<BackupJournalArchiveMonthOmission> Omission snapshot for this restore, confirmed by its child on success */
    private array $pendingRestoreJournalArchiveOmissions = [];

    /** Child timeout (seconds) of the accepted restore, read at admission; 0.0 when none is pending. */
    private float $pendingRestoreTimeout = 0.0;

    /** Monotonic-ish instant (microtime) the pending restore was admitted; 0.0 when none is pending. */
    private float $pendingRestoreSince = 0.0;

    /**
     * @var ?list<SessionCarryover> Live sessions photographed before the restore child ran, or null
     *     when no restore is in flight. Held in memory on purpose: it is the one thing about the
     *     pre-restore world that must outlive the database it was read from.
     */
    private ?array $pendingCarryover = null;

    /**
     * Id of the one unanswered announcement from this instance, independent of the freeze attempt.
     *
     * The wait outlives a tick, so the run's finalization is split around it: the child is over,
     * but the restore is not, and nothing may be let back in until every process has re-read the
     * database that was just put underneath them (HIL-436).
     *
     * The daemon owns the only deadline (HIL-694). It routes the verdict by agent name,
     * which a replacement can already be using when the old round ends.
     */
    private ?string $pendingRehydrateId = null;

    /** Whether the restore child of the pending barrier exited cleanly; meaningless when none is open. */
    private bool $rehydrateChildSucceeded = false;

    /** The child's own write verdict, independent of the archive and the restore status row. */
    private ?bool $rehydrateDatabaseTouched = null;

    /** Why that child failed, or null when it did not; meaningless when no barrier is open. */
    private ?string $rehydrateFailureDetail = null;

    /** Id of the in-flight backup, or null when idle. */
    private ?string $currentBackupId = null;

    /** Scope of the in-flight backup, or null when idle. */
    private ?BackupScope $currentScope = null;

    /** Monotonic-ish start time (microtime) of the in-flight backup; 0 when idle. */
    private float $startedAt = 0.0;

    /** Timeout budget (seconds) of the in-flight backup, captured at spawn time. */
    private float $timeoutSeconds = 0.0;

    /**
     * Accept key of the connection that asked for the in-flight backup, or null when it
     * started unattended (schedule or CLI). Only a run with an initiator reports its failure
     * to anyone: an unattended run that fails is recorded in storage and the log, and nobody
     * is interrupted over it.
     */
    private ?string $currentInitiator = null;

    /**
     * Request id of the action that asked for the in-flight backup, or null when it started
     * unattended or the action was not tracked. Kept for as long as the run itself, so the
     * index rescan that finally writes the record can say which press it answers.
     */
    private ?string $currentInitiatorRequestId = null;

    /**
     * Hash of the session token behind {@see self::$currentInitiator}, or null when the run
     * is unattended or that connection carried no session.
     *
     * Read at ADMISSION rather than when the run ends, which is the same moment a restore
     * photographs its own ({@see self::$pendingRestoreInitiatorSessionTokenHash}). A create
     * outlives the socket that asked for it - a reload during the dump mints a new accept
     * key, and the row the token would be read off is gone - so resolving it at the finish
     * would fail in exactly the case the session address exists for (HIL-768).
     */
    private ?string $currentInitiatorSessionTokenHash = null;

    /**
     * Person at the keyboard of {@see self::$currentInitiatorSessionTokenHash} when the run was
     * admitted, or null when nobody was signed in there.
     *
     * Read at ADMISSION for the reason written over the hash above, and for a second one of its
     * own: a sign-out abandons the hash (HIL-1126), but a command-line takeover changes the
     * person without rotating the token, so the recipient still has to be checked (HIL-1062).
     */
    private ?int $currentInitiatorUserId = null;

    /**
     * @var list<BackupCronJob> Agent-mechanism cron jobs (rule paired with scope); empty when
     *     backups are disabled or no agent entries exist.
     */
    private array $agentSchedule = [];

    /** The loaded backup schedule, used to map a fired daemon cron name to its scope. */
    private ?BackupSchedule $schedule = null;

    /** Scheduled CREATE origin survives a failed supervisor tick until the run ends. */
    private ?JournalReceiptData $cronOrigin = null;

    /** Local hold of an accepted scheduled CREATE; manual creates, restores and shipping have none. */
    private ?int $cronReceiptId = null;

    /**
     * Single in-memory pending slot for a manual create requested while a backup runs
     * (HIL-333). Coalesced (the last manual scope wins) and drained when the current run
     * finishes; ephemeral by design (a restart/failover drops it, like cron no-catch-up).
     * Only the list action sets it — cron overlaps still skip, never queue.
     */
    private ?BackupScope $pendingScope = null;

    /** Accept key of the connection whose create is parked in {@see $pendingScope}. */
    private ?string $pendingInitiator = null;

    /** Request id of the action whose create is parked in {@see $pendingScope}. */
    private ?string $pendingInitiatorRequestId = null;

    /** @var ?DeferredQueueHandover Holder of what a restore left for the libraries, built on start */
    private ?DeferredQueueHandover $deferredQueueHandover = null;

    /**
     * Holds the freeze-lift while restored logins are still owed (HIL-969).
     *
     * Built in the constructor, not on start: a restore is not refused when backups are disabled,
     * and the wait is owed either way - and it can be asked before the first start. A `new` default
     * on the field itself is not an initializer this language accepts.
     */
    private RestoreReleaseGate $restoreReleaseGate;

    /** @var ?Closure(?ProtectedModeRequestOutcome):void Original release waiting for restored logins */
    private ?Closure $heldProtectedModeRelease = null;

    /**
     * Cluster node this agent runs on, learned on start; null on an installation without clustering.
     * Storage is a local directory, so every index row a scan here writes lies on this node's disk.
     */
    private ?string $nodeId = null;

    /** @var Closure(BackupShipCommand): Process Starts one transfer for either kind of shipping pass. */
    private readonly Closure $startShipProcess;

    /** @var Closure(list<string>): Process Starts the `backup:run` child from its argv after the php binary. */
    private readonly Closure $startCreateProcess;

    /**
     * Builds the freeze-lift gate before start: a restore is admitted even when backups are off.
     *
     * @param ?Closure(BackupShipCommand): Process $startShipProcess Process launcher for scheduled and forced transfers
     * @param ?Closure(list<string>): Process $startCreateProcess Process launcher for the `backup:run` child, given its argv
     */
    public function __construct(?Closure $startShipProcess = null, ?Closure $startCreateProcess = null)
    {
        $this->startShipProcess = $startShipProcess
            ?? static fn (BackupShipCommand $command): Process => new Process($command->binary, $command->args);
        $this->startCreateProcess = $startCreateProcess
            ?? static fn (array $args): Process => new Process(self::PHP_BINARY, $args);
        $this->restoreReleaseGate = new RestoreReleaseGate();
    }

    /**
     * Takes storage under watch, rebuilds the runtime backup index, and loads the schedule.
     *
     * No-ops when disabled: nothing is watched, no scan, and no cron rules, so scheduling is off.
     * The one thing built either way is the holder of the deferred restore queues
     * ({@see DeferredQueueHandover}): a restore is not refused when backups are disabled, and what
     * it left for the libraries is owed to them all the same.
     *
     * The watch is taken BEFORE the first scan for the reason the discard-then-scan ordering
     * exists at all: a scan that runs before storage is watched loses whatever lands between
     * the two, and nothing would ask for it again until the periodic pass. The node this agent
     * runs on is learned before either, because the first scan stamps every row it finds with it.
     *
     * @throws BackupScheduleException When the project backup schedule is malformed
     * @throws EnvException When a backup env value or a cluster env value is missing or cannot be read as its type
     * @throws ClusterConfigurationException When cluster mode is on but the local node config is missing or invalid
     * @throws CronRuleNameException When a schedule name does not match the origin it was declared with
     */
    public function onStart(): void
    {
        $this->deferredQueueHandover = new DeferredQueueHandover($this);

        if (!Hilos::$env[EnvConstants::BACKUP_ENABLED]->bool()) {
            $this->logAgentInfo('Backup disabled; skipping history scan');

            return;
        }

        // Enabled but unconfigured is the silent-failure trap: the page and the schedule still
        // work, every create is refused by startBackup(), and the storage scan finds nothing -
        // so say it once, loudly, at the only moment an operator is reading the agent log.
        foreach (self::missingCreateConfig(
            Hilos::$env[EnvConstants::BACKUP_DIR]->string(),
            Hilos::$env[EnvConstants::BACKUP_CLI_ENTRY]->string(),
        ) as $key) {
            $this->logAgentError("Backups are enabled but {$key} is not configured; no backup can be created");
        }

        $cluster = Hilos::$cluster;
        $clustered = $cluster !== null && $cluster->isEnabled();
        $this->nodeId = $clustered ? $cluster->identity()->nodeId : null;

        $this->watchDirectories($this->watchedBackupDirectories());
        $this->refreshHistory();

        $this->schedule = BackupSchedule::fromCatalog();
        $this->buildAgentCronRules();
    }

    /**
     * Polls any in-flight backup child, answers any operator command in flight, then fires any
     * due agent-mechanism schedule entry.
     *
     * Polling runs first so a run that finished this tick frees the lock before the schedule
     * is checked, letting a coincident scheduled fire start rather than be skipped as an overlap.
     * The operator command follows it for the same reason: a restore that ends on this very tick
     * asks for the verification window, and answering afterwards reports the row it produced.
     *
     * Shipping is polled after the run and inside a catch-all, because it is the one thing here
     * that reaches off the machine: a receiver that is down, gone, or answering nonsense must cost
     * a log line and nothing else. It is also why it runs after the create poll rather than before
     * - a backup that just finished is a candidate this same tick.
     *
     * The storage watch is asked ahead of the schedule, so that a scheduled fire admitted on this
     * very tick weighs its free space ({@see admitBySpace()}) against an index that already knows
     * about whatever changed on disk.
     *
     * The deferred restore queues are offered last (HIL-846). Their order against the rest does not
     * matter: the holder throttles itself to a pass a second, and a batch a restore left on this
     * tick is simply offered on the next pass. A freeze-lift parked for those logins is asked in
     * the same iteration as the operator command, before the queues: the receipt that pays the
     * debt already lets go from the signal handler, and this pass is the one that expires the wait.
     *
     * A failed poll closes its receipt attempt but keeps the scheduled run's origin. The next
     * tick opens a new receipt before continuing that same child; a reset run has no continuation.
     *
     * @throws ProcessException When the running child cannot be polled, read or terminated
     * @throws EnvException When a backup env value is missing or cannot be read as its type
     * @throws DatabaseException When starting, applying or releasing the cron receipt fails
     * @throws HilosException Whatever finishing a restore that ended on this tick raises
     * @throws InvalidArgumentException When the failure notice to the initiator, a hand-over frame, or the parked freeze-lift cannot be named
     */
    public function onTick(): void
    {
        try {
            if ($this->cronReceiptId === null && $this->cronOrigin !== null) {
                $this->cronReceiptId = JournalReceiptScope::start($this->cronOrigin);
            }
            JournalReceiptScope::runPart($this->cronReceiptId, $this->getId(), fn () => $this->pollRunningBackup());
        } catch (Throwable $failure) {
            $this->finishCronAttempt();
            throw $failure;
        } finally {
            if ($this->runKind !== BackupRunKind::CREATE || !$this->runSlotTaken()) {
                $this->cronOrigin = null;
                $this->finishCronAttempt();
            }
        }
        $this->observeRestoreFreezeCleanup();
        // A queued manual CREATE starts after the finished cron part restored the connection.
        if (!$this->runSlotTaken() && !$this->restoreEngaged()) {
            $this->drainPendingCreate();
        }

        try {
            $this->pollShipping();
        } catch (Throwable $e) {
            $this->logAgentError('Backup shipping pass failed: ' . $e->getMessage());
        }

        $this->tickProtectedModeOperator();
        $this->tickProtectedModeTestDriver();
        $this->releaseProtectedModeIfDue();
        if ($this->directoryRescanDue()) {
            $this->refreshHistory();
        }
        $this->checkSchedule();
        $this->deferredQueueHandover?->tick(microtime(true));
    }

    /** @return list<CronRule> Current agent-mechanism backup schedules */
    protected function cronRules(): array
    {
        return array_map(static fn (BackupCronJob $job): CronRule => $job->rule, $this->agentSchedule);
    }

    /**
     * @param string $command Default driver command name
     * @return string Backup-owned freeze command name
     */
    protected function protectedModeTestCommandName(string $command): string
    {
        return match ($command) {
            CliCommands::PROTECTED_MODE_TEST_ENTER => CliCommands::BACKUP_TEST_FREEZE_ENTER,
            CliCommands::PROTECTED_MODE_TEST_LEAVE => CliCommands::BACKUP_TEST_FREEZE_LEAVE,
            CliCommands::PROTECTED_MODE_TEST_OPEN => CliCommands::BACKUP_TEST_FREEZE_OPEN,
            default => $command,
        };
    }

    /**
     * Kills any in-flight child and clears the runtime flag on shutdown.
     *
     * The monitor learns whether the restore stopped before the import or while the database
     * could already have been replaced. Any remaining freeze is left for the operator.
     *
     * {@see CliCommands::PROTECTED_MODE_OPEN} is the way out of every such phase, and the same
     * agent type answers it after a restart, because the row records an identity rather than an
     * instance.
     *
     * @throws ProcessException When the in-flight child cannot be halted
     * @throws HilosException Whatever finishing the engaged restore as failed raises
     * @throws InvalidArgumentException When the failure notice to the initiator cannot be named
     */
    public function onStop(): void
    {
        $this->restoreFreezeCleanup = [];
        try {
            if ($this->childProcess !== null) {
                JournalReceiptScope::runPart($this->cronReceiptId, $this->getId(), fn () => $this->childProcess->halt());
            }
            // A killed transfer loses nothing: the local archive is untouched, the sidecar still says
            // the copy has not landed, and the next pass starts it over. The staged ciphertext goes
            // with it - full-size and useless to a resumed transfer, since age writes a different one
            // every time.
            if ($this->shipProcess !== null) {
                $this->shipProcess->halt();
                $this->discardStagedCiphertext($this->shipStagedPath);
            }
            if ($this->restoreEngaged()) {
                // The pending create slot is dropped first: the finalizer drains it into
                // startBackup, and a stopping agent must not spawn a child nobody will poll.
                $this->pendingScope = null;
                $this->pendingInitiator = null;
                $this->pendingInitiatorRequestId = null;
                // Only when the child half has not run yet. Past it the outcome is already recorded
                // and only the barrier is outstanding, and putting the run through the finalizer a
                // second time would re-announce the swap and overwrite what the child actually did
                // with "stopped during restore".
                if (!$this->awaitingRehydrate()) {
                    if ($this->runKind === BackupRunKind::RESTORE) {
                        $this->finishRestore(false, 'backup agent stopped during restore', databaseTouched: $this->childProcess !== null);
                    } else {
                        $this->finishUnstartedRestore('The backup agent stopped. Check the current maintenance state.');
                    }
                }
                // Whether the barrier was already open or the finalizer just opened it, an agent that
                // is going away cannot wait for it: settled here as unclosed, so the node stays shut -
                // the same fail-closed answer a timeout would have given.
                if ($this->awaitingRehydrate()) {
                    $this->completeRestore(false, ['backup agent stopped before every process re-read']);
                }
            }
            $this->closeDirectoryWatch();
            JournalReceiptScope::runPart($this->cronReceiptId, $this->getId(), function (): void {
                $this->resetRun();
                $this->clearRuntime();
            });
        } finally {
            $this->pendingRehydrateId = null;
            $this->visitRestore = null;
            $this->unstartedVisitAttempt = null;
            $this->visitRestoreResult = VisitRestoreResult::Unknown;
            $this->cronOrigin = null;
            $this->finishCronAttempt();
        }
    }

    /**
     * @param RtSyncUpdatedSignalData $data Updated runtime item
     * @param string $source Signal source (unused)
     * @param string $name Signal name (unused)
     * @throws HilosException When the operator outcome or local freeze cannot be handled
     */
    public function onSignalRtSyncUpdated(RtSyncUpdatedSignalData $data, string $source, string $name): void
    {
        if ($data->collectionKey === StateProtectedModeRuntime::RT_ITEM) {
            $this->observeProtectedModeOperatorRuntime();
            $this->observeProtectedModeTestRuntime();
            $this->observeRestoreFreezeCleanup();
        }
    }

    /**
     * Runs the daemon-mechanism schedule: maps a fired cron name to its scope and starts a backup.
     *
     * The daemon owns the cron rules for daemon-mechanism entries (registered by the framework
     * daemon from the same schedule); when one fires it routes a named DAEMON/CRON signal here.
     * Backup cron names are project-configured schedule data, not fixed constants, so this
     * handler dispatches by schedule lookup rather than a static switch: every backup cron name
     * maps to the one guarded create path, differing only in the resolved scope. A name that is
     * not a backup schedule entry is ignored, so a shared default-cron owner may forward
     * unrelated names here harmlessly.
     *
     * @param SignalDataInterface $data Cron payload carrying the expression that actually fired, absent on legacy frames
     * @param string $source Signal source (unused)
     * @param string $name Fired cron name, matched against the backup schedule
     * @throws EnvException When a backup env value is missing or cannot be read as its type
     * @throws FramePopOrderException When a stamped index rescan leaves the execution frame stack imbalanced
     * @throws InvalidArgumentException When the failure notice to the initiator cannot be named
     * @throws DatabaseException When reading the initiator's session fails
     * @throws HilosException When the scheduled backup receipt cannot be opened
     * @throws LogicException When the sessions collection class constants are not configured
     */
    public function onSignalCron(SignalDataInterface $data, string $source, string $name): void
    {
        $scope = $this->schedule?->scopeForName($name);
        if ($scope === null) {
            return;
        }

        $this->startScheduledBackup($scope, $name, $data instanceof CronSignalDTO ? $data->cronExpression : null, true);
    }

    /**
     * Handles the command-channel commands routed here.
     *
     * The test-only pair (HIL-320) forces a time-based path that would otherwise wait out
     * the clock: prune forces a retention rotation, run-schedule forces a scheduled backup by
     * name. The restore pair (HIL-274) admits a restore run and snapshots its progress. Driving
     * the live agent (rather than mutating storage from the CLI) keeps the runtime index
     * consistent with truth. The protected-mode trio (HIL-481) is how an operator ends the
     * window a finished restore left the system in. Every branch answers exactly once via
     * {@see replyToCommand()}.
     *
     * @param CommandRequestDTO $data Command request payload
     * @param string $source Signal source (unused)
     * @param string $name Signal name (unused; the routing is on $data->command)
     * @throws EnvException When a backup env value is missing or cannot be read as its type
     * @throws ClusterConfigurationException When the restore request cannot read the cluster layout
     * @throws FramePopOrderException When a stamped index rescan leaves the execution frame stack imbalanced
     * @throws InvalidArgumentException When the handler cannot name its reply to the command
     * @throws InvalidFormatException When the shared operator reply cannot build a browser outcome frame
     * @throws DatabaseException When reading the initiator's session fails
     * @throws LogicException When the sessions collection class constants are not configured
     * @throws AgentException When the worker cannot declare a transfer before starting it
     */
    public function onSignalCommand(CommandRequestDTO $data, string $source, string $name): void
    {
        if ($this->isProtectedModeTestCommand($data->command)) {
            if (
                $data->command === CliCommands::BACKUP_TEST_FREEZE_ENTER
                && ($this->runSlotTaken() || $this->restoreEngaged())
            ) {
                $this->replyToCommand(CommandReplyDTO::error($data->correlationId, 'Backup subsystem busy'));

                return;
            }

            $this->handleProtectedModeTestCommand($data);

            return;
        }

        if ($this->isProtectedModeOperatorCommand($data->command)) {
            $this->handleProtectedModeOperatorCommand($data);

            return;
        }

        switch ($data->command) {
            case BackupConstants::SHIP_COMMAND:
                $this->handleShipCommand($data);

                return;

            case CliCommands::BACKUP_TEST_AGE:
                $this->handleAgeCommand($data);

                return;

            case BackupConstants::PRUNE_COMMAND:
                $this->handlePruneCommand($data);

                return;

            case BackupConstants::RUN_SCHEDULE_COMMAND:
                $this->handleRunScheduleCommand($data);

                return;

            case BackupConstants::RESTORE_REQUEST_COMMAND:
                $this->handleRestoreRequest($data);

                return;

            case BackupConstants::RESTORE_STATUS_COMMAND:
                $this->handleRestoreStatus($data);

                return;

            default:
                $this->replyToCommand(CommandReplyDTO::error($data->correlationId, "Unknown command: {$data->command}"));

                return;
        }
    }

    /**
     * Forces a retention rotation now and replies with the number of backups pruned.
     *
     * Rescans storage first so the prune runs against a fresh index (the same refresh+prune
     * the create path performs after a successful run), then reports the pruned count.
     *
     * @param CommandRequestDTO $data Command request (no payload fields consumed)
     */
    private function handlePruneCommand(CommandRequestDTO $data): void
    {
        $this->refreshHistory();
        $prunedCount = $this->pruneHistory();

        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId, [
            BackupConstants::FIELD_PRUNED_COUNT => $prunedCount,
        ]));
    }

    /**
     * Ages one stored backup's sidecar createdAt into the past and replies with what it wrote.
     *
     * The catalog is this agent's to own, so the rewrite happens here rather than in the CLI
     * process that asked for it: a second writer walking the same directory would be racing the
     * agent's own rescan. Afterwards the index is re-mirrored from the sidecar (files=truth), so
     * a following prune sees the aged backup without waiting for a filesystem-watch tick.
     *
     * @param CommandRequestDTO $data Command request carrying the backup id, the new instant, and an optional scope
     */
    private function handleAgeCommand(CommandRequestDTO $data): void
    {
        $id = $data->payload[BackupConstants::FIELD_BACKUP_ID] ?? null;
        if (!is_string($id) || $id === '') {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, 'Backup id is required'));

            return;
        }

        $createdAt = self::resolveAgedInstant($data->payload);
        if ($createdAt === null) {
            $this->replyToCommand(CommandReplyDTO::error(
                $data->correlationId,
                'Exactly one of ' . BackupConstants::FIELD_AGE_AT . ' or ' . BackupConstants::FIELD_AGE_DAYS . ' is required',
            ));

            return;
        }

        $scope = null;
        $scopeValue = $data->payload[BackupConstants::FIELD_SCOPE] ?? null;
        if ($scopeValue !== null) {
            $scope = is_string($scopeValue) ? BackupScope::fromString($scopeValue) : null;
            if ($scope === null) {
                $this->replyToCommand(CommandReplyDTO::error($data->correlationId, "Unknown scope: {$scopeValue}"));

                return;
            }
        }

        $root = Hilos::$env[EnvConstants::BACKUP_DIR]->string();
        if ($root === '') {
            $this->replyToCommand(CommandReplyDTO::error(
                $data->correlationId,
                'Backup directory (' . EnvConstants::BACKUP_DIR->name . ') is not configured',
            ));

            return;
        }

        try {
            new BackupSidecarRetimer()->retime($root, $id, $scope, $createdAt);
        } catch (BackupException $failure) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $failure->getMessage()));

            return;
        }

        $this->refreshHistory();

        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId, [
            BackupConstants::FIELD_BACKUP_ID => $id,
            BackupConstants::FIELD_AGE_AT => UtcMoment::format($createdAt),
        ]));
    }

    /**
     * Resolves the instant an age request asks for, from exactly one of its two payload keys.
     *
     * Exactly one, not "the first one present": a request carrying both says two different things
     * and the fixture would silently honour one of them.
     *
     * @param array<string, mixed> $payload Age request payload
     * @return ?DateTimeImmutable Instant to stamp, or null when neither, both, or malformed
     */
    private static function resolveAgedInstant(array $payload): ?DateTimeImmutable
    {
        $at = $payload[BackupConstants::FIELD_AGE_AT] ?? null;
        $days = $payload[BackupConstants::FIELD_AGE_DAYS] ?? null;
        if (($at === null) === ($days === null)) {
            return null;
        }

        if ($at !== null) {
            if (!is_string($at)) {
                return null;
            }

            try {
                return new DateTimeImmutable($at);
            } catch (Exception) {
                return null;
            }
        }

        if (!is_int($days) || $days < 0) {
            return null;
        }

        return new DateTimeImmutable()->modify("-{$days} days");
    }

    /**
     * Runs a whole shipping pass to completion right here and replies with what it moved.
     *
     * Test-only, and the one place shipping is synchronous. The pass exists so an integration run
     * can assert that an archive really landed on a receiver without waiting for ticks; blocking
     * the agent for the length of it is acceptable exactly because no production path calls it.
     *
     * The pass keeps its OWN attempt map rather than the agent's: the retry interval is there to
     * pace a failing link across ticks, and applying it here would make a second forced pass in
     * the same agent's life silently do nothing.
     *
     * @param CommandRequestDTO $data Command request (no payload fields consumed)
     * @throws EnvException When a backup env value is missing or cannot be read as its type
     * @throws InvalidArgumentException When the reply to the command cannot be named
     * @throws AgentException When the worker cannot declare a transfer before starting it
     */
    private function handleShipCommand(CommandRequestDTO $data): void
    {
        $shipped = 0;
        $failed = 0;
        $root = Hilos::$env[EnvConstants::BACKUP_DIR]->string();
        // This pass's own snapshot, held in a local: the field belongs to the scheduled pass that
        // may be in flight beside it, and this one must neither read nor replace it.
        $encryption = BackupShipEncryption::fromEnv();
        $shipper = $this->shipper($encryption);

        if ($shipper !== null && $root !== '') {
            $planner = new BackupShipPlanner();
            $attempts = [];
            $now = microtime(true);

            while (true) {
                $plan = $planner->plan(
                    $this->indexRows(),
                    $root,
                    $attempts,
                    $now,
                    $encryption,
                );
                if ($plan === null) {
                    break;
                }

                $attempts[self::shipAttemptKey($plan)] = $now;
                if ($plan->backupId !== null && $this->shipPlan?->backupId === $plan->backupId) {
                    // The ticking pass still owns the receiver's archive and its sidecar.
                    ++$failed;
                    continue;
                }
                $error = $this->shipStepNow($shipper, $planner, $plan, $encryption);

                if ($plan->step === BackupShipStep::MIRROR) {
                    continue;
                }
                if ($error === null) {
                    $shipped++;
                } else {
                    $failed++;
                }
            }
        }

        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId, [
            BackupConstants::FIELD_SHIPPED_COUNT => $shipped,
            BackupConstants::FIELD_SHIP_FAILED_COUNT => $failed,
        ]));
    }

    /**
     * Runs one planned transfer to completion, its encryption and sidecar halves included, and
     * records the outcome.
     *
     * It walks the same steps the ticking pass does rather than a shorter path of its own: this is
     * what an integration run against a real receiver proves, and a forced pass that skipped the
     * encryption would prove the wrong thing.
     *
     * @param BackupShipperInterface $shipper Driver for the configured destination
     * @param BackupShipPlanner $planner Planner the sidecar half is derived from
     * @param BackupShipPlan $plan Transfer to run
     * @param BackupShipEncryption $encryption Encryption snapshot of this pass
     * @return ?string Failure detail, or null when the backup reached the destination whole
     * @throws EnvException When a backup env value is missing or cannot be read as its type
     * @throws AgentException When the worker cannot declare a transfer before starting it
     */
    private function shipStepNow(
        BackupShipperInterface $shipper,
        BackupShipPlanner $planner,
        BackupShipPlan $plan,
        BackupShipEncryption $encryption,
    ): ?string {
        $timeout = (float)Hilos::$env[EnvConstants::BACKUP_SHIP_TIMEOUT]->int();

        if ($plan->step === BackupShipStep::MIRROR) {
            $error = $this->runToCompletion(
                $shipper->mirrorCommand($plan->localPath, $plan->scope, $plan->bases),
                $timeout,
            );
            if ($error !== null) {
                $this->logAgentWarning("Backup mirror of scope {$plan->scope} failed: {$error}");
            } else {
                try {
                    BackupDeletionMarker::clear($plan->localPath, $plan->bases);
                } catch (FsException $e) {
                    $this->logAgentWarning(
                        "Backup mirror of scope {$plan->scope} succeeded but could not drop "
                        . 'deletion markers: ' . $e->getMessage(),
                    );
                }
            }

            return $error;
        }

        $error = null;
        $staged = null;
        try {
            if ($plan->step === BackupShipStep::ENCRYPT_ARCHIVE) {
                $command = $this->encryptionCommand($plan, $encryption->encryptor(), $staged);
                $error = $command === null
                    ? 'no room to stage the encrypted copy'
                    : $this->runToCompletion($command, $timeout);
            }

            if ($error === null) {
                $archivePath = $this->pushedArchivePath($plan, $encryption, $staged);
                $error = $archivePath === null
                    ? self::SHIP_UNSTAGED_REFUSAL
                    : $this->runToCompletion($shipper->pushCommand($archivePath, $plan->scope), $timeout);
            }
        } finally {
            $this->discardStagedCiphertext($staged);
        }

        if ($error === null) {
            $sidecar = $planner->sidecarStep($plan);
            $error = $this->runToCompletion($shipper->pushCommand($sidecar->localPath, $sidecar->scope), $timeout);
        }

        $this->recordShipOutcome($plan, $error === null, $error, $encryption->fingerprint());

        return $error;
    }

    /**
     * Spawns one transfer and blocks until it exits, is killed, or overruns its timeout.
     *
     * @param BackupShipCommand $command Transfer to spawn
     * @param float $timeoutSeconds Seconds after which the transfer is killed
     * @return ?string Failure detail, or null when it exited cleanly
     * @throws AgentException When the worker cannot declare a transfer before starting it
     */
    private function runToCompletion(BackupShipCommand $command, float $timeoutSeconds): ?string
    {
        $what = mb_scrub("ship {$command->binary}", 'UTF-8');
        if (mb_strlen($what, 'UTF-8') > WorkerLongOperationDTO::MAX_LABEL_LENGTH) {
            $what = mb_substr($what, 0, WorkerLongOperationDTO::MAX_LABEL_LENGTH - 1, 'UTF-8') . '…';
        }
        return $this->longOperation($what, $timeoutSeconds, function () use ($command, $timeoutSeconds): ?string {
            try {
                $process = ($this->startShipProcess)($command);
            } catch (Throwable $e) {
                return 'failed to spawn ' . $command->binary . ': ' . $e->getMessage();
            }

            $startedAt = microtime(true);

            try {
                while (true) {
                    $process->tick();
                    if ($process->getStatus()[Process::STATUS_RUNNING] !== true) {
                        return $this->exitError($process);
                    }
                    if (microtime(true) - $startedAt >= $timeoutSeconds) {
                        $process->stop();
                        $process->halt();

                        return "timed out after {$timeoutSeconds}s";
                    }

                    usleep(self::SHIP_POLL_MICROSECONDS);
                }
            } catch (Throwable $e) {
                return 'transfer could not be polled: ' . $e->getMessage();
            }
        });
    }

    /**
     * Forces the scheduled backup named in the payload and replies with its id and scope.
     *
     * Resolves the schedule entry name (defaulting to {@see BackupConstants::DEFAULT_SCHEDULE_NAME} when the
     * payload omits it) to a scope and funnels through the guarded {@see startBackup()}. An
     * unknown name, a busy single-flight lock, or a create that could not start each reply
     * with an error; the reply is immediate (the backup runs asynchronously in the child).
     *
     * @param CommandRequestDTO $data Command request carrying the optional schedule name
     * @throws FramePopOrderException When a stamped index rescan leaves the execution frame stack imbalanced
     */
    private function handleRunScheduleCommand(CommandRequestDTO $data): void
    {
        // external-boundary: the payload is the operator's command line, which may name no schedule
        $name = (string)($data->payload[BackupConstants::FIELD_SCHEDULE_NAME] ?? '');
        if ($name === '') {
            $name = BackupConstants::DEFAULT_SCHEDULE_NAME;
        }

        $scope = $this->schedule?->scopeForName($name);
        if ($scope === null) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, "Unknown backup schedule entry: {$name}"));

            return;
        }

        if ($this->runSlotTaken()) {
            $this->replyToCommand(CommandReplyDTO::error(
                $data->correlationId,
                "Backup busy: {$this->currentBackupId}",
            ));

            return;
        }

        $this->startBackup($scope);
        if ($this->currentBackupId === null) {
            // startBackup skipped the launch (backups disabled or the child failed to spawn).
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, 'Backup did not start'));

            return;
        }

        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId, [
            BackupConstants::FIELD_BACKUP_ID => $this->currentBackupId,
            BackupConstants::FIELD_SCOPE => $scope->value,
        ]));
    }

    /**
     * Admits one restore run asked for over the command channel (HIL-274).
     *
     * The operator's entrance to {@see admitRestore()}: it parses the command line's payload,
     * hands it over, and turns the answer into a command reply. That reply is immediate -
     * accepted or refused - because the freeze and the restore outlive any command-channel wait.
     *
     * @param CommandRequestDTO $data Command request carrying the backup id, scope, decision and
     *     optionally the migration level for a schema archive that declares none
     */
    private function handleRestoreRequest(CommandRequestDTO $data): void
    {
        // external-boundary: the payload is the operator's command line and a missing id is rejected below
        $id = (string)($data->payload[BackupConstants::FIELD_BACKUP_ID] ?? '');
        // external-boundary: the payload is the operator's command line and a missing scope is rejected below
        $scope = BackupScope::fromString((string)($data->payload[BackupConstants::FIELD_SCOPE] ?? ''));
        // external-boundary: the payload is the operator's command line and a missing decision is rejected below
        $decision = RestoreEnvDecision::tryFrom((string)($data->payload[BackupConstants::FIELD_DECISION] ?? ''));
        if ($id === '' || $scope === null || $decision === null) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, 'Malformed restore request'));

            return;
        }

        // Optional by design: the CLI omits the key entirely when the operator named no level, and
        // the value it does send was already validated there as an integer of zero or more.
        $migrationIndex = isset($data->payload[BackupConstants::FIELD_MIGRATION_INDEX])
            // external-boundary: the payload is the operator's command line, validated by the CLI preflight
            ? (int)$data->payload[BackupConstants::FIELD_MIGRATION_INDEX]
            : null;

        // No initiator: the requester is a CLI, not a browser connection, so the freeze has no
        // connection to keep alive and the run has nobody to report progress to.
        $refusal = $this->admitRestore($id, $scope, $decision, $migrationIndex, null, null);
        if ($refusal !== null) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $refusal));

            return;
        }

        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId, [
            BackupConstants::FIELD_BACKUP_ID => $id,
        ]));
    }

    /**
     * Admits one restore from the backup page: the second entrance to the CLI's path (HIL-276).
     *
     * The page has already validated the request against its restore gate and acked the
     * client, so what is left here is the part only the live agent knows - whether it is free -
     * plus the same backstops the command channel gets. A malformed payload is dropped with a
     * log rather than answered: the page builds this signal from its own validated row, so a
     * broken one is a framework defect and there is no operator to tell.
     *
     * @param BackupRestoreSignalData $data Restore request carrying the id, scope, verdict and initiator
     */
    private function handleRestoreSignal(BackupRestoreSignalData $data): void
    {
        $scope = BackupScope::fromString($data->scope);
        $decision = RestoreEnvDecision::tryFrom($data->decision);
        if ($data->backupId === '' || $scope === null || $decision === null) {
            $this->logAgentWarning("Ignoring malformed restore request for backup {$data->backupId}");

            return;
        }

        $refusal = $this->admitRestore(
            $data->backupId,
            $scope,
            $decision,
            // The page has no way to name a migration level: there is no restore UI yet (HIL-276),
            // and when there is, an archive that declares none is a refusal it must show rather
            // than a number it may invent.
            null,
            $data->initiatorAcceptKey,
            $data->initiatorUserId,
        );
        if ($refusal !== null) {
            $this->sendRestoreRefusal($data->initiatorAcceptKey, $refusal);
        }
    }

    /**
     * Rechecks the live browser and this agent before the shared operator slot accepts the ask.
     *
     * The session hash on the ask is not trusted on its own: it has to equal the token the
     * connection holds now. A recorded initiator that is missing or is another agent is a domain
     * refusal, and {@see beginProtectedModeRestoreControl()} is not called.
     *
     * @param MaintenanceRestoreControlSignalData $ask Server-resolved identity and tracked reply address
     * @throws InvalidArgumentException When an immediate outcome cannot be sent
     * @throws InvalidFormatException When the outcome frame cannot be built
     */
    private function handleMaintenanceRestoreControl(MaintenanceRestoreControlSignalData $ask): void
    {
        try {
            $this->assertMaintenanceRestoreControl($ask);
        } catch (WiringRefusal $e) {
            // The waiting gatekeeper receives the wiring failure as an answer, never an admission verdict.
            $this->replyProtectedModeRestoreControl($ask, ActionRefusal::fromThrowable($e), null);

            return;
        } catch (Throwable $e) {
            $this->replyProtectedModeRestoreControl($ask, ActionRefusal::fromThrowable($e), null);

            return;
        }

        $this->beginProtectedModeRestoreControl($ask);
    }

    /**
     * Admits the ask only when the live row still names this browser and this agent.
     *
     * @param MaintenanceRestoreControlSignalData $ask Server-resolved identity and tracked reply address
     * @throws TableActionException When the live session, the row or the recorded initiator does not admit the ask
     * @throws PageUnauthorizedException When the connection has no account
     * @throws PageAccountFrozenException When the person is frozen
     * @throws PageForbiddenException When the connection is not an administrator
     * @throws ActionViewModeException When the connection may only look
     * @throws HilosException When the administrator lookup fails
     */
    private function assertMaintenanceRestoreControl(MaintenanceRestoreControlSignalData $ask): void
    {
        PageAccessGate::assertAction(
            AbstractHilosMaintenancePage::class,
            $ask->acceptKey,
            $ask->action,
        );
        $sessionToken = Hilos::$rt?->sessionConnectionsSource()?->get($ask->acceptKey)?->sessionToken;
        if (
            $sessionToken === null || $sessionToken === ''
            || !hash_equals($ask->sessionHash, StateProtectedModeRuntime::hashSessionToken($sessionToken))
        ) {
            throw new TableActionException('The browser session changed before the restore could be controlled');
        }

        $row = Hilos::$rt?->hilosProtectedModeRuntime;
        if ($row === null) {
            throw new TableActionException('Protected-mode state is unavailable');
        }

        if ($row->isManualMaintenanceWindow()) {
            throw new TableActionException('The current window is manual maintenance');
        }

        if ($row->operation !== self::RESTORE_OPERATION) {
            throw new TableActionException('The current window is not a restore');
        }

        if ($row->phase !== StateProtectedModeRuntime::PHASE_VERIFYING) {
            throw new TableActionException('The current window is not verifying');
        }

        if (!$row->belongsToInitiator($ask->sessionHash)) {
            throw new TableActionException('This browser session did not start the restore');
        }

        if ($row->locksOut($ask->acceptKey, $ask->sessionHash)) {
            throw new TableActionException('This browser session is not admitted to maintenance');
        }

        if (!$this->isProtectedModeOperatorInitiator($row)) {
            throw new TableActionException('This agent did not start the restore');
        }
    }

    /**
     * Parks the freeze-lift while restored logins are still owed and their owner can still answer.
     *
     * @param ProtectedModeDisableSignalData $request Original release conditions
     * @param Closure(ProtectedModeRequestOutcome):void $onOutcome Original outcome recipient
     * @param int $deadlineAtMs Absolute recipient deadline set before the hold
     * @throws InvalidArgumentException When the queued protected-mode release cannot be named
     */
    protected function requestProtectedModeRelease(
        ProtectedModeDisableSignalData $request,
        Closure $onOutcome,
        int $deadlineAtMs,
    ): void {
        if ($this->heldProtectedModeRelease !== null) {
            $onOutcome(new ProtectedModeRequestOutcome(DeliveryOutcome::NotDelivered));
            return;
        }

        if ($this->restoreReleaseGate->holdRelease(
            microtime(true),
            !($this->deferredQueueHandover?->sessionsQueueHasNoOwner() ?? false),
        )) {
            $this->heldProtectedModeRelease = function (?ProtectedModeRequestOutcome $canceled) use ($request, $onOutcome, $deadlineAtMs): void {
                if ($canceled !== null) {
                    $onOutcome($canceled);
                    return;
                }

                try {
                    $this->queueProtectedModeRequest($request, $onOutcome, $deadlineAtMs);
                } catch (InvalidArgumentException $failure) {
                    $this->logAgentWarning($failure->getMessage());
                    $onOutcome(new ProtectedModeRequestOutcome(DeliveryOutcome::NotDelivered));
                }
            };
            return;
        }

        $this->queueProtectedModeRequest($request, $onOutcome, $deadlineAtMs);
    }

    /**
     * Drops any parked freeze-lift and clears the restored login debt when an operator's close refreezes the node.
     */
    protected function withdrawProtectedModeRelease(): void
    {
        $this->restoreReleaseGate->forgetSessionsOwed();
        $release = $this->heldProtectedModeRelease;
        $this->heldProtectedModeRelease = null;
        $release?->__invoke(new ProtectedModeRequestOutcome(DeliveryOutcome::NotDelivered));
    }

    /**
     * Sends a parked freeze-lift once the restored logins have been answered for, or the wait has run out.
     *
     * @throws InvalidArgumentException When the queued protected-mode release cannot be named
     */
    private function releaseProtectedModeIfDue(): void
    {
        if (!$this->restoreReleaseGate->releaseDue(microtime(true))) {
            return;
        }
        $release = $this->heldProtectedModeRelease;
        $this->heldProtectedModeRelease = null;
        $release?->__invoke(null);
    }

    /**
     * Admits one restore run: parks it pending and asks the cluster to freeze.
     *
     * The single admission both entrances go through, so the CLI and the page cannot drift into
     * two sets of preconditions. It answers rather than replies - the caller owns the channel the
     * refusal travels on, a command reply for the CLI and an addressed action error for the page -
     * and everything it checks is checked in the same order it always was:
     *
     * - the archive's reach, first of all: an archive another node's disk holds cannot be replayed
     *   from here, and a refusal ahead of the lock leaves no pending restore and asks for no freeze.
     *   Re-checked though the page draws the button dead, because the client is not the source of
     *   truth about what this agent can reach;
     * - the single-flight lock, covering both kinds and both windows: a running child (create or
     *   restore) and a restore still waiting for its freeze each refuse a second admission;
     * - {@see RestoreEnvDecision::REFUSE} as a backstop. The matrix is authoritative where the
     *   request was validated (the CLI preflight, or the page's gate), and only the plainly
     *   un-actable verdict is re-checked here;
     * - every env value the run will need, read HERE, where a failure can still be an answer: the
     *   ready relay and the frozen node are no place for a first read of a key a project catalog
     *   may not carry.
     *
     * On accept the restore runtime row starts in {@see RestorePhase::PENDING} and the child is
     * spawned only once the freeze is ready ({@see handleRestoreFreezeOutcome()}); the freeze and the
     * restore both outlive any reply window, which is why acceptance is answered immediately and
     * the outcome is not.
     *
     * @param string $id Backup id to restore
     * @param BackupScope $scope Scope the archive was captured under
     * @param RestoreEnvDecision $decision Recorded ENV guard verdict for this archive/target pair
     * @param ?int $migrationIndex Migration level the operator named for a schema archive that
     *     declares none, or null when they named none
     * @param ?string $initiator Accept key of the connection that asked, or null when unattended
     * @param ?int $initiatorUserId User id behind that connection, or null when unattended
     * @return ?string Refusal reason, or null when the restore was admitted
     */
    private function admitRestore(
        string $id,
        BackupScope $scope,
        RestoreEnvDecision $decision,
        ?int $migrationIndex,
        ?string $initiator,
        ?int $initiatorUserId,
    ): ?string {
        $holder = $this->unreachableHolder($id);
        if ($holder !== null) {
            return "Backup {$id} is stored on node {$holder} and cannot be reached from here";
        }
        if ($this->runSlotTaken() || $this->restoreEngaged()) {
            $busyId = $this->currentBackupId ?? $this->pendingRestoreId;

            return "Backup subsystem busy: {$busyId}";
        }
        if ($decision === RestoreEnvDecision::REFUSE) {
            return 'Restore refused by the environment guard';
        }

        try {
            $missing = self::missingCreateConfig(
                Hilos::$env[EnvConstants::BACKUP_DIR]->string(),
                Hilos::$env[EnvConstants::BACKUP_CLI_ENTRY]->string(),
            );
            $timeoutSeconds = (float)Hilos::$env[EnvConstants::BACKUP_RESTORE_TIMEOUT]->int();
        } catch (EnvException $e) {
            return 'Cannot restore: ' . $e->getMessage();
        }
        if ($missing !== []) {
            return 'Cannot restore: missing configuration (' . implode(', ', $missing) . ')';
        }

        $attemptId = RandomHelper::hex(self::RESTORE_FREEZE_ATTEMPT_BYTES);
        $this->restoreView()?->actions->markRunning($id, $scope, $this->restoreEstimate($id, $scope));
        $this->visitRestore = null;
        $this->unstartedVisitAttempt = null;
        $this->visitRestoreResult = VisitRestoreResult::Unknown;
        $this->pendingRestoreId = $id;
        $this->pendingRestoreFreezeAttemptId = $attemptId;
        $this->pendingRestoreScope = $scope;
        $this->pendingRestoreDecision = $decision;
        $this->pendingRestoreMigrationIndex = $migrationIndex;
        $this->pendingRestoreTimeout = $timeoutSeconds;
        $this->pendingRestoreSince = microtime(true);
        $this->pendingRestoreInitiator = $initiator;
        $this->pendingRestoreInitiatorSessionTokenHash = $this->resolveInitiatorSessionTokenHash($initiator);
        $this->pendingRestoreInitiatorIdentities = $this->captureInitiatorIdentities($initiatorUserId);
        $histories = $this->historiesView();
        $history = $histories === null ? null : $histories[$id];
        $this->pendingRestoreJournalArchiveOmissions = $history?->scope === $scope->value ? $history->journalArchiveOmissions : [];
        $this->reportRestoreProgress();
        $this->withdrawProtectedModeRelease();
        $onOutcome = fn (ProtectedModeRequestOutcome $outcome) => $this->handleRestoreFreezeOutcome($attemptId, $outcome);
        if ($initiator === null) {
            // Empty accept key: the initiator is a CLI, not a browser connection, so the freeze
            // has no connection to keep alive on its behalf and no session to recognize either.
            $this->requestProtectedModeEnable(self::RESTORE_OPERATION, '', null, freezeAttemptId: $attemptId, onOutcome: $onOutcome);
        } else {
            // The browser that asked stays inside through the freeze - protected mode lets its
            // accept key AND its session through - because it is the one being shown the operation.
            // The session is the half that survives the reload the operator is bound to press.
            $this->requestProtectedModeEnable(
                self::RESTORE_OPERATION,
                $initiator,
                $this->pendingRestoreInitiatorSessionTokenHash,
                freezeAttemptId: $attemptId,
                onOutcome: $onOutcome,
            );
        }
        $this->logAgentInfo("Restore accepted: {$id} (scope={$scope->value}); requesting protected mode");

        return null;
    }

    /**
     * Tells the connection that asked for a restore that the agent turned it away.
     *
     * The page accepted the action and acked it, so a refusal decided here has no reply to ride
     * back on: it goes as an addressed, uncorrelated action error the client keeps as that
     * action's latest failure - the same device a failed create uses
     * ({@see sendFailureNotice()}), under this action's own name so the button that sent it is
     * the one that shows it. A CLI restore has no initiator and is answered by its command reply
     * instead.
     *
     * @param ?string $initiator Connection to tell, or null when the request came from a CLI
     * @param string $reason Why the run was refused, shown as it is
     */
    private function sendRestoreRefusal(?string $initiator, string $reason): void
    {
        if ($initiator === null) {
            return;
        }

        $this->sendToUser(
            SignalConstants::ACTION_ERROR,
            $initiator,
            new PageActionErrorSignalData(HilosSignalConstants::BACKUP_RESTORE, $reason),
        );
    }

    /**
     * Reports that the restore moved, to both parties that are waiting to hear it.
     *
     * Called at every point where the restore's runtime row changes, and it tells two different
     * audiences one fact:
     *
     * - the freeze's progress mark, so the watchdog watching this node can tell an operation that
     *   is legitimately long from one that hung (HIL-482). Sent first and unconditionally, because
     *   the run that most needs a watchdog is the unattended one the branch below returns on;
     * - the BROWSER that asked for the run, not the socket it asked from. The node is frozen while
     *   a restore runs: the page's own agent is stopped, so its table produces no deltas, and this
     *   addressed frame is the only thing moving on the initiator's screen. It carries the snapshot
     *   the CLI monitor is answered with, so the two views of one run cannot disagree. Addressed to
     *   the session because the operator reloads that screen and opens second tabs, and each of
     *   those is a socket this agent has never heard of - the registry that would name them is
     *   written by an agent the freeze has stopped (HIL-655).
     *
     * An unattended run (CLI, schedule) has no initiator and quietly sends nothing there, exactly
     * as {@see sendFailureNotice()} does - its progress is read from the row instead. A run whose
     * session could not be read at admission falls back to the accept key, which is what this did
     * for every run before sessions were addressable.
     *
     * @throws InvalidArgumentException When the progress mark cannot be named
     */
    private function reportRestoreProgress(): void
    {
        $this->reportProtectedModeProgress();

        $initiator = $this->pendingRestoreInitiator;
        if ($initiator === null) {
            return;
        }

        $view = $this->restoreView();
        if ($view === null) {
            return;
        }

        $this->sendRestoreProgress($view, $initiator, $this->pendingRestoreInitiatorSessionTokenHash);
    }

    /**
     * @param RestoreRuntime $view Applied status of the restore being reported
     * @param string $initiator Original accept key, used when there is no session hash
     * @param ?string $sessionTokenHash Original browser session
     * @throws InvalidArgumentException When the progress signal cannot be named
     */
    private function sendRestoreProgress(RestoreRuntime $view, string $initiator, ?string $sessionTokenHash): void
    {
        $progress = BackupRestoreProgressSignalData::fromRuntime($view);
        if ($sessionTokenHash === null) {
            // Nothing with a session asked, or its token could not be read at admission (the warning
            // is already in the log): the one socket that asked is all there is to answer.
            $this->sendToUser(HilosSignalConstants::BACKUP_RESTORE_PROGRESS, $initiator, $progress);

            return;
        }

        $this->sendToSession(HilosSignalConstants::BACKUP_RESTORE_PROGRESS, $sessionTokenHash, $progress);
    }

    /**
     * Replies with the restore runtime row's snapshot for the CLI monitor.
     *
     * @param CommandRequestDTO $data Command request (no payload fields consumed)
     */
    private function handleRestoreStatus(CommandRequestDTO $data): void
    {
        $view = $this->restoreView();
        if ($view === null) {
            $this->replyToCommand(CommandReplyDTO::error(
                $data->correlationId,
                'Restore runtime row is not mounted',
            ));

            return;
        }

        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId, $view->toArray()));
    }

    /**
     * Handles the list-page actions routed from the backup page (HIL-333).
     *
     * The page validates each request synchronously and acks the client; this owns the
     * storage mutation: create funnels through the guarded {@see startBackup()} (with an
     * in-memory pending slot when busy), delete through the shared delete path, set-keep
     * through an atomic sidecar rewrite plus an index re-mirror, restore through the same
     * admission the `backup:restore` CLI goes through ({@see admitRestore()}).
     *
     * The two receipts are not page actions: a library answers for a batch of what a restore left
     * (HIL-846), the holder closes that batch, and the session receipt pays the freeze-lift debt
     * this agent is holding ({@see RestoreReleaseGate}).
     *
     * Neither is the archive owner's answer about the journal snapshot of a full copy (HIL-2393):
     * it is only recorded for the attempt that waits on it, and the tick acts on it.
     *
     * @param AgentSignalData $data Wrapped agent-signal payload
     * @param string $sender Sender in full - source, then agent type, then index, as {@see SignalSource::describe()} spells it (unused)
     * @param string $name Routed agent-signal name
     * @throws AgentUnknownSignalException When the signal name is not one this agent declares
     * @throws InvalidAgentSignalPayloadException When the payload is not the one its name promises
     * @throws EnvException When a backup env value is missing or cannot be read as its type
     * @throws ClusterConfigurationException When the restore request cannot read the cluster layout
     * @throws FramePopOrderException When a stamped index rescan leaves the execution frame stack imbalanced
     * @throws InvalidArgumentException When the failure notice to the initiator or the parked freeze-lift cannot be named
     * @throws InvalidFormatException When a restore-control outcome frame cannot be built
     * @throws DatabaseException When reading the initiator's session fails
     * @throws LogicException When the sessions collection class constants are not configured
     */
    public function onSignalAgent(AgentSignalData $data, string $sender, string $name): void
    {
        switch ($name) {
            case HilosSignalConstants::BACKUP_AGENT_CREATE:
                $create = $data->data;
                if (!$create instanceof BackupCreateSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, BackupCreateSignalData::class, $create);
                }

                $this->handleCreateRequest($create);

                return;

            case HilosSignalConstants::BACKUP_AGENT_DELETE:
                $delete = $data->data;
                if (!$delete instanceof BackupDeleteSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, BackupDeleteSignalData::class, $delete);
                }

                $this->handleDeleteRequest($delete);

                return;

            case HilosSignalConstants::BACKUP_AGENT_SET_KEEP:
                $keep = $data->data;
                if (!$keep instanceof BackupSetKeepSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, BackupSetKeepSignalData::class, $keep);
                }

                $this->handleSetKeepRequest($keep);

                return;

            case HilosSignalConstants::BACKUP_AGENT_RESTORE:
                $restore = $data->data;
                if (!$restore instanceof BackupRestoreSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, BackupRestoreSignalData::class, $restore);
                }

                $this->handleRestoreSignal($restore);

                return;

            case HilosSignalConstants::BACKUP_AGENT_VISIT_CHECK:
                $check = $data->data;
                if (!$check instanceof BackupVisitCheckSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, BackupVisitCheckSignalData::class, $check);
                }

                $this->sendToAgent(HilosSignalConstants::ANALYTICS_VISITS_RESTORE_CHECKED, new AnalyticsVisitsRestoreCheckedSignalData(
                    $check->claimId,
                    $check->restore,
                    $check->restore->equals($this->visitRestore) ? $this->visitRestoreResult : VisitRestoreResult::Unknown,
                ));

                return;

            case HilosSignalConstants::MAINTENANCE_AGENT_RESTORE_CONTROL:
                $control = $data->data;
                if (!$control instanceof MaintenanceRestoreControlSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, MaintenanceRestoreControlSignalData::class, $control);
                }

                $this->handleMaintenanceRestoreControl($control);

                return;

            case HilosSignalConstants::BACKUP_AGENT_SESSIONS_CARRIED:
                $sessions = $data->data;
                if (!$sessions instanceof DeferredSessionsCarriedSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, DeferredSessionsCarriedSignalData::class, $sessions);
                }

                $this->deferredQueueHandover?->onSessionsCarried($sessions);
                $this->restoreReleaseGate->noteSessionsCarriedOver(
                    $sessions->carried,
                    $sessions->dropped,
                    $sessions->kept,
                );
                $this->releaseProtectedModeIfDue();

                return;

            case HilosSignalConstants::BACKUP_AGENT_NOTICES_SENT:
                $notices = $data->data;
                if (!$notices instanceof DeferredNoticesSentSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, DeferredNoticesSentSignalData::class, $notices);
                }

                $this->deferredQueueHandover?->onNoticesSent($notices);

                return;

            case HilosSignalConstants::BACKUP_AGENT_JOURNAL_SNAPSHOT_PREPARED:
                $prepared = $data->data;
                if (!$prepared instanceof BackupJournalSnapshotPreparedSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, BackupJournalSnapshotPreparedSignalData::class, $prepared);
                }

                $this->noteJournalSnapshotAnswer($prepared);

                return;

            default:
                throw new AgentUnknownSignalException($name);
        }
    }

    /**
     * Sends one batch of what a restore left to the library that owns it, as any agent-to-agent frame.
     *
     * The port {@see DeferredQueueHandover} sends through: routed by name, and carried to another
     * node when the library is placed there - which is the whole reason the batch travels as a
     * frame rather than being read off this agent's disk.
     *
     * @param string $signalName Hand-over signal name
     * @param SignalDataInterface $data The batch, as the library reads it
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function handOverDeferredQueue(string $signalName, SignalDataInterface $data): void
    {
        $this->sendToAgent($signalName, $data);
    }

    /**
     * Records the archive owner's answer for the attempt that waits on it, and nothing else.
     *
     * An answer is taken only when it names the request this agent is waiting on and the copy in
     * flight. Every other one is logged and dropped: no attempt waits (the answer came after the
     * wait timed out, or after the attempt already ended), it names an earlier request, or it
     * repeats one already taken. A delivered answer is not a snapshot either way: the child still
     * takes the archive boundary and checks the batches itself.
     *
     * @param BackupJournalSnapshotPreparedSignalData $answer Owner's answer naming the attempt it answers
     */
    private function noteJournalSnapshotAnswer(BackupJournalSnapshotPreparedSignalData $answer): void
    {
        if (
            $this->journalSnapshotRequestId === null
            || $answer->requestId !== $this->journalSnapshotRequestId
            || $answer->backupId !== $this->currentBackupId
        ) {
            $this->logAgentWarning(
                "Ignoring journal snapshot answer {$answer->requestId} for backup {$answer->backupId}: no attempt waits for it",
            );

            return;
        }
        if ($this->journalSnapshotAnswer !== null) {
            $this->logAgentWarning("Ignoring a repeated journal snapshot answer {$answer->requestId} for backup {$answer->backupId}");

            return;
        }

        $this->journalSnapshotAnswer = $answer;
    }

    /**
     * Runs a manual create now, or coalesces it into the single pending slot when busy.
     *
     * @param BackupCreateSignalData $data Create request carrying the scope value
     * @throws FramePopOrderException When a stamped index rescan leaves the execution frame stack imbalanced
     */
    private function handleCreateRequest(BackupCreateSignalData $data): void
    {
        $scope = BackupScope::fromString($data->scope);
        if ($scope === null) {
            $this->logAgentWarning("Ignoring backup create for unknown scope: {$data->scope}");

            return;
        }

        if ($this->runSlotTaken() || $this->restoreEngaged()) {
            // Coalesce: the newest manual request wins the single pending slot. The current
            // run drains it in finishRun(); an intervening cron overlap still just skips.
            // A restore counts as busy for its whole length, not just while its child is alive:
            // it is engaged before the freeze and still engaged after the child exits, waiting
            // out the re-hydrate barrier (HIL-436). Without that half a request landing in those
            // windows would fall through to startBackup, be turned away by its restore guard and
            // be lost, instead of running the moment the restore lets go.
            $this->pendingScope = $scope;
            $this->pendingInitiator = $data->initiatorAcceptKey;
            $this->pendingInitiatorRequestId = $data->initiatorRequestId;
            $this->logAgentInfo("Backup busy; queued pending create (scope={$scope->value})");

            return;
        }

        $this->startBackup($scope, $data->initiatorAcceptKey, $data->initiatorRequestId);
    }

    /**
     * Deletes one stored backup through the shared delete path and drops its index row.
     *
     * Re-guards the run in flight (never delete the archive a child is still writing) and an
     * archive another node's disk holds, and treats an already-removed backup as an idempotent
     * no-op.
     *
     * A delete that belongs to a bulk run is answered, whichever way it ended: the run waits on a
     * verdict for every row, and a row left without one would be reported late and in the
     * framework's words instead of this agent's. A single-row delete carries no run and is
     * answered by its index row leaving the table, as before.
     *
     * @param BackupDeleteSignalData $data Delete request carrying the backup id
     * @throws InvalidArgumentException When the answer to a bulk run cannot be named
     */
    private function handleDeleteRequest(BackupDeleteSignalData $data): void
    {
        $id = $data->backupId;
        if ($id === '') {
            return;
        }
        if ($id === $this->currentBackupId) {
            $this->logAgentWarning("Ignoring delete of in-progress backup {$id}");
            $this->answerBulkDelete($data, BackupDeleteDoneSignalData::REASON_BEING_TAKEN);

            return;
        }
        $holder = $this->unreachableHolder($id);
        if ($holder !== null) {
            $this->logAgentWarning("Ignoring delete of backup {$id} stored on node {$holder}");
            $this->answerBulkDelete($data, BackupDeleteDoneSignalData::REASON_OUT_OF_REACH);

            return;
        }

        $histories = $this->historiesView();
        $row = $histories === null ? null : $histories[$id];
        if ($histories === null || $row === null) {
            $this->logAgentInfo("Backup {$id} already deleted; no-op");
            $this->answerBulkDelete($data, BackupDeleteDoneSignalData::REASON_GONE);

            return;
        }

        try {
            $recorded = new BackupPruner()->deleteStored(
                $row,
                Hilos::$env[EnvConstants::BACKUP_DIR]->string(),
            );
            // Stamp the requester as the origin of the index write so its own row
            // removal applies at once while other tabs keep the pending gate.
            ExecutionContext::withOrigin(
                $data->initiatorAcceptKey,
                null,
                fn () => $histories->actions->forget($id),
            );
            // Markers on disk are the debt; the attempt stamps are dropped so the pass
            // is planned on the next tick rather than after the retry interval.
            $this->armMirrorPass();
            $this->logAgentInfo("Backup deleted: {$id}");
            if (!$recorded) {
                $this->logAgentWarning(
                    "Backup {$id} deleted locally but the receiver still holds a copy: "
                    . 'the deletion marker could not be written',
                );
            }
        } catch (Throwable $e) {
            $this->logAgentError("Failed to delete backup {$id}: " . $e->getMessage());
            $this->answerBulkDelete($data, BackupDeleteDoneSignalData::REASON_FAILED);

            return;
        }
        $this->answerBulkDelete($data, null);
    }

    /**
     * Tells the page how one delete of a bulk run ended, or says nothing to a single-row delete.
     *
     * @param BackupDeleteSignalData $data Delete request, carrying the run's key when it belongs to one
     * @param ?string $reason Why the copy was left alone, or null when it was deleted
     * @throws InvalidArgumentException When the answer cannot be named
     */
    private function answerBulkDelete(BackupDeleteSignalData $data, ?string $reason): void
    {
        if ($data->progressKey === null) {
            return;
        }

        $this->sendToAgent(
            HilosSignalConstants::HILOS_BACKUP_DELETE_DONE,
            new BackupDeleteDoneSignalData($data->backupId, $data->progressKey, $reason),
        );
    }

    /**
     * Sets a stored backup's keep pin: rewrites the sidecar (truth) and re-mirrors the index.
     *
     * Only a successful, completed backup this node's disk holds can be pinned; the in-progress,
     * out-of-reach and non-success cases are re-guarded here as well as on the page.
     *
     * @param BackupSetKeepSignalData $data Set-keep request carrying the id and desired pin
     */
    private function handleSetKeepRequest(BackupSetKeepSignalData $data): void
    {
        $id = $data->backupId;
        if ($id === '') {
            return;
        }
        if ($id === $this->currentBackupId) {
            $this->logAgentWarning("Ignoring keep toggle of in-progress backup {$id}");

            return;
        }
        $holder = $this->unreachableHolder($id);
        if ($holder !== null) {
            $this->logAgentWarning("Ignoring keep toggle of backup {$id} stored on node {$holder}");

            return;
        }

        $histories = $this->historiesView();
        if ($histories === null) {
            return;
        }

        $row = $histories[$id];
        if ($row === null) {
            $this->logAgentInfo("Backup {$id} not found; keep toggle no-op");

            return;
        }
        if (BackupStatus::fromString($row->status) !== BackupStatus::SUCCESS) {
            $this->logAgentWarning("Ignoring keep toggle of non-success backup {$id}");

            return;
        }

        try {
            new BackupCreator()->setStoredKeep($row, Hilos::$env[EnvConstants::BACKUP_DIR]->string(), $data->keep);
            // Re-mirror the index from the rewritten sidecar (files=truth): the cleared +
            // recreated rows carry the new keep pin to every reader over RT sync. Stamp the
            // requester as the origin so its own row update applies at once, other tabs gate.
            ExecutionContext::withOrigin($data->initiatorAcceptKey, null, fn () => $this->refreshHistory());
            $this->logAgentInfo("Backup keep set: {$id} keep=" . ($data->keep ? 'true' : 'false'));
        } catch (Throwable $e) {
            $this->logAgentError("Failed to set keep on backup {$id}: " . $e->getMessage());
        }
    }

    /** Receives the legacy enable hook for the test driver. */
    public function onProtectedModeReady(): void
    {
        $this->onProtectedModeTestReady();
    }

    /**
     * Receives the legacy refusal hook for the test driver.
     *
     * @param string $reason Human-readable operator-facing refusal reason
     */
    public function onProtectedModeRefused(string $reason): void
    {
        if ($this->protectedModeTestCorrelationId === null) {
            $this->logAgentWarning("Protected mode refused ('{$reason}') with no test driver waiting");

            return;
        }

        $this->onProtectedModeTestRefused($reason);
    }

    /**
     * Admits the child only on the matching live attempt's confirmed readiness.
     *
     * @param string $attemptId Attempt bound to the exact enable continuation
     * @param ProtectedModeRequestOutcome $outcome Terminal outcome of that enable request
     * @throws FramePopOrderException When a stamped index rescan leaves the execution frame stack imbalanced
     * @throws HilosException When the restore row, local freeze or its progress cannot be handled
     * @throws InvalidArgumentException When a restore progress signal cannot be named
     */
    private function handleRestoreFreezeOutcome(string $attemptId, ProtectedModeRequestOutcome $outcome): void
    {
        if ($this->pendingRestoreFreezeAttemptId !== $attemptId || $this->runKind === BackupRunKind::RESTORE) {
            return;
        }

        if ($outcome->outcome !== DeliveryOutcome::Done) {
            $this->finishUnstartedRestore(
                ProtectedModeRefusalCopy::forOutcome($outcome),
                observeFreeze: $outcome->outcome === DeliveryOutcome::Unknown,
            );

            return;
        }

        $this->expireStalePendingRestore();
        if ($this->pendingRestoreFreezeAttemptId !== $attemptId) {
            return;
        }

        $freeze = $this->observedRestoreFreeze();
        if ($freeze?->phase !== StateProtectedModeRuntime::PHASE_ACTIVE
            || $freeze->freezeAttemptId !== $attemptId || $freeze->freezeId !== $outcome->freezeId) {
            $this->finishUnstartedRestore('The ready freeze no longer matches this restore. Check the current maintenance state.');

            return;
        }

        $this->visitRestore = new VisitRestore($attemptId, $outcome->freezeId);
        $this->startRestoreImport();
    }

    /**
     * Photographs the live sessions while the old database is still mounted and starts the child.
     *
     * The worker has already queued the verifier circle photograph for this ready outcome.
     *
     * @throws FramePopOrderException When a stamped index rescan leaves the execution frame stack imbalanced
     * @throws HilosException When updating the restore row or finalizing a failed launch fails
     * @throws InvalidArgumentException When a restore progress signal cannot be named
     */
    private function startRestoreImport(): void
    {
        $id = $this->pendingRestoreId;
        $scope = $this->pendingRestoreScope;
        $decision = $this->pendingRestoreDecision;
        if ($id === null || $scope === null || $decision === null) {
            return;
        }

        try {
            $args = self::buildRestoreChildArgs(
                Hilos::$env[EnvConstants::BACKUP_CLI_ENTRY]->string(),
                $id,
                $scope,
                $decision,
                $this->pendingRestoreMigrationIndex,
            );
        } catch (EnvException $failure) {
            $this->finishUnstartedRestore('Cannot prepare the import. Check the current maintenance state. ' . $failure->getMessage());

            return;
        }

        $this->pendingCarryover = $this->captureSessions();
        $this->expireStalePendingRestore();
        if ($this->pendingRestoreFreezeAttemptId === null) {
            return;
        }
        $this->currentBackupId = $id;
        $this->currentScope = $scope;
        $this->startedAt = microtime(true);
        $this->timeoutSeconds = $this->pendingRestoreTimeout;
        $this->runKind = BackupRunKind::RESTORE;

        try {
            $this->childProcess = new Process(self::PHP_BINARY, $args);
        } catch (CouldNotStartException $failure) {
            $this->finishUnstartedRestore('Cannot start the import. Check the current maintenance state. ' . $failure->getMessage());

            return;
        } catch (Throwable $failure) {
            // The process may already be running when pipe setup fails.
            $this->finishRestore(false, 'failed to spawn child: ' . $failure->getMessage(), databaseTouched: true);

            return;
        }

        $this->pendingRestoreFreezeAttemptId = null;
        $this->restoreView()?->actions->markPhase(RestorePhase::VERIFYING);
        $this->reportRestoreProgress();
        $this->logAgentInfo("Restore {$id} (scope={$scope->value}) started");
    }

    /**
     * Starts one backup unless one is already running (the single-flight lock).
     *
     * Generates the id, marks the runtime running, and spawns the `backup:run` child. Every
     * create trigger funnels here: the agent-mechanism schedule ({@see checkSchedule()}), the
     * daemon-mechanism schedule ({@see onSignalCron()}), the list action (HIL-333), and the
     * manual CLI backup. A second request while a backup runs is skipped and logged, never queued.
     *
     * A copy whose child will take the journal inside the archive window
     * ({@see BackupCreator::takesJournalWindow()}) does not spawn here (HIL-2393). It asks the
     * archive owner to bring the archive to a whole state and waits for the answer; the tick spawns
     * the child on `ready` ({@see pollJournalSnapshotWait()}). The wait is already the accepted
     * attempt: it takes the slot, and the attempt's timeout counts from this acceptance and is not
     * restarted at the spawn, so {@see EnvConstants::BACKUP_TIMEOUT} covers the wait and the child
     * together. So the attempt logs `Backup started` here, the line a copy spawned at once logs
     * after its spawn, and its stage children later log only their stage.
     *
     * Refused before anything is allocated when backups are disabled or a required setting is
     * missing ({@see missingCreateConfig()}), so a misconfigured install never raises a phantom
     * progress bar over a child that cannot work.
     *
     * @param BackupScope $scope What the backup should capture
     * @param ?string $initiatorAcceptKey Connection to tell when the run fails, or null when unattended
     * @param ?string $initiatorRequestId Action the run answers, or null when unattended or untracked
     * @throws EnvException When a backup env value is missing or cannot be read as its type
     * @throws FramePopOrderException When the stamped index rescan leaves the execution frame stack imbalanced
     * @throws InvalidArgumentException When the failure notice to the initiator or the request to the archive owner cannot be named
     * @throws DatabaseException When reading the initiator's session fails
     * @throws LogicException When the sessions collection class constants are not configured
     */
    public function startBackup(
        BackupScope $scope,
        ?string $initiatorAcceptKey = null,
        ?string $initiatorRequestId = null,
    ): void {
        if (!Hilos::$env[EnvConstants::BACKUP_ENABLED]->bool()) {
            $this->logAgentWarning('Backup is disabled; ignoring create request');

            return;
        }

        if ($this->runSlotTaken()) {
            $this->logAgentWarning(
                "Backup already running ({$this->currentBackupId}); skipping new {$scope->value} request",
            );

            return;
        }

        if ($this->restoreEngaged()) {
            // Covers the freeze window too: an accepted restore has no child yet, but the node
            // is about to be frozen for it, and a create spawned now would run into the freeze.
            $this->logAgentWarning(
                "Restore engaged ({$this->pendingRestoreId}); skipping new {$scope->value} request",
            );

            return;
        }

        $root = Hilos::$env[EnvConstants::BACKUP_DIR]->string();
        $cliEntry = Hilos::$env[EnvConstants::BACKUP_CLI_ENTRY]->string();
        $missing = self::missingCreateConfig($root, $cliEntry);
        if ($missing !== []) {
            $this->logAgentError('Cannot start backup: missing configuration (' . implode(', ', $missing) . ')');

            return;
        }

        // A backup must not fill the disk it protects. Prune first so space freed by rotation counts
        // toward this run (rotation ran only after a successful run before, a deadlock when the disk
        // was already full), then refuse up front a run that will not fit. A refusal is recorded like
        // a failure below and spawns no child. Prune is swallow-and-log; the gate never crashes the
        // tick (an unmeasurable filesystem or an unreadable policy proceeds).
        $this->pruneHistory();
        if (!$this->admitBySpace($scope, $root, $initiatorAcceptKey)) {
            return;
        }

        $id = self::generateBackupId(new DateTimeImmutable());
        $this->currentBackupId = $id;
        $this->currentScope = $scope;
        $this->currentInitiator = $initiatorAcceptKey;
        $this->currentInitiatorRequestId = $initiatorRequestId;
        $this->currentInitiatorSessionTokenHash = $this->resolveInitiatorSessionTokenHash($initiatorAcceptKey);
        $this->currentInitiatorUserId = $this->resolveUserAtKeyboard($initiatorAcceptKey);
        $this->startedAt = microtime(true);
        $this->timeoutSeconds = (float)Hilos::$env[EnvConstants::BACKUP_TIMEOUT]->int();
        $this->runKind = BackupRunKind::CREATE;
        $this->markRuntimeRunning($id, $scope, BackupEstimator::createSeconds($this->indexRows(), $scope));

        if (BackupCreator::takesJournalWindow($scope)) {
            $this->journalSnapshotRequestId = RandomHelper::hex(self::JOURNAL_SNAPSHOT_REQUEST_BYTES);
            $this->askArchiveOwner($this->journalSnapshotRequestId, $id);
            $this->logAgentInfo("Backup started: {$id} (scope={$scope->value})");
            $this->logAgentInfo("Backup {$id} is waiting for the change log archive owner");

            return;
        }

        $this->spawnCreateChild($cliEntry, $id, $scope);
    }

    /**
     * Spawns a `backup:run` child of the accepted create attempt.
     *
     * Leaves {@see self::$startedAt} as the acceptance set it, so the timeout of an attempt that
     * waited for the archive owner, or placed archive files between its children, still counts
     * from the acceptance.
     *
     * @param string $cliEntry Absolute path to the CLI entry script hosting `backup:run`
     * @param string $id Backup id of the accepted attempt
     * @param BackupScope $scope Scope of the accepted attempt
     * @param ?BackupRunStage $stage Stage the child runs, or null for the whole copy
     * @throws FramePopOrderException When the stamped index rescan of a failed spawn leaves the execution frame stack imbalanced
     */
    private function spawnCreateChild(string $cliEntry, string $id, BackupScope $scope, ?BackupRunStage $stage = null): void
    {
        $this->childStage = $stage;
        $this->childProgressTail = '';
        try {
            // cwd stays null: the child inherits the worker's project-root cwd, and cli.php
            // resolves its own paths from __DIR__, so no working directory needs threading.
            $this->childProcess = ($this->startCreateProcess)(self::buildChildArgs($cliEntry, $id, $scope, $stage));
        } catch (Throwable $e) {
            // childProcess stayed null (the constructor threw), so finishRun records the
            // failed attempt and clears the lock exactly as it does for a bad exit.
            $this->finishRun(false, 'failed to spawn child: ' . $e->getMessage(), BackupCreationFailure::START_PROCESS);

            return;
        }

        $this->logAgentInfo(
            $stage === null ? "Backup started: {$id} (scope={$scope->value})" : "Backup {$stage->value} started: {$id} (scope={$scope->value})",
        );
    }

    /**
     * Reports which settings the create path needs but does not have.
     *
     * Both are hard preconditions, checked before a run is ever started: an empty
     * `BACKUP_CLI_ENTRY` leaves nothing to spawn, and an empty `BACKUP_DIR` is the documented
     * "storage off" state ({@see EnvConstants::BACKUP_DIR}) under which a child could only die on
     * the missing root - and, worse, its failure could not be recorded either, because the error
     * sidecar goes to that same root. Refusing up front keeps the runtime flag, the id, and the
     * child from ever existing for a run that cannot produce an outcome.
     *
     * Pure (values in, key names out) so the precondition is unit-testable without a live env.
     *
     * @param string $backupDir Configured storage root (`BACKUP_DIR`)
     * @param string $cliEntry Configured child CLI entry (`BACKUP_CLI_ENTRY`)
     * @return list<string> Names of the unconfigured env keys; empty when a backup may start
     */
    public static function missingCreateConfig(string $backupDir, string $cliEntry): array
    {
        $missing = [];
        if ($backupDir === '') {
            $missing[] = EnvConstants::BACKUP_DIR->name;
        }
        if ($cliEntry === '') {
            $missing[] = EnvConstants::BACKUP_CLI_ENTRY->name;
        }

        return $missing;
    }

    /**
     * Decides whether a run may proceed against free space, recording a refusal as a failure.
     *
     * Measures free space, asks the pure {@see BackupSpaceGuard} to admit or refuse, and on a
     * refusal allocates an id and writes an error record ({@see refuseBackup()}) so the run
     * explains itself in the backup list rather than vanishing. Two states never stop a backup,
     * matching the "keep taking backups" bias: a filesystem whose free space cannot be measured,
     * and an unreadable space policy - both are logged and treated as admit. Returns true when the
     * caller should go on to spawn the child.
     *
     * @param BackupScope $scope Scope of the run being decided
     * @param string $root Backup storage root (its filesystem is the one measured)
     * @param ?string $initiator Connection to tell when a refusal is recorded, or null when unattended
     * @return bool True to proceed with the run; false when it was refused and recorded
     */
    private function admitBySpace(BackupScope $scope, string $root, ?string $initiator): bool
    {
        $freeBytes = $this->freeSpaceAt($root);
        if ($freeBytes === false) {
            $this->logAgentError("Cannot measure free space at {$root}; proceeding with backup");

            return true;
        }

        try {
            $decision = new BackupSpaceGuard()->decide(
                $freeBytes,
                $this->indexRows(),
                $scope,
                BackupSpacePolicy::fromEnv(),
            );
        } catch (Throwable $e) {
            $this->logAgentError('Cannot evaluate backup space policy; proceeding with backup: ' . $e->getMessage());

            return true;
        }

        if ($decision->allowed) {
            return true;
        }

        $this->refuseBackup($scope, $initiator, $decision);

        return false;
    }

    /**
     * Records a refused run: allocates an id and writes an error sidecar with the guard's reason.
     *
     * Takes the same recording path a real failure does ({@see recordFailure()}), with a zero
     * duration and no child, so the refusal is a bounded error row that explains itself through the
     * HIL-429 failure-detail modal. A manual initiator still gets the one-line ACTION_ERROR toast.
     *
     * @param BackupScope $scope Scope of the refused run
     * @param ?string $initiator Connection to tell, or null when the run was unattended
     * @param BackupSpaceDecision $decision Refusal verdict carrying the ready-made reason
     */
    private function refuseBackup(BackupScope $scope, ?string $initiator, BackupSpaceDecision $decision): void
    {
        $id = self::generateBackupId(new DateTimeImmutable());
        $reason = $decision->reason ?? BackupCreationFailure::NO_SPACE;
        $this->logAgentError("Backup {$id} refused: {$reason}");
        $this->sendFailureNotice($initiator, $id, $reason);
        $this->recordFailure($id, $scope, 0, $reason);
        // Index the error sidecar just written so the refusal appears in the backup list at once.
        $this->refreshHistory();
    }

    /**
     * Free bytes on the filesystem holding the backup root, or false when it cannot be measured.
     *
     * Walks up to the nearest existing ancestor when the root has not been created yet (a first
     * backup on a fresh install), because `disk_free_space()` needs an existing path. A false
     * result is "cannot measure", which the caller treats as proceed, not stop.
     *
     * @param string $path Backup storage root
     * @return int|false Free bytes, or false when no existing ancestor can be measured
     */
    private function freeSpaceAt(string $path): int|false
    {
        $dir = $path;
        while ($dir !== '' && !is_dir($dir)) {
            $parent = dirname($dir);
            if ($parent === $dir) {
                break;
            }
            $dir = $parent;
        }

        if ($dir === '' || !is_dir($dir)) {
            return false;
        }

        // warning-suppressed: false means "not measured" and the caller keeps the backup going
        $free = @disk_free_space($dir);

        return $free === false ? false : (int)$free;
    }

    /**
     * Builds the backup id from a timestamp: the sortable `YYYY-MM-DD_HH-mm-ss` stem.
     *
     * Takes the instant as an argument (rather than reading the clock) so it stays pure and
     * unit-testable without mocking global time.
     *
     * @param DateTimeImmutable $now Moment the backup is started
     * @return string Filesystem-safe backup id
     */
    public static function generateBackupId(DateTimeImmutable $now): string
    {
        return $now->format('Y-m-d_H-i-s');
    }

    /**
     * Builds the child argv `[<cli>, backup:run, <id>, --scope=<scope>]`, with `--stage=<stage>` for a staged child.
     *
     * The command name and options come from {@see BackupConstants} so this argv and the
     * project child command that parses it cannot drift apart.
     *
     * @param string $cliEntry Absolute path to the CLI entry script hosting `backup:run`
     * @param string $id Backup id
     * @param BackupScope $scope Backup scope
     * @param ?BackupRunStage $stage Stage of a full copy with the journal's archive window, or null for the whole copy
     * @return list<string> Child process argv (after the php binary)
     */
    public static function buildChildArgs(string $cliEntry, string $id, BackupScope $scope, ?BackupRunStage $stage = null): array
    {
        $args = [
            $cliEntry,
            BackupConstants::RUN_COMMAND,
            $id,
            '--' . BackupConstants::SCOPE_OPTION . '=' . $scope->value,
        ];
        if ($stage !== null) {
            $args[] = '--' . BackupConstants::STAGE_OPTION . '=' . $stage->value;
        }

        return $args;
    }

    /**
     * Polls the in-flight child: finalizes it on exit and kills it on timeout.
     *
     * The work here stays tiny per the onTick rule — a status poll plus, only at the very
     * end of a run, a storage rescan; the heavy dump or import lives in the spawned child.
     * The timeout budget was captured at spawn from the kind's own env key, so one poll
     * serves both kinds; only the finish routes by {@see BackupRunKind}.
     *
     * A create that waits for the archive owner has no child yet and is polled for that wait
     * first ({@see pollJournalSnapshotWait()}); one that places its archive files between its two
     * children has none either and is polled for the placing ({@see pollPlacement()}). A dump child
     * that exits cleanly starts the placing instead of finishing the run.
     *
     * @throws InvalidArgumentException When the progress mark cannot be named
     * @throws RtActionsCollectionNameNullException When the row's collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this agent is not the row's truth source
     * @throws EnvException When the child of an attempt the archive owner let go cannot find its CLI entry
     * @throws FramePopOrderException When the stamped index rescan of a failed attempt leaves the execution frame stack imbalanced
     * @throws FailedToGetStatusException When the child cannot be observed
     * @throws FailedToReadStdOutException When the child's stdout cannot be read
     * @throws FailedToSetStdErrException When the child's stderr cannot be read
     * @throws FailedToWriteStdInException When the child's stdin cannot be flushed
     * @throws FailedToTerminateProcessException When the child cannot be stopped
     * @throws FailedToClosePipeException When the child's pipes cannot be closed
     * @throws EventLoopException When the child's stdin watch cannot be installed
     */
    private function pollRunningBackup(): void
    {
        if ($this->journalSnapshotRequestId !== null) {
            $this->pollJournalSnapshotWait();

            return;
        }

        if ($this->placer !== null) {
            $this->pollPlacement();

            return;
        }

        $child = $this->childProcess;
        if ($child === null) {
            $this->expireStalePendingRestore();

            return;
        }

        $child->tick();
        // Reap a child that exited since tick() so its final stdout reaches the run before completion.
        $status = $child->observe();
        $this->consumeChildProgress($child->getStdOut());
        $this->beatRunProgress();

        if ($status[Process::STATUS_RUNNING] && microtime(true) - $this->startedAt >= $this->timeoutSeconds) {
            // Progress handling can straddle the child's exit. Decide whether to stop it from a fresh observation.
            $status = $child->observe();
            if ($status[Process::STATUS_RUNNING]) {
                $child->stopFromStatus($status);
                $child->halt();
                // Once we have asked the child to stop, a restore may have been interrupted while writing.
                $this->finishChild(
                    false,
                    "timed out after {$this->timeoutSeconds}s",
                    null,
                    sprintf(BackupCreationFailure::TIMEOUT, (int)$this->timeoutSeconds),
                );

                return;
            }
            $this->consumeChildProgress($child->getStdOut());
        }

        if ($status[Process::STATUS_RUNNING]) {
            return;
        }

        $exitCode = $child->getExitCode();
        if ($exitCode === 0 && $this->childStage === BackupRunStage::Dump) {
            $this->beginPlacement();
        } elseif ($exitCode === 0) {
            $this->finishChild(true, null, $exitCode);
        } else {
            $this->finishChild(false, 'child exited with code ' . ($exitCode ?? 'unknown'), $exitCode);
        }
    }

    /**
     * Acts on the archive owner's answer for the create that waits on it, asks again, or ends the wait on timeout.
     *
     * The timeout is the attempt's own, counted from its acceptance: an attempt still waiting when
     * it runs out fails, whatever answer is still on its way - the owner did not bring the months
     * moving to or from the archive to rest in time. The owner gives no answer while a month is
     * still settling and the attempt can still wait, so while none has come the attempt asks again,
     * with the same request, every {@see self::JOURNAL_SNAPSHOT_REASK_SECONDS}; too close to the
     * deadline to ask again, the owner names the month `stuck`. `stuck` fails the attempt with the
     * month the owner named; `ready` ends the wait and spawns the dump child, which takes the archive boundary
     * and checks the batches itself. A failed attempt publishes nothing: no child ever ran, so the
     * record it leaves is the error sidecar {@see finishRun()} writes.
     *
     * @throws FramePopOrderException When the stamped index rescan leaves the execution frame stack imbalanced
     * @throws EnvException When the CLI entry of the child cannot be read
     * @throws InvalidArgumentException When the repeated request to the archive owner cannot be named
     */
    private function pollJournalSnapshotWait(): void
    {
        $answer = $this->journalSnapshotAnswer;
        $now = microtime(true);
        if ($now - $this->startedAt >= $this->timeoutSeconds) {
            $this->finishRun(
                false,
                "timed out after {$this->timeoutSeconds}s: the change log archive owner did not bring the months moving"
                    . ' to or from the archive to rest',
                sprintf(BackupCreationFailure::SNAPSHOT_TIMEOUT, (int)$this->timeoutSeconds),
            );

            return;
        }
        if ($answer === null) {
            $requestId = $this->journalSnapshotRequestId;
            $id = $this->currentBackupId;
            if ($requestId !== null && $id !== null && $now - $this->journalSnapshotAskedAt >= self::JOURNAL_SNAPSHOT_REASK_SECONDS) {
                $this->askArchiveOwner($requestId, $id);
            }

            return;
        }

        $this->journalSnapshotRequestId = null;
        $this->journalSnapshotAnswer = null;
        if ($answer->outcome === BackupJournalSnapshotOutcome::Stuck) {
            $reason = sprintf(BackupCreationFailure::STUCK_MONTH, $answer->month);
            $this->finishRun(false, $reason, $reason);

            return;
        }

        // The answer was taken only for the copy in flight, and only a full copy waits for one. It
        // runs in stages: the dump child first, the archive files placed here, the pack child last.
        $this->spawnCreateChild(
            Hilos::$env[EnvConstants::BACKUP_CLI_ENTRY]->string(),
            $answer->backupId,
            BackupScope::FULL,
            BackupRunStage::Dump,
        );
    }

    /**
     * Asks the archive owner to bring the archive to a whole state for the attempt that waits, and notes when.
     *
     * The first request and every repeat take this one path, so a scheduled attempt stamps each of
     * them with its receipt alike, and the owner's handling of each frame releases it.
     *
     * @param string $requestId Request id of the waiting attempt, the same on every repeat
     * @param string $id Backup id of the waiting attempt
     * @throws InvalidArgumentException When the request cannot be named
     */
    private function askArchiveOwner(string $requestId, string $id): void
    {
        $this->sendToAgent(
            HilosSignalConstants::CHANGE_LOG_ARCHIVER_PREPARE_BACKUP,
            new ChangeLogArchiverPrepareBackupSignalData($requestId, $id),
        );
        $this->journalSnapshotAskedAt = microtime(true);
    }

    /**
     * Takes over from a dump child that exited cleanly: reads its dump and starts placing the archive files.
     *
     * The dump child left the work directory and the dump file beside it
     * ({@see BackupCreator::dumpStage()}). A dump that fixed no window has nothing to place and goes
     * straight to the pack child. Otherwise the files must fit before the first one is placed
     * ({@see admitPlacementBySpace()}), and the placing then runs one batch per tick
     * ({@see pollPlacement()}). A dump file that cannot be read fails the attempt.
     *
     * @throws EnvException When the storage root or the CLI entry of the pack child cannot be read
     * @throws FramePopOrderException When the stamped index rescan of a failed attempt leaves the execution frame stack imbalanced
     */
    private function beginPlacement(): void
    {
        $this->childProcess = null;
        $this->childStage = null;
        $id = $this->currentBackupId;
        $scope = $this->currentScope;
        if ($id === null || $scope === null) {
            // finishRun names the broken invariant: a dump child only runs for an attempt in progress.
            $this->finishRun(false, 'the dump child finished with no backup in progress');

            return;
        }

        try {
            $dump = new BackupCreator()->readStagedDump($id, $scope);
        } catch (Throwable $e) {
            $this->finishRun(false, $e->getMessage(), BackupCreationFailure::READ_DUMP);

            return;
        }

        $window = $dump->journalArchive;
        if ($window === null) {
            $this->spawnCreateChild(Hilos::$env[EnvConstants::BACKUP_CLI_ENTRY]->string(), $id, $scope, BackupRunStage::Pack);

            return;
        }
        if (!$this->admitPlacementBySpace($scope, $window)) {
            return;
        }

        try {
            $this->placer = new BackupCreator()->journalArchivePlacer($id, $scope, $window);
        } catch (Throwable $e) {
            $this->finishRun(
                false,
                'cannot place the change log archive into the copy: ' . $e->getMessage(),
                BackupCreationFailure::PREPARE_ARCHIVE,
            );

            return;
        }
        $this->placementDump = $dump;
    }

    /**
     * Decides whether the archive files of the copy fit before they are placed, failing the attempt when they do not.
     *
     * The same measure and the same leniency as {@see admitBySpace()}: a root that cannot be measured
     * and a policy that cannot be read are logged and let the copy go on. A refusal fails the attempt
     * in the words of {@see BackupSpaceGuard::decidePlacement()}, and nothing is published.
     *
     * @param BackupScope $scope Scope of the copy
     * @param BackupJournalArchive $window Batch list whose archived files are about to be placed
     * @return bool True to go on placing; false when the attempt was failed
     * @throws EnvException When the storage root cannot be read
     * @throws FramePopOrderException When the stamped index rescan of the failed attempt leaves the execution frame stack imbalanced
     */
    private function admitPlacementBySpace(BackupScope $scope, BackupJournalArchive $window): bool
    {
        $root = Hilos::$env[EnvConstants::BACKUP_DIR]->string();
        $freeBytes = $this->freeSpaceAt($root);
        if ($freeBytes === false) {
            $this->logAgentError("Cannot measure free space at {$root}; placing the change log archive anyway");

            return true;
        }

        try {
            $decision = new BackupSpaceGuard()->decidePlacement(
                $freeBytes,
                $window->archivedBytes(),
                $scope,
                BackupSpacePolicy::fromEnv(),
            );
        } catch (Throwable $e) {
            $this->logAgentError('Cannot evaluate backup space policy; placing the change log archive anyway: ' . $e->getMessage());

            return true;
        }

        if ($decision->allowed) {
            return true;
        }

        $reason = $decision->reason ?? BackupCreationFailure::NO_PLACEMENT_SPACE;
        $this->finishRun(false, $reason, $reason);

        return false;
    }

    /**
     * Places the next archived batch's file of the copy between its two children, or spawns the pack child once all are placed.
     *
     * One batch per tick, declared as one long operation sized by its file
     * ({@see BackupJournalArchivePlacer::placementSeconds()}), the way the log carrier declares a
     * file it carries. The attempt's timeout counts from its acceptance and is checked on every
     * tick of the placing. The row keeps the dump's phase meanwhile, and its bar keeps beating; the
     * pack child announces the phases after it. A failure of the copy itself fails the attempt, and
     * the record it leaves is the error sidecar {@see finishRun()} writes over a swept attempt.
     *
     * @throws EnvException When the CLI entry of the pack child cannot be read
     * @throws FramePopOrderException When the stamped index rescan of a failed attempt leaves the execution frame stack imbalanced
     * @throws RtActionsCollectionNameNullException When the row's collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this agent is not the row's truth source
     */
    private function pollPlacement(): void
    {
        $placer = $this->placer;
        $dump = $this->placementDump;
        $id = $this->currentBackupId;
        $scope = $this->currentScope;
        if ($placer === null) {
            return;
        }
        if ($dump === null || $id === null || $scope === null) {
            // Let go of the slot first, as beginPlacement lets go of the child: finishRun resets nothing
            // when no backup is in progress. It names the broken invariant: the placing starts with the
            // dump of an attempt in progress.
            $this->placer = null;
            $this->placementDump = null;
            $this->finishRun(false, 'the change log archive is being placed with no dump or no backup in progress');

            return;
        }

        if (microtime(true) - $this->startedAt >= $this->timeoutSeconds) {
            $reason = sprintf(BackupCreationFailure::PLACEMENT_TIMEOUT, (int)$this->timeoutSeconds);
            $this->finishRun(false, $reason, $reason);

            return;
        }
        $this->beatRunProgress();

        $batch = $placer->pendingBatch();
        if ($batch !== null) {
            try {
                $this->longOperation(
                    "place change log archive month {$batch->month} into backup {$id}",
                    BackupJournalArchivePlacer::placementSeconds($batch),
                    static fn () => $placer->placeNext(),
                );
            } catch (Throwable $e) {
                $this->finishRun(false, $e->getMessage(), BackupCreationFailure::PREPARE_ARCHIVE);
            }

            return;
        }

        try {
            new BackupCreator()->writeStagedDump($id, $scope, $dump->withJournalArchiveMeta($placer->meta()));
        } catch (Throwable $e) {
            $this->finishRun(false, $e->getMessage(), BackupCreationFailure::PREPARE_ARCHIVE);

            return;
        }
        $this->placer = null;
        $this->placementDump = null;
        $this->spawnCreateChild(Hilos::$env[EnvConstants::BACKUP_CLI_ENTRY]->string(), $id, $scope, BackupRunStage::Pack);
    }

    /**
     * Drives the off-machine copy: ticks a transfer in flight, or starts the next one.
     *
     * One transfer at a time and never more, so a narrow link is used for the newest restore point
     * rather than shared between everything at once.
     *
     * @throws EnvException When a backup env value is missing or cannot be read as its type
     * @throws ProcessException When the transfer child cannot be polled, read or terminated
     */
    private function pollShipping(): void
    {
        if ($this->shipProcess !== null) {
            $this->tickShipping();

            return;
        }

        $this->startNextShipStep();
    }

    /**
     * Polls the transfer in flight and finishes it when it exits or overruns its timeout.
     *
     * @throws EnvException When the transfer timeout cannot be read
     * @throws ProcessException When the transfer child cannot be polled, read or terminated
     */
    private function tickShipping(): void
    {
        if ($this->shipProcess === null) {
            return;
        }

        $this->shipProcess->tick();

        if ($this->shipProcess->getStatus()[Process::STATUS_RUNNING] === true) {
            $timeout = (float)Hilos::$env[EnvConstants::BACKUP_SHIP_TIMEOUT]->int();
            if (microtime(true) - $this->shipStartedAt >= $timeout) {
                $this->shipProcess->stop();
                $this->shipProcess->halt();
                $this->finishShipStep("timed out after {$timeout}s");
            }

            return;
        }

        $this->finishShipStep($this->exitError($this->shipProcess));
    }

    /**
     * How a finished transfer child failed, read off its exit code and stderr.
     *
     * @param Process $process Transfer child that has stopped running
     * @return ?string Failure detail, or null when it exited cleanly
     * @throws ProcessException When the child's streams cannot be read
     */
    private function exitError(Process $process): ?string
    {
        $exitCode = $process->getExitCode();
        if ($exitCode === 0) {
            return null;
        }

        $stdErr = trim($process->getStdErr());
        if ($stdErr === '') {
            return 'transfer exited with code ' . ($exitCode ?? 'unknown');
        }

        return $stdErr;
    }

    /**
     * Closes out the step that just ended, recording what it means for the backup.
     *
     * A finished archive step spawns its sidecar step straight away rather than going back to the
     * planner: the pair is one publish, and leaving the gap open for a tick would let a rotation
     * or a restart strand an archive on the receiver with no sidecar beside it. A finished
     * encryption step chains into the archive push the same way and for the same reason - the
     * staged ciphertext lives one pass, and a tick's gap is a tick in which nothing is holding it.
     *
     * @param ?string $error Failure detail, or null when the step succeeded
     * @throws EnvException When a backup env value is missing or cannot be read as its type
     * @throws ProcessException When the follow-up transfer child cannot be started
     */
    private function finishShipStep(?string $error): void
    {
        $plan = $this->shipPlan;
        $this->shipProcess = null;
        $this->shipPlan = null;
        $this->shipStartedAt = 0.0;

        if ($plan === null) {
            return;
        }

        // The attempt was stamped when this transfer was spawned, not here: rsync builds its file
        // list at the start, so a delete that lands mid-transfer is NOT in the pass now ending,
        // and a stamp written now would claim otherwise and swallow it.
        if ($plan->step === BackupShipStep::MIRROR) {
            if ($error !== null) {
                // Never fatal, by design: an unreachable receiver must not stop rotation from
                // freeing the disk it protects. Markers stay: the debt is recorded and survives
                // a restart.
                $this->logAgentWarning("Backup mirror of scope {$plan->scope} failed: {$error}");
            } else {
                try {
                    BackupDeletionMarker::clear($plan->localPath, $plan->bases);
                } catch (FsException $e) {
                    $this->logAgentWarning(
                        "Backup mirror of scope {$plan->scope} succeeded but could not drop "
                        . 'deletion markers: ' . $e->getMessage(),
                    );
                }
            }

            return;
        }

        if ($error !== null) {
            // A failed encryption is an ordinary failure of this backup's copy: `age` names the
            // culprit in its own stderr, and the operator's question is the same one either way -
            // the copy did not leave, and here is why.
            $this->discardStagedCiphertext($this->shipStagedPath);
            $this->recordShipOutcome($plan, false, $error, $this->shipEncryption?->fingerprint());

            return;
        }

        if ($plan->step === BackupShipStep::ENCRYPT_ARCHIVE) {
            $this->chainShipStep(new BackupShipPlan(
                BackupShipStep::PUSH_ARCHIVE,
                $plan->backupId,
                $plan->scope,
                $plan->localPath,
            ));

            return;
        }

        if ($plan->step === BackupShipStep::PUSH_ARCHIVE) {
            // Whatever the sidecar half does, the ciphertext has served its one pass: the archive
            // is across, and a retry would encrypt afresh anyway.
            $this->discardStagedCiphertext($this->shipStagedPath);
            $this->chainShipStep(new BackupShipPlanner()->sidecarStep($plan));

            return;
        }

        $this->recordShipOutcome($plan, true, null, $this->shipEncryption?->fingerprint());
    }

    /**
     * Spawns the step that follows a finished one, within the same pass.
     *
     * The chain runs on the snapshot the pass was planned under ({@see self::$shipEncryption})
     * and does not read the recipients file again. A file spoiled mid-pass therefore does not cut
     * a copy already under way: the ciphertext staged under the old reading goes across, the
     * record names the set it was encrypted to, and the next pass reads the file afresh and
     * refuses. Nothing here needs a second reading: the one reading per pass is what keeps the
     * stored archive from leaving in the clear, and the re-reading this chain once did only broke
     * off a copy already under way.
     *
     * @param BackupShipPlan $plan Next step of the pass
     * @throws EnvException When a backup env value is missing or cannot be read as its type
     * @throws ProcessException When the transfer child cannot be started
     */
    private function chainShipStep(BackupShipPlan $plan): void
    {
        $shipper = $this->shipEncryption === null ? null : $this->shipper($this->shipEncryption);
        if ($shipper === null) {
            // The pass ends here, so the ciphertext staged for it has nowhere left to go. Leaving
            // it would leave a full-size copy of the archive under a dotted name the store scan
            // never sees, and the sweep that reclaims one runs only on the next encryption of the
            // same archive - which never comes if the key was removed rather than replaced.
            $this->discardStagedCiphertext($this->shipStagedPath);

            return;
        }

        $this->spawnShipStep($shipper, $plan);
    }

    /**
     * Drops the age stamps of every mirror scope so owed markers leave on the next tick.
     *
     * The markers on disk are the debt; this only clears {@see BackupShipPlanner::MIRROR_ATTEMPT_PREFIX}
     * stamps so a just-written marker is planned immediately instead of waiting out
     * {@see BackupShipPlanner::RETRY_SECONDS}.
     */
    private function armMirrorPass(): void
    {
        foreach (array_keys($this->shipAttemptAt) as $key) {
            if (str_starts_with($key, BackupShipPlanner::MIRROR_ATTEMPT_PREFIX)) {
                unset($this->shipAttemptAt[$key]);
            }
        }
    }

    /**
     * Asks the planner for the next transfer and spawns it, or ends the mirror pass.
     *
     * @throws EnvException When a backup env value is missing or cannot be read as its type
     * @throws ProcessException When the transfer child cannot be started
     */
    private function startNextShipStep(): void
    {
        $root = Hilos::$env[EnvConstants::BACKUP_DIR]->string();
        if ($root === '') {
            return;
        }

        // The one reading of the recipients file this pass makes: the driver, the plan and every
        // step of the chain answer from it, so a file rewritten between two steps of one copy
        // cannot make the pass a mixture of both readings.
        $encryption = BackupShipEncryption::fromEnv();
        $shipper = $this->shipper($encryption);
        if ($shipper === null) {
            return;
        }

        $this->shipEncryption = $encryption;
        $this->shipStagedPath = null;

        $plan = new BackupShipPlanner()->plan(
            $this->indexRows(),
            $root,
            $this->shipAttemptAt,
            microtime(true),
            $encryption,
        );

        if ($plan === null) {
            return;
        }

        $this->spawnShipStep($shipper, $plan);
    }

    /**
     * Spawns one step of the pass and takes the slot.
     *
     * The encryptor and the archive the push sends both come from the pass's snapshot
     * ({@see self::$shipEncryption}), never from a fresh reading of the recipients file.
     *
     * @param BackupShipperInterface $shipper Driver for the configured destination
     * @param BackupShipPlan $plan Step to run
     * @throws EnvException When a backup env value is missing or cannot be read as its type
     */
    private function spawnShipStep(BackupShipperInterface $shipper, BackupShipPlan $plan): void
    {
        // Stamped before the spawn, so the mark names when this step started looking at the store
        // rather than when it stopped. A transfer that failed after running for a while is owed an
        // immediate retry; one that failed instantly is what the interval paces. It is stamped
        // even when the step never spawns, so a store with no room paces its retries too.
        $this->shipAttemptAt[self::shipAttemptKey($plan)] = microtime(true);

        if ($plan->step === BackupShipStep::ENCRYPT_ARCHIVE) {
            $command = $this->encryptionCommand($plan, $this->shipEncryption?->encryptor(), $this->shipStagedPath);
            if ($command === null) {
                return;
            }
        } elseif ($plan->step === BackupShipStep::PUSH_ARCHIVE) {
            // The archive that goes across is chosen by the snapshot, while the plan keeps naming
            // the STORED archive: that is what the sidecar step is derived from, and what the
            // record is written against.
            $archivePath = $this->pushedArchivePath($plan, $this->shipEncryption, $this->shipStagedPath);
            if ($archivePath === null) {
                $this->discardStagedCiphertext($this->shipStagedPath);
                $this->recordShipOutcome(
                    $plan,
                    false,
                    self::SHIP_UNSTAGED_REFUSAL,
                    $this->shipEncryption?->fingerprint(),
                );

                return;
            }
            $command = $shipper->pushCommand($archivePath, $plan->scope);
        } else {
            $command = match ($plan->step) {
                BackupShipStep::MIRROR => $shipper->mirrorCommand($plan->localPath, $plan->scope, $plan->bases),
                default => $shipper->pushCommand($plan->localPath, $plan->scope),
            };
        }

        try {
            // cwd stays null: every binary is given absolute paths on both sides.
            $this->shipProcess = ($this->startShipProcess)($command);
        } catch (Throwable $e) {
            $this->shipProcess = null;
            $this->discardStagedCiphertext($this->shipStagedPath);
            $this->recordShipOutcome(
                $plan,
                false,
                'failed to spawn ' . $command->binary . ': ' . $e->getMessage(),
                $this->shipEncryption?->fingerprint(),
            );

            return;
        }

        $this->shipPlan = $plan;
        $this->shipStartedAt = microtime(true);
    }

    /**
     * Stages the ciphertext of one archive and builds the command writing it.
     *
     * Null means the step does not happen this time round: there is no encryptor, no room, or the
     * staging directory cannot be made. None of the three is a failure of the copy - nothing was
     * attempted - so the outcome is left alone and the stamped attempt brings the backup back
     * after {@see BackupShipPlanner::RETRY_SECONDS}. A full disk stops the product, not the copy.
     *
     * @param BackupShipPlan $plan Step naming the stored archive to encrypt
     * @param ?BackupArchiveEncryptor $encryptor Encryptor of this pass
     * @param ?string $staged Path owned by this pass once its staging directory exists
     * @return ?BackupShipCommand Command writing the staged ciphertext, or null when it is not staged
     * @throws EnvException When the free-space floor cannot be read
     */
    private function encryptionCommand(BackupShipPlan $plan, ?BackupArchiveEncryptor $encryptor, ?string &$staged): ?BackupShipCommand
    {
        if ($encryptor === null) {
            return null;
        }

        $scopeDir = dirname($plan->localPath);
        $base = basename($plan->localPath, BackupCreator::ARCHIVE_EXTENSION);
        // A previous pass killed mid-encryption left its directory behind; it is named by that
        // pid, so it is swept by prefix rather than found by name.
        $this->sweepStagedCiphertext($scopeDir, $base);

        if (!$this->hasRoomForCiphertext($plan->localPath, $scopeDir)) {
            return null;
        }

        $path = BackupArchiveEncryptor::stagedArchivePath($scopeDir, $base, getmypid());
        if ($path === $this->shipStagedPath) {
            // The ticking pass can still be pushing its copy of this same archive.
            $path = dirname($path) . '-forced/' . basename($path);
        }

        try {
            FsPath::ensureDirectory(dirname($path), 0755);
        } catch (FsException $failure) {
            $this->logAgentWarning(
                "Backup {$plan->backupId} could not be staged for encryption: " . $failure->getMessage(),
            );

            return null;
        }

        $staged = $path;

        return $encryptor->encryptCommand($plan->localPath, $staged);
    }

    /**
     * What the archive step of one copy sends - the one answer both the ticking pass and the
     * forced one take.
     *
     * Decided by the snapshot's state and nothing else: the stored archive goes across only when
     * the pass ships in the clear, the staged ciphertext when it encrypts, and nothing in every
     * other case - a missing ciphertext under encryption, an unusable recipient set, no snapshot
     * at all. Null is that "nothing": the caller spawns no process and records the copy as
     * refused, so the stored archive can never stand in for a ciphertext that is not there.
     *
     * @param BackupShipPlan $plan Archive step naming the stored archive
     * @param ?BackupShipEncryption $encryption Encryption snapshot of the pass, or null when it has none
     * @param ?string $staged Staged ciphertext of this pass, or null when none was staged
     * @return ?string Absolute path of the file to send, or null when nothing may be sent
     */
    private function pushedArchivePath(BackupShipPlan $plan, ?BackupShipEncryption $encryption, ?string $staged): ?string
    {
        return match ($encryption?->state) {
            BackupShipEncryptionState::OFF => $plan->localPath,
            BackupShipEncryptionState::READY => $staged,
            BackupShipEncryptionState::UNUSABLE, null => null,
        };
    }

    /**
     * Whether the store can hold a second, ciphertext-sized copy of one archive.
     *
     * Held to the same floor a backup run is ({@see EnvConstants::BACKUP_MIN_FREE_BYTES}), because
     * the staged copy is as real as the archive: writing it into the last free bytes would leave
     * the disk full for the rotation and the next run rather than merely failing this copy. An
     * unmeasurable size or free space reads as "proceed", the way the create path's guard does.
     *
     * @param string $archivePath Absolute path of the stored archive to be encrypted
     * @param string $scopeDir Directory the ciphertext would be written into
     * @return bool True when the ciphertext fits with the floor left over
     * @throws EnvException When the free-space floor cannot be read
     */
    private function hasRoomForCiphertext(string $archivePath, string $scopeDir): bool
    {
        $free = $this->freeSpaceAt($scopeDir);
        if ($free === false) {
            return true;
        }

        try {
            $required = FsPath::size($archivePath) + Hilos::$env[EnvConstants::BACKUP_MIN_FREE_BYTES]->int();
        } catch (FsException) {
            return true;
        }

        if ($free >= $required) {
            return true;
        }

        $this->logAgentWarning(sprintf(
            'Backup encryption postponed: %d free bytes under %s, %d needed for the staged copy',
            $free,
            $scopeDir,
            $required,
        ));

        return false;
    }

    /**
     * @param ?string $ownedPath Staged ciphertext of the pass that has finished
     */
    private function discardStagedCiphertext(?string &$ownedPath): void
    {
        $staged = $ownedPath;
        $ownedPath = null;
        if ($staged === null) {
            return;
        }

        // warning-suppressed: teardown of a staged ciphertext, and a leftover is swept by prefix
        @unlink($staged);
        // warning-suppressed: teardown of a staged ciphertext, and a leftover is swept by prefix
        @rmdir(dirname($staged));
    }

    /**
     * Removes the staging directories a killed pass left behind for one archive (best effort).
     *
     * Named by the pid of the process that made it, so leftovers are found by prefix the way
     * {@see BackupCreator} finds the create path's own. They are invisible to the store scan and
     * excluded from the mirror, so nothing but this reclaims them.
     *
     * @param string $scopeDir Scope directory holding the staging directories
     * @param string $base Archive base name whose staging directories are swept
     */
    private function sweepStagedCiphertext(string $scopeDir, string $base): void
    {
        foreach (glob(BackupArchiveEncryptor::stageDirPrefix($scopeDir, $base) . '*') ?: [] as $path) {
            if ($this->shipStagedPath !== null && $path === dirname($this->shipStagedPath)) {
                continue;
            }
            foreach (glob($path . '/*') ?: [] as $file) {
                // warning-suppressed: sweeping leftovers of a dead pass, an undeletable one stays
                @unlink($file);
            }
            // warning-suppressed: sweeping leftovers of a dead pass, an undeletable one stays
            @rmdir($path);
        }
    }

    /**
     * Writes the outcome of a backup's copy into its sidecar and its index row.
     *
     * Both halves get the SAME error text - the sidecar caps it, and the capped value is what the
     * index row records - so the Copy column and the file never disagree over what went wrong.
     * A mirror step records nothing: it is about a directory, not a backup.
     *
     * @param BackupShipPlan $plan Transfer whose outcome is being recorded
     * @param bool $succeeded Whether the copy reached the destination
     * @param ?string $error Failure detail, or null on success
     * @param ?string $encryption Recipient fingerprint of this pass, or null for a clear copy
     * @throws EnvException When the storage root cannot be read
     */
    private function recordShipOutcome(BackupShipPlan $plan, bool $succeeded, ?string $error, ?string $encryption): void
    {
        $histories = $this->historiesView();
        if ($histories === null || $plan->backupId === null) {
            return;
        }

        $row = $histories[$plan->backupId];
        if ($row === null) {
            return;
        }

        // A failed attempt keeps whatever instant an earlier success left: the column reads the
        // failure, and the record still says when this backup was last actually copied.
        $shippedAt = $succeeded
            ? UtcMoment::format(new DateTimeImmutable())
            : $row->shippedAt;
        // The shape is kept the same way and for a sharper reason: it describes a copy that is
        // over there, and a failed attempt did not replace it. Overwriting it on failure would
        // tell the planner the receiver already holds the new shape and end the re-send.
        $encryption = $succeeded ? $encryption : $row->shipEncryption;
        $outcome = $succeeded ? BackupShipOutcome::OK : BackupShipOutcome::FAILED;

        try {
            $stored = new BackupCreator()->recordShipping(
                $row,
                Hilos::$env[EnvConstants::BACKUP_DIR]->string(),
                $shippedAt,
                $outcome,
                $error,
                $encryption,
            );
            $row->actions->recordShipping($shippedAt, $outcome->value, $stored, $encryption);
        } catch (Throwable $e) {
            $this->logAgentError("Failed to record shipping of backup {$plan->backupId}: " . $e->getMessage());

            return;
        }

        if ($succeeded) {
            $this->logAgentInfo("Backup shipped: {$plan->backupId}");

            return;
        }

        $this->logAgentWarning("Backup {$plan->backupId} could not be shipped: " . ($stored ?? 'no detail'));
    }

    /**
     * The driver for the configured destination, or null when this installation ships nowhere.
     *
     * An unusable destination is reported once and then treated as "off": it is a standing
     * configuration state, and a line per tick would bury the agent log it is written to.
     *
     * @param BackupShipEncryption $encryption Encryption snapshot of the pass asking
     * @return ?BackupShipperInterface Driver, or null when shipping is off or unusable
     * @throws EnvException When a shipping env value is missing or cannot be read as its type
     */
    private function shipper(BackupShipEncryption $encryption): ?BackupShipperInterface
    {
        // Asked before the destination, because the factory refuses on this too and would other-
        // wise be reported as a destination problem - which is the one thing the operator would
        // then go and check.
        if ($encryption->state === BackupShipEncryptionState::UNUSABLE) {
            $this->reportUnusableShipEncryption();

            return null;
        }

        $target = BackupShipTarget::fromEnv();
        if ($target === null) {
            $this->reportUnusableShipTarget(
                'is set but is not a destination this framework can parse '
                . '(expected ssh://<user>@<host>[:<port>]/<path> or file:///<path>)',
            );

            return null;
        }

        $shipper = BackupShipperFactory::fromTarget($target, $encryption);
        if ($shipper === null) {
            $this->reportUnusableShipTarget(
                "names scheme '{$target->scheme}', which no driver serves "
                . '(an ssh destination also needs ' . EnvConstants::BACKUP_SHIP_SSH_KNOWN_HOSTS->name . ')',
            );

            return null;
        }

        return $shipper;
    }

    /**
     * Whether this installation has a destination something can actually be shipped to.
     *
     * The same two questions {@see self::shipper()} asks, without its reporting: the ceiling
     * guard needs the answer on every rotation pass, and a pass is not the place to name a
     * standing configuration state a second time. It is a question, not a shipping pass, so it
     * takes a snapshot of its own for the one answer.
     *
     * @return bool True when a driver exists for the configured destination
     * @throws EnvException When a shipping env value is missing or cannot be read as its type
     */
    private function usableShipTarget(): bool
    {
        $target = BackupShipTarget::fromEnv();

        return $target !== null && BackupShipperFactory::fromTarget($target, BackupShipEncryption::fromEnv()) !== null;
    }

    /**
     * Says once that a configured destination cannot be used, staying silent when there is none.
     *
     * @param string $detail What is wrong with the value, as a phrase following the key name
     * @throws EnvException When the destination value cannot be read
     */
    private function reportUnusableShipTarget(string $detail): void
    {
        if ($this->shipTargetReported) {
            return;
        }
        // An empty destination is the documented "shipping off" state, not a misconfiguration.
        if (Hilos::$env[EnvConstants::BACKUP_SHIP_TARGET]->string() === '') {
            return;
        }

        $this->shipTargetReported = true;
        $this->logAgentError(EnvConstants::BACKUP_SHIP_TARGET->name . ' ' . $detail . '; backups stay on this machine');
    }

    /**
     * Says once that the configured recipient set cannot be used, so nothing is shipped at all.
     *
     * Fail-closed on purpose, and this line is the whole of what says so: the alternative to
     * refusing is a clear copy leaving under a setting configured to prevent exactly that. Silent
     * when no destination is configured, the way {@see self::reportUnusableShipTarget()} is -
     * an installation that ships nowhere is not misconfigured for failing to encrypt.
     *
     * @throws EnvException When a shipping env value cannot be read
     */
    private function reportUnusableShipEncryption(): void
    {
        if ($this->shipEncryptionReported) {
            return;
        }
        if (Hilos::$env[EnvConstants::BACKUP_SHIP_TARGET]->string() === '') {
            return;
        }

        $this->shipEncryptionReported = true;
        $this->logAgentError(
            EnvConstants::BACKUP_SHIP_ENCRYPT_RECIPIENTS->name
            . ' is set but names no usable age recipient (the file must be readable and carry at '
            . 'least one public key); nothing is shipped at all, because the copy it would leave '
            . 'in the clear is what it was configured against',
        );
    }

    /**
     * The key one transfer throttles its retries under.
     *
     * @param BackupShipPlan $plan Transfer to key
     * @return string Backup id, or the prefixed scope of a mirror pass
     */
    private static function shipAttemptKey(BackupShipPlan $plan): string
    {
        return $plan->backupId ?? BackupShipPlanner::MIRROR_ATTEMPT_PREFIX . $plan->scope;
    }

    /**
     * Applies the child's phase announcements and remembers the completed restore's omission snapshot.
     *
     * The poller passes the chunks already drained into the process buffer. Keeping the pipe
     * out of this method lets the phase channel be tested without a live child.
     *
     * Unknown markers and ordinary child output are ignored. A phase equal to the one
     * already on the row is dropped too, because the row's instant is what a progress bar measures
     * from and re-stamping it would walk the bar backwards inside its own phase.
     *
     * A restore child that wrote anything at all also refreshes the freeze's progress mark, which
     * is a separate question from what it wrote: the mark answers "is the operation behind this
     * freeze still moving", and output on the pipe says yes whether or not it names a phase. The
     * mark is therefore taken from the chunk rather than from the parsed phases - most of what a
     * restore prints is its own chatter, and a child stuck importing one enormous table would
     * announce no phase for an hour while plainly working. Marking as often as the pipe delivers
     * costs a row write on a node that is serving nobody, which is what a freeze means.
     *
     * @param string $chunk Whatever the child wrote to stdout since the last tick
     * @throws InvalidArgumentException When the progress mark cannot be named
     * @throws RtActionsCollectionNameNullException When the row's collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this agent is not the row's truth source
     */
    private function consumeChildProgress(string $chunk): void
    {
        $read = BackupProgressMarker::read($this->childProgressTail . $chunk);
        $this->childProgressTail = $read->tail;

        if ($this->runKind === BackupRunKind::RESTORE) {
            if ($chunk !== '') {
                $this->reportProtectedModeProgress();
            }
            if ($read->restoreOmissions !== null) {
                $this->pendingRestoreJournalArchiveOmissions = $read->restoreOmissions;
            }
            if ($read->phases !== []) {
                $this->applyRestorePhases($read->phases);
            }

            return;
        }

        if ($read->phases === []) {
            return;
        }

        $view = $this->runtimeView();
        if ($view === null) {
            return;
        }

        foreach ($read->phases as $value) {
            $phase = BackupPhase::tryFrom($value);
            if ($phase === null || $phase->value === $view->phase) {
                continue;
            }

            $view->actions->markPhase($phase);
        }
    }

    /**
     * Puts the share and the time left of the create run in flight on the runtime row.
     *
     * The arithmetic used to live in every browser showing the run, ticking once a second off the
     * row's three anchors. It moved here because the bar is now a frame the table emits rather
     * than something a page recomputes: the phase weights make a run spend seven tenths of its
     * wall-clock inside one phase, so a row written only when a phase changes would hold the bar
     * still for most of the run.
     *
     * Nothing is written while there is nothing to move: a restore reports through its own frame,
     * a run with no history to estimate from has no figures at all, and a run whose first phase
     * has not been announced yet has no anchor to measure from. In all three the row keeps the
     * empty pair {@see BackupRuntimeActions::markRunning()} left on it, which is what an
     * indeterminate bar is drawn from.
     *
     * @throws RtActionsCollectionNameNullException When the row's collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this agent is not the row's truth source
     */
    private function beatRunProgress(): void
    {
        if ($this->runKind !== BackupRunKind::CREATE) {
            return;
        }

        $now = microtime(true);
        if ($now - $this->lastProgressBeat < BackupConstants::PROGRESS_HEARTBEAT_SECONDS) {
            return;
        }

        $this->lastProgressBeat = $now;
        $view = $this->runtimeView();
        if ($view === null || !$view->running || $view->estimatedSeconds === null) {
            return;
        }

        $phase = $view->phase === null ? null : BackupPhase::tryFrom($view->phase);
        $runElapsedSeconds = self::elapsedSecondsSince($view->startedAt, $now);
        if ($phase === null || $runElapsedSeconds === null) {
            return;
        }

        $view->actions->markProgress(
            BackupProgress::percent(
                $phase->weightBefore(),
                $phase->weight(),
                self::elapsedSecondsSince($view->phaseStartedAt, $now) ?? 0.0,
                $view->estimatedSeconds,
            ),
            BackupProgress::remainingSeconds($view->estimatedSeconds, $runElapsedSeconds),
        );
    }

    /**
     * Seconds between an ISO-8601 instant the runtime row carries and the given moment.
     *
     * An absent or unreadable instant answers null rather than zero seconds: zero would read as
     * "just started" and put a bar at the floor of a phase the run may be halfway through.
     *
     * @param ?string $instant ISO-8601 instant from the runtime row, or null when it carries none
     * @param float $nowSeconds Moment to measure against, as `microtime(true)`
     * @return ?float Seconds since that instant, or null when there is none to measure from
     */
    private static function elapsedSecondsSince(?string $instant, float $nowSeconds): ?float
    {
        if ($instant === null) {
            return null;
        }

        $started = strtotime($instant);

        return $started === false ? null : $nowSeconds - $started;
    }

    /**
     * Puts the phases a restore child announced on the restore runtime row.
     *
     * Each accepted phase is also pushed to the connection that asked for the restore: protected
     * mode stopped the page's agent, so the addressed frame is the only channel that tab has left
     * (HIL-276).
     *
     * @param list<string> $values Phase values the child announced, in order
     * @throws InvalidArgumentException When the progress mark cannot be named
     * @throws RtActionsCollectionNameNullException When the row's collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this agent is not the row's truth source
     */
    private function applyRestorePhases(array $values): void
    {
        $view = $this->restoreView();
        if ($view === null) {
            return;
        }

        foreach ($values as $value) {
            $phase = RestorePhase::tryFrom($value);
            if ($phase === null || $phase->value === $view->phase) {
                continue;
            }

            $view->actions->markPhase($phase);
            $this->reportRestoreProgress();
        }
    }

    /**
     * How long the restore of one stored archive is expected to take.
     *
     * The size comes from the index row of the archive being restored, because the estimate is a
     * speed times a size: an archive twice as large is promised twice the time. An archive with no
     * row - a restore of a file that arrived outside the index - simply has no estimate.
     *
     * @param string $id Backup id being restored
     * @param BackupScope $scope Scope the archive was captured under
     * @return ?int Estimated seconds, or null when the archive or the history says nothing
     */
    private function restoreEstimate(string $id, BackupScope $scope): ?int
    {
        $histories = $this->historiesView();
        if ($histories === null) {
            return null;
        }

        $row = $histories[$id];
        if ($row === null) {
            return null;
        }

        return BackupEstimator::restoreSeconds($this->indexRows(), $scope, $row->sizeBytes);
    }

    /**
     * Ends the local launch wait. The original delivery outcome belongs to its transport.
     *
     * Any release after this point requires a separate observation of the attempt's live freeze.
     *
     * @throws FramePopOrderException When a stamped index rescan leaves the execution frame stack imbalanced
     * @throws HilosException When finalizing the unstarted restore fails
     * @throws InvalidArgumentException When a restore progress signal cannot be named
     */
    private function expireStalePendingRestore(): void
    {
        if ($this->pendingRestoreId === null || $this->runKind === BackupRunKind::RESTORE) {
            return;
        }
        if (microtime(true) - $this->pendingRestoreSince < self::RESTORE_FREEZE_WAIT_SECONDS) {
            return;
        }

        $this->finishUnstartedRestore(
            'The restore launch deadline elapsed. Check the current maintenance state.',
            observeFreeze: true,
        );
    }

    /**
     * @return ?ProtectedModeRuntime This agent's installed full freeze, or null without evidence from the local master
     * @throws HilosException When the cluster mode or node identity cannot be read
     */
    private function observedRestoreFreeze(): ?ProtectedModeRuntime
    {
        $freeze = Hilos::$rt?->hilosProtectedModeRuntime;
        if ($freeze === null || RtStaleness::staleSince(StateProtectedModeRuntime::RT_ITEM, $freeze->getId()) !== null
            || $freeze->operation !== self::RESTORE_OPERATION || $freeze->entryMode !== StateProtectedModeRuntime::ENTRY_MODE_FREEZE
            || !in_array($freeze->phase, [StateProtectedModeRuntime::PHASE_ACTIVATING, StateProtectedModeRuntime::PHASE_ACTIVE], true)
            || !$this->isProtectedModeOperatorInitiator($freeze)) {
            return null;
        }

        $cluster = Hilos::$cluster;
        if ($cluster !== null && $cluster->isEnabled()) {
            return $freeze->freezeId !== null && $freeze->freezeId !== ''
                && $freeze->initiatorNodeId === $cluster->identity()->nodeId ? $freeze : null;
        }

        return $freeze->initiatorNodeId === null && $freeze->freezeId === null ? $freeze : null;
    }

    /**
     * Sends one conditional release when the local master shows a closed restore's own freeze.
     *
     * The end of the launch wait, RT publications and ticks can each find the first fresh proof.
     * A disk-restored row cannot match a new instance's freshly minted attempt.
     * A disconnected worker stops with its observation; nobody resumes it from RT or disk.
     *
     * @throws HilosException When the cluster mode or node identity cannot be read
     */
    private function observeRestoreFreezeCleanup(): void
    {
        if ($this->restoreFreezeCleanup === []) {
            return;
        }
        $freeze = $this->observedRestoreFreeze();
        $attemptId = $freeze?->freezeAttemptId;
        if ($attemptId === null || !isset($this->restoreFreezeCleanup[$attemptId])) {
            return;
        }

        $id = $this->restoreFreezeCleanup[$attemptId];
        unset($this->restoreFreezeCleanup[$attemptId]);
        if ($this->unstartedVisitAttempt === $attemptId) {
            $this->visitRestore = new VisitRestore($attemptId, $freeze->freezeId);
            $this->visitRestoreResult = VisitRestoreResult::Untouched;
            $this->unstartedVisitAttempt = null;
        }
        try {
            $this->requestProtectedModeDisable(
                expectedFreezeAttemptId: $attemptId,
                expectedFreezeId: $freeze->freezeId,
                releaseMode: ProtectedModeDisableSignalData::RELEASE_ATTEMPT,
                onOutcome: fn (ProtectedModeRequestOutcome $outcome) => $this->reportRestoreFreezeRelease($id, $attemptId, $outcome),
            );
        } catch (InvalidArgumentException $failure) {
            $this->logAgentWarning(
                "Restore {$id} (attempt {$attemptId}): check the current maintenance state. " . $failure->getMessage(),
            );
        }
    }

    /**
     * Records the release independently of the import result and of the current restore slot.
     *
     * @param string $id Archive of the closed restore
     * @param string $attemptId Exact restore attempt that requested release
     * @param ProtectedModeRequestOutcome $outcome Terminal outcome of the release request
     */
    private function reportRestoreFreezeRelease(string $id, string $attemptId, ProtectedModeRequestOutcome $outcome): void
    {
        if ($outcome->outcome === DeliveryOutcome::Done) {
            $this->logAgentInfo("Restore {$id} (attempt {$attemptId}): maintenance release accepted");

            return;
        }

        $detail = $outcome->outcome === DeliveryOutcome::Unknown
            ? 'The maintenance release may have taken effect. Check the current maintenance state.'
            : 'Check the current maintenance state. ' . ProtectedModeRefusalCopy::forOutcome($outcome);
        $this->logAgentWarning("Restore {$id} (attempt {$attemptId}): {$detail}");
    }

    /**
     * Routes a finished child to its kind's finalizer.
     *
     * @param bool $success Whether the child exited cleanly
     * @param ?string $diagnosis Diagnostic reason when the child failed
     * @param ?int $exitCode Exit code the child reported, or null when it was killed or never read
     * @param ?string $creationReason Known create failure cause, or null for a server-log hint with any reported phase
     * @throws FramePopOrderException When the stamped create index rescan leaves the execution frame stack imbalanced
     */
    private function finishChild(
        bool $success,
        ?string $diagnosis,
        ?int $exitCode,
        ?string $creationReason = null,
    ): void {
        if ($this->runKind === BackupRunKind::RESTORE) {
            $this->finishRestore($success, $diagnosis, self::restoreTouchedDatabase($exitCode));

            return;
        }

        if (!$success && $creationReason === null) {
            $phaseName = $this->runtimeView()?->phase;
            $phase = $phaseName === null ? null : BackupPhase::tryFrom($phaseName);
            // The pack child can exit before speaking. In that case the dump phase belongs to its predecessor.
            if ($this->childStage === BackupRunStage::Pack && $phase === BackupPhase::DUMPING) {
                $phase = null;
            }
            $creationReason = BackupCreationFailure::forPhase($phase);
        }
        $this->finishRun($success, $diagnosis, $creationReason ?? BackupCreationFailure::SEE_LOG);
    }

    /**
     * Whether a finished restore child had begun replacing the database.
     *
     * One exit code means "it did not" and everything else means "assume it did", including a
     * child that was killed and left no code at all (HIL-436). The asymmetry is deliberate: being
     * told a database may be half-overwritten when it is not costs a look at it, while the reverse
     * costs a production database nobody checked.
     *
     * Public because it is one half of a contract with the project's restore child: that command
     * chooses the exit code, this reads it, and a test that pins them apart would pass while they
     * drifted (the sibling contract {@see buildRestoreChildArgs()} is public for the same reason).
     *
     * @param ?int $exitCode Exit code the child reported, or null when it was killed
     * @return bool True unless the child reported that it stopped before the first destructive step
     */
    public static function restoreTouchedDatabase(?int $exitCode): bool
    {
        return $exitCode !== BackupConstants::RESTORE_EXIT_DATABASE_INTACT;
    }

    /**
     * Fires each due agent-mechanism schedule entry into the guarded create path.
     *
     * Evaluated on the cluster leader (the agent is monopolistic). A due entry calls
     * {@see startBackup()}, which is skipped when a backup is already running, so an overlap is
     * dropped rather than queued. Each rule checks at most once per minute ({@see CronRule}).
     *
     * @throws EnvException When a required backup setting cannot be read
     * @throws FramePopOrderException When the index rescan leaves the execution frame stack imbalanced
     * @throws InvalidArgumentException When a failure notice cannot be named
     * @throws DatabaseException When a receipt or the initiator lookup fails
     * @throws LogicException When the sessions collection is not configured
     */
    private function checkSchedule(): void
    {
        if ($this->restoreEngaged()) {
            // A scheduled create must not race a restore through the freeze window; the
            // slot fires again on its next cron match once the restore is over.
            return;
        }

        foreach ($this->agentSchedule as $job) {
            if ($job->rule->shouldRun()) {
                $this->startScheduledBackup($job->scope, $job->rule->name, $job->rule->expression);
            }
        }
    }

    /**
     * Starts a scheduled CREATE, retaining attribution only if the guarded start accepted it.
     * A daemon dispatch already owns the receipt; a local rule creates its own attempt.
     *
     * @param BackupScope $scope Scheduled backup scope
     * @param string $ruleName Fired rule name
     * @param ?string $expression Expression captured at firing, or null for a legacy frame
     * @param bool $fromDispatch Whether an existing CRON dispatch receipt may be retained
     * @throws EnvException When a required backup setting cannot be read
     * @throws FramePopOrderException When the index rescan leaves the execution frame stack imbalanced
     * @throws InvalidArgumentException When a failure notice cannot be named
     * @throws DatabaseException When a receipt or the initiator lookup fails
     * @throws HilosException When the scheduled backup receipt cannot be opened
     * @throws LogicException When the sessions collection is not configured
     */
    private function startScheduledBackup(BackupScope $scope, string $ruleName, ?string $expression, bool $fromDispatch = false): void
    {
        if ($this->runSlotTaken() || $this->restoreEngaged()) {
            $this->startBackup($scope);
            return;
        }

        $origin = JournalReceiptData::cron($ruleName, $expression, $this->getId());
        if ($fromDispatch && JournalReceiptScope::currentId() !== null) {
            $this->startBackup($scope);
            if ($this->runSlotTaken() && $this->runKind === BackupRunKind::CREATE) {
                $this->cronOrigin = $origin;
                $this->cronReceiptId = JournalReceiptScope::retainCurrent();
            }
            return;
        }

        $receiptId = JournalReceiptScope::start($origin);
        $accepted = false;
        try {
            JournalReceiptScope::runPart($receiptId, $this->getId(), fn () => $this->startBackup($scope));
            $accepted = $this->runSlotTaken() && $this->runKind === BackupRunKind::CREATE;
            if ($accepted) {
                $this->cronOrigin = $origin;
                $this->cronReceiptId = $receiptId;
            }
        } finally {
            if (!$accepted) {
                JournalReceiptScope::finish($receiptId);
            }
        }
    }

    /** @throws DatabaseException When receipt finalization cannot resolve its connection */
    private function finishCronAttempt(): void
    {
        $receiptId = $this->cronReceiptId;
        $this->cronReceiptId = null;
        JournalReceiptScope::finish($receiptId);
    }

    /**
     * Whether the one run slot is taken: a child of either kind runs, or an accepted create waits for the archive owner or places its archive files.
     *
     * The single-flight lock. It is not only the child: a full copy of an installation with the
     * journal is accepted before its child exists, and places the archive files between its dump
     * child and its pack child (HIL-2393). That attempt must turn a second create and a restore
     * away, and keep the receipt of a scheduled run, exactly as a running child does.
     *
     * @return bool True while a child runs, or a create waits for the archive owner or places its archive files
     */
    private function runSlotTaken(): bool
    {
        return $this->childProcess !== null || $this->journalSnapshotRequestId !== null || $this->placer !== null;
    }

    /**
     * Whether a restore currently owns the subsystem: accepted and awaiting its freeze,
     * or already running as the in-flight child.
     *
     * @return bool True while a restore is pending or running
     */
    private function restoreEngaged(): bool
    {
        return $this->pendingRestoreId !== null || $this->runKind === BackupRunKind::RESTORE;
    }

    /**
     * Whether a restore is waiting for its re-hydrate barrier to answer.
     *
     * @return bool True between the child's exit and the barrier's verdict
     */
    private function awaitingRehydrate(): bool
    {
        return $this->pendingRehydrateId !== null;
    }

    /**
     * Finalizes a restore run: records its outcome, lifts the freeze, and unlocks.
     *
     * The restore row keeps its terminal snapshot (outcome, failure reason, finish time)
     * rather than being cleared: the CLI monitor learns how the run ended from exactly this
     * row, possibly polling seconds after the child died. The next accepted restore resets
     * it through {@see RestoreRuntimeActions::markRunning()}. No storage rescan: a restore
     * changes databases, not the archive store.
     *
     * **The freeze is moved on, not lifted** (HIL-481). This used to call
     * {@see AbstractAgent::requestProtectedModeDisable()} outside the branch on success, so a
     * restore that died mid-import opened a half-loaded database by itself. It now asks for the
     * verification window: the system stays closed to everyone, a hand-picked circle is let in by
     * pass to confirm it really came back, and only {@see CliCommands::PROTECTED_MODE_OPEN} - a
     * human - opens it.
     *
     * **The restore does not end where the SQL ends** (HIL-436), which is why this half stops at
     * the announcement. Every process on this node - and, in a cluster, every node - still holds
     * caches of the database that was just replaced, and a verifier let in to read those would be
     * confirming a fiction. So the run enters {@see RestorePhase::REHYDRATING}, asks everyone to
     * re-read, and {@see completeRestore()} finishes it when they have answered. Re-reading is
     * asked for on both branches, not only on success: a failed import may have left the database
     * half-rewritten, and re-reading one that was never touched is harmless.
     *
     * @param bool $success Whether the child exited cleanly
     * @param ?string $failureReason Human-readable reason when the run failed
     * @param bool $databaseTouched Whether the run got as far as writing to the database
     */
    private function finishRestore(bool $success, ?string $failureReason, bool $databaseTouched): void
    {
        $id = $this->currentBackupId;
        if ($id === null) {
            // A restore only finishes after one started, so this is a broken invariant
            // rather than an unnamed backup: an empty id would flow on into the log,
            // the initiator notice and the failure record.
            $this->logAgentError('Restore finished with no backup in progress');

            return;
        }

        $durationSeconds = (int)round(microtime(true) - $this->startedAt);
        $stderr = $this->childStdErr();

        if ($success) {
            $this->logAgentInfo("Restore {$id} replayed in {$durationSeconds}s; re-reading state");
            $this->rehydrateFailureDetail = null;
        } else {
            $detail = $stderr !== null ? "{$failureReason}: {$stderr}" : (string)$failureReason;
            $this->logAgentError("Restore {$id} failed: {$detail}");
            $this->rehydrateFailureDetail = $detail;
        }

        $this->rehydrateChildSucceeded = $success;
        $this->rehydrateDatabaseTouched = $databaseTouched;
        $this->pendingRehydrateId = RandomHelper::hex(self::REHYDRATE_ID_BYTES);

        $view = $this->restoreView();
        $view?->actions->markDatabaseTouched($databaseTouched);
        $view?->actions->markRehydrating();
        $this->reportRestoreProgress();

        // The child slot is released here rather than in completeRestore(): its process is over,
        // and a poller that found it again would finalize the same run twice. Everything else the
        // second half needs - the id, the photographed sessions, the run kind that keeps a
        // scheduled create out of this window - stays until the barrier answers.
        $this->childProcess = null;

        try {
            $this->announceDbReHydrate($this->pendingRehydrateId);
        } catch (InvalidArgumentException $e) {
            $this->logAgentError("Restore {$id} could not announce the database replacement: {$e->getMessage()}");
            $this->completeRestore(false, ['backup agent: announcement failed: ' . $e->getMessage()]);
        }
    }

    /**
     * Records a terminal restore failure before a child could touch the database.
     *
     * @param string $reason Why the import did not start
     * @param bool $observeFreeze Whether this attempt may still need a separate conditional release
     * @throws FramePopOrderException When a stamped index rescan leaves the execution frame stack imbalanced
     * @throws HilosException When the restore row or its notification cannot be handled
     * @throws InvalidArgumentException When a restore progress signal cannot be named
     */
    private function finishUnstartedRestore(string $reason, bool $observeFreeze = false): void
    {
        $id = $this->pendingRestoreId;
        $attemptId = $this->pendingRestoreFreezeAttemptId;
        $this->pendingRestoreFreezeAttemptId = null;
        if ($id === null) {
            return;
        }
        if ($this->visitRestore !== null && $this->visitRestore->freezeAttemptId === $attemptId) {
            $this->visitRestoreResult = VisitRestoreResult::Untouched;
        }
        if ($observeFreeze && $attemptId !== null) {
            $this->restoreFreezeCleanup[$attemptId] = $id;
            $this->unstartedVisitAttempt = $attemptId;
        }

        $detail = BackupConstants::RESTORE_IMPORT_NOT_STARTED . ' ' . $reason;
        $this->logAgentError($attemptId === null ? "Restore {$id}: {$detail}" : "Restore {$id} (attempt {$attemptId}): {$detail}");
        $this->currentScope = $this->pendingRestoreScope;
        try {
            // Admission initialized databaseTouched to false. Only the child path can change it.
            $view = $this->restoreView();
            $initiator = $this->pendingRestoreInitiator;
            $sessionTokenHash = $this->pendingRestoreInitiatorSessionTokenHash;
            $view?->actions->finish(BackupStatus::ERROR, $detail, $initiator === null
                ? null : fn () => $this->sendRestoreProgress($view, $initiator, $sessionTokenHash));
            $this->reportProtectedModeProgress();
            $this->announceRestoreOutcome($id, false, [], $detail);
        } finally {
            $this->resetRun();
        }
        if ($observeFreeze) {
            $this->observeRestoreFreezeCleanup();
        }
        $this->drainPendingCreate();
    }

    /**
     * Finishes a restore once every process has answered the re-hydrate announcement, or stopped.
     *
     * The half of {@see finishRestore()} that runs after the barrier, and the terminal outcome is
     * decided here rather than by the child's exit code: a restore whose SQL succeeded but whose
     * node did not finish re-reading has not come back, whatever the child said.
     *
     * **Fail-closed on an unclosed barrier.** The verification window is asked for only when every
     * process confirmed. Otherwise the node stays in the full freeze - closed even to verifiers -
     * with the offending processes named on the runtime row, and a human decides with the
     * protected-mode commands whether to open it anyway or to close it back and restore again.
     * When the barrier did close, the window is asked for however the run itself ended, for the
     * reason HIL-481 gave: a node left fully frozen has nobody else to move it on.
     *
     * @param bool $complete Whether every process confirmed re-reading the replaced database
     * @param list<string> $problems Processes that failed to re-read or never answered
     * @throws FramePopOrderException When a stamped index rescan leaves the execution frame stack imbalanced
     */
    private function completeRestore(bool $complete, array $problems): void
    {
        $this->pendingRehydrateId = null;

        $id = $this->currentBackupId;
        if ($id === null) {
            $this->logAgentError('Restore re-hydration finished with no backup in progress');

            return;
        }

        if ($complete && $this->visitRestore !== null) {
            try {
                $freeze = $this->observedRestoreFreeze();
                if ($freeze?->phase === StateProtectedModeRuntime::PHASE_ACTIVE
                    && $freeze->freezeAttemptId === $this->visitRestore->freezeAttemptId && $freeze->freezeId === $this->visitRestore->freezeId) {
                    $this->visitRestoreResult = match (true) {
                        $this->rehydrateDatabaseTouched === false => VisitRestoreResult::Untouched,
                        $this->rehydrateChildSucceeded && $this->rehydrateDatabaseTouched => VisitRestoreResult::Restored,
                        default => VisitRestoreResult::Unknown,
                    };
                }
            } catch (HilosException $failure) {
                $this->logAgentWarning("Cannot confirm visit restore: {$failure->getMessage()}");
            }
        }

        $view = $this->restoreView();
        $view?->actions->markRehydrateOutcome($complete, $problems);

        if ($complete) {
            if ($this->rehydrateChildSucceeded) {
                // Only on success: carrying sessions over WRITES rows, and writing into a database
                // whose import was cut short would be building on top of the damage.
                $this->carryOverSessions();
            }

            try {
                $this->requestProtectedModeVerify();
            } catch (InvalidArgumentException $e) {
                // Documented by the request and unreachable in practice - the signal name is a
                // constant - but a throw escaping here would abandon the finalization halfway: the
                // outcome is already recorded and the node would stay fully frozen with nothing
                // left to move it on.
                $this->logAgentError("Restore {$id} could not open the verification window: {$e->getMessage()}");
            }
        } else {
            $this->logAgentError(
                "Restore {$id} left the node closed because the re-hydration barrier failed: "
                . implode('; ', $problems),
            );
        }

        if ($this->rehydrateChildSucceeded && $complete) {
            $this->logAgentInfo("Restore {$id} completed");
            $this->recordRestoreHistory($id, $this->restoreElapsedSeconds());
            $view?->actions->finish(BackupStatus::SUCCESS);
        } else {
            $view?->actions->finish(BackupStatus::ERROR, $this->restoreFailureDetail($complete, $problems));
        }

        // The terminal frame goes out before the run is forgotten: it is the last thing the
        // initiator hears, and on a barrier that did not close it is the only thing that will
        // ever say so - the node stays frozen, so no reload follows to show the row instead.
        $this->reportRestoreProgress();

        $this->announceRestoreOutcome($id, $complete, $problems);

        $this->rehydrateFailureDetail = null;
        $this->resetRun();
        // A manual create coalesced while the restore held the child slot must not rot in
        // its slot until some unrelated later run happens to drain it.
        $this->drainPendingCreate();
    }

    /**
     * Announces the finished restore to the administrators and to whoever asked for it (HIL-279).
     *
     * Placed at the very end of the run rather than at its start, because a notification written
     * before the import is erased by the import: the row and its delivery queue live in the
     * database the archive replaces. Here the new database is in place and every process has
     * already re-read it, so the row lands in the world that will be read from - and on a barrier
     * that did not close it lands anyway, waiting in the queue until a human opens the node,
     * because that is the only trace the administrators will ever get.
     *
     * A restore stopped before the import uses the current database and supplies its own detail.
     *
     * The state it needs is still in memory and is gone one statement later ({@see resetRun()}),
     * which is what fixes this call's position rather than taste.
     *
     * The span is the one every other surface of this run counts ({@see restoreElapsedSeconds()}):
     * from the admission, not from the spawn. A notification measuring the child alone would name a
     * shorter run than the page the reader is being sent to, and start it at a different instant
     * than the row does - for the same restore, in two places the same person reads.
     *
     * @param string $id Backup id that was replayed
     * @param bool $complete Whether every process confirmed re-reading the replaced database
     * @param list<string> $problems Processes that failed to re-read or never answered
     * @param ?string $unstartedDetail Failure before import, when there was no barrier to report
     */
    private function announceRestoreOutcome(string $id, bool $complete, array $problems, ?string $unstartedDetail = null): void
    {
        $scope = $this->currentScope;
        if ($scope === null) {
            // The scope is written in the same breath as the id the caller has already checked, so
            // a missing one is a broken invariant. The run's own outcome is recorded either way;
            // only the announcement, which states what the archive held, cannot be composed.
            $this->logAgentError("Restore {$id} finished with no scope to announce");

            return;
        }

        new RestoreNotifier()->notifyOutcome(
            $id,
            $scope,
            $this->rehydrateChildSucceeded && $complete,
            $unstartedDetail ?? $this->restoreFailureDetail($complete, $problems),
            UtcMoment::format(new DateTimeImmutable('@' . (int)$this->pendingRestoreSince)),
            $this->restoreElapsedSeconds(),
            $complete,
            $this->pendingRestoreInitiatorIdentities ?? [],
            $this->pendingRestoreJournalArchiveOmissions,
        );
    }

    /**
     * How long this restore has taken, from the point of view of whoever asked for it.
     *
     * Measured from ADMISSION rather than from the spawn: the two differ by the freeze, the
     * runtime row's `startedAt` is stamped at the former, and every surface counts its elapsed
     * from there. The number written back is what the next restore is estimated from, so it has
     * to cover the same span it will later be compared against - an estimate built over the
     * shorter one turns a perfectly normal restore into "taking longer than usual" a freeze
     * window early. The child's own replay time is a different figure and is only logged.
     *
     * @return int Seconds since the restore was admitted
     */
    private function restoreElapsedSeconds(): int
    {
        return (int)round(microtime(true) - $this->pendingRestoreSince);
    }

    /**
     * Writes this restore onto the archive it replayed: first the sidecar, then the index row.
     *
     * Only a restore that came back whole is recorded. A run that failed or left the node closed
     * measured something other than the work - and the number is read back as the speed the next
     * restore is promised by, so a wrong one is worse than none.
     *
     * The sidecar goes first because files are the truth and the index is its projection; the row
     * is updated beside it so readers do not wait for the next scan. Neither is worth taking the
     * finalization down for: a restore that came back is a success whether or not its own history
     * could be written, so a failure here is logged and the run ends as it would have.
     *
     * @param string $id Backup id of the archive that was replayed
     * @param int $durationSeconds How long the run took, in seconds
     */
    private function recordRestoreHistory(string $id, int $durationSeconds): void
    {
        $histories = $this->historiesView();
        if ($histories === null) {
            return;
        }

        $row = $histories[$id];
        if ($row === null) {
            $this->logAgentInfo("Restore {$id} is not in the index; its duration is not recorded");

            return;
        }

        $restoredAt = UtcMoment::format(new DateTimeImmutable());

        try {
            new BackupCreator()->recordRestore(
                $id,
                $row->env,
                $row->scope,
                Hilos::$env[EnvConstants::BACKUP_DIR]->string(),
                $restoredAt,
                $durationSeconds,
            );
            $row->actions->recordRestore($restoredAt, $durationSeconds);
        } catch (Throwable $e) {
            $this->logAgentError("Restore {$id} could not be recorded on its archive: {$e->getMessage()}");
        }
    }

    /**
     * Composes what the monitor shows for a restore that did not come back whole.
     *
     * A run can fail on either side of the barrier, and the two failures read differently: the
     * child's own reason is the story when it failed, and an unclosed barrier is the story when it
     * did not. Both can be true at once, and then both are said - a half-imported database whose
     * workers also never re-read is two problems, not one.
     *
     * @param bool $complete Whether every process confirmed re-reading the replaced database
     * @param list<string> $problems Processes that failed to re-read or never answered
     * @return string Operator-facing failure detail
     */
    private function restoreFailureDetail(bool $complete, array $problems): string
    {
        $barrier = $complete
            ? null
            : 'database re-hydration was not confirmed: ' . implode('; ', $problems);

        return implode('; ', array_filter([$this->rehydrateFailureDetail, $barrier]));
    }

    /**
     * Receives the aggregated verdict of the re-hydrate barrier this agent opened (HIL-436).
     *
     * Only the first answer to this instance's pending announcement can finish the run.
     * An earlier instance can have restored the very same archive.
     *
     * @param DbReHydrateOutcome $outcome Whether every process re-read, and who did not
     * @throws EnvException When a backup env value is missing or cannot be read as its type
     * @throws FramePopOrderException When a stamped index rescan leaves the execution frame stack imbalanced
     * @throws InvalidArgumentException When the failure notice to the initiator cannot be named
     * @throws DatabaseException When reading the initiator's session fails
     * @throws LogicException When the sessions collection class constants are not configured
     */
    public function onDbReHydrateComplete(DbReHydrateOutcome $outcome): void
    {
        if ($this->pendingRehydrateId === null || $outcome->rehydrateId !== $this->pendingRehydrateId) {
            return;
        }

        $this->completeRestore($outcome->complete, $outcome->problems);
    }

    /**
     * Builds the restore child argv `[<cli>, backup:restore-run, <id>, --scope=, --decision=]`.
     *
     * The command name and options come from {@see BackupConstants} so this argv and the
     * project child command that parses it cannot drift apart - the same contract
     * {@see buildChildArgs()} keeps with `backup:run`.
     *
     * @param string $cliEntry Absolute path to the CLI entry script hosting `backup:restore-run`
     * @param string $id Backup id to restore
     * @param BackupScope $scope Scope the archive was captured under
     * @param RestoreEnvDecision $decision Recorded ENV guard verdict the child acts on
     * @param ?int $migrationIndex Migration level the operator named, or null when they named none
     * @return list<string> Child process argv (after the php binary)
     */
    public static function buildRestoreChildArgs(
        string $cliEntry,
        string $id,
        BackupScope $scope,
        RestoreEnvDecision $decision,
        ?int $migrationIndex = null,
    ): array {
        $args = [
            $cliEntry,
            BackupConstants::RESTORE_RUN_COMMAND,
            $id,
            '--' . BackupConstants::SCOPE_OPTION . '=' . $scope->value,
            '--' . BackupConstants::FIELD_DECISION . '=' . $decision->value,
        ];
        // Appended only when there is one: an option carrying nothing would have to mean "no
        // level" to the child, and the child already reads its absence that way.
        if ($migrationIndex !== null) {
            $args[] = '--' . BackupConstants::MIGRATION_INDEX_OPTION . '=' . $migrationIndex;
        }

        return $args;
    }

    /**
     * Builds one cron rule per agent-mechanism schedule entry, paired with its scope.
     *
     * Each rule seeds its lastRun to the current minute on construction, so a (re)started or
     * newly promoted leader never fires a missed slot as a catch-up burst.
     */
    private function buildAgentCronRules(): void
    {
        $this->agentSchedule = [];
        foreach ($this->schedule?->agentEntries() ?? [] as $entry) {
            $this->agentSchedule[] = new BackupCronJob(
                new CronRule($entry->name, $entry->expression, $entry->origin),
                $entry->scope,
            );
        }
    }

    /**
     * Finalizes a completed run: records success or failure, refreshes the index, and unlocks.
     *
     * @param bool $success Whether the child exited cleanly
     * @param ?string $diagnosis What failed, to be logged together with the child's stderr
     * @param string $reason Person-facing cause from the creation failure catalog
     * @throws FramePopOrderException When the stamped index rescan leaves the execution frame stack imbalanced
     */
    private function finishRun(bool $success, ?string $diagnosis, string $reason = BackupCreationFailure::SEE_LOG): void
    {
        $id = $this->currentBackupId;
        if ($id === null) {
            // A run only finishes after one started, so this is a broken invariant
            // rather than an unnamed backup: an empty id would flow on into the log,
            // the initiator notice and the failure record.
            $this->logAgentError('Backup run finished with no backup in progress');

            return;
        }

        $scope = $this->currentScope;
        $durationSeconds = (int)round(microtime(true) - $this->startedAt);
        $stderr = $this->childStdErr();

        if ($success) {
            $this->logAgentInfo("Backup {$id} completed in {$durationSeconds}s");
            $this->announceCreatedBackup($id);
        } else {
            $detail = $stderr !== null ? "{$diagnosis}: {$stderr}" : (string)$diagnosis;
            $this->logCreateFailure("Backup {$id} failed: {$detail}");
            $this->sendFailureNotice($this->currentInitiator, $id, $reason);
            if ($scope !== null) {
                $this->recordFailure($id, $scope, $durationSeconds, $reason);
            }
        }

        // Rescan storage either way: success adds the new archive, failure adds the error sidecar.
        // The requester is stamped as the origin of THIS scan and of nothing else: the record it
        // writes is the result of a press, so the tab that pressed sees its own row at once and
        // in its place. Rotation below stays unstamped - nobody asked for old copies to go, and
        // their rows wait behind the gate like any other change.
        ExecutionContext::withOrigin(
            $this->currentInitiator,
            $this->currentInitiatorRequestId,
            fn () => $this->refreshHistory(),
        );
        if ($success) {
            // Rotation runs only after a successful create (HIL-273 also crons it); a failed
            // run added nothing prunable, so there is nothing to rotate.
            $this->pruneHistory();
        }
        $this->resetRun();
        $this->clearRuntime();
    }

    /**
     * Runs a manual create coalesced into the pending slot while the last run was busy.
     *
     * Called after the finished run's receipt scope has closed, or after restore completion.
     * The slot holds at most one scope (last manual request wins), so it starts one follow-up backup.
     * Its requester travels with it, so a queued create still reports its own failure.
     * @throws FramePopOrderException When a stamped index rescan leaves the execution frame stack imbalanced
     */
    private function drainPendingCreate(): void
    {
        if ($this->pendingScope === null) {
            return;
        }

        $scope = $this->pendingScope;
        $initiator = $this->pendingInitiator;
        $initiatorRequestId = $this->pendingInitiatorRequestId;
        $this->pendingScope = null;
        $this->pendingInitiator = null;
        $this->pendingInitiatorRequestId = null;
        $this->logAgentInfo("Running pending backup create (scope={$scope->value})");
        $this->startBackup($scope, $initiator, $initiatorRequestId);
    }

    /**
     * Tells the browser that asked for this run that its backup is there (HIL-768).
     *
     * The first real sender of a toast addressed to a SESSION, and the reason the leaf
     * landed a sender at all: today a finished create says nothing to the person who started
     * it. A row appears in the table by itself, but the run outlives both the action - which
     * was acked at acceptance, because a dump outlives any request timeout - and often the
     * tab, so whoever asked has nothing to watch.
     *
     * It is addressed to the session rather than to the socket for that same reason: the
     * person may be in the second tab by now, or in the first one after a reload. An
     * unattended run (schedule, CLI) has no session to name and says nothing, exactly as its
     * failure says nothing today.
     *
     * The card is sent even when the person is standing on the backup page. The canon's
     * "the screen answered for itself" covers the result of an action taken on that screen,
     * and this is neither: the addressee is a browser, and the server does not know what is
     * open in it.
     *
     * @param string $id Backup id that has just been written
     * @throws InvalidArgumentException When the raise cannot be named or queued
     */
    private function announceCreatedBackup(string $id): void
    {
        $sessionTokenHash = $this->currentInitiatorSessionTokenHash;
        if ($sessionTokenHash === null) {
            return;
        }

        $this->sendToAgent(
            HilosSignalConstants::HILOS_SESSION_TOAST_RAISE,
            new RaiseSessionToastSignalData(
                sessionTokenHash: $sessionTokenHash,
                addresseeUserId: $this->currentInitiatorUserId,
                message: "Backup \"{$id}\" is ready.",
                severity: SessionToastSeverity::SUCCESS,
                source: 'Backup',
                destination: self::BACKUP_PAGE_PATH,
            ),
        );
    }

    /**
     * Sends the addressed create-failure toast to an initiator, if there is one.
     *
     * This uncorrelated action_error can arrive after the create action's reply. Shared by
     * {@see finishRun()} and {@see refuseBackup()}. An unattended run has no initiator.
     *
     * @param ?string $initiator Connection to tell, or null when the run was unattended
     * @param string $id Backup id the notice is about
     * @param string $reason Person-facing cause from the creation failure catalog
     */
    private function sendFailureNotice(?string $initiator, string $id, string $reason): void
    {
        if ($initiator === null) {
            return;
        }

        $this->sendToUser(
            SignalConstants::ACTION_ERROR,
            $initiator,
            new PageActionErrorSignalData(
                HilosSignalConstants::BACKUP_CREATE,
                self::failureNotice($id, $reason),
            ),
        );
    }

    /**
     * Builds the one-line failure notice the requester is shown.
     *
     * The caller supplies the person-facing cause. The formatter bounds the detail to a
     * single line and retains the id the operator can use to find the full server diagnosis.
     *
     * @param string $id Backup id that failed
     * @param string $detail Person-facing failure detail
     * @return string Human-readable one-line notice
     */
    public static function failureNotice(string $id, string $detail): string
    {
        $firstLine = trim(explode("\n", $detail, 2)[0]);
        if (mb_strlen($firstLine) > self::NOTICE_DETAIL_LIMIT) {
            $firstLine = mb_substr($firstLine, 0, self::NOTICE_DETAIL_LIMIT - 1) . '…';
        }

        return $firstLine === '' ? "Backup {$id} failed" : "Backup {$id} failed: {$firstLine}";
    }

    /**
     * Delegates failure bookkeeping (partial-temp sweep + error sidecar) to the engine.
     *
     * @param string $id Backup id
     * @param BackupScope $scope Backup scope
     * @param int $durationSeconds Wall-clock time consumed before failing
     * @param string $reason Person-facing cause to store on the error record
     */
    private function recordFailure(string $id, BackupScope $scope, int $durationSeconds, string $reason): void
    {
        try {
            new BackupCreator()->recordFailure($id, $scope, $durationSeconds, $reason);
        } catch (Throwable $e) {
            $this->logCreateFailure("Failed to record backup failure for {$id}: " . $e->getMessage());
        }
    }

    /**
     * Keeps the full diagnosis and backup id on one physical agent log line.
     *
     * @param string $message Create failure message with the backup id
     */
    private function logCreateFailure(string $message): void
    {
        $this->logAgentError(strtr($message, ["\r" => '\r', "\n" => '\n']));
    }

    /**
     * Photographs the identities of the person who asked for the restore, before the swap.
     *
     * The numeric user id the page sent is worth nothing once the database under it is replaced -
     * the same id in another installation's archive belongs to somebody else - so it is turned
     * into (type, identifier) pairs here, while the database that knows the answer is still the
     * live one. After the restore those pairs are looked up in the new database, exactly as the
     * carried-over sessions are ({@see SessionCarrier}).
     *
     * Contained like the session snapshot: an announcement nobody could compose must not be the
     * reason a restore the operator asked for is refused before it starts.
     *
     * @param ?int $userId User id behind the requesting connection, or null when unattended
     * @return list<SessionIdentityRef> Identity pairs to recognize the initiator by (empty when none)
     */
    private function captureInitiatorIdentities(?int $userId): array
    {
        if ($userId === null) {
            return [];
        }

        try {
            $references = [];
            foreach (Hilos::$db->identities->listByUser($userId) as $identity) {
                $references[] = new SessionIdentityRef($identity->type, $identity->identifier);
            }

            return $references;
        } catch (WiringRefusal $refusal) {
            // Named apart from the rest, because an empty photograph is indistinguishable from a
            // person with no identities and the restore will not recognize whoever asked for it.
            // Not raised, though: the caller is the gate that arms the restore and reports by
            // returning a string, so a throw from the middle of it would leave the arming half
            // done with nobody told.
            $this->logAgentError('Restore cannot photograph the initiator identities here: ' . $refusal->getMessage());

            return [];
        } catch (Throwable $e) {
            $this->logAgentError('Restore could not photograph the initiator identities: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Photographs the live authenticated sessions before the child replaces the database.
     *
     * A snapshot that cannot be read must not stop a restore the operator asked for: the cost
     * of an empty one is that people log in again, which is nothing beside a restore that
     * refuses to run. Failures are therefore contained here rather than propagated.
     *
     * An empty snapshot taken while the node still holds connections is written down (HIL-664).
     * It is not an error and nothing is stopped by it, but "carried over 0" reads exactly like
     * an empty hall, and on 22.08.2026 that is what hid a real defect for as long as it took a
     * person to be logged out of their own restore.
     *
     * @return list<SessionCarryover> Sessions to re-create after the swap (empty when none could be read)
     */
    private function captureSessions(): array
    {
        try {
            $snapshot = SessionCarrier::capture();
        } catch (Throwable $e) {
            $this->logAgentError('Restore could not photograph live sessions: ' . $e->getMessage());

            return [];
        }

        $openConnections = Hilos::$rt?->connectionsSource()?->count() ?? 0;
        if ($snapshot === [] && $openConnections > 0) {
            $this->logAgentWarning(
                "Restore photographed no live sessions while {$openConnections} connection(s) are open"
            );
        }

        return $snapshot;
    }

    /**
     * Leaves the sessions photographed before the swap for the library that owns them (HIL-479,
     * HIL-969).
     *
     * This step used to WRITE those rows, from this agent, in this worker. The sessions table has
     * an owner now ({@see AbstractSessionsLibraryAgent}), and a restore is the one moment that
     * owner cannot be asked: the node is still frozen, every agent but this one is stopped, and a
     * frame sent to a stopped agent under a freeze is dropped where it is sent. So the picture is
     * left in {@see DeferredSessionCarryoverQueue}, and this agent offers it to the library from
     * its own tick ({@see DeferredQueueHandover}, HIL-846) until the library answers - which on this
     * path it can once the verification window, opened by the request that immediately follows
     * this call, has started it again.
     *
     * The number queued is the freeze-lift debt ({@see RestoreReleaseGate}): this agent waits for
     * the library's receipt before asking for the lift, instead of telling the master to hold a
     * reload frame. The wait lives here because the debt and the receipt already do.
     *
     * The re-hydrate announcement used to live here and has moved up to the finalizer (HIL-436):
     * it belongs to the swap, not to the sessions, so it has to happen on the failed branch too -
     * and it has to be waited for, which this step cannot do. By the time this runs, every process
     * has already confirmed re-reading, so the rows the library writes land on top of a database
     * everybody agrees about.
     *
     * Contained like the snapshot, and by the same reasoning as before: a restore that has already
     * succeeded is not undone, and the freeze is not held, because the logins could not be handed
     * over.
     */
    private function carryOverSessions(): void
    {
        $snapshot = $this->pendingCarryover ?? [];

        try {
            $deferred = DeferredSessionCarryoverQueue::defer($snapshot);
        } catch (Throwable $e) {
            $this->logAgentError('Restore could not hand the sessions over: ' . $e->getMessage());

            return;
        }

        $this->logAgentInfo("Restore left {$deferred} session(s) for the sessions library");
        $this->restoreReleaseGate->noteSessionsDeferred($deferred);
    }

    /**
     * Clears the in-flight run state back to idle (the lock is released).
     */
    private function resetRun(): void
    {
        $this->childProcess = null;
        $this->childStage = null;
        $this->placer = null;
        $this->placementDump = null;
        $this->journalSnapshotRequestId = null;
        $this->journalSnapshotAnswer = null;
        $this->journalSnapshotAskedAt = 0.0;
        $this->cronOrigin = null;
        $this->childProgressTail = '';
        $this->lastProgressBeat = 0.0;
        $this->runKind = null;
        $this->currentBackupId = null;
        $this->currentScope = null;
        $this->currentInitiator = null;
        $this->currentInitiatorRequestId = null;
        $this->currentInitiatorSessionTokenHash = null;
        $this->currentInitiatorUserId = null;
        $this->startedAt = 0.0;
        $this->timeoutSeconds = 0.0;
        $this->pendingRestoreId = null;
        $this->pendingRestoreFreezeAttemptId = null;
        $this->pendingRestoreScope = null;
        $this->pendingRestoreDecision = null;
        $this->pendingRestoreMigrationIndex = null;
        $this->pendingRestoreTimeout = 0.0;
        $this->pendingRestoreSince = 0.0;
        $this->pendingRestoreInitiator = null;
        $this->pendingRestoreInitiatorSessionTokenHash = null;
        $this->pendingRestoreInitiatorIdentities = null;
        $this->pendingRestoreJournalArchiveOmissions = [];
        $this->pendingCarryover = null;
        $this->pendingRehydrateId = null;
        $this->rehydrateChildSucceeded = false;
        $this->rehydrateDatabaseTouched = null;
        $this->rehydrateFailureDetail = null;
    }

    /**
     * Marks the runtime singleton as running and syncs the change to readers.
     *
     * @param string $id Backup id in progress
     * @param BackupScope $scope Scope in progress
     * @param ?int $estimatedSeconds How long the run is expected to take; null without history
     */
    private function markRuntimeRunning(string $id, BackupScope $scope, ?int $estimatedSeconds): void
    {
        $this->runtimeView()?->actions->markRunning($id, $scope, $estimatedSeconds);
    }

    /**
     * Clears the runtime singleton back to idle and syncs the change to readers.
     */
    private function clearRuntime(): void
    {
        $this->runtimeView()?->actions->clearRunning();
    }

    /**
     * Resolves the backup runtime singleton, or null when the project mounted none.
     *
     * A running backup agent with no runtime row is a forgotten activation step rather
     * than a subsystem switched off — the agent only exists because the project asked for
     * backups — so the miss is logged instead of passing silently.
     *
     * @return ?BackupRuntime Runtime singleton view, or null when it is not mounted
     */
    private function runtimeView(): ?BackupRuntime
    {
        $view = Hilos::$rt?->hilosBackupRuntime;
        if ($view instanceof BackupRuntime) {
            return $view;
        }

        $this->logAgentError(
            'Backup runtime singleton is not mounted: register it with $this->_stateItems['
            . StateBackupRuntime::RT_ITEM
            . '] = BackupRuntime::create() in the project RtContext::configure()',
        );

        return null;
    }

    /**
     * Resolves the restore runtime singleton, or null when the project mounted none.
     *
     * The same forgotten-activation logic as {@see runtimeView()}: the agent only exists
     * because the project declared the backup feature, and that mount carries this row.
     *
     * @return ?RestoreRuntime Restore runtime singleton view, or null when it is not mounted
     */
    private function restoreView(): ?RestoreRuntime
    {
        $view = Hilos::$rt?->hilosRestoreRuntime;
        if ($view instanceof RestoreRuntime) {
            return $view;
        }

        $this->logAgentError(
            'Restore runtime singleton is not mounted: declaring HilosFeature::BACKUP mounts '
            . StateRestoreRuntime::RT_ITEM
            . ' via BackupFeature::mount(); the project runtime context must not replace it',
        );

        return null;
    }

    /**
     * Rescans the storage tree and brings the runtime index in line with it.
     *
     * The one place the index is rebuilt, called from six of them - start, the watch's own
     * verdict on a tick, a forced prune, a keep change, a finished run and a refused one -
     * which is why the watch ordering lives INSIDE it rather than around each caller.
     *
     * **Discard first, scan second, reconcile the watch last.** Discarding says "everything
     * reported so far is about to be observed by this very scan", so the agent's own writes do
     * not buy a second pass; a foreign write that lands before the discard is caught by the
     * scan itself and one that lands after it is still queued for the next tick, so no ordering
     * loses a change and the worst case is one redundant scan. Reconciling afterwards is what
     * puts a scope directory created since the last pass under watch - they are made lazily
     * ({@see BackupCreator}), so the watched set is state rather than a one-off decision.
     *
     * The log lines are written only when something moved, because the periodic pass runs every
     * few minutes forever: an unconditional line would bury the interesting one under hundreds
     * of identical ones a day. Beside the sync line goes one line per node holding archives this
     * agent cannot reach - the aggregate a single out-of-reach row cannot give, and the one
     * sentence that tells an operator after a failover where the old archives went.
     */
    private function refreshHistory(): void
    {
        $this->discardDirectoryChanges();

        $result = new BackupHistoryScanner()->scan(Hilos::$env[EnvConstants::BACKUP_DIR]->string());
        $histories = $this->historiesView();
        $changes = $histories?->actions->syncToScan($result->metadatas, $this->nodeId) ?? 0;
        $this->reportAnomalies($result);

        if ($changes > 0 || $result->anomalies !== []) {
            $this->logAgentInfo(sprintf(
                'Backup index synced: %d entries, %d changed, %d anomalies',
                count($result->metadatas),
                $changes,
                count($result->anomalies),
            ));
            foreach (self::outOfReachByNode($histories ?? []) as $holder => $count) {
                $this->logAgentInfo("Backup index: {$count} archives on node {$holder} are out of reach from here");
            }
        }

        $this->watchDirectories($this->watchedBackupDirectories());
    }

    /**
     * The storage directories whose changes this agent has to notice.
     *
     * The backup root and one directory per {@see BackupScope} under it. The root is in the
     * set because scope directories are created lazily ({@see BackupCreator}) - the first
     * archive of a scope creates its directory, and only a watch on the root reports that.
     * A scope directory that is not there yet is left out rather than created: the watch is an
     * observer, and a directory this agent made just to look at it would be indistinguishable
     * from storage a writer had prepared.
     *
     * @return list<string> Absolute paths of the directories to watch, root first
     * @throws EnvException When the backup root is missing or cannot be read as a string
     */
    private function watchedBackupDirectories(): array
    {
        $root = Hilos::$env[EnvConstants::BACKUP_DIR]->string();
        if ($root === '' || !is_dir($root)) {
            return [];
        }

        $directories = [$root];
        foreach (BackupScope::cases() as $scope) {
            $directory = $root . DIRECTORY_SEPARATOR . $scope->value;
            if (is_dir($directory)) {
                $directories[] = $directory;
            }
        }

        return $directories;
    }

    /**
     * Snapshots the archives this node's disk holds as a plain list of index rows.
     *
     * The single reader used by both rotation ({@see pruneHistory()}) and the space estimate
     * ({@see admitBySpace()}): the RT collection is walked once, so both consumers see the same
     * set. Empty when runtime state or the index is unavailable.
     *
     * Rows out of reach are left out, and that is what keeps every consumer honest about a local
     * directory: rotation never selects an archive that is not on this disk, the byte ceiling
     * counts only the bytes that are, and the estimates and the shipping plan are read from runs
     * taken here. Counting a node this agent cannot see would make the store refuse runs over an
     * overflow it could never relieve.
     *
     * @return list<BackupHistory> Index rows of the archives this node holds
     */
    private function indexRows(): array
    {
        $histories = $this->historiesView();
        if ($histories === null) {
            return [];
        }

        $rows = [];
        foreach ($histories as $row) {
            if ($row->reachable) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * Names the node holding an archive this agent cannot reach.
     *
     * The one question the three operator requests - restore, delete, keep pin - ask before they
     * touch anything, so an archive on another node's disk is refused by name instead of failing
     * somewhere in the filesystem.
     *
     * @param string $id Backup id
     * @return ?string Node holding the archive when it is out of reach; null when it is reachable or not indexed
     */
    private function unreachableHolder(string $id): ?string
    {
        $histories = $this->historiesView();
        if ($histories === null) {
            return null;
        }

        $row = $histories[$id];
        if ($row === null || $row->reachable) {
            return null;
        }

        return $row->nodeId;
    }

    /**
     * Counts the out-of-reach archives of the index per node holding them.
     *
     * @param iterable<BackupHistory> $rows Index rows
     * @return array<string, int> Out-of-reach archive count keyed by holding node, in first-seen order
     */
    private static function outOfReachByNode(iterable $rows): array
    {
        $counts = [];
        foreach ($rows as $row) {
            if (!$row->reachable && $row->nodeId !== null) {
                $counts[$row->nodeId] = ($counts[$row->nodeId] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * Applies the retention policy to the runtime index: deletes pruned backups and their rows.
     *
     * Runs against the just-rebuilt index (files=truth, RT=index) in two steps. First the age
     * ladder ({@see BackupPruner::selectForDeletion()}) plans its keep-set on the project clock,
     * HILOS_PROJECT_TIME_ZONE, never on the process one, which is UTC; then the byte ceiling
     * ({@see BackupPruner::selectForCeiling()}) plans over what the ladder kept, so a store that
     * outgrew its disk is thinned even when the ladder wanted to keep everything - which is
     * exactly the case the ceiling exists for. Both steps delete through the same path: the
     * archive and sidecar go, then the index row, so the runtime index stays the mirror of
     * storage. Any failure is logged and swallowed - rotation must never take down the daemon loop.
     *
     * The ceiling is soft: when everything deletable is gone and the store is still over, the pass
     * says so in the agent log and stops. It never takes a pin or a scope's last backup to reach
     * the number; the overflow is met by the free-space gate refusing the next run, which an
     * operator can read on an error row. Being soft, it also accounts for itself: both its lines
     * name the backups they are about - the ids it took, and the guards that held the rest with
     * their rows and bytes - because these are restore points the retention policy meant to keep.
     *
     * @return int Number of backups pruned this pass, both steps counted (0 when nothing was
     *     rotated or on failure)
     */
    private function pruneHistory(): int
    {
        $histories = $this->historiesView();
        if ($histories === null) {
            return 0;
        }

        try {
            $policy = BackupRetentionPolicy::fromEnv();
            $pruner = new BackupPruner();
            $rows = $this->indexRows();
            $root = Hilos::$env[EnvConstants::BACKUP_DIR]->string();

            $doomed = $pruner->selectForDeletion(
                $rows,
                $policy,
                new DateTimeZone(Hilos::$env[EnvConstants::HILOS_PROJECT_TIME_ZONE]->string()),
                new DateTimeImmutable(),
            );
            $pruned = [];
            $unmarked = [];
            foreach ($doomed as $row) {
                if (!$pruner->deleteStored($row, $root)) {
                    $unmarked[] = $row->getId();
                }
                $histories->actions->forget($row->getId());
                $pruned[$row->getId()] = true;
            }
            if ($pruned !== []) {
                $this->logAgentInfo(sprintf(
                    'Backup rotation pruned %d entries: %s',
                    count($pruned),
                    implode(', ', array_keys($pruned)),
                ));
            }
            if ($unmarked !== []) {
                $this->logAgentWarning(sprintf(
                    'Backup rotation left extra copies on the receiver '
                    . '(deletion marker could not be written): %s',
                    implode(', ', $unmarked),
                ));
            }

            $survivors = array_values(array_filter(
                $rows,
                static fn(BackupHistory $row): bool => !isset($pruned[$row->getId()]),
            ));
            // Asked as "is there a destination that can be shipped to", not "does the value
            // parse": the awaiting_shipment guard holds a row until its copy has left, so an
            // installation whose destination parses and serves nothing would hold every row for
            // ever and the ceiling could never free the disk. A recipient set that is configured
            // and unusable is a new way into exactly that state, which is why the question is
            // sharpened here rather than left as it was.
            $plan = $pruner->selectForCeiling(
                $survivors,
                $policy->maxTotalBytes,
                $this->usableShipTarget(),
            );
            $overflow = $plan->doomed;
            $freed = $pruner->occupiedBytes($overflow);
            $stored = $pruner->occupiedBytes($survivors) - $freed;
            $evicted = [];
            $unmarked = [];
            foreach ($overflow as $row) {
                if (!$pruner->deleteStored($row, $root)) {
                    $unmarked[] = $row->getId();
                }
                $histories->actions->forget($row->getId());
                $evicted[$row->getId()] = true;
            }
            if ($evicted !== []) {
                $this->logAgentInfo(sprintf(
                    'Backup ceiling pruned %d entries (freed %d bytes, store %d of %d): %s',
                    count($evicted),
                    $freed,
                    $stored,
                    $policy->maxTotalBytes,
                    implode(', ', array_keys($evicted)),
                ));
            }
            if ($unmarked !== []) {
                $this->logAgentWarning(sprintf(
                    'Backup ceiling left extra copies on the receiver '
                    . '(deletion marker could not be written): %s',
                    implode(', ', $unmarked),
                ));
            }
            if ($policy->maxTotalBytes > 0 && $stored > $policy->maxTotalBytes) {
                $this->logAgentError($this->ceilingOverflowLine($stored, $policy->maxTotalBytes, $plan->spared));
            }

            if ($pruned !== [] || $evicted !== []) {
                // Same reason as the manual delete: rotation is mirrored, which is also why `keep`
                // needs no remote meaning - it protects from rotation, and rotation travels. The
                // ceiling rides the same wire, so what it thins here it thins on the receiver too.
                $this->armMirrorPass();
            }

            return count($pruned) + count($evicted);
        } catch (Throwable $e) {
            $this->logAgentError('Backup rotation failed: ' . $e->getMessage());

            return 0;
        }
    }

    /**
     * Builds the line the agent logs when the store is still over its ceiling.
     *
     * The line names what holds the disk RIGHT NOW rather than the guards that might apply, so an
     * operator reading it is sent at the cause instead of at the pins. An empty tally - the store
     * is over, yet nothing was spared - ends the line after "deletable": a colon into nothing
     * would read as a truncated log.
     *
     * @param int $stored Bytes the store occupies after the pass
     * @param int $ceilingBytes Total byte ceiling
     * @param list<BackupCeilingSpare> $spared What held the rest, heaviest first
     * @return string Line for the agent error log
     */
    private function ceilingOverflowLine(int $stored, int $ceilingBytes, array $spared): string
    {
        $head = sprintf(
            'Backup store still exceeds the ceiling: %d bytes stored, ceiling %d, nothing further is deletable',
            $stored,
            $ceilingBytes,
        );
        if ($spared === []) {
            return $head;
        }

        $parts = [];
        foreach ($spared as $spare) {
            $parts[] = sprintf('%s ×%d (%d bytes)', $spare->guard->logLabel(), $spare->count, $spare->bytes);
        }

        return $head . ': ' . implode(', ', $parts);
    }

    /**
     * Resolves the backup index, or null when the project mounted none.
     *
     * The agent's single door to the index, for reads as much as for writes. Every write goes
     * through this view's actions rather than the state collection: the actions are what put a
     * create / update / delete on the RT sync wire, and this agent runs on its own monopolistic
     * worker while the backup page is served by another. Written any other way the index would
     * exist in this process and nowhere else — no other worker, and no browser table, would
     * ever see a backup.
     *
     * The same forgotten-activation logic as {@see runtimeView()}. The `??` is what makes an
     * unmounted index a null rather than a throw: it asks the runtime context's `__isset()`
     * first, where a bare read would raise RtCollectionNotFoundException.
     *
     * @return ?BackupHistories Backup index view, or null when it is not mounted
     */
    private function historiesView(): ?BackupHistories
    {
        $view = Hilos::$rt?->hilosBackupHistories ?? null;
        if ($view !== null) {
            return $view;
        }

        $this->logAgentError(
            'Backup index is not mounted: declaring HilosFeature::BACKUP mounts '
            . StateBackupHistory::RT_COLLECTION
            . ' via BackupFeature::mount(); the project runtime context must not replace it',
        );

        return null;
    }

    /**
     * Logs each scan anomaly at its severity; anomalies never fail the scan.
     *
     * @param BackupScanResult $result Scan result whose anomalies are logged
     */
    private function reportAnomalies(BackupScanResult $result): void
    {
        foreach ($result->anomalies as $anomaly) {
            $message = "Backup scan anomaly [{$anomaly->type->value}] at {$anomaly->path}";
            if ($anomaly->type->isError()) {
                $this->logAgentError($message);
            } else {
                $this->logAgentWarning($message);
            }
        }
    }

    /**
     * What the child process said on stderr, trimmed. A child that said nothing
     * and no child at all are the same thing to the caller: there is no detail to
     * append to the failure reason.
     *
     * @return ?string Trimmed stderr text, or null when there is none
     */
    private function childStdErr(): ?string
    {
        if ($this->childProcess === null) {
            return null;
        }

        $stderr = trim($this->childProcess->getStdErr());

        return $stderr === '' ? null : $stderr;
    }
}
