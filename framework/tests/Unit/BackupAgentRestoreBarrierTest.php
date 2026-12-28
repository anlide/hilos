<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Closure;
use Hilos\Backup\Agent\BackupAgent;
use Hilos\Backup\Agent\BackupRunKind;
use Hilos\Backup\Agent\DTO\BackupRestoreProgressSignalData;
use Hilos\Backup\Agent\DTO\BackupRestoreSignalData;
use Hilos\Backup\Agent\DTO\BackupVisitCheckSignalData;
use Hilos\Backup\BackupConstants;
use Hilos\Backup\BackupJournalArchiveFileStatus;
use Hilos\Backup\BackupJournalArchiveMeta;
use Hilos\Backup\BackupJournalArchiveMetaBatch;
use Hilos\Backup\BackupJournalArchiveMonthOmission;
use Hilos\Backup\BackupJournalArchiveOmission;
use Hilos\Backup\BackupMetadata;
use Hilos\Backup\BackupNotificationType;
use Hilos\Backup\BackupProgressMarker;
use Hilos\Backup\BackupScope;
use Hilos\Backup\BackupStatus;
use Hilos\Backup\RestoreEnvDecision;
use Hilos\Backup\RestorePhase;
use Hilos\Backup\RestoreReleaseGate;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\Topic\FreezeGeneration;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\ExitCode;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Analytics\AnalyticsVisitsAgent;
use Hilos\Core\Analytics\DTO\AnalyticsVisitsRestoreCheckedSignalData;
use Hilos\Core\Analytics\VisitRestore;
use Hilos\Core\Analytics\VisitRestoreResult;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Feature\Definition\BackupFeature;
use Hilos\Core\Process;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalNameInterface;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Core\Router\SignalTypeInterface;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Sync\DTO\DbReHydrateSignalData;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use Hilos\Database\Context\DbContext;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\DTO\DbReHydrateOutcome;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\EnvCatalogConstants;
use Hilos\Environment\Exception\EnvException;
use Hilos\Fs\FsPath;
use Hilos\Hilos;
use Hilos\Notification\DeferredNotificationQueue;
use Hilos\ProtectedMode\DTO\ProtectedModeDisableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeEnableSignalData;
use Hilos\ProtectedMode\ProtectedModeAgentRequest;
use Hilos\ProtectedMode\ProtectedModeCommandConstants;
use Hilos\ProtectedMode\ProtectedModeRequestOutcome;
use Hilos\Runtime\Exception\Actions\RtActionsCollectionNameNullException;
use Hilos\Runtime\Exception\TruthSource\RtTruthSourceWriteNotAllowedException;
use Hilos\Runtime\Ordinary\RtOrdinaryAdmission;
use Hilos\Runtime\Ordinary\RtOrdinaryQueue;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Runtime\RtStaleness;
use Hilos\Runtime\State\Item\BackupHistory as StateBackupHistory;
use Hilos\Runtime\State\Item\BackupRuntime as StateBackupRuntime;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\State\Item\RestoreRuntime as StateRestoreRuntime;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Runtime\View\Item\RestoreRuntime;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusal;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Users\AdminAudience;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

/**
 * Where a restore ends now that it no longer ends with its SQL (HIL-436, HIL-694).
 *
 * The child exiting used to be the whole story: the supervisor wrote the outcome and moved the
 * node on to the verification window. But every process on the node still held caches of the
 * database that had just been replaced underneath it, so the verifiers let in through that window
 * could be reading a database that no longer existed and confirming it. The run therefore stops
 * halfway - announced, re-hydrating, unfinished - and the second half runs only once the barrier
 * has answered.
 *
 * The two properties worth breaking a build over are here: the window is asked for **only** on a
 * closed barrier, and re-reading is asked for on **both** branches of the child, because a failed
 * import may have left the database half-rewritten and re-reading an untouched one is harmless.
 *
 * The spawn-and-poll half stays at e2e, where a live child belongs. What a test reaches directly
 * is the moment the poller finds that child gone, because everything under test here happens
 * after it and has no other door.
 *
 * The wait itself has no clock of its own any more (HIL-694). It used to, on top of the daemon's,
 * and the two together are what let a verdict belonging to a finished restore close the wait of
 * the one after it. So what is pinned about the wait now is that only an answer or a shutdown
 * ends it - a tick never does.
 */
final class BackupAgentRestoreBarrierTest extends TestCase
{
    /** @var string Backup id restored in these cases */
    private const string BACKUP_ID = '2026-08-13_10-30-00';

    private ?EnvAccessor $previousEnv = null;

    private ?ClusterContext $previousCluster = null;

    private ?DbContext $previousDb = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousEnv = Hilos::$env;
        $this->previousCluster = Hilos::$cluster;
        $this->previousDb = Hilos::$db;
        Hilos::$env = new EnvAccessor();
        Hilos::$cluster = new ClusterContext();
        Hilos::$sr = new SignalRouter();
        Hilos::$rt = new BackupAgentRestoreBarrierTestRtContext();
        Hilos::$rt->mountFeatureItem(StateRestoreRuntime::RT_ITEM, StateRestoreRuntime::create());
        // The agent clears both of its rows when it stops, so both are mounted here as the
        // backup feature mounts them.
        Hilos::$rt->mountFeatureItem(StateBackupRuntime::RT_ITEM, StateBackupRuntime::create());
        RtTruthSourceRegistry::registerDaemon(StateRestoreRuntime::RT_ITEM);
        RtTruthSourceRegistry::registerDaemon(StateBackupRuntime::RT_ITEM);
    }

    protected function tearDown(): void
    {
        RtOrdinaryAdmission::reset();
        RtStaleness::reset();
        RtTruthSourceRegistry::unregisterDaemon(StateBackupRuntime::RT_ITEM);
        RtTruthSourceRegistry::unregisterDaemon(StateRestoreRuntime::RT_ITEM);
        Hilos::$rt = null;
        Hilos::$sr = null;
        Hilos::$env = $this->previousEnv;
        Hilos::$cluster = $this->previousCluster;
        Hilos::$db = $this->previousDb;

        parent::tearDown();
    }

    public function testTheBackupDriverCompletesWithoutEngagingRestoreAndAnswersRelaysOnce(): void
    {
        $agent = new BackupAgent();
        $before = $this->restoreInternals($agent);
        $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE);
        $agent->onSignalCommand(new CommandRequestDTO('enter', CliCommands::BACKUP_TEST_FREEZE_ENTER, [
            ProtectedModeCommandConstants::FIELD_OPERATION => 'test-freeze',
        ]), '', '');
        $this->assertSame([SignalTypeConstants::PROTECTED_MODE_ENABLE], $this->queuedSignalTypes());

        $agent->onProtectedModeReady();
        $this->assertSame(StateProtectedModeRuntime::PHASE_ACTIVE, $this->driveReply()->payload[ProtectedModeCommandConstants::FIELD_PHASE]);
        $agent->onProtectedModeReady();
        $agent->onProtectedModeRefused('late refusal');
        $this->assertSame([], $this->queuedSignalTypes());

        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE);
        $agent->onSignalCommand(new CommandRequestDTO('leave', CliCommands::BACKUP_TEST_FREEZE_LEAVE, []), '', '');
        $this->assertSame([SignalTypeConstants::PROTECTED_MODE_VERIFY], $this->queuedSignalTypes());
        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING);
        $agent->onTick();
        $this->assertSame(
            StateProtectedModeRuntime::PHASE_VERIFYING,
            $this->driveReply()->payload[ProtectedModeCommandConstants::FIELD_PHASE],
        );

        $agent->onSignalCommand(new CommandRequestDTO('open', CliCommands::BACKUP_TEST_FREEZE_OPEN, []), '', '');
        $signal = Hilos::$sr->getNextQueuedSignal();
        $this->assertSame(SignalTypeConstants::PROTECTED_MODE_DISABLE, $signal?->signalType->getType());
        $request = $agent->takeProtectedModeRequest($signal->data);
        $this->assertNotNull($request);
        $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE);
        $agent->onTick();
        $this->assertSame([], $this->queuedSignalTypes());
        $agent->deliverProtectedModeOutcome($request, new ProtectedModeRequestOutcome(DeliveryOutcome::Done));
        $this->assertSame(
            StateProtectedModeRuntime::PHASE_INACTIVE,
            $this->driveReply()->payload[ProtectedModeCommandConstants::FIELD_PHASE],
        );

        $agent->onSignalCommand(new CommandRequestDTO('refused', CliCommands::BACKUP_TEST_FREEZE_ENTER, [
            ProtectedModeCommandConstants::FIELD_OPERATION => 'test-freeze',
        ]), '', '');
        $this->assertSame([SignalTypeConstants::PROTECTED_MODE_ENABLE], $this->queuedSignalTypes());
        $agent->onProtectedModeRefused('barrier refused');
        $this->assertSame('barrier refused', $this->driveReply(CommandConstants::STATUS_ERROR)->payload[CommandConstants::FIELD_MESSAGE]);
        $agent->onProtectedModeRefused('duplicate refusal');
        $agent->onProtectedModeReady();
        $agent->onTick();

        $this->assertSame([], $this->queuedSignalTypes());
        $this->assertSame($before, $this->restoreInternals($agent));
        $this->assertFalse($this->restoreRow()->running);
    }

    public function testTheBackupDriverReportsItsReleaseRefusalAfterAnotherOpen(): void
    {
        $agent = new BackupAgent();
        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING);
        $agent->onSignalCommand(new CommandRequestDTO('open', CliCommands::BACKUP_TEST_FREEZE_OPEN, []), '', '');
        $signal = Hilos::$sr->getNextQueuedSignal();
        $this->assertSame(SignalTypeConstants::PROTECTED_MODE_DISABLE, $signal?->signalType->getType());
        $request = $agent->takeProtectedModeRequest($signal->data);
        $this->assertNotNull($request);

        $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE);
        $agent->onTick();
        $this->assertSame([], $this->queuedSignalTypes());
        $agent->deliverProtectedModeOutcome($request, new ProtectedModeRequestOutcome(DeliveryOutcome::Refused,
            new DeliveryRefusal(DeliveryRefusalReason::FreezeMismatch)));

        $reply = $this->driveReply(CommandConstants::STATUS_ERROR);
        $this->assertSame('open', $reply->correlationId);
        $this->assertSame('The freeze owner, attempt or generation no longer matches the requested release',
            $reply->payload[CommandConstants::FIELD_MESSAGE]);
    }

    public function testBusyBackupAndRestoreRefuseTheDriver(): void
    {
        $agent = new BackupAgent();
        $setChild = Closure::bind(
            static function (BackupAgent $agent, Process $child): void {
                $agent->childProcess = $child;
                $agent->runKind = BackupRunKind::CREATE;
            },
            null,
            BackupAgent::class,
        );
        $setChild($agent, $this->createMock(Process::class));
        $restore = $this->admittedRestore();
        $this->queuedSignalTypes();
        foreach ([$agent, $restore] as $busyAgent) {
            $before = $this->restoreInternals($busyAgent);
            $busyAgent->onSignalCommand(new CommandRequestDTO('busy', CliCommands::BACKUP_TEST_FREEZE_ENTER, [
                ProtectedModeCommandConstants::FIELD_OPERATION => 'test-freeze',
            ]), '', '');
            $this->assertSame(
                'Backup subsystem busy',
                $this->driveReply(CommandConstants::STATUS_ERROR)->payload[CommandConstants::FIELD_MESSAGE],
            );
            $this->assertSame($before, $this->restoreInternals($busyAgent));
        }
    }

    public function testASucceededChildAnnouncesTheSwapInsteadOfFinishingTheRun(): void
    {
        $agent = $this->admittedRestore();

        $this->endRestoreChild($agent, ExitCode::SUCCESS);

        $this->assertContains(SignalTypeConstants::DB_REHYDRATE, $this->queuedSignalTypes());
        $this->assertSame(RestorePhase::REHYDRATING->value, $this->restoreRow()->phase);
        $this->assertTrue($this->restoreRow()->running, 'The run is not over until the barrier answers');
    }

    public function testAFailedChildAnnouncesTheSwapToo(): void
    {
        // The branch the old code never reached: a cut-short import may have left the database
        // half-rewritten, and the workers are holding caches of what it used to be.
        $agent = $this->admittedRestore();

        $this->endRestoreChild($agent, ExitCode::ERROR);

        $this->assertContains(SignalTypeConstants::DB_REHYDRATE, $this->queuedSignalTypes());
        $this->assertSame(RestorePhase::REHYDRATING->value, $this->restoreRow()->phase);
    }

    public function testALocalReadFailureIsReportedByTheRoundAfterEitherChildOutcome(): void
    {
        $db = $this->createStub(HilosDbContext::class);
        $db->method('reHydrateDbBackedCollections')->willThrowException(new DatabaseException('fixture database is unavailable'));
        Hilos::$db = $db;

        foreach ([ExitCode::SUCCESS, ExitCode::ERROR] as $childExitCode) {
            $agent = $this->admittedRestore();
            $this->endRestoreChild($agent, $childExitCode);

            $id = $this->takeRehydrateId();
            $this->assertSame(RestorePhase::REHYDRATING->value, $this->restoreRow()->phase);

            $problem = 'worker #2: fixture database is unavailable';
            $agent->onDbReHydrateComplete(new DbReHydrateOutcome(false, [$problem], $id));
            $this->assertNotContains(SignalTypeConstants::PROTECTED_MODE_VERIFY, $this->queuedSignalTypes());
            $this->assertStringContainsString($problem, (string)$this->restoreRow()->failureReason);
        }
    }

    public function testAnAnnouncementFailureClearsTheWaitAndKeepsTheNodeShut(): void
    {
        Hilos::$sr = $router = new class extends SignalRouter {
            public ?string $failedId = null;

            public function queueSignal(
                SignalSourceInterface $signalSource,
                SignalTypeInterface $signalType,
                SignalNameInterface $signalName,
                SignalDataInterface $signalData,
            ): void {
                if ($signalData instanceof DbReHydrateSignalData) {
                    $this->failedId = $signalData->rehydrateId;
                    throw new InvalidArgumentException('Cannot queue announcement');
                }
                parent::queueSignal($signalSource, $signalType, $signalName, $signalData);
            }
        };
        $agent = $this->admittedRestore();
        $this->endRestoreChild($agent, ExitCode::SUCCESS);

        self::assertNotNull($router->failedId);
        self::assertFalse($this->restoreRow()->running);
        self::assertSame(BackupStatus::ERROR->value, $this->restoreRow()->outcome);
        self::assertSame(['backup agent: announcement failed: Cannot queue announcement'], $this->restoreRow()->rehydrateProblems);
        self::assertFalse(Closure::bind(fn () => $this->awaitingRehydrate(), $agent, BackupAgent::class)());
        self::assertNotContains(SignalTypeConstants::PROTECTED_MODE_VERIFY, $this->queuedSignalTypes());
    }

    public function testTheVerificationWindowIsNotAskedForBeforeTheBarrierAnswers(): void
    {
        $agent = $this->admittedRestore();

        $this->endRestoreChild($agent, ExitCode::SUCCESS);

        $this->assertNotContains(
            SignalTypeConstants::PROTECTED_MODE_VERIFY,
            $this->queuedSignalTypes(),
            'A verifier let in here would be reading whatever the workers still had cached',
        );
    }

    public function testAFailedChildRecordsThatTheDatabaseMayBeHalfWritten(): void
    {
        $agent = $this->admittedRestore();

        $this->endRestoreChild($agent, ExitCode::ERROR);

        $this->assertTrue($this->restoreRow()->databaseTouched);
    }

    public function testAChildThatStoppedBeforeTheFirstDestructiveStepRecordsAnIntactDatabase(): void
    {
        // The one exit code that changes which sentence the monitor prints to whoever has to act.
        $agent = $this->admittedRestore();

        $this->endRestoreChild($agent, BackupConstants::RESTORE_EXIT_DATABASE_INTACT);

        $this->assertFalse($this->restoreRow()->databaseTouched);
    }

    /** @return iterable<string, array{bool}> Whether the next observation confirms an ordinary exit */
    public static function childStatesAtTheDeadline(): iterable
    {
        yield 'exits during the progress read' => [true];
        yield 'still running when stopped' => [false];
    }

    /**
     * @param bool $exited Whether the child stopped on its own before the timeout decision
     */
    #[DataProvider('childStatesAtTheDeadline')]
    public function testThePollerChecksForExitAndFinalOutputAtTheDeadline(bool $exited): void
    {
        $agent = $this->admittedRestore();
        $omissions = [new BackupJournalArchiveMonthOmission('2026-02', BackupJournalArchiveOmission::Missing)];
        $statement = BackupProgressMarker::restoreOmissionsStatement($omissions);
        $child = $this->createMock(Process::class);
        $child->method('observe')->willReturnOnConsecutiveCalls(
            [Process::STATUS_RUNNING => true],
            [Process::STATUS_RUNNING => !$exited],
        );
        $child->method('getStdOut')->willReturnOnConsecutiveCalls(
            $exited ? substr($statement, 0, -1) : $statement,
            substr($statement, -1),
        );
        // A stopped child can still return zero through its own termination handler.
        $child->method('getExitCode')->willReturn(ExitCode::SUCCESS);
        $child->expects($exited ? $this->never() : $this->once())->method('halt');

        $reported = Closure::bind(
            static function (BackupAgent $agent, Process $child): array {
                $agent->childProcess = $child;
                $agent->currentBackupId = $agent->pendingRestoreId;
                $agent->currentScope = BackupScope::FULL;
                $agent->runKind = BackupRunKind::RESTORE;
                $agent->startedAt = microtime(true) - 5.0;
                $agent->timeoutSeconds = 1.0;
                $agent->pollRunningBackup();

                return $agent->pendingRestoreJournalArchiveOmissions;
            },
            null,
            BackupAgent::class,
        )($agent, $child);

        self::assertEquals($omissions, $reported);
        $id = $this->takeRehydrateId();
        self::assertTrue($this->restoreRow()->databaseTouched);
        self::assertSame(RestorePhase::REHYDRATING->value, $this->restoreRow()->phase);

        $agent->onDbReHydrateComplete(new DbReHydrateOutcome(true, [], $id));

        self::assertSame(($exited ? BackupStatus::SUCCESS : BackupStatus::ERROR)->value, $this->restoreRow()->outcome);
        self::assertSame($exited ? null : 'timed out after 1s', $this->restoreRow()->failureReason);
    }

    public function testAClosedBarrierOpensTheWindowAndFinishesTheRun(): void
    {
        $agent = $this->admittedRestore();
        $this->endRestoreChild($agent, ExitCode::SUCCESS);
        $id = $this->takeRehydrateId();

        $agent->onDbReHydrateComplete(new DbReHydrateOutcome(true, [], $id));

        $this->assertContains(SignalTypeConstants::PROTECTED_MODE_VERIFY, $this->queuedSignalTypes());
        $this->assertSame(BackupStatus::SUCCESS->value, $this->restoreRow()->outcome);
        $this->assertTrue($this->restoreRow()->rehydrateComplete);
        $this->assertFalse($this->restoreRow()->running);
    }

    /** @return iterable<string, array{bool}> Outcomes still in transit when the replacement starts */
    public static function lateVerdicts(): iterable
    {
        yield 'earlier round completed' => [true];
        yield 'earlier round superseded' => [false];
    }

    /** @param bool $complete Whether the previous instance's round closed successfully */
    #[DataProvider('lateVerdicts')]
    public function testTheReplacementRestoringTheSameArchiveIgnoresThePreviousVerdict(bool $complete): void
    {
        [$previous, $first, , $previousId] = $this->restoreAwaitingVerdict(ExitCode::SUCCESS);
        $late = new DbReHydrateOutcome($complete, $complete ? [] : ['round 1 superseded'], $previousId);
        $previous->onStop();
        $this->queuedSignalTypes();
        $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE);

        [$replacement, $round, , $id] = $this->restoreAwaitingVerdict(ExitCode::SUCCESS);
        self::assertNotSame($first->freezeAttemptId, $round->freezeAttemptId);
        self::assertNotSame($previousId, $id);
        self::assertNotSame($round->freezeAttemptId, $id);

        foreach ([$late, new DbReHydrateOutcome($complete, $late->problems)] as $unrelated) {
            $replacement->onDbReHydrateComplete($unrelated);
            self::assertTrue($this->restoreRow()->running);
            self::assertSame(RestorePhase::REHYDRATING->value, $this->restoreRow()->phase);
            self::assertSame([], $this->queuedSignalTypes());
            $this->assertVisitAnswer($replacement, $round, VisitRestoreResult::Unknown);
        }

        $replacement->onDbReHydrateComplete(new DbReHydrateOutcome(true, [], $id));
        self::assertContains(SignalTypeConstants::PROTECTED_MODE_VERIFY, $this->queuedSignalTypes());
        self::assertSame(BackupStatus::SUCCESS->value, $this->restoreRow()->outcome);
        $this->assertVisitAnswer($replacement, $round, VisitRestoreResult::Restored);
        $this->assertVisitAnswer($replacement, $first, VisitRestoreResult::Unknown);
    }

    /** @return iterable<string, array{?int, bool, bool, VisitRestoreResult}> Child, barrier and generation at completion */
    public static function visitOutcomes(): iterable
    {
        yield 'installed' => [ExitCode::SUCCESS, true, true, VisitRestoreResult::Restored];
        yield 'intact' => [BackupConstants::RESTORE_EXIT_DATABASE_INTACT, true, true, VisitRestoreResult::Untouched];
        yield 'failed with an open window' => [ExitCode::ERROR, true, true, VisitRestoreResult::Unknown];
        yield 'stopped' => [null, true, true, VisitRestoreResult::Unknown];
        yield 'incomplete' => [ExitCode::SUCCESS, false, true, VisitRestoreResult::Unknown];
        yield 'another generation' => [ExitCode::SUCCESS, true, false, VisitRestoreResult::Unknown];
    }

    /**
     * @param ?int $exit Child exit fact
     * @param bool $complete Whether the reread completed
     * @param bool $sameGeneration Whether the same freeze still holds
     * @param VisitRestoreResult $expected Result available to the dispatched worker
     */
    #[DataProvider('visitOutcomes')]
    public function testTheVisitResultBelongsToTheInitiatingRun(?int $exit, bool $complete, bool $sameGeneration, VisitRestoreResult $expected): void
    {
        [$agent, $round, $enable, $id] = $this->restoreAwaitingVerdict($exit);
        if (!$sameGeneration) {
            $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, $enable, new FreezeGeneration()->nextId());
        }
        $agent->onDbReHydrateComplete(new DbReHydrateOutcome($complete, $complete ? [] : ['worker #2: timeout'], $id));
        self::assertSame($complete, in_array(SignalTypeConstants::PROTECTED_MODE_VERIFY, $this->queuedSignalTypes(), true));
        $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE);
        $this->assertVisitAnswer($agent, $round, $expected);
        $this->assertVisitAnswer($agent, new VisitRestore($round->freezeAttemptId, 'other'), VisitRestoreResult::Unknown);
        $this->assertVisitAnswer($agent, new VisitRestore(str_repeat('b', 32), $round->freezeId), VisitRestoreResult::Unknown);
        $this->assertVisitAnswer(new BackupAgent(), $round, VisitRestoreResult::Unknown);
        $this->assertVisitAnswer($agent, $round, $expected);

        [$again] = $this->requestRestore($agent);
        self::assertNotSame($round->freezeAttemptId, $again->freezeAttemptId);
        $this->assertVisitAnswer($agent, $round, VisitRestoreResult::Unknown);
    }

    /**
     * @param ?int $exit Child exit fact
     * @return array{BackupAgent, VisitRestore, ProtectedModeEnableSignalData, string} Instance, freeze, request and announcement id
     */
    private function restoreAwaitingVerdict(?int $exit): array
    {
        Hilos::$env = $environment = new BackupAgentRestoreBarrierTestEnv(clusterEnabled: true);
        $agent = new BackupAgent();
        [$enable, $request] = $this->requestRestore($agent);
        $round = new VisitRestore($enable->freezeAttemptId, new FreezeGeneration()->nextId());
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, $enable, $round->freezeId);
        $this->assertVisitAnswer($agent, $round, VisitRestoreResult::Unknown);

        // Interrupt the real continuation at its first CLI read, then supply the child exit without spawning one.
        $environment->beforeLaunch = new RuntimeException('Child exit supplied by the fixture');
        try {
            $agent->deliverProtectedModeOutcome($request, new ProtectedModeRequestOutcome(DeliveryOutcome::Done, freezeId: $round->freezeId));
            self::fail('The matched freeze must reach the launch');
        } catch (RuntimeException $interrupted) {
            self::assertSame($environment->beforeLaunch, $interrupted);
        }
        $environment->beforeLaunch = null;
        $this->endRestoreChild($agent, $exit);
        $id = $this->takeRehydrateId();
        $this->assertVisitAnswer($agent, $round, VisitRestoreResult::Unknown);

        return [$agent, $round, $enable, $id];
    }

    /**
     * @param BackupAgent $agent Initiator receiving the check
     * @param VisitRestore $round Coordinates the worker retained across the lift
     * @param VisitRestoreResult $expected Current decision
     */
    private function assertVisitAnswer(BackupAgent $agent, VisitRestore $round, VisitRestoreResult $expected): void
    {
        $claim = str_repeat('ac', 16);
        $check = new BackupVisitCheckSignalData($claim, $round);
        new AnalyticsVisitsAgent()->sendToAgent(HilosSignalConstants::BACKUP_AGENT_VISIT_CHECK, $check);
        $ask = SignalDTO::fromArray(Hilos::$sr->getNextQueuedSignal()->toArray());
        self::assertSame('backup_agent_visit_check', $ask->signalName->getName());
        self::assertInstanceOf(AgentSignalData::class, $ask->data);
        self::assertEquals($check, $ask->data->data);
        $fields = ['claimId' => $claim, 'freezeAttemptId' => $round->freezeAttemptId, 'freezeId' => $round->freezeId];
        self::assertSame($fields, $ask->data->data->toArray());
        $agent->onSignalAgent($ask->data, SignalSource::describe($ask->signalSource), $ask->signalName->getName());
        $answer = SignalDTO::fromArray(Hilos::$sr->getNextQueuedSignal()->toArray());
        self::assertSame('analytics_visits_restore_checked', $answer->signalName->getName());
        self::assertInstanceOf(AgentSignalData::class, $answer->data);
        self::assertEquals(new AnalyticsVisitsRestoreCheckedSignalData($claim, $round, $expected), $answer->data->data);
        self::assertSame($fields + ['result' => $expected->value], $answer->data->data->toArray());
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    /** @return iterable<string, array{?BackupScope, bool}> Index row at admission and whether the child reports its copy */
    public static function omissionSources(): iterable
    {
        yield 'matching row removed after admission' => [BackupScope::FULL, false];
        yield 'copy has not reached the index' => [null, true];
        yield 'index contains a schema copy with the same id' => [BackupScope::SCHEMA_ONLY, true];
    }

    /**
     * @param ?BackupScope $indexedScope Scope of the indexed copy, or null before it has been indexed
     * @param bool $childReportsCopy Whether the completed child reports the omissions of its verified copy
     */
    #[DataProvider('omissionSources')]
    public function testTheSuccessNoticeNamesTheOmittedMonthsOfTheRestoredCopy(?BackupScope $indexedScope, bool $childReportsCopy): void
    {
        $root = sys_get_temp_dir() . '/hilos-restore-barrier-' . uniqid();
        FsPath::ensureDirectory($root);
        RtTruthSourceRegistry::registerDaemon(StateBackupHistory::RT_COLLECTION);

        try {
            Hilos::$env = new BackupAgentRestoreBarrierTestEnv($root);
            BackupAgentRestoreBarrierTestHilos::initBrowser();
            new BackupFeature()->mount(Hilos::$rt);
            $journalArchive = new BackupJournalArchiveMeta([
                new BackupJournalArchiveMetaBatch(
                    '2026-02',
                    ChangeLogBatchState::Archived,
                    1,
                    null,
                    BackupJournalArchiveFileStatus::NotTaken,
                    BackupJournalArchiveOmission::Missing,
                ),
            ]);
            if ($indexedScope !== null) {
                Hilos::$rt->hilosBackupHistories->actions->syncToScan([new BackupMetadata(
                    id: self::BACKUP_ID,
                    createdAt: '2026-08-13T10:30:00+00:00',
                    env: 'test',
                    scope: $indexedScope,
                    connections: [],
                    sizeBytes: 512,
                    durationSeconds: 4,
                    keep: false,
                    status: BackupStatus::SUCCESS,
                    journalArchive: $indexedScope === BackupScope::FULL ? $journalArchive : null,
                )], null);
            }
            $this->queuedSignalTypes();

            $agent = new BackupAgent();
            $agent->onSignalCommand(new CommandRequestDTO('restore', BackupConstants::RESTORE_REQUEST_COMMAND, [
                BackupConstants::FIELD_BACKUP_ID => self::BACKUP_ID,
                BackupConstants::FIELD_SCOPE => BackupScope::FULL->value,
                BackupConstants::FIELD_DECISION => RestoreEnvDecision::ALLOW->value,
            ]), '', '');
            $this->assertSame(
                [
                    SignalTypeConstants::RT_SYNC_UPDATED,
                    SignalTypeConstants::PROTECTED_MODE_PROGRESS,
                    SignalTypeConstants::PROTECTED_MODE_ENABLE,
                    SignalTypeConstants::COMMAND_REPLY,
                ],
                $this->queuedSignalTypes(),
            );
            $this->assertTrue($this->restoreRow()->running);

            Hilos::$rt->hilosBackupHistories->actions->syncToScan([], null);
            $this->assertNull(Hilos::$rt->hilosBackupHistories[self::BACKUP_ID]);
            $this->endRestoreChild(
                $agent,
                ExitCode::SUCCESS,
                BackupScope::FULL,
                $childReportsCopy
                    ? BackupProgressMarker::restoreOmissionsStatement(BackupJournalArchiveMonthOmission::listOf($journalArchive))
                    : null,
            );
            $agent->onDbReHydrateComplete(new DbReHydrateOutcome(true, [], $this->takeRehydrateId()));

            $batch = DeferredNotificationQueue::take();
            $this->assertNotNull($batch);
            $this->assertCount(1, $batch->drafts);
            $this->assertSame(BackupNotificationType::RESTORE_SUCCEEDED, $batch->drafts[0]->type);
            $this->assertStringEndsWith(
                ' Not restored: journal archive month 2026-02 not taken into the copy: its archive file is missing.',
                $batch->drafts[0]->body,
            );
            DeferredNotificationQueue::release($batch->batch);
        } finally {
            RtTruthSourceRegistry::unregisterDaemon(StateBackupHistory::RT_COLLECTION);
            Hilos::initBrowser();
            Hilos::resetBrowser();
            foreach (glob($root . '/' . DeferredNotificationQueue::FILE_NAME . '*') ?: [] as $leftover) {
                FsPath::delete($leftover);
            }
            rmdir($root);
        }
    }

    public function testAnUnclosedBarrierKeepsTheNodeShutAndNamesWhoDidNotComeBack(): void
    {
        $agent = $this->admittedRestore();
        $this->endRestoreChild($agent, ExitCode::SUCCESS);
        $id = $this->takeRehydrateId();

        $agent->onDbReHydrateComplete(new DbReHydrateOutcome(false, ['worker #2: timeout'], $id));

        $this->assertNotContains(
            SignalTypeConstants::PROTECTED_MODE_VERIFY,
            $this->queuedSignalTypes(),
            'Fail-closed: the node stays shut even to verifiers, and a human decides what to do',
        );
        $this->assertSame(BackupStatus::ERROR->value, $this->restoreRow()->outcome);
        $this->assertFalse($this->restoreRow()->rehydrateComplete);
        $this->assertSame(['worker #2: timeout'], $this->restoreRow()->rehydrateProblems);
    }

    public function testAnSqlSuccessDoesNotSurviveAnUnclosedBarrier(): void
    {
        // The terminal outcome belongs to the node, not to the child: a restore whose SQL replayed
        // cleanly but whose node did not finish re-reading has not come back.
        $agent = $this->admittedRestore();
        $this->endRestoreChild($agent, ExitCode::SUCCESS);

        $agent->onDbReHydrateComplete(new DbReHydrateOutcome(false, ['node-b: timeout'], $this->takeRehydrateId()));

        $this->assertSame(BackupStatus::ERROR->value, $this->restoreRow()->outcome);
        $this->assertStringContainsString('node-b: timeout', (string)$this->restoreRow()->failureReason);
    }

    public function testAFailedRunThatCameBackWholeStillOpensTheWindow(): void
    {
        // However the run ended, a node left in the full freeze has nobody else to move it on
        // (HIL-481); what the barrier decides is whether it may be moved on at all.
        $agent = $this->admittedRestore();
        $this->endRestoreChild($agent, ExitCode::ERROR);
        $id = $this->takeRehydrateId();

        $agent->onDbReHydrateComplete(new DbReHydrateOutcome(true, [], $id));

        $this->assertContains(SignalTypeConstants::PROTECTED_MODE_VERIFY, $this->queuedSignalTypes());
        $this->assertSame(BackupStatus::ERROR->value, $this->restoreRow()->outcome);
    }

    public function testAVerdictArrivingAfterTheWaitIsOverIsDropped(): void
    {
        // Re-finishing a run that is over would report an outcome twice and drain the pending
        // create slot into a second child.
        $agent = $this->admittedRestore();
        $this->endRestoreChild($agent, ExitCode::SUCCESS);
        $id = $this->takeRehydrateId();
        $agent->onDbReHydrateComplete(new DbReHydrateOutcome(true, [], $id));
        $this->queuedSignalTypes();

        $agent->onDbReHydrateComplete(new DbReHydrateOutcome(false, ['worker #2: timeout'], $id));

        $this->assertNotContains(SignalTypeConstants::PROTECTED_MODE_VERIFY, $this->queuedSignalTypes());
        $this->assertSame(BackupStatus::SUCCESS->value, $this->restoreRow()->outcome);
    }

    public function testAVerdictArrivingAfterTheAgentStoppedIsDroppedToo(): void
    {
        // The other way the wait ends, and since HIL-694 the only other way: this agent no longer
        // gives up on its own clock, so a wait it is still holding is ended by a verdict or by its
        // own shutdown. A verdict landing after that shutdown must not re-finish the run.
        $agent = $this->admittedRestore();
        $this->endRestoreChild($agent, ExitCode::SUCCESS);
        $id = $this->takeRehydrateId();
        $agent->onStop();
        $this->queuedSignalTypes();

        $agent->onDbReHydrateComplete(new DbReHydrateOutcome(true, [], $id));

        $this->assertNotContains(SignalTypeConstants::PROTECTED_MODE_VERIFY, $this->queuedSignalTypes());
        $this->assertSame(BackupStatus::ERROR->value, $this->restoreRow()->outcome);
        $this->assertFalse($this->restoreRow()->rehydrateComplete);
    }

    public function testTheRestoreLaunchDeadlineEndsTheRunWithoutRehydrating(): void
    {
        Hilos::$env = new BackupAgentRestoreBarrierTestEnv();
        $agent = new BackupAgent();
        [$enable, $request] = $this->requestRestore($agent);
        $this->rewindRun($agent, admittedSecondsAgo: 61.0, spawnedSecondsAgo: 0.0);
        $ready = new ProtectedModeRequestOutcome(DeliveryOutcome::Done);
        $agent->deliverProtectedModeOutcome($request, $ready);

        $this->assertSame(BackupStatus::ERROR->value, $this->restoreRow()->outcome);
        $this->assertFalse($this->restoreRow()->databaseTouched);
        $this->assertFalse($this->restoreRow()->running);
        $failure = $this->restoreRow()->failureReason;
        $this->assertStringContainsString('Import did not start. The restore launch deadline elapsed.', $failure);
        $this->assertStringContainsString('Check the current maintenance state.', $failure);
        $this->assertContainsOnlyPreImportProgress($this->queuedSignalTypes());

        $agent->onTick();
        $this->assertSame([], $this->queuedSignalTypes());

        // A live target can arrive after the reply. A replacement agent has no cleanup to send.
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, $enable);
        new BackupAgent()->onTick();
        $this->assertSame([], $this->queuedSignalTypes());
        $agent->onTick();
        $release = Hilos::$sr->getNextQueuedSignal()?->data;
        $this->assertInstanceOf(ProtectedModeDisableSignalData::class, $release);
        $this->assertSame(ProtectedModeDisableSignalData::RELEASE_ATTEMPT, $release->releaseMode);
        $this->assertSame($enable->freezeAttemptId, $release->expectedFreezeAttemptId);
        $this->assertNull($release->expectedFreezeId);
        $releaseRequest = $agent->takeProtectedModeRequest($release);
        $this->assertNotNull($releaseRequest);
        $this->expectOutputRegex('/Restore ' . preg_quote(self::BACKUP_ID, '/') . ' \(attempt '
            . preg_quote($enable->freezeAttemptId, '/') . '\): Check the current maintenance state\./');
        $agent->deliverProtectedModeOutcome($releaseRequest, new ProtectedModeRequestOutcome(DeliveryOutcome::NotDelivered));
        $agent->onStop();
        $agent->onTick();
        $this->assertSame([], $this->queuedSignalTypes());
        $this->assertSame($failure, $this->restoreRow()->failureReason);
    }

    public function testAnUnknownEntryReleasesItsInstalledClusterFreezeOnce(): void
    {
        $root = sys_get_temp_dir() . '/hilos-restore-cleanup-' . uniqid();
        FsPath::ensureDirectory($root);
        try {
            Hilos::$env = new BackupAgentRestoreBarrierTestEnv($root, clusterEnabled: true);
            BackupAgentRestoreBarrierTestHilos::initBrowser();
            $agent = new BackupAgent();
            [$enable, $request] = $this->requestRestore($agent);
            $generation = new FreezeGeneration()->nextId();
            $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVATING, $enable, $generation);
            RtStaleness::mark(StateProtectedModeRuntime::RT_ITEM, [StateProtectedModeRuntime::ID], microtime(true));

            $agent->deliverProtectedModeOutcome($request, new ProtectedModeRequestOutcome(DeliveryOutcome::Unknown));
            $this->assertContainsOnlyPreImportProgress($this->queuedSignalTypes());
            $this->assertSame(BackupStatus::ERROR->value, $this->restoreRow()->outcome);
            $this->assertFalse($this->restoreRow()->running);
            $this->assertFalse($this->restoreRow()->databaseTouched);
            $failure = $this->restoreRow()->failureReason;
            $this->assertStringContainsString('Import did not start.', $failure);
            $this->assertStringContainsString('Check the current maintenance state', $failure);

            $batch = DeferredNotificationQueue::take();
            $this->assertNotNull($batch);
            $this->assertCount(1, $batch->drafts);
            $this->assertSame(7, $batch->drafts[0]->userId);
            $this->assertSame(BackupNotificationType::RESTORE_FAILED, $batch->drafts[0]->type);
            $this->assertSame(BackupScope::FULL->value, $batch->drafts[0]->data[BackupConstants::FIELD_SCOPE]);
            $this->assertStringContainsString('Import did not start.', $batch->drafts[0]->body);
            DeferredNotificationQueue::release($batch->batch);

            $agent->onTick();
            $this->assertSame([], $this->queuedSignalTypes());
            RtStaleness::clear(StateProtectedModeRuntime::RT_ITEM, [StateProtectedModeRuntime::ID]);
            $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE);
            $agent->onTick();
            $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVATING);
            $agent->onTick();
            $this->assertSame([], $this->queuedSignalTypes());

            $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVATING, $enable, $generation);
            $agent->onSignalRtSyncUpdated(new RtSyncUpdatedSignalData(StateProtectedModeRuntime::RT_ITEM, StateProtectedModeRuntime::ID, []),
                '', '');
            $release = Hilos::$sr->getNextQueuedSignal()?->data;
            $this->assertInstanceOf(ProtectedModeDisableSignalData::class, $release);
            $this->assertSame($enable->freezeAttemptId, $release->expectedFreezeAttemptId);
            $this->assertSame($generation, $release->expectedFreezeId);
            $this->assertSame(ProtectedModeDisableSignalData::RELEASE_ATTEMPT, $release->releaseMode);
            $releaseRequest = $agent->takeProtectedModeRequest($release);
            $this->assertNotNull($releaseRequest);
            $this->expectOutputRegex('/Restore ' . preg_quote(self::BACKUP_ID, '/') . ' \(attempt '
                . preg_quote($enable->freezeAttemptId, '/') . '\): maintenance release accepted/');
            $agent->deliverProtectedModeOutcome($releaseRequest, new ProtectedModeRequestOutcome(DeliveryOutcome::Done));
            $agent->deliverProtectedModeOutcome($request, new ProtectedModeRequestOutcome(DeliveryOutcome::Unknown));
            $agent->onTick();
            $this->assertSame([], $this->queuedSignalTypes());
            $this->assertVisitAnswer($agent, new VisitRestore($enable->freezeAttemptId, $generation), VisitRestoreResult::Untouched);
            $this->assertSame($failure, $this->restoreRow()->failureReason);
            $this->assertSame(StateProtectedModeRuntime::PHASE_ACTIVATING, Hilos::$rt->hilosProtectedModeRuntime->phase);
        } finally {
            Hilos::initBrowser();
            Hilos::resetBrowser();
            foreach (glob($root . '/' . DeferredNotificationQueue::FILE_NAME . '*') ?: [] as $leftover) {
                FsPath::delete($leftover);
            }
            rmdir($root);
        }
    }

    public static function deferredTerminalCases(): iterable
    {
        yield 'applied' => [false];
        yield 'superseded by another run of the same archive' => [true];
    }

    #[DataProvider('deferredTerminalCases')]
    public function testDeferredTerminalProgressBelongsToTheRunThatWasApplied(bool $superseded): void
    {
        Hilos::$env = new BackupAgentRestoreBarrierTestEnv();
        $agent = new BackupAgent();
        $queue = new RtOrdinaryQueue(RtRowArena::process(), maxOperations: 3, maxCleanupOperations: 1);
        RtOrdinaryAdmission::bindSourceQueue($queue);
        Hilos::$rt->hilosBackupRuntime->actions->markRunning(self::BACKUP_ID, BackupScope::FULL);
        $first = $this->requestBrowserRestore($agent, 'first-browser', BackupScope::FULL);
        $room = false;
        RtOrdinaryAdmission::consumeBy(static function () use (&$room): bool {
            return $room;
        });
        Hilos::$rt->hilosBackupRuntime->actions->clearRunning();

        $agent->deliverProtectedModeOutcome($first, new ProtectedModeRequestOutcome(DeliveryOutcome::NotDelivered));
        $this->assertSame(RestorePhase::PENDING->value, $this->restoreRow()->phase);
        $this->assertSame(1, RtOrdinaryAdmission::owedRemovals());
        $this->assertContainsOnlyPreImportProgress($this->queuedSignalTypes());

        if ($superseded) {
            $retry = $this->requestBrowserRestore($agent, 'second-browser', BackupScope::FULL);
            $this->assertNotSame($first, $retry);
        }
        $room = true;
        RtOrdinaryAdmission::handOnCommitted();
        $this->assertSame(0, RtOrdinaryAdmission::owedRemovals());
        if ($superseded) {
            $this->assertSame(RestorePhase::PENDING->value, $this->restoreRow()->phase);
            $this->assertSame([], $this->queuedSignalTypes());

            return;
        }

        $this->assertSame(RestorePhase::FAILED->value, $this->restoreRow()->phase);
        $addressed = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->data instanceof WebSocketSignalData && $signal->data->data instanceof BackupRestoreProgressSignalData) {
                $addressed[] = $signal->data;
            }
        }
        $this->assertCount(1, $addressed);
        $this->assertSame('first-browser', $addressed[0]->targetAcceptKey);
        $this->assertSame(self::BACKUP_ID, $addressed[0]->data->backupId);
        $this->assertSame(BackupScope::FULL->value, $addressed[0]->data->scope);
        $this->assertSame(RestorePhase::FAILED->value, $addressed[0]->data->phase);
        $this->assertSame($this->restoreRow()->failureReason, $addressed[0]->data->failureReason);
        RtOrdinaryAdmission::handOnCommitted();
        $this->assertSame([], $this->queuedSignalTypes());
    }

    public function testOnlyTheCurrentAttemptOfTheSameArchiveCanStartTheImport(): void
    {
        $environment = new BackupAgentRestoreBarrierTestEnv();
        Hilos::$env = $environment;
        $agent = new BackupAgent();
        [$first, $firstRequest] = $this->requestRestore($agent);
        $agent->deliverProtectedModeOutcome($firstRequest, new ProtectedModeRequestOutcome(DeliveryOutcome::NotDelivered));
        $this->assertSame(BackupStatus::ERROR->value, $this->restoreRow()->outcome);
        $this->assertContainsOnlyPreImportProgress($this->queuedSignalTypes());

        [$retry, $retryRequest] = $this->requestRestore($agent);
        $this->assertNotSame($first->freezeAttemptId, $retry->freezeAttemptId);
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, $retry);
        $ready = new ProtectedModeRequestOutcome(DeliveryOutcome::Done);
        $agent->deliverProtectedModeOutcome($firstRequest, $ready);
        $agent->onProtectedModeReady();
        $this->assertSame(RestorePhase::PENDING->value, $this->restoreRow()->phase);
        $this->assertSame([], $this->queuedSignalTypes());

        // Stop at the CLI entry read so the confirmed request reaches the launch path without a child process.
        $environment->refuseLaunch = true;
        $agent->deliverProtectedModeOutcome($retryRequest, $ready);
        $this->assertSame(BackupStatus::ERROR->value, $this->restoreRow()->outcome);
        $this->assertFalse($this->restoreRow()->databaseTouched);
        $this->assertStringContainsString('Cannot prepare the import.', $this->restoreRow()->failureReason);
        $this->assertContainsOnlyPreImportProgress($this->queuedSignalTypes());
        $agent->deliverProtectedModeOutcome($retryRequest, $ready);
        $this->assertSame([], $this->queuedSignalTypes());
        $this->assertVisitAnswer($agent, new VisitRestore($retry->freezeAttemptId, null), VisitRestoreResult::Untouched);
        $this->assertVisitAnswer($agent, new VisitRestore($first->freezeAttemptId, null), VisitRestoreResult::Unknown);
    }

    public function testAWaitTheDaemonHasNotAnsweredYetSurvivesAnyNumberOfTicks(): void
    {
        // The agent used to hold a second deadline over the same barrier, and two timers over one
        // barrier is what let a verdict of a finished restore close the wait of the next one. The
        // daemon's round always answers - on a verdict, on its own deadline, or on being
        // superseded - so the wait here simply lasts until it does.
        $agent = $this->admittedRestore();
        $this->endRestoreChild($agent, ExitCode::SUCCESS);
        $this->queuedSignalTypes();

        $agent->onTick();
        $agent->onTick();

        $this->assertSame(
            RestorePhase::REHYDRATING->value,
            $this->restoreRow()->phase,
            'Ticking is not an answer, and nothing else here decides the barrier',
        );
        $this->assertNotContains(SignalTypeConstants::PROTECTED_MODE_VERIFY, $this->queuedSignalTypes());
    }

    public function testAnAgentStoppingMidRestoreLeavesTheNodeShut(): void
    {
        $agent = $this->admittedRestore();
        $this->queuedSignalTypes();

        $agent->onStop();

        $this->assertNotContains(SignalTypeConstants::PROTECTED_MODE_VERIFY, $this->queuedSignalTypes());
        $this->assertSame(BackupStatus::ERROR->value, $this->restoreRow()->outcome);
        $this->assertFalse($this->restoreRow()->rehydrateComplete);
    }

    public function testAnAgentStoppingBeforeItsChildRanLeavesTheDatabaseMarkedIntact(): void
    {
        // A restore still waiting for its freeze has spawned nothing, so there is nothing to look
        // at; telling the operator otherwise sends them auditing a database nobody touched.
        $agent = $this->admittedRestore();

        $agent->onStop();

        $this->assertFalse($this->restoreRow()->databaseTouched);
    }

    public function testAnAgentStoppingDuringTheBarrierKeepsWhatItsChildAlreadyDid(): void
    {
        // The child half is over and recorded by then; putting the run through the finalizer a
        // second time would re-announce the swap and overwrite the record with the stop.
        $agent = $this->admittedRestore();
        $this->endRestoreChild($agent, ExitCode::SUCCESS);
        $announcements = $this->queuedSignalTypes();

        $agent->onStop();

        $announcements = [...$announcements, ...$this->queuedSignalTypes()];
        $this->assertSame(
            [SignalTypeConstants::DB_REHYDRATE],
            array_values(array_filter(
                $announcements,
                static fn(string $type) => $type === SignalTypeConstants::DB_REHYDRATE,
            )),
            'One swap is announced once',
        );
        $this->assertStringNotContainsString('stopped during restore', (string)$this->restoreRow()->failureReason);
    }

    public function testADuplicateFreezeReadyDoesNotSpawnASecondChildOverTheBarrier(): void
    {
        // The child slot stands free between the child's exit and the verdict, and a second child
        // let in there would replay the archive over the database the first one just wrote.
        Hilos::$env = new BackupAgentRestoreBarrierTestEnv();
        $agent = new BackupAgent();
        [$enable, $request] = $this->requestRestore($agent);
        $this->endRestoreChild($agent, ExitCode::SUCCESS);

        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, $enable);
        $agent->deliverProtectedModeOutcome($request, new ProtectedModeRequestOutcome(DeliveryOutcome::Done));

        $this->assertSame(
            RestorePhase::REHYDRATING->value,
            $this->restoreRow()->phase,
            'A spawn would have moved the row back to the phase a child opens with',
        );
    }

    public function testAReleaseHeldForLoginsKeepsItsOriginalGenerationAndOperator(): void
    {
        $agent = new BackupAgent();
        $gate = new ReflectionProperty(BackupAgent::class, 'restoreReleaseGate')->getValue($agent);
        $this->assertInstanceOf(RestoreReleaseGate::class, $gate);
        $gate->noteSessionsDeferred(1);
        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, generation: 'original-freeze');

        $agent->onSignalCommand(new CommandRequestDTO('open-original', CliCommands::PROTECTED_MODE_OPEN, []), '', '');
        $this->assertNull(Hilos::$sr->getNextQueuedSignal());

        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, generation: 'next-freeze');
        $gate->noteSessionsCarriedOver(1, 0, 0);
        $agent->onTick();
        $request = Hilos::$sr->getNextQueuedSignal()?->data;
        $this->assertInstanceOf(ProtectedModeDisableSignalData::class, $request);
        $this->assertSame('original-freeze', $request->expectedFreezeId);
        $this->assertSame(ProtectedModeDisableSignalData::RELEASE_OPERATOR, $request->releaseMode);
        $pending = $agent->takeProtectedModeRequest($request);
        $this->assertInstanceOf(ProtectedModeAgentRequest::class, $pending);
        $this->assertNull(Hilos::$sr->getNextQueuedSignal());

        $agent->deliverProtectedModeOutcome($pending, new ProtectedModeRequestOutcome(
            DeliveryOutcome::Refused,
            new DeliveryRefusal(DeliveryRefusalReason::FreezeMismatch),
        ));
        $reply = Hilos::$sr->getNextQueuedSignal()?->data;
        $this->assertInstanceOf(CommandReplyDTO::class, $reply);
        $this->assertSame('open-original', $reply->correlationId);
        $this->assertFalse($reply->isOk());
        $this->assertStringContainsString('no longer matches the requested release', $reply->payload[CommandConstants::FIELD_MESSAGE]);
    }

    public function testTheLengthWrittenBackCoversTheFreezeTheOperatorWaitedThrough(): void
    {
        $agent = $this->admittedRestore();
        $this->rewindRun($agent, admittedSecondsAgo: 100.0, spawnedSecondsAgo: 40.0);

        // What is recorded on the archive is what the NEXT restore is estimated from, and every
        // surface counts its elapsed from the instant of admission - the freeze included. Measured
        // from the spawn instead, the estimate would come out a freeze shorter than the span it is
        // compared against, and a normal run would report itself late every time.
        $this->assertSame(100, $this->restoreElapsed($agent));
    }

    /**
     * Moves an admitted restore's two instants into the past, independently of each other.
     *
     * They are separate on purpose: the gap between them is the freeze, and it is the whole
     * subject of the case above.
     *
     * @param BackupAgent $agent Agent holding an admitted restore
     * @param float $admittedSecondsAgo How long ago the restore was admitted
     * @param float $spawnedSecondsAgo How long ago its child was spawned
     */
    private function rewindRun(
        BackupAgent $agent,
        float $admittedSecondsAgo,
        float $spawnedSecondsAgo,
    ): void {
        $rewind = Closure::bind(
            static function (BackupAgent $agent, float $admitted, float $spawned): void {
                $agent->pendingRestoreSince = microtime(true) - $admitted;
                $agent->startedAt = microtime(true) - $spawned;
            },
            null,
            BackupAgent::class,
        );

        $rewind($agent, $admittedSecondsAgo, $spawnedSecondsAgo);
    }

    /**
     * The span the agent would write back as the length of this restore.
     *
     * @param BackupAgent $agent Agent holding an admitted restore
     * @return int Seconds the agent counts the run as having taken
     */
    private function restoreElapsed(BackupAgent $agent): int
    {
        $read = Closure::bind(
            static fn (BackupAgent $agent): int => $agent->restoreElapsedSeconds(),
            null,
            BackupAgent::class,
        );

        return $read($agent);
    }

    /**
     * Builds an agent standing where an admitted restore leaves it: the row is running and the
     * run is engaged, with the freeze and the child still ahead of it.
     *
     * Admission itself belongs to HIL-274 and is driven from the command channel, which reads
     * project-level configuration a framework test has no catalog for; what is under test here
     * begins after the child, so the state that path produces is set instead of re-enacted.
     *
     * @return BackupAgent Agent holding an admitted restore
     * @throws RtActionsCollectionNameNullException When the restore row's collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When the test is not the row's truth source
     */
    private function admittedRestore(): BackupAgent
    {
        $this->restoreRow()->actions->markRunning(self::BACKUP_ID, BackupScope::FULL);

        $agent = new BackupAgent();
        $enter = Closure::bind(
            static function (BackupAgent $agent, string $backupId): void {
                $agent->pendingRestoreId = $backupId;
                $agent->pendingRestoreScope = BackupScope::FULL;
                $agent->pendingRestoreDecision = RestoreEnvDecision::ALLOW;
                $agent->pendingRestoreSince = microtime(true);
            },
            null,
            BackupAgent::class,
        );

        $enter($agent, self::BACKUP_ID);

        return $agent;
    }

    /**
     * Ends the restore child the way the poller does when it finds the process gone.
     *
     * The spawn is skipped, not faked: what it leaves behind is this run state, and driving a live
     * child from a unit test would say less about more. Reached through a bound closure rather
     * than reflection, the way the worker-dispatch cases already reach their private drain.
     *
     * @param BackupAgent $agent Agent whose restore child has just exited
     * @param ?int $exitCode Exit code the child reported, or null when it was killed
     * @param ?BackupScope $scope Scope carried by the child when the outcome notice is under test
     * @param ?string $stdout Final child output, if the fixture supplies one
     */
    private function endRestoreChild(BackupAgent $agent, ?int $exitCode, ?BackupScope $scope = null, ?string $stdout = null): void
    {
        $end = Closure::bind(
            static function (BackupAgent $agent, ?int $exitCode, ?BackupScope $scope, ?string $stdout): void {
                $agent->currentBackupId = $agent->pendingRestoreId;
                $agent->currentScope = $scope;
                $agent->runKind = BackupRunKind::RESTORE;
                $agent->startedAt = microtime(true);
                if ($stdout !== null) {
                    $agent->consumeChildProgress($stdout);
                }
                $agent->finishChild(
                    $exitCode === ExitCode::SUCCESS,
                    $exitCode === ExitCode::SUCCESS ? null : 'child exited with code ' . $exitCode,
                    $exitCode,
                );
            },
            null,
            BackupAgent::class,
        );

        $end($agent, $exitCode, $scope, $stdout);
    }

    /** @return string The single announcement from this child, before any verification request */
    private function takeRehydrateId(): string
    {
        $id = null;
        $signals = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $signals[] = $signal->signalType->getType();
            if ($signal->signalType->getType() === SignalTypeConstants::DB_REHYDRATE) {
                self::assertNull($id);
                self::assertInstanceOf(DbReHydrateSignalData::class, $signal->data);
                self::assertSame(BackupAgent::AGENT_TYPE, $signal->data->agentId);
                $id = $signal->data->rehydrateId;
                self::assertNotNull($id);
            }
        }
        self::assertContains(SignalTypeConstants::DB_REHYDRATE, $signals);
        self::assertNotContains(SignalTypeConstants::PROTECTED_MODE_VERIFY, $signals);
        self::assertNotNull($id);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $id);

        return $id;
    }

    /**
     * Drains the queue and names what the agent asked for since the last drain.
     *
     * @return list<string> Signal types queued since the last drain, in order
     */
    private function queuedSignalTypes(): array
    {
        $types = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $types[] = $signal->signalType->getType();
        }

        return $types;
    }

    /**
     * @param string $phase Freeze phase to expose to the driver
     * @param ?ProtectedModeEnableSignalData $enable Restore request whose installed target is shown
     * @param ?string $generation Cluster freeze generation, when published
     */
    private function freeze(string $phase, ?ProtectedModeEnableSignalData $enable = null, ?string $generation = null): void
    {
        Hilos::$rt->mountFeatureItem(StateProtectedModeRuntime::RT_ITEM, StateProtectedModeRuntime::fromRow([
            StateProtectedModeRuntime::phase => $phase,
            StateProtectedModeRuntime::operation => $enable?->operation ?? 'test-freeze',
            StateProtectedModeRuntime::entryMode => $enable?->entryMode,
            StateProtectedModeRuntime::freezeId => $generation,
            StateProtectedModeRuntime::freezeAttemptId => $enable?->freezeAttemptId,
            StateProtectedModeRuntime::initiatorAgentType => BackupAgent::AGENT_TYPE,
            StateProtectedModeRuntime::initiatorAgentIndex => null,
            StateProtectedModeRuntime::initiatorNodeId => $enable?->initiatorNodeId,
            StateProtectedModeRuntime::passHashes => [],
            StateProtectedModeRuntime::admittedSessionTokenHashes => [],
            StateProtectedModeRuntime::circleSessionTokenHashes => [],
            StateProtectedModeRuntime::circleNamedCount => 0,
            StateProtectedModeRuntime::circlePhotographed => false,
            StateProtectedModeRuntime::enteredFromBrowser => false,
        ]));
    }

    /**
     * @param BackupAgent $agent Restore command handler
     * @return array{ProtectedModeEnableSignalData, ProtectedModeAgentRequest} Queued enable and its continuation
     */
    private function requestRestore(BackupAgent $agent): array
    {
        $agent->onSignalCommand(new CommandRequestDTO('restore', BackupConstants::RESTORE_REQUEST_COMMAND, [
            BackupConstants::FIELD_BACKUP_ID => self::BACKUP_ID,
            BackupConstants::FIELD_SCOPE => BackupScope::FULL->value,
            BackupConstants::FIELD_DECISION => RestoreEnvDecision::ALLOW->value,
        ]), '', '');

        $enable = null;
        $reply = null;
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->data instanceof ProtectedModeEnableSignalData) {
                $this->assertNull($enable);
                $enable = $signal->data;
            } elseif ($signal->data instanceof CommandReplyDTO) {
                $reply = $signal->data;
            }
        }
        $this->assertInstanceOf(CommandReplyDTO::class, $reply);
        $this->assertSame(CommandConstants::STATUS_OK, $reply->status);
        $this->assertInstanceOf(ProtectedModeEnableSignalData::class, $enable);
        $this->assertNotEmpty($enable->freezeAttemptId);
        $request = $agent->takeProtectedModeRequest($enable);
        $this->assertNotNull($request);

        return [$enable, $request];
    }

    private function requestBrowserRestore(BackupAgent $agent, string $address, BackupScope $scope): ProtectedModeAgentRequest
    {
        $agent->onSignalAgent(new AgentSignalData(new BackupRestoreSignalData(
            self::BACKUP_ID, $scope->value, RestoreEnvDecision::ALLOW->value, $address,
        )), 'backup-page', HilosSignalConstants::BACKUP_AGENT_RESTORE);
        $request = null;
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->data instanceof ProtectedModeEnableSignalData) {
                $this->assertSame($address, $signal->data->initiatorAcceptKey);
                $request = $agent->takeProtectedModeRequest($signal->data);
            }
        }
        $this->assertInstanceOf(ProtectedModeAgentRequest::class, $request);

        return $request;
    }

    /** @param list<string> $signals Signals queued while ending a run before import */
    private function assertContainsOnlyPreImportProgress(array $signals): void
    {
        $this->assertContains(SignalTypeConstants::PROTECTED_MODE_PROGRESS, $signals);
        $this->assertNotContains(SignalTypeConstants::DB_REHYDRATE, $signals);
        $this->assertNotContains(SignalTypeConstants::PROTECTED_MODE_VERIFY, $signals);
        $this->assertNotContains(SignalTypeConstants::PROTECTED_MODE_DISABLE, $signals);
    }

    /**
     * @param string $status Expected command verdict
     * @return CommandReplyDTO The only queued signal, a reply rather than restore work
     */
    private function driveReply(string $status = CommandConstants::STATUS_OK): CommandReplyDTO
    {
        $reply = Hilos::$sr->getNextQueuedSignal()?->data;
        $this->assertInstanceOf(CommandReplyDTO::class, $reply);
        $this->assertSame($status, $reply->status);
        $this->assertNull(Hilos::$sr->getNextQueuedSignal());

        return $reply;
    }

    /**
     * @param BackupAgent $agent Agent whose restore and child slots must stay unchanged
     * @return list<mixed> Restore admission, session carry and child state
     */
    private function restoreInternals(BackupAgent $agent): array
    {
        return Closure::bind(
            static fn (BackupAgent $agent): array => [
                $agent->pendingRestoreId,
                $agent->pendingRestoreScope,
                $agent->pendingRestoreDecision,
                $agent->pendingRestoreMigrationIndex,
                $agent->pendingRestoreInitiator,
                $agent->pendingRestoreInitiatorSessionTokenHash,
                $agent->pendingRestoreInitiatorIdentities,
                $agent->pendingRestoreJournalArchiveOmissions,
                $agent->pendingRestoreTimeout,
                $agent->pendingRestoreSince,
                $agent->pendingCarryover,
                $agent->childProcess,
                $agent->currentBackupId,
                $agent->runKind,
            ],
            null,
            BackupAgent::class,
        )($agent);
    }

    /**
     * @return RestoreRuntime The mounted restore runtime row
     */
    private function restoreRow(): RestoreRuntime
    {
        $view = Hilos::$rt?->hilosRestoreRuntime;

        return $view instanceof RestoreRuntime
            ? $view
            : throw new RuntimeException('The restore runtime singleton is not mounted.');
    }
}

/**
 * Project facade naming the administrator who receives restore notices.
 */
final class BackupAgentRestoreBarrierTestHilos extends Hilos
{
    protected const string ADMIN_AUDIENCE = BackupAgentRestoreBarrierTestAudience::class;

    /**
     * @return HilosDbContext Unused database context for the CLI-initiated restore
     */
    protected static function createDb(): HilosDbContext
    {
        return new class extends HilosDbContext {};
    }
}

/**
 * Audience of the restored database.
 */
final class BackupAgentRestoreBarrierTestAudience extends AdminAudience
{
    /**
     * @return list<int> Fixture administrator
     */
    protected static function userIds(): array
    {
        return [7];
    }
}

/**
 * Runtime context that registers no project state: the framework mount supplies the restore row.
 */
final class BackupAgentRestoreBarrierTestRtContext extends RtContext
{
    public function configure(): void
    {
    }
}

/** Project backup and cluster configuration for admission through the restore command. */
final class BackupAgentRestoreBarrierTestEnv extends EnvAccessor
{
    public bool $refuseLaunch = false;

    public ?RuntimeException $beforeLaunch = null;

    /**
     * @param string $backupDir Backup and deferred notice directory
     * @param bool $clusterEnabled Whether to require the local node and a generation
     */
    public function __construct(private readonly string $backupDir = '/backups', private readonly bool $clusterEnabled = false)
    {
        parent::__construct();
    }

    /** @return array<string, array<string, mixed>> Framework catalog with the fixture's CLI entry */
    protected function getCatalog(): array
    {
        return parent::getCatalog() + [
            EnvConstants::BACKUP_CLI_ENTRY->name => [EnvCatalogConstants::CATALOG_ENTRY_TYPE => EnvCatalogConstants::TYPE_STRING],
        ];
    }

    /**
     * @param string $key Requested environment value
     * @return mixed Fixture value or the normal environment value
     */
    public function effectiveValueFor(string $key): mixed
    {
        if ($key === EnvConstants::BACKUP_CLI_ENTRY->name && $this->beforeLaunch !== null) {
            throw $this->beforeLaunch;
        }
        if ($key === EnvConstants::BACKUP_CLI_ENTRY->name && $this->refuseLaunch) {
            throw new EnvException('unit refusal before child construction');
        }

        return match ($key) {
            EnvConstants::BACKUP_DIR->name => $this->backupDir,
            EnvConstants::BACKUP_CLI_ENTRY->name => '/app/cli.php',
            EnvConstants::CLUSTER_ENABLED->name => $this->clusterEnabled,
            EnvConstants::CLUSTER_NODE_ID->name => 'node-1',
            EnvConstants::CLUSTER_NODE_NAME->name => 'Node 1',
            EnvConstants::CLUSTER_NODE_ROLE->name => NodeRole::Master->value,
            default => parent::effectiveValueFor($key),
        };
    }
}
