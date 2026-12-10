<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\ProtectedMode;

use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Constants\TimeConstants;
use ReflectionProperty;
use WeakReference;
use Hilos\Cluster\Peer\Topic\FreezeBarrierRoster;
use Hilos\Cluster\ClusterContext;
use Hilos\Constants\EnvConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\Exception\EnvInvalidValueException;
use Hilos\Hilos;
use Hilos\Log\AgentLogStream;
use Hilos\Mail\DTO\MailSendSignalData;
use Hilos\Mail\EmailMessage;
use Hilos\Mail\HilosMailer;
use Hilos\Mail\Template\MailTemplateCatalogConstants;
use Hilos\Mail\Template\ProtectedModeClearedMailTemplate;
use Hilos\Mail\Template\ProtectedModeStuckMailTemplate;
use Hilos\ProtectedMode\DTO\ProtectedModeWatchdogSnapshot;
use Hilos\ProtectedMode\ProtectedModeQuiesceRoster;
use Hilos\ProtectedMode\ProtectedModeStuckVerdict;
use Hilos\ProtectedMode\ProtectedModeSettingsCatalog;
use Hilos\ProtectedMode\ProtectedModeSwitch;
use Hilos\ProtectedMode\ProtectedModeWatchdog;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Utils\Logger;
use Hilos\Utils\LogLevel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the watchdog says about a freeze that stopped moving (HIL-482).
 *
 * The subject of every case here is the report, because reporting is all this class does: it never
 * lifts a freeze, never moves a phase and never touches the row. So the assertions read the log the
 * master would have written, and what they pin is which of the four verdicts it names, that a
 * healthy freeze is left alone however long it runs, and that one stuck freeze produces one line
 * rather than one per iteration of the daemon loop.
 *
 * The clock is passed to every tick, so the thresholds are exercised without waiting them out, and
 * the row is mounted directly from a row array rather than driven through the executor: a freeze
 * that began an hour ago is the ordinary subject here, and the actions stamp only the present.
 * A manual maintenance verification window is exempt from silence reports, while the other verdicts
 * and non-manual windows still apply.
 */
final class ProtectedModeWatchdogTest extends TestCase
{
    /** @var int Silence threshold these cases configure, in seconds */
    private const int SILENCE_TIMEOUT = 600;

    /** @var int Quiesce threshold these cases configure, in seconds */
    private const int QUIESCE_TIMEOUT = 30;

    /** @var int Reminder interval these cases configure, in seconds */
    private const int ALERT_INTERVAL = 900;

    /** @var int Epoch second every freeze in these cases began at */
    private const int STARTED_AT = 1_700_000_000;

    /** @var string Agent type recorded as the initiator */
    private const string INITIATOR_TYPE = 'hilos_backup';

    /** @var int Agent index recorded as the initiator */
    private const int INITIATOR_INDEX = 2;

    /** @var string Agent id the initiator's stop arrives under */
    private const string INITIATOR_ID = 'hilos_backup:2';

    /** @var string Operation the freeze protects */
    private const string OPERATION = 'backup:restore';

    /** Temporary main log file the assertions read the written report back from */
    private string $logFile = '';

    /** Temporary agent error log stream the watchdog writes into */
    private string $agentLogFile = '';

    /** Temporary agent main log stream for routine warning lines */
    private string $agentMainLogFile = '';

    private ?EnvAccessor $previousEnv = null;

    private ?HilosMailer $previousMailer = null;

    private ?LogLevel $previousWriteLevel = null;

    private ?ClusterContext $previousCluster = null;

    /** @var list<EventLoop> Native bases owned by these cases */
    private array $loops = [];

    /** Prepares isolated facade state and log streams for each verdict. */
    protected function setUp(): void
    {
        parent::setUp();

        $this->logFile = (string)tempnam(sys_get_temp_dir(), 'hilos-protected-mode-watchdog');
        Logger::setLogFile($this->logFile);
        $this->previousWriteLevel = Logger::writeLevel();
        Logger::setWriteLevel(LogLevel::Info);
        $this->agentLogFile = AgentLogStream::pathFor(dirname($this->logFile), ProtectedModeWatchdog::LOG_AGENT_ID, true);
        file_put_contents($this->agentLogFile, '');
        $this->agentMainLogFile = AgentLogStream::pathFor(
            dirname($this->logFile),
            ProtectedModeWatchdog::LOG_AGENT_ID,
            false,
        );
        file_put_contents($this->agentMainLogFile, '');

        $this->previousEnv = isset(Hilos::$env) ? Hilos::$env : null;
        $this->previousMailer = Hilos::$mail;
        $this->previousCluster = Hilos::$cluster;
        Hilos::$cluster = new ClusterContext();
        Hilos::$env = new EnvAccessor();
        putenv(EnvConstants::HILOS_PROTECTED_MODE_SILENCE_TIMEOUT->name . '=' . self::SILENCE_TIMEOUT);
        putenv(EnvConstants::HILOS_PROTECTED_MODE_QUIESCE_TIMEOUT->name . '=' . self::QUIESCE_TIMEOUT);
        putenv(EnvConstants::HILOS_PROTECTED_MODE_ALERT_INTERVAL->name . '=' . self::ALERT_INTERVAL);
    }

    /** Restores facade state and removes the logs each case owns. */
    protected function tearDown(): void
    {
        foreach ($this->loops as $loop) {
            $loop->close();
        }
        Logger::resetLogFile();
        Logger::setWriteLevel($this->previousWriteLevel ?? LogLevel::Info);
        if (is_file($this->logFile)) {
            unlink($this->logFile);
        }
        if (is_file($this->agentLogFile)) {
            unlink($this->agentLogFile);
        }
        if (is_file($this->agentMainLogFile)) {
            unlink($this->agentMainLogFile);
        }

        putenv(EnvConstants::HILOS_PROTECTED_MODE_SILENCE_TIMEOUT->name);
        putenv(EnvConstants::HILOS_PROTECTED_MODE_QUIESCE_TIMEOUT->name);
        putenv(EnvConstants::HILOS_PROTECTED_MODE_ALERT_INTERVAL->name);
        putenv(EnvConstants::HILOS_PROTECTED_MODE_ALERT_EMAILS->name);
        putenv(EnvConstants::MAIL_WORKER_COUNT->name);
        Hilos::$env = $this->previousEnv;
        Hilos::$mail = $this->previousMailer;
        Hilos::$cluster = $this->previousCluster;
        Hilos::$rt = null;

        parent::tearDown();
    }

    /** @param bool $readable Whether the node name permits a readable identity */
    #[DataProvider('nodeIdentityReadability')]
    public function testMailCarriesSeparateIdentityWithoutARegistryAndFallsBackOnlyOnUnreadableIdentity(bool $readable): void
    {
        $previous = [];
        foreach (['CLUSTER_ENABLED' => 'false', 'CLUSTER_NODE_ID' => 'mail-node', 'CLUSTER_NODE_NAME' => $readable ? 'Mail node' : null]
            as $key => $value) {
            $previous[$key] = getenv($key);
            putenv($value === null ? $key : $key . '=' . $value);
        }
        Hilos::$cluster = new ClusterContext();
        try {
            $mailer = $this->mailTo('ops@example.com');
            $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, activatedAt: self::STARTED_AT);
            $watchdog = new ProtectedModeWatchdog();
            $watchdog->onAgentStopped(self::INITIATOR_ID);
            $watchdog->tick(self::STARTED_AT + 1);
            $this->lift();
            $watchdog->tick(self::STARTED_AT + 2);
            $this->assertCount(2, $mailer->sent);
            foreach ($mailer->sent as $mail) {
                $this->assertSame($readable ? 'mail-node' : gethostname(), $mail['params']['nodeId']);
                $this->assertSame($readable ? 'Mail node' : null, $mail['params']['nodeName']);
            }
            $stuck = new ProtectedModeStuckMailTemplate()->render($mailer->sent[0]['params'], null);
            $cleared = new ProtectedModeClearedMailTemplate()->render($mailer->sent[1]['params'], null);
            $label = $readable ? 'Mail node (mail-node)' : gethostname();
            $this->assertSame('Node ' . $label . ' is stuck in maintenance', $stuck->subject);
            $this->assertSame('Node ' . $label . ' is out of maintenance', $cleared->subject);
        } finally {
            foreach ($previous as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
        }
    }

    /** @return iterable<string, array{bool}> Normal identity and broken required configuration */
    public static function nodeIdentityReadability(): iterable
    {
        yield 'readable' => [true];
        yield 'unreadable' => [false];
    }

    public function testAFreezeStillInsideItsThresholdIsLeftAlone(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, activatedAt: self::STARTED_AT);
        $watchdog = new ProtectedModeWatchdog();

        $watchdog->tick(self::STARTED_AT);
        $watchdog->tick(self::STARTED_AT + self::SILENCE_TIMEOUT);

        $this->assertSame('', $this->written());
    }

    public function testAFreezeThatWentSilentIsReported(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, activatedAt: self::STARTED_AT);
        $watchdog = new ProtectedModeWatchdog();

        // Ticked from the moment the freeze appears, as the daemon loop ticks it, so the silence
        // is measured over the whole life of the freeze and not from the first look at it.
        $watchdog->tick(self::STARTED_AT);
        $watchdog->tick(self::STARTED_AT + self::SILENCE_TIMEOUT + 1);

        $this->assertVerdict(ProtectedModeStuckVerdict::SILENT);
        $this->assertStringContainsString(self::OPERATION, $this->written());
    }

    public function testAProgressMarkKeepsAnOldFreezeOutOfTheReport(): void
    {
        // The point of the whole mark: a restore that has been running for an hour is not stuck,
        // and its length must not be what decides. What decides is when it last said anything.
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, activatedAt: self::STARTED_AT);
        $watchdog = new ProtectedModeWatchdog();
        $watchdog->tick(self::STARTED_AT);

        $this->stampProgress(self::STARTED_AT + 3600);
        $watchdog->tick(self::STARTED_AT + 3600 + self::SILENCE_TIMEOUT);

        $this->assertSame('', $this->written());
    }

    public function testAFreezeInheritedMidFlightGetsAFullWindowRatherThanAnInstantReport(): void
    {
        // What a leader promoted during a long restore reads: a row whose clocks are hours old,
        // because the progress marks were going to the row of the leader before it. Reporting on
        // that would make every leader change during a healthy operation raise a false alarm.
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, activatedAt: self::STARTED_AT);
        $watchdog = new ProtectedModeWatchdog();
        $inheritedAt = self::STARTED_AT + 100_000;

        $watchdog->tick($inheritedAt);
        $watchdog->tick($inheritedAt + self::SILENCE_TIMEOUT);
        $this->assertSame('', $this->written());

        // And it is still watched: silence from the moment it was taken over is reported.
        $watchdog->tick($inheritedAt + self::SILENCE_TIMEOUT + 1);

        $this->assertVerdict(ProtectedModeStuckVerdict::SILENT);
    }

    public function testOneStuckFreezeIsReportedOnceAndNotOnEveryTick(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, activatedAt: self::STARTED_AT);
        $watchdog = new ProtectedModeWatchdog();
        $stuckAt = self::STARTED_AT + self::SILENCE_TIMEOUT + 1;
        $watchdog->tick(self::STARTED_AT);

        $watchdog->tick($stuckAt);
        $watchdog->tick($stuckAt + 1);
        $watchdog->tick($stuckAt + 2);

        $this->assertSame(1, substr_count($this->written(), 'is stuck:'));
    }

    public function testAQuiesceRoundThatNeverClosesIsReported(): void
    {
        // A freeze stuck half-entered: nothing destructive has run, and it is still only reported.
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVATING, activatedAt: null);
        $watchdog = new ProtectedModeWatchdog();

        // The round is counted from when this process took it over, never from the row's own
        // start: a leader that inherits a freeze would otherwise declare it overdue at once.
        $watchdog->tick(self::STARTED_AT + 10_000);
        $this->assertSame('', $this->written());

        $watchdog->tick(self::STARTED_AT + 10_000 + self::QUIESCE_TIMEOUT + 1);

        $this->assertVerdict(ProtectedModeStuckVerdict::QUIESCE_OVERDUE);
    }

    /** The direct window still owes every follower master's confirmation. */
    public function testADirectWindowRoundThatNeverClosesNamesThePendingMaster(): void
    {
        $this->manualWindow();
        $switch = $this->createMockForIntersectionOfInterfaces([ProtectedModeSwitch::class, ProtectedModeQuiesceRoster::class]);
        $switch->method('pendingRoster')->willReturn(FreezeBarrierRoster::fromNodes(['node-b']));
        Hilos::$cluster->registerProtectedMode($switch);
        $watchdog = new ProtectedModeWatchdog();

        $watchdog->tick(self::STARTED_AT);
        $watchdog->tick(self::STARTED_AT + self::QUIESCE_TIMEOUT);
        $this->assertSame('', $this->written());

        $watchdog->tick(self::STARTED_AT + self::QUIESCE_TIMEOUT + 1);

        $this->assertVerdict(ProtectedModeStuckVerdict::QUIESCE_OVERDUE);
        $this->assertStringContainsString('these nodes never confirmed the freeze: node-b', $this->written());
        $this->assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, Hilos::$rt->hilosProtectedModeRuntime->phase);
    }

    /** A completed manual window owes neither quiesce nor operation progress. */
    public function testADirectWindowWithAClosedRoundStaysQuiet(): void
    {
        $this->manualWindow();
        $switch = $this->createMockForIntersectionOfInterfaces([ProtectedModeSwitch::class, ProtectedModeQuiesceRoster::class]);
        $switch->method('pendingRoster')->willReturn(null);
        Hilos::$cluster->registerProtectedMode($switch);
        $watchdog = new ProtectedModeWatchdog();

        $watchdog->tick(self::STARTED_AT);
        $watchdog->tick(self::STARTED_AT + self::QUIESCE_TIMEOUT + 1);
        $watchdog->tick(self::STARTED_AT + self::SILENCE_TIMEOUT + 1);

        $this->assertSame('', $this->written());
    }

    public function testAStoppedInitiatorIsReportedWithoutWaitingOutAnyThreshold(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, activatedAt: self::STARTED_AT);
        $watchdog = new ProtectedModeWatchdog();

        $watchdog->onAgentStopped(self::INITIATOR_ID);
        $watchdog->tick(self::STARTED_AT + 1);

        $this->assertVerdict(ProtectedModeStuckVerdict::INITIATOR_LOST);
    }

    public function testTheInitiatorLossSurvivesThatAgentStartingAgain(): void
    {
        // The agent-start gate lets the initiator's type start again under the standing freeze, and
        // a fresh instance marks progress. That must not read as the operation coming back: the
        // operation died with the process that was running it.
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, activatedAt: self::STARTED_AT);
        $watchdog = new ProtectedModeWatchdog();

        $watchdog->onAgentStopped(self::INITIATOR_ID);
        $this->stampProgress(self::STARTED_AT + 5);
        $watchdog->tick(self::STARTED_AT + 6);

        $this->assertVerdict(ProtectedModeStuckVerdict::INITIATOR_LOST);
    }

    public function testTheStopOfAnyOtherAgentIsNotTheInitiatorLeaving(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, activatedAt: self::STARTED_AT);
        $watchdog = new ProtectedModeWatchdog();

        $watchdog->onAgentStopped('chat');
        $watchdog->tick(self::STARTED_AT + 1);

        $this->assertSame('', $this->written());
    }

    public function testAFreezeRestoredFromDiskIsReportedOnTheFirstTick(): void
    {
        // A node that came back holding a freeze knows it started no operation behind it, so there
        // is nothing to wait for: whatever was running died with the daemon.
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, activatedAt: self::STARTED_AT);
        $watchdog = new ProtectedModeWatchdog();

        $watchdog->markRestoredFromDisk();
        $watchdog->tick(self::STARTED_AT + 1);

        $this->assertVerdict(ProtectedModeStuckVerdict::RESTORED_FROM_DISK);
    }

    /** An unknown worker policy stays unknown even after every watchdog threshold. */
    public function testRestoredManualWindowWaitsForTheFirstSettingWithoutAlerting(): void
    {
        $mailer = $this->mailTo('ops@example.com');
        $this->manualWindow();
        $watchdog = new ProtectedModeWatchdog();
        $watchdog->markRestoredFromDisk();

        $first = $watchdog->tick(self::STARTED_AT + 1);
        $later = $watchdog->tick(self::STARTED_AT + self::SILENCE_TIMEOUT + self::ALERT_INTERVAL);

        $this->assertNull($first->watchdogVerdict);
        $this->assertNull($first->watchdogManualRestartIsNormal);
        $this->assertSame($first->toArray(), $later->toArray());
        $this->assertSame('', $this->written());
        $this->assertSame('', (string)file_get_contents($this->agentMainLogFile));
        $this->assertSame([], $mailer->sent);
    }

    /** A confirmed routine restart stays clear and emits its warning once. */
    public function testRoutineRestoredManualWindowWritesOneLineAndNoMail(): void
    {
        $mailer = $this->mailTo('ops@example.com');
        $this->manualWindow();
        $watchdog = new ProtectedModeWatchdog();
        $watchdog->markRestoredFromDisk();
        $watchdog->onProtectedModeSettings(true);

        $snapshot = $watchdog->tick(self::STARTED_AT + 1);
        $written = (string)file_get_contents($this->agentMainLogFile);
        $watchdog->tick(self::STARTED_AT + self::ALERT_INTERVAL + 1);

        $this->assertNull($snapshot->watchdogVerdict);
        $this->assertTrue($snapshot->watchdogManualRestartIsNormal);
        $this->assertStringContainsString(ProtectedModeSettingsCatalog::MANUAL_RESTART_IS_NORMAL, $written);
        $this->assertStringContainsString('maintenance:pass', $written);
        $this->assertSame($written, (string)file_get_contents($this->agentMainLogFile));
        $this->assertSame('', $this->written());
        $this->assertSame([], $mailer->sent);
    }

    /** A confirmed nonroutine manual restart reports its current verdict and keeps reminding. */
    public function testNonroutineRestoredManualWindowAlertsAndReminds(): void
    {
        $mailer = $this->mailTo('ops@example.com');
        $this->manualWindow();
        $watchdog = new ProtectedModeWatchdog();
        $watchdog->markRestoredFromDisk();
        $watchdog->onProtectedModeSettings(false);

        $snapshot = $watchdog->tick(self::STARTED_AT + 1);
        $this->assertSame('restored-from-disk', $snapshot->watchdogVerdict);
        $this->assertFalse($snapshot->watchdogManualRestartIsNormal);
        $this->assertStringContainsString('is stuck: the daemon restarted under manual maintenance', $this->written());
        $this->assertStringContainsString('maintenance:pass', $this->written());
        $this->assertCount(1, $mailer->sent);

        $watchdog->tick(self::STARTED_AT + 1 + self::ALERT_INTERVAL);
        $this->assertCount(2, $mailer->sent);
    }

    public function testTurningOffRoutineRestartAlertsTheStandingManualWindow(): void
    {
        $this->manualWindow();
        $watchdog = new ProtectedModeWatchdog();
        $watchdog->markRestoredFromDisk();
        $watchdog->onProtectedModeSettings(true);
        $watchdog->tick(self::STARTED_AT + 1);

        $watchdog->onProtectedModeSettings(false);
        $watchdog->tick(self::STARTED_AT + 2);

        $this->assertStringContainsString('is stuck: the daemon restarted under manual maintenance', $this->written());
    }

    /** A changed policy clears the current verdict while retaining the mail history. */
    public function testTurningOnRoutineRestartStopsRemindersButKeepsTheAllClear(): void
    {
        $mailer = $this->mailTo('ops@example.com');
        $this->manualWindow();
        $watchdog = new ProtectedModeWatchdog();
        $watchdog->markRestoredFromDisk();
        $watchdog->onProtectedModeSettings(false);
        $watchdog->tick(self::STARTED_AT + 1);

        $watchdog->onProtectedModeSettings(true);
        $snapshot = $watchdog->tick(self::STARTED_AT + 1 + self::ALERT_INTERVAL);
        $this->assertNull($snapshot->watchdogVerdict);
        $this->assertSame([], $snapshot->watchdogPendingNodeIds);
        $this->assertTrue($snapshot->watchdogManualRestartIsNormal);
        $this->assertCount(1, $mailer->sent);

        $this->lift();
        $watchdog->tick(self::STARTED_AT + 2 + self::ALERT_INTERVAL);
        $this->assertCount(2, $mailer->sent);
        $this->assertSame(MailTemplateCatalogConstants::PROTECTED_MODE_CLEARED, $mailer->sent[1]['templateKey']);
    }

    public function testTurningRoutineRestartOffAgainRaisesAFreshAlarmImmediately(): void
    {
        $mailer = $this->mailTo('ops@example.com');
        $this->manualWindow();
        $watchdog = new ProtectedModeWatchdog();
        $watchdog->markRestoredFromDisk();
        $watchdog->onProtectedModeSettings(false);
        $watchdog->tick(self::STARTED_AT + 1);
        $this->assertCount(1, $mailer->sent);

        $watchdog->onProtectedModeSettings(true);
        $watchdog->tick(self::STARTED_AT + 2);
        $this->assertCount(1, $mailer->sent);

        $watchdog->onProtectedModeSettings(false);
        $watchdog->tick(self::STARTED_AT + 3);
        $this->assertCount(2, $mailer->sent);
        $this->assertFalse($mailer->sent[1]['params'][ProtectedModeStuckMailTemplate::PARAM_STILL]);
    }

    public function testRoutineRestartSettingDoesNotExemptRestoreWindow(): void
    {
        $this->freeze(
            StateProtectedModeRuntime::PHASE_VERIFYING,
            activatedAt: self::STARTED_AT,
            entryMode: StateProtectedModeRuntime::ENTRY_MODE_FREEZE,
        );
        $watchdog = new ProtectedModeWatchdog();
        $watchdog->markRestoredFromDisk();
        $watchdog->onProtectedModeSettings(true);

        $watchdog->tick(self::STARTED_AT + 1);

        $this->assertVerdict(ProtectedModeStuckVerdict::RESTORED_FROM_DISK);
    }

    public function testRoutineRestartSettingDoesNotExemptFullFreezeNamedManualMaintenance(): void
    {
        $this->freeze(
            StateProtectedModeRuntime::PHASE_ACTIVE,
            activatedAt: self::STARTED_AT,
            operation: StateProtectedModeRuntime::OPERATION_MANUAL_MAINTENANCE,
        );
        $watchdog = new ProtectedModeWatchdog();
        $watchdog->markRestoredFromDisk();
        $watchdog->onProtectedModeSettings(true);

        $watchdog->tick(self::STARTED_AT + 1);

        $this->assertVerdict(ProtectedModeStuckVerdict::RESTORED_FROM_DISK);
    }

    public function testALostInitiatorOutranksTheSilenceItAlsoCauses(): void
    {
        // Both hold at once here, and the stronger statement is the one the operator gets: an
        // initiator known to be gone is a fact, while silence is only an inference from a clock.
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, activatedAt: self::STARTED_AT);
        $watchdog = new ProtectedModeWatchdog();
        $stuckAt = self::STARTED_AT + self::SILENCE_TIMEOUT + 1;
        $watchdog->tick(self::STARTED_AT);

        $watchdog->tick($stuckAt);
        $this->assertVerdict(ProtectedModeStuckVerdict::SILENT);

        $watchdog->onAgentStopped(self::INITIATOR_ID);
        $watchdog->tick($stuckAt + 1);

        $this->assertVerdict(ProtectedModeStuckVerdict::INITIATOR_LOST);
    }

    public function testAnInactiveNodeIsWatchedInCompleteSilence(): void
    {
        Hilos::$rt = new WatchdogTestRtContext();
        Hilos::$rt->mountFeatureItem(StateProtectedModeRuntime::RT_ITEM, StateProtectedModeRuntime::create());

        new ProtectedModeWatchdog()->tick(self::STARTED_AT + 100_000);

        $this->assertSame('', $this->written());
    }

    /** No runtime context means no snapshot and no configuration reads. */
    public function testAProcessWithoutARuntimeRowWatchesNothingInsteadOfFailing(): void
    {
        Hilos::$rt = null;
        Hilos::$env = $this->createMock(EnvAccessor::class);
        Hilos::$env->expects($this->never())->method('offsetGet');

        $this->assertNull(new ProtectedModeWatchdog()->tick(self::STARTED_AT));

        $this->assertSame('', $this->written());
    }

    public function testTheNextFreezeIsJudgedOnItsOwnAfterTheFirstIsLifted(): void
    {
        // Everything remembered is dropped when the phase reaches inactive, the stopped initiator
        // included - otherwise the next operation would be reported stuck the moment it started.
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, activatedAt: self::STARTED_AT);
        $watchdog = new ProtectedModeWatchdog();
        $watchdog->onAgentStopped(self::INITIATOR_ID);
        $watchdog->tick(self::STARTED_AT + 1);
        $this->assertVerdict(ProtectedModeStuckVerdict::INITIATOR_LOST);

        $this->lift();
        $watchdog->tick(self::STARTED_AT + 2);

        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, activatedAt: self::STARTED_AT + 3, startedAt: self::STARTED_AT + 3);
        file_put_contents($this->logFile, '');
        file_put_contents($this->agentLogFile, '');
        $watchdog->tick(self::STARTED_AT + 4);

        $this->assertSame('', $this->written());
    }

    public function testTheAlertRepeatsOnTheIntervalAndNotBefore(): void
    {
        // A stuck freeze is a condition, not an event: the operator who was asleep, or whose mail
        // bounced, is the normal case, so the alarm says the same thing again while it holds.
        $mailer = $this->mailTo('ops@example.com');
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, activatedAt: self::STARTED_AT);
        $watchdog = new ProtectedModeWatchdog();
        $stuckAt = self::STARTED_AT + self::SILENCE_TIMEOUT + 1;

        $watchdog->tick(self::STARTED_AT);
        $watchdog->tick($stuckAt);
        $this->assertCount(1, $mailer->sent);
        $this->assertFalse($mailer->sent[0]['params'][ProtectedModeStuckMailTemplate::PARAM_STILL]);

        $watchdog->tick($stuckAt + self::ALERT_INTERVAL - 1);
        $this->assertCount(1, $mailer->sent);

        $watchdog->tick($stuckAt + self::ALERT_INTERVAL);

        $this->assertCount(2, $mailer->sent);
        $this->assertTrue($mailer->sent[1]['params'][ProtectedModeStuckMailTemplate::PARAM_STILL]);
        $this->assertSame(
            MailTemplateCatalogConstants::PROTECTED_MODE_STUCK,
            $mailer->sent[1]['templateKey'],
        );
    }

    public function testTheAllClearIsSentOnlyForAFreezeThatWasReported(): void
    {
        $mailer = $this->mailTo('ops@example.com');
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, activatedAt: self::STARTED_AT);
        $watchdog = new ProtectedModeWatchdog();
        $stuckAt = self::STARTED_AT + self::SILENCE_TIMEOUT + 1;
        $watchdog->tick(self::STARTED_AT);
        $watchdog->tick($stuckAt);

        $this->lift();
        $watchdog->tick($stuckAt + 60);

        $this->assertCount(2, $mailer->sent);
        $cleared = $mailer->sent[1];
        $this->assertSame(MailTemplateCatalogConstants::PROTECTED_MODE_CLEARED, $cleared['templateKey']);
        // Read off what the watchdog kept: the release clears the operation and both clocks before
        // this runs, so a freeze that is over can no longer describe itself.
        $this->assertSame(
            self::OPERATION,
            $cleared['params'][ProtectedModeClearedMailTemplate::PARAM_OPERATION],
        );
        $this->assertSame('11 minutes', $cleared['params'][ProtectedModeClearedMailTemplate::PARAM_HELD_FOR]);
        $this->assertSame('1 minute', $cleared['params'][ProtectedModeClearedMailTemplate::PARAM_STUCK_FOR]);
    }

    public function testAFreezeThatWorriedNobodyIsLiftedInSilence(): void
    {
        $mailer = $this->mailTo('ops@example.com');
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, activatedAt: self::STARTED_AT);
        $watchdog = new ProtectedModeWatchdog();
        $watchdog->tick(self::STARTED_AT);

        $this->lift();
        $watchdog->tick(self::STARTED_AT + 60);

        $this->assertSame([], $mailer->sent);
        $this->assertSame('', $this->written());
    }

    /** @return iterable<string, array{string, string, string}> Fixed freeze and lift times under each operator policy */
    public static function operatorTimestamps(): iterable
    {
        yield 'recipient without person' => [
            'recipient', '14 Nov 2023 17:13:20 -05:00 (America/New_York)', '14 Nov 2023 17:14:21 -05:00 (America/New_York)',
        ];
        yield 'project' => [
            'project', '14 Nov 2023 17:13:20 -05:00 (America/New_York)', '14 Nov 2023 17:14:21 -05:00 (America/New_York)',
        ];
        yield 'utc' => ['utc', '14 Nov 2023 22:13:20 +00:00 (UTC)', '14 Nov 2023 22:14:21 +00:00 (UTC)'];
    }

    /**
     * @param string $mode Server text policy
     * @param string $frozenSince Expected fixed freeze moment in the alert
     * @param string $liftedAt Expected fixed release moment in the all-clear
     */
    #[DataProvider('operatorTimestamps')]
    public function testOperatorMailUsesThePolicyAndPreservesDurations(string $mode, string $frozenSince, string $liftedAt): void
    {
        $previousMode = getenv(EnvConstants::HILOS_SERVER_TEXT_TIME_ZONE_MODE->name);
        $previousProject = getenv(EnvConstants::HILOS_PROJECT_TIME_ZONE->name);
        $previousTimezone = date_default_timezone_get();
        try {
            putenv(EnvConstants::HILOS_SERVER_TEXT_TIME_ZONE_MODE->name . '=' . $mode);
            putenv(EnvConstants::HILOS_PROJECT_TIME_ZONE->name . '=America/New_York');
            $mailer = $this->mailTo('ops@example.com');
            $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, activatedAt: self::STARTED_AT);
            $watchdog = new ProtectedModeWatchdog();
            $watchdog->onAgentStopped(self::INITIATOR_ID);
            $watchdog->tick(self::STARTED_AT + 1);

            $this->assertCount(1, $mailer->sent);
            $stuck = $mailer->sent[0]['params'];
            $this->assertSame($frozenSince, $stuck[ProtectedModeStuckMailTemplate::PARAM_FROZEN_SINCE]);
            $this->assertSame('less than a minute', $stuck[ProtectedModeStuckMailTemplate::PARAM_FROZEN_FOR]);
            $this->assertStringContainsString($frozenSince, new ProtectedModeStuckMailTemplate()->render($stuck, null)->text);

            $this->lift();
            $watchdog->tick(self::STARTED_AT + 61);

            $this->assertCount(2, $mailer->sent);
            $cleared = $mailer->sent[1]['params'];
            $this->assertSame($liftedAt, $cleared[ProtectedModeClearedMailTemplate::PARAM_LIFTED_AT]);
            $this->assertSame('1 minute', $cleared[ProtectedModeClearedMailTemplate::PARAM_HELD_FOR]);
            $this->assertSame('1 minute', $cleared[ProtectedModeClearedMailTemplate::PARAM_STUCK_FOR]);
            $this->assertStringContainsString($liftedAt, new ProtectedModeClearedMailTemplate()->render($cleared, null)->text);
            $this->assertSame($previousTimezone, date_default_timezone_get());
        } finally {
            putenv(EnvConstants::HILOS_SERVER_TEXT_TIME_ZONE_MODE->name . ($previousMode === false ? '' : '=' . $previousMode));
            putenv(EnvConstants::HILOS_PROJECT_TIME_ZONE->name . ($previousProject === false ? '' : '=' . $previousProject));
        }
    }

    /** A manual window stays clear even without progress past the silence threshold. */
    public function testAManualMaintenanceWindowIsExemptFromSilenceAlerts(): void
    {
        $mailer = $this->mailTo('ops@example.com');
        $this->freeze(
            StateProtectedModeRuntime::PHASE_VERIFYING,
            activatedAt: self::STARTED_AT,
            progressAt: null,
            operation: StateProtectedModeRuntime::OPERATION_MANUAL_MAINTENANCE,
            entryMode: StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW,
        );
        $watchdog = new ProtectedModeWatchdog();

        $watchdog->tick(self::STARTED_AT);
        $watchdog->tick(self::STARTED_AT + self::SILENCE_TIMEOUT + 1);
        $snapshot = $watchdog->tick(self::STARTED_AT + self::SILENCE_TIMEOUT + 1 + self::ALERT_INTERVAL);

        $this->assertNull($snapshot->watchdogVerdict);
        $this->assertSame([], $snapshot->watchdogPendingNodeIds);
        $this->assertSame('', $this->written());
        $this->assertSame([], $mailer->sent);
    }

    public function testARestoreVerificationWindowPastThresholdIsReportedAsSilent(): void
    {
        $this->freeze(
            StateProtectedModeRuntime::PHASE_VERIFYING,
            activatedAt: self::STARTED_AT,
            progressAt: null,
            operation: self::OPERATION,
            entryMode: StateProtectedModeRuntime::ENTRY_MODE_FREEZE,
        );
        $watchdog = new ProtectedModeWatchdog();

        $watchdog->tick(self::STARTED_AT);
        $watchdog->tick(self::STARTED_AT + self::SILENCE_TIMEOUT + 1);

        $this->assertVerdict(ProtectedModeStuckVerdict::SILENT);
    }

    public function testAManualMaintenanceWindowStillReportsALostInitiator(): void
    {
        $this->freeze(
            StateProtectedModeRuntime::PHASE_VERIFYING,
            activatedAt: self::STARTED_AT,
            progressAt: null,
            operation: StateProtectedModeRuntime::OPERATION_MANUAL_MAINTENANCE,
            entryMode: StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW,
        );
        $watchdog = new ProtectedModeWatchdog();

        $watchdog->onAgentStopped(self::INITIATOR_ID);
        $watchdog->tick(self::STARTED_AT + 1);

        $this->assertVerdict(ProtectedModeStuckVerdict::INITIATOR_LOST);
    }

    public function testAFullFreezeUnderManualMaintenanceNameStillJudgesSilence(): void
    {
        $this->freeze(
            StateProtectedModeRuntime::PHASE_ACTIVE,
            activatedAt: self::STARTED_AT,
            progressAt: null,
            operation: StateProtectedModeRuntime::OPERATION_MANUAL_MAINTENANCE,
            entryMode: StateProtectedModeRuntime::ENTRY_MODE_FREEZE,
        );
        $watchdog = new ProtectedModeWatchdog();

        $watchdog->tick(self::STARTED_AT);
        $watchdog->tick(self::STARTED_AT + self::SILENCE_TIMEOUT + 1);

        $this->assertVerdict(ProtectedModeStuckVerdict::SILENT);
    }

    /** A capture describes the current judgment without changing the freeze or sending extra mail. */
    public function testSnapshotsFollowSilenceAndProgressWhileAllClearWaitsForInactive(): void
    {
        $mailer = $this->mailTo('ops@example.com, oncall@example.com ,');
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, activatedAt: self::STARTED_AT);
        $row = Hilos::$rt->hilosProtectedModeRuntime->toArray();
        $watchdog = new ProtectedModeWatchdog();
        $healthy = $watchdog->tick(self::STARTED_AT);

        $this->assertSame([
            ProtectedModeWatchdogSnapshot::watchdogVerdict => null,
            ProtectedModeWatchdogSnapshot::watchdogPendingNodeIds => [],
            ProtectedModeWatchdogSnapshot::watchdogQuiesceTimeoutSeconds => self::QUIESCE_TIMEOUT,
            ProtectedModeWatchdogSnapshot::watchdogSilenceTimeoutSeconds => self::SILENCE_TIMEOUT,
            ProtectedModeWatchdogSnapshot::watchdogAlertIntervalSeconds => self::ALERT_INTERVAL,
            ProtectedModeWatchdogSnapshot::watchdogAlertEmails => ['ops@example.com', 'oncall@example.com'],
            ProtectedModeWatchdogSnapshot::watchdogManualRestartIsNormal => null,
        ], $healthy->toArray());
        $this->assertSame([], $mailer->sent);

        $stuckAt = self::STARTED_AT + self::SILENCE_TIMEOUT + 1;
        $silent = $watchdog->tick($stuckAt);
        $this->assertSame('silent', $silent->watchdogVerdict);
        $this->assertSame([], $silent->watchdogPendingNodeIds);
        $this->assertCount(2, $mailer->sent);
        $this->assertSame($silent->toArray(), $watchdog->tick($stuckAt + 1)->toArray());
        $this->assertCount(2, $mailer->sent);
        $this->assertSame($row, Hilos::$rt->hilosProtectedModeRuntime->toArray());

        $this->stampProgress($stuckAt + 2);
        $progressRow = Hilos::$rt->hilosProtectedModeRuntime->toArray();
        $this->assertSame($healthy->toArray(), $watchdog->tick($stuckAt + 2)->toArray());
        $this->assertCount(2, $mailer->sent);
        $this->assertSame($progressRow, Hilos::$rt->hilosProtectedModeRuntime->toArray());
        $this->assertSame('silent', $silent->watchdogVerdict);

        $this->lift();
        $inactiveRow = Hilos::$rt->hilosProtectedModeRuntime->toArray();
        $this->assertSame($healthy->toArray(), $watchdog->tick($stuckAt + 3)->toArray());
        $this->assertCount(4, $mailer->sent);
        $this->assertSame(MailTemplateCatalogConstants::PROTECTED_MODE_CLEARED, $mailer->sent[2]['templateKey']);
        $this->assertSame($inactiveRow, Hilos::$rt->hilosProtectedModeRuntime->toArray());
        $this->assertSame($healthy->toArray(), $watchdog->tick($stuckAt + 4)->toArray());
        $this->assertCount(4, $mailer->sent);
    }

    /** @return iterable<string, array{string, bool, bool, string}> Overlapping causes and the strongest verdict */
    public static function snapshotCauses(): iterable
    {
        yield 'silence' => ['active', false, false, 'silent'];
        yield 'quiesce before silence' => ['activating', false, false, 'quiesce-overdue'];
        yield 'disk before silence' => ['active', false, true, 'restored-from-disk'];
        yield 'disk before quiesce' => ['activating', false, true, 'restored-from-disk'];
        yield 'loss before disk and quiesce' => ['activating', true, true, 'initiator-lost'];
        yield 'loss before silence' => ['active', true, false, 'initiator-lost'];
    }

    /**
     * @param string $phase Freeze phase
     * @param bool $lost Whether the initiator stopped
     * @param bool $restored Whether the freeze came back from disk
     * @param string $expected Strongest current cause
     */
    #[DataProvider('snapshotCauses')]
    public function testSnapshotsKeepTheJudgesPriority(string $phase, bool $lost, bool $restored, string $expected): void
    {
        $this->freeze($phase, activatedAt: null);
        $row = Hilos::$rt->hilosProtectedModeRuntime->toArray();
        $switch = $this->createMockForIntersectionOfInterfaces([ProtectedModeSwitch::class, ProtectedModeQuiesceRoster::class]);
        $switch->method('pendingRoster')->willReturn(FreezeBarrierRoster::fromNodes(['node-b']));
        Hilos::$cluster->registerProtectedMode($switch);
        $watchdog = new ProtectedModeWatchdog();
        $watchdog->tick(self::STARTED_AT);
        if ($lost) {
            $watchdog->onAgentStopped(self::INITIATOR_ID);
        }
        if ($restored) {
            $watchdog->markRestoredFromDisk();
        }

        $snapshot = $watchdog->tick(self::STARTED_AT + self::SILENCE_TIMEOUT + 1);

        $this->assertSame($expected, $snapshot->watchdogVerdict);
        $this->assertSame($expected === 'quiesce-overdue' ? ['node-b'] : [], $snapshot->watchdogPendingNodeIds);
        $this->assertVerdict(ProtectedModeStuckVerdict::from($expected));
        $this->assertSame($row, Hilos::$rt->hilosProtectedModeRuntime->toArray());
    }

    /** Even an inactive row carries the effective configured values rather than catalog or failure defaults. */
    public function testInactiveSnapshotResolvesTheConfiguredThresholds(): void
    {
        putenv(EnvConstants::HILOS_PROTECTED_MODE_QUIESCE_TIMEOUT->name . '=41');
        putenv(EnvConstants::HILOS_PROTECTED_MODE_SILENCE_TIMEOUT->name . '=721');
        putenv(EnvConstants::HILOS_PROTECTED_MODE_ALERT_INTERVAL->name . '=1234');
        putenv(EnvConstants::HILOS_PROTECTED_MODE_ALERT_EMAILS->name . '=');
        $this->lift();

        $snapshot = new ProtectedModeWatchdog()->tick(self::STARTED_AT);

        $this->assertNull($snapshot->watchdogVerdict);
        $this->assertSame([], $snapshot->watchdogPendingNodeIds);
        $this->assertSame(41, $snapshot->watchdogQuiesceTimeoutSeconds);
        $this->assertSame(721, $snapshot->watchdogSilenceTimeoutSeconds);
        $this->assertSame(1234, $snapshot->watchdogAlertIntervalSeconds);
        $this->assertSame([], $snapshot->watchdogAlertEmails);
        $this->assertNull($snapshot->watchdogManualRestartIsNormal);
        $this->assertSame('', $this->written());
    }

    /** Pending nodes stay current even while a mail reminder is suppressed. */
    public function testSnapshotsRefreshPendingNodesBeforeTheReminderAndClearThemWithTheCause(): void
    {
        $mailer = $this->mailTo('ops@example.com');
        $this->manualWindow();
        $pending = ['node-b', 'node-c'];
        $switch = $this->createMockForIntersectionOfInterfaces([ProtectedModeSwitch::class, ProtectedModeQuiesceRoster::class]);
        $switch->method('pendingRoster')->willReturnCallback(static function () use (&$pending): ?FreezeBarrierRoster {
            return $pending === [] ? null : FreezeBarrierRoster::fromNodes($pending);
        });
        Hilos::$cluster->registerProtectedMode($switch);
        $row = Hilos::$rt->hilosProtectedModeRuntime->toArray();
        $watchdog = new ProtectedModeWatchdog();
        $watchdog->tick(self::STARTED_AT);
        $stuckAt = self::STARTED_AT + self::QUIESCE_TIMEOUT + 1;

        $snapshot = $watchdog->tick($stuckAt);
        $this->assertSame('quiesce-overdue', $snapshot->watchdogVerdict);
        $this->assertSame(['node-b', 'node-c'], $snapshot->watchdogPendingNodeIds);
        $this->assertCount(1, $mailer->sent);

        $pending = ['node-c'];
        $snapshot = $watchdog->tick($stuckAt + 1);
        $this->assertSame('quiesce-overdue', $snapshot->watchdogVerdict);
        $this->assertSame(['node-c'], $snapshot->watchdogPendingNodeIds);
        $this->assertCount(1, $mailer->sent);

        $pending = [];
        $snapshot = $watchdog->tick($stuckAt + 2);
        $this->assertNull($snapshot->watchdogVerdict);
        $this->assertSame([], $snapshot->watchdogPendingNodeIds);
        $this->assertCount(1, $mailer->sent);
        $this->assertSame($row, Hilos::$rt->hilosProtectedModeRuntime->toArray());
    }

    /** Sticky facts end with a freeze; the last worker policy remains process configuration. */
    public function testSnapshotsClearStickyFactsOnInactiveAndKeepTheReportedPolicyForANewFreeze(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, activatedAt: self::STARTED_AT);
        $watchdog = new ProtectedModeWatchdog();
        $watchdog->markRestoredFromDisk();
        $watchdog->onAgentStopped(self::INITIATOR_ID);
        $watchdog->onProtectedModeSettings(false);
        $snapshot = $watchdog->tick(self::STARTED_AT);
        $this->assertSame('initiator-lost', $snapshot->watchdogVerdict);
        $this->assertFalse($snapshot->watchdogManualRestartIsNormal);

        $this->lift();
        $inactive = $watchdog->tick(self::STARTED_AT + 1);
        $this->assertNull($inactive->watchdogVerdict);
        $this->assertSame([], $inactive->watchdogPendingNodeIds);
        $this->assertFalse($inactive->watchdogManualRestartIsNormal);

        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, activatedAt: self::STARTED_AT);
        $this->assertSame($inactive->toArray(), $watchdog->tick(self::STARTED_AT + 2)->toArray());
    }

    /** Every resolved configuration value survives a failed env read without a log per tick. */
    public function testSnapshotsCacheFallbackConfigurationAndRecipientFailures(): void
    {
        $env = $this->getMockBuilder(EnvAccessor::class)->onlyMethods(['effectiveValueFor'])->getMock();
        $env->expects($this->exactly(4))->method('effectiveValueFor')->willThrowException(new EnvInvalidValueException('unreadable'));
        Hilos::$env = $env;
        $this->lift();
        $mailer = new WatchdogRecordingMailer();
        Hilos::$mail = $mailer;
        $watchdog = new ProtectedModeWatchdog();

        $snapshot = $watchdog->tick(self::STARTED_AT);
        $written = $this->written();
        $this->assertNull($snapshot->watchdogVerdict);
        $this->assertSame(30, $snapshot->watchdogQuiesceTimeoutSeconds);
        $this->assertSame(600, $snapshot->watchdogSilenceTimeoutSeconds);
        $this->assertSame(900, $snapshot->watchdogAlertIntervalSeconds);
        $this->assertSame([], $snapshot->watchdogAlertEmails);
        $this->assertSame(3, substr_count($written, 'falling back to'));
        $this->assertSame(1, substr_count($written, 'The alert recipient list is unreadable'));
        $this->assertSame($snapshot->toArray(), $watchdog->tick(self::STARTED_AT + 1)->toArray());
        $this->assertSame($written, $this->written());
        $this->assertSame([], $mailer->sent);
    }

    /** @return iterable<string, array{?string, ?bool}> Snapshot values with nullable and confirmed worker policies */
    public static function snapshotRoundtrips(): iterable
    {
        yield 'clear, unknown policy' => [null, null];
        yield 'silent, routine restart' => ['silent', true];
        yield 'overdue, nonroutine restart' => ['quiesce-overdue', false];
        yield 'lost initiator' => ['initiator-lost', null];
        yield 'restored from disk' => ['restored-from-disk', false];
    }

    /**
     * @param ?string $verdict Current cause
     * @param ?bool $policy Worker-reported restart policy
     */
    #[DataProvider('snapshotRoundtrips')]
    public function testSnapshotRoundtripPreservesEveryField(?string $verdict, ?bool $policy): void
    {
        $snapshot = new ProtectedModeWatchdogSnapshot(
            watchdogVerdict: $verdict,
            watchdogPendingNodeIds: $verdict === 'quiesce-overdue' ? ['node-b', 'node-c'] : [],
            watchdogQuiesceTimeoutSeconds: 41,
            watchdogSilenceTimeoutSeconds: 721,
            watchdogAlertIntervalSeconds: 1234,
            watchdogAlertEmails: ['Ops@Example.com', 'oncall@example.com'],
            watchdogManualRestartIsNormal: $policy,
        );

        $this->assertEquals($snapshot, ProtectedModeWatchdogSnapshot::fromArray($snapshot->toArray()));
        $this->assertSame($snapshot->toArray(), ProtectedModeWatchdogSnapshot::fromJson($snapshot->toJson())->toArray());
    }

    /** @return iterable<string, array{string, mixed}> Invalid fields that must not be coerced or silently dropped */
    public static function malformedSnapshotFields(): iterable
    {
        yield 'nonstring verdict' => [ProtectedModeWatchdogSnapshot::watchdogVerdict, false];
        yield 'unknown verdict' => [ProtectedModeWatchdogSnapshot::watchdogVerdict, 'unknown'];
        yield 'pending map' => [ProtectedModeWatchdogSnapshot::watchdogPendingNodeIds, ['node' => 'node-b']];
        yield 'nonstring pending node' => [ProtectedModeWatchdogSnapshot::watchdogPendingNodeIds, [42]];
        yield 'missing pending list' => [ProtectedModeWatchdogSnapshot::watchdogPendingNodeIds, null];
        yield 'string quiesce timeout' => [ProtectedModeWatchdogSnapshot::watchdogQuiesceTimeoutSeconds, '30'];
        yield 'missing silence timeout' => [ProtectedModeWatchdogSnapshot::watchdogSilenceTimeoutSeconds, null];
        yield 'float alert interval' => [ProtectedModeWatchdogSnapshot::watchdogAlertIntervalSeconds, 900.0];
        yield 'missing recipients' => [ProtectedModeWatchdogSnapshot::watchdogAlertEmails, null];
        yield 'recipient map' => [ProtectedModeWatchdogSnapshot::watchdogAlertEmails, ['ops' => 'ops@example.com']];
        yield 'nonstring recipient' => [ProtectedModeWatchdogSnapshot::watchdogAlertEmails, [false]];
        yield 'nonbool restart policy' => [ProtectedModeWatchdogSnapshot::watchdogManualRestartIsNormal, 'false'];
    }

    /**
     * @param string $key Field to corrupt
     * @param mixed $value Invalid field value, or null to remove the required key
     */
    #[DataProvider('malformedSnapshotFields')]
    public function testMalformedSnapshotIsRefused(string $key, mixed $value): void
    {
        $data = new ProtectedModeWatchdogSnapshot(null, [], 30, 600, 900, [], null)->toArray();
        if ($value === null) {
            unset($data[$key]);
        } else {
            $data[$key] = $value;
        }

        $this->expectException(InvalidFormatException::class);
        ProtectedModeWatchdogSnapshot::fromArray($data);
    }

    public function testPairedClockPreservesStrictBoundaryAndOriginalDueAcrossWallChanges(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVATING, activatedAt: null);
        $watchdog = new ProtectedModeWatchdog();
        $watchdog->tick(self::STARTED_AT, 100.0, self::STARTED_AT + 0.75);
        $deadline = $this->watchdogField($watchdog, 'quiesceDeadline');
        self::assertSame(130.25, $deadline);
        $equal = $watchdog->tick(self::STARTED_AT + 30, 129.25, self::STARTED_AT + 30.75);
        self::assertNull($equal->watchdogVerdict);
        // A changed wall clock and an unrelated fact cannot spend or renew process time.
        $watchdog->noteChanged();
        self::assertNull($watchdog->tick(self::STARTED_AT + 50_000, 130.0, self::STARTED_AT + 50_000.5)->watchdogVerdict);
        self::assertSame($deadline, $this->watchdogField($watchdog, 'quiesceDeadline'));
        self::assertSame('quiesce-overdue', $watchdog->tick(self::STARTED_AT + 31, 130.25, self::STARTED_AT + 31.0)->watchdogVerdict);
    }

    public function testSilenceUsesFallbackChainAndAnIdenticalEpochProgressDoesNotRenewItsWindow(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, activatedAt: self::STARTED_AT + 100, progressAt: self::STARTED_AT + 5);
        $watchdog = new ProtectedModeWatchdog();
        $watchdog->tick(self::STARTED_AT, 100.0, self::STARTED_AT + 0.25);
        self::assertSame(705.75, $this->watchdogField($watchdog, 'silenceDeadline'));
        $watchdog->noteChanged();
        $watchdog->tick(self::STARTED_AT + 5, 105.4, self::STARTED_AT + 5.4);
        self::assertSame(705.75, $this->watchdogField($watchdog, 'silenceDeadline'));
        self::assertNull($watchdog->tick(self::STARTED_AT + 605, 704.75, self::STARTED_AT + 605.0)->watchdogVerdict);
        self::assertSame('silent', $watchdog->tick(self::STARTED_AT + 606, 705.75, self::STARTED_AT + 606.0)->watchdogVerdict);
    }

    public function testOnlyTheNewProgressTimeRenewsTheDeadlineAfterAnEpochChange(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, activatedAt: self::STARTED_AT, progressAt: self::STARTED_AT);
        $watchdog = new ProtectedModeWatchdog();
        $watchdog->tick(self::STARTED_AT, 100.0, (float)self::STARTED_AT);
        $due = $this->watchdogField($watchdog, 'silenceDeadline');
        $view = Hilos::$rt->hilosProtectedModeRuntime;
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
        try {
            $view->actions->updateProgressEpoch('first-path');
            $view->actions->updateProgressEpoch(null);
            $view->actions->updateProgressEpoch('next-path');
        } finally {
            RtTruthSourceRegistry::unregisterDaemon(StateProtectedModeRuntime::RT_ITEM);
        }
        $watchdog->noteChanged();
        $watchdog->tick(self::STARTED_AT + 10, 110.0, self::STARTED_AT + 10.0);
        self::assertSame($due, $this->watchdogField($watchdog, 'silenceDeadline'));

        $this->stampProgress(self::STARTED_AT + 20);
        $watchdog->noteChanged();
        $watchdog->tick(self::STARTED_AT + 20, 120.0, self::STARTED_AT + 20.0);
        self::assertSame($due + 20.0, $this->watchdogField($watchdog, 'silenceDeadline'));
        $watchdog->noteChanged();
        $watchdog->tick(self::STARTED_AT + 25, 125.0, self::STARTED_AT + 25.0);
        self::assertSame($due + 20.0, $this->watchdogField($watchdog, 'silenceDeadline'));
    }

    /**
     * @param string $phase Phase whose own original deadline wakes the quiet native base
     * @param int $timeout Existing production threshold, never shortened
     * @param string $verdict Cause expected at its first strictly overdue integer second
     */
    #[DataProvider('nativeThresholds')]
    public function testNativeDueWakesWithoutInputAndArmsOnlyTheReminder(string $phase, int $timeout, string $verdict): void
    {
        $this->freeze($phase, activatedAt: null);
        $mailer = $this->mailTo('ops@example.com');
        $watchdog = new ProtectedModeWatchdog();
        $loop = $this->watchdogLoop($watchdog);
        $mono = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND - $timeout - 2.0;
        // Observe before the threshold on a paired axis whose original due is already native-due.
        $watchdog->dispatchReady((float)self::STARTED_AT, $mono);
        self::assertFalse($watchdog->hasReadyWork());
        self::assertSame([], $mailer->sent);
        $loop->tick();
        self::assertTrue($watchdog->hasReadyWork());
        $watchdog->dispatchReady((float)(self::STARTED_AT + $timeout + 1), $mono + $timeout + 1);
        self::assertCount(1, $mailer->sent);
        self::assertSame($verdict, $this->watchdogField($watchdog, 'reported')->value);
        self::assertSame($mono + $timeout + 1 + self::ALERT_INTERVAL, $this->watchdogTimer($watchdog)->getDeadline());
        $loop->tick();
        self::assertFalse($watchdog->hasReadyWork());
        self::assertFalse($loop->hasReadyWork());
        // Its next native due is the real reminder, including equality.
        $watchdog->noteChanged();
        $watchdog->dispatchReady((float)(self::STARTED_AT + $timeout + self::ALERT_INTERVAL), $mono + $timeout + self::ALERT_INTERVAL);
        self::assertCount(1, $mailer->sent);
        $watchdog->noteChanged();
        $watchdog->dispatchReady((float)(self::STARTED_AT + $timeout + 1 + self::ALERT_INTERVAL),
            $mono + $timeout + 1 + self::ALERT_INTERVAL);
        self::assertCount(2, $mailer->sent);
    }

    /** @return iterable<string, array{string, int, string}> Independent native causes */
    public static function nativeThresholds(): iterable
    {
        yield 'quiesce' => [StateProtectedModeRuntime::PHASE_ACTIVATING, 30, 'quiesce-overdue'];
        yield 'silence' => [StateProtectedModeRuntime::PHASE_ACTIVE, 600, 'silent'];
    }

    public function testQuietNativeReminderWakesAtItsOriginalDueWithoutAnotherFact(): void
    {
        $mailer = $this->mailTo('ops@example.com');
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, activatedAt: self::STARTED_AT);
        $watchdog = new ProtectedModeWatchdog();
        $watchdog->onAgentStopped(self::INITIATOR_ID);
        $loop = $this->watchdogLoop($watchdog);
        $mono = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND - 901.0;
        $watchdog->dispatchReady((float)self::STARTED_AT, $mono);
        self::assertCount(1, $mailer->sent);
        self::assertFalse($watchdog->hasReadyWork());
        $loop->tick();
        self::assertTrue($watchdog->hasReadyWork());
        self::assertCount(1, $mailer->sent, 'Native dispatch only cues the guarded phase');
        $watchdog->dispatchReady((float)(self::STARTED_AT + 900), $mono + 900.0);
        self::assertCount(2, $mailer->sent);
        self::assertSame($mono + 1800.0, $this->watchdogTimer($watchdog)->getDeadline());
        $loop->tick();
        self::assertFalse($loop->hasReadyWork());
        self::assertFalse($watchdog->hasReadyWork());
    }

    public function testFutureDeadlineSurvivesUnrelatedFactsSelfSyncAndRebinding(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, activatedAt: self::STARTED_AT);
        $watchdog = new ProtectedModeWatchdog();
        $loop = $this->watchdogLoop($watchdog);
        $mono = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
        $watchdog->dispatchReady(self::STARTED_AT + 0.5, $mono);
        $deadline = $this->watchdogTimer($watchdog)->getDeadline();
        $generation = new ReflectionProperty(EventLoopTimer::class, 'generation')->getValue($this->watchdogTimer($watchdog));
        for ($offset = 1; $offset < 5; ++$offset) {
            $watchdog->noteChanged();
            $watchdog->dispatchReady(self::STARTED_AT + $offset + 0.8, $mono + $offset);
            $loop->tick();
            self::assertSame($deadline, $this->watchdogTimer($watchdog)->getDeadline());
            self::assertSame($generation, new ReflectionProperty(EventLoopTimer::class, 'generation')->getValue($this->watchdogTimer($watchdog)));
            self::assertFalse($loop->hasReadyWork());
        }
        $oldTimer = $this->watchdogTimer($watchdog);
        $stale = new ReflectionProperty(EventLoopTimer::class, 'callback')->getValue($oldTimer);
        $watchdog->detachEventLoop();
        $this->watchdogLoop($watchdog);
        $watchdog->dispatchReady(self::STARTED_AT + 5.9, $mono + 5.0);
        self::assertSame($deadline, $this->watchdogTimer($watchdog)->getDeadline());
        $stale();
        $oldTimer->close();
        self::assertFalse($watchdog->hasReadyWork());
        self::assertSame($deadline, $this->watchdogTimer($watchdog)->getDeadline());
    }

    public function testDemotionCancelsNativeWorkAndPromotionKeepsStickyInitiatorAndMailHistory(): void
    {
        $mailer = $this->mailTo('ops@example.com');
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, activatedAt: self::STARTED_AT);
        $watchdog = new ProtectedModeWatchdog();
        $watchdog->onAgentStopped(self::INITIATOR_ID);
        $leader = true;
        $loop = new EventLoop();
        $this->loops[] = $loop;
        $watchdog->attachEventLoop($loop, static function () use (&$leader): bool { return $leader; }, static function (): void {});
        $mono = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
        $watchdog->dispatchReady((float)self::STARTED_AT, $mono);
        $reminder = $this->watchdogTimer($watchdog)->getDeadline();
        self::assertCount(1, $mailer->sent);
        $leader = false;
        $watchdog->noteChanged();
        $watchdog->dispatchReady();
        self::assertNull($this->watchdogTimer($watchdog)->getDeadline());
        self::assertFalse($watchdog->hasReadyWork());
        $leader = true;
        $watchdog->noteChanged();
        $watchdog->dispatchReady((float)(self::STARTED_AT + 1), $mono + 1.0);
        self::assertSame($reminder, $this->watchdogTimer($watchdog)->getDeadline());
        self::assertCount(1, $mailer->sent);
        self::assertSame('initiator-lost', $this->watchdogField($watchdog, 'reported')->value);
        $this->lift();
        $watchdog->noteChanged();
        $watchdog->dispatchReady((float)(self::STARTED_AT + 2), $mono + 2.0);
        self::assertCount(2, $mailer->sent);
        self::assertNull($this->watchdogTimer($watchdog)->getDeadline());
    }

    public function testProgressClearsTheScreenWithoutRearmingAPastReminderOrMailingAllClear(): void
    {
        $mailer = $this->mailTo('ops@example.com');
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, activatedAt: self::STARTED_AT);
        $watchdog = new ProtectedModeWatchdog();
        $this->watchdogLoop($watchdog);
        $mono = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
        $watchdog->dispatchReady((float)self::STARTED_AT, $mono);
        $stuckAt = self::STARTED_AT + 601;
        $watchdog->noteChanged();
        $watchdog->dispatchReady((float)$stuckAt, $mono + 601.0);
        self::assertCount(1, $mailer->sent);
        $at = $stuckAt + self::ALERT_INTERVAL + 1;
        $this->stampProgress($at);
        $snapshot = $watchdog->tick($at, $mono + 1502.0, (float)$at);
        self::assertNull($snapshot->watchdogVerdict);
        self::assertCount(1, $mailer->sent);
        self::assertSame($mono + 2103.0, $this->watchdogTimer($watchdog)->getDeadline());
        $this->lift();
        $watchdog->tick($at + 1, $mono + 1503.0, (float)($at + 1));
        self::assertCount(2, $mailer->sent);
        self::assertNull($this->watchdogTimer($watchdog)->getDeadline());
    }

    public function testRestoredManualPolicyBeforeBindingSuppressesNativeRemindersButRetainsAllClear(): void
    {
        $mailer = $this->mailTo('ops@example.com');
        $this->manualWindow();
        $watchdog = new ProtectedModeWatchdog();
        $watchdog->markRestoredFromDisk();
        $loop = $this->watchdogLoop($watchdog);
        $mono = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
        $watchdog->dispatchReady((float)self::STARTED_AT, $mono);
        self::assertSame([], $mailer->sent);
        self::assertSame('', $this->written());
        self::assertNull($this->watchdogTimer($watchdog)->getDeadline());
        $watchdog->onProtectedModeSettings(true);
        $watchdog->dispatchReady((float)(self::STARTED_AT + 1), $mono + 1.0);
        self::assertSame([], $mailer->sent);
        self::assertNull($this->watchdogTimer($watchdog)->getDeadline());
        $watchdog->onProtectedModeSettings(false);
        $watchdog->dispatchReady((float)(self::STARTED_AT + 2), $mono + 2.0);
        self::assertCount(1, $mailer->sent);
        self::assertSame($mono + 902.0, $this->watchdogTimer($watchdog)->getDeadline());
        $watchdog->onProtectedModeSettings(true);
        $watchdog->dispatchReady((float)(self::STARTED_AT + 3), $mono + 3.0);
        self::assertNull($this->watchdogTimer($watchdog)->getDeadline());
        self::assertSame(self::STARTED_AT + 2, $this->watchdogField($watchdog, 'alarmRaisedAt'));
        $loop->tick();
        self::assertFalse($watchdog->hasReadyWork());
        self::assertFalse($loop->hasReadyWork());
        $this->lift();
        $watchdog->noteChanged();
        $watchdog->dispatchReady((float)(self::STARTED_AT + 4), $mono + 4.0);
        self::assertCount(2, $mailer->sent);
    }

    public function testNativeHandlesDoNotRetainWatchdogAndRealArmingFailurePropagates(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, activatedAt: self::STARTED_AT);
        $watchdog = new ProtectedModeWatchdog();
        $this->watchdogLoop($watchdog);
        $weak = WeakReference::create($watchdog);
        unset($watchdog);
        self::assertNull($weak->get());
        $watchdog = new ProtectedModeWatchdog();
        $this->watchdogLoop($watchdog);
        $this->watchdogTimer($watchdog)->close();
        $this->expectException(EventLoopException::class);
        $watchdog->dispatchReady();
    }

    /**
     * @param ProtectedModeWatchdog $watchdog Owner to bind; no source or publication side effects
     * @return EventLoop Existing native scheduler shape
     */
    private function watchdogLoop(ProtectedModeWatchdog $watchdog): EventLoop
    {
        $loop = new EventLoop();
        $this->loops[] = $loop;
        $watchdog->attachEventLoop($loop, static fn (): bool => true, static function (): void {});

        return $loop;
    }

    /**
     * @param ProtectedModeWatchdog $watchdog Owner whose private wait is observed
     * @return EventLoopTimer Exact current native handle
     */
    private function watchdogTimer(ProtectedModeWatchdog $watchdog): EventLoopTimer
    {
        return $this->watchdogField($watchdog, 'timer');
    }

    /**
     * @param ProtectedModeWatchdog $watchdog Owner whose original basis is observed
     * @param string $field Private native state name
     * @return mixed Current local state
     */
    private function watchdogField(ProtectedModeWatchdog $watchdog, string $field): mixed
    {
        return new ReflectionProperty(ProtectedModeWatchdog::class, $field)->getValue($watchdog);
    }

    /**
     * Points the mail facade at a recorder and configures who the alert goes to.
     *
     * @param string $address Recipient the alert is configured for
     * @return WatchdogRecordingMailer Recorder the case reads its assertions from
     */
    private function mailTo(string $address): WatchdogRecordingMailer
    {
        putenv(EnvConstants::HILOS_PROTECTED_MODE_ALERT_EMAILS->name . '=' . $address);
        putenv(EnvConstants::MAIL_WORKER_COUNT->name . '=1');
        $mailer = new WatchdogRecordingMailer();
        Hilos::$mail = $mailer;

        return $mailer;
    }

    /**
     * Mounts a freeze row with the timestamps a case needs, as a node under a freeze carries it.
     *
     * @param string $phase Phase the freeze stands on
     * @param ?int $activatedAt Epoch seconds the freeze settled, or null while it is still activating
     * @param ?int $progressAt Epoch seconds of the last progress mark, or null when none was left
     * @param int $startedAt Epoch seconds the freeze began
     * @param string $operation Operation the freeze protects
     * @param string $entryMode Entry mode the freeze arrived through
     */
    private function freeze(
        string $phase,
        ?int $activatedAt,
        ?int $progressAt = null,
        int $startedAt = self::STARTED_AT,
        string $operation = self::OPERATION,
        string $entryMode = StateProtectedModeRuntime::ENTRY_MODE_FREEZE,
    ): void {
        Hilos::$rt = new WatchdogTestRtContext();
        Hilos::$rt->mountFeatureItem(StateProtectedModeRuntime::RT_ITEM, StateProtectedModeRuntime::fromRow([
            StateProtectedModeRuntime::phase => $phase,
            StateProtectedModeRuntime::entryMode => $entryMode,
            StateProtectedModeRuntime::operation => $operation,
            StateProtectedModeRuntime::initiatorAgentType => self::INITIATOR_TYPE,
            StateProtectedModeRuntime::initiatorAgentIndex => self::INITIATOR_INDEX,
            StateProtectedModeRuntime::initiatorNodeId => 'node-a',
            StateProtectedModeRuntime::startedAt => $startedAt * TimeConstants::MS_PER_SECOND,
            StateProtectedModeRuntime::activatedAt => $activatedAt,
            StateProtectedModeRuntime::progressAt => $progressAt,
            StateProtectedModeRuntime::passHashes => [],
            StateProtectedModeRuntime::admittedSessionTokenHashes => [],
            StateProtectedModeRuntime::circleSessionTokenHashes => [],
            StateProtectedModeRuntime::circleNamedCount => 0,
            StateProtectedModeRuntime::circlePhotographed => false,
            StateProtectedModeRuntime::enteredFromBrowser => false,
        ]));
    }

    /** Mounts the manual maintenance window that is exempt from silence. */
    private function manualWindow(): void
    {
        $this->freeze(
            StateProtectedModeRuntime::PHASE_VERIFYING,
            activatedAt: self::STARTED_AT,
            operation: StateProtectedModeRuntime::OPERATION_MANUAL_MAINTENANCE,
            entryMode: StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW,
        );
    }

    /**
     * Puts a progress mark on the freeze, as a live operation's report leaves one.
     *
     * Re-mounted rather than written through the actions: the row keeps its operation and its
     * start, which is what the watchdog fingerprints, so this is the same freeze with one more
     * thing said about it.
     *
     * @param int $at Epoch seconds of the mark
     */
    private function stampProgress(int $at): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, activatedAt: self::STARTED_AT, progressAt: $at);
    }

    /**
     * Lifts the freeze, leaving the node carrying the inactive row a release leaves behind.
     */
    private function lift(): void
    {
        Hilos::$rt = new WatchdogTestRtContext();
        Hilos::$rt->mountFeatureItem(StateProtectedModeRuntime::RT_ITEM, StateProtectedModeRuntime::create());
    }

    /**
     * Asserts the log carries the report of exactly this verdict.
     *
     * The verdict is read off the wording rather than off a getter: the report IS the class's
     * output, and a test that asked the object what it thought would pass over a watchdog that
     * decided correctly and told nobody.
     *
     * @param ProtectedModeStuckVerdict $verdict Verdict the report must carry
     */
    private function assertVerdict(ProtectedModeStuckVerdict $verdict): void
    {
        $written = $this->written();
        $this->assertStringContainsString('is stuck:', $written);
        $this->assertStringContainsString(self::problemOf($verdict), $written);
    }

    /**
     * The clause the report carries for one verdict.
     *
     * @param ProtectedModeStuckVerdict $verdict Verdict to word
     * @return string Fragment of the report unique to that verdict
     */
    private static function problemOf(ProtectedModeStuckVerdict $verdict): string
    {
        return match ($verdict) {
            ProtectedModeStuckVerdict::INITIATOR_LOST => 'the initiator stopped ',
            ProtectedModeStuckVerdict::RESTORED_FROM_DISK => 'restored from disk',
            ProtectedModeStuckVerdict::QUIESCE_OVERDUE => 'never confirmed the freeze',
            ProtectedModeStuckVerdict::SILENT => 'has reported no progress for',
        };
    }

    /**
     * @return string Everything written to the log so far
     */
    private function written(): string
    {
        return (string)file_get_contents($this->agentLogFile);
    }
}

/**
 * Project context that registers no runtime state of its own: the framework mount supplies the
 * freeze row.
 *
 * Named apart from its neighbours on purpose - the protected-mode test files share one namespace,
 * so one context name could not carry two classes and the suite would not load.
 */
final class WatchdogTestRtContext extends RtContext
{
    public function configure(): void
    {
    }
}

/**
 * A mailer that records what would have been queued instead of queueing it.
 *
 * Its own class rather than a share of the notifier test's recorder: PHPUnit includes a test file
 * when it runs it, so a helper borrowed across files works only while the order happens to favour
 * it, and these cases would fail for a reason that has nothing to do with the watchdog.
 */
final class WatchdogRecordingMailer extends HilosMailer
{
    /** @var list<array{to: string, templateKey: ?string, params: array<string, mixed>}> Captured sends */
    public array $sent = [];

    /**
     * @param EmailMessage|MailSendSignalData $message Message the notifier handed over
     */
    public function send(EmailMessage|MailSendSignalData $message): void
    {
        if (!$message instanceof MailSendSignalData) {
            return;
        }

        $this->sent[] = [
            'to' => $message->to,
            'templateKey' => $message->templateKey,
            'params' => $message->params,
        ];
    }
}
