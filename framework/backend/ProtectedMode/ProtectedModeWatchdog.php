<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Closure;
use DateTimeImmutable;
use Generator;
use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Cluster\LeadershipTerm;
use Hilos\Cluster\NodeName;
use Hilos\Cluster\Peer\Topic\FreezeBarrierRoster;
use Hilos\Cluster\Peer\Topic\FreezePayloadRetirement;
use Hilos\Constants\AgentConstants;
use Hilos\Constants\CliCommands;
use Hilos\Constants\EnvConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Constants\TimeConstants;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\EventLoop\ReadyWork;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Log\PreparedAgentErrorLine;
use Hilos\Mail\Template\ProtectedModeClearedMailTemplate;
use Hilos\Mail\Template\ProtectedModeStuckMailTemplate;
use Hilos\ProtectedMode\DTO\ProtectedModeWatchdogSnapshot;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Runtime\RtPreparedDraft;
use Hilos\Runtime\RtRowValues;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\View\Item\ProtectedModeRuntime;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Worker\WorkerCircleWork;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Utils\Logger;
use LogicException;
use SplQueue;
use Throwable;
use WeakReference;

/**
 * ProtectedModeWatchdog - notices that a node has been frozen with nothing happening behind it.
 *
 * **It never lifts a freeze.** It detects and it tells a person, and that is the whole of it. A
 * watchdog cannot tell "the initiator hung" from "the initiator is in the middle of the import",
 * and opening a node onto a half-written database is the single failure protected mode exists to
 * prevent - so lifting on a timeout would reintroduce by the back door what the operator ladder
 * removed on purpose. Not even the safe-looking case is excepted: a leader stuck in activating
 * never handed out ready and destroyed nothing, and it is still only reported. One rule, no
 * phase-by-phase branching, because the person reading the alert at 3am has to be able to predict
 * what the system did without it. The only exception from SILENT stands on what kind of window is
 * on the row (manual maintenance), rather than on a phase, and lifts nothing.
 *
 * **It runs on the master, and there is no choice about that.** During a freeze every agent but
 * the initiator is stopped, so a watchdog agent would either be stopped along with them or be the
 * very process it is watching. The master is the one process the freeze does not touch, and it
 * already owns the freeze row. {@see DaemonManager} ticks it from the main loop under the same
 * leader gate the cron check uses - a deadline only has to be noticed within one iteration - and
 * the master's own constraints carry over unweakened: this class reads memory, writes nothing at
 * all (not the row, not the database) and makes no blocking call.
 *
 * **What it keeps between ticks** is a fingerprint of the freeze it is watching (the operation and
 * the moment it began), the verdict it last reported, and the two facts that cannot be re-derived
 * from the row later: that the initiator agent stopped, and that the freeze came back from disk
 * with the daemon. Both are held against the fingerprint they belong to rather than as bare flags,
 * so a fact learned before the first tick is not lost when that tick adopts the freeze, and one
 * left over from a previous freeze can never be read as this one's. An inactive observation
 * ends the current judgment; an all-clear owed to the observers keeps the original alarm
 * history until it is sent. The master keeps the worker's latest setting between freezes.
 *
 * **A cluster caveat worth knowing.** Only the leader watches, and the stop of an initiator agent
 * is reported to the master of the node hosting it. When the initiator sits on a follower the
 * leader never hears that stop and falls back on {@see ProtectedModeStuckVerdict::SILENT}: a dead
 * initiator stops marking progress, so the freeze is still reported, just after the threshold
 * instead of at once.
 */
final class ProtectedModeWatchdog implements ProtectedModeAgentStopSink, ProtectedModeSettingsSink
{
    /** @var string Agent id this watchdog's own log lines are filed under */
    public const string LOG_AGENT_ID = 'protected-mode-watchdog';

    /**
     * @var int Seconds a quiesce round may stay open when the configured timeout cannot be read
     *
     * Not the catalog default under another name: that one is the value an operator may tune, this
     * one is what a node falls back on when the tuning itself is unreadable, and the two would move
     * for different reasons.
     */
    private const int QUIESCE_TIMEOUT_FALLBACK_SECONDS = 30;

    /** @var int Seconds a freeze may stay silent when the configured timeout cannot be read */
    private const int SILENCE_TIMEOUT_FALLBACK_SECONDS = 600;

    /** @var int Seconds between reminders when the configured interval cannot be read */
    private const int ALERT_INTERVAL_FALLBACK_SECONDS = 900;

    /** First integer epoch second satisfying a strict timeout comparison. */
    private const int STRICT_TIMEOUT_STEP_SECONDS = 1;

    /** @var int Seconds in a minute, for rendering a duration a person reads */
    private const int SECONDS_PER_MINUTE = 60;

    /** @var int Minutes in an hour, for rendering a duration a person reads */
    private const int MINUTES_PER_HOUR = 60;

    /** @var string What a node that can name itself neither way is called in an alert */
    private const string UNNAMED_NODE = '(unnamed node)';

    /** @var string What an operation with no name on the row is called in a log line */
    private const string UNNAMED_OPERATION = ProtectedModeWatchdogFreeze::UNNAMED_OPERATION;

    /**
     * @var string What an initiator the row does not name is called in a log line
     *
     * Its own constant rather than a share of {@see UNNAMED_OPERATION}: the two happen to read the
     * same today and answer different questions, so one would have to be reworded without the other.
     */
    private const string UNNAMED_INITIATOR = '(unnamed)';

    private const string QUIESCE_WITHOUT_NAMES = 'at least one node never confirmed the freeze';
    private const string QUIESCE_WITH_NAMES = 'these nodes never confirmed the freeze: ';
    private const string QUIESCE_NODE_SEPARATOR = ', ';
    private const string STUCK_LOG_PHASE_PREFIX = "' on phase '";
    private const string STUCK_LOG_PROBLEM_PREFIX = "' is stuck: ";
    private const string STUCK_LOG_SUFFIX = '. It will not be lifted automatically - the '
        . 'data here may be half-written, and that decision belongs to a person';

    /** @var ?string Fingerprint of the freeze being watched, or null when no freeze stands */
    private ?ProtectedModeWatchdogFreeze $freeze = null;

    /** @var int Epoch seconds this process began or inherited the round it is watching */
    private int $freezeSeenAt = 0;

    /** @var ?string Fingerprint of the freeze whose initiator agent was reported stopped */
    private ?ProtectedModeWatchdogFreeze $initiatorLostFor = null;

    /** @var ?string Fingerprint of the freeze this process came up holding, restored from disk */
    private ?ProtectedModeWatchdogFreeze $restoredFromDiskFor = null;

    /** @var ?bool Last manual-restart setting told by a worker; null until the first report */
    private ?bool $manualRestartIsNormal = null;

    /** @var ?string Fingerprint whose routine restart was already logged */
    private ?ProtectedModeWatchdogFreeze $quietRestartNotedFor = null;

    /** @var ?ProtectedModeStuckVerdict Verdict already reported for this freeze, or null when none */
    private ?ProtectedModeStuckVerdict $reported = null;

    /** @var ?int Quiesce threshold in seconds, read from the environment once and kept */
    private ?int $quiesceTimeout = null;

    /** @var ?int Silence threshold in seconds, read from the environment once and kept */
    private ?int $silenceTimeout = null;

    /** @var ?int Reminder interval in seconds, read from the environment once and kept */
    private ?int $alertInterval = null;

    /** @var ?int Epoch seconds the alarm about this freeze was first raised, or null when none was */
    private ?int $alarmRaisedAt = null;

    /** @var ?string Operation the freeze protects, kept for the all-clear the lift clears the row before */
    private ?string $alarmOperation = null;

    /** @var ?int Epoch seconds the freeze began, kept for the same reason */
    private ?int $alarmFrozenSince = null;

    /** @var ?int Epoch seconds the initiator agent was found gone, or null while it is not */
    private ?int $initiatorLostAt = null;

    private ?float $quiesceDeadline = null;

    private ?int $silenceBasis = null;

    private ?float $silenceDeadline = null;

    private ?float $reminderDeadline = null;

    private ?EventLoopTimer $timer = null;

    private ?ReadyWork $work = null;

    private ?Closure $eligible = null;

    private ?Closure $publish = null;

    /** @var ?Closure(ProtectedModeRuntime, ProtectedModeWatchdogSnapshot, RtRowValues): Generator<int, int> */
    private ?Closure $publishPrepared = null;

    /** @var ?array<mixed> Current row, generation, decision and pending revision for parked work */
    private ?array $diagnosticBasis = null;

    /** @var ?Generator<int, int, mixed, array{RtRowValues, ?string}> Pending RT list and notice text */
    private ?Generator $diagnosticPreparation = null;

    /** @var ?array{RtRowValues, ?string} Ready RT list and problem for this basis */
    private ?array $diagnostic = null;

    private ?ProtectedModeDiagnosticWrite $diagnosticPublication = null;

    private ?WorkerCircleWork $rtWork = null;

    /** @var ?array{ProtectedModeWatchdogFreeze, ?ProtectedModeWatchdogFreeze, ?ProtectedModeWatchdogFreeze} Checked fingerprint sources */
    private ?array $observationBasis = null;

    /** @var ?Generator<int, int> Retained exact fingerprint comparison */
    private ?Generator $observation = null;

    /** @var ?Generator<int, int, mixed, array{?PreparedAgentErrorLine, array<string, mixed>}> Notice under the current judgment */
    private ?Generator $notice = null;

    /** @var ?Generator<int, ?int> Reminder waiting for its first handoff under the current judgment */
    private ?Generator $reminder = null;

    /** @var ?Generator<int, ?int> Delivery already owed to its original recipients */
    private ?Generator $delivery = null;

    /** @var ?Generator<int, ?int> Lift already observed, ordered after any earlier delivery */
    private ?Generator $liftedNotice = null;

    /** @var SplQueue<Generator<int, int>> Detached long strings awaiting paid release */
    private readonly SplQueue $retirement;

    /** @var ?array<mixed> Watchdog fields installed by the completed ordinary update */
    private ?array $diagnosticPublishedBasis = null;

    private int $bindingGeneration = 0;

    private bool $checkReady = true;

    /**
     * @param ProtectedModeAlertNotifier $notifier Channel the alarm goes out on, beside the log line
     */
    public function __construct(
        private readonly ProtectedModeAlertNotifier $notifier = new ProtectedModeAlertNotifier(),
    ) {
        $this->retirement = new SplQueue();
    }

    /**
     * Rebinds native handles without renewing any observed freeze or alarm deadline.
     * Both callbacks must weakly address their owner; the timer only cues guarded work.
     *
     * @param EventLoop $loop Existing master loop
     * @param Closure(): bool $eligible Current leader or standalone verdict
     * @param Closure(ProtectedModeWatchdogSnapshot): void $publish Synchronous item-action publisher
     * @param ?Closure(ProtectedModeRuntime, ProtectedModeWatchdogSnapshot, RtRowValues): Generator<int, int|RtPreparedDraft> $publishPrepared
     *     Portioned item-action publisher on the master
     * @param ?WorkerCircleWork $rtWork Existing owner of the ordinary RT capacity wake
     */
    public function attachEventLoop(
        EventLoop $loop, Closure $eligible, Closure $publish, ?Closure $publishPrepared = null, ?WorkerCircleWork $rtWork = null,
    ): void {
        $this->detachEventLoop();
        $this->eligible = $eligible;
        $this->publish = $publish;
        $this->publishPrepared = $publishPrepared;
        $this->rtWork = $rtWork;
        $owner = WeakReference::create($this);
        $generation = $this->bindingGeneration;
        $this->work = $loop->createReadyWork(static function () use ($owner, $generation): void {
            $watchdog = $owner->get();
            if ($watchdog !== null && $watchdog->bindingGeneration === $generation) {
                $watchdog->checkReady = true;
            }
        });
        $this->timer = $loop->createTimer(static function () use ($owner, $generation): void {
            $watchdog = $owner->get();
            if ($watchdog !== null && $watchdog->bindingGeneration === $generation) {
                $watchdog->noteChanged();
            }
        });
        $this->noteChanged();
    }

    /** Cancels old activations, retaining first observation, sticky facts and mail history. */
    public function detachEventLoop(): void
    {
        ++$this->bindingGeneration;
        $this->timer?->close();
        $this->timer = null;
        $this->work?->close();
        $this->work = null;
        $this->eligible = null;
        $this->publish = null;
        $this->clearDiagnostic();
        $this->publishPrepared = null;
        $this->observation = null;
        $this->observationBasis = null;
        $this->rtWork = null;
    }

    /** @return bool Whether a fact or native deadline still owes its guarded phase */
    public function hasReadyWork(): bool
    {
        return $this->checkReady;
    }

    /** Facts coalesce; an occupied row or an already reported alarm is not runnable work. */
    public function noteChanged(): void
    {
        $this->checkReady = true;
        $this->work?->markReady();
    }

    /**
     * Consumes one fact under the master's existing guard and current role check.
     *
     * @param ?float $wallNow Paired epoch observation, current clock by default
     * @param ?float $monotonicNow Paired process observation, current clock by default
     * @param ?RtWorkBudget $budget Current shared freeze dispatch, absent for synchronous observation
     * @throws InvalidArgumentException Never: diagnostic step costs are nonnegative
     * @throws InvalidFormatException When a prepared RT value has the wrong shape
     * @throws LogicException When the RT writer lifetime is violated
     * @throws EnvException When the cluster flag is unreadable
     * @throws EventLoopException When the next original deadline cannot be armed or canceled
     * @throws HilosException When the text policy or item-action publisher refuses
     */
    public function dispatchReady(?float $wallNow = null, ?float $monotonicNow = null, ?RtWorkBudget $budget = null): void
    {
        if (!$this->checkReady || $this->eligible === null) {
            return;
        }
        $this->checkReady = false;
        $this->work?->cancel();
        if ($budget !== null) {
            $this->advanceRetirement($budget, 1);
        }
        if (!(($this->eligible)())) {
            $this->clearDiagnostic();
            $this->timer?->armAt(null);
            if ($budget !== null) {
                $this->advanceIssuedNotices($budget);
                $this->finishRetirementPass($budget);
            }
            return;
        }

        $wallNow ??= microtime(true);
        $monotonicNow ??= hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
        if ($budget !== null && $this->publishPrepared !== null) {
            $this->dispatchNative($budget, $monotonicNow, $wallNow);
            return;
        }
        $snapshot = $this->tick((int)$wallNow, $monotonicNow, $wallNow);
        if ($snapshot !== null && $this->publish !== null && ($this->eligible)()) {
            ($this->publish)($snapshot);
        }
    }

    /**
     * Judges the freeze this node is under, and reports it the first time it is found stuck.
     *
     * The clock is passed in rather than read here, as {@see AgentManagerDaemon::pollReHydrateVerdict()}
     * takes it, so the thresholds are exercisable without waiting them out.
     *
     * A verdict is reported once, not once per tick: a stuck freeze holds for as long as the
     * operator takes to answer it, and a line per loop iteration would bury the alert in its own
     * repetition. What does report again is an escalation - a freeze reported silent whose
     * initiator is then found gone says so, because it is a stronger statement about the same node.
     *
     * @param int $now Epoch seconds to judge against
     * @param ?float $monotonicNow Paired process observation; synthetic epoch axis by default
     * @param ?float $wallNow Paired fractional epoch observation; integer observation by default
     * @return ?ProtectedModeWatchdogSnapshot Current judgment and configuration, or null without runtime state
     * @throws HilosException When the server text policy cannot be resolved
     * @throws InvalidFormatException When stored operation pages are malformed
     * @throws EventLoopException When the nearest native deadline cannot be armed or canceled
     * @throws LogicException When a retained row lease has closed
     */
    public function tick(int $now, ?float $monotonicNow = null, ?float $wallNow = null): ?ProtectedModeWatchdogSnapshot
    {
        $monotonicNow ??= (float)$now;
        $wallNow ??= (float)$now;
        try {
            return $this->observe($now, $monotonicNow, $wallNow);
        } finally {
            $this->armNextDeadline($monotonicNow);
        }
    }

    /**
     * @param int $now Epoch seconds for existing mail and log text
     * @param float $monotonicNow Process observation for private waits
     * @param float $wallNow Fractional epoch paired with the process observation
     * @return ?ProtectedModeWatchdogSnapshot Current judgment, absent with no row
     * @throws InvalidFormatException When stored operation pages are malformed
     * @throws LogicException When a retained row lease has closed
     */
    private function observe(int $now, float $monotonicNow, float $wallNow): ?ProtectedModeWatchdogSnapshot
    {
        $view = $this->freezeRow();
        if ($view === null || $view->phase === StateProtectedModeRuntime::PHASE_INACTIVE) {
            $this->reportLifted($now);
            $this->forgetFreeze();
            $verdict = null;
        } else {
            foreach ($this->prepareObservation(self::fingerprintOf($view), $now) as $_) {
            }
            $verdict = $this->observeVerdict($view, $now, $monotonicNow, $wallNow);
        }
        if ($view === null) {
            return null;
        }
        $this->announceVerdict($view, $verdict, $now, $monotonicNow, $wallNow);
        return $this->snapshot($verdict, $this->pendingRosterFor($verdict)?->nodeIds ?? []);
    }

    /**
     * @param ProtectedModeRuntime $view Currently occupied row with a checked fingerprint
     * @param int $now Epoch seconds for existing text and alarm history
     * @param float $monotonicNow Process observation for private waits
     * @param float $wallNow Fractional epoch paired with the process observation
     * @return ?ProtectedModeStuckVerdict Current judgment
     */
    private function observeVerdict(ProtectedModeRuntime $view, int $now, float $monotonicNow, float $wallNow): ?ProtectedModeStuckVerdict
    {
        $this->quiesceDeadline ??= $monotonicNow
            + ($this->freezeSeenAt + $this->quiesceTimeoutSeconds() + self::STRICT_TIMEOUT_STEP_SECONDS - $wallNow);
        $silenceBasis = $this->lastSignOfLife($view);
        if ($silenceBasis !== $this->silenceBasis) {
            $this->silenceBasis = $silenceBasis;
            $this->silenceDeadline = $monotonicNow
                + ($silenceBasis + $this->silenceTimeoutSeconds() + self::STRICT_TIMEOUT_STEP_SECONDS - $wallNow);
        }
        $this->noteQuietRestart($view);

        $verdict = $this->judge($view, $monotonicNow);
        if ($verdict === null && $this->restoredFromDiskFor === $this->freeze
            && $view->isManualMaintenanceWindow() && $this->manualRestartIsNormal === true) {
            // Keep the all-clear history when re-arming a routine manual restart.
            $this->reported = null;
        }

        if ($verdict === ProtectedModeStuckVerdict::INITIATOR_LOST && $this->initiatorLostAt === null) {
            // Stamped on the tick that notices rather than in the stop itself, which is the same
            // moment to within one iteration of the daemon loop and keeps every clock this class
            // reasons with arriving through one door.
            $this->initiatorLostAt = $now;
        }
        return $verdict;
    }

    /**
     * @param ProtectedModeRuntime $view Row still authorizing the current judgment
     * @param ?ProtectedModeStuckVerdict $verdict Current cause, or null while clear
     * @param int $now Epoch seconds at actual delivery
     * @param float $monotonicNow Process observation for reminder deadlines
     * @param float $wallNow Fractional epoch paired with the process observation
     */
    private function announceVerdict(
        ProtectedModeRuntime $view, ?ProtectedModeStuckVerdict $verdict, int $now, float $monotonicNow, float $wallNow,
    ): void {
        if ($verdict === null) {
            return;
        }
        $isNews = $verdict !== $this->reported;
        if (!$isNews && !$this->reminderIsDue($monotonicNow)) {
            return;
        }

        $this->rememberAlarm($view, $verdict, $view->operation, $now, $monotonicNow, $wallNow);
        $problem = $this->problem($verdict, $view, $now);
        if ($isNews) {
            // Written before the mail and independently of it: it is the one report that cannot
            // fail. A reminder is not repeated here - the log already carries the alarm, and the
            // repetition exists for the mailbox, not for the file.
            Logger::logAgentError(self::LOG_AGENT_ID, self::stuckLogLine($view, $problem));
        }

        $this->notifier->notifyStuck($this->stuckParams($view, $problem, $now, still: !$isNews));
    }

    /**
     * @param ProtectedModeRuntime $view Occupied row
     * @param ProtectedModeStuckVerdict $verdict Notice being issued
     * @param ?string $operation Prepared operation text
     * @param int $now Epoch seconds at issue
     * @param float $monotonicNow Paired monotonic observation
     * @param float $wallNow Paired fractional epoch observation
     */
    private function rememberAlarm(
        ProtectedModeRuntime $view, ProtectedModeStuckVerdict $verdict, ?string $operation, int $now, float $monotonicNow, float $wallNow,
    ): void {
        $this->reported = $verdict;
        $this->alarmRaisedAt ??= $now;
        $this->retireText($this->alarmOperation);
        $this->alarmOperation = $operation;
        $this->alarmFrozenSince = self::startedSeconds($view) ?? $this->freezeSeenAt;
        $this->scheduleReminder($now, $monotonicNow, $wallNow);
    }

    /**
     * @param int $now Epoch seconds at issue
     * @param float $monotonicNow Paired monotonic observation
     * @param float $wallNow Paired fractional epoch observation
     */
    private function scheduleReminder(int $now, float $monotonicNow, float $wallNow): void
    {
        $this->reminderDeadline = $monotonicNow + ($now + $this->alertIntervalSeconds() - $wallNow);
    }

    /**
     * @param RtWorkBudget $budget Shared freeze allowance for this dispatch
     * @param float $monotonicNow Process observation for private waits
     * @param float $wallNow Fractional epoch paired with the process observation
     * @throws InvalidArgumentException Never: diagnostic step costs are nonnegative
     * @throws InvalidFormatException When a prepared RT value has the wrong shape
     * @throws LogicException When the RT writer lifetime is violated
     * @throws EnvException When the cluster flag is unreadable
     * @throws EventLoopException When the next original deadline cannot be armed or canceled
     * @throws HilosException When the text policy or the item-action publisher refuses
     */
    private function dispatchNative(RtWorkBudget $budget, float $monotonicNow, float $wallNow): void
    {
        try {
            $now = (int)$wallNow;
            $view = $this->freezeRow();
            $verdict = null;
            $observed = true;
            if ($view === null) {
                $this->observation = null;
                $this->observationBasis = null;
            } elseif ($view->phase === StateProtectedModeRuntime::PHASE_INACTIVE) {
                if ($this->alarmRaisedAt !== null) {
                    $this->liftedNotice = $this->prepareLiftedNotice(
                        $now,
                        $this->alarmOperation ?? self::UNNAMED_OPERATION,
                        $this->alarmFrozenSince ?? $now,
                        $this->alarmRaisedAt,
                        self::nodeIdentity(),
                    );
                }
                $this->forgetFreeze();
            } else {
                $observed = $this->observeNativeFreeze($view, $budget, $now);
                if ($observed) {
                    $verdict = $this->observeVerdict($view, $now, $monotonicNow, $wallNow);
                }
            }

            $issued = $this->delivery !== null || $this->liftedNotice !== null;
            $this->advanceIssuedNotices($budget);
            if (!$observed) {
                $this->noteChanged();
                return;
            }

            $basis = $view === null ? [] : $this->diagnosticBasis($view, $verdict);
            if ($basis !== $this->diagnosticBasis) {
                $this->clearDiagnostic();
                $this->diagnosticBasis = $basis;
            }
            if ($issued) {
                $this->noteChanged();
                return;
            }
            if ($view === null) {
                return;
            }

            if ($this->diagnostic === null) {
                $this->diagnosticPreparation ??= $this->prepareDiagnostic($this->pendingRosterFor($verdict), $verdict);
                self::advanceDiagnostic($this->diagnosticPreparation, $budget);
                if ($this->diagnosticPreparation->valid()) {
                    $this->noteChanged();
                    return;
                }
                $this->diagnostic = $this->diagnosticPreparation->getReturn();
                $this->diagnosticPreparation = null;
            }

            [$pending, $problem] = $this->diagnostic;
            if ($verdict !== null && ($verdict !== $this->reported || $this->reminderIsDue($monotonicNow))) {
                if ($this->reminder === null) {
                    $this->notice ??= $this->prepareStuckNotice($view, $verdict, $problem, $now, $verdict !== $this->reported);
                    self::advanceDiagnostic($this->notice, $budget);
                    if ($this->notice->valid()) {
                        $this->noteChanged();
                        return;
                    }
                    [$log, $params] = $this->notice->getReturn();
                    $this->notice = null;
                    if ($log !== null) {
                        $log->publish();
                        $this->retireText($log->bytes);
                        $this->rememberAlarm(
                            $view, $verdict, $params[ProtectedModeStuckMailTemplate::PARAM_OPERATION], $now, $monotonicNow, $wallNow,
                        );
                        $this->delivery = $this->deliverNotice($params, cleared: false);
                        $this->noteChanged();
                        return;
                    }
                    $this->reminder = $this->deliverNotice($params, cleared: false);
                }

                $reminder = $this->reminder;
                self::advanceDiagnostic($reminder, $budget, function () use ($reminder, $now, $monotonicNow, $wallNow): void {
                    $this->scheduleReminder($now, $monotonicNow, $wallNow);
                    $this->delivery = $reminder;
                    $this->reminder = null;
                });
                if (!$reminder->valid()) {
                    $this->delivery = null;
                }
                $this->noteChanged();
                return;
            }

            $recipients = $this->notifier->prepareRecipients();
            self::advanceDiagnostic($recipients, $budget);
            if ($recipients->valid()) {
                $this->noteChanged();
                return;
            }
            if ($this->diagnosticPublishedBasis === $view->watchdogPublicationBasis()) {
                return;
            }
            if ($this->diagnosticPublication === null) {
                $owner = WeakReference::create($this);
                $this->diagnosticPublication = new ProtectedModeDiagnosticWrite(
                    ($this->publishPrepared)($view, $this->snapshot($verdict), $pending),
                    $this->rtWork,
                    static fn () => $owner->get()?->noteChanged(),
                );
            }
            $this->diagnosticPublication->advance($budget);
            if (!$this->diagnosticPublication->isComplete()) {
                if (!$this->diagnosticPublication->isWaiting()) {
                    $this->noteChanged();
                }
                return;
            }
            $this->diagnosticPublication = null;
            $this->diagnosticPublishedBasis = $view->watchdogPublicationBasis();
        } finally {
            $this->finishRetirementPass($budget);
            $this->armNextDeadline($monotonicNow);
        }
    }

    /**
     * @param RtWorkBudget $budget Shared freeze allowance for previously issued notices
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     */
    private function advanceIssuedNotices(RtWorkBudget $budget): void
    {
        while (($this->delivery ??= $this->liftedNotice) !== null) {
            if ($this->delivery === $this->liftedNotice) {
                $this->liftedNotice = null;
            }
            self::advanceDiagnostic($this->delivery, $budget);
            if ($this->delivery->valid()) {
                $this->noteChanged();
                return;
            }
            $this->delivery = null;
        }
    }

    /**
     * @param array<string, mixed> $params Prepared params keyed by the raw template's PARAM_* constants
     * @param bool $cleared Whether this is the all-clear
     * @return Generator<int, ?int> Paid work with null at a handoff
     */
    private function deliverNotice(array $params, bool $cleared): Generator
    {
        // Establish the lifetime before parking even the first step of a prepared reminder.
        try {
            yield 0;
            yield from $this->notifier->preparedDelivery($params, $cleared);
        } finally {
            if ($cleared) {
                $this->retireText($params[ProtectedModeClearedMailTemplate::PARAM_OPERATION]);
            } else {
                $this->retireText(
                    $params[ProtectedModeStuckMailTemplate::PARAM_OPERATION],
                    $params[ProtectedModeStuckMailTemplate::PARAM_INITIATOR],
                    $params[ProtectedModeStuckMailTemplate::PARAM_PROBLEM],
                );
            }
        }
    }

    /**
     * @param ProtectedModeRuntime $view Occupied source row
     * @param RtWorkBudget $budget Current watchdog share
     * @param int $now Epoch of this observation
     * @return bool Whether exact freeze and scoped fact comparison is complete
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     * @throws InvalidFormatException When stored operation pages are malformed
     * @throws LogicException When a retained row lease has closed
     */
    private function observeNativeFreeze(ProtectedModeRuntime $view, RtWorkBudget $budget, int $now): bool
    {
        $current = self::fingerprintOf($view);
        if ($current->sharesSource($this->observationBasis[0] ?? null)
            && $this->initiatorLostFor === $this->observationBasis[1] && $this->restoredFromDiskFor === $this->observationBasis[2]) {
            if ($this->observation === null) {
                return true;
            }
        } else {
            $this->observationBasis = [$current, $this->initiatorLostFor, $this->restoredFromDiskFor];
            $this->observation = $this->prepareObservation($current, $now);
        }

        self::advanceDiagnostic($this->observation, $budget);
        if ($this->observation->valid()) {
            return false;
        }
        $this->observation = null;
        $this->observationBasis = [$current, $this->initiatorLostFor, $this->restoredFromDiskFor];
        return true;
    }

    /**
     * @param ProtectedModeWatchdogFreeze $current Exact operation and start source
     * @param int $now Epoch when observation began
     * @return Generator<int, int> Work before adopting the fingerprint or matching its sticky facts
     * @throws InvalidFormatException When stored operation pages are malformed
     * @throws LogicException When a retained row lease has closed
     */
    private function prepareObservation(ProtectedModeWatchdogFreeze $current, int $now): Generator
    {
        $same = yield from WorkerCircleWork::paidRtSteps($current->matches($this->freeze));
        $lost = yield from WorkerCircleWork::paidRtSteps($current->matches($this->initiatorLostFor));
        $restored = yield from WorkerCircleWork::paidRtSteps($current->matches($this->restoredFromDiskFor));
        $this->adoptFreeze($same ? $this->freeze : $current, $now);
        if ($lost) {
            $this->initiatorLostFor = $this->freeze;
        }
        if ($restored) {
            $this->restoredFromDiskFor = $this->freeze;
        }
    }

    /**
     * @param ProtectedModeRuntime $row Exact mounted freeze row at observation
     * @param ?ProtectedModeStuckVerdict $verdict Current judgment
     * @return array<mixed> Scalar and identity facts governing the parked work
     * @throws EnvException When the cluster flag is unreadable
     */
    private function diagnosticBasis(ProtectedModeRuntime $row, ?ProtectedModeStuckVerdict $verdict): array
    {
        $cluster = Hilos::$cluster;
        $switch = $cluster?->protectedMode();
        $leadership = $cluster?->leadership();
        [$initiatorType, $initiatorNode] = $row->watchdogInitiatorValues();
        return [
            $row->freezeGenerationBasis(), $row->operationValue()?->rootIdentity(), $this->freeze, $row->phase, $row->entryMode,
            $initiatorType?->rootIdentity(), $row->initiatorAgentIndex, $initiatorNode?->rootIdentity(), $verdict,
            $verdict === ProtectedModeStuckVerdict::SILENT ? $this->silenceBasis : null,
            $cluster === null ? null : WeakReference::create($cluster),
            $leadership === null ? null : WeakReference::create($leadership),
            $leadership instanceof LeadershipTerm ? $leadership->term() : null,
            $leadership instanceof ClusterCoordinator ? $leadership->epochRevision() : null,
            $switch === null ? null : WeakReference::create($switch),
            $switch instanceof ProtectedModeQuiesceRoster ? $switch->pendingNodesRevision() : null,
            $switch instanceof ClusterProtectedMode ? $switch->watchdogLinkBasis() : null,
            $this->manualRestartIsNormal,
        ];
    }

    /** Abandons a judgment as soon as the observed source or authority changes. */
    private function clearDiagnostic(): void
    {
        $this->diagnosticBasis = null;
        $this->diagnosticPreparation = null;
        $this->retireText($this->diagnostic[1] ?? null);
        $this->diagnostic = null;
        $this->notice = null;
        $this->reminder = null;
        $this->diagnosticPublication?->cancelWait();
        $this->diagnosticPublication = null;
        $this->diagnosticPublishedBasis = null;
    }

    /**
     * @param Generator<int, ?int> $cursor Work paused immediately before each paid operation, null before a raw handoff
     * @param RtWorkBudget $budget Current shared allowance
     * @param ?Closure(): void $beforeHandoff Commit a revocable notice immediately before the first handoff
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     */
    private static function advanceDiagnostic(Generator $cursor, RtWorkBudget $budget, ?Closure $beforeHandoff = null): void
    {
        while ($cursor->valid() && $budget->takeExact($cursor->current() ?? 0) !== null) {
            if ($cursor->current() === null) {
                $beforeHandoff?->__invoke();
                $beforeHandoff = null;
            }
            $cursor->next();
        }
    }

    /** @param ?string ...$texts Plain strings leaving the watchdog's preparation or delivery work */
    private function retireText(?string ...$texts): void
    {
        if ($this->publishPrepared === null) {
            return;
        }
        foreach ($texts as $text) {
            if ($text !== null && strlen($text) > FreezePayloadRetirement::BYTES_PER_STEP) {
                $this->retirement->enqueue(self::releaseText($text));
            }
        }
    }

    /**
     * @param string $text Detached string held until its byte portions are paid
     * @return Generator<int, int> Logical bytes held by the release cursor
     */
    private static function releaseText(string $text): Generator
    {
        yield from FreezePayloadRetirement::portions(strlen($text));
    }

    /**
     * Gives abandoned drafts a turn even while the next notice can spend the rest of the share.
     *
     * @param RtWorkBudget $budget Remaining share in the current dispatch
     * @param int $steps Steps available to retirement in this part of the pass
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     */
    private function advanceRetirement(RtWorkBudget $budget, int $steps): void
    {
        while ($steps > 0 && !$this->retirement->isEmpty()) {
            $release = $this->retirement->bottom();
            if ($budget->takeExact($release->current()) === null) {
                return;
            }
            --$steps;
            $release->next();
            if (!$release->valid()) {
                $this->retirement->dequeue();
            }
        }
    }

    /**
     * @param RtWorkBudget $budget Remaining share in the current dispatch
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     */
    private function finishRetirementPass(RtWorkBudget $budget): void
    {
        $this->advanceRetirement($budget, $budget->availableSteps());
        if (!$this->retirement->isEmpty()) {
            $this->noteChanged();
        }
    }

    /**
     * @param ?FreezeBarrierRoster $roster Published pending subset at this revision
     * @param ?ProtectedModeStuckVerdict $verdict Current judgment
     * @return Generator<int, int, mixed, array{RtRowValues, ?string}> Segmented RT list and overdue clause
     * @throws InvalidFormatException Never: node ids are strings
     * @throws LogicException When the segmented writer lifetime is violated
     */
    private function prepareDiagnostic(?FreezeBarrierRoster $roster, ?ProtectedModeStuckVerdict $verdict): Generator
    {
        yield 0;
        $arena = RtRowArena::process();
        if ($roster === null) {
            $empty = yield from WorkerCircleWork::paidRtSteps(RtRowWriter::encode([], $arena));
            return [$empty, $verdict === ProtectedModeStuckVerdict::QUIESCE_OVERDUE ? self::QUIESCE_WITHOUT_NAMES : null];
        }

        $writer = new RtRowWriter($arena);
        $position = 0;
        $problem = self::QUIESCE_WITH_NAMES;
        try {
            foreach ($roster->participants() as $id) {
                $encoded = yield from WorkerCircleWork::paidRtSteps(RtRowWriter::encode($id, $arena));
                yield from WorkerCircleWork::paidRtSteps($writer->write($position, $encoded));
                if ($position !== 0) {
                    yield from self::appendDiagnosticText($problem, self::QUIESCE_NODE_SEPARATOR);
                }
                yield from self::appendDiagnosticText($problem, $id);
                ++$position;
            }
            $pending = yield from WorkerCircleWork::paidRtSteps($writer->finish());
            $prepared = [$pending, $problem];
            unset($problem);
            return $prepared;
        } finally {
            $this->retireText($problem ?? null);
        }
    }

    /**
     * @param ProtectedModeRuntime $view Original occupied row
     * @param ProtectedModeStuckVerdict $verdict Reason for the alarm
     * @param ?string $problem Prepared overdue clause, when applicable
     * @param int $now Epoch when the notice was requested
     * @param bool $first Whether to prepare the first log line
     * @return Generator<int, int, mixed, array{?PreparedAgentErrorLine, array<string, mixed>}> Complete log and raw mail params
     * @throws InvalidFormatException When the operation pages are malformed
     */
    private function prepareStuckNotice(
        ProtectedModeRuntime $view, ProtectedModeStuckVerdict $verdict, ?string $problem, int $now, bool $first,
    ): Generator {
        yield 0;
        $log = null;
        $name = '';
        $initiator = '';
        $initiatorNodeId = '';
        try {
            $operation = $view->operationValue();
            if ($operation === null) {
                $name = self::UNNAMED_OPERATION;
            } else {
                yield from self::readDiagnosticText($operation, $name);
            }
            $problem ??= $this->problem($verdict, $view, $now);
            $node = self::nodeIdentity();
            [$initiatorType, $initiatorNode] = $view->watchdogInitiatorValues();
            if ($initiatorType === null) {
                $initiator = self::UNNAMED_INITIATOR;
            } else {
                yield from self::readDiagnosticText($initiatorType, $initiator);
                if ($view->initiatorAgentIndex !== null) {
                    yield from self::appendDiagnosticText($initiator, AgentConstants::ID_SEPARATOR);
                    yield from self::appendDiagnosticText($initiator, (string) $view->initiatorAgentIndex);
                }
            }
            yield from self::appendDiagnosticText($initiator, ' agent on ');
            $nodeId = $node[ProtectedModeStuckMailTemplate::PARAM_NODE_ID];
            $nodeName = $node[ProtectedModeStuckMailTemplate::PARAM_NODE_NAME];
            if ($initiatorNode !== null) {
                yield from self::readDiagnosticText($initiatorNode, $initiatorNodeId);
                yield from self::appendDiagnosticText($initiator, $initiatorNodeId);
            } elseif ($nodeName === null) {
                yield from self::appendDiagnosticText($initiator, $nodeId);
            } else {
                yield from self::appendDiagnosticText($initiator, $nodeName);
                yield from self::appendDiagnosticText($initiator, ' (');
                yield from self::appendDiagnosticText($initiator, $nodeId);
                yield from self::appendDiagnosticText($initiator, ')');
            }

            yield 0;
            $params = $this->stuckParams($view, $problem, $now, !$first, $name, $node, $initiator);
            if ($first) {
                $log = Logger::prepareAgentErrorLine(self::LOG_AGENT_ID);
                yield from $log->start();
                yield from self::appendDiagnosticText($log->bytes, "Freeze for '");
                yield from self::appendDiagnosticText($log->bytes, $name);
                yield from self::appendDiagnosticText($log->bytes, self::STUCK_LOG_PHASE_PREFIX);
                yield from self::appendDiagnosticText($log->bytes, $view->phase);
                yield from self::appendDiagnosticText($log->bytes, self::STUCK_LOG_PROBLEM_PREFIX);
                yield from self::appendDiagnosticText($log->bytes, $problem);
                yield from self::appendDiagnosticText($log->bytes, self::STUCK_LOG_SUFFIX);
                yield from $log->finish();
            }

            $prepared = [$log, $params];
            unset($log, $name, $initiator);
            return $prepared;
        } finally {
            $this->retireText($name ?? null, $initiator ?? null, $initiatorNodeId, $log->bytes ?? null);
        }
    }

    /**
     * @param int $now Epoch of the observed lift
     * @param string $operation Original operation
     * @param int $frozenSince Epoch when the original freeze began
     * @param int $raisedAt Epoch when the original alarm was raised
     * @param array{nodeId: string, nodeName: ?string} $node Node identity at the observation
     * @return Generator<int, ?int> Prepare and publish the all-clear, then hand off each original recipient
     */
    private function prepareLiftedNotice(int $now, string $operation, int $frozenSince, int $raisedAt, array $node): Generator
    {
        yield 0;
        $params = self::clearedParams($now, $operation, $frozenSince, $raisedAt, $node);
        $log = Logger::prepareAgentErrorLine(self::LOG_AGENT_ID);
        yield from $log->start();
        yield from self::appendDiagnosticText($log->bytes, "The freeze for '");
        yield from self::appendDiagnosticText($log->bytes, $operation);
        yield from self::appendDiagnosticText($log->bytes, "' that was reported stuck has been lifted after ");
        yield from self::appendDiagnosticText($log->bytes, $params[ProtectedModeClearedMailTemplate::PARAM_HELD_FOR]);
        yield from $log->finish();
        $log->publish();
        $this->retireText($log->bytes);
        unset($log);
        yield from $this->deliverNotice($params, cleared: true);
    }

    /**
     * @param RtRowValues $value Immutable installed text
     * @param string $target Owned result, available for retirement if the read is superseded
     * @return Generator<int, int> Paid page visits and copies into the text
     * @throws InvalidFormatException When the value is not text
     */
    private static function readDiagnosticText(RtRowValues $value, string &$target): Generator
    {
        $cursor = $value->reader()->text();
        while (($part = yield from WorkerCircleWork::paidRtSteps($cursor->advance())) !== null) {
            yield from self::appendDiagnosticText($target, $part);
        }
    }

    /**
     * @param string $target Exclusively held output under construction
     * @param string $source Source text, held by reference counting across dispatches
     * @return Generator<int, int> Pays for extracting and appending each actual slice
     */
    private static function appendDiagnosticText(string &$target, string $source): Generator
    {
        $length = strlen($source);
        $limit = intdiv(FreezePayloadRetirement::BYTES_PER_STEP, 2);
        if ($length <= $limit) {
            if ($length > 0) {
                yield $length;
                $target .= $source;
            }
            return;
        }
        for ($offset = 0; $offset < $length; $offset += $bytes) {
            $bytes = min($limit, $length - $offset);
            yield 2 * $bytes;
            $target .= substr($source, $offset, $bytes);
        }
    }

    /**
     * Records that the freeze standing right now came back from disk with the daemon.
     *
     * Called by {@see DaemonManager::boot()} right after it restores the row from
     * {@see ProtectedModeFreezeStore}, which is the only place that can know this: by the time the
     * loop ticks, a restored freeze is indistinguishable from one this process established itself.
     *
     * A node that restored a freeze knows with certainty that it started no operation behind it,
     * which is why this is reported at once rather than after the silence threshold. It is filed
     * against the freeze on the row, so the first tick that adopts that freeze reads it.
     * For a manual maintenance window, the worker-reported setting decides whether this fact
     * raises an alert; until a worker reports, no verdict or routine-restart line is emitted.
     */
    public function markRestoredFromDisk(): void
    {
        $view = $this->freezeRow();
        if ($view === null || $view->phase === StateProtectedModeRuntime::PHASE_INACTIVE) {
            return;
        }

        $this->restoredFromDiskFor = self::fingerprintOf($view);
        $this->noteChanged();
    }

    /**
     * @param bool $manualRestartIsNormal Whether a manual-window restart is routine
     */
    public function onProtectedModeSettings(bool $manualRestartIsNormal): void
    {
        if ($this->manualRestartIsNormal === $manualRestartIsNormal) {
            return;
        }
        $this->manualRestartIsNormal = $manualRestartIsNormal;
        $this->noteChanged();
    }

    /**
     * Notes a stopped agent, and remembers it when it was the one holding the freeze.
     *
     * Judged here rather than at the next tick because the answer stops being available: the
     * agent-start gate lets the initiator's type start again while the freeze stands
     * ({@see WorkerServer::protectedModeRefusesStart()}), so a later look at the roster could find
     * a fresh instance and read the freeze as healthy while the operation behind it is gone.
     *
     * @param string $agentId Id of the agent that stopped, in the `type` or `type:index` form
     */
    public function onAgentStopped(string $agentId): void
    {
        $view = $this->freezeRow();
        if ($view === null || $view->phase === StateProtectedModeRuntime::PHASE_INACTIVE) {
            return;
        }
        if ($agentId !== self::initiatorAgentId($view)) {
            return;
        }

        $this->initiatorLostFor = self::fingerprintOf($view);
        $this->noteChanged();
    }

    /**
     * Captures the current judgment independently of the notification history.
     *
     * @param ?ProtectedModeStuckVerdict $verdict Current cause, or null while clear
     * @param list<string> $pending Native pending list for the synchronous observer
     * @return ProtectedModeWatchdogSnapshot Judgment and effective process configuration
     */
    private function snapshot(?ProtectedModeStuckVerdict $verdict, array $pending = []): ProtectedModeWatchdogSnapshot
    {
        return new ProtectedModeWatchdogSnapshot(
            watchdogVerdict: $verdict?->value,
            watchdogPendingNodeIds: $pending,
            watchdogQuiesceTimeoutSeconds: $this->quiesceTimeoutSeconds(),
            watchdogSilenceTimeoutSeconds: $this->silenceTimeoutSeconds(),
            watchdogAlertIntervalSeconds: $this->alertIntervalSeconds(),
            watchdogAlertEmails: $this->notifier->recipients(),
            watchdogManualRestartIsNormal: $this->manualRestartIsNormal,
        );
    }

    /**
     * Decides whether the freeze on the row is stuck, and on what grounds.
     *
     * The four cases in their evaluation order, first match winning: certainty before inference,
     * so the operator is told the strongest thing that can be said about this freeze. A manual
     * maintenance window is exempt from silence because nothing behind its door owes progress.
     * Its restart is also exempt while the setting says it is routine or no worker has reported it.
     *
     * @param ProtectedModeRuntime $view Freeze row this node carries
     * @param float $now Monotonic seconds to judge against
     * @return ?ProtectedModeStuckVerdict Why the freeze is stuck, or null while it is fine
     */
    private function judge(ProtectedModeRuntime $view, float $now): ?ProtectedModeStuckVerdict
    {
        if ($this->initiatorLostFor === $this->freeze) {
            return ProtectedModeStuckVerdict::INITIATOR_LOST;
        }
        if ($this->restoredFromDiskFor === $this->freeze && $this->restartRaisesAlarm($view)) {
            return ProtectedModeStuckVerdict::RESTORED_FROM_DISK;
        }
        if (
            $view->phase === StateProtectedModeRuntime::PHASE_ACTIVATING
            && $now >= $this->quiesceDeadline
        ) {
            return ProtectedModeStuckVerdict::QUIESCE_OVERDUE;
        }
        if (
            $view->phase === StateProtectedModeRuntime::PHASE_VERIFYING
            && $view->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW
            && $now >= $this->quiesceDeadline
        ) {
            $switch = Hilos::$cluster?->protectedMode();
            if ($switch instanceof ProtectedModeQuiesceRoster && $switch->pendingRoster() !== null) {
                return ProtectedModeStuckVerdict::QUIESCE_OVERDUE;
            }
        }
        if (!$view->isManualMaintenanceWindow() && $now >= $this->silenceDeadline) {
            return ProtectedModeStuckVerdict::SILENT;
        }

        return null;
    }

    /**
     * @param ProtectedModeRuntime $view Freeze row this node carries
     * @return bool Whether this restored freeze calls for an alarm
     */
    private function restartRaisesAlarm(ProtectedModeRuntime $view): bool
    {
        return !$view->isManualMaintenanceWindow() || $this->manualRestartIsNormal === false;
    }

    /**
     * Writes the routine restart once for this freeze, after a worker has confirmed the setting.
     *
     * @param ProtectedModeRuntime $view Freeze row this node carries
     */
    private function noteQuietRestart(ProtectedModeRuntime $view): void
    {
        if (
            $this->restoredFromDiskFor !== $this->freeze
            || !$view->isManualMaintenanceWindow()
            || $this->manualRestartIsNormal !== true
            || $this->quietRestartNotedFor === $this->freeze
        ) {
            return;
        }

        Logger::logAgentWarning(
            self::LOG_AGENT_ID,
            sprintf(
                "Freeze for '%s' came back from disk with the daemon; a restart under manual maintenance "
                    . "is normal by the setting '%s', so no alert is mailed. The window stands empty: "
                    . "enter with a new code from '%s' or open the system with '%s'",
                StateProtectedModeRuntime::OPERATION_MANUAL_MAINTENANCE,
                ProtectedModeSettingsCatalog::MANUAL_RESTART_IS_NORMAL,
                CliCommands::MAINTENANCE_PASS,
                CliCommands::MAINTENANCE_DISABLE,
            ),
        );
        $this->quietRestartNotedFor = $this->freeze;
    }

    /**
     * The most recent moment anything was known to be happening behind this freeze.
     *
     * The progress mark when the operation left one, otherwise the moment the freeze settled, and
     * failing that the moment it began - each step back is a weaker claim about the same thing, and
     * the last of them keeps a row that carries no clock at all from reading as silent since 1970.
     *
     * Never earlier than the moment this process began watching, which is the same rule the quiesce
     * round is counted by and it is needed here for the same reason: a leader promoted in the
     * middle of a long healthy operation reads a row whose clocks are hours old - the progress
     * marks were going to the row of the leader before it - and without this floor it would report
     * that freeze stuck in the second it took over, every time. With it, the new leader gives the
     * operation a full window to say it is alive, and reports it if it does not.
     *
     * @param ProtectedModeRuntime $view Freeze row this node carries
     * @return int Epoch seconds of the last sign of life
     */
    private function lastSignOfLife(ProtectedModeRuntime $view): int
    {
        return max($this->freezeSeenAt, $view->progressAt ?? $view->activatedAt ?? self::startedSeconds($view) ?? 0);
    }

    /**
     * Starts watching a freeze, or keeps watching the one already adopted.
     *
     * A fingerprint that differs is a different freeze, so the verdict reported for the previous
     * one is dropped with it. The two remembered facts are not cleared here: each is filed against
     * the fingerprint it belongs to, which is what lets one arrive before the tick that adopts the
     * freeze - the initiator can stop, and a restored freeze does stand, before this ever runs.
     *
     * @param ProtectedModeWatchdogFreeze $fingerprint Canonical fingerprint of the freeze on the row
     * @param int $now Epoch seconds this freeze was first seen by this process
     */
    private function adoptFreeze(ProtectedModeWatchdogFreeze $fingerprint, int $now): void
    {
        if ($fingerprint === $this->freeze) {
            return;
        }

        $this->freeze = $fingerprint;
        $this->freezeSeenAt = $now;
        $this->clearAlarm();
        $this->quiesceDeadline = null;
        $this->silenceBasis = null;
        $this->silenceDeadline = null;
    }

    /**
     * Drops everything remembered: there is no freeze on this node.
     *
     * The one place the two scoped facts are cleared. Keeping them past the lift would let a freeze
     * that happened to fingerprint the same - same operation, same second - inherit a verdict it
     * never earned.
     */
    private function forgetFreeze(): void
    {
        $this->freeze = null;
        $this->observation = null;
        $this->observationBasis = null;
        $this->freezeSeenAt = 0;
        $this->initiatorLostFor = null;
        $this->initiatorLostAt = null;
        $this->restoredFromDiskFor = null;
        $this->quietRestartNotedFor = null;
        $this->clearAlarm();
        $this->quiesceDeadline = null;
        $this->silenceBasis = null;
        $this->silenceDeadline = null;
    }

    /** Clears the alarm and reminder history owned by the current freeze. */
    private function clearAlarm(): void
    {
        $this->reported = null;
        $this->alarmRaisedAt = null;
        $this->retireText($this->alarmOperation);
        $this->alarmOperation = null;
        $this->alarmFrozenSince = null;
        $this->reminderDeadline = null;
    }

    /**
     * Mails the operators that the freeze they were told about is over, once and only if it worried
     * anybody.
     *
     * Read off what was kept rather than off the row: the release clears the operation and both
     * clocks before this runs, so a freeze that is over can no longer describe itself.
     *
     * @param int $now Epoch seconds the lift was noticed at
     */
    private function reportLifted(int $now): void
    {
        if ($this->alarmRaisedAt === null) {
            return;
        }

        Logger::logAgentError(
            self::LOG_AGENT_ID,
            sprintf(
                "The freeze for '%s' that was reported stuck has been lifted after %s",
                $this->alarmOperation ?? self::UNNAMED_OPERATION,
                self::elapsedText($now - ($this->alarmFrozenSince ?? $now)),
            ),
        );

        $this->notifier->notifyCleared(self::clearedParams(
            $now,
            $this->alarmOperation ?? self::UNNAMED_OPERATION,
            $this->alarmFrozenSince ?? $now,
            $this->alarmRaisedAt,
            self::nodeIdentity(),
        ));
    }

    /**
     * @param int $now Epoch of the lift observation
     * @param string $operation Original operation
     * @param int $frozenSince Epoch when the original freeze began
     * @param int $raisedAt Epoch when the original alarm was raised
     * @param array{nodeId: string, nodeName: ?string} $node Node identity at the observation
     * @return array<string, mixed> Params for the original all-clear template
     */
    private static function clearedParams(int $now, string $operation, int $frozenSince, int $raisedAt, array $node): array
    {
        return [
            ProtectedModeClearedMailTemplate::PARAM_NODE_ID => $node[ProtectedModeClearedMailTemplate::PARAM_NODE_ID],
            ProtectedModeClearedMailTemplate::PARAM_NODE_NAME => $node[ProtectedModeClearedMailTemplate::PARAM_NODE_NAME],
            ProtectedModeClearedMailTemplate::PARAM_OPERATION => $operation,
            ProtectedModeClearedMailTemplate::PARAM_LIFTED_AT => self::timestampText($now),
            ProtectedModeClearedMailTemplate::PARAM_HELD_FOR => self::elapsedText($now - $frozenSince),
            ProtectedModeClearedMailTemplate::PARAM_STUCK_FOR => self::elapsedText($now - $raisedAt),
        ];
    }

    /**
     * Whether the alarm already raised is due to be said again.
     *
     * The alarm is a condition and not an event: the operator who was asleep, or whose mail
     * bounced, is the normal case here, so it repeats while the node stays frozen. Driven by the
     * phase and the clock rather than by whether the previous message landed - a channel that
     * failed is the case that most needs the next attempt.
     *
     * @param float $now Monotonic seconds to judge against
     * @return bool Whether a reminder is owed now
     */
    private function reminderIsDue(float $now): bool
    {
        return $this->reminderDeadline !== null && $now >= $this->reminderDeadline;
    }

    /**
     * Only future stronger causes can precede a current verdict's reminder.
     * A clear screen keeps mail history but does not rearm a spent reminder.
     *
     * @param float $now Current monotonic observation
     * @throws EventLoopException When the original deadline cannot be armed or canceled
     */
    private function armNextDeadline(float $now): void
    {
        if ($this->timer === null) {
            return;
        }
        $view = $this->freezeRow();
        $deadline = null;
        if ($view !== null && $view->phase !== StateProtectedModeRuntime::PHASE_INACTIVE) {
            $verdict = $this->judge($view, $now);
            if ($verdict !== null) {
                $deadline = $this->reminderDeadline;
            }
            if ($verdict === null || $verdict === ProtectedModeStuckVerdict::SILENT) {
                $switch = Hilos::$cluster?->protectedMode();
                if ($view->phase === StateProtectedModeRuntime::PHASE_ACTIVATING
                    || ($view->phase === StateProtectedModeRuntime::PHASE_VERIFYING
                        && $view->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW
                        && $switch instanceof ProtectedModeQuiesceRoster && $switch->pendingRoster() !== null)) {
                    $deadline = $deadline === null ? $this->quiesceDeadline : min($deadline, $this->quiesceDeadline);
                }
                if ($verdict === null && !$view->isManualMaintenanceWindow()) {
                    $deadline = $deadline === null ? $this->silenceDeadline : min($deadline, $this->silenceDeadline);
                }
            }
        }
        $this->timer->armAt($this->checkReady ? null : $deadline);
    }

    /**
     * The line the operator finds in the log when this node is found stuck.
     *
     * Written first and always, independent of the mail beside it: it is the one report that
     * cannot fail.
     *
     * @param ProtectedModeRuntime $view Freeze row this node carries
     * @param string $problem What is wrong, worded as the alert words it
     * @return string Log line naming the freeze, its phase and the problem
     */
    private static function stuckLogLine(ProtectedModeRuntime $view, string $problem): string
    {
        return self::stuckLogPrefix($view) . $problem . self::STUCK_LOG_SUFFIX;
    }

    /**
     * @param ProtectedModeRuntime $view Row of the freeze being reported
     * @return string Prefix shared by the synchronous and portioned log messages
     */
    private static function stuckLogPrefix(ProtectedModeRuntime $view): string
    {
        return "Freeze for '" . ($view->operation ?? self::UNNAMED_OPERATION) . self::stuckLogPhase($view);
    }

    /**
     * @param ProtectedModeRuntime $view Row being reported
     * @return string Bounded remainder of the prefix
     */
    private static function stuckLogPhase(ProtectedModeRuntime $view): string
    {
        return self::STUCK_LOG_PHASE_PREFIX . $view->phase . self::STUCK_LOG_PROBLEM_PREFIX;
    }

    /**
     * The rendered params the stuck-freeze mail is built from.
     *
     * Rendered here rather than in the template because this is where the clock and the freeze are:
     * a template that computed elapsed time would need both, and the one thing this path must not
     * do is reach for anything while the node is in trouble.
     *
     * @param ProtectedModeRuntime $view Freeze row this node carries
     * @param string $problem What is wrong, in one clause
     * @param int $now Epoch seconds the alert is being sent at
     * @param bool $still Whether this is a reminder rather than the first alert
     * @param ?string $operation Operation already read in portions
     * @param ?array{nodeId: string, nodeName: ?string} $node Resolved node identity
     * @param ?string $initiator Initiator wording already prepared in portions
     * @return array<string, mixed> Params for {@see ProtectedModeStuckMailTemplate}
     */
    private function stuckParams(
        ProtectedModeRuntime $view, string $problem, int $now, bool $still,
        ?string $operation = null, ?array $node = null, ?string $initiator = null,
    ): array {
        $frozenSince = self::startedSeconds($view) ?? $this->freezeSeenAt;
        $node ??= self::nodeIdentity();

        return [
            ProtectedModeStuckMailTemplate::PARAM_NODE_ID => $node[ProtectedModeStuckMailTemplate::PARAM_NODE_ID],
            ProtectedModeStuckMailTemplate::PARAM_NODE_NAME => $node[ProtectedModeStuckMailTemplate::PARAM_NODE_NAME],
            ProtectedModeStuckMailTemplate::PARAM_OPERATION => $operation ?? $view->operation ?? self::UNNAMED_OPERATION,
            ProtectedModeStuckMailTemplate::PARAM_PHASE => $view->phase,
            ProtectedModeStuckMailTemplate::PARAM_INITIATOR => $initiator ?? self::initiatorText($view),
            ProtectedModeStuckMailTemplate::PARAM_PROBLEM => $problem,
            ProtectedModeStuckMailTemplate::PARAM_FROZEN_SINCE => self::timestampText($frozenSince),
            ProtectedModeStuckMailTemplate::PARAM_FROZEN_FOR => self::elapsedText($now - $frozenSince),
            ProtectedModeStuckMailTemplate::PARAM_REPEAT_EVERY => self::elapsedText($this->alertIntervalSeconds()),
            ProtectedModeStuckMailTemplate::PARAM_STILL => $still,
        ];
    }

    /**
     * What is wrong with this freeze, in the one clause the alert and the log line share.
     *
     * One wording for both channels on purpose: an operator who reads the mail and then goes to the
     * log must find the same sentence, not two descriptions of one condition that have to be
     * reconciled at 3am.
     *
     * @param ProtectedModeStuckVerdict $verdict Why the freeze counts as stuck
     * @param ProtectedModeRuntime $view Freeze row this node carries
     * @param int $now Epoch seconds the verdict was reached at
     * @return string Problem clause
     */
    private function problem(ProtectedModeStuckVerdict $verdict, ProtectedModeRuntime $view, int $now): string
    {
        return match ($verdict) {
            ProtectedModeStuckVerdict::INITIATOR_LOST => 'the initiator stopped '
                . self::elapsedText($now - ($this->initiatorLostAt ?? $now))
                . ' ago; nothing is running behind the freeze',
            ProtectedModeStuckVerdict::RESTORED_FROM_DISK => $view->isManualMaintenanceWindow()
                ? sprintf(
                    'the daemon restarted under manual maintenance and the window came back empty; '
                        . "enter with a new code from '%s' or open the system with '%s'",
                    CliCommands::MAINTENANCE_PASS,
                    CliCommands::MAINTENANCE_DISABLE,
                )
                : 'the daemon restarted while the node was frozen; the freeze was restored from '
                    . 'disk and no operation is running behind it',
            ProtectedModeStuckVerdict::QUIESCE_OVERDUE => $this->quiesceProblem(),
            ProtectedModeStuckVerdict::SILENT => 'the initiator has reported no progress for '
                . self::elapsedText($now - $this->lastSignOfLife($view)),
        };
    }

    /**
     * Names the nodes that never confirmed the freeze, when this node can name them.
     *
     * The list is the leader's own bookkeeping and not part of the row
     * ({@see ProtectedModeQuiesceRoster}), so a process that cannot reach it says the same thing
     * without the names - which is worth less to the operator but is never wrong.
     *
     * @return string Problem clause for a round that never closed
     */
    private function quiesceProblem(): string
    {
        $pending = $this->pendingRosterFor(ProtectedModeStuckVerdict::QUIESCE_OVERDUE);
        return $pending === null
            ? self::QUIESCE_WITHOUT_NAMES
            : self::QUIESCE_WITH_NAMES . implode(self::QUIESCE_NODE_SEPARATOR, $pending->nodeIds);
    }

    /**
     * @param ?ProtectedModeStuckVerdict $verdict Current judgment
     * @return ?FreezeBarrierRoster Published pending list for an overdue round
     */
    private function pendingRosterFor(?ProtectedModeStuckVerdict $verdict): ?FreezeBarrierRoster
    {
        $switch = Hilos::$cluster?->protectedMode();
        return $verdict === ProtectedModeStuckVerdict::QUIESCE_OVERDUE && $switch instanceof ProtectedModeQuiesceRoster
            ? $switch->pendingRoster() : null;
    }

    /** @return string Node label, with hostname only when the identity cannot be read */
    private static function nodeName(): string
    {
        $node = self::nodeIdentity();
        return NodeName::label($node[ProtectedModeStuckMailTemplate::PARAM_NODE_ID], $node[ProtectedModeStuckMailTemplate::PARAM_NODE_NAME]);
    }

    /** @return array{nodeId: string, nodeName: ?string} Separate node address and name for alert templates */
    private static function nodeIdentity(): array
    {
        try {
            if (Hilos::$cluster !== null) {
                return [
                    ProtectedModeStuckMailTemplate::PARAM_NODE_ID => Hilos::$cluster->localNodeId(),
                    ProtectedModeStuckMailTemplate::PARAM_NODE_NAME => Hilos::$cluster->localNodeName(),
                ];
            }
        } catch (Throwable $e) {
            Logger::logAgentError(self::LOG_AGENT_ID, 'Node identity is unreadable: ' . $e->getMessage());
        }

        $hostname = gethostname();
        return [
            ProtectedModeStuckMailTemplate::PARAM_NODE_ID => $hostname === false ? self::UNNAMED_NODE : $hostname,
            ProtectedModeStuckMailTemplate::PARAM_NODE_NAME => null,
        ];
    }

    /**
     * Who froze the node, as the alert names them.
     *
     * @param ProtectedModeRuntime $view Freeze row this node carries
     * @return string Initiator sentence for the alert
     */
    private static function initiatorText(ProtectedModeRuntime $view): string
    {
        return sprintf(
            '%s agent on %s',
            self::initiatorAgentId($view) ?? self::UNNAMED_INITIATOR,
            $view->initiatorNodeId ?? self::nodeName(),
        );
    }

    /**
     * A duration as a person reads it.
     *
     * Two shapes, both from the approved copy: minutes on their own up to an hour, and hours and
     * minutes past it. Seconds are never shown - every threshold here is minutes, and a number that
     * precise would suggest the alert is about timing rather than about a node nobody can reach.
     *
     * @param int $seconds Duration in seconds
     * @return string Duration rendered for a human
     */
    private static function elapsedText(int $seconds): string
    {
        if ($seconds < self::SECONDS_PER_MINUTE) {
            return 'less than a minute';
        }

        $minutes = intdiv($seconds, self::SECONDS_PER_MINUTE);
        if ($minutes < self::MINUTES_PER_HOUR) {
            return $minutes === 1 ? '1 minute' : $minutes . ' minutes';
        }

        return sprintf(
            '%dh %02dm',
            intdiv($minutes, self::MINUTES_PER_HOUR),
            $minutes % self::MINUTES_PER_HOUR,
        );
    }

    /**
     * A moment in the server text policy's zone for an operator without a personal recipient.
     *
     * @param int $timestamp Epoch seconds
     * @return string Timestamp rendered for a human
     */
    private static function timestampText(int $timestamp): string
    {
        return new DateTimeImmutable('@' . $timestamp)
            ->setTimezone(TimeHelper::serverTextTimeZone())->format('j M Y H:i:s P (e)');
    }

    /**
     * How long the alert waits before saying the same thing again.
     *
     * @return int Seconds between reminders
     */
    private function alertIntervalSeconds(): int
    {
        $this->alertInterval ??= $this->readTimeout(
            EnvConstants::HILOS_PROTECTED_MODE_ALERT_INTERVAL,
            self::ALERT_INTERVAL_FALLBACK_SECONDS,
        );

        return $this->alertInterval;
    }

    /**
     * The freeze row this node carries, or null when this process holds no runtime state.
     *
     * Null is never a project opting out - the framework mounts this row for every project that has
     * an RT context - so what it means here is a process that cannot see a freeze and therefore has
     * nothing to watch.
     *
     * @return ?ProtectedModeRuntime Freeze row, or null when runtime state is unavailable
     */
    private function freezeRow(): ?ProtectedModeRuntime
    {
        return Hilos::$rt?->hilosProtectedModeRuntime;
    }

    /**
     * How long a quiesce round may stay open before the leader is told it never closed.
     *
     * Read once and kept, unlike {@see DaemonManager::reHydrateTimeoutSeconds()} which re-reads per
     * use: this runs on every iteration of the daemon loop, and a value that cannot be parsed would
     * otherwise log its complaint at loop frequency and drown the alert it exists to serve. The
     * environment of a running daemon does not change under it, so the read is worth doing once.
     *
     * @return int Seconds a quiesce round may stay open
     */
    private function quiesceTimeoutSeconds(): int
    {
        $this->quiesceTimeout ??= $this->readTimeout(
            EnvConstants::HILOS_PROTECTED_MODE_QUIESCE_TIMEOUT,
            self::QUIESCE_TIMEOUT_FALLBACK_SECONDS,
        );

        return $this->quiesceTimeout;
    }

    /**
     * How long a freeze may go without a sign of life before it is reported.
     *
     * @return int Seconds a freeze may stay silent
     */
    private function silenceTimeoutSeconds(): int
    {
        $this->silenceTimeout ??= $this->readTimeout(
            EnvConstants::HILOS_PROTECTED_MODE_SILENCE_TIMEOUT,
            self::SILENCE_TIMEOUT_FALLBACK_SECONDS,
        );

        return $this->silenceTimeout;
    }

    /**
     * Reads one threshold, degrading to its fallback rather than taking the master down.
     *
     * An exception escaping here would end the daemon's run loop, which on a frozen node means
     * killing the one process able to report the freeze at all - the failure this class exists to
     * survive, arriving through the class itself.
     *
     * @param EnvConstants $name Environment value holding the threshold
     * @param int $fallbackSeconds Value to use when the environment cannot answer
     * @return int Threshold in seconds
     */
    private function readTimeout(EnvConstants $name, int $fallbackSeconds): int
    {
        try {
            return Hilos::$env[$name]->int();
        } catch (EnvException $e) {
            Logger::logAgentError(
                self::LOG_AGENT_ID,
                "Threshold '{$name->name}' is unreadable, falling back to {$fallbackSeconds}s: {$e->getMessage()}",
            );

            return $fallbackSeconds;
        }
    }

    /**
     * The moment the freeze began, on the watchdog's clock.
     *
     * The row stamps the start in epoch milliseconds, while the watchdog and the other moments
     * of the row count epoch seconds.
     *
     * @param ProtectedModeRuntime $view Freeze row this node carries
     * @return ?int Epoch seconds the freeze began, or null when the row has no start
     */
    private static function startedSeconds(ProtectedModeRuntime $view): ?int
    {
        return $view->startedAt === null ? null : intdiv($view->startedAt, TimeConstants::MS_PER_SECOND);
    }

    /**
     * What tells one freeze from the next.
     *
     * The operation and the moment it began: a freeze is replaced only by entering a new one, and
     * entering rewrites both. Deliberately not the phase - a freeze moving from activating to
     * active is the same freeze, and a fingerprint that changed under it would restart every clock
     * the watchdog keeps.
     *
     * @param ProtectedModeRuntime $view Freeze row this node carries
     * @return ProtectedModeWatchdogFreeze Fingerprint source of the freeze on the row
     */
    private static function fingerprintOf(ProtectedModeRuntime $view): ProtectedModeWatchdogFreeze
    {
        return new ProtectedModeWatchdogFreeze($view->operationValue(), $view->startedAt ?? 0);
    }

    /**
     * The agent id the row names as the initiator, in the form a stop report carries.
     *
     * Joined the way {@see AbstractAgent::getId()} joins it, because that is the shape the stop
     * arrives in and the row keeps the two halves apart.
     *
     * @param ProtectedModeRuntime $view Freeze row this node carries
     * @return ?string Initiator agent id, or null when the row names no initiator
     */
    private static function initiatorAgentId(ProtectedModeRuntime $view): ?string
    {
        $type = $view->initiatorAgentType;
        if ($type === null) {
            return null;
        }

        $index = $view->initiatorAgentIndex;

        return $index === null ? $type : $type . AgentConstants::ID_SEPARATOR . $index;
    }
}
