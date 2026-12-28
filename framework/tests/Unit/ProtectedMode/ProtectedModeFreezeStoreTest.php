<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\ProtectedMode;

use Hilos\Backup\Agent\BackupAgent;
use Hilos\Cluster\ClusterContext;
use Hilos\Constants\EnvConstants;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Analytics\VisitRestore;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\ProtectedMode\DaemonProtectedModeExecutor;
use Hilos\ProtectedMode\DTO\ProtectedModeDisableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeEnableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\ProtectedMode\DTO\ProtectedModeStateSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeVerifySignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeWatchdogSnapshot;
use Hilos\ProtectedMode\FreezeDispatchBudget;
use Hilos\ProtectedMode\LocalFreezeState;
use Hilos\ProtectedMode\Exception\ProtectedModeFreezeUnreadableException;
use Hilos\ProtectedMode\ProtectedModeAgentFreezer;
use Hilos\ProtectedMode\ProtectedModeClientNotifier;
use Hilos\ProtectedMode\ProtectedModeFreezeStore;
use Hilos\ProtectedMode\ProtectedModeInitiatorRelay;
use Hilos\ProtectedMode\StandaloneProtectedMode;
use Hilos\ProtectedMode\VisitRestoreMark;
use Hilos\Runtime\Exception\Actions\RtActionsCollectionNameNullException;
use Hilos\Runtime\Exception\TruthSource\RtTruthSourceWriteNotAllowedException;
use Hilos\Runtime\Ordinary\RtOrdinaryAdmission;
use Hilos\Runtime\Ordinary\RtOrdinaryQueue;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Runtime\RtRowValues;
use Hilos\Runtime\RtSnapshot;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Worker\WorkerCircleWork;
use Hilos\TruthSource\RtTruthSourceRegistry;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The freeze a node leaves on disk so a restart does not quietly reopen it (HIL-482).
 *
 * The row lives in runtime state, which is memory only, so everything here defends one sentence: a
 * daemon that goes down under a freeze must come back under it. That splits into the two halves the
 * cases below are grouped by - what the store writes and reads, and what the daemon executor leaves
 * behind as it moves the phase.
 *
 * The refusal cases all approach the same rule from different sides: a file that is THERE and cannot
 * be understood refuses the startup, while a file that is ABSENT is the ordinary node that was never
 * frozen. A file damaged by permissions rather than by content is not among them on purpose - the
 * suite runs as root in the test container, where a mode of 0000 still reads - so the truncated file
 * stands for that branch, and it is the one a crash mid-write actually produces.
 */
final class ProtectedModeFreezeStoreTest extends TestCase
{
    /** @var string Operation the freeze in these cases protects */
    private const string OPERATION = 'backup:restore';

    /** @var string Agent type recorded as the initiator */
    private const string INITIATOR_TYPE = 'hilos_backup';

    /** @var string Session token hash of the browser the operator started the freeze from */
    private const string INITIATOR_SESSION_HASH = 'session-hash-of-the-operator';

    /** @var int Epoch second the freeze in these cases began at */
    private const int STARTED_AT = 1_700_000_000;

    /** Daemon log directory the store keeps its file beside */
    private string $logDirectory = '';

    private ?EnvAccessor $previousEnv = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->logDirectory = (string)tempnam(sys_get_temp_dir(), 'hilos-freeze-store');
        unlink($this->logDirectory);
        mkdir($this->logDirectory);

        $this->previousEnv = isset(Hilos::$env) ? Hilos::$env : null;
        Hilos::$env = new EnvAccessor();
        putenv(EnvConstants::DAEMON_LOG_FILE->name . '=' . $this->logDirectory . '/daemon.log');
    }

    protected function tearDown(): void
    {
        RtTruthSourceRegistry::unregisterDaemon(StateProtectedModeRuntime::RT_ITEM);
        Hilos::$rt = null;
        Hilos::$cluster = null;

        foreach ((array)glob($this->logDirectory . '/*') as $leftover) {
            unlink((string)$leftover);
        }
        rmdir($this->logDirectory);

        putenv(EnvConstants::DAEMON_LOG_FILE->name);
        Hilos::$env = $this->previousEnv;

        parent::tearDown();
    }

    public function testBootstrapPersistsOnlyLegacyIdentityAndRestartInheritsIt(): void
    {
        $executor = $this->executorOnAMountedNode();
        $executor->enterActivating($this->freeze(), 'operator');
        $executor->enterActive();
        $executor->enterVerifying();
        $view = Hilos::$rt->hilosProtectedModeRuntime;
        $view->actions->issuePass('pass-hash');
        $before = $view->toArray();
        $executor->bootstrapFreezeId('locally-bootstrapped');
        $after = $view->toArray();
        unset($before[StateProtectedModeRuntime::freezeId], $after[StateProtectedModeRuntime::freezeId]);
        $this->assertSame($before, $after);
        $saved = new ProtectedModeFreezeStore()->load();
        $this->assertSame('locally-bootstrapped', $saved->freezeId);
        $this->assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $saved->phase);
        $this->mountNode();
        Hilos::$rt->hilosProtectedModeRuntime->actions->restoreFromDisk($saved);
        $executor->bootstrapFreezeId('must-not-replace-known');
        $this->assertSame('locally-bootstrapped', Hilos::$rt->hilosProtectedModeRuntime->freezeId);
        $this->assertSame('locally-bootstrapped', new ProtectedModeFreezeStore()->load()->freezeId);
    }

    public function testExecutorPersistsGenerationAcrossEveryOccupiedPhaseAndRestart(): void
    {
        $executor = $this->executorOnAMountedNode();
        $freeze = $this->freeze()->withFreezeId('generation-a')->withFreezeAttemptId('attempt-a');
        $executor->enterActivating($freeze, 'operator');
        $this->assertSame('generation-a', new ProtectedModeFreezeStore()->load()?->freezeId);
        $executor->enterActive();
        $this->assertSame('generation-a', new ProtectedModeFreezeStore()->load()?->freezeId);
        $executor->enterVerifying();
        $this->assertSame('generation-a', new ProtectedModeFreezeStore()->load()?->freezeId);

        $restored = new ProtectedModeFreezeStore()->load();
        $this->assertNotNull($restored);
        $this->assertSame('attempt-a', $restored->freezeAttemptId);
        $this->mountNode();
        Hilos::$rt?->hilosProtectedModeRuntime?->actions->restoreFromDisk($restored);
        $this->assertSame('generation-a', Hilos::$rt?->hilosProtectedModeRuntime?->freezeId);
        $this->assertSame('attempt-a', Hilos::$rt?->hilosProtectedModeRuntime?->freezeAttemptId);

        $executor->enterInactive();
        $this->assertNull(Hilos::$rt?->hilosProtectedModeRuntime?->freezeId);
        $this->assertNull(new ProtectedModeFreezeStore()->load());
    }

    public function testLegacyVersionTwoFileRestoresAnUnknownGeneration(): void
    {
        $row = $this->row(StateProtectedModeRuntime::PHASE_ACTIVE);
        unset(
            $row[StateProtectedModeRuntime::freezeId],
            $row[StateProtectedModeRuntime::progressEpoch],
            $row[StateProtectedModeRuntime::freezeAttemptId],
        );
        file_put_contents($this->freezeFile(), (string)json_encode(['version' => 2, 'row' => $row]));

        $restored = new ProtectedModeFreezeStore()->load();
        $this->assertNotNull($restored);
        $this->assertNull($restored->freezeId);
        $this->assertNull($restored->progressEpoch);
        $this->assertNull($restored->freezeAttemptId);
        $this->mountNode();
        Hilos::$rt?->hilosProtectedModeRuntime?->actions->restoreFromDisk($restored);
        $this->assertNull(Hilos::$rt?->hilosProtectedModeRuntime?->freezeId);
        $this->assertSame(StateProtectedModeRuntime::PHASE_ACTIVE, Hilos::$rt?->hilosProtectedModeRuntime?->phase);
    }

    public function testTheFreezeIsReadBackTheWayItWasLeft(): void
    {
        $row = $this->row(StateProtectedModeRuntime::PHASE_ACTIVE);
        $row[StateProtectedModeRuntime::enteredFromBrowser] = true;
        new ProtectedModeFreezeStore()->save($row);

        $restored = new ProtectedModeFreezeStore()->load();

        $this->assertNotNull($restored);
        $this->assertSame(StateProtectedModeRuntime::PHASE_ACTIVE, $restored->phase);
        $this->assertSame(self::OPERATION, $restored->operation);
        $this->assertSame(self::INITIATOR_TYPE, $restored->initiatorAgentType);
        $this->assertSame(2, $restored->initiatorAgentIndex);
        $this->assertSame('node-a', $restored->initiatorNodeId);
        $this->assertSame(self::STARTED_AT, $restored->startedAt);
        $this->assertSame(self::STARTED_AT + 1, $restored->activatedAt);
        $this->assertSame(StateProtectedModeRuntime::ENTRY_MODE_FREEZE, $restored->entryMode);
        $this->assertTrue($restored->enteredFromBrowser);
    }

    public function testVersionOneFileRefusesStartup(): void
    {
        $row = $this->row(StateProtectedModeRuntime::PHASE_VERIFYING);
        unset($row[StateProtectedModeRuntime::enteredFromBrowser]);
        file_put_contents($this->freezeFile(), (string)json_encode(['version' => 1, 'row' => $row]));

        $this->expectException(ProtectedModeFreezeUnreadableException::class);
        $this->expectExceptionMessage('version 2 freeze file');
        new ProtectedModeFreezeStore()->load();
    }

    public function testDirectWindowPersistsInTheVersionTwoFile(): void
    {
        $executor = $this->executorOnAMountedNode();
        $executor->enterVerificationWindow($this->freeze(), null);

        $restored = (new ProtectedModeFreezeStore())->load();
        $this->assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $restored?->phase);
        $this->assertSame(StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW, $restored?->entryMode);
        $this->assertNull($restored?->activatedAt);
        $this->assertNotNull($restored?->progressAt);
    }

    public function testANodeThatWasNeverFrozenFindsNoFreeze(): void
    {
        // The ordinary startup, and the one case that must not be read as trouble: no file at all.
        $this->assertNull(new ProtectedModeFreezeStore()->load());
    }

    public function testALiftedFreezeLeavesNothingOnDisk(): void
    {
        $store = new ProtectedModeFreezeStore();
        $store->save($this->row(StateProtectedModeRuntime::PHASE_ACTIVE));

        $store->forget();

        $this->assertFileDoesNotExist($this->freezeFile());
        $this->assertNull($store->load());
    }

    public function testForgettingAFreezeThatWasNeverWrittenIsNotAFailure(): void
    {
        // The lift runs on every node, including the ones that never got as far as writing a file.
        new ProtectedModeFreezeStore()->forget();

        $this->assertFileDoesNotExist($this->freezeFile());
    }

    public function testTheWriteLeavesNoTempFileBesideIt(): void
    {
        // The file is published rather than streamed into place, and the temp it is published from
        // must not survive: a leftover beside the freeze is one more thing an operator has to judge.
        new ProtectedModeFreezeStore()->save($this->row(StateProtectedModeRuntime::PHASE_ACTIVE));

        $this->assertSame(
            [$this->freezeFile()],
            array_values(array_filter(
                (array)glob($this->logDirectory . '/*'),
                static fn(string $path): bool => !str_ends_with($path, '.log'),
            )),
        );
    }

    public function testATruncatedFileRefusesTheStartup(): void
    {
        // What a crash during the write leaves, and the reason the write is published at all. It is
        // not "no freeze": the file is there because this node was frozen when it went down.
        file_put_contents($this->freezeFile(), '');

        $this->expectException(ProtectedModeFreezeUnreadableException::class);
        new ProtectedModeFreezeStore()->load();
    }

    public function testAFileThatIsNotJsonRefusesTheStartup(): void
    {
        file_put_contents($this->freezeFile(), 'frozen, honestly');

        $this->expectException(ProtectedModeFreezeUnreadableException::class);
        new ProtectedModeFreezeStore()->load();
    }

    public function testAFileFromAFormatThisBuildDoesNotKnowRefusesTheStartup(): void
    {
        // A build that cannot tell what the fields mean must say so rather than restore a freeze by
        // guessing at them - the version key exists for exactly this moment.
        file_put_contents($this->freezeFile(), (string)json_encode(['version' => 3, 'row' => []]));

        $this->expectException(ProtectedModeFreezeUnreadableException::class);
        new ProtectedModeFreezeStore()->load();
    }

    public function testAFileCarryingNoRowRefusesTheStartup(): void
    {
        file_put_contents($this->freezeFile(), (string)json_encode(['version' => 2]));

        $this->expectException(ProtectedModeFreezeUnreadableException::class);
        new ProtectedModeFreezeStore()->load();
    }

    public function testTheExecutorLeavesEveryPhaseItWritesOnDisk(): void
    {
        $executor = $this->executorOnAMountedNode();

        $executor->enterActivating($this->freeze(), 'accept-7');
        $this->assertSame(StateProtectedModeRuntime::PHASE_ACTIVATING, $this->persistedPhase());

        $executor->enterActive();
        $this->assertSame(StateProtectedModeRuntime::PHASE_ACTIVE, $this->persistedPhase());

        $executor->enterVerifying();
        $this->assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $this->persistedPhase());

        // The close back from the window is an entry (HIL-1128): activating, then active.
        $executor->enterActivating($this->freeze(), 'accept-7');
        $this->assertSame(StateProtectedModeRuntime::PHASE_ACTIVATING, $this->persistedPhase());

        $executor->enterActive();
        $this->assertSame(StateProtectedModeRuntime::PHASE_ACTIVE, $this->persistedPhase());

        $executor->enterDeactivating();
        $this->assertSame(StateProtectedModeRuntime::PHASE_DEACTIVATING, $this->persistedPhase());
    }

    public function testPreparedDeactivationPersistsTheExactLargeV2RowBeforeLift(): void
    {
        $executor = $this->executorOnAMountedNode();
        $operation = str_repeat('Restore / d’écran "été" ', intdiv(FreezeDispatchBudget::BYTES, 16));
        $executor->enterActivating(new ProtectedModeQuiesceData($operation, self::INITIATOR_TYPE, null, null, null, 'large-freeze'), null);
        $executor->enterActive();
        $executor->enterVerifying();
        $row = Hilos::$rt->hilosProtectedModeRuntime;
        $passes = [];
        $admitted = [];
        $circle = [];
        foreach (range(1, 620) as $position) {
            $passes[] = hash('sha256', "code-{$position}");
            $admitted[] = hash('sha256', "browser-{$position}");
            $circle[] = hash('sha256', "verifier-{$position}");
        }
        $row->actions->applyPreparedWindowHashes(true, RtRowValues::fromNative($passes));
        $row->actions->applyPreparedWindowHashes(false, RtRowValues::fromNative($admitted));
        $row->actions->admitPreparedCircle(count($circle), RtRowValues::fromNative($circle));

        $original = file_get_contents($this->freezeFile());
        $work = $executor->prepareFreezeWrite($row->actions->prepareDeactivating());
        $steps = $bytes = 0;
        while ($work->valid()) {
            $budget = new RtWorkBudget(FreezeDispatchBudget::STEPS, FreezeDispatchBudget::BYTES);
            while ($work->valid() && $budget->takeExact($work->current()) !== null) {
                $work->next();
            }
            $steps += $budget->usedSteps();
            $bytes += $budget->usedBytes();
            self::assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $row->phase);
            self::assertSame($original, file_get_contents($this->freezeFile()));
        }
        self::assertGreaterThan(FreezeDispatchBudget::STEPS, $steps);
        self::assertGreaterThan(strlen($operation) + 64 * (count($passes) + count($admitted) + count($circle)), $bytes);
        $prepared = $work->getReturn();
        self::assertTrue($prepared->isCurrent($row));
        $executor->enterDeactivating($prepared);
        $expected = json_encode(['version' => 2, 'row' => $row->toFreezeFileRow()], JSON_THROW_ON_ERROR);
        self::assertSame($expected, file_get_contents($this->freezeFile()));
        $loaded = new ProtectedModeFreezeStore()->load();
        self::assertSame(StateProtectedModeRuntime::PHASE_DEACTIVATING, $loaded->phase);
        self::assertSame($operation, $loaded->operation);
        self::assertSame($passes, $loaded->passHashes);
        self::assertSame($admitted, $loaded->admittedSessionTokenHashes);
        self::assertSame($circle, $loaded->circleSessionTokenHashes);
        $executor->enterInactive();
        self::assertFileDoesNotExist($this->freezeFile());
    }

    public function testNativeStandalonePublishesTheFileBeforeStopReadyResumeAndLift(): void
    {
        $executor = $this->executorOnAMountedNode();
        $row = Hilos::$rt->hilosProtectedModeRuntime;
        $loop = new EventLoop();
        $shares = new FreezeDispatchBudget();
        $worker = new WorkerCircleWork($shares);
        $worker->bind($loop);
        $mode = new StandaloneProtectedMode($executor, $worker);
        Hilos::$cluster->registerProtectedMode($mode);
        $events = [];
        $freezer = $this->createMock(ProtectedModeAgentFreezer::class);
        $freezer->expects(self::once())->method('stopAgentsForProtectedMode')->willReturnCallback(function () use ($row, &$events): void {
            self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVATING, $row->phase);
            self::assertSame($row->phase, $this->persistedPhase());
            $events[] = 'stop';
        });
        $freezer->expects(self::exactly(2))->method('resumeAgentsForProtectedMode')->willReturnCallback(function () use ($row, &$events): void {
            self::assertSame(
                $row->phase === StateProtectedModeRuntime::PHASE_INACTIVE ? null : $row->phase,
                $this->persistedPhase(),
            );
            $events[] = 'resume';
        });
        Hilos::$cluster->registerProtectedModeAgentFreezer($freezer);
        $relay = $this->createMock(ProtectedModeInitiatorRelay::class);
        $relay->expects(self::once())->method('deliverProtectedModeReady')->willReturnCallback(function () use ($row, &$events): void {
            self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVE, $row->phase);
            self::assertSame($row->phase, $this->persistedPhase());
            $events[] = 'ready';
        });
        Hilos::$cluster->registerProtectedModeInitiatorRelay($relay);

        $operation = str_repeat('restore from backup / ', intdiv(FreezeDispatchBudget::BYTES, 16));
        $shares->peerDemand = static fn (): bool => true;
        $peerTurns = 0;
        $peerReady = $loop->createReadyWork(static function () use ($loop, $shares, &$peerTurns, &$peerReady): void {
            if ($shares->peer($loop)->takeExact(4096) !== null) {
                ++$peerTurns;
            }
            $peerReady->markReady();
        });
        $peerReady->markReady();
        $drain = static function () use ($worker, $loop, $shares): int {
            $bytes = 0;
            for ($turn = 0; $turn < 4096 && $worker->hasWork(); ++$turn) {
                $loop->tick();
                $other = $shares->peer($loop);
                $budget = $shares->worker($loop);
                self::assertLessThanOrEqual(FreezeDispatchBudget::STEPS, $budget->usedSteps() + $other->usedSteps());
                self::assertLessThanOrEqual(FreezeDispatchBudget::BYTES, $budget->usedBytes() + $other->usedBytes());
                $bytes += $budget->usedBytes();
            }
            self::assertFalse($worker->hasWork());
            return $bytes;
        };
        try {
            $mode->requestEnable(new ProtectedModeEnableSignalData($operation, null, null, self::INITIATOR_TYPE, null, null));
            self::assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, $row->phase);
            self::assertFileDoesNotExist($this->freezeFile());
            self::assertGreaterThan(strlen($operation), $drain());
            self::assertSame(['stop'], $events);
            $mode->onRosterStopped();
            self::assertGreaterThan(strlen($operation), $drain());
            $mode->requestVerify(new ProtectedModeVerifySignalData(self::INITIATOR_TYPE, null));
            self::assertGreaterThan(strlen($operation), $drain());
            self::assertSame(['stop', 'ready', 'resume'], $events);
            $mode->requestDisable(new ProtectedModeDisableSignalData(self::INITIATOR_TYPE, null));
            self::assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $row->phase);
            self::assertGreaterThan(strlen($operation), $drain());
            self::assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, $row->phase);
            self::assertSame(['stop', 'ready', 'resume', 'resume'], $events);
            self::assertGreaterThan(0, $peerTurns);
        } finally {
            $peerReady->close();
            $worker->bind(null);
            $loop->close();
        }
    }

    /** @param ?bool $parked Where accepted disable waits, or null for a stop without disable */
    #[TestWith([false], 'preparing the occupied phase')]
    #[TestWith([true], 'waiting for RT room')]
    #[TestWith([null], 'ordinary stop')]
    public function testTheRosterCompletesWithoutDisplacingAnAcceptedDisable(?bool $parked): void
    {
        $executor = $this->executorOnAMountedNode();
        $row = Hilos::$rt->hilosProtectedModeRuntime;
        $loop = new EventLoop();
        $work = new WorkerCircleWork();
        $work->bind($loop);
        $mode = new StandaloneProtectedMode($executor, $work);
        Hilos::$cluster->registerProtectedMode($mode);

        $resumes = [];
        $server = new class extends WorkerServer {
            public function __construct()
            {
            }

            public function stepRoster(): void
            {
                $this->advanceProtectedModeRoster();
            }

            protected function onStart(): void
            {
            }

            protected function onProtectedModeLifted(): void
            {
            }
        };
        $agents = $this->createStub(AgentManagerDaemon::class);
        $agents->method('getAgents')->willReturn([]);
        new ReflectionProperty(WorkerServer::class, 'agentManager')->setValue($server, $agents);
        $freezer = $this->createMock(ProtectedModeAgentFreezer::class);
        $freezer->expects(self::once())->method('stopAgentsForProtectedMode')->willReturnCallback($server->stopAgentsForProtectedMode(...));
        $freezer->expects(self::exactly($parked === null ? 0 : 1))->method('resumeAgentsForProtectedMode')->willReturnCallback(
            function () use ($row, $server, &$resumes): void {
                $resumes[] = [$row->phase, $this->persistedPhase()];
                $server->resumeAgentsForProtectedMode();
            },
        );
        Hilos::$cluster->registerProtectedModeAgentFreezer($freezer);
        $relay = $this->createMock(ProtectedModeInitiatorRelay::class);
        $relay->expects(self::exactly($parked === null ? 1 : 0))->method('deliverProtectedModeReady');
        Hilos::$cluster->registerProtectedModeInitiatorRelay($relay);

        $notices = [];
        $notifier = $this->createStub(ProtectedModeClientNotifier::class);
        $notifier->method('notifyProtectedModeState')->willReturnCallback(static function (ProtectedModeStateSignalData $state) use (
            &$notices,
        ): void {
            $notices[] = $state->active;
        });
        Hilos::$cluster->registerProtectedModeClientNotifier($notifier);

        $drain = static function () use ($loop, $work): void {
            for ($turn = 0; $turn < 4096 && $work->hasWork(); ++$turn) {
                $loop->tick();
            }
            self::assertFalse($work->hasWork());
        };
        try {
            $operation = str_repeat('restore from backup / ', intdiv(FreezeDispatchBudget::BYTES, 16));
            $mode->requestEnable(new ProtectedModeEnableSignalData($operation, null, null, self::INITIATOR_TYPE, null, null));
            $drain();
            self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVATING, $row->phase);
            self::assertSame($row->phase, $this->persistedPhase());
            if ($parked !== null) {
                if ($parked) {
                    $queue = new RtOrdinaryQueue(RtRowArena::process(), maxOperations: 1);
                    RtOrdinaryAdmission::bindSourceQueue($queue);
                    RtOrdinaryAdmission::consumeBy(static fn (): bool => false);
                    $row->actions->updateProgressEpoch('pending');
                    self::assertSame(1, $queue->pendingOperations());
                }
                $mode->requestDisable(new ProtectedModeDisableSignalData(self::INITIATOR_TYPE, null));
                if ($parked) {
                    $drain();
                    self::assertCount(1, new ReflectionProperty($work, 'windowWritesWaitingForRt')->getValue($work));
                } else {
                    $loop->tick();
                    self::assertTrue($work->hasWork());
                }
                self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVATING, $row->phase);
                self::assertSame($row->phase, $this->persistedPhase());
            }

            $server->stepRoster();
            $beforeDeletion = [];
            RtOrdinaryAdmission::consumeBy(function () use ($row, &$beforeDeletion): bool {
                if ($row->phase === StateProtectedModeRuntime::PHASE_INACTIVE) {
                    $beforeDeletion[] = $this->persistedPhase();
                }
                return true;
            });
            if ($parked) {
                RtOrdinaryAdmission::handOnCommitted();
            }
            $drain();
            $server->stepRoster();
            self::assertSame(
                $parked === null ? StateProtectedModeRuntime::PHASE_ACTIVE : StateProtectedModeRuntime::PHASE_INACTIVE,
                $row->phase,
            );
            self::assertSame($parked === null ? null : StateProtectedModeRuntime::PHASE_DEACTIVATING, $beforeDeletion[0] ?? null);
            self::assertSame($parked === null ? [] : [[StateProtectedModeRuntime::PHASE_INACTIVE, null]], $resumes);
            self::assertSame($parked === null ? [true] : [true, false], $notices);
        } finally {
            RtOrdinaryAdmission::reset();
            $work->bind(null);
            $loop->close();
        }
    }

    public function testTheLiftTakesTheFreezeOffDisk(): void
    {
        $executor = $this->executorOnAMountedNode();
        $executor->enterActivating($this->freeze(), 'accept-7');

        $executor->enterInactive();

        $this->assertFileDoesNotExist($this->freezeFile());
    }

    /** @param bool $analytics Whether this project has a visit writer */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testBothFreezeWritesCarryTheVisitAttemptOnlyWithAnalytics(bool $analytics): void
    {
        $previous = Hilos::appClass();
        try {
            if ($analytics) {
                new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, FreezeStoreAnalyticsHilos::class);
            }
            $executor = $this->executorOnAMountedNode();
            $view = Hilos::$rt->hilosProtectedModeRuntime;
            $round = new VisitRestore(str_repeat('a', 32), null);
            $freeze = new ProtectedModeQuiesceData(BackupAgent::RESTORE_OPERATION, BackupAgent::AGENT_TYPE, null, null,
                self::INITIATOR_SESSION_HASH, null, $round->freezeAttemptId);
            $work = $executor->prepareFreezeWrite($view->actions->prepareFreezeActivation($freeze, 'operator'));
            foreach ($work as $_) {
            }
            $prepared = $work->getReturn();
            self::assertTrue($prepared->isCurrent($view));
            self::assertFileDoesNotExist($this->freezeFile());
            $executor->enterActivating($freeze, 'operator', $prepared);
            $extra = $analytics ? ['visitRestore' => $round->toArray()] : [];
            self::assertSame(['version' => 2, 'row' => $view->toFreezeFileRow()] + $extra, $this->savedDocument());
            self::assertFalse($prepared->isCurrent($view));
            $executor->enterActive();
            self::assertSame(['version' => 2, 'row' => $view->toFreezeFileRow()] + $extra, $this->savedDocument());
            $executor->enterInactive();
            if (!$analytics) {
                self::assertFileDoesNotExist($this->freezeFile());
            }
        } finally {
            new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $previous);
        }
    }

    /** A later ordinary freeze carries the same check without bringing back window membership. */
    public function testLiftAndTheNextOrdinaryFreezeKeepOnlyTheVisitAttemptOnAnOpenNode(): void
    {
        $previous = Hilos::appClass();
        try {
            new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, FreezeStoreAnalyticsHilos::class);
            $executor = $this->executorOnAMountedNode();
            $round = new VisitRestore(str_repeat('b', 32), null);
            $executor->enterActivating(new ProtectedModeQuiesceData(
                BackupAgent::RESTORE_OPERATION, BackupAgent::AGENT_TYPE, null, null, self::INITIATOR_SESSION_HASH, null, $round->freezeAttemptId,
            ), 'operator');
            $executor->enterActive();
            $executor->enterVerifying();
            $view = Hilos::$rt->hilosProtectedModeRuntime;
            $view->actions->issuePass('pass');
            $view->actions->admitSession('admitted');
            $view->actions->admitPreparedCircle(1, RtRowValues::fromNative(['circle']));
            $executor->enterDeactivating();
            self::assertSame(['admitted'], $this->savedDocument()['row'][StateProtectedModeRuntime::admittedSessionTokenHashes]);
            $executor->enterInactive();
            $open = ['version' => 2, 'row' => [
                StateProtectedModeRuntime::phase => StateProtectedModeRuntime::PHASE_INACTIVE,
                StateProtectedModeRuntime::passHashes => [],
                StateProtectedModeRuntime::admittedSessionTokenHashes => [],
                StateProtectedModeRuntime::circleSessionTokenHashes => [],
                StateProtectedModeRuntime::circleNamedCount => 0,
                StateProtectedModeRuntime::enteredFromBrowser => false,
            ], 'visitRestore' => $round->toArray()];
            self::assertFileExists($this->freezeFile());
            self::assertSame($open, $this->savedDocument());
            $this->mountNode();
            $store = new ProtectedModeFreezeStore();
            self::assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, $store->load()->phase);
            $executor = new DaemonProtectedModeExecutor($store);
            $executor->enterActivating($this->freeze(), null);
            self::assertSame($round->toArray(), $this->savedDocument()['visitRestore']);
            $executor->enterInactive();
            self::assertSame($open, $this->savedDocument());
            self::assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, $this->persistedPhase());
        } finally {
            new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $previous);
        }
    }

    /** A prepared ordinary phase can lose its file basis independently of its live RT row. */
    public function testThePreparedFileRequiresTheOriginalVisitCheckAndTheOriginalPhase(): void
    {
        $previous = Hilos::appClass();
        try {
            new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, FreezeStoreAnalyticsHilos::class);
            $this->mountNode();
            $store = new ProtectedModeFreezeStore();
            $executor = new DaemonProtectedModeExecutor($store);
            $store->recordVisitRestore(new VisitRestoreMark(new VisitRestore(str_repeat('a', 32), null)));
            $executor->enterActivating($this->freeze(), null);
            $view = Hilos::$rt->hilosProtectedModeRuntime;
            $work = $executor->prepareFreezeWrite($view->actions->prepareActive());
            foreach ($work as $_) {
            }
            $old = $work->getReturn();
            self::assertTrue($old->isCurrent($view));
            $replacement = new VisitRestore(str_repeat('b', 32), null);
            $store->recordVisitRestore(new VisitRestoreMark($replacement));
            self::assertTrue($old->draft->isCurrent());
            self::assertFalse($old->isCurrent($view));
            $work = $executor->prepareFreezeWrite($view->actions->prepareActive());
            foreach ($work as $_) {
            }
            $current = $work->getReturn();
            self::assertTrue($current->isCurrent($view));
            $executor->enterActive($current);
            self::assertFalse($current->isCurrent($view));
            self::assertSame($replacement->toArray(), $this->savedDocument()['visitRestore']);
            $executor->enterInactive();
            $executor->enterActivating(new ProtectedModeQuiesceData(BackupAgent::RESTORE_OPERATION, BackupAgent::AGENT_TYPE, null, null, null), null);
            self::assertNotNull($store->visitRestore);
            self::assertNull($store->visitRestore->round, 'A missing attempt outside a verification window is unidentified.');
        } finally {
            new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $previous);
        }
    }

    /** @return array<string, mixed> Complete v2 file as published */
    private function savedDocument(): array
    {
        return json_decode(file_get_contents($this->freezeFile()), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @throws InvalidFormatException When the fixture row is not one the state can be built from
     * @throws RtActionsCollectionNameNullException When the mounted item has no collection name
     * @throws RtTruthSourceWriteNotAllowedException When this process is not the row's writer
     */
    public function testARestoredFreezeKeepsTheOperatorsBrowserAndNothingElse(): void
    {
        // Every accept key on the row was minted on a 101 that died with the daemon, and the
        // passes with them. The one thing that does come back is the browser the operator asked
        // from: the exit out of the window is theirs to press (HIL-676), and a row without their
        // session hash shows it to nobody at all.
        $this->mountNode();
        $view = Hilos::$rt?->hilosProtectedModeRuntime;
        $this->assertNotNull($view);

        $view->actions->restoreFromDisk($this->restoredRow());

        $this->assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $view->phase);
        $this->assertSame(self::OPERATION, $view->operation);
        $this->assertSame(self::STARTED_AT, $view->startedAt);
        $this->assertNull($view->initiatorAcceptKey);
        $this->assertSame([], $view->passHashes);
        $this->assertSame([], $view->admittedSessionTokenHashes);
        $this->assertSame(self::INITIATOR_SESSION_HASH, $view->initiatorSessionTokenHash);
        $this->assertTrue($view->enteredFromBrowser);
        $this->assertTrue($view->belongsToInitiator(self::INITIATOR_SESSION_HASH));
        $this->assertFalse($view->locksOut('accept-new', self::INITIATOR_SESSION_HASH));
        $this->assertTrue($view->locksOut('accept-7', null));
        $this->assertTrue($view->locksOut('accept-9', 'session-hash-9'));
    }

    /**
     * @throws InvalidFormatException When the fixture row is not one the state can be built from
     * @throws RtActionsCollectionNameNullException When the mounted item has no collection name
     * @throws RtTruthSourceWriteNotAllowedException When this process is not the row's writer
     */
    public function testRestoredManualWindowForgetsTheInitiatorsBrowser(): void
    {
        $this->mountNode();
        $view = Hilos::$rt?->hilosProtectedModeRuntime;
        $this->assertNotNull($view);

        $view->actions->restoreFromDisk($this->restoredRow(
            StateProtectedModeRuntime::OPERATION_MANUAL_MAINTENANCE,
            StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW,
        ));

        $this->assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $view->phase);
        $this->assertSame(StateProtectedModeRuntime::OPERATION_MANUAL_MAINTENANCE, $view->operation);
        $this->assertSame(StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW, $view->entryMode);
        $this->assertSame(self::INITIATOR_TYPE, $view->initiatorAgentType);
        $this->assertNull($view->initiatorSessionTokenHash);
        $this->assertTrue($view->enteredFromBrowser);
        $this->assertFalse($view->belongsToInitiator(self::INITIATOR_SESSION_HASH));
        $this->assertTrue($view->locksOut('accept-new', self::INITIATOR_SESSION_HASH));
        $this->assertSame([], $view->passHashes);
        $this->assertSame([], $view->admittedSessionTokenHashes);
        $this->assertSame([], $view->circleSessionTokenHashes);
    }

    public function testAnOldFreezeFileReadsDiagnosticsAsUnpublished(): void
    {
        $row = $this->row(StateProtectedModeRuntime::PHASE_ACTIVE);
        unset(
            $row[StateProtectedModeRuntime::diagnosticsNodeId],
            $row[StateProtectedModeRuntime::stoppedAgentCount],
            $row[StateProtectedModeRuntime::preservedAgentTypes],
            $row[StateProtectedModeRuntime::agentStartGateClosed],
        );
        file_put_contents($this->freezeFile(), (string)json_encode(['version' => 2, 'row' => $row]));

        $restored = new ProtectedModeFreezeStore()->load();

        $this->assertNotNull($restored);
        $this->assertSame(StateProtectedModeRuntime::PHASE_ACTIVE, $restored->phase);
        $this->assertNull($restored->diagnosticsNodeId);
        $this->assertNull($restored->stoppedAgentCount);
        $this->assertNull($restored->preservedAgentTypes);
        $this->assertNull($restored->agentStartGateClosed);
    }

    public function testAFreezeFileWithAForeignDiagnosticListRefusesStartup(): void
    {
        $row = $this->row(StateProtectedModeRuntime::PHASE_ACTIVE);
        $row[StateProtectedModeRuntime::preservedAgentTypes] = 'hilos_mail';
        file_put_contents($this->freezeFile(), (string)json_encode(['version' => 2, 'row' => $row]));

        $this->expectException(ProtectedModeFreezeUnreadableException::class);
        new ProtectedModeFreezeStore()->load();
    }

    public function testRestoreDropsDiagnosticsTheFileStillCarries(): void
    {
        $this->mountNode();
        $view = Hilos::$rt?->hilosProtectedModeRuntime;
        $this->assertNotNull($view);
        $loaded = $this->restoredRow();
        $loaded->diagnosticsNodeId = 'node-a';
        $loaded->stoppedAgentCount = 4;
        $loaded->preservedAgentTypes = ['hilos_mail'];
        $loaded->agentStartGateClosed = true;

        $view->actions->restoreFromDisk($loaded);

        $this->assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $view->phase);
        $this->assertSame(self::INITIATOR_SESSION_HASH, $view->initiatorSessionTokenHash);
        $this->assertNull($view->diagnosticsNodeId);
        $this->assertNull($view->stoppedAgentCount);
        $this->assertNull($view->preservedAgentTypes);
        $this->assertNull($view->agentStartGateClosed);
    }

    public function testPublishingDiagnosticsDoesNotRewriteTheFreezeFile(): void
    {
        $executor = $this->executorOnAMountedNode();
        $executor->enterActivating($this->freeze(), 'accept-7');
        $view = Hilos::$rt?->hilosProtectedModeRuntime;
        $this->assertNotNull($view);
        $before = file_get_contents($this->freezeFile());

        $view->actions->updateAgentDiagnostics('node-a', 0, [], false);

        $this->assertSame($before, file_get_contents($this->freezeFile()));
        $this->assertSame('node-a', $view->diagnosticsNodeId);
        $this->assertSame(0, $view->stoppedAgentCount);
        $this->assertSame([], $view->preservedAgentTypes);
        $this->assertFalse($view->agentStartGateClosed);

        $executor->enterActive();

        $this->assertSame(StateProtectedModeRuntime::PHASE_ACTIVE, $view->phase);
        $this->assertSame('node-a', $view->diagnosticsNodeId);
        $this->assertSame(0, $view->stoppedAgentCount);
        $this->assertSame([], $view->preservedAgentTypes);
        $this->assertFalse($view->agentStartGateClosed);
    }

    public function testNodeReportsAreExcludedFromSaveAndIgnoredOnLoadAndRestore(): void
    {
        $this->mountNode();
        $nodes = [
            ['nodeId' => 'node-diagnostic-only', 'nodeName' => 'Diagnostic node', 'phase' => 'active', 'quiesced' => true,
                'isLeader' => true, 'isInitiator' => false, 'reportState' => 'current'],
        ];
        Hilos::$rt->hilosProtectedModeRuntime->actions->updateMaintenanceNodes($nodes);
        $row = $this->restoredRow()->toArray();
        $row[StateProtectedModeRuntime::maintenanceNodes] = $nodes;

        new ProtectedModeFreezeStore()->save($row);
        $json = file_get_contents($this->freezeFile());
        $this->assertIsString($json);
        $this->assertStringNotContainsString(StateProtectedModeRuntime::maintenanceNodes, $json);
        $this->assertStringNotContainsString('node-diagnostic-only', $json);
        $loaded = new ProtectedModeFreezeStore()->load();
        $this->assertNotNull($loaded);
        $this->assertNull($loaded->maintenanceNodes);

        // A stale or foreign diagnostic field cannot become restored truth, even if malformed.
        $row[StateProtectedModeRuntime::maintenanceNodes] = 'obsolete diagnostic value';
        file_put_contents($this->freezeFile(), (string)json_encode(['version' => 2, 'row' => $row]));
        $loaded = new ProtectedModeFreezeStore()->load();
        $this->assertNotNull($loaded);
        $this->assertNull($loaded->maintenanceNodes);
        $this->assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $loaded->phase);

        // restoreFromDisk also refuses to reuse a diagnostic tuple handed directly to it.
        $loaded->maintenanceNodes = $nodes;
        Hilos::$rt->hilosProtectedModeRuntime->actions->restoreFromDisk($loaded);
        $this->assertNull(Hilos::$rt->hilosProtectedModeRuntime->maintenanceNodes);
        $this->assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, Hilos::$rt->hilosProtectedModeRuntime->phase);
        $this->assertSame(self::INITIATOR_SESSION_HASH, Hilos::$rt->hilosProtectedModeRuntime->initiatorSessionTokenHash);
    }

    public function testPublishingNodeReportsDoesNotRewriteTheFreezeFile(): void
    {
        $executor = $this->executorOnAMountedNode();
        $executor->enterActivating($this->freeze(), 'accept-7');
        $before = file_get_contents($this->freezeFile());

        Hilos::$rt->hilosProtectedModeRuntime->actions->updateMaintenanceNodes([]);

        $this->assertSame($before, file_get_contents($this->freezeFile()));
        $executor->enterActive();
        $this->assertSame([], Hilos::$rt->hilosProtectedModeRuntime->maintenanceNodes);
        $json = file_get_contents($this->freezeFile());
        $this->assertIsString($json);
        $this->assertStringNotContainsString(StateProtectedModeRuntime::maintenanceNodes, $json);
    }

    public function testEntryAndImportPersistVersionTwoWithLargeLiveDiagnostics(): void
    {
        $executor = $this->executorOnAMountedNode();
        $view = Hilos::$rt->hilosProtectedModeRuntime;
        $nodes = [];
        for ($position = 0; $position < 180; ++$position) {
            $nodes[] = [
                'nodeId' => 'node-' . $position . str_repeat('r', 192),
                'nodeName' => null,
                'phase' => null,
                'quiesced' => false,
                'isLeader' => false,
                'isInitiator' => false,
                'reportState' => 'silent',
            ];
        }
        $view->actions->updateMaintenanceNodes($nodes);
        $maintenanceBasis = $view->maintenanceNodesBasis();
        $oldSnapshot = $this->watchdogSnapshot()->toArray();
        $view->actions->updateWatchdog(new ProtectedModeWatchdogSnapshot(...[
            ...$oldSnapshot,
            ProtectedModeWatchdogSnapshot::watchdogPendingNodeIds => array_column($nodes, 'nodeId'),
        ]));

        $freeze = $this->freeze()->withFreezeId('f1:diagnostics:1');
        $executor->enterVerificationWindow($freeze, 'accept-7');
        $store = new ProtectedModeFreezeStore();
        self::assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $store->load()?->phase);
        $direct = file_get_contents($this->freezeFile());
        $store->save($view->toArray());
        self::assertSame($direct, file_get_contents($this->freezeFile()));

        $view->actions->updateWatchdog(new ProtectedModeWatchdogSnapshot(...[
            ...$oldSnapshot,
            ProtectedModeWatchdogSnapshot::watchdogPendingNodeIds => array_column($nodes, 'nodeId'),
        ]));
        $pendingBasis = $view->watchdogPublicationBasis()[1];
        $next = $freeze->withFreezeId('f1:diagnostics:2');
        $executor->importLocalFreeze(new LocalFreezeState(
            $next, StateProtectedModeRuntime::ENTRY_MODE_FREEZE, StateProtectedModeRuntime::PHASE_ACTIVE,
        ));
        self::assertSame($maintenanceBasis, $view->maintenanceNodesBasis());
        self::assertSame($pendingBasis, $view->watchdogPublicationBasis()[1]);
        self::assertCount(180, $view->toArray()[StateProtectedModeRuntime::maintenanceNodes]);
        self::assertCount(180, $view->toArray()[StateProtectedModeRuntime::watchdogPendingNodeIds]);

        $active = file_get_contents($this->freezeFile());
        $loaded = $store->load();
        self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVE, $loaded?->phase);
        self::assertSame($next->freezeId, $loaded?->freezeId);
        self::assertNull($loaded?->maintenanceNodes);
        self::assertSame([], $loaded?->watchdogPendingNodeIds);
        $store->save($view->toArray());
        self::assertSame($active, file_get_contents($this->freezeFile()));
    }

    public function testFreezeSaveExcludesLiveCircleEvidenceWatchdogPresentationAndNodeReports(): void
    {
        $row = $this->row(StateProtectedModeRuntime::PHASE_ACTIVE);
        $row[StateProtectedModeRuntime::progressEpoch] = 'epoch-a';
        $row[StateProtectedModeRuntime::circlePhotographed] = true;
        $row[StateProtectedModeRuntime::diagnosticsNodeId] = 'node-a';
        $row[StateProtectedModeRuntime::stoppedAgentCount] = 4;
        $snapshot = $this->watchdogSnapshot();

        new ProtectedModeFreezeStore()->save([...$row, ...$snapshot->toArray()]);

        $json = file_get_contents($this->freezeFile());
        $this->assertIsString($json);
        $this->assertSame(['version' => 2, 'row' => array_diff_key($row, [
            ...$snapshot->toArray(), StateProtectedModeRuntime::maintenanceNodes => null,
            StateProtectedModeRuntime::progressEpoch => null,
            StateProtectedModeRuntime::circlePhotographed => null,
            StateProtectedModeRuntime::diagnosticsNodeId => null,
            StateProtectedModeRuntime::stoppedAgentCount => null,
            StateProtectedModeRuntime::preservedAgentTypes => null,
            StateProtectedModeRuntime::agentStartGateClosed => null,
        ])], json_decode($json, true));
        foreach (array_keys($snapshot->toArray()) as $key) {
            $this->assertStringNotContainsString($key, $json);
        }
        $this->assertStringNotContainsString('ops@example.test', $json);
        $this->assertStringNotContainsString('quiesce-overdue', $json);
        $this->assertStringNotContainsString('node-pending', $json);
        $this->assertNull(new ProtectedModeFreezeStore()->load()?->progressEpoch);
        $this->assertFalse(new ProtectedModeFreezeStore()->load()->circlePhotographed);
    }

    public function testVersionTwoWithoutWatchdogKeysLoadsWithUnpublishedDefaults(): void
    {
        $row = $this->row(StateProtectedModeRuntime::PHASE_ACTIVE);
        unset(
            $row[StateProtectedModeRuntime::watchdogVerdict],
            $row[StateProtectedModeRuntime::watchdogPendingNodeIds],
            $row[StateProtectedModeRuntime::watchdogQuiesceTimeoutSeconds],
            $row[StateProtectedModeRuntime::watchdogSilenceTimeoutSeconds],
            $row[StateProtectedModeRuntime::watchdogAlertIntervalSeconds],
            $row[StateProtectedModeRuntime::watchdogAlertEmails],
            $row[StateProtectedModeRuntime::watchdogManualRestartIsNormal],
        );
        file_put_contents($this->freezeFile(), (string)json_encode(['version' => 2, 'row' => $row]));

        $loaded = new ProtectedModeFreezeStore()->load();

        $this->assertNotNull($loaded);
        $this->assertSame(StateProtectedModeRuntime::PHASE_ACTIVE, $loaded->phase);
        $this->assertNull($loaded->watchdogVerdict);
        $this->assertSame([], $loaded->watchdogPendingNodeIds);
        $this->assertNull($loaded->watchdogQuiesceTimeoutSeconds);
        $this->assertNull($loaded->watchdogSilenceTimeoutSeconds);
        $this->assertNull($loaded->watchdogAlertIntervalSeconds);
        $this->assertNull($loaded->watchdogAlertEmails);
        $this->assertNull($loaded->watchdogManualRestartIsNormal);
    }

    public function testRestoreDiscardsAllWatchdogFieldsEvenIfAnOlderDescriptorContainsThem(): void
    {
        $this->mountNode();
        Hilos::$rt->hilosProtectedModeRuntime->actions->updateWatchdog($this->watchdogSnapshot());
        file_put_contents($this->freezeFile(), (string)json_encode([
            'version' => 2,
            'row' => [...$this->restoredRow()->toArray(), ...$this->watchdogSnapshot()->toArray()],
        ]));
        $loaded = new ProtectedModeFreezeStore()->load();
        $this->assertNotNull($loaded);
        $this->assertSame('quiesce-overdue', $loaded->watchdogVerdict);

        Hilos::$rt->hilosProtectedModeRuntime->actions->restoreFromDisk($loaded);

        $this->assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, Hilos::$rt->hilosProtectedModeRuntime->phase);
        $this->assertNull(Hilos::$rt->hilosProtectedModeRuntime->watchdogVerdict);
        $this->assertSame([], Hilos::$rt->hilosProtectedModeRuntime->watchdogPendingNodeIds);
        $this->assertNull(Hilos::$rt->hilosProtectedModeRuntime->watchdogQuiesceTimeoutSeconds);
        $this->assertNull(Hilos::$rt->hilosProtectedModeRuntime->watchdogSilenceTimeoutSeconds);
        $this->assertNull(Hilos::$rt->hilosProtectedModeRuntime->watchdogAlertIntervalSeconds);
        $this->assertNull(Hilos::$rt->hilosProtectedModeRuntime->watchdogAlertEmails);
        $this->assertNull(Hilos::$rt->hilosProtectedModeRuntime->watchdogManualRestartIsNormal);
    }

    public function testWatchdogPublicationDoesNotRewriteTheFreezeFileAndConfigurationSurvivesLift(): void
    {
        $executor = $this->executorOnAMountedNode();
        $executor->enterActivating($this->freeze(), 'accept-7');
        $before = file_get_contents($this->freezeFile());

        Hilos::$rt->hilosProtectedModeRuntime->actions->updateWatchdog($this->watchdogSnapshot());

        $this->assertSame($before, file_get_contents($this->freezeFile()));
        $executor->enterInactive();
        $this->assertFileDoesNotExist($this->freezeFile());
        $this->assertNull(Hilos::$rt->hilosProtectedModeRuntime->watchdogVerdict);
        $this->assertSame([], Hilos::$rt->hilosProtectedModeRuntime->watchdogPendingNodeIds);
        $this->assertSame(31, Hilos::$rt->hilosProtectedModeRuntime->watchdogQuiesceTimeoutSeconds);
        $this->assertSame(601, Hilos::$rt->hilosProtectedModeRuntime->watchdogSilenceTimeoutSeconds);
        $this->assertSame(901, Hilos::$rt->hilosProtectedModeRuntime->watchdogAlertIntervalSeconds);
        $this->assertSame(['ops@example.test'], Hilos::$rt->hilosProtectedModeRuntime->watchdogAlertEmails);
        $this->assertFalse(Hilos::$rt->hilosProtectedModeRuntime->watchdogManualRestartIsNormal);
    }

    public function testAForeignPreservedTypeListIsRefusedBeforeItIsPublished(): void
    {
        $this->mountNode();
        $view = Hilos::$rt?->hilosProtectedModeRuntime;
        $this->assertNotNull($view);
        $view->actions->updateAgentDiagnostics('node-a', 3, ['hilos_mail'], true);

        try {
            $view->actions->updateAgentDiagnostics('node-b', 9, ['first' => 'hilos_mail'], false);
            $this->fail('A preserved-type map must be refused');
        } catch (InvalidFormatException $e) {
            $this->assertStringContainsString(StateProtectedModeRuntime::preservedAgentTypes, $e->getMessage());
        }

        $this->assertSame('node-a', $view->diagnosticsNodeId);
        $this->assertSame(3, $view->stoppedAgentCount);
        $this->assertSame(['hilos_mail'], $view->preservedAgentTypes);
        $this->assertTrue($view->agentStartGateClosed);
        $this->assertFileDoesNotExist($this->freezeFile());
    }

    /**
     * The hand-over the restored row is only ever seen through (HIL-699).
     *
     * The restore runs before any server binds, so the master holds the row alone and every
     * worker that comes up afterwards is told about it by the snapshot answered to its declared
     * interest - not by a frame, because there was nobody to send one to. This is that pair
     * taken on its own: what the owner reads out, and what the joining side ends up holding.
     * No socket is raised; the two sides are two mounted contexts.
     *
     * @throws InvalidFormatException When the fixture row is not one the state can be built from
     * @throws RtActionsCollectionNameNullException When the mounted item has no collection name
     * @throws RtTruthSourceWriteNotAllowedException When this process is not the row's writer
     * @throws HilosException When the joining side refuses the row it was handed
     */
    public function testTheRestoredFreezeIsWhatANewWorkerIsHandedOver(): void
    {
        $this->mountNode();
        $master = Hilos::$rt?->hilosProtectedModeRuntime;
        $this->assertNotNull($master);
        $master->actions->restoreFromDisk($this->restoredRow());

        $handedOver = RtSnapshot::rows(StateProtectedModeRuntime::RT_ITEM);

        Hilos::$rt = new FreezeStoreTestRtContext();
        Hilos::$rt->mountFeatureItem(StateProtectedModeRuntime::RT_ITEM, StateProtectedModeRuntime::create());
        RtSnapshot::replace(StateProtectedModeRuntime::RT_ITEM, $handedOver);

        $worker = Hilos::$rt->hilosProtectedModeRuntime;
        $this->assertNotNull($worker);
        $this->assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $worker->phase);
        $this->assertSame(self::INITIATOR_TYPE, $worker->initiatorAgentType);
        $this->assertSame(self::INITIATOR_SESSION_HASH, $worker->initiatorSessionTokenHash);
    }

    /** @return ProtectedModeWatchdogSnapshot Current process's effective configuration and alarm */
    private function watchdogSnapshot(): ProtectedModeWatchdogSnapshot
    {
        return new ProtectedModeWatchdogSnapshot('quiesce-overdue', ['node-pending'], 31, 601, 901, ['ops@example.test'], false);
    }

    /**
     * A freeze row as a node under one carries it.
     *
     * @param string $phase Phase the freeze stands on
     * @return array<string, mixed> Row in the shape the store writes
     */
    private function row(string $phase): array
    {
        return StateProtectedModeRuntime::fromRow([
            StateProtectedModeRuntime::phase => $phase,
            StateProtectedModeRuntime::operation => self::OPERATION,
            StateProtectedModeRuntime::initiatorAcceptKey => 'accept-7',
            StateProtectedModeRuntime::initiatorAgentType => self::INITIATOR_TYPE,
            StateProtectedModeRuntime::initiatorAgentIndex => 2,
            StateProtectedModeRuntime::initiatorNodeId => 'node-a',
            StateProtectedModeRuntime::startedAt => self::STARTED_AT,
            StateProtectedModeRuntime::activatedAt => self::STARTED_AT + 1,
            StateProtectedModeRuntime::passHashes => [],
            StateProtectedModeRuntime::admittedSessionTokenHashes => [],
            StateProtectedModeRuntime::circleSessionTokenHashes => [],
            StateProtectedModeRuntime::circleNamedCount => 0,
            StateProtectedModeRuntime::circlePhotographed => false,
            StateProtectedModeRuntime::enteredFromBrowser => false,
        ])->toArray();
    }

    /**
     * The freeze a node is handed back at startup, in the shape the executor left on disk.
     *
     * Carries the initiator's session hash because the file does: the phase is written by
     * {@see DaemonProtectedModeExecutor} handing the whole row over, not a chosen subset of it.
     * What the restore keeps of it is the decision under test, not what the disk offers.
     *
     * @param string $operation Operation carried by the file
     * @param string $entryMode Entry mode carried by the file
     * @return StateProtectedModeRuntime Freeze row as the store reads it back
     * @throws InvalidFormatException When the fixture row is not one the state can be built from
     */
    private function restoredRow(
        string $operation = self::OPERATION,
        string $entryMode = StateProtectedModeRuntime::ENTRY_MODE_FREEZE,
    ): StateProtectedModeRuntime
    {
        return StateProtectedModeRuntime::fromRow([
            StateProtectedModeRuntime::phase => StateProtectedModeRuntime::PHASE_VERIFYING,
            StateProtectedModeRuntime::entryMode => $entryMode,
            StateProtectedModeRuntime::operation => $operation,
            StateProtectedModeRuntime::initiatorAcceptKey => 'accept-7',
            StateProtectedModeRuntime::initiatorSessionTokenHash => self::INITIATOR_SESSION_HASH,
            StateProtectedModeRuntime::initiatorAgentType => self::INITIATOR_TYPE,
            StateProtectedModeRuntime::startedAt => self::STARTED_AT,
            StateProtectedModeRuntime::passHashes => ['hash-of-a-pass'],
            StateProtectedModeRuntime::admittedSessionTokenHashes => ['session-hash-9'],
            StateProtectedModeRuntime::circleSessionTokenHashes => [],
            StateProtectedModeRuntime::circleNamedCount => 0,
            StateProtectedModeRuntime::circlePhotographed => false,
            StateProtectedModeRuntime::enteredFromBrowser => true,
        ]);
    }

    /**
     * @return ProtectedModeQuiesceData Freeze descriptor the executor is driven with
     */
    private function freeze(): ProtectedModeQuiesceData
    {
        return new ProtectedModeQuiesceData(
            operation: self::OPERATION,
            initiatorAgentType: self::INITIATOR_TYPE,
            initiatorAgentIndex: 2,
            initiatorNodeId: 'node-a',
            initiatorSessionTokenHash: null,
        );
    }

    /**
     * Mounts the freeze row and makes this process its writer, as a node's master is.
     */
    private function mountNode(): void
    {
        Hilos::$rt = new FreezeStoreTestRtContext();
        Hilos::$rt->mountFeatureItem(StateProtectedModeRuntime::RT_ITEM, StateProtectedModeRuntime::create());
        Hilos::$cluster = new ClusterContext();
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
    }

    /**
     * @return DaemonProtectedModeExecutor Executor writing the row of a mounted node
     */
    private function executorOnAMountedNode(): DaemonProtectedModeExecutor
    {
        $this->mountNode();

        return new DaemonProtectedModeExecutor();
    }

    /**
     * @return ?string Phase the file on disk carries, or null when there is no file
     */
    private function persistedPhase(): ?string
    {
        return new ProtectedModeFreezeStore()->load()?->phase;
    }

    /**
     * @return string Absolute path of the freeze file these cases read and write
     */
    private function freezeFile(): string
    {
        return $this->logDirectory . '/' . ProtectedModeFreezeStore::FILE_NAME;
    }
}

/**
 * Project context that registers no runtime state of its own: the framework mount supplies the
 * freeze row.
 *
 * Named apart from its neighbours because the protected-mode test files share one namespace, so one
 * context name could not carry two classes and the suite would not load.
 */
final class FreezeStoreTestRtContext extends RtContext
{
    public function configure(): void
    {
    }
}

/** Project whose node has a visit writer to check on restart. */
abstract class FreezeStoreAnalyticsHilos extends Hilos
{
    protected const array FEATURES = [HilosFeature::ANALYTICS];
}
