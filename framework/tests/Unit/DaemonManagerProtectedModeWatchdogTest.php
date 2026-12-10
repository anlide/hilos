<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Closure;
use DateTimeImmutable;
use Generator;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\PendingLeadership;
use Hilos\Cluster\Peer\Topic\FreezeBarrierRoster;
use Hilos\Cluster\StandaloneLeadership;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Agent\Exception\AgentDaemonCreationFailedException;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\ProtectedMode\ProtectedModeSourceBinding;
use Hilos\ProtectedMode\ProtectedModeWatchdog;
use Hilos\Runtime\Ordinary\RtOrdinaryAdmission;
use Hilos\Runtime\Ordinary\RtOrdinaryQueue;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Runtime\RtSyncApplicator;
use Hilos\Runtime\RtSnapshot;
use Hilos\Socket\Server\WorkerServer;
use Hilos\ProtectedMode\FreezeWindowWritePause;
use ReflectionClass;
use ReflectionProperty;
use WeakReference;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Sync\DTO\RtSyncSignalDataInterface;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Log\AgentLogStream;
use Hilos\Log\LogLineReader;
use Hilos\Mail\DTO\MailSendSignalData;
use Hilos\Mail\EmailMessage;
use Hilos\Mail\HilosMailer;
use Hilos\Mail\Template\ProtectedModeClearedMailTemplate;
use Hilos\Mail\Template\ProtectedModeStuckMailTemplate;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\ProtectedMode\DTO\ProtectedModeWatchdogSnapshot;
use Hilos\ProtectedMode\FreezeDispatchBudget;
use Hilos\ProtectedMode\ProtectedModeQuiesceRoster;
use Hilos\ProtectedMode\ProtectedModeSwitch;
use Hilos\Runtime\Exception\TruthSource\RtTruthSourceWriteNotAllowedException;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/** The master's bounded watchdog publication and its existing singleton-duties gate. */
final class DaemonManagerProtectedModeWatchdogTest extends TestCase
{
    private ?RtContext $previousRuntime = null;

    private ?SignalRouter $previousRouter = null;

    private ?ClusterContext $previousCluster = null;

    private ?EnvAccessor $previousEnv = null;

    private ?HilosMailer $previousMailer = null;

    /** @var class-string<Hilos> App bound before these isolated master passes */
    private string $previousAppClass;

    /** @var array<string, string|false> Environment values restored after each test */
    private array $previousEnvironment = [];

    private string $logDirectory;

    /** @var list<EventLoop> Native loops released after each fixture */
    private array $loops = [];

    protected function setUp(): void
    {
        $this->previousRuntime = Hilos::$rt;
        $this->previousRouter = Hilos::$sr;
        $this->previousCluster = Hilos::$cluster;
        $this->previousEnv = Hilos::$env;
        $this->previousMailer = Hilos::$mail;
        $this->previousAppClass = Hilos::appClass();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, Hilos::class);
        foreach ([
            EnvConstants::HILOS_PROTECTED_MODE_QUIESCE_TIMEOUT->name => '31',
            EnvConstants::HILOS_PROTECTED_MODE_SILENCE_TIMEOUT->name => '601',
            EnvConstants::HILOS_PROTECTED_MODE_ALERT_INTERVAL->name => '901',
            EnvConstants::HILOS_PROTECTED_MODE_ALERT_EMAILS->name => 'ops@example.test',
            EnvConstants::CLUSTER_NODE_NAME->name => 'Watchdog node',
            EnvConstants::MAIL_WORKER_COUNT->name => '1',
        ] as $name => $value) {
            $this->previousEnvironment[$name] = getenv($name);
            putenv($name . '=' . $value);
        }
        Hilos::$env = new EnvAccessor();
        Hilos::$cluster = null;
        Hilos::$rt = new WatchdogPublicationRtContext();
        Hilos::$rt->mountFeatureItem(ProtectedModeRuntime::RT_ITEM, ProtectedModeRuntime::create());
        RtTruthSourceRegistry::registerDaemon(ProtectedModeRuntime::RT_ITEM);
        $this->logDirectory = (string)tempnam(sys_get_temp_dir(), 'watchdog-publication');
        unlink($this->logDirectory);
        mkdir($this->logDirectory);
        file_put_contents($this->logDirectory . '/daemon.log', '');
        Logger::setLogFile($this->logDirectory . '/daemon.log');
    }

    protected function tearDown(): void
    {
        foreach ($this->loops as $loop) {
            $loop->close();
        }
        RtTruthSourceRegistry::unregisterDaemon(ProtectedModeRuntime::RT_ITEM);
        Hilos::$rt = $this->previousRuntime;
        Hilos::$sr = $this->previousRouter;
        Hilos::$cluster = $this->previousCluster;
        Hilos::$env = $this->previousEnv;
        Hilos::$mail = $this->previousMailer;
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousAppClass);
        foreach ($this->previousEnvironment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        Logger::resetLogFile();
        foreach (glob($this->logDirectory . '/*') as $file) {
            unlink($file);
        }
        rmdir($this->logDirectory);
        parent::tearDown();
    }

    public function testStandalonePublishesOneChangedSnapshotAndAnIdenticalPassQueuesNothing(): void
    {
        $manager = $this->manager();
        $router = $this->router();

        $this->tick($manager);

        $this->assertCount(1, $router->updates);
        $this->assertSame(ProtectedModeRuntime::ID, $router->updates[0]->stateId);
        $this->assertSame([
            ProtectedModeRuntime::watchdogQuiesceTimeoutSeconds => 31,
            ProtectedModeRuntime::watchdogSilenceTimeoutSeconds => 601,
            ProtectedModeRuntime::watchdogAlertIntervalSeconds => 901,
            ProtectedModeRuntime::watchdogAlertEmails => ['ops@example.test'],
        ], $router->updates[0]->row);
        $this->assertSame(ProtectedModeRuntime::PHASE_INACTIVE, Hilos::$rt->hilosProtectedModeRuntime->phase);
        $this->assertNull(Hilos::$rt->hilosProtectedModeRuntime->watchdogManualRestartIsNormal);
        $this->tick($manager);
        $this->assertCount(1, $router->updates);
    }

    /**
     * @param string $key The only value that differs from the watchdog's next snapshot
     * @param mixed $value A different, valid value already published on the runtime row
     */
    #[DataProvider('changedFields')]
    public function testEveryOneOfTheSevenValuesParticipatesInTheComparison(string $key, mixed $value): void
    {
        $manager = $this->manager();
        $router = $this->router();
        $expected = new ProtectedModeWatchdogSnapshot(null, [], 31, 601, 901, ['ops@example.test'], null);
        Hilos::$rt->hilosProtectedModeRuntime->actions->updateWatchdog(new ProtectedModeWatchdogSnapshot(...[
            ...$expected->toArray(),
            $key => $value,
        ]));
        $router->updates = [];

        $this->tick($manager);

        $this->assertCount(1, $router->updates);
        $this->assertSame([$key => $expected->toArray()[$key]], $router->updates[0]->row);
        $this->tick($manager);
        $this->assertCount(1, $router->updates);
    }

    /** @return iterable<string, array{string, mixed}> Independent changes to each publication field */
    public static function changedFields(): iterable
    {
        yield 'verdict' => [ProtectedModeRuntime::watchdogVerdict, 'silent'];
        yield 'pending nodes' => [ProtectedModeRuntime::watchdogPendingNodeIds, ['node-b']];
        yield 'quiesce timeout' => [ProtectedModeRuntime::watchdogQuiesceTimeoutSeconds, 32];
        yield 'silence timeout' => [ProtectedModeRuntime::watchdogSilenceTimeoutSeconds, 602];
        yield 'alert interval' => [ProtectedModeRuntime::watchdogAlertIntervalSeconds, 902];
        yield 'recipients' => [ProtectedModeRuntime::watchdogAlertEmails, []];
        yield 'restart policy' => [ProtectedModeRuntime::watchdogManualRestartIsNormal, false];
    }

    public function testPublicationUsesTheItemActionOwnershipCheck(): void
    {
        $manager = $this->manager();
        $router = $this->router();
        RtTruthSourceRegistry::unregisterDaemon(ProtectedModeRuntime::RT_ITEM);
        $before = Hilos::$rt->hilosProtectedModeRuntime->toArray();

        try {
            $this->tick($manager);
            $this->fail('Publication must go through the guarded item action');
        } catch (RtTruthSourceWriteNotAllowedException) {
            $this->assertSame($before, Hilos::$rt->hilosProtectedModeRuntime->toArray());
            $this->assertSame([], $router->updates);
        }
    }

    public function testFollowerDoesNotJudgeOrMailAndTheLeaderPublishesTheSameStandingFreeze(): void
    {
        $manager = $this->manager();
        $router = $this->router();
        $mailer = new WatchdogPublicationMailer();
        Hilos::$mail = $mailer;
        Hilos::$rt->hilosProtectedModeRuntime->actions->restoreFromDisk(ProtectedModeRuntime::fromRow([
            ...ProtectedModeRuntime::create()->toArray(),
            ProtectedModeRuntime::phase => ProtectedModeRuntime::PHASE_ACTIVE,
            ProtectedModeRuntime::operation => 'restore',
            ProtectedModeRuntime::initiatorAgentType => 'hilos_backup',
            ProtectedModeRuntime::startedAt => TimeHelper::nowMs(),
        ]));
        $router->updates = [];
        new ReflectionProperty(DaemonManager::class, 'protectedModeWatchdog')->getValue($manager)->markRestoredFromDisk();
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerLeadership(new PendingLeadership());

        new ReflectionMethod(DaemonManager::class, 'runGuardedIteration')->invoke($manager, microtime(true));

        $this->assertSame([], $router->updates);
        $this->assertSame([], $mailer->sent);
        $this->assertNull(Hilos::$rt->hilosProtectedModeRuntime->watchdogVerdict);
        $this->assertNull(Hilos::$rt->hilosProtectedModeRuntime->watchdogQuiesceTimeoutSeconds);
        $this->assertStringNotContainsString('Failure in the daemon loop', (string)file_get_contents($this->logDirectory . '/daemon.log'));
        Hilos::$cluster->registerLeadership(new StandaloneLeadership());

        $run = new ReflectionMethod(DaemonManager::class, 'runGuardedIteration');
        for ($turn = 0; $turn < 128 && $this->watchdog($manager)->hasReadyWork(); ++$turn) {
            $run->invoke($manager, microtime(true));
        }

        $this->assertCount(1, $router->updates);
        $this->assertCount(1, $mailer->sent);
        $this->assertSame('restored-from-disk', Hilos::$rt->hilosProtectedModeRuntime->watchdogVerdict);
        $this->assertSame(ProtectedModeRuntime::PHASE_ACTIVE, Hilos::$rt->hilosProtectedModeRuntime->phase);
    }

    #[DataProvider('nextWindowOutcomes')]
    public function testNativeOverdueWatchdogPublishesOnlyTheCurrentRosterAndHonorsReminders(bool $nextAlarm): void
    {
        $recipients = ['ops@example.test', 'backup-ops@example.test'];
        putenv(EnvConstants::HILOS_PROTECTED_MODE_ALERT_EMAILS->name . "=\r" . implode(" , ,\t", $recipients) . ' , ');
        $manager = $this->manager();
        $watchdog = $this->watchdog($manager);
        $loop = new ReflectionProperty(DaemonManager::class, 'eventLoop')->getValue($manager);
        $shares = new ReflectionProperty(DaemonManager::class, 'freezeDispatchBudget')->getValue($manager);
        $shares->peerDemand = static fn (): bool => true;
        $router = $this->router();
        $log = AgentLogStream::pathFor($this->logDirectory, ProtectedModeWatchdog::LOG_AGENT_ID, errorStream: true);
        $mailer = new WatchdogPublicationMailer();
        $linesAtHandoff = [];
        $mailer->onSend = static function () use ($log, &$linesAtHandoff): void {
            $linesAtHandoff[] = is_file($log) ? count(file($log)) : 0;
        };
        Hilos::$mail = $mailer;
        $ids = array_map(static fn (int $number): string => 'node-' . $number . str_repeat('n', 384), range(1, 100));
        $pending = FreezeBarrierRoster::fromNodes($ids);
        $revision = 1;
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerLeadership(new StandaloneLeadership());
        $switch = $this->createMockForIntersectionOfInterfaces([ProtectedModeSwitch::class, ProtectedModeQuiesceRoster::class]);
        $switch->expects(self::never())->method('pendingNodeIds');
        $switch->method('pendingRoster')->willReturnCallback(static function () use (&$pending): ?FreezeBarrierRoster { return $pending; });
        $switch->method('pendingNodesRevision')->willReturnCallback(static function () use (&$revision): int { return $revision; });
        Hilos::$cluster->registerProtectedMode($switch);
        $view = Hilos::$rt->hilosProtectedModeRuntime;
        $operation = str_repeat('restore from backup / ', intdiv(FreezeDispatchBudget::BYTES, 16));
        $freeze = new ProtectedModeQuiesceData($operation, 'index', null, 'node-a', null, 'f1:test:1');
        $view->actions->enterVerificationWindow($freeze, null);
        $manager->reconcileProtectedModeSource();
        $wall = microtime(true);
        $mono = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
        $totalBytes = 0;
        $drain = static function (float $offset, int $turns = 2048) use ($loop, $shares, $watchdog, $wall, $mono, &$totalBytes): void {
            $watchdog->noteChanged();
            for ($turn = 0; $turn < $turns && $watchdog->hasReadyWork(); ++$turn) {
                $loop->tick();
                $other = $shares->peer($loop);
                self::assertSame(4096, $other->takeExact(4096));
                $budget = $shares->watchdog($loop);
                $watchdog->dispatchReady($wall + $offset, $mono + $offset, $budget);
                self::assertLessThanOrEqual(FreezeDispatchBudget::STEPS, $budget->usedSteps() + $other->usedSteps());
                self::assertLessThanOrEqual(FreezeDispatchBudget::BYTES, $budget->usedBytes() + $other->usedBytes());
                $totalBytes += $budget->usedBytes();
            }
        };
        $drain(0);
        self::assertNull($view->watchdogVerdict);
        $router->updates = [];
        $drain(32, 1);
        self::assertTrue($watchdog->hasReadyWork());
        self::assertSame([], $mailer->sent);
        self::assertSame([], $router->updates);

        $settled = array_shift($ids);
        $pending = FreezeBarrierRoster::fromNodes($ids);
        ++$revision;
        $drain(33);
        self::assertFalse($watchdog->hasReadyWork());
        self::assertSame('quiesce-overdue', $view->watchdogVerdict);
        self::assertSame($ids, $view->watchdogPendingNodeIds);
        self::assertCount(1, $router->updates);
        self::assertCount(2, $mailer->sent);
        $problem = 'these nodes never confirmed the freeze: ' . implode(', ', $ids);
        self::assertSame($recipients, array_column($mailer->sent, 'to'));
        foreach ($mailer->sent as $message) {
            self::assertSame($problem, $message->params[ProtectedModeStuckMailTemplate::PARAM_PROBLEM]);
            self::assertSame($operation, $message->params[ProtectedModeStuckMailTemplate::PARAM_OPERATION]);
        }
        $alarmLine = "Freeze for '{$operation}' on phase 'verifying' is stuck: " . $problem
            . '. It will not be lifted automatically - the data here may be half-written, and that decision belongs to a person' . "\n";
        $actualAlarm = file_get_contents($log);
        self::assertMatchesRegularExpression(LogLineReader::TIMESTAMP_PREFIX_PATTERN, $actualAlarm);
        self::assertSame($alarmLine, preg_replace(LogLineReader::TIMESTAMP_PREFIX_PATTERN, '', $actualAlarm));
        self::assertStringNotContainsString($settled, $problem);
        self::assertGreaterThan(FreezeDispatchBudget::BYTES, $totalBytes);
        $drain(34);
        self::assertCount(2, $mailer->sent);

        $reminderSettled = array_shift($ids);
        $pending = FreezeBarrierRoster::fromNodes($ids);
        ++$revision;
        $drain(35);
        self::assertSame($ids, $view->watchdogPendingNodeIds);
        self::assertCount(2, $mailer->sent);
        $drain(935);
        self::assertCount(4, $mailer->sent);
        self::assertTrue($mailer->sent[2]->params[ProtectedModeStuckMailTemplate::PARAM_STILL]);
        self::assertStringNotContainsString($reminderSettled, $mailer->sent[2]->params[ProtectedModeStuckMailTemplate::PARAM_PROBLEM]);
        self::assertSame([...$recipients, ...$recipients], array_column($mailer->sent, 'to'));
        self::assertSame(1, substr_count(file_get_contents($log), 'is stuck:'));

        $pending = FreezeBarrierRoster::fromNodes([...$ids, $settled]);
        ++$revision;
        $drain(936, 1);
        self::assertTrue($watchdog->hasReadyWork());
        self::assertSame($ids, $view->watchdogPendingNodeIds);
        $view->actions->enterInactive();
        $pending = null;
        ++$revision;
        $drain(937, 1);
        self::assertTrue($watchdog->hasReadyWork());
        self::assertCount(4, $mailer->sent, 'The long all-clear is preparing');

        $nextOperation = 'second operation';
        $pending = $nextAlarm ? FreezeBarrierRoster::fromNodes(['new-round']) : null;
        ++$revision;
        $view->actions->enterVerificationWindow(new ProtectedModeQuiesceData($nextOperation, 'index', null, 'node-a', null, 'f1:test:2'), null);
        $drain(938);
        self::assertNull($view->watchdogVerdict);
        self::assertSame([], $view->watchdogPendingNodeIds);
        self::assertCount(6, $mailer->sent);
        $lifted = array_slice($mailer->sent, 4, count($recipients));
        $liftedAt = new DateTimeImmutable('@' . (int)($wall + 937))
            ->setTimezone(TimeHelper::serverTextTimeZone())->format('j M Y H:i:s P (e)');
        self::assertSame($recipients, array_column($lifted, 'to'));
        foreach ($lifted as $message) {
            self::assertSame($operation, $message->params[ProtectedModeClearedMailTemplate::PARAM_OPERATION]);
            self::assertSame($liftedAt, $message->params[ProtectedModeClearedMailTemplate::PARAM_LIFTED_AT]);
        }
        $heldFor = $lifted[0]->params[ProtectedModeClearedMailTemplate::PARAM_HELD_FOR];
        $actualLift = file($log)[1];
        self::assertMatchesRegularExpression(LogLineReader::TIMESTAMP_PREFIX_PATTERN, $actualLift);
        self::assertSame(
            "The freeze for '{$operation}' that was reported stuck has been lifted after {$heldFor}\n",
            preg_replace(LogLineReader::TIMESTAMP_PREFIX_PATTERN, '', $actualLift),
        );

        $drain(969);
        self::assertCount(6, $mailer->sent);
        $drain(970);
        self::assertSame($nextAlarm ? ['new-round'] : [], $view->watchdogPendingNodeIds);
        self::assertCount($nextAlarm ? 8 : 6, $mailer->sent);
        if ($nextAlarm) {
            self::assertSame($nextOperation, $mailer->sent[6]->params[ProtectedModeStuckMailTemplate::PARAM_OPERATION]);
            self::assertFalse($mailer->sent[6]->params[ProtectedModeStuckMailTemplate::PARAM_STILL]);
            self::assertSame(
                'these nodes never confirmed the freeze: new-round',
                $mailer->sent[6]->params[ProtectedModeStuckMailTemplate::PARAM_PROBLEM],
            );
            $drain(1870);
            self::assertCount(8, $mailer->sent);
            $drain(1871);
            self::assertCount(10, $mailer->sent);
        }

        $view->actions->enterInactive();
        $pending = null;
        ++$revision;
        $drain(1875);
        self::assertCount($nextAlarm ? 12 : 6, $mailer->sent);
        self::assertSame($nextAlarm ? 2 : 1, substr_count(file_get_contents($log), 'has been lifted'));
        self::assertSame($nextAlarm ? [1, 1, 1, 1, 2, 2, 3, 3, 3, 3, 4, 4] : [1, 1, 1, 1, 2, 2], $linesAtHandoff);
        if ($nextAlarm) {
            self::assertSame($nextOperation, $mailer->sent[10]->params[ProtectedModeClearedMailTemplate::PARAM_OPERATION]);
            self::assertSame('15 minutes', $mailer->sent[10]->params[ProtectedModeClearedMailTemplate::PARAM_STUCK_FOR]);
        }
    }

    /** @return iterable<string, array{bool}> Whether the next freeze raises an alarm of its own */
    public static function nextWindowOutcomes(): iterable
    {
        yield 'next window quiet' => [false];
        yield 'next window alarms' => [true];
    }

    #[TestWith([false], 'no recipients configured')]
    #[TestWith([true], 'raw delivery unavailable')]
    public function testNativeWatchdogRemindersWaitOnTheTimerWithoutRawDelivery(bool $configured): void
    {
        if (!$configured) {
            putenv(EnvConstants::HILOS_PROTECTED_MODE_ALERT_EMAILS->name . '=');
        }
        Hilos::$mail = $configured ? null : new WatchdogPublicationMailer();
        $manager = $this->manager();
        $watchdog = $this->watchdog($manager);
        $loop = new ReflectionProperty(DaemonManager::class, 'eventLoop')->getValue($manager);
        $shares = new ReflectionProperty(DaemonManager::class, 'freezeDispatchBudget')->getValue($manager);
        $timer = new ReflectionProperty($watchdog, 'timer')->getValue($watchdog);
        $this->router();

        $freeze = new ProtectedModeQuiesceData('restore', 'index', null, 'node-a', null, 'f1:test:1');
        Hilos::$rt->hilosProtectedModeRuntime->actions->enterVerificationWindow($freeze, null);
        $watchdog->markRestoredFromDisk();
        $wall = (float)time();
        $mono = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
        foreach ([0, 901] as $offset) {
            $watchdog->noteChanged();
            for ($turn = 0; $turn < 128 && $watchdog->hasReadyWork(); ++$turn) {
                $loop->tick();
                $watchdog->dispatchReady($wall + $offset, $mono + $offset, $shares->watchdog($loop));
            }
            self::assertFalse($watchdog->hasReadyWork());
            self::assertSame($mono + $offset + 901, $timer->getDeadline());
        }
        if (!$configured) {
            self::assertSame([], Hilos::$mail->sent);
        }
        $log = AgentLogStream::pathFor($this->logDirectory, ProtectedModeWatchdog::LOG_AGENT_ID, errorStream: true);
        $content = file_get_contents($log);
        self::assertSame(1, substr_count($content, 'is stuck:'));
        self::assertSame($configured ? 0 : 2, substr_count($content, 'there is nobody to write to'));
    }

    public function testNativeWatchdogWaitsForOrdinaryCapacityAlongsideLocalWrites(): void
    {
        $worker = new ReflectionClass(WatchdogDiagnosticServer::class)->newInstanceWithoutConstructor();
        $manager = $this->manager($worker);
        $loop = new ReflectionProperty(DaemonManager::class, 'eventLoop')->getValue($manager);
        $shares = new ReflectionProperty(DaemonManager::class, 'freezeDispatchBudget')->getValue($manager);
        $work = $worker->circleWork();
        $work->bind($loop);
        $watchdog = $this->watchdog($manager);
        $router = $this->router();
        $row = Hilos::$rt->hilosProtectedModeRuntime;
        $room = false;
        RtOrdinaryAdmission::bindSourceQueue(new RtOrdinaryQueue(RtRowArena::process(), maxOperations: 1));
        RtOrdinaryAdmission::consumeBy(static function () use (&$room): bool { return $room; });
        try {
            $row->actions->updateProgressEpoch('pending');
            $router->updates = [];
            $localResumed = 0;
            $work->startWindowWrite((static function () use (&$localResumed): Generator {
                yield 0;
                yield FreezeWindowWritePause::RtCapacity;
                ++$localResumed;
            })());
            for ($turn = 0; $turn < 64; ++$turn) {
                $loop->tick();
                $watchdog->dispatchReady(budget: $shares->watchdog($loop));
            }
            $publication = new ReflectionProperty($watchdog, 'diagnosticPublication')->getValue($watchdog);
            self::assertTrue($publication->isWaiting());
            $cursor = new ReflectionProperty($publication, 'cursor')->getValue($publication);
            $draft = $cursor->current();
            self::assertFalse($watchdog->hasReadyWork());
            self::assertFalse($work->hasWork());
            self::assertFalse($loop->hasReadyWork());
            self::assertSame(0, $localResumed);
            self::assertSame([], $router->updates);

            $watchdog->noteChanged();
            $loop->tick();
            $watchdog->dispatchReady(budget: $shares->watchdog($loop));
            self::assertSame($draft, $cursor->current());
            self::assertFalse($watchdog->hasReadyWork());
            $room = true;
            RtOrdinaryAdmission::handOnCommitted();
            for ($turn = 0; $turn < 12; ++$turn) {
                $loop->tick();
                $watchdog->dispatchReady(budget: $shares->watchdog($loop));
            }
            self::assertSame(1, $localResumed);
            self::assertFalse($watchdog->hasReadyWork());
            self::assertSame(['ops@example.test'], $row->watchdogAlertEmails);
            $published = array_filter($router->updates, static fn (RtSyncUpdatedSignalData $sync): bool =>
                array_key_exists(ProtectedModeRuntime::watchdogAlertEmails, $sync->row));
            self::assertCount(1, $published);
        } finally {
            RtOrdinaryAdmission::reset();
            $work->bind(null);
        }
    }

    public function testNoRuntimeStateProducesNoPublication(): void
    {
        $manager = $this->manager();
        $router = $this->router();
        Hilos::$rt = null;

        $this->tick($manager);

        $this->assertSame([], $router->updates);
    }

    public function testChangedWorkerSettingsCueAnIdlePublisherButDuplicateReportsDoNot(): void
    {
        $manager = $this->manager();
        $router = $this->router();
        $this->tick($manager);
        $this->tick($manager);
        $watchdog = $this->watchdog($manager);
        self::assertFalse($watchdog->hasReadyWork());
        $watchdog->onProtectedModeSettings(true);
        self::assertTrue($watchdog->hasReadyWork());
        $this->tick($manager);
        self::assertTrue(Hilos::$rt->hilosProtectedModeRuntime->watchdogManualRestartIsNormal);
        self::assertCount(2, $router->updates);
        $this->tick($manager);
        $watchdog->onProtectedModeSettings(true);
        self::assertFalse($watchdog->hasReadyWork());
        $watchdog->onProtectedModeSettings(false);
        $this->tick($manager);
        self::assertFalse(Hilos::$rt->hilosProtectedModeRuntime->watchdogManualRestartIsNormal);
        self::assertCount(3, $router->updates);
    }

    public function testSharedFanoutKeepsDiagnosticsAndWatchdogIndependentAcrossDependentDetach(): void
    {
        $manager = $this->manager();
        $server = new ReflectionClass(WatchdogDiagnosticServer::class)->newInstanceWithoutConstructor();
        $binding = new ReflectionProperty(DaemonManager::class, 'protectedModeSourceBinding')->getValue($manager);
        $server->registerProtectedModeSourceBinding($binding);
        $loop = new ReflectionProperty(DaemonManager::class, 'eventLoop')->getValue($manager);
        new ReflectionMethod(WorkerServer::class, 'attachProtectedModeEventLoop')->invoke($server, $loop);
        $this->tick($manager);
        $this->tick($manager);
        $checks = $server->checks;
        Hilos::$rt->hilosProtectedModeRuntime->actions->enterActive();
        self::assertTrue($this->watchdog($manager)->hasReadyWork());
        self::assertSame($checks, $server->checks, 'The row callback cannot publish reentrantly');
        $this->tick($manager);
        self::assertGreaterThan($checks, $server->checks);
        $this->tick($manager);
        self::assertFalse($loop->hasReadyWork());
        new ReflectionMethod(WorkerServer::class, 'detachProtectedModeEventLoop')->invoke($server);
        Hilos::$rt->hilosProtectedModeRuntime->actions->markProgress();
        self::assertTrue($this->watchdog($manager)->hasReadyWork(), 'Diagnostics departure must leave the watchdog source attached');
        $this->tick($manager);
        $this->tick($manager);
        new ReflectionMethod(WorkerServer::class, 'attachProtectedModeEventLoop')->invoke($server, $loop);
        $this->tick($manager);
        $binding->removeWatchdog($this->watchdog($manager));
        $this->watchdog($manager)->detachEventLoop();
        $checks = $server->checks;
        Hilos::$rt->hilosProtectedModeRuntime->actions->enterVerifying();
        $loop->tick();
        self::assertGreaterThan($checks, $server->checks, 'Watchdog departure must leave diagnostics attached');
        new ReflectionMethod(WorkerServer::class, 'detachProtectedModeEventLoop')->invoke($server);
    }

    public function testSourceReplacementRemountNullAndEscapedCallbackUseCurrentWeakBinding(): void
    {
        $manager = $this->manager();
        $this->router();
        $this->tick($manager);
        $this->tick($manager);
        $old = Hilos::$rt;
        $binding = new ReflectionProperty(DaemonManager::class, 'protectedModeSourceBinding')->getValue($manager);
        $stale = new ReflectionProperty(ProtectedModeSourceBinding::class, 'wake')->getValue($binding);
        Hilos::$rt = new WatchdogPublicationRtContext();
        $this->tick($manager);
        self::assertNull(Hilos::$rt->hilosProtectedModeRuntime);
        $stale();
        self::assertFalse($this->watchdog($manager)->hasReadyWork());
        $old->noteProtectedModeChanged();
        self::assertFalse($this->watchdog($manager)->hasReadyWork());
        Hilos::$rt->mountFeatureItem(ProtectedModeRuntime::RT_ITEM, ProtectedModeRuntime::create());
        $this->tick($manager);
        self::assertSame(31, Hilos::$rt->hilosProtectedModeRuntime->watchdogQuiesceTimeoutSeconds);
        Hilos::$rt->mountFeatureItem(ProtectedModeRuntime::RT_ITEM, ProtectedModeRuntime::create());
        self::assertNull(Hilos::$rt->hilosProtectedModeRuntime->watchdogQuiesceTimeoutSeconds);
        $this->tick($manager);
        self::assertSame(31, Hilos::$rt->hilosProtectedModeRuntime->watchdogQuiesceTimeoutSeconds);
        $weak = WeakReference::create($old);
        unset($old);
        self::assertNull($weak->get());
        $this->tick($manager);
        $departingWake = new ReflectionProperty(ProtectedModeSourceBinding::class, 'wake')->getValue($binding);
        $departing = WeakReference::create(Hilos::$rt);
        Hilos::$rt = null;
        self::assertNull($departing->get());
        $departingWake();
        self::assertFalse($this->watchdog($manager)->hasReadyWork(), 'An expired old source is not a binding to null');
        $this->tick($manager);
        $this->tick($manager);
        self::assertFalse($this->watchdog($manager)->hasReadyWork());
    }

    public function testCollectedClusterContextIsReconciledAsANewStandaloneBasis(): void
    {
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerLeadership(new PendingLeadership());
        $manager = $this->manager();
        $this->tick($manager);
        $this->tick($manager);
        self::assertFalse($this->watchdog($manager)->hasReadyWork());
        $departed = WeakReference::create(Hilos::$cluster);
        Hilos::$cluster = null;
        self::assertNull($departed->get());
        $manager->reconcileProtectedModeSource();
        self::assertTrue($this->watchdog($manager)->hasReadyWork(), 'An expired weak context is not the previously bound null basis');
        $this->tick($manager);
        $this->tick($manager);
        self::assertFalse($this->watchdog($manager)->hasReadyWork());
    }

    public function testPartialDiffAndFullSnapshotWakeTheSameWatchdogAfterMutation(): void
    {
        $manager = $this->manager();
        $this->router();
        $this->tick($manager);
        $this->tick($manager);
        RtSyncApplicator::applyCreated(new RtSyncCreatedSignalData(ProtectedModeRuntime::RT_ITEM, ProtectedModeRuntime::ID, [
            ProtectedModeRuntime::phase => ProtectedModeRuntime::PHASE_ACTIVE,
            ProtectedModeRuntime::startedAt => 'invalid',
        ]), false);
        self::assertTrue($this->watchdog($manager)->hasReadyWork());
        self::assertSame(ProtectedModeRuntime::PHASE_ACTIVE, Hilos::$rt->hilosProtectedModeRuntime->phase);
        $this->tick($manager);
        $this->tick($manager);
        self::assertFalse($this->watchdog($manager)->hasReadyWork());
        RtSnapshot::replace(ProtectedModeRuntime::RT_ITEM, [ProtectedModeRuntime::ID => [
            ProtectedModeRuntime::phase => ProtectedModeRuntime::PHASE_VERIFYING,
        ]]);
        self::assertTrue($this->watchdog($manager)->hasReadyWork());
        $this->tick($manager);
        $this->tick($manager);
        self::assertFalse($this->watchdog($manager)->hasReadyWork());
        RtSnapshot::replace(ProtectedModeRuntime::RT_ITEM, ['unrelated' => []]);
        self::assertFalse($this->watchdog($manager)->hasReadyWork());
    }

    public function testExactSourceRemovalPreservesReplacementAndTheBindingDoesNotRetainItsManager(): void
    {
        $manager = $this->manager();
        $this->tick($manager);
        $this->tick($manager);
        $binding = new ReflectionProperty(DaemonManager::class, 'protectedModeSourceBinding')->getValue($manager);
        $stale = new ReflectionProperty(ProtectedModeSourceBinding::class, 'wake')->getValue($binding);
        $calls = 0;
        Hilos::$rt->setProtectedModeWake(static function () use (&$calls): void { ++$calls; });
        $binding->removeWatchdog($this->watchdog($manager));
        Hilos::$rt->noteProtectedModeChanged();
        self::assertSame(1, $calls);
        $stale();
        self::assertFalse($this->watchdog($manager)->hasReadyWork());
        $weak = WeakReference::create($manager);
        unset($manager);
        gc_collect_cycles();
        self::assertNull($weak->get());
    }

    /**
     * @param DaemonManager $manager Master whose native watchdog is observed
     * @return ProtectedModeWatchdog Current instance, retaining its live fingerprint across bindings
     */
    private function watchdog(DaemonManager $manager): ProtectedModeWatchdog
    {
        return new ReflectionProperty(DaemonManager::class, 'protectedModeWatchdog')->getValue($manager);
    }

    /**
     * @param ?WorkerServer $worker Shared RT capacity wake owner if needed by the fixture
     * @return WatchdogPublicationManager Master bound to the real native lifetime
     */
    private function manager(?WorkerServer $worker = null): WatchdogPublicationManager
    {
        $manager = new WatchdogPublicationManager();
        if ($worker !== null) {
            $manager->registerServer($worker);
        }
        $loop = new EventLoop();
        $this->loops[] = $loop;
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($manager, $loop);
        new ReflectionMethod(DaemonManager::class, 'attachProtectedModeWatchdog')->invoke($manager);

        return $manager;
    }

    /** @return WatchdogPublicationRouter Router recording the real update sync seam */
    private function router(): WatchdogPublicationRouter
    {
        Hilos::$sr = new WatchdogPublicationRouter();

        return Hilos::$sr;
    }

    /** @param DaemonManager $manager Master whose bounded publication pass is driven */
    private function tick(DaemonManager $manager): void
    {
        $manager->reconcileProtectedModeSource();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->getValue($manager)->tick();
        new ReflectionProperty(DaemonManager::class, 'protectedModeWatchdog')->getValue($manager)->dispatchReady();
    }
}

/** Mounted node-local row without a project registry. */
final class WatchdogPublicationRtContext extends RtContext
{
    /** No project collections are needed by this master bridge. */
    public function configure(): void
    {
    }
}

/** Master with no sockets or agent processes. */
final class WatchdogPublicationManager extends DaemonManager
{
    /** Drives the fixture native base inside the ordinary master guard. */
    protected function processEventLoop(): void
    {
        parent::processEventLoop();
    }

    /** @return SignalRouter Empty project routing */
    protected function createSignalRouter(): SignalRouter
    {
        return new SignalRouter();
    }

    /** @return AgentManagerDaemon Agent manager whose factory must remain unused */
    protected function createAgentManagerDaemon(): AgentManagerDaemon
    {
        return new WatchdogPublicationAgentManager();
    }
}

/** Records each actual update frame, even when a full iteration drains the queue. */
final class WatchdogPublicationRouter extends SignalRouter
{
    /** @var list<RtSyncUpdatedSignalData> Update sync calls for the protected-mode singleton */
    public array $updates = [];

    /**
     * @param string $signalName Queued sync name
     * @param RtSyncSignalDataInterface $signalData Queued sync payload
     */
    public function queueRtSyncSignal(string $signalName, RtSyncSignalDataInterface $signalData): void
    {
        if ($signalData instanceof RtSyncUpdatedSignalData && $signalData->collectionKey === ProtectedModeRuntime::RT_ITEM) {
            $this->updates[] = $signalData;
        }
        parent::queueRtSyncSignal($signalName, $signalData);
    }
}

/** Agent manager that refuses an accidental attempt to start an agent. */
final class WatchdogPublicationAgentManager extends AgentManagerDaemon
{
    /**
     * @param string $agentType Unused agent type
     * @param ?string $agentIndex Unused agent index
     * @return AgentDaemonInterface Never returned
     */
    protected function createAgentDaemon(string $agentType, ?string $agentIndex): AgentDaemonInterface
    {
        throw new AgentDaemonCreationFailedException('No agent starts in the watchdog publication test');
    }
}

/** Captures raw-send requests without a delivery process. */
final class WatchdogPublicationMailer extends HilosMailer
{
    /** @var list<EmailMessage|MailSendSignalData> Mail requests */
    public array $sent = [];

    public ?Closure $onSend = null;

    /** @param EmailMessage|MailSendSignalData $message Requested raw mail */
    public function send(EmailMessage|MailSendSignalData $message): void
    {
        $this->onSend?->__invoke();
        $this->sent[] = $message;
    }
}

/** Records the independent diagnostic duty without a worker process or unrelated roster. */
final class WatchdogDiagnosticServer extends WorkerServer
{
    public int $checks = 0;

    /** No socket or worker starts in this isolated source fixture. */
    public function onStart(): void
    {
    }

    /** Counts only actual guarded diagnostic portions. */
    protected function publishProtectedModeAgentDiagnostics(): void
    {
        ++$this->checks;
    }
}
